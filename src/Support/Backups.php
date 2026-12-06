<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use RuntimeException;

/** A private copy of a file before EnvLens changes it, named `<basename>.<YmdHis>` in the backup directory. */
final class Backups
{
    public static function copy(string $path, string $dir): string
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("envlens: could not create backup directory [{$dir}].");
        }

        if (! is_file($dir.'/.gitignore')) {
            @file_put_contents($dir.'/.gitignore', "*\n!.gitignore\n");
        }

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
}
