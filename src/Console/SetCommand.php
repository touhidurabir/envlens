<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console;

use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Mutation\Change;
use Touhidurabir\EnvLens\Mutation\ChangeType;
use Touhidurabir\EnvLens\Mutation\KeySetter;
use Touhidurabir\EnvLens\Mutation\Plan;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

final class SetCommand extends EnvLensCommand
{
    protected $signature = 'env:set
        {key : The env key to set}
        {value? : The value (not for secrets: use the prompt or --stdin)}
        {--file= : Env file to write (default: envlens.files.source)}
        {--new : Allow a key nothing knows about yet}
        {--stdin : Read the value from standard input}
        {--sensitive : Treat the key as a secret for this run}
        {--dry-run : Show the change without writing}
        {--json : Output JSON, never prompt}
        {--force : Required for any write in production}
        {--path= : Project base path}';

    protected $description = 'Set one key in an env file, without exposing secrets';

    /** @var list<string> */
    private array $warnings = [];

    protected function perform(): int
    {
        if ($this->wantsJson()) {
            $this->input->setInteractive(false);
        }

        $key = $this->stringArgument('key', '');
        $fileName = $this->stringOption('file', $this->sourceName());
        $setter = $this->setter();

        if (! $setter->isValidName($key)) {
            return $this->refuse('invalid-key', "[{$key}] is not a valid env key name: use letters, digits, _ and . only.", 2);
        }

        $path = $this->resolve($fileName);

        if (! is_file($path)) {
            return $this->refuse('missing-file', "{$fileName} does not exist. Create it first, for example with php artisan env:generate {$fileName}.", 2);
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
        $value = $this->value($setter, $key, $current, $forced);

        if (is_int($value)) {
            return $value;
        }

        $secret = $setter->isSecret($key, $value, $current, $forced);

        if ($secret && $value !== '' && $this->isExample($path) && ! $this->lens()->sensitivity()->isPlaceholder($value)) {
            return $this->refuse('secret-in-example', "Refusing to write a real-looking secret for {$key} to {$fileName}, which is committed. Leave it empty there.");
        }

        $change = $setter->change($target, $key, $value);
        $dryRun = (bool) $this->option('dry-run');

        if ($change === null) {
            return $this->finish($key, $fileName, 'unchanged', $secret, $dryRun, null, []);
        }

        $added = $change->type === ChangeType::Add;

        if (! $added && ! $dryRun && $this->input->isInteractive()
            && ! $this->confirm($this->overwriteQuestion($key, $fileName, (string) $current, $value, $secret), true)) {
            return $this->refuse('cancelled', 'Nothing changed.');
        }

        $missing = $added ? array_map(fn (string $p): string => $this->relativePath($p), $setter->otherFiles($this->basePath(), $path, $key)) : [];

        if (is_file($this->basePath().'/bootstrap/cache/config.php')) {
            $this->warnings[] = 'Config is cached: run php artisan config:clear for the change to apply.';
        }

        $backup = null;

        if (! $dryRun) {
            $writer = $this->lens()->writer();
            $backup = $writer->write($path, $writer->apply($target, new Plan([$change])), $this->backupDir());
        }

        if (! $this->wantsJson()) {
            $this->report($change, $fileName, (string) $current, $secret, $dryRun);
        }

        return $this->finish($key, $fileName, $added ? 'added' : 'updated', $secret, $dryRun, $backup, $missing);
    }

    /** The value from the argument, --stdin or a prompt; an exit code when there is none to use. */
    private function value(KeySetter $setter, string $key, ?string $current, bool $forced): string|int
    {
        $argument = $this->argument('value');

        if ((bool) $this->option('stdin')) {
            if ($argument !== null) {
                return $this->refuse('usage', 'Give the value as an argument or with --stdin, not both.', 2);
            }

            if (defined('STDIN') && stream_isatty(STDIN)) {
                return $this->refuse('usage', '--stdin needs piped input, for example: op read ... | php artisan env:set KEY --stdin. Leave it out to type the value.', 2);
            }

            return preg_replace('/\r?\n\z/', '', $this->readStdin()) ?? '';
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

        $hidden = $setter->isSecret($key, '', $current, $forced);
        $answer = $hidden ? password("Value for {$key} (hidden)") : text("Value for {$key}");

        return $answer === '' ? $this->refuse('cancelled', 'No value entered; nothing changed.') : $answer;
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
            $line .= $secret ? ' (value hidden).' : ": {$this->shown($old)} → {$this->shown($new)}.";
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
        }

        if ($backup !== null) {
            $this->line('  Backup: '.$this->relativePath($backup));
        }

        foreach ($this->warnings as $warning) {
            $this->warn($warning);
        }

        if ($missing !== []) {
            $this->line('  <fg=gray>Not in '.implode(', ', $missing)." yet: add it with php artisan env:set {$key} --file=FILE, or php artisan env:sync.</>");
        }

        $this->newLine();

        return 0;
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
