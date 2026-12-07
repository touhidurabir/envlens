<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Touhidurabir\EnvLens\Env\EnvFile;

/** A project whose backup directory the web can reach, so a write that makes a backup fails. */
function exposedProject(string $env = "APP_ENV=local\nAPP_NAME=x\n"): string
{
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', $env);
    file_put_contents($path.'/.env.example', "APP_ENV=\nORPHAN_KEY=1\n");
    @unlink($path.'/.env.staging');
    app()->usePublicPath($path.'/public');
    config(['envlens.write.backup_path' => 'public/backups']);

    return $path;
}

function noBackupQuestion(string $file): string
{
    return "No backup will be made, and the current contents of {$file} can't be recovered. Continue?";
}

dataset('no-backup commands', [
    'env:set' => ['env:set', ['key' => 'APP_NAME', 'value' => 'y']],
    'env:sync' => ['env:sync', []],
    'env:generate' => ['env:generate', ['--force' => true]],
    'env:cleanup' => ['env:cleanup', ['--force' => true]],
]);

it('refuses --no-backup without a person at a terminal', function (string $command, array $arguments, array $agent) {
    $path = exposedProject();
    $before = [file_get_contents($path.'/.env'), file_get_contents($path.'/.env.example')];

    $exit = Artisan::call($command, $arguments + $agent + ['--no-backup' => true, '--path' => $path]);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('person at a terminal')
        ->and([file_get_contents($path.'/.env'), file_get_contents($path.'/.env.example')])->toBe($before);

    if (isset($agent['--json'])) {
        expect(json_decode($output, true)['error']['code'])->toBe('no-backup');
    }
})->with('no-backup commands')->with(['json' => [['--json' => true]], 'no interaction' => [['--no-interaction' => true]]]);

it('allows --no-backup with --dry-run for anyone', function (string $command, array $arguments) {
    $exit = Artisan::call($command, $arguments + ['--no-backup' => true, '--dry-run' => true, '--json' => true, '--path' => exposedProject()]);

    expect($exit)->toBe(0);
})->with('no-backup commands');

it('sets a key without a backup once a person says yes', function (string $answer, int $exit, string $value) {
    $path = exposedProject();

    $this->artisan('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--no-backup' => true, '--path' => $path])
        ->expectsConfirmation('Change APP_NAME in .env from x to y?', 'yes')
        ->expectsConfirmation(noBackupQuestion('.env'), $answer)
        ->doesntExpectOutputToContain('Backup:')
        ->assertExitCode($exit);

    expect(EnvFile::fromPath($path.'/.env')->get('APP_NAME'))->toBe($value)
        ->and(is_dir($path.'/public/backups'))->toBeFalse();
})->with(['yes' => ['yes', 0, 'y'], 'no' => ['no', 1, 'x']]);

it('keeps the production rules of env:set with --no-backup', function () {
    $path = exposedProject("APP_ENV=production\nAPP_NAME=x\n");
    $arguments = ['key' => 'APP_NAME', 'value' => 'y', '--no-backup' => true, '--path' => $path];

    $this->artisan('env:set', $arguments)->expectsOutputToContain('without --force')->assertExitCode(1);

    $this->artisan('env:set', $arguments + ['--force' => true])
        ->expectsConfirmation('Change APP_NAME in .env from x to y? This is production.', 'yes')
        ->expectsConfirmation(noBackupQuestion('.env'), 'yes')
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env')->get('APP_NAME'))->toBe('y');
});

it('asks again before adding a key to the other files without a backup', function (string $answer, int $exit, bool $added) {
    $path = exposedProject();

    $this->artisan('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--no-backup' => true, '--path' => $path])
        ->expectsConfirmation(noBackupQuestion('.env'), 'yes')
        ->expectsChoice('Also add REPORTS_BUCKET to which files?', ['.env.example'], ['.env.example' => '.env.example'])
        ->expectsConfirmation('Copy the value to .env.example?', 'no')
        ->expectsConfirmation(noBackupQuestion('.env.example'), $answer)
        ->assertExitCode($exit);

    expect(EnvFile::fromPath($path.'/.env')->get('REPORTS_BUCKET'))->toBe('b')
        ->and(EnvFile::fromPath($path.'/.env.example')->has('REPORTS_BUCKET'))->toBe($added);
})->with(['yes' => ['yes', 0, true], 'no' => ['no', 1, false]]);

it('syncs without a backup once a person says yes', function (string $answer, int $exit, bool $added) {
    $path = exposedProject();

    $this->artisan('env:sync', ['--no-backup' => true, '--path' => $path])
        ->expectsChoice('Copy values for which keys? (secrets are never copied)', [], ['APP_NAME' => 'APP_NAME  x'])
        ->expectsConfirmation('Write 1 key to .env.example?', 'yes')
        ->expectsConfirmation(noBackupQuestion('.env.example'), $answer)
        ->assertExitCode($exit);

    expect(EnvFile::fromPath($path.'/.env.example')->has('APP_NAME'))->toBe($added);
})->with(['yes' => ['yes', 0, true], 'no' => ['no', 1, false]]);

it('asks before generating without a backup, even with --force', function (string $answer, int $exit, bool $written) {
    $path = exposedProject();

    $this->artisan('env:generate', ['--force' => true, '--no-backup' => true, '--path' => $path])
        ->expectsConfirmation(noBackupQuestion('.env.example'), $answer)
        ->assertExitCode($exit);

    expect(EnvFile::fromPath($path.'/.env.example')->has('ORPHAN_KEY'))->toBe(! $written);
})->with(['yes' => ['yes', 0, true], 'no' => ['no', 1, false]]);

it('does not ask about a backup for a file that is new', function () {
    $path = exposedProject();

    $this->artisan('env:generate', ['target' => '.env.fresh', '--no-backup' => true, '--path' => $path])->assertExitCode(0);

    expect(is_file($path.'/.env.fresh'))->toBeTrue();
});

it('cleans up without a backup once a person says yes', function (string $answer, int $exit, bool $removed) {
    $path = exposedProject();

    $this->artisan('env:cleanup', ['--no-backup' => true, '--path' => $path])
        ->expectsChoice('Remove which keys from .env.example?', ['ORPHAN_KEY'], ['ORPHAN_KEY' => 'ORPHAN_KEY  (has a value)'])
        ->expectsConfirmation('Remove 1 key from .env.example?', 'yes')
        ->expectsConfirmation(noBackupQuestion('.env.example'), $answer)
        ->assertExitCode($exit);

    expect(EnvFile::fromPath($path.'/.env.example')->has('ORPHAN_KEY'))->toBe(! $removed);
})->with(['yes' => ['yes', 0, true], 'no' => ['no', 1, false]]);

it('names --no-backup when the backup directory is refused', function () {
    $path = exposedProject();

    $this->artisan('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--path' => $path])
        ->expectsConfirmation('Change APP_NAME in .env from x to y?', 'yes')
        ->expectsOutputToContain('--no-backup')
        ->assertExitCode(1);

    expect(EnvFile::fromPath($path.'/.env')->get('APP_NAME'))->toBe('x');
});

it('does not promise a backup that will not be made', function (array $options, bool $configured, bool $promised) {
    $path = exposedProject("APP_ENV=local\nORPHAN_KEY=1\n");
    file_put_contents($path.'/.env.example', "APP_ENV=\n");
    config(['envlens.write.backup' => $configured]);

    Artisan::call('env:cleanup', $options + ['source' => '.env.example', 'target' => '.env', '--dry-run' => true, '--path' => $path]);
    $output = Artisan::output();

    expect($output)->toContain('it is lost on removal')
        ->and(str_contains($output, 'a backup is kept'))->toBe($promised);
})->with([
    'default' => [[], true, true],
    '--no-backup' => [['--no-backup' => true], true, false],
    'write.backup off' => [[], false, false],
]);

it('does not ask about a backup when env:sync makes a new file', function () {
    $path = exposedProject();

    $this->artisan('env:sync', ['source' => '.env.example', 'target' => '.env.fresh', '--no-backup' => true, '--path' => $path])
        ->expectsChoice('Copy values for which keys? (secrets are never copied)', [], ['APP_ENV' => 'APP_ENV  (empty)'])
        ->expectsConfirmation('Write 2 keys to .env.fresh?', 'yes')
        ->assertExitCode(0);

    expect(is_file($path.'/.env.fresh'))->toBeTrue();
});
