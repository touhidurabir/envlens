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

/** A project with the usual public/ and storage/, as the running app. */
function webProject(): string
{
    $dir = fixtureProject('basic');
    mkdir("$dir/public");
    mkdir("$dir/storage/app/public", 0777, true);
    file_put_contents("$dir/public/index.php", '<?php');
    file_put_contents("$dir/NOTES.md", 'x');
    app()->usePublicPath("$dir/public");
    config(['filesystems.links' => ["$dir/public/storage" => "$dir/storage/app/public"]]);

    return $dir;
}

it('refuses a backup directory inside public/ before creating it', function (): void {
    $dir = webProject();

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/public/private/backups"))->toThrow(RuntimeException::class, 'reached from the web')
        ->and(is_dir("$dir/public/private"))->toBeFalse();
});

it('refuses a backup directory that a link in public/ leads to', function (string $target): void {
    $dir = webProject();
    mkdir("$dir/storage/envlens/backups", 0777, true);
    symlink($dir.$target, "$dir/public/files");

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/storage/envlens/backups"))->toThrow(RuntimeException::class, 'public/files')
        ->and(scandir("$dir/storage/envlens/backups"))->toBe(['.', '..']);
})->with(['all of storage' => '/storage', 'the folder itself' => '/storage/envlens/backups', 'the whole project' => ''])->skipOnWindows();

it('refuses a backup directory that storage:link would publish', function (): void {
    $dir = webProject();
    config(['filesystems.links' => ["$dir/public/nested/storage" => "$dir/storage"]]);

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/storage/envlens/backups"))->toThrow(RuntimeException::class, 'reached from the web');
});

it('checks the public folder of the project the backups belong to, not only the running app', function (): void {
    $dir = webProject();
    app()->usePublicPath(webProject().'/public');
    symlink("$dir/storage", "$dir/public/storage");

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/storage/envlens/backups"))->toThrow(RuntimeException::class, 'reached from the web');
})->skipOnWindows();

it('accepts the standard storage link', function (): void {
    $dir = webProject();
    symlink("$dir/storage/app/public", "$dir/public/storage");

    expect(is_file(Backups::copy("$dir/NOTES.md", "$dir/storage/envlens/backups")))->toBeTrue();
})->skipOnWindows();

it('accepts a project that sits in a folder called public', function (): void {
    $dir = fixtureProject('basic');
    mkdir("$dir/public/app/public", 0777, true);
    file_put_contents("$dir/public/index.php", '<?php');
    file_put_contents("$dir/public/app/public/index.php", '<?php');
    file_put_contents("$dir/public/app/NOTES.md", 'x');

    expect(is_file(Backups::copy("$dir/public/app/NOTES.md", "$dir/public/app/storage/envlens/backups")))->toBeTrue();
});
