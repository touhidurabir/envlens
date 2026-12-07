<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Touhidurabir\EnvLens\Support\AgentNotes;
use Touhidurabir\EnvLens\Support\Backups;
use Touhidurabir\EnvLens\Support\ClaudeSettings;
use Touhidurabir\EnvLens\Support\SkillInstaller;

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
    // One time for all, so the names decide the order.
    array_map(fn (string $name) => touch($dir.'/'.$name, 1_700_000_000), $names);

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

it('refuses a directory that a link in public/ leads to once it exists', function (): void {
    $dir = webProject();
    symlink("$dir/storage/envlens", "$dir/public/files");

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/storage/envlens/backups"))->toThrow(RuntimeException::class, 'public/files')
        ->and(glob("$dir/storage/envlens/backups/*"))->toBe([]);
})->skipOnWindows();

it('follows a link in filesystems.links to where it leads now, not only to where it should', function (): void {
    $dir = webProject();
    mkdir("$dir/public/nested");
    symlink("$dir/storage", "$dir/public/nested/storage");
    config(['filesystems.links' => ["$dir/public/nested/storage" => "$dir/storage/app/public"]]);

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/storage/envlens/backups"))->toThrow(RuntimeException::class, 'nested/storage');
})->skipOnWindows();

it('makes no backup in a directory it cannot keep out of git', function (): void {
    $dir = backupsNamed([]);
    mkdir($dir.'/.gitignore');
    file_put_contents(dirname($dir).'/NOTES.md', 'x');

    expect(fn () => Backups::copy(dirname($dir).'/NOTES.md', $dir))->toThrow(RuntimeException::class, '.gitignore')
        ->and(glob($dir.'/NOTES.md.*'))->toBe([]);
});

it('keeps 10 when the config was published before keep_backups', function (): void {
    config(['envlens.write' => ['backup' => true]]);

    expect(Backups::limit())->toBe(10);
});

it('keeps the old backups when the file could not be written after all', function (callable $write, string $file, string $contents): void {
    $dir = fixtureProject('basic');
    config(['envlens.write.keep_backups' => 1]);
    @mkdir(dirname("$dir/$file"), 0777, true);
    mkdir("$dir/backups");
    file_put_contents("$dir/$file", $contents);
    touch("$dir/backups/".basename($file).'.20260101000000');
    chmod("$dir/$file", 0444);

    if (is_writable("$dir/$file")) {
        $this->markTestSkipped('This user can write every file.');
    }

    expect(fn () => $write($dir, "$dir/$file"))->toThrow(Exception::class)
        ->and(is_file("$dir/backups/".basename($file).'.20260101000000'))->toBeTrue();

    chmod("$dir/$file", 0644);
})->with([
    'note' => [fn (string $dir, string $path) => (new AgentNotes)->write($path, 'Use EnvLens.', "$dir/backups"), 'AGENTS.md', 'x'],
    'settings' => [fn (string $dir, string $path) => (new ClaudeSettings)->addDenyRules($path, ['Read(./.env)'], "$dir/backups"), '.claude/settings.json', '{}'],
    'skill' => [fn (string $dir, string $path) => (new SkillInstaller(new Filesystem))->install($dir, 'claude', true, "$dir/backups"), '.claude/skills/envlens/SKILL.md', "---\nname: envlens\n---\nmine\n"],
]);

it('removes old backups once a note is written', function (): void {
    $dir = fixtureProject('basic');
    config(['envlens.write.keep_backups' => 1]);
    mkdir("$dir/backups");
    file_put_contents("$dir/AGENTS.md", 'x');
    touch("$dir/backups/AGENTS.md.20260101000000");

    (new AgentNotes)->write("$dir/AGENTS.md", 'Use EnvLens.', "$dir/backups");

    expect(glob("$dir/backups/AGENTS.md.*"))->toHaveCount(1)
        ->and(is_file("$dir/backups/AGENTS.md.20260101000000"))->toBeFalse();
});

it('never gives two backups the same name, whatever is in the directory', function (string $planted): void {
    $this->travelTo('2026-10-27 00:00:00');
    $dir = backupsNamed(['NOTES.md.20261027000000'.$planted]);
    $file = dirname($dir).'/NOTES.md';
    $backups = [];

    foreach (range(1, 4) as $n) {
        file_put_contents($file, "v{$n}");
        $backups[] = Backups::copy($file, $dir);
    }

    expect(array_unique($backups))->toHaveCount(4)
        ->and(array_map(file_get_contents(...), $backups))->toBe(['v1', 'v2', 'v3', 'v4'])
        ->and(preg_grep('/\.\d{14}(-\d+)?$/D', $backups))->toHaveCount(4);
})->with(['-99999999999999999999999', '-9223372036854775807', '-999999999', '-999999998', '']);

it('refuses a directory in an outer web root that a nested one hides', function (): void {
    $dir = webProject();
    app()->usePublicPath(webProject().'/public');
    mkdir("$dir/public/a/public", 0777, true);
    touch("$dir/public/a/public/index.php");

    expect(fn () => Backups::copy("$dir/NOTES.md", "$dir/public/a/backups"))->toThrow(RuntimeException::class, 'reached from the web');
});

it('names backups in UTC, so the order holds when clocks go back', function (): void {
    config(['app.timezone' => 'Europe/Berlin']);
    date_default_timezone_set('Europe/Berlin');
    $dir = backupsNamed([]);
    file_put_contents(dirname($dir).'/NOTES.md', 'x');

    try {
        $this->travelTo(Carbon::parse('2026-10-25 00:50:00', 'UTC')->setTimezone('Europe/Berlin'));
        $first = Backups::copy(dirname($dir).'/NOTES.md', $dir);
        $this->travelTo(Carbon::parse('2026-10-25 01:10:00', 'UTC')->setTimezone('Europe/Berlin'));
        $second = Backups::copy(dirname($dir).'/NOTES.md', $dir);
    } finally {
        date_default_timezone_set('UTC');
    }

    expect(basename($first))->toBe('NOTES.md.20261025005000')->and(basename($second))->toBe('NOTES.md.20261025011000');
});

it('removes old backups once the settings or the skill are written', function (callable $write, string $file, string $contents): void {
    $dir = fixtureProject('basic');
    config(['envlens.write.keep_backups' => 1]);
    @mkdir(dirname("$dir/$file"), 0777, true);
    mkdir("$dir/backups");
    file_put_contents("$dir/$file", $contents);
    touch("$dir/backups/".basename($file).'.20260101000000');

    $write($dir, "$dir/$file");

    expect(glob("$dir/backups/".basename($file).'.*'))->toHaveCount(1)
        ->and(is_file("$dir/backups/".basename($file).'.20260101000000'))->toBeFalse();
})->with([
    'settings' => [fn (string $dir, string $path) => (new ClaudeSettings)->addDenyRules($path, ['Read(./.env)'], "$dir/backups"), '.claude/settings.json', '{}'],
    'skill' => [fn (string $dir, string $path) => (new SkillInstaller(new Filesystem))->install($dir, 'claude', true, "$dir/backups"), '.claude/skills/envlens/SKILL.md', "---\nname: envlens\n---\nmine\n"],
]);

it('takes a backup name at once, so a parallel command cannot take it too', function (): void {
    $this->travelTo('2026-10-27 00:00:00');
    $dir = backupsNamed([]);

    $names = array_map(fn (): string => basename(Backups::claim('.env', $dir)), range(1, 3));

    expect($names)->toBe(['.env.20261027000000', '.env.20261027000000-1', '.env.20261027000000-2'])
        ->and(array_filter($names, fn (string $name): bool => is_file($dir.'/'.$name)))->toHaveCount(3);

    if (posixPermissions()) {
        expect(fileperms($dir.'/'.$names[0]) & 0777)->toBe(0600);
    }
});

it('removes the oldest backups by when they were made, not by a name in another timezone', function (): void {
    // Before 1.2 names were in local time, so in Dhaka they are six hours ahead of the UTC names.
    $dir = backupsNamed([]);
    touch($dir.'/.env.20261207210000', strtotime('2026-12-07 15:00:00 UTC'));
    touch($dir.'/.env.20261207211000', strtotime('2026-12-07 15:10:00 UTC'));
    touch($dir.'/.env.20261207152000', strtotime('2026-12-07 15:20:00 UTC'));
    touch($dir.'/.env.20261207153000', strtotime('2026-12-07 15:30:00 UTC'));

    Backups::prune($dir.'/.env.20261207153000', 2);

    expect(array_map(basename(...), (array) glob($dir.'/.env.*')))->toBe(['.env.20261207152000', '.env.20261207153000']);
});
