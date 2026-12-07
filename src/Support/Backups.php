<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use RuntimeException;
use Touhidurabir\EnvLens\Exceptions\UnsafeBackupDirectory;

/** A private copy of a file before EnvLens changes it, named `<basename>.<YmdHis>` in the backup directory. */
final class Backups
{
    /** How many backups of a file are kept when envlens.write.keep_backups is not set (a config published before it). */
    public const KEEP = 10;

    /** A copy of $path in $dir. Call prune() once the change it is for has been written. */
    public static function copy(string $path, string $dir): string
    {
        $dir = rtrim($dir, '/\\');
        self::prepare($dir);

        $backup = self::claim($path, $dir);

        if (! @copy($path, $backup)) {
            throw new RuntimeException("envlens: could not back up [{$path}].");
        }

        @chmod($backup, 0600);

        return $backup;
    }

    /**
     * Where the next backup of $path goes: `<basename>.<YmdHis>` in UTC (local time repeats an hour a year), or with `-N` after the last one of this second. A
     * name that pruning freed is not used again, since the newest backup would then look like the oldest.
     */
    private static function nextPath(string $path, string $dir): string
    {
        $name = basename($path).'.'.now('UTC')->format('YmdHis');
        $last = -1;

        // Ignoring case, because .ENV and .env are one file on some filesystems. Longer numbers are not ours.
        foreach (preg_grep('/^'.preg_quote($name, '/').'(-\d{1,9})?$/Di', @scandir($dir) ?: []) ?: [] as $taken) {
            $last = max($last, (int) substr($taken, strlen($name) + 1));
        }

        $path = $dir.'/'.$name.($last < 0 ? '' : '-'.++$last);

        // is_link() for a broken link, which a write would follow.
        while (file_exists($path) || is_link($path)) {
            $path = $dir.'/'.$name.'-'.++$last;
        }

        return $path;
    }

    /**
     * An empty, private file for the next backup of $path. It is created only if the name is still free, so commands
     * that run at the same time never share one.
     *
     * @throws RuntimeException
     */
    public static function claim(string $path, string $dir): string
    {
        for ($try = 0; $try < 100; $try++) {
            $backup = self::nextPath($path, $dir);
            $handle = @fopen($backup, 'x');

            if ($handle !== false) {
                fclose($handle);
                @chmod($backup, 0600);

                return $backup;
            }

            clearstatcache();

            if (! file_exists($backup) && ! is_link($backup)) {
                break;
            }
        }

        throw new RuntimeException("envlens: could not create a backup of [{$path}] in [{$dir}].");
    }

    public static function limit(): mixed
    {
        return config('envlens.write.keep_backups', self::KEEP);
    }

    /**
     * Remove the oldest backups of the file $backup is a copy of, so that $limit are left with $backup among them.
     * Anything but a positive number keeps them all. A backup that can't be removed is left: the write is done.
     */
    public static function prune(string $backup, mixed $limit): void
    {
        $limit = is_numeric($limit) ? (int) $limit : 0;
        $new = basename($backup);

        if ($limit < 1 || preg_match('/^(.+)\.\d{14}(?:-\d+)?$/D', $new, $m) !== 1) {
            return;
        }

        $dir = dirname($backup);
        $others = preg_grep('/^'.preg_quote($m[1], '/').'\.\d{14}(-\d+)?$/D', array_diff(@scandir($dir) ?: [], [$new])) ?: [];
        // By when they were made, then by name (natural order puts -10 after -2). Before 1.2 names were in local time.
        usort($others, static fn (string $a, string $b): int => [(int) @filemtime($dir.'/'.$b), strnatcmp($b, $a)] <=> [(int) @filemtime($dir.'/'.$a), 0]);

        foreach (array_slice($others, $limit - 1) as $old) {
            if (is_file($dir.'/'.$old)) {
                @unlink($dir.'/'.$old);
            }
        }
    }

    /**
     * Create $dir private (0700) with a `.gitignore` that ignores everything in it, or lock it again when it
     * exists. A link is refused: it could lead anywhere, such as a public folder. Its parents may be links, as
     * `storage` is on shared-file deploys. So is a directory the web can reach: a backup is a full copy of `.env`.
     *
     * @throws RuntimeException
     */
    public static function prepare(string $dir): void
    {
        if (is_link($dir)) {
            throw UnsafeBackupDirectory::link($dir);
        }

        self::refusePublic($dir);

        if (! is_dir($dir)) {
            if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new RuntimeException("envlens: could not create backup directory [{$dir}].");
            }

            // A link in public/ to a folder that did not exist until now leads here only from now on.
            self::refusePublic($dir);
        }

        // A configured folder that also holds other files keeps its mode: the app may need to read it.
        $others = preg_grep('/^\.{1,2}$|^\.gitignore$|\.\d{14}(-\d+)?$/D', @scandir($dir) ?: [], PREG_GREP_INVERT);

        if ($others === []) {
            @chmod($dir, 0700);
        }

        $ignore = $dir.'/.gitignore';

        if (! is_file($ignore) && @file_put_contents($ignore, "*\n!.gitignore\n") === false) {
            throw new RuntimeException("envlens: could not write [{$ignore}].");
        }
    }

    private static function refusePublic(string $dir): void
    {
        $public = self::publicPathTo($dir);

        if ($public !== null) {
            throw UnsafeBackupDirectory::public($dir, $public);
        }
    }

    /**
     * The public path that leads to $dir, or null: the public folder itself, anything directly in it (a link may
     * lead elsewhere), or a link in `filesystems.links`, made or not. Links deeper in the folder are not followed.
     */
    private static function publicPathTo(string $dir): ?string
    {
        $roots = [public_path()];

        // With --path the project is not the running app. Every one above counts: a web root may hold another.
        for ($project = dirname($dir); $project !== dirname($project); $project = dirname($project)) {
            if (@is_file($project.'/public/index.php')) {
                $roots[] = $project.'/public';
            }
        }

        $leads = [];
        foreach ($roots as $root) {
            $leads[] = [$root, $root];
            foreach (array_diff(@scandir($root) ?: [], ['.', '..']) as $entry) {
                $leads[] = [$root.'/'.$entry, $root.'/'.$entry];
            }
        }

        foreach ((array) config('filesystems.links') as $link => $target) {
            if (is_string($target) && $target !== '') {
                array_push($leads, [(string) $link, (string) $link], [(string) $link, $target]);
            }
        }

        $real = self::real($dir).'/';

        foreach ($leads as [$public, $target]) {
            $lead = self::real($target).'/';

            // Ignoring case: PUBLIC is public on macOS and Windows, and refusing it elsewhere does no harm.
            if (strncasecmp($real, $lead, strlen($lead)) === 0) {
                return str_replace('\\', '/', $public);
            }
        }

        return null;
    }

    /** realpath() with `/` separators, also for a path whose last parts don't exist yet. */
    private static function real(string $path): string
    {
        $rest = '';

        while (($real = @realpath($path)) === false && dirname($path) !== $path) {
            $rest = '/'.basename($path).$rest;
            $path = dirname($path);
        }

        return rtrim(str_replace('\\', '/', $real === false ? $path : $real), '/').$rest;
    }
}
