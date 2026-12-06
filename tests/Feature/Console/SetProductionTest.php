<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Touhidurabir\EnvLens\Env\EnvFile;

function productionProject(string $env = "APP_ENV=production\nAPP_NAME=x\n"): string
{
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', $env);
    file_put_contents($path.'/.env.staging', "APP_NAME=s\n");

    return $path;
}

it('refuses an agent in production before asking for anything', function (array $arguments) {
    $path = productionProject();

    Artisan::call('env:set', $arguments + ['--path' => $path, '--json' => true, '--force' => true]);
    $data = json_decode(Artisan::output(), true);

    expect($data['error']['code'])->toBe('production')
        ->and($data['error']['message'])->toContain('php artisan env:set')
        ->and(file_get_contents($path.'/.env'))->toBe("APP_ENV=production\nAPP_NAME=x\n")
        ->and(file_get_contents($path.'/.env.staging'))->toBe("APP_NAME=s\n");
})->with([
    'live file, no value' => [['key' => 'DB_PASSWORD']],
    'live file, value' => [['key' => 'APP_NAME', 'value' => 'y']],
    'other file' => [['key' => 'APP_NAME', 'value' => 'y', '--file' => '.env.staging']],
]);

it('refuses with --no-interaction in production', function () {
    $path = productionProject();

    expect(Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--force' => true, '--no-interaction' => true, '--path' => $path]))->toBe(1)
        ->and(Artisan::output())->toContain('production');
});

it('needs --force in production, before any prompt', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'DB_PASSWORD', '--path' => $path])
        ->expectsOutputToContain('--force')
        ->assertExitCode(1);
});

it('asks for confirmation with --force, defaulting to no', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--force' => true, '--path' => $path])
        ->expectsConfirmation('Change APP_NAME in .env from x to y? This is production.', 'no')
        ->assertExitCode(1);

    expect(file_get_contents($path.'/.env'))->toBe("APP_ENV=production\nAPP_NAME=x\n");

    $this->artisan('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--force' => true, '--path' => $path])
        ->expectsConfirmation('Change APP_NAME in .env from x to y? This is production.', 'yes')
        ->expectsOutputToContain('Backup:')
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env')->get('APP_NAME'))->toBe('y');
});

it('asks once for a new key in production too', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'APP_URL', 'value' => 'https://x.test', '--force' => true, '--path' => $path])
        ->expectsConfirmation('Add APP_URL to .env as https://x.test? This is production.', 'yes')
        ->expectsChoice('Also add APP_URL to which files?', [], ['.env.example' => '.env.example', '.env.staging' => '.env.staging'])
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env')->get('APP_URL'))->toBe('https://x.test');
});

it('asks for a secret twice for the live file in production', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'DB_PASSWORD', '--force' => true, '--path' => $path])
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'Prod-Pa55-word')
        ->expectsQuestion('Type it again to confirm', 'Prod-Pa55-word')
        ->expectsConfirmation('Add DB_PASSWORD to .env (value hidden)? This is production.', 'yes')
        ->expectsChoice('Also add DB_PASSWORD to which files?', [], ['.env.staging' => '.env.staging'])
        ->doesntExpectOutputToContain('Prod-Pa55-word')
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env')->get('DB_PASSWORD'))->toBe('Prod-Pa55-word');
});

it('asks again after a mismatch and gives up after three tries', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'DB_PASSWORD', '--force' => true, '--path' => $path])
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'one')
        ->expectsQuestion('Type it again to confirm', 'two')
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'three')
        ->expectsQuestion('Type it again to confirm', 'four')
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'five')
        ->expectsQuestion('Type it again to confirm', 'six')
        ->assertExitCode(1);

    expect(EnvFile::fromPath($path.'/.env')->has('DB_PASSWORD'))->toBeFalse();
});

it('accepts a match on the second try', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'DB_PASSWORD', '--force' => true, '--path' => $path])
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'one')
        ->expectsQuestion('Type it again to confirm', 'two')
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'Same-Value-1')
        ->expectsQuestion('Type it again to confirm', 'Same-Value-1')
        ->expectsConfirmation('Add DB_PASSWORD to .env (value hidden)? This is production.', 'yes')
        ->expectsChoice('Also add DB_PASSWORD to which files?', [], ['.env.staging' => '.env.staging'])
        ->assertExitCode(0);
});

it('asks for a secret once for another file in production', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'DB_PASSWORD', '--file' => '.env.staging', '--force' => true, '--path' => $path])
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'Stage-Pa55')
        ->expectsConfirmation('Add DB_PASSWORD to .env.staging (value hidden)? This is production.', 'yes')
        ->expectsChoice('Also add DB_PASSWORD to which files?', [], ['.env' => '.env'])
        ->assertExitCode(0);
});

it('allows --dry-run in production with no terminal', function () {
    $path = productionProject();

    Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--dry-run' => true, '--json' => true, '--path' => $path]);
    $data = json_decode(Artisan::output(), true);

    expect($data['data']['dry_run'])->toBeTrue()
        ->and(file_get_contents($path.'/.env'))->toBe("APP_ENV=production\nAPP_NAME=x\n");
});

it('confirms the other files once in production before writing any', function () {
    $path = productionProject();

    $this->artisan('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--force' => true, '--path' => $path])
        ->expectsConfirmation('Add REPORTS_BUCKET to .env as b? This is production.', 'yes')
        ->expectsChoice('Also add REPORTS_BUCKET to which files?', ['.env.staging'], ['.env.example' => '.env.example', '.env.staging' => '.env.staging'])
        ->expectsQuestion('Value for REPORTS_BUCKET in .env.staging', 'sb')
        ->expectsConfirmation('Add REPORTS_BUCKET to .env.staging? This is production.', 'no')
        ->assertExitCode(1);

    expect(file_get_contents($path.'/.env.staging'))->toBe("APP_NAME=s\n");
});

it('refuses a target outside the project', function (callable $target) {
    $outside = productionProject();
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', "APP_ENV=local\nAPP_NAME=x\n");

    Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--path' => $path, '--json' => true, '--file' => $target($outside, $path)]);
    $json = json_decode(Artisan::output(), true);

    expect($json['error']['code'])->toBe('outside-project')
        ->and(file_get_contents($outside.'/.env'))->toBe("APP_ENV=production\nAPP_NAME=x\n");
})->with([
    'absolute path' => [fn (string $outside): string => $outside.'/.env'],
    'parent segments' => [fn (string $outside, string $path): string => str_repeat('../', substr_count($path, '/')).ltrim($outside, '/').'/.env'],
    'symlink' => [function (string $outside, string $path): string {
        if (PHP_OS_FAMILY === 'Windows') {
            test()->markTestSkipped('Creating symlinks needs extra rights on Windows.');
        }

        symlink($outside.'/.env', $path.'/.env.linked');

        return '.env.linked';
    }],
]);

it('treats the running app as production even when --path points elsewhere', function () {
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', "APP_ENV=local\nAPP_NAME=x\n");
    $app = base_path();
    $before = is_file($app.'/.env') ? file_get_contents($app.'/.env') : null;
    file_put_contents($app.'/.env', "APP_ENV=production\n");

    try {
        Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--path' => $path, '--json' => true]);
        $json = json_decode(Artisan::output(), true);
    } finally {
        $before === null ? unlink($app.'/.env') : file_put_contents($app.'/.env', $before);
    }

    expect($json['error']['code'])->toBe('production');
});
