<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Factory;
use Throwable;

/**
 * Read-only questions to git about env files. Every command is an argument list (no shell), with the
 * repository's fsmonitor hook disabled, no pager and no lazy fetching, so auditing an untrusted checkout
 * runs nothing it configures. When git is missing, the path is not in a work tree, or git refuses
 * (exit 128, e.g. `safe.directory`), the answer is null (or an empty list), and callers skip their checks.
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

    /** Before every command: never run a repository-configured fsmonitor program, never page. */
    private const SAFE_OPTIONS = ['-c', 'core.fsmonitor=false', '--no-pager'];

    /** A full object name, SHA-1 or SHA-256. */
    private const OBJECT_ID = '/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/';

    public function __construct(private readonly Factory $process) {}

    public function isRepository(string $base): bool
    {
        $result = $this->run($base, ['rev-parse', '--is-inside-work-tree']);

        return $result !== null && $result->successful() && trim($result->output()) === 'true';
    }

    /** Whether git tracks $path (relative to $base); null when git cannot answer. */
    public function isTracked(string $base, string $path): ?bool
    {
        $result = $this->run($base, ['ls-files', '-z', '--', $path], literal: true);

        return $result !== null && $result->successful() ? $result->output() !== '' : null;
    }

    /**
     * Whether git's ignore rules cover $path, even when it is tracked (`--no-index`: without it a
     * tracked file always counts as not ignored). Works for files that do not exist.
     */
    public function isIgnored(string $base, string $path): ?bool
    {
        // check-ignore refuses literal mode; a leading "./" turns off pathspec magic the same way.
        $result = $this->run($base, ['check-ignore', '-q', '--no-index', '--', str_starts_with($path, ':') ? './'.$path : $path]);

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
     * Contents of objects: `:./path` is the staged version of a path relative to $base, a sha is that
     * blob. Sizes are checked first (`--batch-check`), so missing, non-blob and oversized objects are
     * left out without being read; the rest come from one `--batch` call. A spec with a newline is
     * dropped, since it would shift every later answer.
     *
     * @param  list<string>  $specs
     * @param  ?int  $timeout  seconds, or null for none (history can mean many objects)
     * @return array<string, string> spec => contents
     */
    public function read(string $base, array $specs, ?int $timeout = 60): array
    {
        $specs = array_values(array_filter($specs, static fn (string $spec): bool => $spec !== '' && ! str_contains($spec, "\n")));
        $check = $specs === [] ? null : $this->run($base, ['cat-file', '--batch-check'], implode("\n", $specs)."\n", $timeout);

        if ($check === null || ! $check->successful()) {
            return [];
        }

        // One answer line per spec, in order: "<id> <type> <size>", or "<spec> missing".
        $ids = [];
        foreach (explode("\n", rtrim($check->output(), "\n")) as $i => $line) {
            $header = explode(' ', $line);

            if (isset($specs[$i]) && count($header) === 3 && preg_match(self::OBJECT_ID, $header[0]) === 1
                && $header[1] === 'blob' && (int) $header[2] <= self::MAX_OBJECT_BYTES) {
                $ids[$specs[$i]] = $header[0];
            }
        }

        $blobs = $this->blobs($base, array_values(array_unique($ids)), $timeout);
        $contents = [];

        foreach ($ids as $spec => $id) {
            if (isset($blobs[$id])) {
                $contents[$spec] = $blobs[$id];
            }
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
            'log', '--all', '--reflog', '--root', '-m', '--full-history', '--no-renames', '--raw', '--no-abbrev', '-z',
            '--no-show-signature', '--format=%x01%H %aI', '--', ...self::ENV_PATHSPECS,
        ], timeout: null);

        if ($result === null || ! $result->successful()) {
            return null;
        }

        // Read NUL-separated tokens in order: a header token ("\x01<id> <date>") starts a commit, and each
        // ":<old mode> <new mode> <old id> <new id> <status>" token is followed by exactly one path token.
        // Paths are taken by position, so no file name can pose as a header or a record.
        $tokens = explode("\0", $result->output());
        $versions = [];
        $commit = '';
        $date = '';

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = ltrim($tokens[$i], "\n");

            if (preg_match('/^\x01([0-9a-f]{40}|[0-9a-f]{64}) (\S+)$/', $token, $header) === 1) {
                [, $commit, $date] = $header;

                continue;
            }

            if ($commit === '' || ! str_starts_with($token, ':') || $i + 1 >= $count) {
                continue;
            }

            $meta = explode(' ', substr($token, 1));
            $path = $tokens[++$i];
            $blob = $meta[3] ?? '';

            if (count($meta) !== 5 || preg_match(self::OBJECT_ID, $blob) !== 1 || trim($blob, '0') === '' || self::isEncrypted($path)) {
                continue;
            }

            $versions[] = ['commit' => $commit, 'date' => $date, 'path' => $path, 'blob' => $blob];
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
     * Blob contents by id, from one `git cat-file --batch` call. Every id is known to exist and to be
     * small (read() checked), so the output is a run of "<id> blob <size>" headers and contents.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function blobs(string $base, array $ids, ?int $timeout): array
    {
        $result = $ids === [] ? null : $this->run($base, ['cat-file', '--batch'], implode("\n", $ids)."\n", $timeout);

        if ($result === null || ! $result->successful()) {
            return [];
        }

        $out = $result->output();
        $offset = 0;
        $blobs = [];

        foreach ($ids as $id) {
            $end = strpos($out, "\n", $offset);
            $header = $end === false ? [] : explode(' ', substr($out, $offset, $end - $offset));

            if (count($header) !== 3 || $header[0] !== $id) {
                break;
            }

            $size = (int) $header[2];
            $blobs[$id] = substr($out, (int) $end + 1, $size);
            $offset = (int) $end + 1 + $size + 1;
        }

        return $blobs;
    }

    /**
     * @param  list<string>  $arguments
     * @param  bool  $literal  treat paths as plain names, not pathspec magic such as `:(exclude)`
     */
    private function run(string $base, array $arguments, ?string $input = null, ?int $timeout = 60, bool $literal = false): ?ProcessResult
    {
        try {
            $pending = $this->process->newPendingProcess()->path($base)->env([
                'GIT_NO_LAZY_FETCH' => '1',      // a partial clone must not fetch blobs from its remote
                'GIT_TERMINAL_PROMPT' => '0',
                'GIT_LITERAL_PATHSPECS' => $literal ? '1' : '0',
            ]);
            $pending = $timeout === null ? $pending->forever() : $pending->timeout($timeout);

            if ($input !== null) {
                $pending = $pending->input($input);
            }

            return $pending->run(['git', ...self::SAFE_OPTIONS, ...$arguments]);
        } catch (Throwable) {
            return null;
        }
    }

    private static function isEncrypted(string $path): bool
    {
        return str_ends_with(strtolower($path), '.encrypted');
    }
}
