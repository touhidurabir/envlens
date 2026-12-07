<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use RuntimeException;

/** A private copy of a file before EnvLens changes it, named `<basename>.<YmdHis>` in the backup directory. */
final class Backups
{
    public static function copy(string $path, string $dir): string
    {
        $dir = rtrim($dir, '/\\');
        self::prepare($dir);

        $base = $dir.'/'.basename($path).'.'.now()->format('YmdHis');
        $backup = $base;

        for ($n = 1; file_exists($backup); $n++) {
            $backup = $base.'-'.$n;
        }

        if (! @copy($path, $backup)) {
            throw new RuntimeException("envlens: could not back up [{$path}].");
        }

        @chmod($backup, 0600);

        return $backup;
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
            throw new RuntimeException("envlens: the backup directory [{$dir}] is a link; use a real directory (envlens.write.backup_path).");
        }

        $public = self::publicPathTo($dir);

        if ($public !== null) {
            throw new RuntimeException("envlens: the backup directory [{$dir}] can be reached from the web through [{$public}], so nothing was changed. Link only storage/app/public, or set envlens.write.backup_path to a folder outside it, and move any backups already there.");
        }

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("envlens: could not create backup directory [{$dir}].");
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

    /**
     * The public path that leads to $dir, or null: the public folder itself, anything directly in it (a link may
     * lead elsewhere), or a link in `filesystems.links`, made or not. Links deeper in the folder are not followed.
     */
    private static function publicPathTo(string $dir): ?string
    {
        $roots = [public_path()];

        // With --path the project is not the running app: the nearest folder with a public/index.php is.
        for ($project = dirname($dir); $project !== dirname($project); $project = dirname($project)) {
            if (is_file($project.'/public/index.php')) {
                $roots[] = $project.'/public';

                break;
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
            if (str_starts_with($real, self::real($target).'/')) {
                return str_replace('\\', '/', $public);
            }
        }

        return null;
    }

    /** realpath() with `/` separators, also for a path whose last parts don't exist yet. */
    private static function real(string $path): string
    {
        $rest = '';

        while (($real = realpath($path)) === false && dirname($path) !== $path) {
            $rest = '/'.basename($path).$rest;
            $path = dirname($path);
        }

        return rtrim(str_replace('\\', '/', $real === false ? $path : $real), '/').$rest;
    }
}
