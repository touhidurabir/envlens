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

/**
 * Empty files named $names in a new backup directory.
 *
 * @param  list<string>  $names
 */
function backupsNamed(array $names): string
{
    $dir = fixtureProject('basic').'/backups';
    mkdir($dir);
    array_map(fn (string $name) => touch($dir.'/'.$name), $names);

    return $dir;
}

it('keeps the newest backups of a file, counting the new one', function (): void {
    $dir = backupsNamed(['.env.20260101000000', '.env.20260103000000', '.env.20260102000000-2', '.env.20260102000000-10', '.env.20260102000000']);
    touch($dir.'/.env.20260104000000');

    Backups::prune($dir.'/.env.20260104000000', 3);

    expect(array_values(array_diff((array) scandir($dir), ['.', '..'])))
        ->toBe(['.env.20260102000000-10', '.env.20260103000000', '.env.20260104000000']);
});

it('only removes backups of the same file', function (): void {
    $others = ['.env.staging.20260101000000', '.env.example.20260101000000', 'x.env.20260101000000', '.env.2026', '.env.20260101000000.txt', 'laravel.log', '.gitignore'];
    $dir = backupsNamed([...$others, '.env.20260101000000', '.env.20260102000000']);

    Backups::prune($dir.'/.env.20260102000000', 1);

    expect(array_diff($others, (array) scandir($dir)))->toBe([])
        ->and(is_file($dir.'/.env.20260101000000'))->toBeFalse()
        ->and(is_file($dir.'/.env.20260102000000'))->toBeTrue();
});

it('never removes the backup it just made, even when the clock went back', function (): void {
    $dir = backupsNamed(['.env.20270101000000', '.env.20270102000000', '.env.20260101000000']);

    Backups::prune($dir.'/.env.20260101000000', 2);

    expect(array_values(array_diff((array) scandir($dir), ['.', '..'])))->toBe(['.env.20260101000000', '.env.20270102000000']);
});

it('keeps every backup when the limit is 0 or not a positive number', function (mixed $limit): void {
    $dir = backupsNamed(['.env.20260101000000', '.env.20260102000000', '.env.20260103000000']);

    Backups::prune($dir.'/.env.20260103000000', $limit);

    expect(glob($dir.'/.env.*'))->toHaveCount(3);
})->with([0, '0', -1, null, false, 'all', '']);

it('reads the limit from an env() string', function (): void {
    $dir = backupsNamed(['.env.20260101000000', '.env.20260102000000']);

    Backups::prune($dir.'/.env.20260102000000', '1');

    expect(glob($dir.'/.env.*'))->toHaveCount(1);
});

it('applies envlens.write.keep_backups to copies of other files', function (): void {
    $dir = backupsNamed(['NOTES.md.20260101000000', 'NOTES.md.20260102000000']);
    file_put_contents(dirname($dir).'/NOTES.md', 'x');
    config(['envlens.write.keep_backups' => 2]);

    $backup = Backups::copy(dirname($dir).'/NOTES.md', $dir);

    expect(glob($dir.'/NOTES.md.*'))->toHaveCount(2)
        ->and(is_file($backup))->toBeTrue()
        ->and(is_file($dir.'/NOTES.md.20260101000000'))->toBeFalse();
});

it('names a backup after the last one of the same second, never in a gap before it', function (): void {
    $this->travelTo('2026-10-27 00:00:00');
    $dir = backupsNamed(['NOTES.md.20261027000000-2', 'NOTES.md.20261027000000-11', 'NOTES.md.20261026000000-99', 'OTHER.md.20261027000000-50']);
    file_put_contents(dirname($dir).'/NOTES.md', 'x');

    expect(basename(Backups::copy(dirname($dir).'/NOTES.md', $dir)))->toBe('NOTES.md.20261027000000-12');
});

it('never writes a backup through a broken link with its name', function (): void {
    $this->travelTo('2026-10-27 00:00:00');
    $dir = backupsNamed([]);
    file_put_contents(dirname($dir).'/NOTES.md', 'x');
    symlink(dirname($dir).'/leak.txt', $dir.'/NOTES.md.20261027000000');

    expect(basename(Backups::copy(dirname($dir).'/NOTES.md', $dir)))->toBe('NOTES.md.20261027000000-1')
        ->and(is_file(dirname($dir).'/leak.txt'))->toBeFalse();
})->skipOnWindows();

it('refuses a public backup directory spelled in another case', function (callable $backups): void {
    $dir = webProject();
    mkdir("$dir/public/sub");

    expect(fn () => Backups::copy("$dir/NOTES.md", $backups($dir)))->toThrow(RuntimeException::class, 'reached from the web')
        ->and(glob("$dir/public/sub/*"))->toBe([]);
})->with([
    'the folder' => [fn (string $dir): string => "$dir/PUBLIC/sub/backups"],
    'a parent' => [fn (string $dir): string => dirname($dir).'/'.strtoupper(basename($dir)).'/public/sub/backups'],
]);
