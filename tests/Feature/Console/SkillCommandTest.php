<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

function skillProject(): string
{
    $dir = fixtureProject('basic');
    mkdir($dir.'/.claude');

    return $dir;
}

const AGENT_OPTIONS = ['claude' => 'Claude Code (.claude/skills)', 'codex' => 'Codex (.agents/skills)', 'cursor' => 'Cursor (.cursor/skills)'];

it('installs for the agents chosen, with the detected ones preselected', function () {
    $dir = skillProject();

    $this->artisan('env:skill', ['--path' => $dir])
        ->expectsChoice('Install the EnvLens skill for which agents?', ['claude', 'codex'], AGENT_OPTIONS)
        ->expectsOutputToContain('Claude Code: created .claude/skills/envlens/SKILL.md')
        ->expectsOutputToContain('Codex: created .agents/skills/envlens/SKILL.md')
        ->assertExitCode(0);

    expect(is_file($dir.'/.cursor/skills/envlens/SKILL.md'))->toBeFalse();
});

it('installs for --agent without asking', function () {
    $dir = skillProject();

    expect(Artisan::call('env:skill', ['--agent' => ['codex'], '--path' => $dir, '--no-interaction' => true]))->toBe(0)
        ->and(is_file($dir.'/.agents/skills/envlens/SKILL.md'))->toBeTrue()
        ->and(is_file($dir.'/.claude/skills/envlens/SKILL.md'))->toBeFalse();
});

it('installs for the detected agents without a terminal', function () {
    $dir = skillProject();

    expect(Artisan::call('env:skill', ['--path' => $dir, '--no-interaction' => true]))->toBe(0)
        ->and(is_file($dir.'/.claude/skills/envlens/SKILL.md'))->toBeTrue();
});

it('exits 2 without a terminal when no agent is found', function () {
    $dir = fixtureProject('basic');

    expect(Artisan::call('env:skill', ['--path' => $dir, '--no-interaction' => true]))->toBe(2)
        ->and(Artisan::output())->toContain('--agent=');
});

it('rejects an unknown agent', function () {
    expect(Artisan::call('env:skill', ['--agent' => ['vim'], '--path' => skillProject()]))->toBe(2);
});

it('says the skill is up to date, or kept because it was edited', function () {
    $dir = skillProject();
    Artisan::call('env:skill', ['--agent' => ['claude'], '--path' => $dir]);
    $file = $dir.'/.claude/skills/envlens/SKILL.md';

    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir])->expectsOutputToContain('Claude Code: up to date')->assertExitCode(0);

    file_put_contents($file, "edited\n", FILE_APPEND);
    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir])->expectsOutputToContain('--force')->assertExitCode(0);
});

it('leaves the skill to Boost when Boost is installed', function () {
    $dir = skillProject();
    mkdir($dir.'/vendor/composer', 0777, true);
    file_put_contents($dir.'/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'laravel/boost']]]));

    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir])
        ->expectsOutputToContain('boost:update')
        ->assertExitCode(0);
    expect(is_file($dir.'/.claude/skills/envlens/SKILL.md'))->toBeFalse();

    Artisan::call('env:skill', ['--agent' => ['claude'], '--force' => true, '--path' => $dir]);
    expect(is_file($dir.'/.claude/skills/envlens/SKILL.md'))->toBeTrue();
});
