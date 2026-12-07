<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Touhidurabir\EnvLens\Env\EnvFile;

function setProject(?string $env = null): string
{
    $path = fixtureProject('basic');

    if ($env !== null) {
        file_put_contents($path.'/.env', $env);
    }

    return $path;
}

/** @return array<string, mixed> */
function setJson(string $path, array $arguments): array
{
    Artisan::call('env:set', $arguments + ['--path' => $path, '--json' => true]);

    return json_decode(Artisan::output(), true);
}

function backups(string $path): array
{
    return glob($path.'/storage/envlens/backups/.env.*') ?: [];
}

it('adds a key the app knows to .env without --new', function () {
    $path = setProject("APP_NAME=x\nDB_HOST=h\n");

    $this->artisan('env:set', ['key' => 'DB_PORT', 'value' => '5432', '--path' => $path])
        ->expectsOutputToContain('Added DB_PORT to .env')
        ->expectsOutputToContain('Backup:')
        ->assertExitCode(0);

    expect(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\nDB_HOST=h\nDB_PORT=5432\n");
});

it('updates an existing key in place and shows old and new', function () {
    $path = setProject("APP_NAME=x\nAPP_URL=http://old.test\nDB_HOST=h\n");

    $this->artisan('env:set', ['key' => 'APP_URL', 'value' => 'http://new.test', '--path' => $path])
        ->expectsConfirmation('Change APP_URL in .env from http://old.test to http://new.test?', 'yes')
        ->expectsOutputToContain('Updated APP_URL in .env: http://old.test → http://new.test')
        ->assertExitCode(0);

    expect(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\nAPP_URL=http://new.test\nDB_HOST=h\n");
});

it('keeps the file when the overwrite is declined', function () {
    $path = setProject("APP_URL=http://old.test\n");

    $this->artisan('env:set', ['key' => 'APP_URL', 'value' => 'http://new.test', '--path' => $path])
        ->expectsConfirmation('Change APP_URL in .env from http://old.test to http://new.test?', 'no')
        ->assertExitCode(1);

    expect(file_get_contents($path.'/.env'))->toBe("APP_URL=http://old.test\n");
});

it('overwrites without asking when there is no terminal, with a backup', function () {
    $path = setProject("APP_URL=http://old.test\n");

    expect(Artisan::call('env:set', ['key' => 'APP_URL', 'value' => 'http://new.test', '--path' => $path, '--no-interaction' => true]))->toBe(0)
        ->and(file_get_contents($path.'/.env'))->toBe("APP_URL=http://new.test\n")
        ->and(backups($path))->toHaveCount(1);
});

it('refuses an unknown key without --new and suggests close names', function () {
    $path = setProject("APP_NAME=x\n");

    $this->artisan('env:set', ['key' => 'DB_PASWORD_X', 'value' => 'y', '--path' => $path])
        ->expectsOutputToContain('--new')
        ->assertExitCode(1);

    $data = setJson($path, ['key' => 'DB_PASWORD', 'value' => 'y']);

    expect($data['error']['code'])->toBe('unknown-key')
        ->and($data['error']['message'])->toContain('DB_PASSWORD')
        ->and(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\n");
});

it('adds an unknown key with --new', function () {
    $path = setProject("APP_NAME=x\n");

    expect(Artisan::call('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--path' => $path, '--no-interaction' => true]))->toBe(0)
        ->and(EnvFile::fromPath($path.'/.env')->get('REPORTS_BUCKET'))->toBe('b');
});

it('rejects a key name phpdotenv cannot read', function () {
    $path = setProject("APP_NAME=x\n");

    expect(setJson($path, ['key' => 'A-B', 'value' => '1', '--new' => true])['error']['code'])->toBe('invalid-key');
    expect(Artisan::call('env:set', ['key' => 'A-B', 'value' => '1', '--new' => true, '--path' => $path]))->toBe(2);
});

it('warns about a lowercase key name', function () {
    $path = setProject("APP_NAME=x\n");

    $data = setJson($path, ['key' => 'app_mode', 'value' => 'a', '--new' => true]);

    expect($data['data']['action'])->toBe('added')
        ->and(implode(' ', $data['data']['warnings']))->toContain('usually uppercase');
});

it('exits 2 when the target file is missing', function () {
    $path = setProject();

    $this->artisan('env:set', ['key' => 'APP_NAME', 'value' => 'x', '--file' => '.env.nothing', '--path' => $path])
        ->expectsOutputToContain('env:generate')
        ->assertExitCode(2);
});

it('refuses a target that is not a valid env file', function (string $file, string $contents) {
    $path = setProject();
    file_put_contents($path.'/'.$file, $contents);

    expect(setJson($path, ['key' => 'APP_NAME', 'value' => 'x', '--file' => $file])['error']['code'])->toBe('unparseable')
        ->and(file_get_contents($path.'/'.$file))->toBe($contents);
})->with([
    'syntax error' => ['.env.broken', "APP_NAME=x\nnot a line\n"],
]);

it('only writes files named like env files', function (string $file) {
    $path = setProject();
    file_put_contents($path.'/'.$file, '');

    $data = setJson($path, ['key' => 'APP_NAME', 'value' => 'x', '--file' => $file]);

    expect($data['error']['code'])->toBe('not-env-file')
        ->and(file_get_contents($path.'/'.$file))->toBe('');
})->with(['notes.txt', '.npmrc', 'composer.json', 'env.php']);

it('writes env files by any of their usual names', function (string $file) {
    $path = setProject();
    @mkdir(dirname($path.'/'.$file), 0777, true);
    file_put_contents($path.'/'.$file, "APP_NAME=a\n");

    expect(setJson($path, ['key' => 'APP_NAME', 'value' => 'b', '--file' => $file])['data']['action'])->toBe('updated');
})->with(['.env.staging', 'docker/app.env', '.env.local.backup']);

it('refuses a key defined twice and names both lines', function () {
    $path = setProject("APP_NAME=a\nDB_HOST=h\nAPP_NAME=b\n");

    $data = setJson($path, ['key' => 'APP_NAME', 'value' => 'c']);

    expect($data['error']['code'])->toBe('duplicate')
        ->and($data['error']['message'])->toContain('1')->toContain('3');
});

it('writes nothing when the value is the same', function () {
    $path = setProject("APP_NAME=x\n");

    $data = setJson($path, ['key' => 'APP_NAME', 'value' => 'x']);

    expect($data['data']['action'])->toBe('unchanged')
        ->and($data['data']['backup'])->toBeNull()
        ->and(backups($path))->toBe([]);
});

it('refuses a secret passed as an argument and never echoes it', function (string $key, string $value) {
    $path = setProject("APP_NAME=x\n");

    $this->artisan('env:set', ['key' => $key, 'value' => $value, '--new' => true, '--path' => $path])
        ->doesntExpectOutputToContain($value)
        ->assertExitCode(1);

    $data = setJson($path, ['key' => $key, 'value' => $value, '--new' => true]);

    expect($data['error']['code'])->toBe('secret-argument')
        ->and(json_encode($data))->not->toContain($value)
        ->and(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\n");
})->with([
    'secret by name' => ['STRIPE_SECRET', 'sk_x_example_value'],
    'secret by value' => ['DEPLOY_VALUE', 'ghp_'.str_repeat('Z9', 18)],
]);

it('refuses any argument with --sensitive', function () {
    $path = setProject("APP_NAME=x\n");

    expect(setJson($path, ['key' => 'APP_NAME', 'value' => 'y', '--sensitive' => true])['error']['code'])->toBe('secret-argument');
});

it('treats a key whose current value is a known secret as a secret', function () {
    $token = 'ghp_'.str_repeat('Z9', 18);
    $path = setProject("DEPLOY_VALUE={$token}\n");

    $data = setJson($path, ['key' => 'DEPLOY_VALUE', 'value' => 'plain', '--new' => true]);

    expect($data['error']['code'])->toBe('secret-argument')->and(json_encode($data))->not->toContain($token);
});

it('allows an empty argument for a secret', function () {
    $path = setProject("APP_NAME=x\n");

    $data = setJson($path, ['key' => 'STRIPE_SECRET', 'value' => '', '--new' => true]);

    expect($data['data']['action'])->toBe('added')
        ->and($data['data']['sensitive'])->toBeTrue()
        ->and(file_get_contents($path.'/.env'))->toContain("STRIPE_SECRET=\n");
});

it('asks for a normal value in a text prompt', function () {
    $path = setProject("APP_NAME=x\n");

    $this->artisan('env:set', ['key' => 'APP_URL', '--path' => $path])
        ->expectsQuestion('Value for APP_URL', 'http://typed.test')
        ->expectsChoice('Also add APP_URL to which files?', [], ['.env.example' => '.env.example'])
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env')->get('APP_URL'))->toBe('http://typed.test');
});

it('asks for a secret in a hidden prompt and never shows it', function () {
    $path = setProject("APP_NAME=x\n");

    $this->artisan('env:set', ['key' => 'DB_PASSWORD', '--path' => $path])
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'typed-Secret-123')
        ->doesntExpectOutputToContain('typed-Secret-123')
        ->expectsOutputToContain('Added DB_PASSWORD to .env (value hidden)')
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env')->get('DB_PASSWORD'))->toBe('typed-Secret-123');
});

it('cancels on an empty answer', function () {
    $path = setProject("APP_NAME=x\n");

    $this->artisan('env:set', ['key' => 'APP_URL', '--path' => $path])
        ->expectsQuestion('Value for APP_URL', '')
        ->assertExitCode(1);

    expect(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\n");
});

it('tells an agent with no value to ask the user to run it in a separate terminal', function () {
    $path = setProject("APP_NAME=x\n");

    $data = setJson($path, ['key' => 'DB_PASSWORD']);

    expect($data['error']['code'])->toBe('no-value')
        ->and($data['error']['message'])->toContain('separate terminal')->toContain('php artisan env:set DB_PASSWORD');
});

it('refuses a real-looking secret in the example file', function () {
    $path = setProject();
    $before = file_get_contents($path.'/.env.example');

    $this->artisan('env:set', ['key' => 'DB_PASSWORD', '--file' => '.env.example', '--path' => $path])
        ->expectsQuestion('Value for DB_PASSWORD (hidden)', 'Real-Pa55word-9')
        ->assertExitCode(1);

    expect(file_get_contents($path.'/.env.example'))->toBe($before);
});

it('writes nothing on --dry-run', function () {
    $path = setProject("APP_NAME=x\n");

    $data = setJson($path, ['key' => 'APP_URL', 'value' => 'http://a.test', '--dry-run' => true]);

    expect($data['data']['action'])->toBe('added')
        ->and($data['data']['dry_run'])->toBeTrue()
        ->and(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\n");
});

it('reports the result as JSON, with the files still missing the key', function () {
    $path = setProject("APP_NAME=x\n");

    $data = setJson($path, ['key' => 'NEW_FLAG', 'value' => 'on', '--new' => true]);

    expect($data['command'])->toBe('env:set')
        ->and($data['data'])->toMatchArray(['key' => 'NEW_FLAG', 'file' => '.env', 'action' => 'added', 'sensitive' => false, 'dry_run' => false])
        ->and($data['data']['backup'])->toBeString()
        ->and($data['data']['missing_in'])->toBe(['.env.example']);
});

it('round-trips values that need quoting', function (string $value) {
    $path = setProject("APP_NAME=x\n");

    setJson($path, ['key' => 'APP_NAME', 'value' => $value]);

    expect(EnvFile::fromPath($path.'/.env')->get('APP_NAME'))->toBe($value);
})->with(['a#b', 'say "hi"', 'two words', 'back\\slash', "it's"]);

it('warns when config is cached', function () {
    $path = setProject("APP_NAME=x\n");
    @mkdir($path.'/bootstrap/cache', 0777, true);
    file_put_contents($path.'/bootstrap/cache/config.php', '<?php return [];');

    $data = setJson($path, ['key' => 'APP_NAME', 'value' => 'y']);

    expect(implode(' ', $data['data']['warnings']))->toContain('config:clear');
});

function withRules(string $path, string $rules): void
{
    file_put_contents($path.'/env.rules.php', "<?php\n\nreturn {$rules};\n");
}

it('refuses a value the rules file rejects', function () {
    $path = setProject("APP_URL=http://ok.test\n");
    withRules($path, "['rules' => ['APP_URL' => 'url']]");

    $data = setJson($path, ['key' => 'APP_URL', 'value' => 'not a url']);

    expect($data['error']['code'])->toBe('rule-failed')
        ->and($data['error']['message'])->toContain('valid URL')
        ->and(file_get_contents($path.'/.env'))->toBe("APP_URL=http://ok.test\n");
});

it('checks rules against the file as it would be, and only for this key', function () {
    $path = setProject("MAIL_MAILER=log\nMAIL_PASSWORD=\n");
    withRules($path, "['rules' => ['MAIL_MAILER' => 'in:log,smtp', 'MAIL_PASSWORD' => 'required_if:MAIL_MAILER,smtp']]");

    $data = setJson($path, ['key' => 'MAIL_MAILER', 'value' => 'smtp', '--new' => true]);

    expect($data['data']['action'])->toBe('updated');
});

it('sees the new value when another key depends on it', function () {
    $path = setProject("MAIL_MAILER=smtp\nMAIL_HOST=\n");
    withRules($path, "['rules' => ['MAIL_HOST' => 'required_if:MAIL_MAILER,smtp']]");

    expect(setJson($path, ['key' => 'MAIL_HOST', 'value' => 'smtp.test', '--new' => true])['data']['action'])->toBe('updated');
});

it('only warns when an inferred check fails', function () {
    $path = setProject("DB_PORT=3306\n");

    $data = setJson($path, ['key' => 'DB_PORT', 'value' => 'abc']);

    expect($data['data']['action'])->toBe('updated')
        ->and(implode(' ', $data['data']['warnings']))->toContain('DB_PORT');
});

it('runs no rules for the example file', function () {
    $path = setProject();
    withRules($path, "['rules' => ['APP_URL' => 'url']]");

    expect(setJson($path, ['key' => 'APP_URL', 'value' => '', '--file' => '.env.example'])['data']['action'])->toBe('added');
});

it('never shows a secret in a rule failure, even with :input in the message', function () {
    $path = setProject("APP_NAME=x\n");
    withRules($path, "['rules' => ['APP_NAME' => 'min:40'], 'messages' => ['APP_NAME.min' => 'Got :input']]");

    $data = setJson($path, ['key' => 'APP_NAME', 'value' => 'short-Typed-Value', '--sensitive' => true, '--dry-run' => true]);
    expect($data['error']['code'])->toBe('secret-argument');

    $this->artisan('env:set', ['key' => 'APP_NAME', '--sensitive' => true, '--path' => $path])
        ->expectsQuestion('Value for APP_NAME (hidden)', 'short-Typed-Value')
        ->doesntExpectOutputToContain('short-Typed-Value')
        ->assertExitCode(1);

    expect(file_get_contents($path.'/.env'))->toBe("APP_NAME=x\n");
});

it('exits 2 when the rules file is broken', function () {
    $path = setProject("APP_NAME=x\n");
    withRules($path, "'nope'");

    expect(setJson($path, ['key' => 'APP_NAME', 'value' => 'y'])['error']['code'])->toBe('rules-file');
});

function checklistProject(): string
{
    $path = setProject("APP_NAME=x\n");
    file_put_contents($path.'/.env.staging', "APP_NAME=s\n");
    file_put_contents($path.'/.env.testing', "APP_NAME=t\n");

    return $path;
}

const CHECKLIST = 'Also add REPORTS_BUCKET to which files?';
const THREE_FILES = ['.env.example' => '.env.example', '.env.staging' => '.env.staging', '.env.testing' => '.env.testing'];

it('offers the other env files after adding a key, example first, none chosen by default', function () {
    $path = checklistProject();

    $this->artisan('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--path' => $path])
        ->expectsChoice(CHECKLIST, [], THREE_FILES)
        ->assertExitCode(0);

    expect(file_get_contents($path.'/.env.staging'))->toBe("APP_NAME=s\n");
});

it('adds the key to the example empty unless the value is copied', function (string $answer, string $expected) {
    $path = checklistProject();

    $this->artisan('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--path' => $path])
        ->expectsChoice(CHECKLIST, ['.env.example'], THREE_FILES)
        ->expectsConfirmation('Copy the value to .env.example?', $answer)
        ->assertExitCode(0);

    expect(file_get_contents($path.'/.env.example'))->toContain($expected);
})->with([['no', "REPORTS_BUCKET=\n"], ['yes', "REPORTS_BUCKET=b\n"]]);

it('adds a secret to the example empty without asking', function () {
    $path = checklistProject();

    $this->artisan('env:set', ['key' => 'REPORTS_SECRET', '--new' => true, '--path' => $path])
        ->expectsQuestion('Value for REPORTS_SECRET (hidden)', 'Typed-Secret-1')
        ->expectsChoice('Also add REPORTS_SECRET to which files?', ['.env.example'], THREE_FILES)
        ->assertExitCode(0);

    expect(file_get_contents($path.'/.env.example'))->toContain("REPORTS_SECRET=\n")->not->toContain('Typed-Secret-1');
});

it('asks for the value in other files, defaulting to the value just set', function () {
    $path = checklistProject();

    $this->artisan('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--path' => $path])
        ->expectsChoice(CHECKLIST, ['.env.staging', '.env.testing'], THREE_FILES)
        ->expectsQuestion('Value for REPORTS_BUCKET in .env.staging', 'staging-bucket')
        ->expectsQuestion('Value for REPORTS_BUCKET in .env.testing', '')
        ->expectsOutputToContain('Also added REPORTS_BUCKET to .env.staging, .env.testing')
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env.staging')->get('REPORTS_BUCKET'))->toBe('staging-bucket')
        ->and(EnvFile::fromPath($path.'/.env.testing')->get('REPORTS_BUCKET'))->toBe('');
});

it('offers .env after setting a key in another file, with a hidden prompt for a secret', function () {
    $path = checklistProject();

    $this->artisan('env:set', ['key' => 'REPORTS_SECRET', '--file' => '.env.staging', '--new' => true, '--path' => $path])
        ->expectsQuestion('Value for REPORTS_SECRET (hidden)', 'Stage-Secret-1')
        ->expectsChoice('Also add REPORTS_SECRET to which files?', ['.env'], ['.env.example' => '.env.example', '.env' => '.env', '.env.testing' => '.env.testing'])
        ->expectsQuestion('Value for REPORTS_SECRET in .env (hidden)', 'Local-Secret-1')
        ->doesntExpectOutputToContain('Local-Secret-1')
        ->assertExitCode(0);

    expect(EnvFile::fromPath($path.'/.env')->get('REPORTS_SECRET'))->toBe('Local-Secret-1');
});

it('writes none of the other files when one fails its rules', function () {
    $path = checklistProject();
    withRules($path, "['rules' => ['REPORTS_BUCKET' => 'alpha']]");

    $this->artisan('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--path' => $path])
        ->expectsChoice(CHECKLIST, ['.env.staging', '.env.testing'], THREE_FILES)
        ->expectsQuestion('Value for REPORTS_BUCKET in .env.staging', 'ok')
        ->expectsQuestion('Value for REPORTS_BUCKET in .env.testing', 'not-alpha-1')
        ->expectsOutputToContain('.env.testing')
        ->assertExitCode(1);

    expect(file_get_contents($path.'/.env.staging'))->toBe("APP_NAME=s\n")
        ->and(EnvFile::fromPath($path.'/.env')->get('REPORTS_BUCKET'))->toBe('b');
});

it('shows no checklist without a terminal and lists the files still missing the key', function () {
    $path = checklistProject();

    $data = setJson($path, ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true]);

    expect($data['data']['missing_in'])->toBe(['.env.example', '.env.staging', '.env.testing']);
});

it('shows no checklist when updating a key', function () {
    $path = checklistProject();
    file_put_contents($path.'/.env', "APP_NAME=x\nAPP_URL=http://a.test\n");

    $this->artisan('env:set', ['key' => 'APP_URL', 'value' => 'http://b.test', '--path' => $path])
        ->expectsConfirmation('Change APP_URL in .env from http://a.test to http://b.test?', 'yes')
        ->assertExitCode(0);
});

it('starts each run without the warnings of the one before', function () {
    $path = setProject("APP_NAME=x\n");

    setJson($path, ['key' => 'app_mode', 'value' => 'a', '--new' => true]);

    expect(setJson($path, ['key' => 'APP_NAME', 'value' => 'y'])['data']['warnings'])->toBe([]);
});

it('still reports the main write when adding to the other files fails', function () {
    $path = checklistProject();
    withRules($path, "['rules' => ['REPORTS_BUCKET' => 'alpha']]");
    @mkdir($path.'/bootstrap/cache', 0777, true);
    file_put_contents($path.'/bootstrap/cache/config.php', '<?php return [];');

    $this->artisan('env:set', ['key' => 'REPORTS_BUCKET', 'value' => 'b', '--new' => true, '--path' => $path])
        ->expectsChoice(CHECKLIST, ['.env.staging'], THREE_FILES)
        ->expectsQuestion('Value for REPORTS_BUCKET in .env.staging', 'not-alpha-1')
        ->expectsOutputToContain('Backup: storage/envlens/backups/.env.')
        ->expectsOutputToContain('config:clear')
        ->assertExitCode(1);
});

it('never tells whether a secret already had the given value', function (array $extra) {
    $path = setProject("STRIPE_SECRET=\nAPP_NAME=x\n");

    $data = setJson($path, ['key' => 'STRIPE_SECRET', 'value' => ''] + $extra);

    expect($data['data']['action'])->toBe('updated');
})->with(['dry run' => [['--dry-run' => true]], 'write' => [[]]]);

it('still says unchanged for a normal key with the same value', function () {
    $path = setProject("APP_NAME=x\n");

    expect(setJson($path, ['key' => 'APP_NAME', 'value' => 'x', '--dry-run' => true])['data']['action'])->toBe('unchanged');
});

it('writes through a symlinked .env, as shared-file deploys use', function () {
    $shared = fixtureProject('basic');
    file_put_contents($shared.'/shared.env', "APP_NAME=x\n");
    $path = fixtureProject('basic');
    unlink($path.'/.env');
    symlink($shared.'/shared.env', $path.'/.env');

    expect(setJson($path, ['key' => 'APP_NAME', 'value' => 'y'])['data']['action'])->toBe('updated')
        ->and(is_link($path.'/.env'))->toBeTrue()
        ->and(file_get_contents($shared.'/shared.env'))->toBe("APP_NAME=y\n");
})->skipOnWindows();

it('masks the old value when no person is at a terminal', function (array $extra) {
    $path = setProject("LICENSE_CODE=9f8a7b6c5d4e3f2a\n");

    Artisan::call('env:set', ['key' => 'LICENSE_CODE', 'value' => 'new-code', '--path' => $path, '--no-interaction' => true] + $extra);

    expect(Artisan::output())->toContain('9f••••')->toContain('new-code')->not->toContain('9f8a7b6c5d4e3f2a');
})->with(['write' => [[]], 'dry run' => [['--dry-run' => true]]]);

it('does not echo an invalid key, which may hold a value', function () {
    $path = setProject("APP_NAME=x\n");

    $this->artisan('env:set', ['key' => 'DB_PASSWORD=hunter2', '--new' => true, '--path' => $path])
        ->doesntExpectOutputToContain('hunter2')
        ->assertExitCode(2);
});

it('changes nothing when the backup would be reachable from the web', function () {
    $path = fixtureProject('basic');
    file_put_contents($path.'/.env', "APP_ENV=local\nAPP_NAME=x\n");
    app()->usePublicPath($path.'/public');
    config(['envlens.write.backup_path' => 'public/backups']);

    $exit = Artisan::call('env:set', ['key' => 'APP_NAME', 'value' => 'y', '--path' => $path, '--json' => true]);
    $error = json_decode(Artisan::output(), true)['error'];

    expect($exit)->toBe(1)
        ->and($error['code'])->toBe('write-failed')
        ->and($error['message'])->toContain('reached from the web')
        ->and(file_get_contents($path.'/.env'))->toBe("APP_ENV=local\nAPP_NAME=x\n")
        ->and(glob($path.'/.envlens-*'))->toBe([]);
});
