<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Touhidurabir\EnvLens\Console\EnvLensCommand;

it('exits 2 when --path does not exist', function () {
    $this->artisan('env:keys', ['--path' => '/definitely/not/here'])
        ->expectsOutputToContain('Path not found: /definitely/not/here')
        ->assertExitCode(2);
});

it('treats any spelling of the app env file as the app env file in production', function (string $command, array $arguments, ?string $existing) {
    $this->app['env'] = 'production';
    $path = fixtureProject('basic');

    if ($existing === null) {
        unlink($path.'/.env');
    }

    // On a case-sensitive filesystem .ENV is its own file, and it has to exist for cleanup to reach the guard.
    if ($existing !== null && ! is_file($path.'/.ENV')) {
        file_put_contents($path.'/.ENV', "APP_NAME=x\n");
    }

    $before = is_file($path.'/.env') ? file_get_contents($path.'/.env') : null;
    $beforeOther = is_file($path.'/.ENV') ? file_get_contents($path.'/.ENV') : null;
    $code = Artisan::call($command, ['--path' => $path, '--force' => true, '--no-interaction' => true] + $arguments);

    expect($code)->toBe(1);
    expect(is_file($path.'/.env') ? file_get_contents($path.'/.env') : null)->toBe($before);
    expect(is_file($path.'/.ENV') ? file_get_contents($path.'/.ENV') : null)->toBe($beforeOther);
})->with([
    'sync, dot slash, absent' => ['env:sync', ['source' => '.env.example', 'target' => './.env'], null],
    'sync, parent segment, absent' => ['env:sync', ['source' => '.env.example', 'target' => 'app/../.env'], null],
    'generate, dot slash, absent' => ['env:generate', ['target' => './.env', '--source' => '.env.example'], null],
    'sync, other case, existing' => ['env:sync', ['source' => '.env.example', 'target' => '.ENV'], 'yes'],
    'cleanup, other case, existing' => ['env:cleanup', ['source' => '.env.example', 'target' => '.ENV'], 'yes'],
]);

it('prints a refusal as a JSON error envelope', function () {
    $probe = new class extends EnvLensCommand
    {
        protected $signature = 'envlens:probe';

        protected function perform(): int
        {
            return $this->jsonError('envlens:probe', 'nope', 'Not allowed.');
        }
    };
    $this->app->make(Kernel::class)->registerCommand($probe);

    expect(Artisan::call('envlens:probe'))->toBe(1)
        ->and(json_decode(Artisan::output(), true))->toBe(['schema' => 1, 'command' => 'envlens:probe', 'error' => ['code' => 'nope', 'message' => 'Not allowed.']]);
});

it('reports a missing file as a JSON error from the write commands', function (string $command, array $arguments) {
    $path = fixtureProject('basic');

    $code = Artisan::call($command, $arguments + ['--path' => $path, '--json' => true]);
    $json = json_decode(Artisan::output(), true);

    expect($code)->toBe(2)
        ->and($json['command'])->toBe($command)
        ->and($json['error']['code'])->toBe('missing-file')
        ->and($json['error']['message'])->toContain('.env.nope');
})->with([
    'sync' => ['env:sync', ['source' => '.env.nope']],
    'generate' => ['env:generate', ['--source' => '.env.nope']],
    'cleanup' => ['env:cleanup', ['target' => '.env.nope']],
]);

it('reports a write failure as a JSON error', function () {
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env.example', "APP_ENV=local\n");
    config(['envlens.write.backup_path' => $path.'/.env.example/not-a-dir']);

    $code = Artisan::call('env:sync', ['--path' => $path, '--json' => true]);

    expect($code)->toBe(1)->and(json_decode(Artisan::output(), true)['error']['code'])->toBe('write-failed');
});

it('reports a --path that does not exist as a JSON error', function () {
    $exit = Artisan::call('env:keys', ['--path' => '/definitely/not/here', '--json' => true]);

    expect($exit)->toBe(2)
        ->and(json_decode(Artisan::output(), true)['error'] ?? null)->toBe(['code' => 'missing-path', 'message' => 'Path not found: /definitely/not/here']);
});

it('leaves a production env file to a person, not to an edit by hand', function (string $command) {
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', "APP_ENV=production\n");

    Artisan::call($command, ['source' => '.env.example', 'target' => '.env', '--path' => $path, '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['message'])->toContain('Only a person')->not->toContain('by hand');
})->with(['env:sync', 'env:cleanup']);

it('reports every production refusal as one JSON document', function (string $command, array $arguments) {
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', "APP_ENV=production\nAPP_NAME=x\n");

    $exit = Artisan::call($command, $arguments + ['--path' => $path, '--json' => true]);
    $json = json_decode(Artisan::output(), true);

    expect($exit)->toBe(1)
        ->and($json['command'] ?? null)->toBe($command)
        ->and($json['error']['code'] ?? null)->toBe('production')
        ->and($json['error']['message'])->toStartWith('Refusing to');
})->with([
    ['env:keys', ['--reveal' => true]],
    ['env:compare', ['--reveal' => true]],
    ['env:explain', ['key' => 'APP_NAME', '--reveal' => true]],
    ['env:audit', ['--ci' => true, '--update-baseline' => true]],
    ['env:validate', ['--init' => true]],
    ['env:generate', ['target' => '.env.new', '--with-values' => true]],
    ['env:sync', ['--with-values' => true]],
    ['env:set', ['key' => 'APP_NAME', 'value' => 'y']],
]);
