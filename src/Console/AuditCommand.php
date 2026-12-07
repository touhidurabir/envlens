<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console;

use Touhidurabir\EnvLens\Analysis\AuditReport;
use Touhidurabir\EnvLens\Analysis\Baseline;
use Touhidurabir\EnvLens\Analysis\Finding;
use Touhidurabir\EnvLens\Analysis\FindingCode;
use Touhidurabir\EnvLens\Analysis\Severity;
use Touhidurabir\EnvLens\Console\Concerns\WritesAnnotations;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Exceptions\InvalidBaseline;
use Touhidurabir\EnvLens\Scanning\UsageSource;
use Touhidurabir\EnvLens\Support\CiEnvironment;
use Touhidurabir\EnvLens\Support\Git;
use Touhidurabir\EnvLens\Support\Glob;

use function Termwind\render;
use function Termwind\renderUsing;

final class AuditCommand extends EnvLensCommand
{
    use WritesAnnotations;

    /** How many steps "Fix first" lists before pointing at the findings. */
    private const STEPS = 5;

    /** envlens.ci.allow_files when a config published before 1.2 lacks it (the merge is shallow). */
    private const ALLOW_FILES = ['.env.testing', '.env.dusk*', '.env.ci'];

    protected $signature = 'env:audit
        {--file= : Env file to audit (default: envlens.files.source)}
        {--example= : Example env file (default: envlens.files.example)}
        {--vendor : Also scan the config of every vendor package and report framework usage in full}
        {--fail-on=error : Exit 1 at this severity or worse (error|warning|info|none)}
        {--ci : Check config and code against the example file alone; needs no .env}
        {--update-baseline : With --ci, accept current findings in envlens-baseline.json so only new ones block}
        {--git-history : Also look for secrets in every version of every env file in git history (all refs and the reflog); slower}
        {--json : Output JSON}
        {--path= : Project base path}';

    protected $description = 'Audit env usage and env files (use -v to list info findings)';

    protected function perform(): int
    {
        $failOn = $this->stringOption('fail-on', 'error');
        $level = Severity::tryFrom($failOn);

        if ($level === null && $failOn !== 'none') {
            $this->error("Invalid --fail-on value [{$failOn}]. Use error, warning, info or none.");

            return 2;
        }

        if ($this->option('ci')) {
            return $this->performCi($failOn, $level);
        }

        if ($this->option('update-baseline')) {
            $this->error('--update-baseline needs --ci.');

            return 2;
        }

        if (! $this->canReadHistory()) {
            return 2;
        }

        $file = $this->envFile($this->stringOption('file', $this->sourceName()));
        $exampleName = $this->stringOption('example', $this->exampleName());
        // A file you named has to exist; the default example file is allowed not to, and is reported.
        $example = $this->envFile($exampleName, $this->option('example') !== null);
        $exampleFile = $example->path() !== null && is_file($example->path()) ? $example : null;

        // Scanner warnings become scan-warning findings, so they are not printed separately.
        $report = $this->lens()->analyzer()->audit($file, $exampleFile, $this->index(false), basename($exampleName));
        $report = $this->withGit($report, $file, $example, null);
        $report = $this->withPermissions($report, $file);
        $report = $this->withHistory($report, $file);

        if ($report === null) {
            return 2;
        }
        $exit = $level !== null && $report->has($level) ? 1 : 0;

        if ($this->wantsJson()) {
            return $this->json('env:audit', $report, $exit);
        }

        $label = $this->label($file);
        $against = $exampleFile !== null ? " against <fg=cyan>{$this->label($exampleFile)}</>" : ' <fg=yellow>(no example file)</>';

        return $this->renderReport($report, $file, "Auditing <fg=cyan>{$label}</>{$against}", '', $exit, $failOn);
    }

    /** The CI gate: the example file is the contract, and nothing reads a real env file. */
    private function performCi(string $failOn, ?Severity $level): int
    {
        if ($this->option('file') !== null) {
            $this->error('--ci checks the example file, so it cannot be combined with --file.');

            return 2;
        }

        if (! $this->canReadHistory()) {
            return 2;
        }

        $example = $this->envFile($this->stringOption('example', $this->exampleName()));
        $index = $this->index(false);

        if (! $index->hasConfigUsages()) {
            $this->error('No env() reads were found in config, so there is nothing to check. Set envlens.scan.config_paths if your config lives elsewhere.');

            return 2;
        }

        $report = $this->lens()->analyzer()->contract($example, $index);
        $report = $this->withGit($report, $this->envFile($this->sourceName(), false), $example, Severity::Error);
        // --ci reads no real env file, so history findings cannot say whether a value is still in use.
        $report = $this->withHistory($report, null);

        if ($report === null) {
            return 2;
        }
        $baselinePath = $this->basePath().'/'.Baseline::FILE;

        if ($this->option('update-baseline')) {
            return $this->updateBaseline($report, $baselinePath);
        }

        try {
            $baseline = Baseline::load($baselinePath);
        } catch (InvalidBaseline $e) {
            $this->error($e->getMessage());

            return 2;
        }

        if ($baseline !== null) {
            $result = $baseline->apply($report->findings);
            $report = new AuditReport($report->usagesByFile, [...$result['kept'], ...$result['stale']], $result['accepted']);
        }

        $exit = $level !== null && $report->has($level) ? 1 : 0;

        if ($this->wantsJson()) {
            return $this->json('env:audit', $report, $exit);
        }

        $this->renderReport($report, $example, "Checking <fg=cyan>{$this->label($example)}</> as the contract", ' · no .env needed', $exit, $failOn);

        if ($exit === 1 && $this->acceptable($report) !== []) {
            $this->line('  <fg=gray>To accept these for now and block only new ones:</> php artisan env:audit --ci --update-baseline');
            $this->newLine();
        }

        return $exit;
    }

    /**
     * Adds what git knows: whether the env file is tracked or not ignored, and secrets in the other env
     * files git tracks (read from the index, which is what gets committed). Skipped without a repository.
     *
     * @param  ?Severity  $secretSeverity  severity of secrets in tracked env files (Error in --ci)
     */
    private function withGit(AuditReport $report, EnvFile $file, EnvFile $example, ?Severity $secretSeverity): AuditReport
    {
        $git = $this->laravel->make(Git::class);
        $base = $this->basePath();
        $relative = $this->relativePath((string) $file->path());
        $tracked = $git->isTracked($base, $relative);

        if ($tracked === null) {
            return $report;
        }

        $analyzer = $this->lens()->analyzer();
        $findings = $analyzer->exposure($file, $relative, $tracked, $tracked ? null : $git->isIgnored($base, $relative));

        // The env file is reported above, and the example file by the audit itself.
        $skip = [$relative, $this->relativePath((string) $example->path())];
        $others = array_values(array_filter(array_diff($git->trackedEnvFiles($base) ?? [], $skip), fn (string $p): bool => ! $this->allowedFile($p)));

        // ":./path" is relative to $base; a bare ":path" would be relative to the repository root.
        foreach ($git->read($base, array_map(static fn (string $p): string => ':./'.$p, $others)) as $spec => $contents) {
            $other = EnvFile::fromString($contents, $base.'/'.substr($spec, 3));
            array_push($findings, ...$analyzer->secretsIn($other, $secretSeverity));
        }

        return $findings === [] ? $report : new AuditReport($report->usagesByFile, [...$report->findings, ...$findings], $report->baselined);
    }

    /** A committed env file whose values are intended (envlens.ci.allow_files), such as `.env.testing`. */
    private function allowedFile(string $relative): bool
    {
        $globs = array_values(array_map(strval(...), (array) config('envlens.ci.allow_files', self::ALLOW_FILES)));

        return Glob::matchesAny($globs, $relative) || Glob::matchesAny($globs, basename($relative));
    }

    /** --git-history was asked for explicitly, so it must not pass silently without a repository. */
    private function canReadHistory(): bool
    {
        if (! $this->option('git-history') || $this->laravel->make(Git::class)->isRepository($this->basePath())) {
            return true;
        }

        $this->error('--git-history needs a git repository and a working git: git status should run here without errors.');

        return false;
    }

    /**
     * With --git-history, adds a history-secret for every sensitive value ever committed in an env file,
     * and history-incomplete when part of the history could not be seen. Reads the history once and the
     * blobs in one call, both without a timeout. Null (after printing why) when git could not read it:
     * an explicit request must not pass silently.
     */
    private function withHistory(AuditReport $report, ?EnvFile $current): ?AuditReport
    {
        if (! $this->option('git-history')) {
            return $report;
        }

        $git = $this->laravel->make(Git::class);
        $base = $this->basePath();
        $versions = $git->history($base);

        if ($versions === null) {
            $this->error('EnvLens could not read the git history: run git log --all here to see why.');

            return null;
        }

        $versions = array_values(array_filter($versions, fn (array $v): bool => ! $this->allowedFile($v['path'])));
        $analyzer = $this->lens()->analyzer();
        $blobs = array_values(array_unique(array_column($versions, 'blob')));
        $contents = $git->read($base, $blobs, null);
        $findings = $analyzer->history($versions, $contents, $current);
        $unread = count($blobs) - count($contents);

        if ($unread > 0) {
            $findings[] = $analyzer->historyIncomplete(
                "{$unread} ".($unread === 1 ? 'version of an env file' : 'versions of env files').' could not be read (over 1 MiB, or not in this clone), so --git-history did not check '.($unread === 1 ? 'it' : 'them'),
                'In a partial clone (--filter=blob:none), fetch the missing objects and run it again.',
            );
        }

        if ($git->isShallow($base)) {
            $findings[] = $analyzer->historyIncomplete(
                'This is a shallow clone, so --git-history saw only part of the history',
                'Fetch the full history (actions/checkout: fetch-depth: 0, or git fetch --unshallow) and run it again.',
            );
        }

        return $findings === [] ? $report : new AuditReport($report->usagesByFile, [...$report->findings, ...$findings], $report->baselined);
    }

    /** Adds env-permissions when the env file is open to other users. POSIX only: Windows has no such modes. */
    private function withPermissions(AuditReport $report, EnvFile $file): AuditReport
    {
        $path = $file->path();
        $mode = PHP_OS_FAMILY !== 'Windows' && $path !== null && is_file($path) ? @fileperms($path) : false;

        if ($mode === false) {
            return $report;
        }

        $findings = $this->lens()->analyzer()->permissions($file, $mode);

        return $findings === [] ? $report : new AuditReport($report->usagesByFile, [...$report->findings, ...$findings], $report->baselined);
    }

    /** Errors first: GitHub shows only the first few of each severity per step. */
    private function annotations(AuditReport $report): void
    {
        if (! CiEnvironment::isGitHubActions()) {
            return;
        }

        foreach ([Severity::Error, Severity::Warning] as $severity) {
            foreach ($report->findings as $finding) {
                if ($finding->severity() === $severity) {
                    $this->annotate(
                        $severity === Severity::Error ? 'error' : 'warning',
                        $finding->code->value,
                        $finding->message,
                        $finding->file !== null ? $this->relativePath($finding->file) : null,
                        $finding->line,
                    );
                }
            }
        }
    }

    private function updateBaseline(AuditReport $report, string $path): int
    {
        if ($this->lens()->guard()->isProduction($this->basePath())) {
            return $this->refuseWith('env:audit', 'production', 'Refusing to update the baseline in production: it belongs in the repository.');
        }

        $accepted = $this->acceptable($report);
        $blocking = array_filter($report->findings, static fn (Finding $f): bool => $f->severity() === Severity::Error && ! Baseline::accepts($f->code));

        Baseline::fromFindings($accepted)->save($path);

        if ($this->wantsJson()) {
            return $this->json('env:audit', ['baseline' => Baseline::FILE, 'recorded' => count($accepted), 'not_recorded' => count($blocking)]);
        }

        $count = count($accepted);
        renderUsing($this->output);
        $this->newLine();
        render(<<<HTML
            <div class="mx-2">
                <span class="px-1 bg-green text-black font-bold">DONE</span>
                <span class="ml-1">Recorded {$count} {$this->plural($count, 'finding')} in {$this->relativePath($path)}.</span>
            </div>
        HTML);

        if ($blocking !== []) {
            $codes = implode(', ', array_unique(array_map(static fn (Finding $f): string => $f->code->value, $blocking)));
            $this->line('  <fg=yellow>Not recorded: '.count($blocking).' '.$this->plural(count($blocking), 'finding')." that must be fixed ({$codes}).</>");
        }

        $this->line('  <fg=gray>Commit it, so CI blocks only new findings:</> git add '.$this->relativePath($path));
        $this->newLine();

        return 0;
    }

    /**
     * @return list<Finding>
     */
    private function acceptable(AuditReport $report): array
    {
        return array_values(array_filter($report->findings, static fn (Finding $f): bool => Baseline::accepts($f->code)));
    }

    private function renderReport(AuditReport $report, EnvFile $file, string $title, string $suffix, int $exit, string $failOn): int
    {
        // Termwind writes to stdout until told otherwise; send it through this command's output.
        renderUsing($this->output);

        $label = $this->label($file);
        $groups = $this->groups($report);

        $this->annotations($report);

        $this->header($report, $title, $suffix);
        $this->verdict($report, $exit, $failOn);

        if ($report->baselined > 0) {
            $this->line("  <fg=gray>{$report->baselined} accepted by ".Baseline::FILE.'</>');
            $this->newLine();
        }

        if ($groups === []) {
            $this->line('  <fg=green>No issues found.</>');
            $this->newLine();

            return $exit;
        }

        $this->fixFirst($groups, $file, $label);
        $this->legend($groups);
        $this->findings($groups);

        return $exit;
    }

    /**
     * Findings grouped by code, most severe first, then in fix order.
     *
     * @return array<string, list<Finding>>
     */
    private function groups(AuditReport $report): array
    {
        $findings = $report->findings;
        usort($findings, static fn (Finding $a, Finding $b): int => $a->code->priority() <=> $b->code->priority());

        /** @var array<string, list<Finding>> $groups */
        $groups = [];
        foreach ($findings as $finding) {
            $groups[$finding->code->value][] = $finding;
        }

        uksort($groups, static function (string $a, string $b) use ($groups): int {
            return [self::rank($groups[$a][0]->severity()), FindingCode::from($a)->priority()]
                <=> [self::rank($groups[$b][0]->severity()), FindingCode::from($b)->priority()];
        });

        return $groups;
    }

    private function header(AuditReport $report, string $title, string $suffix): void
    {
        $config = [];
        $code = [];

        foreach ($report->usagesByFile as $path => $usages) {
            foreach ($usages as $usage) {
                $usage->source === UsageSource::Code ? $code[$path] = true : $config[$path] = true;
            }
        }

        $this->newLine();
        $this->line("  {$title} · ".count($config).' config '.$this->plural(count($config), 'file').' and '
            .count($code).' code '.$this->plural(count($code), 'file').' read env()'.$suffix);
    }

    private function verdict(AuditReport $report, int $exit, string $failOn): void
    {
        $counts = $report->summary();

        [$badge, $color] = match (true) {
            $exit === 1 => ['FAIL', 'red'],
            $counts['error'] + $counts['warning'] > 0 => ['WARN', 'yellow'],
            default => ['PASS', 'green'],
        };

        $summary = "{$counts['error']} ".$this->plural($counts['error'], 'error')
            ." · {$counts['warning']} ".$this->plural($counts['warning'], 'warning')
            ." · {$counts['info']} info";

        render(<<<HTML
            <div class="mx-2 my-1">
                <span class="px-1 bg-{$color} text-black font-bold">{$badge}</span>
                <span class="ml-1">{$summary}</span>
                <span class="ml-1 text-gray">(exit {$exit}, --fail-on={$failOn})</span>
            </div>
        HTML);
    }

    /**
     * The first few things to fix, one step per kind of problem, most important first.
     *
     * @param  array<string, list<Finding>>  $groups
     */
    private function fixFirst(array $groups, EnvFile $file, string $label): void
    {
        $steps = [];

        foreach ($groups as $code => $findings) {
            foreach ($this->steps(FindingCode::from($code), $findings, $file, $label) as $priority => $step) {
                $steps[] = [$priority, $step];
            }
        }

        if ($steps === []) {
            return;
        }

        usort($steps, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $this->line('  <options=bold>Fix first</>');

        foreach (array_slice($steps, 0, self::STEPS) as $i => [, $step]) {
            $this->line('  <fg=gray>'.($i + 1).'.</> '.$step);
        }

        if (count($steps) > self::STEPS) {
            $more = count($steps) - self::STEPS;
            $this->line("  <fg=gray>+{$more} more ".$this->plural($more, 'step').': see the findings below.</>');
        }

        $this->newLine();
    }

    /**
     * The fix steps for one kind of finding, keyed by priority. Info findings are not steps,
     * except unused keys, which are worth tidying.
     *
     * @param  list<Finding>  $findings
     * @return array<int, string>
     */
    private function steps(FindingCode $code, array $findings, EnvFile $file, string $label): array
    {
        $count = count($findings);
        $keys = $this->names(array_map(static fn (Finding $f): string => (string) $f->key, $findings));
        $places = $this->names(array_map(static fn (Finding $f): string => (string) $f->detail, $findings));
        $priority = $code->priority() * 10;

        if ($code === FindingCode::ExampleDrift) {
            $toExample = array_values(array_filter($findings, static fn (Finding $f): bool => $f->file === $file->path()));
            $fromExample = array_values(array_filter($findings, static fn (Finding $f): bool => $f->file !== $file->path()));
            $steps = [];

            if ($toExample !== []) {
                $n = count($toExample);
                $steps[$priority] = "Add {$n} ".$this->plural($n, 'key').' from '.$label.' to the example file: <fg=cyan>php artisan env:sync</>.';
            }
            if ($fromExample !== []) {
                $n = count($fromExample);
                $names = $this->names(array_map(static fn (Finding $f): string => (string) $f->key, $fromExample));
                $steps[$priority + 1] = "Review {$n} ".$this->plural($n, 'key')." only in the example file ({$names}): add them to {$label}, or remove them with <fg=cyan>php artisan env:cleanup</>.";
            }

            return $steps;
        }

        $step = match ($code) {
            FindingCode::EnvTracked => "Stop tracking {$places}: <fg=cyan>git rm --cached {$places}</>, add it to .gitignore, and rotate every secret it held: values stay in git history.",
            FindingCode::EnvNotIgnored => "Add {$places} to .gitignore, so it cannot be committed by accident.",
            FindingCode::ExampleSecret => "Blank {$count} real-looking ".$this->plural($count, 'secret')." in committed files ({$places}) and rotate ".($count === 1 ? 'it' : 'them').': values stay in git history.',
            FindingCode::UndeclaredKey => $count === 1
                ? "Add {$findings[0]->key} to the example file: config reads it with no default ({$findings[0]->detail})."
                : "Add {$count} keys to the example file ({$keys}): config reads them with no default.",
            FindingCode::SecretInFrontend => "Remove {$count} ".$this->plural($count, 'secret')." from frontend keys ({$keys}): the build ships them to the browser.",
            FindingCode::ExampleMatchesEnv => "Check {$count} sensitive ".$this->plural($count, 'key')." with the same value in {$label} and the example file ({$keys}): blank a real secret in the example and rotate it, or set a real value in {$label}.",
            FindingCode::Syntax => "Fix {$count} syntax ".$this->plural($count, 'error')." in {$label} (".$this->names(array_map(static fn (Finding $f): string => 'line '.$f->line, $findings)).').',
            FindingCode::MissingRequired => $count === 1
                ? "Add {$findings[0]->key} to {$label}: required by {$findings[0]->detail}, no default."
                : "Add {$count} required keys to {$label} ({$keys}): config reads them with no default.",
            FindingCode::EmptyValue => $count === 1
                ? "Set a value for {$findings[0]->key} in {$label} (it is empty), or delete it so the config default applies."
                : "Set values for {$count} empty keys in {$label} ({$keys}), or delete them so config defaults apply.",
            FindingCode::EnvOutsideConfig => "Move env() out of {$count} ".$this->plural($count, 'place')." ({$places}) into config and use config(): env() returns null once <fg=cyan>php artisan config:cache</> runs.",
            FindingCode::DuplicateKey => $count === 1
                ? "Remove the duplicate {$findings[0]->key} ({$findings[0]->detail}; the last one wins)."
                : "Remove {$count} duplicated keys in {$label} ({$keys}; the last one wins).",
            FindingCode::NoExample => "Create an example file ({$findings[0]->detail}): <fg=cyan>php artisan env:generate</>.",
            FindingCode::EnvPermissions => "Make {$label} private: <fg=cyan>chmod 600 {$label}</> ({$findings[0]->detail} lets other users on this machine read it).",
            FindingCode::HistorySecret => "Rotate {$count} ".$this->plural($count, 'secret')." found in git history ({$keys}): deleting the commits does not un-publish them.",
            FindingCode::HistoryIncomplete => 'Fetch the full history (fetch-depth: 0) so --git-history can see every commit.',
            FindingCode::DynamicKey => "Review {$count} dynamic env() ".$this->plural($count, 'key').' ('.$this->names(array_map(static fn (Finding $f): string => $f->file.':'.$f->line, $findings)).'): EnvLens cannot check '.($count === 1 ? 'it' : 'them').'.',
            FindingCode::ScanWarning => "Fix {$count} ".$this->plural($count, 'file').' EnvLens could not scan.',
            FindingCode::UnusedKey => "Remove {$count} unused ".$this->plural($count, 'key')." ({$keys}): <fg=cyan>php artisan env:cleanup --unused</>.",
            default => null,
        };

        return $step === null ? [] : [$priority => $step];
    }

    /**
     * What each code shown means.
     *
     * @param  array<string, list<Finding>>  $groups
     */
    private function legend(array $groups): void
    {
        $width = max(0, ...array_map('strlen', array_keys($groups)));

        $this->line('  <options=bold>What the codes mean</>');

        foreach ($groups as $code => $findings) {
            $color = $this->color($findings[0]->severity());
            $this->line("  <fg={$color}>".str_pad($code, $width).'</>  <fg=gray>'.FindingCode::from($code)->meaning().'</>');
        }
    }

    /**
     * Each group under a severity badge, one line per finding. Info groups are counted
     * instead of listed unless -v.
     *
     * @param  array<string, list<Finding>>  $groups
     */
    private function findings(array $groups): void
    {
        foreach ($groups as $code => $findings) {
            $severity = $findings[0]->severity();
            $count = count($findings);
            $badge = match ($severity) {
                Severity::Error => 'ERROR',
                Severity::Warning => 'WARN',
                Severity::Info => 'INFO',
            };
            $color = $this->color($severity);

            render(<<<HTML
                <div class="mx-2 mt-1">
                    <span class="px-1 bg-{$color} text-black font-bold">{$badge}</span>
                    <span class="ml-1 font-bold">{$code}</span>
                    <span class="ml-1 text-gray">({$count})</span>
                </div>
            HTML);

            if ($severity === Severity::Info && ! $this->output->isVerbose()) {
                $this->line("  <fg=gray>{$count} ".$this->plural($count, 'finding').' (run with -v to list)</>');

                continue;
            }

            foreach ($findings as $finding) {
                $this->item($finding);
            }
        }

        $this->newLine();
    }

    private function item(Finding $finding): void
    {
        $subject = $finding->key ?? match ($finding->code) {
            FindingCode::Syntax => $this->label(null, $finding->file).':'.$finding->line,
            FindingCode::DynamicKey => $finding->file.':'.$finding->line,
            default => null,
        };

        if ($subject === null || $finding->detail === null) {
            $this->line('  '.($subject ?? $finding->message).($subject === null && $finding->detail !== null ? "\n  <fg=gray>{$finding->detail}</>" : ''));

            return;
        }

        $this->components->twoColumnDetail($subject, '<fg=gray>'.$this->shorten($finding->detail).'</>');
    }

    /** A long list of config paths becomes its first path and a count, so the line fits. */
    private function shorten(string $detail): string
    {
        $parts = explode(', ', $detail);

        return count($parts) > 1 && strlen($detail) > 45 ? $parts[0].', +'.(count($parts) - 1).' more' : $detail;
    }

    /**
     * Up to three names, then "+N more".
     *
     * @param  list<string>  $names
     */
    private function names(array $names): string
    {
        $names = array_values(array_unique($names));
        $shown = implode(', ', array_slice($names, 0, 3));

        return count($names) > 3 ? $shown.', +'.(count($names) - 3).' more' : $shown;
    }

    private function label(?EnvFile $file, ?string $path = null): string
    {
        $path = $file !== null ? $file->path() : $path;

        return $path === null ? '.env' : basename($path);
    }

    private function color(Severity $severity): string
    {
        return match ($severity) {
            Severity::Error => 'red',
            Severity::Warning => 'yellow',
            Severity::Info => 'gray',
        };
    }

    private static function rank(Severity $severity): int
    {
        return match ($severity) {
            Severity::Error => 0,
            Severity::Warning => 1,
            Severity::Info => 2,
        };
    }

    private function plural(int $count, string $word): string
    {
        return $count === 1 ? $word : $word.'s';
    }
}
