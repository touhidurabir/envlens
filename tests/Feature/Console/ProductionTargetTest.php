<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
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
    touch($path.'/artisan');
    mkdir($path.'/docker');
    file_put_contents($path.'/docker/.env', "APP_ENV=production\n");

    $exit = Artisan::call('env:sync', ['source' => '.env', 'target' => 'docker/.env', '--path' => $path, '--json' => true]);

    expect($exit)->toBe(0)->and(file_get_contents($path.'/docker/.env'))->toContain('APP_NAME=');
});

/** A folder holding a production app in prod/ (with or without its artisan file) and a local one in dev/. */
function sharedServer(bool $artisan = true): string
{
    $www = fixtureProject('basic');
    unlink($www.'/.env');
    (new Filesystem)->copyDirectory(liveProductionProject(), $www.'/prod');
    (new Filesystem)->copyDirectory(localProject(), $www.'/dev');

    if ($artisan) {
        touch($www.'/prod/artisan');
    }

    return $www;
}

it('finds the production app below a --path that is only its parent', function (string $command, array $arguments, string $code, bool $artisan) {
    $www = sharedServer($artisan);

    $exit = Artisan::call($command, $arguments + ['--path' => $www, '--force' => true, '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe($code)
        ->and(file_get_contents($www.'/prod/.env'))->toBe(PRODUCTION_ENV);
})->with([
    'env:set' => ['env:set', ['key' => 'APP_NAME', 'value' => 'evil', '--new' => true, '--file' => 'prod/.env'], 'production'],
    'env:sync' => ['env:sync', ['source' => 'dev/.env', 'target' => 'prod/.env'], 'production'],
    'env:generate' => ['env:generate', ['target' => 'prod/.env', '--source' => 'dev/.env'], 'live-file'],
    'env:cleanup' => ['env:cleanup', ['source' => 'dev/.env', 'target' => 'prod/.env'], 'production'],
])->with(['with artisan' => true, 'without artisan' => false]);

it('finds the production app below a --path that is an app itself', function () {
    $www = sharedServer();
    touch($www.'/artisan');

    Artisan::call('env:set', ['key' => 'OLD_UNUSED', 'value' => '2', '--file' => 'prod/.env', '--path' => $www, '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($www.'/prod/.env'))->toBe(PRODUCTION_ENV);
});

it('finds the production app above a --path inside it', function () {
    $www = sharedServer();
    mkdir($www.'/prod/docker');
    file_put_contents($www.'/prod/docker/.env', "APP_NAME=x\n");

    Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'evil', '--path' => $www.'/prod/docker', '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($www.'/prod/docker/.env'))->toBe("APP_NAME=x\n");
});

it('finds the production app of a target in one of its subfolders', function () {
    $www = sharedServer();
    mkdir($www.'/prod/docker');
    file_put_contents($www.'/prod/docker/.env.example', "A=1\n");

    Artisan::call('env:sync', ['source' => '.env', 'target' => $www.'/prod/docker/.env.example', '--with-values' => true, '--path' => $www.'/dev', '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($www.'/prod/docker/.env.example'))->toBe("A=1\n");
});

it('still changes a local app below a --path that is only its parent', function () {
    $www = sharedServer();

    $exit = Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--file' => 'dev/.env', '--path' => $www, '--json' => true]);

    expect($exit)->toBe(0)->and(file_get_contents($www.'/dev/.env'))->toContain('APP_NAME=y');
});

it('knows the running app\'s env file when --path is elsewhere, whatever it is called', function () {
    $running = localProject();
    $other = localProject();
    app()->setBasePath($running);
    config(['envlens.files.source' => 'env/app.env']);

    foreach ([$running, $other] as $project) {
        mkdir($project.'/env');
        file_put_contents($project.'/env/app.env', "APP_ENV=local\nDB_PASSWORD=fake\n");
    }

    Artisan::call('env:generate', ['target' => $running.'/env/app.env', '--path' => $other, '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('live-file')
        ->and(file_get_contents($running.'/env/app.env'))->toContain('DB_PASSWORD=fake');
});

/** A production app whose .env is a link to a file with another name, kept outside every project. */
function productionWithLinkedEnv(): string
{
    $production = fixtureProject('basic');
    $secrets = fixtureProject('basic');
    unlink($production.'/.env');
    unlink($secrets.'/.env');
    file_put_contents($secrets.'/prod-app.env', PRODUCTION_ENV);
    symlink($secrets.'/prod-app.env', $production.'/.env');

    return $production;
}

it('never writes another production env file that is a link to a file with another name', function (string $command, callable $arguments, string $code) {
    $production = productionWithLinkedEnv();

    $exit = Artisan::call($command, $arguments($production.'/.env') + ['--path' => localProject(), '--force' => true, '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe($code)
        ->and(file_get_contents($production.'/.env'))->toBe(PRODUCTION_ENV);
})->with('write commands')->skipOnWindows();

it('follows a chain of links, absolute or relative', function (callable $link) {
    $production = productionWithLinkedEnv();
    $path = localProject();
    symlink($link($production), $path.'/.env.linked');

    $exit = Artisan::call('env:sync', ['source' => '.env', 'target' => '.env.linked', '--path' => $path, '--force' => true, '--json' => true]);

    expect($exit)->toBe(1)->and(file_get_contents($production.'/.env'))->toBe(PRODUCTION_ENV);
})->with([
    'absolute' => [fn (string $production): string => $production.'/.env'],
    'relative' => [fn (string $production): string => '../'.basename($production).'/.env'],
])->skipOnWindows();

it('still syncs the local app\'s own linked env file', function () {
    $path = localProject();
    $shared = fixtureProject('basic');
    rename($path.'/.env', $shared.'/dev-app.env');
    symlink($shared.'/dev-app.env', $path.'/.env');
    unlink($shared.'/.env');
    file_put_contents($path.'/.env.example', "APP_NAME=\nNEW_KEY=\n");

    $exit = Artisan::call('env:sync', ['source' => '.env.example', 'target' => '.env', '--path' => $path, '--json' => true]);

    expect($exit)->toBe(0)->and(is_link($path.'/.env'))->toBeTrue()
        ->and(file_get_contents($shared.'/dev-app.env'))->toContain('NEW_KEY=');
})->skipOnWindows();

it('refuses a write next to an env file it may not read', function (string $command, array $arguments) {
    $production = liveProductionProject();
    file_put_contents($production.'/.env.staging', "A=1\n");
    chmod($production.'/.env', 0000);

    if (is_readable($production.'/.env')) {
        $this->markTestSkipped('This user can read every file.');
    }

    Artisan::call($command, $arguments + ['--path' => $production, '--json' => true]);
    $error = json_decode(Artisan::output(), true)['error'] ?? [];
    chmod($production.'/.env', 0600);

    expect($error['code'] ?? null)->toBeIn(['production', 'force-required'])
        ->and(file_get_contents($production.'/.env.staging'))->toBe("A=1\n");
})->with([
    'env:set' => ['env:set', ['key' => 'A', 'value' => '2', '--file' => '.env.staging', '--force' => true]],
    'env:sync' => ['env:sync', ['source' => '.env.example', 'target' => '.env.staging']],
]);

it('says when an env file exists but cannot be read', function () {
    $path = localProject();
    chmod($path.'/.env', 0000);

    if (is_readable($path.'/.env')) {
        $this->markTestSkipped('This user can read every file.');
    }

    $exit = Artisan::call('env:keys', ['--path' => $path, '--json' => true]);

    expect($exit)->toBe(2)->and(json_decode(Artisan::output(), true)['error']['message'])->toStartWith('File cannot be read: ');
});

it('only writes files named like env files', function (string $command, callable $arguments, string $target) {
    $path = localProject();
    $before = is_file($path.'/'.$target) ? file_get_contents($path.'/'.$target) : null;

    $exit = Artisan::call($command, $arguments($target) + ['--path' => $path, '--force' => true, '--json' => true]);

    expect($exit)->toBe(2)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('not-env-file')
        ->and(is_file($path.'/'.$target) ? file_get_contents($path.'/'.$target) : null)->toBe($before);
})->with([
    'env:sync' => ['env:sync', fn (string $target): array => ['source' => '.env', 'target' => $target]],
    'env:generate' => ['env:generate', fn (string $target): array => ['target' => $target]],
    'env:cleanup' => ['env:cleanup', fn (string $target): array => ['source' => '.env', 'target' => $target]],
])->with(['artisan', 'composer.json', 'config/app.php', 'storage/envlens/backups/notes.txt']);

it('writes every usual env file name', function (string $target) {
    config(['envlens.files.example' => 'env.dist']);
    $path = localProject();

    expect(Artisan::call('env:generate', ['target' => $target, '--path' => $path, '--force' => true, '--json' => true]))->toBe(0)
        ->and(is_file($path.'/'.$target))->toBeTrue();
})->with(['.env.example', '.env.production', 'docker/app.env', 'env.dist']);

it('treats a trailing slash as the same file', function () {
    $production = liveProductionProject();

    Artisan::call('env:sync', ['source' => '.env', 'target' => $production.'/.env/', '--path' => localProject(), '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($production.'/.env'))->toBe(PRODUCTION_ENV);
});

it('knows a production env file outside every app by its own APP_ENV', function (string $command, callable $arguments, string $code) {
    $secrets = fixtureProject('basic');
    unlink($secrets.'/.env');
    file_put_contents($secrets.'/prod-app.env', PRODUCTION_ENV);
    $path = localProject();
    touch($path.'/artisan');

    $exit = Artisan::call($command, $arguments($secrets.'/prod-app.env') + ['--path' => $path, '--force' => true, '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe($code)
        ->and(file_get_contents($secrets.'/prod-app.env'))->toBe(PRODUCTION_ENV);
})->with('write commands');

it('needs a person for env:set on a production env file outside every app', function () {
    $secrets = fixtureProject('basic');
    unlink($secrets.'/.env');
    file_put_contents($secrets.'/prod-app.env', PRODUCTION_ENV);

    Artisan::call('env:set', ['key' => 'OLD_UNUSED', 'value' => '2', '--file' => 'prod-app.env', '--path' => $secrets, '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($secrets.'/prod-app.env'))->toBe(PRODUCTION_ENV);
});

it('still writes a .env.production template inside a local app', function () {
    $path = localProject();
    touch($path.'/artisan');
    file_put_contents($path.'/.env.production', "APP_ENV=production\n");

    $exit = Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--file' => '.env.production', '--path' => $path, '--json' => true]);

    expect($exit)->toBe(0)->and(file_get_contents($path.'/.env.production'))->toContain('APP_NAME=y');
});

it('refuses --reveal for a production env file, however it is named', function (string $command, callable $arguments) {
    $www = sharedServer();
    file_put_contents($www.'/prod/.env', "APP_ENV=production\nDB_HOST=10.0.0.5\n");

    $exit = Artisan::call($command, $arguments($www) + ['--reveal' => true]);

    expect($exit)->toBe(1)->and(Artisan::output())->toContain('Refusing to reveal values in production')->not->toContain('10.0.0.5');
})->with([
    'env:keys, --path above' => ['env:keys', fn (string $www): array => ['--file' => 'prod/.env', '--path' => $www]],
    'env:keys, absolute' => ['env:keys', fn (string $www): array => ['--file' => $www.'/prod/.env', '--path' => $www.'/dev']],
    'env:compare, source' => ['env:compare', fn (string $www): array => ['source' => $www.'/prod/.env', 'target' => '.env', '--all' => true, '--path' => $www.'/dev']],
    'env:compare, target' => ['env:compare', fn (string $www): array => ['source' => '.env', 'target' => $www.'/prod/.env', '--all' => true, '--path' => $www.'/dev']],
    'env:explain, --path below' => ['env:explain', function (string $www): array {
        mkdir($www.'/prod/docker');
        copy($www.'/prod/.env', $www.'/prod/docker/.env');

        return ['key' => 'DB_HOST', '--path' => $www.'/prod/docker'];
    }],
]);

it('still reveals values of a local app', function () {
    $www = sharedServer();

    expect(Artisan::call('env:keys', ['--file' => 'dev/.env', '--path' => $www, '--reveal' => true]))->toBe(0);
});

it('refuses to copy values out of a production env file', function (string $command, callable $arguments) {
    $www = sharedServer();
    file_put_contents($www.'/prod/.env', "APP_ENV=production\nDB_HOST=10.0.0.5\n");

    $exit = Artisan::call($command, $arguments($www.'/prod/.env') + ['--with-values' => true, '--path' => $www.'/dev', '--json' => true]);

    expect($exit)->toBe(1)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(is_file($www.'/dev/.env.fresh'))->toBeFalse();
})->with([
    'env:sync' => ['env:sync', fn (string $source): array => ['source' => $source, 'target' => '.env.fresh']],
    'env:generate' => ['env:generate', fn (string $source): array => ['target' => '.env.fresh', '--source' => $source]],
]);

it('offers no values to copy from a production env file', function () {
    $www = sharedServer();
    file_put_contents($www.'/prod/.env', "APP_ENV=production\nREPORTS_REGION=eu-secret-region\n");

    $this->artisan('env:sync', ['source' => $www.'/prod/.env', 'target' => '.env.fresh', '--path' => $www.'/dev'])
        ->expectsConfirmation('Write 2 keys to .env.fresh?', 'yes')
        ->assertExitCode(0);

    expect(file_get_contents($www.'/dev/.env.fresh'))->toContain('REPORTS_REGION=')->not->toContain('eu-secret-region');
});

it('refuses env:explain --reveal when one of the files it shows is a link to production', function () {
    $www = sharedServer();
    file_put_contents($www.'/prod/.env', "APP_ENV=production\nDB_HOST=10.0.0.5\n");
    symlink($www.'/prod/.env', $www.'/dev/.env.linked');

    $exit = Artisan::call('env:explain', ['key' => 'DB_HOST', '--path' => $www.'/dev', '--reveal' => true]);

    expect($exit)->toBe(1)->and(Artisan::output())->not->toContain('10.0.0.5');
})->skipOnWindows();

it('finds the production app through a linked folder in it', function () {
    $production = liveProductionProject();
    touch($production.'/artisan');
    $elsewhere = fixtureProject('basic');
    unlink($elsewhere.'/.env');
    file_put_contents($elsewhere.'/app.env', "A=1\n");
    symlink($elsewhere, $production.'/docker');

    Artisan::call('env:sync', ['source' => '.env', 'target' => $production.'/docker/app.env', '--with-values' => true, '--path' => localProject(), '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($elsewhere.'/app.env'))->toBe("A=1\n");
})->skipOnWindows();

it('finds a production env file above the target without artisan or composer.json', function () {
    $production = liveProductionProject();
    mkdir($production.'/docker');
    file_put_contents($production.'/docker/.env', "APP_NAME=x\n");

    Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'evil', '--path' => $production.'/docker', '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($production.'/docker/.env'))->toBe("APP_NAME=x\n");
});

it('does not let a nested production-like env file lock the folders below it in a local app', function () {
    $path = localProject();
    touch($path.'/artisan');
    mkdir($path.'/docker/web', 0777, true);
    file_put_contents($path.'/docker/.env', "APP_ENV=production\n");
    file_put_contents($path.'/docker/web/.env', "APP_NAME=x\n");

    expect(Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--file' => 'docker/web/.env', '--path' => $path, '--json' => true]))->toBe(0);
});

it('knows an app by its composer.json too', function () {
    $www = sharedServer(false);
    touch($www.'/artisan');
    touch($www.'/prod/composer.json');

    Artisan::call('env:set', ['key' => 'OLD_UNUSED', 'value' => '2', '--file' => 'prod/.env', '--path' => $www, '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production');
});

it('does not take a sibling with a longer name for a folder inside --path', function () {
    $www = sharedServer(false);
    touch($www.'/dev/artisan');
    rename($www.'/prod', $www.'/dev-prod');

    Artisan::call('env:sync', ['source' => '.env', 'target' => $www.'/dev-prod/.env', '--path' => $www.'/dev', '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('production')
        ->and(file_get_contents($www.'/dev-prod/.env'))->toBe(PRODUCTION_ENV);
});

it('names the env file that makes a refusal a production one, when it is not the project\'s own', function (string $command, array $arguments) {
    $root = liveProductionProject();
    touch($root.'/composer.json');
    (new Filesystem)->copyDirectory(localProject(), $root.'/api');

    Artisan::call($command, $arguments + ['--path' => $root.'/api', '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['message'])->toContain('Production because of '.str_replace('\\', '/', $root).'/.env.');
})->with([
    ['env:set', ['key' => 'APP_NAME', 'value' => 'y']],
    ['env:sync', []],
    ['env:sync', ['source' => '.env.example', 'target' => '.env', '--force' => true]],
    ['env:generate', ['target' => '.env.new']],
    ['env:cleanup', ['source' => '.env.example', 'target' => '.env']],
    ['env:keys', ['--reveal' => true]],
]);

it('does not name the project\'s own env file', function () {
    Artisan::call('env:sync', ['--path' => liveProductionProject(), '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['message'])->not->toContain('because of');
});

it('suggests a command that reaches the refused file', function (string $command, callable $arguments, callable $expected) {
    $www = sharedServer();
    rename($www.'/prod', $www.'/my prod');
    file_put_contents($www.'/my prod/.env.staging', "A=1\n");

    Artisan::call($command, $arguments($www) + ['--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['message'])->toContain($expected($www));
})->with([
    'env:set, --path' => ['env:set', fn (string $www): array => ['key' => 'A', 'value' => '2', '--file' => '.env.staging', '--path' => $www.'/my prod'],
        fn (string $www): string => 'php artisan env:set A --force --file=.env.staging --path='.escapeshellarg($www.'/my prod')],
    'env:sync, elsewhere' => ['env:sync', fn (string $www): array => ['source' => '.env', 'target' => $www.'/my prod/.env', '--path' => $www.'/dev'],
        fn (string $www): string => 'php artisan env:set KEY --force --path='.escapeshellarg((string) realpath($www.'/my prod'))],
]);

it('takes only a real folder as --path, not a stream URL', function (string $command, array $arguments) {
    $www = sharedServer(false);
    touch($www.'/dev/artisan');
    $url = 'file://'.(str_starts_with($www, '/') ? '' : '/').str_replace('\\', '/', $www).'/dev';

    $exit = Artisan::call($command, $arguments + ['--path' => $url, '--json' => true]);

    expect($exit)->toBe(2)
        ->and(json_decode(Artisan::output(), true)['error']['code'] ?? null)->toBe('missing-path')
        ->and(file_get_contents($www.'/prod/.env'))->toBe(PRODUCTION_ENV);
})->with([
    'read' => ['env:keys', ['--file' => '../prod/.env', '--reveal' => true]],
    'write' => ['env:sync', ['source' => '.env', 'target' => '../prod/.env', '--force' => true]],
]);

it('suggests the real place of a file reached through .. or a linked folder', function (callable $target) {
    $www = sharedServer();

    Artisan::call('env:sync', ['source' => '.env', 'target' => $target($www), '--path' => $www.'/dev', '--force' => true, '--json' => true]);

    expect(json_decode(Artisan::output(), true)['error']['message'])->toEndWith('php artisan env:set KEY --force --path='.$www.'/prod');
})->with([
    '..' => [fn (string $www): string => '../prod/.env'],
    'linked folder' => [function (string $www): string {
        symlink($www.'/prod', $www.'/dev/lnk');

        return 'lnk/.env';
    }],
])->skipOnWindows();
