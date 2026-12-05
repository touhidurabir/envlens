<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Touhidurabir\EnvLens\Analysis\EnvAnalyzer;
use Touhidurabir\EnvLens\Analysis\FindingCode;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\EnvLensServiceProvider;
use Touhidurabir\EnvLens\Security\SensitivityDetector;

it('merges package config', function () {
    expect(config('envlens.files.example'))->toBe('.env.example');
});

it('publishes config under envlens-config tag', function () {
    $paths = ServiceProvider::pathsToPublish(EnvLensServiceProvider::class, 'envlens-config');

    expect(array_keys($paths))->toHaveCount(1)
        ->and(array_keys($paths)[0])->toEndWith('config/envlens.php');
});

it('provides a fixture project helper', function () {
    mkdir(__DIR__.'/../Fixtures/projects/_tmp', 0777, true);
    file_put_contents(__DIR__.'/../Fixtures/projects/_tmp/.env', "A=1\n");

    try {
        $dir = fixtureProject('_tmp');
        expect(file_get_contents($dir.'/.env'))->toBe("A=1\n")
            ->and($dir)->toBe(realpath($dir));
    } finally {
        unlink(__DIR__.'/../Fixtures/projects/_tmp/.env');
        rmdir(__DIR__.'/../Fixtures/projects/_tmp');
    }
});

it('keeps the 1.2 secret checks on for a config published before 1.2', function () {
    // A published file replaces the whole `sensitive` array, so keys added later are simply absent.
    config(['envlens.sensitive' => ['keys' => ['APP_KEY'], 'patterns' => ['*_SECRET'], 'except' => []]]);
    app()->forgetInstance(EnvAnalyzer::class);
    app()->forgetInstance(SensitivityDetector::class);

    $analyzer = app(EnvAnalyzer::class);
    $env = EnvFile::fromString("VITE_STRIPE_SECRET=\n");
    $token = 'gh'.'p_'.str_repeat('Z9', 18);

    expect(findingsOf($analyzer->audit($env, null, analysisIndex()), FindingCode::SecretInFrontend))->toHaveCount(1)
        ->and(app(SensitivityDetector::class)->isSensitive('ANY', $token))->toBeTrue();
});
