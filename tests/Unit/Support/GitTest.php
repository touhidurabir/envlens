<?php

declare(strict_types=1);

use Illuminate\Process\Factory;
use Touhidurabir\EnvLens\Support\Git;

function realGit(): Git
{
    return new Git(new Factory);
}

it('knows whether a path is tracked and whether git ignores it', function () {
    $dir = gitRepo(['.gitignore' => ".env\n"]);
    $git = realGit();

    expect($git->isRepository($dir))->toBeTrue()
        ->and($git->isTracked($dir, '.env'))->toBeFalse()
        ->and($git->isIgnored($dir, '.env'))->toBeTrue()
        ->and($git->isIgnored($dir, '.env.example'))->toBeFalse();

    git($dir, 'add', '-f', '.env');

    expect($git->isTracked($dir, '.env'))->toBeTrue()
        ->and($git->isIgnored($dir, '.env'))->toBeTrue();
});

it('says a missing file is not ignored when no rule covers it', function () {
    $dir = gitRepo();
    unlink($dir.'/.env');

    expect(realGit()->isIgnored($dir, '.env'))->toBeFalse()
        ->and(realGit()->isTracked($dir, '.env'))->toBeFalse();
});

it('returns null outside a git repository', function () {
    $dir = fixtureProject('basic');
    $git = realGit();

    // The temp dir must not sit inside another repository for this test to mean anything.
    if ($git->isRepository(dirname($dir))) {
        $this->markTestSkipped('The temp directory is inside a git repository.');
    }

    expect($git->isRepository($dir))->toBeFalse()
        ->and($git->isTracked($dir, '.env'))->toBeNull()
        ->and($git->isIgnored($dir, '.env'))->toBeNull()
        ->and($git->trackedEnvFiles($dir))->toBeNull()
        ->and($git->history($dir))->toBeNull();
});

it('lists tracked env files anywhere but vendor and node_modules, without encrypted ones', function () {
    $dir = gitRepo([
        'deploy/.env.production' => "A=1\n",
        'docker/app.env' => "B=2\n",
        '.env.production.encrypted' => 'x',
        'vendor/pkg/.env.testing' => "C=3\n",
        'node_modules/x/.env' => "D=4\n",
        'notes.txt' => 'hi',
    ]);
    git($dir, 'add', '-f', '.');

    expect(realGit()->trackedEnvFiles($dir))->toEqualCanonicalizing(['.env', '.env.example', 'deploy/.env.production', 'docker/app.env']);
});

it('reads the staged contents of paths and blobs in one call', function () {
    $dir = gitRepo(['.env.production' => "SECRET_X=one\n"]);
    git($dir, 'add', '-f', '.env.production');
    file_put_contents($dir.'/.env.production', "SECRET_X=changed-on-disk\n");
    $blob = trim(git($dir, 'rev-parse', ':.env.production'));

    $read = realGit()->read($dir, [':.env.production', $blob, ':missing.env']);

    expect($read)->toBe([':.env.production' => "SECRET_X=one\n", $blob => "SECRET_X=one\n"]);
});

it('finds every version of every env file in history, on all branches and in the reflog', function () {
    $dir = gitRepo(['.gitignore' => "/vendor\n"]);
    git($dir, 'add', '-f', '.env', '.gitignore');
    git($dir, 'commit', '-qm', 'one');
    file_put_contents($dir.'/.env', "APP_KEY=changed\n");
    git($dir, 'commit', '-qam', 'two');
    git($dir, 'rm', '-q', '--cached', '.env');
    git($dir, 'commit', '-qm', 'untrack');

    git($dir, 'checkout', '-qb', 'side');
    file_put_contents($dir.'/.env.staging', "S=1\n");
    git($dir, 'add', '-f', '.env.staging');
    git($dir, 'commit', '-qm', 'side');
    git($dir, 'checkout', '-q', '-');

    // A commit amended away is reachable only through the reflog.
    file_put_contents($dir.'/prod.env', "P=1\n");
    git($dir, 'add', '-f', 'prod.env');
    git($dir, 'commit', '-qm', 'leak');
    git($dir, 'rm', '-q', '--cached', 'prod.env');
    git($dir, 'commit', '-q', '--amend', '--allow-empty', '-m', 'gone');

    $history = realGit()->history($dir);
    $paths = array_count_values(array_map(static fn (array $v): string => $v['path'], $history));
    ksort($paths);

    expect($paths)->toBe(['.env' => 2, '.env.staging' => 1, 'prod.env' => 1])
        ->and($history[0])->toHaveKeys(['commit', 'date', 'path', 'blob'])
        ->and($history[0]['commit'])->toMatch('/^[0-9a-f]{40}$/')
        ->and($history[0]['blob'])->toMatch('/^[0-9a-f]{40}$/');
});

it('reports whether the clone is shallow', function () {
    $dir = gitRepo();
    git($dir, 'add', '-f', '.env');
    git($dir, 'commit', '-qm', 'one');

    expect(realGit()->isShallow($dir))->toBeFalse();
});

it('treats a failing or missing git as unknown instead of throwing', function (int $exit) {
    $factory = new Factory;
    $factory->fake(['*' => $factory->result('', 'fatal: detected dubious ownership', $exit)]);
    $git = new Git($factory);

    expect($git->isRepository('/tmp'))->toBeFalse()
        ->and($git->isTracked('/tmp', '.env'))->toBeNull()
        ->and($git->isIgnored('/tmp', '.env'))->toBeNull()
        ->and($git->history('/tmp'))->toBeNull()
        ->and($git->read('/tmp', ['abc']))->toBe([]);
})->with([128, 127]);

it('treats a process that cannot start as unknown', function () {
    $factory = new Factory;
    $factory->fake(['*' => static fn () => throw new RuntimeException('cannot start')]);

    expect((new Git($factory))->isTracked('/tmp', '.env'))->toBeNull();
});

it('parses the raw history format, skipping deletions and encrypted files', function () {
    $zero = str_repeat('0', 40);
    $a = str_repeat('a', 40);
    $b = str_repeat('b', 40);
    $c = str_repeat('c', 40);
    $out = "\x01".str_repeat('1', 40)." 2026-01-02T03:04:05+00:00\0\n"
        .":000000 100644 {$zero} {$a} A\0.env\0"
        .":100644 000000 {$b} {$zero} D\0old.env\0"
        .":000000 100644 {$zero} {$c} A\0.env.production.encrypted\0"
        ."\x01".str_repeat('2', 40)." 2026-01-03T00:00:00+00:00\0\n"
        .":100644 100644 {$a} {$b} M\0dir/.env.local\0";

    $factory = new Factory;
    $factory->fake(['*' => $factory->result($out)]);

    expect((new Git($factory))->history('/tmp'))->toBe([
        ['commit' => str_repeat('1', 40), 'date' => '2026-01-02T03:04:05+00:00', 'path' => '.env', 'blob' => $a],
        ['commit' => str_repeat('2', 40), 'date' => '2026-01-03T00:00:00+00:00', 'path' => 'dir/.env.local', 'blob' => $b],
    ]);
});

it('reads paths relative to the base path, not the repository root', function () {
    $root = gitRepo(['app/.env.production' => "DB_PASSWORD=app-one\n", '.env.production' => "X=1\n", 'app/sp ace/.env' => "Y=2\n"]);
    git($root, 'add', '-f', 'app/.env.production', '.env.production', 'app/sp ace/.env');

    $read = realGit()->read($root.'/app', [':./.env.production', ':./sp ace/.env']);

    expect($read)->toBe([':./.env.production' => "DB_PASSWORD=app-one\n", ':./sp ace/.env' => "Y=2\n"])
        ->and(realGit()->trackedEnvFiles($root.'/app'))->toEqualCanonicalizing(['.env.production', 'sp ace/.env']);
});

it('cannot be steered by a spec with a newline, a space or a missing object', function () {
    $dir = gitRepo(['a.env' => "A=1\n", 'b.env' => "B=2\n"]);
    git($dir, 'add', '-f', 'a.env', 'b.env');

    $read = realGit()->read($dir, [":./x\nHEAD:a.env", ':./no such file.env', ':./b.env', ':./a.env']);

    expect($read)->toBe([':./b.env' => "B=2\n", ':./a.env' => "A=1\n"]);
});

it('skips objects over 1 MiB without reading them', function () {
    $dir = gitRepo(['big.env' => str_repeat("A=1\n", 300000), 'small.env' => "B=2\n"]);
    git($dir, 'add', '-f', 'big.env', 'small.env');

    expect(realGit()->read($dir, [':./big.env', ':./small.env']))->toBe([':./small.env' => "B=2\n"]);
});

it('treats a user-supplied path literally, not as pathspec magic', function () {
    $dir = gitRepo();
    git($dir, 'add', '-f', '.env');

    expect(realGit()->isTracked($dir, ':(exclude)nothing'))->toBeFalse()
        ->and(realGit()->isTracked($dir, '*.env'))->toBeFalse()
        ->and(realGit()->isTracked($dir, '.env'))->toBeTrue()
        ->and(realGit()->isIgnored($dir, ':(exclude)nothing'))->toBeFalse();
});

it('includes the root commit even when log.showRoot is off', function () {
    $dir = gitRepo();
    git($dir, 'config', 'log.showRoot', 'false');
    git($dir, 'add', '-f', '.env');
    git($dir, 'commit', '-qm', 'root');

    expect(array_column(realGit()->history($dir), 'path'))->toBe(['.env']);
});

it('never runs a program the repository configures as fsmonitor', function () {
    $dir = gitRepo();
    $marker = $dir.'/fsmonitor-ran';
    file_put_contents($dir.'/monitor.sh', "#!/bin/sh\ntouch '{$marker}'\n");
    chmod($dir.'/monitor.sh', 0755);
    git($dir, 'add', '-f', '.env');
    git($dir, 'config', 'core.fsmonitor', $dir.'/monitor.sh');

    $git = realGit();
    $git->isTracked($dir, '.env');
    $git->trackedEnvFiles($dir);
    $git->isIgnored($dir, '.env');

    expect(file_exists($marker))->toBeFalse();
})->skip(! posixPermissions(), 'needs a POSIX shell script');

it('cannot be made to skip env files by a path that looks like a record separator', function () {
    $zero = str_repeat('0', 40);
    [$a, $b, $c] = [str_repeat('a', 40), str_repeat('b', 40), str_repeat('c', 40)];
    $commit = str_repeat('1', 40);
    $out = "\x01{$commit} 2026-01-02T03:04:05+00:00\0\n"
        .":000000 100644 {$zero} {$a} A\0x\x01".str_repeat('9', 40)." 2026-01-01T00:00:00+00:00.env\0"
        .":000000 100644 {$zero} {$b} A\0zz.env\0"
        .":000000 100644 {$zero} {$c} A\0:000000 100644 fake.env\0";

    $factory = new Factory;
    $factory->fake(['*' => $factory->result($out)]);
    $history = (new Git($factory))->history('/tmp');

    expect(array_column($history, 'blob'))->toBe([$a, $b, $c])
        ->and(array_unique(array_column($history, 'commit')))->toBe([$commit]);
});
