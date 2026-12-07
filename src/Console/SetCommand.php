<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console;

use Touhidurabir\EnvLens\Console\Concerns\BuildsRulePlans;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Exceptions\InvalidRulesFile;
use Touhidurabir\EnvLens\Mutation\Change;
use Touhidurabir\EnvLens\Mutation\ChangeType;
use Touhidurabir\EnvLens\Mutation\KeySetter;
use Touhidurabir\EnvLens\Mutation\Plan;
use Touhidurabir\EnvLens\Validation\EnvValues;
use Touhidurabir\EnvLens\Validation\RuleSet;
use Touhidurabir\EnvLens\Validation\ValidationFailure;

use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

final class SetCommand extends EnvLensCommand
{
    use BuildsRulePlans;

    protected $signature = 'env:set
        {key : The env key to set}
        {value? : The value (not for secrets: use the prompt or --stdin)}
        {--file= : Env file to write (default: envlens.files.source)}
        {--new : Allow a key nothing knows about yet}
        {--stdin : Read the value from standard input}
        {--sensitive : Treat the key as a secret for this run}
        {--dry-run : Show the change without writing}
        {--no-backup : Write without a backup, after a confirmation (needs a person at a terminal)}
        {--json : Output JSON, never prompt}
        {--force : Required for any write in production}
        {--path= : Project base path}';

    protected $description = 'Set one key in an env file, without exposing secrets';

    /** @var list<string> */
    private array $warnings = [];

    protected function perform(): int
    {
        $this->warnings = [];

        if ($this->wantsJson()) {
            $this->input->setInteractive(false);
        }

        $key = $this->stringArgument('key', '');
        $fileName = $this->stringOption('file', $this->sourceName());
        $setter = $this->setter();

        if (! $setter->isValidName($key)) {
            return $this->refuse('invalid-key', 'That is not a valid env key name: use letters, digits, _ and . only (the value goes after the key, not after =).', 2);
        }

        $path = $this->resolve($fileName);
        $dryRun = (bool) $this->option('dry-run');

        if (! $this->isEnvFileName($path)) {
            return $this->refuse('not-env-file', "{$fileName} is not an env file. env:set writes .env, .env.* and *.env files only.", 2);
        }

        if (! is_file($path)) {
            return $this->refuse('missing-file', "{$fileName} does not exist. Create it first, for example with php artisan env:generate {$fileName}.", 2);
        }

        $base = realpath($this->basePath());
        $dir = realpath(dirname($path));
        // Through symlinks and `..`: env:set only edits files inside the project. The app's own env file may be a
        // link (shared-file deploys); it is judged by where the link sits, every other file by where it leads.
        $location = $this->isSourceOf($this->basePath(), $path) && $dir !== false ? $dir.DIRECTORY_SEPARATOR.basename($path) : realpath($path);

        if ($location === false || $base === false || ! str_starts_with($location, rtrim($base, '/\\').DIRECTORY_SEPARATOR)) {
            return $this->refuse('outside-project', "{$fileName} is outside the project; env:set only writes env files inside it.", 2);
        }

        $production = ! $dryRun && $this->writesToProduction($path);

        // Before anything prompts: nobody types a secret only to be refused.
        if ($production && ! $this->input->isInteractive()) {
            $file = ($fileName === $this->sourceName() ? '' : " --file={$fileName}")
                .($this->stringOption('path') === '' ? '' : " --path={$this->stringOption('path')}");

            return $this->refuse('production', "Refusing to change env files in production without a person at a terminal. Ask the user to run it themselves: php artisan env:set {$key} --force{$file}");
        }

        if ($production && ! (bool) $this->option('force')) {
            return $this->refuse('force-required', 'Refusing to change env files in production without --force.');
        }

        if ($this->refusesNoBackup()) {
            return $this->refuseNoBackup();
        }

        $target = EnvFile::fromPath($path);

        if ($target->syntaxErrors() !== []) {
            $line = $target->syntaxErrors()[0]->line;

            return $this->refuse('unparseable', "{$fileName} is not a valid env file (line {$line}). Fix it first; php artisan env:audit shows every problem.");
        }

        $duplicates = $setter->duplicateLines($target, $key);

        if ($duplicates !== []) {
            return $this->refuse('duplicate', "{$key} is defined more than once in {$fileName} (lines ".implode(', ', $duplicates).'). Remove the extra lines by hand first.');
        }

        $index = $this->index(false);
        $example = $this->exampleFile();

        if (! (bool) $this->option('new') && ! $setter->isKnown($key, $target, $example, $index)) {
            return $this->refuse('unknown-key', $this->unknownMessage($key, $fileName, $target, $example));
        }

        if ($key !== strtoupper($key)) {
            $this->warnings[] = "{$key}: env keys are usually uppercase.";
        }

        $current = $target->has($key) ? $target->get($key) : null;
        $forced = (bool) $this->option('sensitive');
        $value = $this->value($setter, $key, $current, $forced, $production && $this->isLiveEnv($path));

        if (is_int($value)) {
            return $value;
        }

        $secret = $setter->isSecret($key, $value, $current, $forced);

        if ($secret && $value !== '' && $this->isExample($path) && ! $this->lens()->sensitivity()->isPlaceholder($value)) {
            return $this->refuse('secret-in-example', "Refusing to write a real-looking secret for {$key} to {$fileName}, which is committed. Leave it empty there.");
        }

        $change = $setter->change($target, $key, $value);

        // "unchanged" would confirm a guessed secret, so a secret is always rewritten and reported as updated.
        if ($change === null && $secret) {
            $change = new Change(ChangeType::Update, $key, $value);
        }

        if ($change === null) {
            return $this->finish($key, $fileName, 'unchanged', $secret, $dryRun, null, []);
        }

        $added = $change->type === ChangeType::Add;
        $writer = $this->lens()->writer();
        $after = $writer->apply($target, new Plan([$change]));

        if (! $this->isExample($path)) {
            $failure = $this->ruleFailure($key, $after, $secret, $fileName);

            if (is_int($failure)) {
                return $failure;
            }
        }

        if ($production) {
            $question = $added
                ? "Add {$key} to {$fileName} ".($secret ? '(value hidden)' : "as {$this->shown($value)}").'?'
                : $this->overwriteQuestion($key, $fileName, (string) $current, $value, $secret);

            if (! $this->confirm($question.' This is production.', false)) {
                return $this->refuse('cancelled', 'Nothing changed.');
            }
        } elseif (! $added && ! $dryRun && $this->input->isInteractive()
            && ! $this->confirm($this->overwriteQuestion($key, $fileName, (string) $current, $value, $secret), true)) {
            return $this->refuse('cancelled', 'Nothing changed.');
        }

        if (! $dryRun && ! $this->confirmsNoBackup($fileName)) {
            return $this->refuse('cancelled', 'Nothing changed.');
        }

        $missing = $added ? array_map(fn (string $p): string => $this->relativePath($p), $setter->otherFiles($this->basePath(), $path, $key)) : [];

        if (is_file($this->basePath().'/bootstrap/cache/config.php')) {
            $this->warnings[] = 'Config is cached: run php artisan config:clear for the change to apply.';
        }

        $backup = null;

        if (! $dryRun) {
            $backup = $this->writeEnv($path, $after);
        }

        // Reported before the other files are offered, so a failure there can't hide what was written here.
        if (! $this->wantsJson()) {
            $this->report($change, $fileName, (string) $current, $secret, $dryRun);
            $this->details($backup);
        }

        if ($added && ! $dryRun && $this->input->isInteractive()) {
            $others = $this->offerOtherFiles($setter, $key, $value, $secret, $path, $production);

            if (is_int($others)) {
                return $others;
            }

            if ($others !== []) {
                $this->line("  Also added {$key} to ".implode(', ', $others).'.');
                $missing = array_values(array_diff($missing, $others));
            }
        }

        return $this->finish($key, $fileName, $added ? 'added' : 'updated', $secret, $dryRun, $backup, $missing);
    }

    /** The value from the argument, --stdin or a prompt; an exit code when there is none to use. */
    private function value(KeySetter $setter, string $key, ?string $current, bool $forced, bool $twice): string|int
    {
        $argument = $this->argument('value');

        if ((bool) $this->option('stdin')) {
            if ($argument !== null) {
                return $this->refuse('usage', 'Give the value as an argument or with --stdin, not both.', 2);
            }

            if (defined('STDIN') && stream_isatty(STDIN)) {
                return $this->refuse('usage', '--stdin needs piped input, for example: op read ... | php artisan env:set KEY --stdin. Leave it out to type the value.', 2);
            }

            $piped = preg_replace('/\r?\n\z/', '', $this->readStdin()) ?? '';

            // A failed `op read ... |` sends nothing; taking that as the value would wipe the key with exit 0.
            return $piped !== '' ? $piped : $this->refuse('no-value', "Nothing came in on --stdin, so {$key} was not changed. Check the command before the pipe. To clear it on purpose: php artisan env:set {$key} \"\"");
        }

        if (is_string($argument)) {
            if ($argument !== '' && $setter->isSecret($key, $argument, $current, $forced)) {
                return $this->refuse('secret-argument', "{$key} is a secret, so its value can't be given on the command line (it would end up in shell history and logs). Run php artisan env:set {$key} in a terminal to type it, or pipe it with --stdin.");
            }

            return $argument;
        }

        if (! $this->input->isInteractive()) {
            return $this->refuse('no-value', "No value given for {$key}. Ask the user to run php artisan env:set {$key} in a separate terminal and type the value there.");
        }

        if (! $setter->isSecret($key, '', $current, $forced)) {
            $answer = text("Value for {$key}");

            return $answer === '' ? $this->refuse('cancelled', 'No value entered; nothing changed.') : $answer;
        }

        return $this->secretPrompt("Value for {$key} (hidden)", $twice, false);
    }

    /**
     * A hidden prompt. A production secret for the app's own env file is typed twice, like a password change.
     * An empty answer cancels, unless $allowEmpty.
     */
    private function secretPrompt(string $label, bool $twice, bool $allowEmpty): string|int
    {
        for ($attempt = 1; $attempt <= ($twice ? 3 : 1); $attempt++) {
            $answer = password($label);

            if ($answer === '') {
                return $allowEmpty ? '' : $this->refuse('cancelled', 'No value entered; nothing changed.');
            }

            if (! $twice || password('Type it again to confirm') === $answer) {
                return $answer;
            }

            $this->warn('The two entries do not match.');
        }

        return $this->refuse('mismatch', 'The entries did not match three times; nothing changed.');
    }

    /**
     * After a new key is written: let the person add it to the project's other env files that lack it. Every
     * value is asked for and checked first; in production one confirmation covers them all; then each file is
     * written with its own backup. Returns the names written, or an exit code when it stops.
     *
     * @return list<string>|int
     */
    private function offerOtherFiles(KeySetter $setter, string $key, string $value, bool $secret, string $targetPath, bool $production): array|int
    {
        $byName = [];
        foreach ($setter->otherFiles($this->basePath(), $targetPath, $key) as $path) {
            if (EnvFile::fromPath($path)->syntaxErrors() === []) {
                $byName[$this->relativePath($path)] = $path;
            }
        }

        if ($byName === []) {
            return [];
        }

        // The example first, then the app's own env file, then the rest by name.
        uksort($byName, fn (string $a, string $b): int => [$this->rank($byName[$a]), $a] <=> [$this->rank($byName[$b]), $b]);
        $names = array_keys($byName);

        /** @var list<string> $chosen */
        $chosen = array_values(array_map(strval(...), multiselect("Also add {$key} to which files?", array_combine($names, $names), default: [])));
        $writer = $this->lens()->writer();
        $planned = [];

        foreach ($chosen as $name) {
            $path = $byName[$name];

            if ($this->isExample($path)) {
                $fileValue = $secret ? '' : ($this->confirm("Copy the value to {$name}?", false) ? $value : '');
            } else {
                $fileValue = $secret
                    ? $this->secretPrompt("Value for {$key} in {$name} (hidden)", $production && $this->isLiveEnv($path), true)
                    : text("Value for {$key} in {$name}", default: $value);

                if (is_int($fileValue)) {
                    return $fileValue;
                }
            }

            $after = $writer->apply(EnvFile::fromPath($path), new Plan([new Change(ChangeType::Add, $key, $fileValue)]));

            if (! $this->isExample($path)) {
                $failure = $this->ruleFailure($key, $after, $secret, $name);

                if (is_int($failure)) {
                    return $failure;
                }
            }

            $planned[$name] = [$path, $after];
        }

        if ($planned === []) {
            return [];
        }

        if ($production && ! $this->confirm("Add {$key} to ".implode(', ', array_keys($planned)).'? This is production.', false)) {
            return $this->refuse('cancelled', "{$key} was not added to the other files.");
        }

        if (! $this->confirmsNoBackup(implode(', ', array_keys($planned)))) {
            return $this->refuse('cancelled', "{$key} was not added to the other files.");
        }

        foreach ($planned as $name => [$path, $after]) {
            $backup = $this->writeEnv($path, $after);

            if ($backup !== null) {
                $this->line("  Backup of {$name}: ".$this->relativePath($backup));
            }
        }

        return array_keys($planned);
    }

    private function rank(string $path): int
    {
        return $this->isExample($path) ? 0 : ($this->isLiveEnv($path) ? 1 : 2);
    }

    /**
     * The env:validate rules for $key, run against the file as it would be after the change. A failing rule from
     * the rules file refuses (exit code); a failing inferred check is a warning (null).
     */
    private function ruleFailure(string $key, EnvFile $after, bool $secret, string $fileName): ?int
    {
        $rulesPath = $this->resolve(RuleSet::FILE);

        try {
            $set = is_file($rulesPath) ? RuleSet::fromFile($rulesPath) : new RuleSet;
            $values = EnvValues::fromFile($after);
            $plan = $this->rulePlan($set, is_file($rulesPath) ? RuleSet::FILE : null, $values);

            if (! isset($plan->rules[$key])) {
                return null;
            }

            $report = $this->lens()->validator()->validate($values, [$key => $plan->rules[$key]], $set->messages, array_values(array_intersect($plan->inferredKeys, [$key])));
        } catch (InvalidRulesFile $e) {
            return $this->refuse('rules-file', $e->getMessage(), 2);
        }

        foreach ($report->failures as $failure) {
            // The validator hides messages for keys it sees as secrets; --sensitive ones are hidden here too.
            $why = $secret || $failure->message === null ? implode(', ', $failure->rules) : $failure->message;

            if ($failure->source === ValidationFailure::INFERRED) {
                $this->warnings[] = "{$key} fails a check inferred from config ({$why}); php artisan env:validate --show-rules-only explains it.";

                continue;
            }

            return $this->refuse('rule-failed', "{$key} in {$fileName} fails the rule in ".RuleSet::FILE." ({$why}). Nothing changed there.");
        }

        return null;
    }

    private function readStdin(): string
    {
        return defined('STDIN') ? (string) stream_get_contents(STDIN) : '';
    }

    private function overwriteQuestion(string $key, string $fileName, string $old, string $new, bool $secret): string
    {
        return $secret
            ? "Change {$key} in {$fileName}? The current value will be replaced."
            : "Change {$key} in {$fileName} from {$this->shown($old)} to {$this->shown($new)}?";
    }

    private function report(Change $change, string $fileName, string $old, bool $secret, bool $dryRun): void
    {
        $key = $change->key;
        $new = (string) $change->value;
        $prefix = $dryRun ? 'Would ' : '';

        if ($change->type === ChangeType::Add) {
            $line = $dryRun ? "Would add {$key} to {$fileName}" : "Added {$key} to {$fileName}";
            $line .= $secret ? ' (value hidden).' : ": {$this->shown($new)}.";
        } else {
            $line = ($dryRun ? "{$prefix}update" : 'Updated')." {$key} in {$fileName}";
            // The old value may be a secret the detector misses; only a person at a terminal sees it in full.
            $before = $this->input->isInteractive() ? $this->shown($old) : $this->lens()->sensitivity()->mask($old);
            $line .= $secret ? ' (value hidden).' : ": {$before} → {$this->shown($new)}.";
        }

        $this->newLine();
        $this->line('  '.$line.($dryRun ? ' <fg=yellow>Dry run, nothing written.</>' : ''));
    }

    /**
     * @param  list<string>  $missing
     */
    private function finish(string $key, string $fileName, string $action, bool $secret, bool $dryRun, ?string $backup, array $missing): int
    {
        if ($this->wantsJson()) {
            return $this->json('env:set', [
                'key' => $key,
                'file' => $fileName,
                'action' => $action,
                'sensitive' => $secret,
                'dry_run' => $dryRun,
                'backup' => $backup === null ? null : $this->relativePath($backup),
                'warnings' => $this->warnings,
                'missing_in' => $missing,
            ]);
        }

        if ($action === 'unchanged') {
            $this->info("{$key} in {$fileName} already has that value; nothing changed.");
            $this->details(null);
        }

        if ($missing !== []) {
            $this->line('  <fg=gray>Not in '.implode(', ', $missing)." yet: add it with php artisan env:set {$key} --file=FILE, or php artisan env:sync.</>");
        }

        $this->newLine();

        return 0;
    }

    private function details(?string $backup): void
    {
        if ($backup !== null) {
            $this->line('  Backup: '.$this->relativePath($backup));
        }

        foreach ($this->warnings as $warning) {
            $this->warn($warning);
        }
    }

    private function refuse(string $code, string $message, int $exit = 1): int
    {
        if ($this->wantsJson()) {
            return $this->jsonError('env:set', $code, $message, $exit);
        }

        $this->error($message);

        return $exit;
    }

    private function unknownMessage(string $key, string $fileName, EnvFile $target, ?EnvFile $example): string
    {
        $files = [$fileName => $target] + ($example === null ? [] : [$this->exampleName() => $example]);
        $suggestions = $this->lens()->analyzer()->suggestions($key, $this->index(false), $files);
        $hint = $suggestions === [] ? '' : ' Did you mean '.implode(', ', $suggestions).'?';

        return "{$key} is not in {$fileName}, the example file, or the app's config or code.{$hint} If it is a new key, add --new.";
    }

    /** `.env`, `.env.*`, `*.env`, or the configured source and example names, so env:set can't edit other files. */
    private function isEnvFileName(string $path): bool
    {
        $name = basename(str_replace('\\', '/', $path));

        return preg_match('/^\.env(\..+)?$|.\.env$/i', $name) === 1
            || in_array($name, [basename($this->sourceName()), basename($this->exampleName())], true);
    }

    private function isExample(string $path): bool
    {
        $example = realpath($this->resolve($this->exampleName()));

        return $example !== false && realpath($path) === $example;
    }

    private function shown(string $value): string
    {
        return $value === '' ? '(empty)' : $value;
    }

    private function setter(): KeySetter
    {
        return new KeySetter($this->lens()->sensitivity());
    }
}
