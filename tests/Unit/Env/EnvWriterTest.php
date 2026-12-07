<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Filesystem\Filesystem;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Env\EnvWriter;
use Touhidurabir\EnvLens\Mutation\Change;
use Touhidurabir\EnvLens\Mutation\ChangeType;
use Touhidurabir\EnvLens\Mutation\Plan;

function writer(array $options = []): EnvWriter
{
    return new EnvWriter(new Filesystem, $options + ['backup' => true, 'group_by_prefix' => true, 'header_comment' => true, 'remove_attached_comments' => true]);
}

function addPlan(string $key, ?string $value = null): Plan
{
    return new Plan([new Change(ChangeType::Add, $key, $value)]);
}

afterEach(fn () => Carbon::setTestNow());

it('leaves the file identical for an empty plan', function (): void {
    $src = "A=1\r\n# c\nB=\"x\ny\"";

    expect(writer()->apply(EnvFile::fromString($src), new Plan([]))->toString())->toBe($src);
});

it('inserts after the last key sharing the prefix', function (): void {
    $out = writer()->apply(EnvFile::fromString("APP=1\nMAIL_HOST=h\nDB=2\n"), addPlan('MAIL_FROM', 'x'));

    expect($out->toString())->toBe("APP=1\nMAIL_HOST=h\nMAIL_FROM=x\nDB=2\n");
});

it('appends with a header when there is no prefix match', function (): void {
    Carbon::setTestNow('2026-10-27');

    $out = writer()->apply(EnvFile::fromString('A=1'), addPlan('NEW_KEY'));

    expect($out->toString())->toBe("A=1\n\n# Added by envlens 2026-10-27\nNEW_KEY=\n");
});

it('adds the header only once', function (): void {
    Carbon::setTestNow('2026-10-27');
    $plan = new Plan([new Change(ChangeType::Add, 'X_ONE'), new Change(ChangeType::Add, 'Y_TWO')]);

    expect(writer()->apply(EnvFile::fromString("A=1\n"), $plan)->toString())
        ->toBe("A=1\n\n# Added by envlens 2026-10-27\nX_ONE=\nY_TWO=\n");
});

it('skips the header and grouping when disabled', function (): void {
    $out = writer(['header_comment' => false, 'group_by_prefix' => false])
        ->apply(EnvFile::fromString("MAIL_HOST=h\nDB=2\n"), addPlan('MAIL_FROM'));

    expect($out->toString())->toBe("MAIL_HOST=h\nDB=2\nMAIL_FROM=\n");
});

it('uses CRLF for CRLF files', function (): void {
    $out = writer()->apply(EnvFile::fromString("MAIL_HOST=h\r\nDB=2\r\n"), addPlan('MAIL_FROM', 'x'));

    expect($out->toString())->toBe("MAIL_HOST=h\r\nMAIL_FROM=x\r\nDB=2\r\n");
});

it('removes a key and its attached comments', function (): void {
    $plan = new Plan([new Change(ChangeType::Remove, 'B')]);
    $src = "A=1\n# about b\nB=2\n\nC=3\n";

    expect(writer()->apply(EnvFile::fromString($src), $plan)->toString())->toBe("A=1\n\nC=3\n")
        ->and(writer(['remove_attached_comments' => false])->apply(EnvFile::fromString($src), $plan)->toString())->toBe("A=1\n# about b\n\nC=3\n");
});

it('formats values', function (): void {
    expect(EnvWriter::formatValue('hello world'))->toBe('"hello world"')
        ->and(EnvWriter::formatValue('a"b'))->toBe('"a\"b"')
        ->and(EnvWriter::formatValue('plain'))->toBe('plain')
        ->and(EnvWriter::formatValue(null))->toBe('')
        ->and(EnvWriter::formatValue("a\nb"))->toBe("\"a\nb\"")
        ->and(EnvWriter::formatValue('${X}'))->toBe('"${X}"')
        ->and(EnvWriter::formatValue('a\\b c'))->toBe('"a\\\\b c"');
});

it('round-trips an added multi-line value', function (): void {
    $out = writer()->apply(EnvFile::fromString("A=1\n"), addPlan('M_K', "l1\nl2"));

    expect($out->get('M_K'))->toBe("l1\nl2");
});

it('writes atomically with a backup', function (): void {
    Carbon::setTestNow('2026-10-27 00:00:00');
    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/.env", "OLD=1\n");

    $backup = writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"));
    clearstatcache();

    expect($backup)->toBe("$dir/storage/envlens/backups/.env.20261027000000")
        ->and(file_get_contents($backup))->toBe("OLD=1\n")
        ->and(file_get_contents("$dir/.env"))->toBe("NEW=2\n")
        ->and(file_get_contents("$dir/storage/envlens/backups/.gitignore"))->toBe("*\n!.gitignore\n");

    if (posixPermissions()) {
        expect(fileperms("$dir/storage/envlens/backups") & 0777)->toBe(0700);
    }

    (new Filesystem)->deleteDirectory($dir);
});

it('makes no backup when disabled or when the file is new', function (): void {
    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/.env", "OLD=1\n");

    expect(writer(['backup' => false])->write("$dir/.env", EnvFile::fromString("NEW=2\n")))->toBeNull()
        ->and(is_dir("$dir/storage/envlens/backups"))->toBeFalse()
        ->and(writer()->write("$dir/.env.new", EnvFile::fromString("X=1\n")))->toBeNull()
        ->and(file_get_contents("$dir/.env.new"))->toBe("X=1\n");

    (new Filesystem)->deleteDirectory($dir);
});

it('never serializes values in a plan', function (): void {
    $json = (new Plan([new Change(ChangeType::Add, 'K', 'secret', true)]))->jsonSerialize();

    expect($json)->toBe([['type' => 'add', 'key' => 'K', 'value_copied' => true]]);
});

it('omits the leading blank line for an empty file', function (): void {
    Carbon::setTestNow('2026-10-27');

    expect(writer()->apply(EnvFile::fromString(''), addPlan('NEW_KEY'))->toString())
        ->toBe("# Added by envlens 2026-10-27\nNEW_KEY=\n");
});

it('omits the leading blank line when the file already ends blank', function (): void {
    Carbon::setTestNow('2026-10-27');

    expect(writer()->apply(EnvFile::fromString("A=1\n\n"), addPlan('NEW_KEY'))->toString())
        ->toBe("A=1\n\n# Added by envlens 2026-10-27\nNEW_KEY=\n");
});

it('preserves file permissions on the target and the backup', function (): void {
    if (! posixPermissions()) {
        $this->markTestSkipped('No POSIX file modes on Windows.');
    }

    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/.env", "OLD=1\n");
    chmod("$dir/.env", 0600);

    $backup = writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"));
    clearstatcache();

    expect(fileperms("$dir/.env") & 0777)->toBe(0600)
        ->and(fileperms($backup) & 0777)->toBe(0600)
        ->and(glob("$dir/.envlens-*"))->toBe([]);

    (new Filesystem)->deleteDirectory($dir);
});

it('throws and leaves the original untouched when the directory is read-only', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('Running as root.');
    }
    if (! posixPermissions()) {
        $this->markTestSkipped('Windows has no read-only directories.');
    }

    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/.env", "OLD=1\n");
    chmod($dir, 0555);

    try {
        expect(fn () => writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n")))->toThrow(RuntimeException::class)
            ->and(file_get_contents("$dir/.env"))->toBe("OLD=1\n");
    } finally {
        chmod($dir, 0755);
        (new Filesystem)->deleteDirectory($dir);
    }
});

it('writes through a symlinked env file', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Symlinks unavailable.');
    }

    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/shared.env", "OLD=1\n");
    symlink("$dir/shared.env", "$dir/.env");

    $backup = writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"));

    expect(is_link("$dir/.env"))->toBeTrue()
        ->and(file_get_contents("$dir/shared.env"))->toBe("NEW=2\n")
        ->and($backup)->toStartWith("$dir/storage/envlens/backups/.env.")
        ->and(file_get_contents($backup))->toBe("OLD=1\n");

    (new Filesystem)->deleteDirectory($dir);
});

it('can write a read-only target and keeps its mode', function (): void {
    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/.env", "OLD=1\n");
    chmod("$dir/.env", 0400);

    $backup = writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"));
    clearstatcache();

    // Windows maps any mode without a write bit to its read-only flag, reported as 0444.
    $readOnly = posixPermissions() ? 0400 : 0444;

    expect(file_get_contents("$dir/.env"))->toBe("NEW=2\n")
        ->and(fileperms("$dir/.env") & 0777)->toBe($readOnly)
        ->and(fileperms($backup) & 0777)->toBe($readOnly)
        ->and(file_get_contents($backup))->toBe("OLD=1\n");

    chmod("$dir/.env", 0644);
    chmod($backup, 0644);

    (new Filesystem)->deleteDirectory($dir);
});

it('writes backups to the given directory, or to an absolute backup_path', function (): void {
    Carbon::setTestNow('2026-10-27 00:00:00');
    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/.env", "OLD=1\n");

    $given = writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"), "$dir/backups-here");
    $absolute = writer(['backup_path' => "$dir/abs"])->write("$dir/.env", EnvFile::fromString("NEW=3\n"));

    expect($given)->toBe("$dir/backups-here/.env.20261027000000")
        ->and(file_get_contents($given))->toBe("OLD=1\n")
        ->and(is_file("$dir/backups-here/.gitignore"))->toBeTrue()
        ->and($absolute)->toBe("$dir/abs/.env.20261027000000")
        ->and(file_get_contents($absolute))->toBe("NEW=2\n");

    (new Filesystem)->deleteDirectory($dir);
});

it('never overwrites a backup made in the same second', function (): void {
    Carbon::setTestNow('2026-10-27 00:00:00');
    $dir = sys_get_temp_dir().'/envlens-w-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/.env", "V=1\n");
    chmod("$dir/.env", 0640);

    $first = writer()->write("$dir/.env", EnvFile::fromString("V=2\n"));
    $second = writer()->write("$dir/.env", EnvFile::fromString("V=3\n"));
    $third = writer()->write("$dir/.env", EnvFile::fromString("V=4\n"));
    clearstatcache();

    expect($first)->toBe("$dir/storage/envlens/backups/.env.20261027000000")
        ->and($second)->toBe("$dir/storage/envlens/backups/.env.20261027000000-1")
        ->and($third)->toBe("$dir/storage/envlens/backups/.env.20261027000000-2")
        ->and(file_get_contents($first))->toBe("V=1\n")
        ->and(file_get_contents($second))->toBe("V=2\n")
        ->and(file_get_contents($third))->toBe("V=3\n")
        ->and(fileperms($second) & 0777)->toBe(posixPermissions() ? 0640 : 0666)
        ->and(fileperms("$dir/.env") & 0777)->toBe(posixPermissions() ? 0640 : 0666);

    (new Filesystem)->deleteDirectory($dir);
});

it('keeps a comment that heads other keys when removing the first of them', function (): void {
    $file = EnvFile::fromString("# Mail\nMAIL_A=1\nMAIL_B=2\n\nOTHER=3\n");
    $plan = new Plan([new Change(ChangeType::Remove, 'MAIL_A')]);

    expect(writer()->apply($file, $plan)->toString())->toBe("# Mail\nMAIL_B=2\n\nOTHER=3\n");
});

it('removes a heading comment once every key under it has gone', function (): void {
    $file = EnvFile::fromString("# Mail\nMAIL_A=1\nMAIL_B=2\n\nOTHER=3\n");
    $change = fn (string $k) => new Change(ChangeType::Remove, $k);

    expect(writer()->apply($file, new Plan([$change('MAIL_A'), $change('MAIL_B')]))->toString())->toBe("\nOTHER=3\n")
        ->and(writer()->apply($file, new Plan([$change('MAIL_B'), $change('MAIL_A')]))->toString())->toBe("\nOTHER=3\n");
});

it('still removes a comment about one key in the middle of a block', function (): void {
    $plan = new Plan([new Change(ChangeType::Remove, 'B')]);

    expect(writer()->apply(EnvFile::fromString("A=1\n# about b\nB=2\nC=3\n"), $plan)->toString())->toBe("A=1\nC=3\n");
});

it('keeps a section heading after a blank line', function (): void {
    $plan = new Plan([new Change(ChangeType::Remove, 'B')]);

    expect(writer()->apply(EnvFile::fromString("A=1\n\n# Section\nB=2\nC=3\n"), $plan)->toString())->toBe("A=1\n\n# Section\nC=3\n");
});

function updatePlan(string $key, string $value): Plan
{
    return new Plan([new Change(ChangeType::Update, $key, $value)]);
}

it('updates a value in place, keeping its position', function (): void {
    $out = writer()->apply(EnvFile::fromString("A=1\nB=2\nC=3\n"), updatePlan('B', 'x'));

    expect($out->toString())->toBe("A=1\nB=x\nC=3\n")->and($out->get('B'))->toBe('x');
});

it('keeps the export prefix and an inline comment on update', function (): void {
    $out = writer()->apply(EnvFile::fromString("export B=2 # note\n"), updatePlan('B', 'x'));

    expect($out->toString())->toBe("export B=x # note\n");
});

it('keeps an inline comment after a quoted value', function (): void {
    $out = writer()->apply(EnvFile::fromString("B=\"a b\" # note\n"), updatePlan('B', 'c d'));

    expect($out->toString())->toBe("B=\"c d\" # note\n");
});

it('does not treat a hash inside a quoted value as a comment', function (): void {
    $out = writer()->apply(EnvFile::fromString("B=\"a # b\"\n"), updatePlan('B', 'x'));

    expect($out->toString())->toBe("B=x\n");
});

it('replaces a multiline quoted value whole', function (): void {
    $out = writer()->apply(EnvFile::fromString("A=1\nB=\"l1\nl2\"\nC=3\n"), updatePlan('B', 'x'));

    expect($out->toString())->toBe("A=1\nB=x\nC=3\n");
});

it('keeps CRLF line endings on update', function (): void {
    $out = writer()->apply(EnvFile::fromString("A=1\r\nB=2\r\n"), updatePlan('B', 'x'));

    expect($out->toString())->toBe("A=1\r\nB=x\r\n");
});

it('keeps a last line without a newline unterminated', function (): void {
    $out = writer()->apply(EnvFile::fromString("A=1\nB=2"), updatePlan('B', 'x'));

    expect($out->toString())->toBe("A=1\nB=x");
});

it('formats the updated value with formatValue', function (): void {
    $out = writer()->apply(EnvFile::fromString("B=2\n"), updatePlan('B', 'a#b'));

    expect($out->toString())->toBe("B=\"a#b\"\n")->and($out->get('B'))->toBe('a#b');
});

it('updates a key written with no equals sign', function (): void {
    $out = writer()->apply(EnvFile::fromString("A=1\nB\n"), updatePlan('B', 'x'));

    expect($out->toString())->toBe("A=1\nB=x\n");
});

it('keeps an inline comment after an empty value', function (string $line, string $expected): void {
    $out = writer()->apply(EnvFile::fromString($line), updatePlan('B', 'x'));

    expect($out->toString())->toBe($expected);
})->with([
    ['B= # note'."\n", 'B=x # note'."\n"],
    ['B=  # note'."\n", 'B=x  # note'."\n"],
    ["B=\t# note\n", "B=x\t# note\n"],
]);

it('refuses a backup directory that is a link and leaves the file alone', function (): void {
    $dir = fixtureProject('basic');
    file_put_contents("$dir/.env", "OLD=1\n");
    mkdir("$dir/public");
    symlink("$dir/public", "$dir/backups");

    expect(fn () => writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"), "$dir/backups/"))
        ->toThrow(RuntimeException::class, 'is a link')
        ->and(file_get_contents("$dir/.env"))->toBe("OLD=1\n")
        ->and(scandir("$dir/public"))->toBe(['.', '..']);
})->skipOnWindows();

it('still backs up when a parent of the backup directory is a link', function (): void {
    // Envoyer and Deployer link storage/ to a shared folder.
    $dir = fixtureProject('basic');
    file_put_contents("$dir/.env", "OLD=1\n");
    mkdir("$dir/shared-storage");
    symlink("$dir/shared-storage", "$dir/linked-storage");

    $backup = writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"), "$dir/linked-storage/envlens/backups");

    expect(file_get_contents((string) $backup))->toBe("OLD=1\n");
})->skipOnWindows();

it('locks an existing backup directory to its owner', function (): void {
    $dir = fixtureProject('basic');
    file_put_contents("$dir/.env", "OLD=1\n");
    writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"), "$dir/backups");
    chmod("$dir/backups", 0755);

    writer()->write("$dir/.env", EnvFile::fromString("NEW=3\n"), "$dir/backups");
    clearstatcache();

    expect(fileperms("$dir/backups") & 0777)->toBe(0700);
})->skipOnWindows();

it('keeps the mode of a backup directory that also holds other files', function (): void {
    // backup_path may point at a folder the app uses; locking it would take the app down.
    $dir = fixtureProject('basic');
    file_put_contents("$dir/.env", "OLD=1\n");
    mkdir("$dir/logs");
    chmod("$dir/logs", 0755);
    file_put_contents("$dir/logs/laravel.log", '');

    writer()->write("$dir/.env", EnvFile::fromString("NEW=2\n"), "$dir/logs");
    clearstatcache();

    expect(fileperms("$dir/logs") & 0777)->toBe(0755);
})->skipOnWindows();

it('keeps 10 backups of a file unless keep_backups says otherwise', function (array $options, int $left): void {
    $dir = fixtureProject('basic');
    file_put_contents("$dir/.env", "OLD=1\n");
    mkdir("$dir/backups");
    foreach (range(10, 21) as $day) {
        touch("$dir/backups/.env.202601{$day}000000", 1_700_000_000);
    }

    $backup = writer($options)->write("$dir/.env", EnvFile::fromString("NEW=2\n"), "$dir/backups");

    expect(glob("$dir/backups/.env.*"))->toHaveCount($left)
        ->and(file_get_contents((string) $backup))->toBe("OLD=1\n");
})->with(['default' => [[], 10], 'three' => [['keep_backups' => 3], 3], 'all' => [['keep_backups' => 0], 13], 'null' => [['keep_backups' => null], 13]]);

it('makes no backup and leaves the old ones when told not to for one write', function (): void {
    $dir = fixtureProject('basic');
    file_put_contents("$dir/.env", "OLD=1\n");
    mkdir("$dir/backups");
    touch("$dir/backups/.env.20260101000000");
    touch("$dir/backups/.env.20260102000000");

    $backup = writer(['keep_backups' => 1])->write("$dir/.env", EnvFile::fromString("NEW=2\n"), "$dir/backups", false);

    expect($backup)->toBeNull()
        ->and(file_get_contents("$dir/.env"))->toBe("NEW=2\n")
        ->and(glob("$dir/backups/.env.*"))->toHaveCount(2);
});

it('keeps the newest backups when many writes fall in one second', function (int $keep): void {
    $this->travelTo('2026-10-27 00:00:00');
    $dir = fixtureProject('basic');
    file_put_contents("$dir/.env", "V=0\n");

    foreach (range(1, 25) as $n) {
        writer(['keep_backups' => $keep])->write("$dir/.env", EnvFile::fromString("V={$n}\n"), "$dir/backups");
    }

    $kept = array_map(fn (string $file): int => (int) substr((string) file_get_contents($file), 2), (array) glob("$dir/backups/.env.*"));
    sort($kept);

    expect($kept)->toBe(range(25 - $keep, 24));
})->with([1, 2, 10]);

it('removes no old backup when the file cannot be replaced', function (): void {
    $dir = fixtureProject('basic');
    mkdir("$dir/app-env");
    mkdir("$dir/backups");
    file_put_contents("$dir/app-env/.env", "OLD=1\n");
    touch("$dir/backups/.env.20260101000000");

    // The clock is read between the temporary file and the rename: lock the folder there, so only the rename fails.
    $now = Carbon::create(2026, 10, 27);
    Carbon::setTestNow(function () use ($dir, $now) {
        chmod("$dir/app-env", 0500);

        return $now;
    });

    try {
        expect(fn () => writer(['keep_backups' => 1])->write("$dir/app-env/.env", EnvFile::fromString("NEW=2\n"), "$dir/backups"))
            ->toThrow(RuntimeException::class, 'could not replace');
    } finally {
        Carbon::setTestNow();
        chmod("$dir/app-env", 0700);
    }

    expect(is_file("$dir/backups/.env.20260101000000"))->toBeTrue()
        ->and(file_get_contents("$dir/app-env/.env"))->toBe("OLD=1\n");
})->skipOnWindows();
