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
     * `storage` is on shared-file deploys.
     *
     * @throws RuntimeException
     */
    public static function prepare(string $dir): void
    {
        if (is_link($dir)) {
            throw new RuntimeException("envlens: the backup directory [{$dir}] is a link; use a real directory (envlens.write.backup_path).");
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
}
