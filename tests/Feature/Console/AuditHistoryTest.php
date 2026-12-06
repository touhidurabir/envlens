<?php

declare(strict_types=1);

use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Artisan;
use Touhidurabir\EnvLens\Support\Git;

/**
 * A repository whose history leaked secrets in several ways: .env committed then removed, a secret
 * in the example file later blanked, one on another branch only, and one in a commit amended away.
 * The current .env still uses one leaked value (DB_PASSWORD) and has rotated another (MAIL_PASSWORD).
 */
function leakyRepo(): string
{
    $path = gitRepo(['.gitignore' => "/vendor\n"], 'stock-13');
    file_put_contents($path.'/.env', "APP_NAME=Shop\nDB_PASSWORD=leaked-db-1\nMAIL_PASSWORD=old-mail-1\n");
    git($path, 'add', '-f', '.env', '.gitignore', '.env.example', 'config');
    git($path, 'commit', '-qm', 'initial');
    git($path, 'rm', '-q', '--cached', '.env');
    file_put_contents($path.'/.gitignore', "/vendor\n.env\n");
    git($path, 'add', '.gitignore');
    git($path, 'commit', '-qm', 'stop tracking .env');

    file_put_contents($path.'/.env.example', "\nSTRIPE_SECRET=leaked-stripe-1\n", FILE_APPEND);
    git($path, 'commit', '-qam', 'example with a secret');
    file_put_contents($path.'/.env.example', str_replace('leaked-stripe-1', '', (string) file_get_contents($path.'/.env.example')));
    git($path, 'commit', '-qam', 'blank it');

    git($path, 'checkout', '-qb', 'side');
    file_put_contents($path.'/.env.staging', "AWS_SECRET_ACCESS_KEY=leaked-aws-1\n");
    git($path, 'add', '-f', '.env.staging');
    git($path, 'commit', '-qm', 'staging');
    git($path, 'checkout', '-q', '-');

    file_put_contents($path.'/prod.env', "REDIS_PASSWORD=leaked-redis-1\n");
    git($path, 'add', '-f', 'prod.env');
    git($path, 'commit', '-qm', 'oops');
    git($path, 'rm', '-q', '--cached', 'prod.env');
    git($path, 'commit', '-q', '--amend', '--allow-empty', '-m', 'oops fixed');
    unlink($path.'/prod.env');

    // Today's .env: DB_PASSWORD is still the leaked value, MAIL_PASSWORD was rotated.
    file_put_contents($path.'/.env', "APP_NAME=Shop\nDB_PASSWORD=leaked-db-1\nMAIL_PASSWORD=new-mail-2\n");

    return $path;
}

/** @return list<array<string, mixed>> */
function historyFindings(array $options, int $exit = 0): array
{
    expect(Artisan::call('env:audit', $options + ['--git-history' => true, '--json' => true]))->toBe($exit);
    $output = Artisan::output();

    foreach (['leaked-db-1', 'old-mail-1', 'leaked-stripe-1', 'leaked-aws-1', 'leaked-redis-1'] as $value) {
        expect($output)->not->toContain($value);
    }

    return array_values(array_filter(json_decode($output, true)['data']['findings'], static fn (array $f): bool => str_starts_with($f['code'], 'history-')));
}

it('finds every secret ever committed in an env file, on any branch or in the reflog', function () {
    $found = historyFindings(['--path' => leakyRepo(), '--fail-on' => 'none']);

    $where = array_map(static fn (array $f): string => $f['key'].' @ '.$f['file'], $found);

    expect($where)->toEqualCanonicalizing([
        'DB_PASSWORD @ .env',
        'MAIL_PASSWORD @ .env',
        'STRIPE_SECRET @ .env.example',
        'AWS_SECRET_ACCESS_KEY @ .env.staging',
        'REDIS_PASSWORD @ prod.env',
    ])->and(array_unique(array_column($found, 'severity')))->toBe(['warning']);

    $byKey = array_column($found, null, 'key');
    expect($byKey['DB_PASSWORD']['detail'])->toEndWith('still in use')
        ->and($byKey['MAIL_PASSWORD']['detail'])->toEndWith('changed since');
});

it('does not fail --ci, and does not read .env there', function () {
    $path = leakyRepo();

    $found = historyFindings(['--path' => $path, '--ci' => true]);

    expect($found)->toHaveCount(5)
        ->and(implode(' ', array_column($found, 'detail')))->not->toContain('still in use')->not->toContain('changed since');
});

it('prints the history findings with a fix step', function () {
    Artisan::call('env:audit', ['--path' => leakyRepo(), '--git-history' => true, '--fail-on' => 'none']);
    $output = Artisan::output();

    expect($output)->toMatch('/WARN\s+history-secret \(5\)/')
        ->toContain('Rotate 5 secrets found in git history')
        ->toMatch('/DB_PASSWORD\s*\.+\s*\.env since [0-9a-f]{8} \d{4}-\d\d-\d\d · still in use/')
        ->toMatch('/MAIL_PASSWORD\s*\.+\s*\.env since [0-9a-f]{8} \d{4}-\d\d-\d\d · changed since/')
        ->toMatch('/history-secret\s+a sensitive value was committed/')
        ->not->toContain('leaked-db-1');
});

it('is not run without the flag', function () {
    Artisan::call('env:audit', ['--path' => leakyRepo(), '--json' => true]);

    expect(Artisan::output())->not->toContain('history-secret');
});

it('needs a git repository', function () {
    $path = fixtureProject('basic');

    expect(Artisan::call('env:audit', ['--path' => $path, '--git-history' => true]))->toBe(2)
        ->and(Artisan::output())->toContain('--git-history needs a git repository');
})->skip(fn () => (new Git(new Factory))->isRepository(sys_get_temp_dir()), 'temp dir is inside a repository');

it('warns that a shallow clone shows only part of the history', function () {
    $source = leakyRepo();
    $clone = fixtureProject('basic').'-shallow';
    $GLOBALS['envLensTempDirs'][] = $clone;
    $url = (PHP_OS_FAMILY === 'Windows' ? 'file:///' : 'file://').str_replace('\\', '/', $source);
    exec('git clone -q --depth 1 '.escapeshellarg($url).' '.escapeshellarg($clone).' 2>&1', $out, $exit);
    expect($exit)->toBe(0);

    // The clone has no vendor/, so stock config reads look undeclared; only the history matters here.
    $found = historyFindings(['--path' => $clone, '--ci' => true, '--fail-on' => 'none']);

    expect(array_column($found, 'code'))->toContain('history-incomplete');
});

it('lets the baseline accept history findings', function () {
    $path = leakyRepo();

    expect(Artisan::call('env:audit', ['--path' => $path, '--ci' => true, '--git-history' => true, '--update-baseline' => true]))->toBe(0);
    $baseline = json_decode((string) file_get_contents($path.'/envlens-baseline.json'), true);

    expect(array_column($baseline['findings'], 'code'))->toContain('history-secret')
        ->and(json_encode($baseline))->toContain('"file":".env.staging"')->not->toContain('leaked-aws-1');

    expect(historyFindings(['--path' => $path, '--ci' => true, '--fail-on' => 'warning']))->toBe([]);
});

it('exits 2 when git cannot read the history it was asked for', function () {
    $factory = new Factory;
    $factory->fake([
        '*rev-parse*--is-inside-work-tree*' => $factory->result("true\n"),
        '*log*' => $factory->result('', 'fatal: bad object', 128),
        '*' => $factory->result('', '', 1),
    ]);
    app()->instance(Git::class, new Git($factory));

    expect(Artisan::call('env:audit', ['--path' => fixtureProject('stock-13'), '--ci' => true, '--git-history' => true]))->toBe(2)
        ->and(Artisan::output())->toContain('could not read the git history');
});

it('says the history is incomplete when some versions could not be read', function () {
    $sha = str_repeat('a', 40);
    $blob = str_repeat('b', 40);
    $factory = new Factory;
    $factory->fake([
        '*rev-parse*--is-inside-work-tree*' => $factory->result("true\n"),
        '*log*' => $factory->result("\x01{$sha} 2026-01-01T00:00:00+00:00\0\n:000000 100644 ".str_repeat('0', 40)." {$blob} A\0.env\0"),
        '*cat-file*' => $factory->result("{$blob} missing\n"),
        '*' => $factory->result('', '', 1),
    ]);
    app()->instance(Git::class, new Git($factory));

    $found = historyFindings(['--path' => fixtureProject('stock-13'), '--ci' => true]);

    expect(array_column($found, 'code'))->toBe(['history-incomplete'])
        ->and($found[0]['message'])->toContain('1 version of an env file could not be read');
});

it('leaves committed test env files that ci.allow_files lists out of the history check', function () {
    $path = gitRepo(['.gitignore' => ".env\n", '.env.testing' => 'APP_KEY=base64:'.base64_encode(str_repeat('k', 32))."\n"], 'stock-13');
    git($path, 'add', '-f', '.env.testing', 'config', '.env.example', '.gitignore');
    git($path, 'commit', '-qm', 'test env');

    expect(historyFindings(['--path' => $path, '--ci' => true]))->toBe([]);
});
