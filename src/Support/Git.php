<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Factory;
use Throwable;

/**
 * Read-only questions to git about env files. Every command is an argument list (no shell). When git
 * is missing, the path is not in a work tree, or git refuses (exit 128, e.g. `safe.directory`), the
 * answer is null (or an empty list), and callers skip their git checks.
 */
final class Git
{
    /** Env files anywhere in the tree, except dependencies. */
    private const ENV_PATHSPECS = [
        ':(glob)**/.env',
        ':(glob)**/.env.*',
        ':(glob)**/*.env',
        ':(exclude,glob)**/vendor/**',
        ':(exclude,glob)**/node_modules/**',
    ];

    /** Larger objects are not env files anyone wrote by hand; they are skipped. */
    private const MAX_OBJECT_BYTES = 1048576;

    public function __construct(private readonly Factory $process) {}

    public function isRepository(string $base): bool
    {
        $result = $this->run($base, ['rev-parse', '--is-inside-work-tree']);

        return $result !== null && $result->successful() && trim($result->output()) === 'true';
    }

    /** Whether git tracks $path (relative to $base); null when git cannot answer. */
    public function isTracked(string $base, string $path): ?bool
    {
        $result = $this->run($base, ['ls-files', '-z', '--', $path]);

        return $result !== null && $result->successful() ? $result->output() !== '' : null;
    }

    /**
     * Whether git's ignore rules cover $path, even when it is tracked (`--no-index`: without it a
     * tracked file always counts as not ignored). Works for files that do not exist.
     */
    public function isIgnored(string $base, string $path): ?bool
    {
        $result = $this->run($base, ['check-ignore', '-q', '--no-index', '--', $path]);

        return match ($result?->exitCode()) {
            0 => true,
            1 => false,
            default => null,
        };
    }

    /**
     * Tracked env files (`.env`, `.env.*`, `*.env`) relative to $base, without encrypted ones.
     *
     * @return ?list<string>
     */
    public function trackedEnvFiles(string $base): ?array
    {
        $result = $this->run($base, ['ls-files', '-z', '--', ...self::ENV_PATHSPECS]);

        if ($result === null || ! $result->successful()) {
            return null;
        }

        $paths = array_filter(explode("\0", $result->output()), static fn (string $p): bool => $p !== '' && ! self::isEncrypted($p));

        return array_values($paths);
    }

    /**
     * Contents of objects in one `git cat-file --batch` call: `:path` is the staged version, a sha is
     * that blob. Missing and oversized objects are left out.
     *
     * @param  list<string>  $specs
     * @return array<string, string> spec => contents
     */
    public function read(string $base, array $specs): array
    {
        if ($specs === []) {
            return [];
        }

        $result = $this->run($base, ['cat-file', '--batch'], implode("\n", $specs)."\n");

        if ($result === null || ! $result->successful()) {
            return [];
        }

        $out = $result->output();
        $offset = 0;
        $contents = [];

        foreach ($specs as $spec) {
            $end = strpos($out, "\n", $offset);

            if ($end === false) {
                break;
            }

            $header = explode(' ', substr($out, $offset, $end - $offset));
            $offset = $end + 1;

            // "<sha> <type> <size>", or "<spec> missing" / "<spec> ambiguous".
            if (count($header) !== 3) {
                continue;
            }

            $size = (int) $header[2];

            if ($header[1] === 'blob' && $size <= self::MAX_OBJECT_BYTES) {
                $contents[$spec] = substr($out, $offset, $size);
            }

            $offset += $size + 1;
        }

        return $contents;
    }

    /**
     * Every added or modified version of an env file in any ref or reflog entry of this clone, newest
     * first. Merge commits are included (`-m`). Can take a while on a large repository, so it has no
     * timeout.
     *
     * @return ?list<array{commit: string, date: string, path: string, blob: string}>
     */
    public function history(string $base): ?array
    {
        $result = $this->run($base, [
            'log', '--all', '--reflog', '-m', '--full-history', '--no-renames', '--raw', '--no-abbrev', '-z',
            '--format=%x01%H %aI', '--', ...self::ENV_PATHSPECS,
        ], timeout: null);

        if ($result === null || ! $result->successful()) {
            return null;
        }

        $versions = [];

        foreach (explode("\x01", $result->output()) as $chunk) {
            $fields = explode("\0", ltrim($chunk));
            [$commit, $date] = array_pad(explode(' ', array_shift($fields), 2), 2, '');

            // The rest alternates ":<old mode> <new mode> <old sha> <new sha> <status>" and a path.
            for ($i = 0; $i + 1 < count($fields); $i += 2) {
                $meta = explode(' ', ltrim($fields[$i], "\n:"));
                $path = $fields[$i + 1];
                $blob = $meta[3] ?? '';

                if (count($meta) < 5 || $blob === '' || trim($blob, '0') === '' || self::isEncrypted($path)) {
                    continue;
                }

                $versions[] = ['commit' => $commit, 'date' => $date, 'path' => $path, 'blob' => $blob];
            }
        }

        return $versions;
    }

    /** A shallow clone (CI's default fetch-depth: 1) has only part of the history. */
    public function isShallow(string $base): bool
    {
        $result = $this->run($base, ['rev-parse', '--is-shallow-repository']);

        return $result !== null && trim($result->output()) === 'true';
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(string $base, array $arguments, ?string $input = null, ?int $timeout = 60): ?ProcessResult
    {
        try {
            $pending = $this->process->newPendingProcess()->path($base);
            $pending = $timeout === null ? $pending->forever() : $pending->timeout($timeout);

            if ($input !== null) {
                $pending = $pending->input($input);
            }

            return $pending->run(['git', ...$arguments]);
        } catch (Throwable) {
            return null;
        }
    }

    private static function isEncrypted(string $path): bool
    {
        return str_ends_with(strtolower($path), '.encrypted');
    }
}
