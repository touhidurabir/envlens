<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Support\AgentNotes;

function notesDir(): string
{
    return fixtureProject('basic');
}

it('creates the file with the block', function () {
    $dir = notesDir();

    expect((new AgentNotes)->write($dir.'/CLAUDE.md', "Use EnvLens.\n", $dir.'/backups'))->toBeNull()
        ->and(file_get_contents($dir.'/CLAUDE.md'))->toBe("<!-- envlens:start -->\nUse EnvLens.\n<!-- envlens:end -->\n");
});

it('appends the block to an existing file, with a backup', function () {
    $dir = notesDir();
    file_put_contents($dir.'/AGENTS.md', "# Rules\n\nBe kind.");

    $backup = (new AgentNotes)->write($dir.'/AGENTS.md', "Use EnvLens.\n", $dir.'/backups');

    expect(file_get_contents($dir.'/AGENTS.md'))->toBe("# Rules\n\nBe kind.\n\n<!-- envlens:start -->\nUse EnvLens.\n<!-- envlens:end -->\n")
        ->and(file_get_contents((string) $backup))->toBe("# Rules\n\nBe kind.");
});

it('replaces only the text between the markers', function () {
    $dir = notesDir();
    file_put_contents($dir.'/CLAUDE.md', "top\n<!-- envlens:start -->\nold\n<!-- envlens:end -->\nbottom\n");

    (new AgentNotes)->write($dir.'/CLAUDE.md', "new\n", $dir.'/backups');

    expect(file_get_contents($dir.'/CLAUDE.md'))->toBe("top\n<!-- envlens:start -->\nnew\n<!-- envlens:end -->\nbottom\n");
});

it('writes nothing when the block is already current', function () {
    $dir = notesDir();
    $contents = "x\n<!-- envlens:start -->\nsame\n<!-- envlens:end -->\n";
    file_put_contents($dir.'/CLAUDE.md', $contents);

    expect((new AgentNotes)->write($dir.'/CLAUDE.md', "same\n", $dir.'/backups'))->toBeNull()
        ->and(is_dir($dir.'/backups'))->toBeFalse();
});

it('refuses to write through a symlink', function () {
    $dir = notesDir();
    $outside = fixtureProject('basic');
    file_put_contents($outside.'/victim.md', "keep\n");
    symlink($outside.'/victim.md', $dir.'/CLAUDE.md');

    expect(fn () => (new AgentNotes)->write($dir.'/CLAUDE.md', "x\n", $dir.'/backups'))->toThrow(RuntimeException::class);
    expect(file_get_contents($outside.'/victim.md'))->toBe("keep\n");
})->skipOnWindows();
