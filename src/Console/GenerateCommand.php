<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console;

use Touhidurabir\EnvLens\Console\Concerns\RendersChanges;
use Touhidurabir\EnvLens\Console\Concerns\ReportsChangesAsJson;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Mutation\Change;
use Touhidurabir\EnvLens\Mutation\GeneratedEnv;
use Touhidurabir\EnvLens\Scanning\UsageIndex;

use function Termwind\render;
use function Termwind\renderUsing;

final class GenerateCommand extends EnvLensCommand
{
    use RendersChanges;
    use ReportsChangesAsJson;

    protected $signature = 'env:generate
        {target? : File to generate (default: envlens.files.example)}
        {--source= : Env file to read keys from (default: envlens.files.source)}
        {--with-values : Copy non-sensitive values from the source}
        {--no-defaults : Do not fill in literal defaults from config}
        {--dry-run : Show what would be written without writing}
        {--force : Overwrite an existing target without asking}
        {--no-backup : Write without a backup, after a confirmation (needs a person at a terminal)}
        {--json : Output JSON (the keys, not the file text), never prompt}
        {--path= : Project base path}';

    protected $description = 'Generate an example env file from a real one';

    protected function perform(): int
    {
        $this->muteForJson();

        if ($this->refusesNoBackup()) {
            return $this->refuseNoBackup();
        }

        $withValues = (bool) $this->option('with-values');
        $noDefaults = (bool) $this->option('no-defaults');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $targetName = $this->stringArgument('target', $this->exampleName());

        if (! $this->isEnvFileName($targetName)) {
            return $this->refuseFileName($targetName);
        }

        $production = $this->touchesProduction($this->resolve($targetName));

        if ($production && $withValues) {
            return $this->refuseWith('env:generate', 'production', 'Refusing to copy values in production.'.$this->becauseOf($this->resolve($targetName)));
        }

        $sourceName = $this->stringOption('source', $this->sourceName());

        if ($withValues && $this->touchesProduction($this->resolve($sourceName))) {
            return $this->refuseWith('env:generate', 'production', 'Refusing to copy values out of a production env file.');
        }

        $source = $this->envFile($sourceName);
        $target = $this->envFile($targetName, false);
        $targetPath = (string) $target->path();
        $exists = is_file($targetPath);
        $live = $this->isLiveEnv($targetPath);

        if (realpath($targetPath) !== false && realpath($targetPath) === realpath((string) $source->path())) {
            return $this->refuseWith('env:generate', 'same-file', 'Source and target are the same file.', 2);
        }

        if ($live && ! $dryRun) {
            // A generated file has no real values: writing it over the app's env file destroys every secret.
            if ($exists) {
                return $this->refuseWith('env:generate', 'live-file', "Refusing to overwrite {$targetName}: a generated file has no real values. Use env:sync {$sourceName} {$targetName} to add missing keys.");
            }

            if ($production) {
                return $this->refuseWith('env:generate', 'production', "Refusing to write {$targetName} in production.{$this->becauseOf($targetPath)}");
            }
        }

        if ($production && ! $dryRun && ! $force) {
            return $this->refuseWith('env:generate', 'force-required', 'Refusing to generate without --force in production.'.$this->becauseOf($targetPath));
        }

        $index = $this->index();
        $result = $this->lens()->generator()->generate($source, $index, $withValues, ! $noDefaults);

        // Termwind writes to stdout until told otherwise; send it through this command's output.
        renderUsing($this->output);

        $this->header($sourceName, $targetName, $result->keys, $exists, $dryRun);
        $this->changesTable($result->changes);
        $this->summary($result);

        if ($exists) {
            $this->overwriteWarning($target, $result, $targetName, $index);
        }

        if ($dryRun) {
            $this->newLine();

            return $this->generateJson($sourceName, $targetName, true, null, $result->changes);
        }

        if ($exists && ! $force) {
            if (! $this->input->isInteractive()) {
                return $this->refuseWith('env:generate', 'exists', "{$targetName} exists. Use --force to overwrite.");
            }

            if (! $this->confirm("{$targetName} exists. Overwrite?", false)) {
                $this->line('Tip: use env:sync to add only missing keys.');

                return 1;
            }
        }

        if ($exists && ! $this->confirmsNoBackup($targetName)) {
            $this->line('Aborted.');

            return 1;
        }

        $backup = $this->writeEnv($targetPath, $result->file);

        render(<<<HTML
            <div class="mx-2 mt-1">
                <span class="px-1 bg-green text-black font-bold">DONE</span>
                <span class="ml-1">Generated {$targetName} ({$result->keys} {$this->plural($result->keys, 'key')}).</span>
            </div>
        HTML);

        if ($backup !== null) {
            $this->line('  Backup: '.$this->relativePath($backup));
        }

        if (! $live) {
            $this->line("  <fg=gray>Review it before committing:</> git diff {$targetName}");
        }

        $this->newLine();

        return $this->generateJson($sourceName, $targetName, false, $backup ?? '', $result->changes);
    }

    /**
     * With --json, the result; otherwise exit 0. $backup: null when nothing was written, '' when written without
     * a backup.
     *
     * @param  list<Change>  $changes
     */
    private function generateJson(string $sourceName, string $targetName, bool $dryRun, ?string $backup, array $changes): int
    {
        if (! $this->wantsJson()) {
            return 0;
        }

        return $this->json('env:generate', [
            'source' => $sourceName,
            'target' => $targetName,
            'dry_run' => $dryRun,
            'written' => $backup !== null,
            'backup' => $backup === null || $backup === '' ? null : $this->relativePath($backup),
            'changes' => $this->changesJson($changes),
        ]);
    }

    private function header(string $sourceName, string $targetName, int $keys, bool $exists, bool $dryRun): void
    {
        $parts = ["{$keys} ".$this->plural($keys, 'key'), ($exists ? 'overwrites ' : 'creates ').$targetName];

        if ($dryRun) {
            $parts[] = '<fg=yellow>dry run, nothing written</>';
        }

        $this->newLine();
        $this->line("  Generating <fg=cyan>{$targetName}</> from <fg=cyan>{$sourceName}</> · ".implode(' · ', $parts));
        $this->newLine();
    }

    private function summary(GeneratedEnv $result): void
    {
        $this->newLine();
        $this->components->twoColumnDetail('<fg=green;options=bold>Summary</>');
        $this->components->twoColumnDetail('Keys written', (string) $result->keys);
        $this->valueCounts($result->changes);
        $this->components->twoColumnDetail('Commented-out values blanked', (string) $result->blankedComments);
        $this->components->twoColumnDetail(
            'Unparseable lines dropped',
            $result->droppedAt === [] ? '0' : '<fg=yellow>'.count($result->droppedAt).'</> ('.$this->plural(count($result->droppedAt), 'line').' '.implode(', ', $result->droppedAt).')',
        );
    }

    /** What overwriting throws away: keys only in the current file, and values the team set there. */
    private function overwriteWarning(EnvFile $target, GeneratedEnv $result, string $targetName, UsageIndex $index): void
    {
        $new = [];
        foreach ($result->changes as $change) {
            $new[$change->key] = $change;
        }

        $lost = array_values(array_filter($target->keys(), static fn (string $k): bool => ! isset($new[$k])));
        $replaced = count(array_filter(
            $target->keys(),
            static fn (string $k): bool => isset($new[$k]) && ! $target->isEmpty($k) && $target->get($k) !== $new[$k]->value,
        ));

        if ($lost === [] && $replaced === 0) {
            return;
        }

        $parts = [];
        if ($lost !== []) {
            $names = array_map(static fn (string $k): string => $index->isUsed($k) ? "{$k} <fg=red>(read by the app)</>" : $k, $lost);
            $parts[] = count($lost).' '.$this->plural(count($lost), 'key').' only in it ('.implode(', ', $names).')';
        }
        if ($replaced > 0) {
            $parts[] = "{$replaced} ".$this->plural($replaced, 'value').' set there';
        }

        $this->newLine();
        render(<<<HTML
            <div class="mx-2">
                <span class="px-1 bg-yellow text-black font-bold">WARN</span>
                <span class="ml-1">Overwriting {$targetName} loses:</span>
            </div>
        HTML);
        $this->line('  '.implode('; ', $parts).'.');
        $this->line('  <fg=gray>To add only missing keys instead:</> php artisan env:sync');
    }

    private function plural(int $count, string $word): string
    {
        return $count === 1 ? $word : $word.'s';
    }
}
