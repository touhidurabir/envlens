<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Support;

use RuntimeException;
use stdClass;

/** Adds permission deny rules to a Claude Code settings file, keeping every other setting as it is. */
final class ClaudeSettings
{
    /**
     * Returns the backup path, or null when the file was created or already had every rule.
     *
     * @param  list<string>  $rules
     *
     * @throws RuntimeException when the file is not a JSON object with a list of deny rules; it is left untouched.
     */
    public function addDenyRules(string $path, array $rules, string $backupDir): ?string
    {
        if (is_link($path) || is_link(dirname($path))) {
            throw new RuntimeException("{$path} is a symlink; EnvLens does not write through links. Add the rules by hand.");
        }

        if (! is_file($path)) {
            $this->put($path, (object) ['permissions' => (object) ['deny' => $rules]]);

            return null;
        }

        // Objects, not arrays, so an empty {} stays {} when written back.
        $settings = json_decode((string) file_get_contents($path));
        $permissions = $settings instanceof stdClass ? ($settings->permissions ?? new stdClass) : null;
        $deny = $permissions instanceof stdClass ? ($permissions->deny ?? []) : null;

        if (! is_array($deny) || ! array_is_list($deny)) {
            throw new RuntimeException("{$path} is not valid JSON with a permissions.deny list; it was left untouched. Add the rules by hand.");
        }

        $missing = array_values(array_diff($rules, $deny));

        if ($missing === []) {
            return null;
        }

        /** @var stdClass $settings */
        /** @var stdClass $permissions */
        $permissions->deny = [...$deny, ...$missing];
        $settings->permissions = $permissions;
        $backup = Backups::copy($path, $backupDir);
        $this->put($path, $settings);
        Backups::prune($backup, Backups::limit());

        return $backup;
    }

    private function put(string $path, stdClass $settings): void
    {
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0777, true);
        }

        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false || @file_put_contents($path, $json."\n") === false) {
            throw new RuntimeException("envlens: could not write [{$path}].");
        }
    }
}
