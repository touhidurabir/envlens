<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console;

use RuntimeException;
use Touhidurabir\EnvLens\Support\AgentNotes;
use Touhidurabir\EnvLens\Support\ClaudeSettings;
use Touhidurabir\EnvLens\Support\SkillInstaller;

use function Laravel\Prompts\multiselect;

final class SkillCommand extends EnvLensCommand
{
    protected $signature = 'env:skill
        {--agent=* : claude, codex or cursor (skips detection; repeatable)}
        {--force : Replace a skill you edited, or write it even when Laravel Boost is installed}
        {--path= : Project base path}';

    protected $description = 'Install the EnvLens agent skill for Claude Code, Codex or Cursor';

    private const NAMES = ['claude' => 'Claude Code', 'codex' => 'Codex', 'cursor' => 'Cursor'];

    /** The always-loaded instructions file of each agent that has one. */
    private const NOTES = ['claude' => 'CLAUDE.md', 'codex' => 'AGENTS.md'];

    protected function perform(): int
    {
        $installer = $this->laravel->make(SkillInstaller::class);
        $base = $this->basePath();
        $force = (bool) $this->option('force');
        $boost = $installer->boostInstalled($base);

        if ($boost && ! $force) {
            $this->info('Laravel Boost is installed, and it installs the EnvLens skill for the agents you use: run php artisan boost:update. Use --force to write the files anyway.');

            return 0;
        }

        $agents = $this->agents($installer, $base);

        if (is_int($agents)) {
            return $agents;
        }

        foreach ($agents as $agent) {
            $target = $installer->target($agent);
            $this->line('  '.self::NAMES[$agent].': '.match ($installer->install($base, $agent, $force, $this->backupDir())) {
                'created' => "created {$target}",
                'updated' => "updated {$target}",
                'unchanged' => 'up to date',
                'skipped-edited' => "kept {$target}: you edited it. Use --force to replace it.",
                'skipped-link' => "skipped {$target}: a folder or the file on the way is a symlink, which could lead outside the project.",
                'replaced-edited' => "updated {$target}; your edited copy is backed up in ".$this->relativePath($this->backupDir()),
            });
        }

        // Boost's guideline already puts the note in these files.
        if (! $boost) {
            $this->offerNotes($base, array_values(array_intersect_key(self::NOTES, array_flip($agents))));
        }

        return in_array('claude', $agents, true) ? $this->offerDenyRules($base) : 0;
    }

    /**
     * @param  list<string>  $files
     */
    private function offerNotes(string $base, array $files): void
    {
        if ($files === []) {
            return;
        }

        $text = (string) file_get_contents(SkillInstaller::GUIDELINE);
        $names = implode(', ', $files);

        if (! $this->input->isInteractive()) {
            $this->newLine();
            $this->line("  Tip: add this to {$names} so agents see it in every session:");
            $this->line(AgentNotes::START."\n".rtrim($text)."\n".AgentNotes::END);

            return;
        }

        if (! $this->confirm("Add a short \"never read .env\" note to {$names}?", false)) {
            return;
        }

        foreach ($files as $file) {
            try {
                $backup = (new AgentNotes)->write($base.'/'.$file, $text, $this->backupDir());
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                continue;
            }

            $this->line("  Added the EnvLens note to {$file}.".($backup === null ? '' : ' Backup: '.$this->relativePath($backup)));
        }
    }

    /**
     * The env files, and EnvLens's backups of them (full copies) when they live inside the project.
     *
     * @return list<string>
     */
    private function denyRules(): array
    {
        $rules = ['Read(./.env)', 'Read(./.env.*)'];
        $backups = config('envlens.write.backup_path', 'storage/envlens/backups');
        $backups = is_string($backups) && $backups !== '' ? $backups : 'storage/envlens/backups';

        if (! str_starts_with($backups, '/') && preg_match('#^[A-Za-z]:[\\\\/]|^\\\\|\.\.#', $backups) !== 1) {
            $rules[] = 'Read(./'.trim(str_replace('\\', '/', $backups), '/').'/**)';
        }

        return $rules;
    }

    private function offerDenyRules(string $base): int
    {
        $deny = $this->denyRules();
        $rules = count($deny) > 2 ? implode(', ', array_slice($deny, 0, -1)).' and '.end($deny) : implode(' and ', $deny);

        if (! $this->input->isInteractive()) {
            $this->line("  Tip: deny rules {$rules} in .claude/settings.json stop Claude Code reading env files.");

            return 0;
        }

        if (! $this->confirm("Add deny rules {$rules} to .claude/settings.json?", false)) {
            return 0;
        }

        try {
            $backup = (new ClaudeSettings)->addDenyRules($base.'/.claude/settings.json', $deny, $this->backupDir());
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->line('  Deny rules are in .claude/settings.json.'.($backup === null ? '' : ' Backup: '.$this->relativePath($backup)));

        return 0;
    }

    /** @return list<string>|int the chosen agents, or an exit code */
    private function agents(SkillInstaller $installer, string $base): array|int
    {
        /** @var list<string> $given */
        $given = array_values(array_map(strval(...), (array) $this->option('agent')));
        $unknown = array_diff($given, array_keys(SkillInstaller::AGENTS));

        if ($unknown !== []) {
            $this->error('Unknown agent: '.implode(', ', $unknown).'. Use claude, codex or cursor.');

            return 2;
        }

        if ($given !== []) {
            return array_values(array_unique($given));
        }

        $detected = $installer->detect($base);

        if ($this->input->isInteractive()) {
            $options = [];
            foreach (SkillInstaller::AGENTS as $agent => $dir) {
                $options[$agent] = self::NAMES[$agent]." ({$dir})";
            }

            $chosen = array_values(array_map(strval(...), multiselect('Install the EnvLens skill for which agents?', $options, default: $detected)));

            if ($chosen === []) {
                $this->line('Nothing installed.');
            }

            return $chosen;
        }

        if ($detected === []) {
            $this->error('No agent found in this project. Name one: --agent=claude, --agent=codex or --agent=cursor.');

            return 2;
        }

        return $detected;
    }
}
