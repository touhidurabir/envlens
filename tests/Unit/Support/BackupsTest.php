<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Support\Backups;

it('refuses a backup directory that is a link', function (): void {
    $dir = fixtureProject('basic');
    file_put_contents("$dir/NOTES.md", 'x');
    mkdir("$dir/public");
    symlink("$dir/public", "$dir/backups");

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/backups"))->toThrow(RuntimeException::class, 'is a link')
        ->and(scandir("$dir/public"))->toBe(['.', '..']);
})->skipOnWindows();

it('locks an existing backup directory to its owner', function (): void {
    $dir = fixtureProject('basic');
    file_put_contents("$dir/NOTES.md", 'x');
    mkdir("$dir/backups");
    chmod("$dir/backups", 0755);

    Backups::copy("$dir/NOTES.md", "$dir/backups");
    clearstatcache();

    expect(fileperms("$dir/backups") & 0777)->toBe(0700);
})->skipOnWindows();
