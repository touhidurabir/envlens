<?php

declare(strict_types=1);

namespace Touhidurabir\EnvLens\Console;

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

    protected function perform(): int
    {
        $installer = $this->laravel->make(SkillInstaller::class);
        $base = $this->basePath();
        $force = (bool) $this->option('force');

        if ($installer->boostInstalled($base) && ! $force) {
            $this->info('Laravel Boost is installed, and it installs the EnvLens skill for the agents you use: run php artisan boost:update. Use --force to write the files anyway.');

            return 0;
        }

        $agents = $this->agents($installer, $base);

        if (is_int($agents)) {
            return $agents;
        }

        foreach ($agents as $agent) {
            $target = $installer->target($agent);
            $this->line('  '.self::NAMES[$agent].': '.match ($installer->install($base, $agent, $force)) {
                'created' => "created {$target}",
                'updated' => "updated {$target}",
                'unchanged' => 'up to date',
                'skipped-edited' => "kept {$target}: you edited it. Use --force to replace it.",
            });
        }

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
