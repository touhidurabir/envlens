<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/** @return array<string, mixed> */
function auditJson(array $options): array
{
    Artisan::call('env:audit', $options + ['--json' => true]);

    return json_decode(Artisan::output(), true)['data'];
}

/** @return list<array<string, mixed>> */
function findingsCoded(array $data, string $code): array
{
    return array_values(array_filter($data['findings'], static fn (array $f): bool => $f['code'] === $code));
}

it('fails when the env file is not ignored by git, in the audit and in --ci', function () {
    $path = gitRepo();

    $audit = auditJson(['--path' => $path]);
    $ci = auditJson(['--path' => $path, '--ci' => true]);

    expect(findingsCoded($audit, 'env-not-ignored'))->toHaveCount(1)
        ->and(findingsCoded($audit, 'env-not-ignored')[0]['severity'])->toBe('error')
        ->and(findingsCoded($ci, 'env-not-ignored'))->toHaveCount(1)
        ->and(findingsCoded($ci, 'env-not-ignored')[0]['severity'])->toBe('error')
        ->and(findingsCoded($audit, 'env-tracked'))->toBe([]);
});

it('fails when the env file is tracked, even if .gitignore lists it', function () {
    $path = gitRepo(['.gitignore' => ".env\n"]);
    git($path, 'add', '-f', '.env');

    $audit = auditJson(['--path' => $path]);
    $ci = auditJson(['--path' => $path, '--ci' => true]);

    expect(findingsCoded($audit, 'env-tracked'))->toHaveCount(1)
        ->and(findingsCoded($ci, 'env-tracked')[0]['severity'])->toBe('error')
        ->and(findingsCoded($audit, 'env-not-ignored'))->toBe([]);

    $output = Artisan::call('env:audit', ['--path' => $path]) === 1 ? Artisan::output() : '';
    expect($output)->toMatch('/ERROR\s+env-tracked \(1\)/')
        ->toContain('git rm --cached .env');
});

it('is quiet when the env file is ignored and untracked', function () {
    $path = gitRepo(['.gitignore' => "/.env\n"]);

    $data = auditJson(['--path' => $path, '--ci' => true]);

    expect(findingsCoded($data, 'env-tracked'))->toBe([])
        ->and(findingsCoded($data, 'env-not-ignored'))->toBe([]);
});

it('checks the file given with --file', function () {
    $path = gitRepo(['.gitignore' => ".env\n", '.env.staging' => "APP_NAME=x\n"]);

    $data = auditJson(['--path' => $path, '--file' => '.env.staging']);

    expect(findingsCoded($data, 'env-not-ignored'))->toHaveCount(1)
        ->and(findingsCoded($data, 'env-not-ignored')[0]['message'])->toContain('.env.staging');
});

it('skips the git checks outside a git repository', function () {
    $data = auditJson(['--path' => fixtureProject('basic')]);

    expect(findingsCoded($data, 'env-not-ignored'))->toBe([])
        ->and(findingsCoded($data, 'env-tracked'))->toBe([]);
});

it('reports real-looking secrets in other tracked env files, but not filler', function () {
    $token = 'gh'.'p_'.str_repeat('Z9', 18);
    $path = gitRepo([
        '.gitignore' => ".env\n",
        'deploy/.env.production' => "DB_PASSWORD=Pr0dPassw0rd!\nAPP_NAME=Shop\n",
        '.env.testing' => "DB_PASSWORD=password\nSTRIPE_SECRET=\n",
        '.env.backup' => "DEPLOY_VALUE={$token}\n",
    ]);
    git($path, 'add', '-f', 'deploy/.env.production', '.env.testing', '.env.backup', '.env.example');

    $audit = findingsCoded(auditJson(['--path' => $path]), 'example-secret');
    $ci = findingsCoded(auditJson(['--path' => $path, '--ci' => true]), 'example-secret');

    $where = array_map(static fn (array $f): string => $f['key'].' '.$f['detail'], $audit);

    expect($where)->toEqualCanonicalizing(['DB_PASSWORD .env.production:1', 'DEPLOY_VALUE .env.backup:1'])
        ->and($audit[0]['severity'])->toBe('warning')
        ->and($ci)->toHaveCount(2)
        ->and($ci[0]['severity'])->toBe('error')
        ->and(json_encode($audit))->not->toContain('Pr0dPassw0rd')->not->toContain($token);
});

it('reads the committed version of a tracked env file, not the working copy', function () {
    $path = gitRepo(['.gitignore' => ".env\n", '.env.production' => "DB_PASSWORD=Pr0dPassw0rd!\n"]);
    git($path, 'add', '-f', '.env.production');
    file_put_contents($path.'/.env.production', "DB_PASSWORD=\n");

    expect(findingsCoded(auditJson(['--path' => $path]), 'example-secret'))->toHaveCount(1);
});
