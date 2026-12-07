<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Exceptions\ProductionGuardException;
use Touhidurabir\EnvLens\Support\ProductionGuard;

function tempProject(?string $env): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'envlens-guard-'.str_replace('.', '', uniqid('', true));
    mkdir($dir);
    $GLOBALS['envLensTempDirs'][] = $dir;
    if ($env !== null) {
        file_put_contents($dir.'/.env', $env);
    }

    return $dir;
}

it('is production when the app environment is production', function (): void {
    $this->app['env'] = 'production';
    expect((new ProductionGuard($this->app, ['production']))->isProduction(tempProject(null)))->toBeTrue();
});

it('reads APP_ENV from the project .env', function (?string $env, bool $expected): void {
    expect((new ProductionGuard($this->app, ['production']))->isProduction(tempProject($env)))->toBe($expected);
})->with([
    'production' => ["APP_ENV=production\n", true],
    'local' => ["APP_ENV=local\n", false],
    'missing file' => [null, false],
    'case sensitive' => ["APP_ENV=Production\n", false],
]);

it('supports custom environments', function (): void {
    expect((new ProductionGuard($this->app, ['prod', 'live']))->isProduction(tempProject("APP_ENV=live\n")))->toBeTrue();
});

it('allows outside production', function (): void {
    (new ProductionGuard($this->app, ['production']))->ensureAllowed(tempProject("APP_ENV=local\n"), 'write');

    expect(true)->toBeTrue();
});

it('refuses in production', function (): void {
    $guard = new ProductionGuard($this->app, ['production']);
    $guard->ensureAllowed(tempProject("APP_ENV=production\n"), 'write');
})->throws(ProductionGuardException::class, 'Refusing to write in production.');

it('is not production when no environments are listed', function () {
    $app = app();
    $app['env'] = 'local';

    expect((new ProductionGuard($app, []))->isProduction(fixtureProject('basic')))->toBeFalse();
});

it('reads APP_ENV from the configured source file', function () {
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env.prod', "APP_ENV=production\n");
    $app = app();
    $app['env'] = 'local';

    expect((new ProductionGuard($app, ['production'], '.env.prod'))->isProduction($path))->toBeTrue()
        ->and((new ProductionGuard($app, ['production']))->isProduction($path))->toBeFalse();
});

it('matches patterns the same way everywhere', function (callable $arrange): void {
    $project = tempProject($arrange($this->app));

    expect((new ProductionGuard($this->app, ['prod*']))->isProduction($project))->toBeTrue();
})->with([
    'environment' => [function ($app): string {
        $app['env'] = 'production';

        return "APP_NAME=x\n";
    }],
    'configured' => [function ($app): string {
        config(['app.env' => 'production']);

        return "APP_NAME=x\n";
    }],
    'env file' => [fn ($app): string => "APP_ENV=prod-eu\n"],
]);

it('counts an env file it may not read as production', function (): void {
    $project = tempProject("APP_ENV=production\n");
    chmod($project.'/.env', 0000);

    if (is_readable($project.'/.env')) {
        $this->markTestSkipped('This user can read every file.');
    }

    expect((new ProductionGuard($this->app, ['production']))->isProduction($project))->toBeTrue()
        ->and((new ProductionGuard($this->app, []))->isProduction($project))->toBeFalse();
});
