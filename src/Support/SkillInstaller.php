<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use Illuminate\Filesystem\Filesystem;

/**
 * Copies the shipped agent skill into a project for agents Laravel Boost does not manage. The copy records a hash
 * of its body, so a later run can tell an old copy it wrote (replace it) from one the user edited (keep it).
 */
final class SkillInstaller
{
    public const SHIPPED = __DIR__.'/../../resources/boost/skills/envlens/SKILL.md';

    /** The always-loaded note (Boost's guideline for this package). */
    public const GUIDELINE = __DIR__.'/../../resources/boost/guidelines/core.blade.php';

    /** Agent => skills directory, relative to the project (Boost's defaults). */
    public const AGENTS = ['claude' => '.claude/skills', 'codex' => '.agents/skills', 'cursor' => '.cursor/skills'];

    public function __construct(private readonly Filesystem $files) {}

    /** @return list<string> */
    public function detect(string $basePath): array
    {
        $markers = [
            'claude' => ['.claude', 'CLAUDE.md'],
            'codex' => ['.agents', 'AGENTS.md'],
            'cursor' => ['.cursor'],
        ];

        return array_keys(array_filter($markers, static fn (array $paths): bool => array_filter(
            $paths,
            static fn (string $p): bool => file_exists($basePath.'/'.$p),
        ) !== []));
    }

    public function boostInstalled(string $basePath): bool
    {
        $installed = json_decode((string) @file_get_contents($basePath.'/vendor/composer/installed.json'), true);
        $packages = is_array($installed) ? ($installed['packages'] ?? $installed) : [];

        foreach (is_array($packages) ? $packages : [] as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'laravel/boost') {
                return true;
            }
        }

        return false;
    }

    /** The skill file for $agent, relative to the project. */
    public function target(string $agent): string
    {
        return self::AGENTS[$agent].'/envlens/SKILL.md';
    }

    /**
     * With $force, a copy the user edited is backed up to $backupDir first ('replaced-edited').
     *
     * A symlink anywhere on the way ('skipped-link') could send the write outside the project, so nothing is written.
     *
     * @return 'created'|'updated'|'unchanged'|'skipped-edited'|'replaced-edited'|'skipped-link'
     */
    public function install(string $basePath, string $agent, bool $force, ?string $backupDir = null): string
    {
        $walked = $basePath;
        foreach (explode('/', $this->target($agent)) as $segment) {
            $walked .= '/'.$segment;

            if (is_link($walked)) {
                return 'skipped-link';
            }
        }

        $edited = false;
        $backup = null;
        $path = $basePath.'/'.$this->target($agent);
        $shipped = (string) file_get_contents(self::SHIPPED);
        [, $body] = self::split($shipped);

        if (is_file($path)) {
            [$frontMatter, $existing] = self::split((string) file_get_contents($path));

            if ($existing === $body) {
                return 'unchanged';
            }

            $recorded = preg_match('/^\s*envlens-hash:\s*([0-9a-f]{64})\s*$/m', $frontMatter, $m) === 1 ? $m[1] : null;

            $edited = $recorded !== hash('sha256', $existing);

            if ($edited && ! $force) {
                return 'skipped-edited';
            }

            if ($edited) {
                $backup = Backups::copy($path, $backupDir ?? dirname($path));
            }
        }

        $created = ! is_file($path);
        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->put($path, (string) preg_replace('/^metadata:\n/m', "metadata:\n  envlens-hash: ".hash('sha256', $body)."\n", $shipped, 1));

        if ($backup !== null) {
            Backups::prune($backup, Backups::limit());
        }

        return $created ? 'created' : ($edited ? 'replaced-edited' : 'updated');
    }

    /** @return array{0: string, 1: string} front matter (with its fences) and body */
    private static function split(string $contents): array
    {
        $contents = str_replace("\r\n", "\n", $contents);

        return preg_match('/\A(---\n.*?\n---\n)(.*)\z/s', $contents, $m) === 1 ? [$m[1], $m[2]] : ['', $contents];
    }
}
