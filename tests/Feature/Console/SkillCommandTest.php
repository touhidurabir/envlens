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
        ->expectsConfirmation('Add a short "never read .env" note to CLAUDE.md, AGENTS.md?', 'no')
        ->expectsConfirmation('Add deny rules Read(./.env), Read(./.env.*) and Read(./storage/envlens/backups/**) to .claude/settings.json?', 'no')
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
    Artisan::call('env:skill', ['--agent' => ['claude'], '--path' => $dir, '--no-interaction' => true]);
    $file = $dir.'/.claude/skills/envlens/SKILL.md';

    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir, '--no-interaction' => true])->expectsOutputToContain('Claude Code: up to date')->assertExitCode(0);

    file_put_contents($file, "edited\n", FILE_APPEND);
    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir, '--no-interaction' => true])->expectsOutputToContain('--force')->assertExitCode(0);
    $this->artisan('env:skill', ['--agent' => ['claude'], '--force' => true, '--path' => $dir, '--no-interaction' => true])
        ->expectsOutputToContain('your edited copy is backed up in storage/envlens/backups')
        ->assertExitCode(0);
});

it('leaves the skill to Boost when Boost is installed', function () {
    $dir = skillProject();
    mkdir($dir.'/vendor/composer', 0777, true);
    file_put_contents($dir.'/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'laravel/boost']]]));

    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir])
        ->expectsOutputToContain('boost:update')
        ->assertExitCode(0);
    expect(is_file($dir.'/.claude/skills/envlens/SKILL.md'))->toBeFalse();

    Artisan::call('env:skill', ['--agent' => ['claude'], '--force' => true, '--path' => $dir, '--no-interaction' => true]);
    expect(is_file($dir.'/.claude/skills/envlens/SKILL.md'))->toBeTrue();
});

it('offers the note and the deny rules, both defaulting to no', function () {
    $dir = skillProject();

    $this->artisan('env:skill', ['--agent' => ['claude', 'codex'], '--path' => $dir])
        ->expectsConfirmation('Add a short "never read .env" note to CLAUDE.md, AGENTS.md?', 'no')
        ->expectsConfirmation('Add deny rules Read(./.env), Read(./.env.*) and Read(./storage/envlens/backups/**) to .claude/settings.json?', 'no')
        ->assertExitCode(0);

    expect(file_exists($dir.'/CLAUDE.md'))->toBeFalse()->and(file_exists($dir.'/.claude/settings.json'))->toBeFalse();
});

it('writes the note and the deny rules when accepted', function () {
    $dir = skillProject();

    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir])
        ->expectsConfirmation('Add a short "never read .env" note to CLAUDE.md?', 'yes')
        ->expectsConfirmation('Add deny rules Read(./.env), Read(./.env.*) and Read(./storage/envlens/backups/**) to .claude/settings.json?', 'yes')
        ->assertExitCode(0);

    expect(file_get_contents($dir.'/CLAUDE.md'))->toContain('<!-- envlens:start -->')->toContain('php artisan env:explain')
        ->and(json_decode((string) file_get_contents($dir.'/.claude/settings.json'), true)['permissions']['deny'])->toBe(['Read(./.env)', 'Read(./.env.*)', 'Read(./storage/envlens/backups/**)']);
});

it('offers no note for Cursor and no deny rules without Claude Code', function () {
    $dir = skillProject();

    $this->artisan('env:skill', ['--agent' => ['cursor'], '--path' => $dir])->assertExitCode(0);
});

it('prints the note and rules as tips without a terminal', function () {
    $dir = skillProject();

    expect(Artisan::call('env:skill', ['--agent' => ['claude'], '--path' => $dir, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('<!-- envlens:start -->')->toContain('Read(./storage/envlens/backups/**)')
        ->and(file_exists($dir.'/CLAUDE.md'))->toBeFalse()->and(file_exists($dir.'/.claude/settings.json'))->toBeFalse();
});

it('skips the note but still offers deny rules when forced past Boost', function () {
    $dir = skillProject();
    mkdir($dir.'/vendor/composer', 0777, true);
    file_put_contents($dir.'/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'laravel/boost']]]));

    $this->artisan('env:skill', ['--agent' => ['claude'], '--force' => true, '--path' => $dir])
        ->expectsConfirmation('Add deny rules Read(./.env), Read(./.env.*) and Read(./storage/envlens/backups/**) to .claude/settings.json?', 'no')
        ->assertExitCode(0);
});

it('reports a settings file it could not change', function () {
    $dir = skillProject();
    file_put_contents($dir.'/.claude/settings.json', '{broken');

    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir])
        ->expectsConfirmation('Add a short "never read .env" note to CLAUDE.md?', 'no')
        ->expectsConfirmation('Add deny rules Read(./.env), Read(./.env.*) and Read(./storage/envlens/backups/**) to .claude/settings.json?', 'yes')
        ->expectsOutputToContain('not valid JSON')
        ->assertExitCode(1);

    expect(file_get_contents($dir.'/.claude/settings.json'))->toBe('{broken');
});

it('leaves the backup rule out when backups live outside the project', function () {
    $dir = skillProject();
    config(['envlens.write.backup_path' => '/var/backups/envlens']);

    $this->artisan('env:skill', ['--agent' => ['claude'], '--path' => $dir])
        ->expectsConfirmation('Add a short "never read .env" note to CLAUDE.md?', 'no')
        ->expectsConfirmation('Add deny rules Read(./.env) and Read(./.env.*) to .claude/settings.json?', 'no')
        ->assertExitCode(0);
});
