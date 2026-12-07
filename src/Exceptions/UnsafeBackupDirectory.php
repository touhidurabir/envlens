<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Exceptions;

use RuntimeException;

/** The backup directory would expose a copy of the file, so nothing was written. */
final class UnsafeBackupDirectory extends RuntimeException
{
    public static function link(string $dir): self
    {
        return new self("envlens: the backup directory [{$dir}] is a link; use a real directory (envlens.write.backup_path).");
    }

    public static function public(string $dir, string $public): self
    {
        return new self("envlens: the backup directory [{$dir}] can be reached from the web through [{$public}], so nothing was changed. Link only storage/app/public, or set envlens.write.backup_path to a folder outside it, and move any backups already there.");
    }
}
