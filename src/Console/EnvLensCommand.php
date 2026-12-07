<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console;

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\EnvLens;
use Touhidurabir\EnvLens\Exceptions\EnvFileNotFound;
use Touhidurabir\EnvLens\Exceptions\ProductionGuardException;
use Touhidurabir\EnvLens\Exceptions\UnsafeBackupDirectory;
use Touhidurabir\EnvLens\Scanning\UsageIndex;
use Touhidurabir\EnvLens\Scanning\UsageScanner;
use Touhidurabir\EnvLens\Support\Terminal;

abstract class EnvLensCommand extends Command
{
    /** The real output while text output is muted for --json (see muteForJson()). */
    private ?OutputStyle $jsonOutput = null;

    final public function handle(): int
    {
        // Artisan::call() reuses the command object, so nothing may carry over from an earlier run.
        $this->jsonOutput = null;

        try {
            $path = $this->input->hasOption('path') ? $this->option('path') : null;

            // realpath() too: is_dir() also takes a stream URL (file://...), which the path checks can't follow.
            if (is_string($path) && $path !== '' && (! is_dir($path) || realpath($path) === false)) {
                return $this->failure('missing-path', "Path not found: {$path}", 2);
            }

            // With no terminal (a git hook, a pipeline, a web request) nobody can answer a question.
            if (! $this->hasTerminal()) {
                $this->input->setInteractive(false);
            }

            return $this->perform();
        } catch (EnvFileNotFound $e) {
            return $this->failure('missing-file', $e->getMessage(), 2);
        } catch (ProductionGuardException $e) {
            return $this->failure('production', $e->getMessage(), 1);
        } catch (UnsafeBackupDirectory $e) {
            $hint = $this->input->hasOption('no-backup') ? ' A person at a terminal can also use --no-backup for one run.' : '';

            return $this->failure('write-failed', $e->getMessage().$hint, 1);
        } catch (RuntimeException $e) {
            // Write failures (EnvWriter) leave the original file untouched.
            return $this->failure('write-failed', $e->getMessage(), 1);
        }
    }

    abstract protected function perform(): int;

    /** An error caught here: JSON for --json callers (text output may be muted), else an error line. */
    private function failure(string $code, string $message, int $exit): int
    {
        if ($this->wantsJson()) {
            return $this->jsonError((string) $this->getName(), $code, $message, $exit);
        }

        $this->error($message);

        return $exit;
    }

    private function hasTerminal(): bool
    {
        return $this->laravel->make(Terminal::class)->attached();
    }

    protected function lens(): EnvLens
    {
        return $this->laravel->make(EnvLens::class);
    }

    protected function basePath(): string
    {
        $path = $this->input->hasOption('path') ? $this->option('path') : null;

        if (! is_string($path) || $path === '') {
            return realpath(base_path()) ?: base_path();
        }

        return realpath($path) ?: $path;
    }

    protected function envFile(string $relative, bool $mustExist = true): EnvFile
    {
        $path = $this->resolve($relative);

        if (! is_file($path)) {
            if ($mustExist) {
                throw EnvFileNotFound::at($relative);
            }

            return EnvFile::fromString('', $path);
        }

        return EnvFile::fromPath($path);
    }

    /** config('envlens.files.source'), default `.env`. */
    protected function sourceName(): string
    {
        return $this->configString('envlens.files.source', '.env');
    }

    /** config('envlens.files.example'), default `.env.example`. */
    protected function exampleName(): string
    {
        return $this->configString('envlens.files.example', '.env.example');
    }

    /** The argument's value, or $default when it was not given. */
    protected function stringArgument(string $name, string $default): string
    {
        $value = $this->argument($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /** The project's example file (envlens.files.example), or null when it does not exist. */
    protected function exampleFile(): ?EnvFile
    {
        $file = $this->envFile($this->exampleName(), false);

        return $file->path() !== null && is_file($file->path()) ? $file : null;
    }

    /** `.env`, `.env.*`, `*.env`, or the configured source and example names, so no other file can be written. */
    protected function isEnvFileName(string $path): bool
    {
        $name = basename(str_replace('\\', '/', $path));

        return preg_match('/^\.env(\..+)?$|.\.env$/i', $name) === 1
            || in_array($name, [basename($this->sourceName()), basename($this->exampleName())], true);
    }

    protected function refuseFileName(string $name): int
    {
        return $this->refuseWith((string) $this->getName(), 'not-env-file', "{$name} is not an env file. {$this->getName()} writes .env, .env.* and *.env files only.", 2);
    }

    /** True when $path is an app's own env file (envlens.files.source), which production never writes. */
    protected function isLiveEnv(string $path): bool
    {
        foreach ($this->projectsOf($path) as $project) {
            if ($this->isSourceOf($project, $path)) {
                return true;
            }
        }

        return $this->isLooseProductionFile($path);
    }

    /** True when $path is the env file (envlens.files.source) of the project in $project. */
    protected function isSourceOf(string $project, string $path): bool
    {
        return strcasecmp(self::canonical($path), self::canonical($this->resolve($this->sourceName(), $project))) === 0;
    }

    /** Whether $path is a production file: here, in the running app, in the project it belongs to, or by itself. */
    protected function touchesProduction(string $path): bool
    {
        foreach ($this->projectsOf($path) as $project) {
            if ($this->lens()->guard()->isProduction($project)) {
                return true;
            }
        }

        return $this->isLooseProductionFile($path);
    }

    /**
     * A file whose own APP_ENV is production and that is not in the app at --path: an app's .env may be a link to it,
     * which can't be seen from here. In a local app such a file is a template (.env.production) or docker/.env.
     */
    private function isLooseProductionFile(string $path): bool
    {
        $file = self::canonical($path);

        return ! $this->isInApp(dirname($file)) && $this->lens()->guard()->isProductionFile($file);
    }

    /** True when --path is an app and $folder is in it. */
    private function isInApp(string $folder): bool
    {
        $base = rtrim(str_replace('\\', '/', $this->basePath()), '/').'/';

        return str_starts_with(str_replace('\\', '/', $folder).'/', $base) && self::isApp($this->basePath());
    }

    /** For a production refusal: names the env file that decided it, unless it is the project's own. */
    protected function becauseOf(string $path): string
    {
        foreach ($this->projectsOf($path) as $project) {
            $source = $this->resolve($this->sourceName(), $project);

            if ($this->lens()->guard()->isProductionFile($source)) {
                return $project === $this->basePath() ? '' : ' Production because of '.str_replace('\\', '/', $source).'.';
            }
        }

        return $this->isLooseProductionFile($path) ? " Production because of {$path}." : '';
    }

    /** The env:set command a person can paste to change $key in the env file at $path. */
    protected function setCommandFor(string $key, string $path): string
    {
        // Where the file really is, but a linked .env stays with its app.
        $path = is_link($path) && basename($path) !== basename($this->sourceName())
            ? self::canonical($path)
            : (realpath(dirname($path)) ?: dirname($path)).'/'.basename($path);
        $inside = $this->relativePath($path);
        $project = $this->stringOption('path');

        if ($inside === $path) {
            [$project, $inside] = [dirname($path), basename($path)];
        }

        $quote = static fn (string $value): string => preg_match('#^[\w./:\\\\-]+$#D', $value) === 1 ? $value : escapeshellarg($value);

        return "php artisan env:set {$key} --force"
            .($inside === $this->sourceName() ? '' : ' --file='.$quote($inside))
            .($project === '' ? '' : ' --path='.$quote($project));
    }

    /**
     * The projects that decide how $path is treated: --path, the running app, every app folder above the file, and
     * the file's own folder unless --path is an app that contains it. So no --path, above or below an app, hides it.
     *
     * @return list<string>
     */
    private function projectsOf(string $path): array
    {
        $projects = [$this->basePath(), base_path()];

        foreach (self::placesOf($path) as $place) {
            $folder = str_replace('\\', '/', realpath(dirname($place)) ?: dirname($place));

            // A nested docker/.env is not an app's own; a folder that only holds several apps says nothing about them.
            if (! $this->isInApp($folder)) {
                $projects[] = $folder;
            }

            // Also as written: a linked folder in an app leads out of it.
            array_push($projects, ...$this->appsAbove($folder), ...$this->appsAbove(str_replace('\\', '/', dirname($place))));
        }

        return array_values(array_unique($projects));
    }

    /**
     * $folder and the folders above it that are apps, or that hold an env file outside the app at --path.
     *
     * @return list<string>
     */
    private function appsAbove(string $folder): array
    {
        $apps = self::isApp($folder) ? [$folder] : [];

        while (($above = dirname($folder)) !== $folder) {
            $folder = $above;

            if (self::isApp($folder) || (! $this->isInApp($folder) && @is_file($this->resolve($this->sourceName(), $folder)))) {
                $apps[] = $folder;
            }
        }

        return $apps;
    }

    /**
     * $path and, when it is a link, every link on the way and the file it leads to: an app's .env may be a link to a
     * file elsewhere with another name.
     *
     * @return list<string>
     */
    private static function placesOf(string $path): array
    {
        $path = rtrim($path, '/\\');
        $places = [self::canonical($path), $path];

        // The OS gives up on longer chains too.
        for ($hop = 0; $hop < 40 && is_link($path); $hop++) {
            $target = (string) readlink($path);
            $path = UsageScanner::isAbsolute($target) ? $target : (realpath(dirname($path)) ?: dirname($path)).'/'.$target;
            $places[] = $path;
        }

        return $places;
    }

    private static function isApp(string $folder): bool
    {
        return @is_file($folder.'/artisan') || @is_file($folder.'/composer.json');
    }

    /**
     * The same spelling for the same file, even when it doesn't exist yet (`./.env`, `app/../.env`). Compared
     * ignoring case, because `.ENV` is `.env` on some filesystems and refusing it on others does no harm.
     */
    private static function canonical(string $path): string
    {
        $path = rtrim($path, '/\\');
        $real = @realpath($path);

        if ($real !== false) {
            return $real;
        }

        $segments = [];
        foreach (preg_split('#[/\\\\]+#', $path) ?: [] as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }

        $directory = implode('/', array_slice($segments, 0, -1));
        $realDirectory = @realpath($directory === '' ? '/' : $directory);

        return ($realDirectory !== false ? $realDirectory : $directory).'/'.end($segments);
    }

    /** $path relative to the project base path when it is inside it, with `/` separators on every OS. */
    protected function relativePath(string $path): string
    {
        $base = $this->basePath();

        $rest = substr($path, strlen($base));

        if (! str_starts_with($path, $base) || ! in_array($rest[0] ?? '', ['/', '\\'], true)) {
            return $path;
        }

        return str_replace('\\', '/', ltrim($rest, '/\\'));
    }

    /** Backup directory (envlens.write.backup_path) resolved against the project base path. */
    protected function backupDir(): string
    {
        return $this->resolve($this->configString('envlens.write.backup_path', 'storage/envlens/backups'));
    }

    /** Write an env file, with a backup unless --no-backup was given (see refusesNoBackup(), confirmsNoBackup()). */
    protected function writeEnv(string $path, EnvFile $file): ?string
    {
        return $this->lens()->writer()->write($path, $file, $this->backupDir(), ! (bool) $this->option('no-backup'));
    }

    /** Whether changing an existing env file in this run leaves a backup. */
    protected function makesBackup(): bool
    {
        return ! (bool) $this->option('no-backup') && (bool) config('envlens.write.backup', true);
    }

    /**
     * True when --no-backup is given but nobody is there to confirm it: for an agent or a script the backup is the
     * only way back. A dry run writes nothing, so it is allowed.
     */
    protected function refusesNoBackup(): bool
    {
        return (bool) $this->option('no-backup') && ! (bool) $this->option('dry-run') && ! $this->input->isInteractive();
    }

    protected function refuseNoBackup(): int
    {
        return $this->refuseWith((string) $this->getName(), 'no-backup', 'Refusing to write without a backup: --no-backup needs a person at a terminal to confirm it. Leave it out, or ask the user to run the command themselves.');
    }

    /** With --no-backup, asks before $names are written, whatever --force says. True when the write may go on. */
    protected function confirmsNoBackup(string $names): bool
    {
        return ! (bool) $this->option('no-backup')
            || $this->confirm("No backup will be made, and the current contents of {$names} can't be recovered. Continue?", false);
    }

    /** Whether to scan every vendor package and report framework usage in full (--vendor). */
    protected function includesVendor(): bool
    {
        return $this->input->hasOption('vendor') && (bool) $this->option('vendor');
    }

    protected function index(bool $printWarnings = true): UsageIndex
    {
        $index = $this->lens()->usages($this->basePath(), $this->includesVendor());

        if ($printWarnings && ! $this->wantsJson()) {
            foreach ($index->warnings() as $warning) {
                $this->warn($warning);
            }
        }

        return $index;
    }

    /**
     * For commands whose --json was added to a text report: no prompts, and everything but json()/jsonError()
     * goes nowhere, so the output is one JSON document.
     */
    protected function muteForJson(): void
    {
        if (! $this->wantsJson() || $this->jsonOutput !== null) {
            return;
        }

        $this->input->setInteractive(false);
        $this->jsonOutput = $this->output;
        $this->output = new OutputStyle($this->input, new NullOutput);
        $this->components = $this->laravel->make(Factory::class, ['output' => $this->output]);
    }

    /** A refusal: a JSON error with --json, otherwise the message as an error line. */
    protected function refuseWith(string $command, string $code, string $message, int $exit = 1): int
    {
        if ($this->wantsJson()) {
            return $this->jsonError($command, $code, $message, $exit);
        }

        $this->error($message);

        return $exit;
    }

    protected function json(string $command, mixed $data, int $exit = 0): int
    {
        ($this->jsonOutput ?? $this->output)->writeln((string) json_encode(
            ['schema' => 1, 'command' => $command, 'data' => $data],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));

        return $exit;
    }

    /** A refusal for --json callers: the same envelope as json(), with an error instead of data. */
    protected function jsonError(string $command, string $code, string $message, int $exit = 1): int
    {
        ($this->jsonOutput ?? $this->output)->writeln((string) json_encode(
            ['schema' => 1, 'command' => $command, 'error' => ['code' => $code, 'message' => $message]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));

        return $exit;
    }

    /** @throws ProductionGuardException when one of the env files is a production one; handle() reports it. */
    protected function refuseInProduction(string $what, string ...$files): void
    {
        foreach ($files as $file) {
            if ($this->touchesProduction($this->resolve($file))) {
                throw ProductionGuardException::refusing($what, $this->becauseOf($this->resolve($file)));
            }
        }
    }

    protected function stringOption(string $name, string $default = ''): string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function wantsJson(): bool
    {
        return $this->input->hasOption('json') && (bool) $this->option('json');
    }

    private function configString(string $key, string $default): string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    protected function resolve(string $relative, ?string $base = null): string
    {
        $isAbsolute = str_starts_with($relative, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $relative) === 1;

        return $isAbsolute ? $relative : ($base ?? $this->basePath()).'/'.$relative;
    }
}
