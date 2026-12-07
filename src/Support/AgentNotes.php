<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use RuntimeException;

/** EnvLens's block in an agent instructions file (CLAUDE.md, AGENTS.md), between markers so it can be updated. */
final class AgentNotes
{
    public const START = '<!-- envlens:start -->';

    public const END = '<!-- envlens:end -->';

    /** Returns the backup path, or null when the file was created or already current. */
    public function write(string $path, string $text, string $backupDir): ?string
    {
        if (is_link($path) || is_link(dirname($path))) {
            throw new RuntimeException("{$path} is a symlink; EnvLens does not write through links. Add the note by hand.");
        }

        $block = self::START."\n".rtrim($text, "\n")."\n".self::END;

        if (! is_file($path)) {
            $this->put($path, $block."\n");

            return null;
        }

        $current = (string) file_get_contents($path);
        $pattern = '/'.preg_quote(self::START, '/').'.*?'.preg_quote(self::END, '/').'/s';

        $updated = preg_match($pattern, $current) === 1
            ? (string) preg_replace_callback($pattern, static fn (): string => $block, $current, 1)
            : ($current === '' ? '' : rtrim($current, "\n")."\n\n").$block."\n";

        if ($updated === $current) {
            return null;
        }

        $backup = Backups::copy($path, $backupDir);
        $this->put($path, $updated);
        Backups::prune($backup, Backups::limit());

        return $backup;
    }

    private function put(string $path, string $contents): void
    {
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0777, true);
        }

        if (@file_put_contents($path, $contents) === false) {
            throw new RuntimeException("envlens: could not write [{$path}].");
        }
    }
}
