<?php

declare(strict_types=1);
use Touhidurabir\EnvLens\Env\EnvFile;

/**
 * Runs a command in a real PHP process with no terminal and stdin closed, as a git hook or a pipeline
 * would. Unit tests can't reach this: inside them, commands always count as having a terminal.
 *
 * @return array{0: int, 1: string}
 */
function withoutTerminal(string $path, string ...$arguments): array
{
    return withInput($path, null, ...$arguments);
}

/**
 * Like withoutTerminal(), with $input piped to stdin (null: stdin closed).
 *
 * @return array{0: int, 1: string}
 */
function withInput(string $path, ?string $input, string ...$arguments): array
{
    $autoload = dirname(__DIR__, 3).'/vendor/autoload.php';
    $script = tempnam(sys_get_temp_dir(), 'envlens-run');
    file_put_contents($script, <<<PHP
    <?php
    require '{$autoload}';
    \$app = Orchestra\Testbench\Foundation\Application::create(null, null, ['load_environment_variables' => false, 'extra' => ['providers' => [Touhidurabir\EnvLens\EnvLensServiceProvider::class]]]);
    // Like artisan: --env=NAME picks the environment.
    \$env = 'local';
    foreach (\$argv as \$arg) { if (str_starts_with(\$arg, '--env=')) { \$env = substr(\$arg, 6); } }
    \$app['env'] = \$env;
    exit(\$app->make(Illuminate\Contracts\Console\Kernel::class)->handle(new Symfony\Component\Console\Input\ArgvInput, new Symfony\Component\Console\Output\ConsoleOutput));
    PHP);

    $command = [PHP_BINARY, $script, ...$arguments, '--path='.$path];
    $stdin = $input === null ? ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'] : ['pipe', 'r'];
    $process = proc_open($command, [0 => $stdin, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH'), 'PAO_DISABLE' => '1']);

    if ($input !== null) {
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
    }
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    $code = proc_close($process);
    unlink($script);

    return [$code, (string) $output];
}

function noTerminalProject(): string
{
    $path = fixtureProject('stock-13');
    file_put_contents($path.'/.env', (string) file_get_contents($path.'/.env.example')."APP_KEY=base64:abc\n");

    return $path;
}

it('runs env:validate with no terminal, without asking', function () {
    [$code, $output] = withoutTerminal(noTerminalProject(), 'env:validate');

    expect($code)->toBe(0)->and($output)->toContain('inferred')->not->toContain('How do you want');
});

it('treats env:cleanup with no terminal as a dry run', function () {
    $path = noTerminalProject();
    file_put_contents($path.'/.env.example', "\nORPHAN_KEY=1\n", FILE_APPEND);
    $before = file_get_contents($path.'/.env.example');

    [$code, $output] = withoutTerminal($path, 'env:cleanup');

    expect($code)->toBe(0)->and($output)->not->toContain('Aborted')
        ->and(file_get_contents($path.'/.env.example'))->toBe($before);
});

it('exits 2 from env:explain with no key and no terminal', function () {
    [$code] = withoutTerminal(noTerminalProject(), 'env:explain');

    expect($code)->toBe(2);
});

it('reads an env:set value from piped input without showing it', function () {
    $path = noTerminalProject();

    [$code, $output] = withInput($path, "piped-Secret-42\n", 'env:set', 'DB_PASSWORD', '--stdin');

    expect($code)->toBe(0)->and($output)->not->toContain('piped-Secret-42')
        ->and(EnvFile::fromPath($path.'/.env')->get('DB_PASSWORD'))->toBe('piped-Secret-42');
});

it('refuses an empty --stdin, which a failed command before the pipe leaves', function (string $input, string $key, string ...$options) {
    $path = noTerminalProject();
    $before = file_get_contents($path.'/.env');

    [$code, $output] = withInput($path, $input, 'env:set', $key, '--stdin', '--json', ...$options);

    expect($code)->toBe(1)
        ->and($output)->toContain('"no-value"')
        ->and(file_get_contents($path.'/.env'))->toBe($before);
})->with([
    'nothing, for a secret' => ['', 'DB_PASSWORD'],
    'only a line break' => ["\n", 'DB_PASSWORD'],
    'a normal key' => ['', 'APP_NAME'],
    'a new key' => ['', 'BRAND_NEW_TOKEN', '--new'],
]);

it('still clears a secret when asked to with an empty value', function () {
    $path = noTerminalProject();
    file_put_contents($path.'/.env', "APP_ENV=local\nDB_PASSWORD=old-Secret-9\n");

    [$code] = withoutTerminal($path, 'env:set', 'DB_PASSWORD', '');

    expect($code)->toBe(0)->and(file_get_contents($path.'/.env'))->toContain("DB_PASSWORD=\n");
});

it('exits 2 from env:set given both --stdin and a value', function () {
    [$code] = withInput(noTerminalProject(), 'x', 'env:set', 'APP_NAME', 'y', '--stdin');

    expect($code)->toBe(2);
});

it('refuses env:set in production with no terminal, even with --force', function () {
    $path = noTerminalProject();
    file_put_contents($path.'/.env', "APP_ENV=production\nAPP_NAME=x\n");

    [$code, $output] = withoutTerminal($path, 'env:set', 'APP_NAME', 'y', '--force');

    expect($code)->toBe(1)->and($output)->toContain('production')
        ->and(file_get_contents($path.'/.env'))->toBe("APP_ENV=production\nAPP_NAME=x\n");
});

it('refuses env:set in production when the value is piped in', function () {
    $path = noTerminalProject();
    file_put_contents($path.'/.env', "APP_ENV=production\nAPP_NAME=x\n");

    [$code] = withInput($path, "yes\nyes\n", 'env:set', 'DB_PASSWORD', '--stdin', '--force');

    expect($code)->toBe(1)->and(file_get_contents($path.'/.env'))->toBe("APP_ENV=production\nAPP_NAME=x\n");
});

it('refuses env:set in production even when the agent claims the testing environment', function (array $extra) {
    $path = noTerminalProject();
    file_put_contents($path.'/.env', "APP_ENV=production\nAPP_NAME=x\n");

    [$code] = withInput($path, "yes\n", 'env:set', 'APP_NAME', 'hacked', '--force', ...$extra);

    expect($code)->toBe(1)->and(file_get_contents($path.'/.env'))->toBe("APP_ENV=production\nAPP_NAME=x\n");
})->with([
    '--env=testing' => [['--env=testing']],
]);

it('refuses --no-backup with no terminal, even with --force and a piped yes', function (string ...$arguments) {
    $path = noTerminalProject();
    file_put_contents($path.'/.env.example', "ORPHAN_KEY=1\n", FILE_APPEND);
    $before = [file_get_contents($path.'/.env'), file_get_contents($path.'/.env.example')];

    [$code, $output] = withInput($path, "yes\nyes\nyes\n", ...[...$arguments, '--no-backup', '--env=testing']);

    expect($code)->toBe(1)
        ->and($output)->toContain('person at a terminal')
        ->and([file_get_contents($path.'/.env'), file_get_contents($path.'/.env.example')])->toBe($before);
})->with([
    'env:set' => ['env:set', 'APP_NAME', 'y', '--force'],
    'env:set --stdin' => ['env:set', 'DB_PASSWORD', '--stdin', '--force'],
    'env:sync' => ['env:sync', '--force'],
    'env:generate' => ['env:generate', '--force'],
    'env:cleanup' => ['env:cleanup', '--force'],
]);
