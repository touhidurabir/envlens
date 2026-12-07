<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

const PRODUCTION_ENV = "APP_ENV=production\nOLD_UNUSED=1\n";

/** A project that is not production, to point --path at. */
function localProject(): string
{
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', "APP_ENV=local\nAPP_NAME=x\n");

    return $path;
}

function liveProductionProject(): string
{
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', PRODUCTION_ENV);

    return $path;
}

dataset('write commands', [
    'env:sync' => ['env:sync', fn (string $target): array => ['source' => '.env', 'target' => $target], 'production'],
    'env:generate' => ['env:generate', fn (string $target): array => ['target' => $target], 'live-file'],
    'env:cleanup' => ['env:cleanup', fn (string $target): array => ['source' => '.env', 'target' => $target], 'production'],
]);

it('never writes the running production app\'s env file through another --path', function (string $command, callable $arguments, string $code) {
    $production = liveProductionProject();
    app()->setBasePath($production);

    $exit = Artisan::call($command, $arguments($production.'/.env') + ['--path' => localProject(), '--force' => true, '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe($code)
        ->and(file_get_contents($production.'/.env'))->toBe(PRODUCTION_ENV);
})->with('write commands');

it('never writes the env file of another production project', function (string $command, callable $arguments, string $code) {
    $production = liveProductionProject();

    $exit = Artisan::call($command, $arguments($production.'/.env') + ['--path' => localProject(), '--force' => true, '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe($code)
        ->and(file_get_contents($production.'/.env'))->toBe(PRODUCTION_ENV);
})->with('write commands');

it('follows a link inside the project to a production env file', function () {
    $production = liveProductionProject();
    $path = localProject();
    symlink($production.'/.env', $path.'/.env.linked');

    $exit = Artisan::call('env:sync', ['source' => '.env', 'target' => '.env.linked', '--path' => $path, '--force' => true, '--json' => true]);

    expect($exit)->toBe(1)->and(file_get_contents($production.'/.env'))->toBe(PRODUCTION_ENV);
})->skipOnWindows();

it('needs --force for another file of a production project', function () {
    $production = liveProductionProject();
    file_put_contents($production.'/.env.example', "APP_ENV=\n");

    Artisan::call('env:sync', ['source' => '.env', 'target' => $production.'/.env.example', '--path' => localProject(), '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('force-required')
        ->and(file_get_contents($production.'/.env.example'))->toBe("APP_ENV=\n");
});

it('refuses --reveal when the running app is production, whatever --path says', function () {
    app()->setBasePath(liveProductionProject());

    $this->artisan('env:keys', ['--reveal' => true, '--path' => localProject()])->assertExitCode(1);
});

it('counts a configured production environment that --env hides', function () {
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', "APP_NAME=x\n");
    app()->setBasePath($path);
    // APP_ENV set by the server, not in .env; --env=local only changes what environment() says.
    config(['app.env' => 'production']);
    app()['env'] = 'local';

    Artisan::call('env:sync', ['source' => '.env.example', 'target' => '.env', '--path' => $path, '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\n");
});

it('still writes a file outside the project when nothing there is production', function () {
    $other = localProject();
    file_put_contents($other.'/.env.example', "APP_ENV=\n");

    $exit = Artisan::call('env:sync', ['source' => '.env', 'target' => $other.'/.env.example', '--path' => localProject(), '--json' => true]);

    expect($exit)->toBe(0)->and(file_get_contents($other.'/.env.example'))->toContain('APP_NAME=');
});

it('does not mistake a production-like env file in a subfolder for the app\'s own', function () {
    $path = localProject();
    mkdir($path.'/docker');
    file_put_contents($path.'/docker/.env', "APP_ENV=production\n");

    $exit = Artisan::call('env:sync', ['source' => '.env', 'target' => 'docker/.env', '--path' => $path, '--json' => true]);

    expect($exit)->toBe(0)->and(file_get_contents($path.'/docker/.env'))->toContain('APP_NAME=');
});
