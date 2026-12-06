<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Mutation;

use Throwable;
use Touhidurabir\EnvLens\Env\EnvEntryType;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Scanning\UsageIndex;
use Touhidurabir\EnvLens\Security\SensitivityDetector;

/** The decisions behind `env:set` that don't need a console: names, known keys, secrets, and the change. */
final class KeySetter
{
    public function __construct(private readonly SensitivityDetector $sensitivity) {}

    /** The key grammar EnvLexer (and phpdotenv) accept. */
    public function isValidName(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.]*$/D', $key) === 1;
    }

    /** In the target, in the example, or read by config or code (directly or through a dynamic env() call). */
    public function isKnown(string $key, EnvFile $target, ?EnvFile $example, UsageIndex $index): bool
    {
        return $target->has($key) || ($example?->has($key) ?? false) || $index->isUsed($key) || $index->isProtectedByDynamic($key);
    }

    /**
     * Line numbers of every assignment of $key, when there is more than one.
     *
     * @return list<int>
     */
    public function duplicateLines(EnvFile $file, string $key): array
    {
        $lines = [];

        foreach ($file->lines() as $line) {
            if ($line->type === EnvEntryType::Key && $line->key === $key) {
                $lines[] = $line->line;
            }
        }

        return count($lines) > 1 ? $lines : [];
    }

    /** An update when the key is there, an add when it isn't, null when the value would not change. */
    public function change(EnvFile $file, string $key, string $value): ?Change
    {
        if (! $file->has($key)) {
            return new Change(ChangeType::Add, $key, $value);
        }

        return $file->get($key) === $value ? null : new Change(ChangeType::Update, $key, $value);
    }

    /** A secret by name or by the new value, by the value it replaces, or because the user said so (--sensitive). */
    public function isSecret(string $key, string $value, ?string $current, bool $forced): bool
    {
        return $forced
            || $this->sensitivity->isSensitive($key, $value)
            || ($current !== null && $this->sensitivity->isSecretValue($current));
    }

    /**
     * The env files in $basePath (`.env`, `.env.*`) other than the target that lack $key, by name. Encrypted
     * files, symlinks, directories and files that can't be read are left out.
     *
     * @return list<string>
     */
    public function otherFiles(string $basePath, string $targetPath, string $key): array
    {
        $base = rtrim($basePath, '/\\');
        $target = realpath($targetPath) ?: $targetPath;
        $files = [];

        foreach ([...(glob($base.'/.env') ?: []), ...(glob($base.'/.env.*') ?: [])] as $path) {
            // A link could point anywhere, so it is never offered.
            if (! is_file($path) || is_link($path) || str_ends_with(strtolower($path), '.encrypted') || (realpath($path) ?: $path) === $target) {
                continue;
            }

            try {
                if (EnvFile::fromPath($path)->has($key)) {
                    continue;
                }
            } catch (Throwable) {
                continue;
            }

            // As glob gives it (the base path's own separators), so callers can make it relative to that base.
            $files[] = $path;
        }

        sort($files);

        return $files;
    }
}
