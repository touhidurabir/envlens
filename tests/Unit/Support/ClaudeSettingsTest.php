<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Support\ClaudeSettings;

const DENY = ['Read(./.env)', 'Read(./.env.*)'];

it('creates the settings file with the rules', function () {
    $dir = fixtureProject('basic');

    (new ClaudeSettings)->addDenyRules($dir.'/.claude/settings.json', DENY, $dir.'/backups');

    expect(json_decode((string) file_get_contents($dir.'/.claude/settings.json'), true))->toBe(['permissions' => ['deny' => DENY]]);
});

it('merges into existing settings, keeping everything else', function () {
    $dir = fixtureProject('basic');
    mkdir($dir.'/.claude');
    $file = $dir.'/.claude/settings.json';
    file_put_contents($file, json_encode(['env' => new stdClass, 'permissions' => ['allow' => ['Bash(ls)'], 'deny' => ['Read(./.env)', 'WebFetch']], 'model' => 'x']));

    $backup = (new ClaudeSettings)->addDenyRules($file, DENY, $dir.'/backups');
    $written = (string) file_get_contents($file);

    expect(json_decode($written, true)['permissions'])->toBe(['allow' => ['Bash(ls)'], 'deny' => ['Read(./.env)', 'WebFetch', 'Read(./.env.*)']])
        ->and(json_decode($written, true)['model'])->toBe('x')
        ->and($written)->toContain('"env": {}')
        ->and($backup)->toBeString();
});

it('writes nothing when the rules are already there', function () {
    $dir = fixtureProject('basic');
    mkdir($dir.'/.claude');
    $file = $dir.'/.claude/settings.json';
    $json = json_encode(['permissions' => ['deny' => DENY]]);
    file_put_contents($file, $json);

    expect((new ClaudeSettings)->addDenyRules($file, DENY, $dir.'/backups'))->toBeNull()
        ->and(file_get_contents($file))->toBe($json);
});

it('leaves a file it cannot read as JSON untouched', function (string $contents) {
    $dir = fixtureProject('basic');
    mkdir($dir.'/.claude');
    $file = $dir.'/.claude/settings.json';
    file_put_contents($file, $contents);

    expect(fn () => (new ClaudeSettings)->addDenyRules($file, DENY, $dir.'/backups'))->toThrow(RuntimeException::class);
    expect(file_get_contents($file))->toBe($contents);
})->with(['broken' => ['{"permissions": '], 'a list' => ['[1, 2]'], 'deny not a list' => ['{"permissions": {"deny": "x"}}']]);

it('refuses to write through a symlink', function (string $link) {
    $dir = fixtureProject('basic');
    $outside = fixtureProject('basic');
    mkdir($outside.'/victim');
    file_put_contents($outside.'/victim/settings.json', '{}');
    $link === '.claude'
        ? symlink($outside.'/victim', $dir.'/.claude')
        : (mkdir($dir.'/.claude') && symlink($outside.'/victim/settings.json', $dir.'/.claude/settings.json'));

    expect(fn () => (new ClaudeSettings)->addDenyRules($dir.'/.claude/settings.json', DENY, $dir.'/backups'))->toThrow(RuntimeException::class);
    expect(file_get_contents($outside.'/victim/settings.json'))->toBe('{}');
})->with(['.claude', '.claude/settings.json'])->skipOnWindows();
