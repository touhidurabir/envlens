<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Touhidurabir\EnvLens\Support\SkillInstaller;

function installer(): SkillInstaller
{
    return new SkillInstaller(new Filesystem);
}

function emptyProject(): string
{
    $dir = fixtureProject('basic');
    @unlink($dir.'/CLAUDE.md');

    return $dir;
}

function skillBody(string $file): string
{
    return (string) preg_replace('/\A---\n.*?\n---\n/s', '', (string) file_get_contents($file));
}

it('detects the agents a project uses', function () {
    $dir = emptyProject();
    expect(installer()->detect($dir))->toBe([]);

    mkdir($dir.'/.claude');
    file_put_contents($dir.'/AGENTS.md', "# Agents\n");
    mkdir($dir.'/.cursor');

    expect(installer()->detect($dir))->toBe(['claude', 'codex', 'cursor']);
});

it('detects Claude Code from CLAUDE.md and Codex from .agents', function () {
    $dir = emptyProject();
    file_put_contents($dir.'/CLAUDE.md', "x\n");
    mkdir($dir.'/.agents');

    expect(installer()->detect($dir))->toBe(['claude', 'codex']);
});

it('knows when Laravel Boost is installed', function () {
    $dir = emptyProject();
    expect(installer()->boostInstalled($dir))->toBeFalse();

    mkdir($dir.'/vendor/composer', 0777, true);
    file_put_contents($dir.'/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'laravel/boost']]]));

    expect(installer()->boostInstalled($dir))->toBeTrue();
});

it('creates the skill with a hash of its body', function () {
    $dir = emptyProject();

    expect(installer()->install($dir, 'codex', false))->toBe('created');

    $file = $dir.'/.agents/skills/envlens/SKILL.md';
    $written = (string) file_get_contents($file);

    expect($written)->toStartWith("---\nname: envlens\n")
        ->toContain('envlens-hash: '.hash('sha256', skillBody($file)))
        ->and(skillBody($file))->toBe(skillBody(SkillInstaller::SHIPPED));
});

it('leaves an up-to-date skill alone, including a copy Boost wrote', function () {
    $dir = emptyProject();
    installer()->install($dir, 'claude', false);
    expect(installer()->install($dir, 'claude', false))->toBe('unchanged');

    $boost = $dir.'/.cursor/skills/envlens/SKILL.md';
    mkdir(dirname($boost), 0777, true);
    copy(SkillInstaller::SHIPPED, $boost);

    expect(installer()->install($dir, 'cursor', false))->toBe('unchanged')
        ->and(file_get_contents($boost))->toBe(file_get_contents(SkillInstaller::SHIPPED));
});

it('updates an older skill it wrote', function () {
    $dir = emptyProject();
    $file = $dir.'/.claude/skills/envlens/SKILL.md';
    mkdir(dirname($file), 0777, true);
    $old = "# Old EnvLens skill\n";
    file_put_contents($file, "---\nname: envlens\nmetadata:\n  envlens-hash: ".hash('sha256', $old)."\n---\n".$old);

    expect(installer()->install($dir, 'claude', false))->toBe('updated')
        ->and(skillBody($file))->toBe(skillBody(SkillInstaller::SHIPPED));
});

it('skips a skill the user edited unless forced', function () {
    $dir = emptyProject();
    installer()->install($dir, 'claude', false);
    $file = $dir.'/.claude/skills/envlens/SKILL.md';
    file_put_contents($file, file_get_contents($file)."\nMy own note.\n");

    expect(installer()->install($dir, 'claude', false))->toBe('skipped-edited')
        ->and(file_get_contents($file))->toContain('My own note.')
        ->and(installer()->install($dir, 'claude', true, $dir.'/backups'))->toBe('replaced-edited')
        ->and(file_get_contents($file))->not->toContain('My own note.')
        ->and(file_get_contents((string) glob($dir.'/backups/SKILL.md.*')[0]))->toContain('My own note.');
});

it('never writes through a symlink', function (string $link) {
    $dir = emptyProject();
    $outside = fixtureProject('basic');
    @mkdir(dirname($dir.'/'.$link), 0777, true);
    symlink($outside.'/victim', $dir.'/'.$link);
    mkdir($outside.'/victim');

    expect(installer()->install($dir, 'claude', true, $dir.'/backups'))->toBe('skipped-link')
        ->and(glob($outside.'/victim/*'))->toBe([]);
})->with(['.claude', '.claude/skills', '.claude/skills/envlens'])->skipOnWindows();

it('never writes a skill file that is a symlink', function () {
    $dir = emptyProject();
    $outside = fixtureProject('basic');
    mkdir($dir.'/.claude/skills/envlens', 0777, true);
    symlink($outside.'/victim.md', $dir.'/.claude/skills/envlens/SKILL.md');

    expect(installer()->install($dir, 'claude', true, $dir.'/backups'))->toBe('skipped-link')
        ->and(file_exists($outside.'/victim.md'))->toBeFalse();
})->skipOnWindows();
