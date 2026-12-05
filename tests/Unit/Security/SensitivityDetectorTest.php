<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Security\SensitivityDetector;
use Touhidurabir\EnvLens\Support\Glob;

function defaultDetector(): SensitivityDetector
{
    return new SensitivityDetector(
        config('envlens.sensitive.keys'),
        config('envlens.sensitive.patterns'),
        config('envlens.sensitive.except'),
    );
}

it('flags sensitive keys using the shipped defaults', function (string $key): void {
    expect(defaultDetector()->isSensitive($key))->toBeTrue();
})->with(['APP_KEY', 'STRIPE_SECRET', 'AWS_SECRET_ACCESS_KEY', 'DB_PASSWORD', 'REDIS_PASS', 'GITHUB_TOKEN', 'SENTRY_LARAVEL_DSN', 'stripe_secret', 'GPG_PASSPHRASE', 'FTP_PWD', 'PROXY_AUTH']);

it('does not flag non-sensitive keys using the shipped defaults', function (string $key): void {
    expect(defaultDetector()->isSensitive($key))->toBeFalse();
})->with(['APP_NAME', 'DB_HOST', 'STRIPE_PUBLIC_KEY', 'VITE_PUSHER_APP_KEY']);

it('masks values', function (): void {
    $d = defaultDetector();
    expect($d->mask('secret123'))->toBe('se••••')
        ->and($d->mask(''))->toBe('(empty)')
        ->and($d->mask(null))->toBe('(empty)')
        ->and($d->mask('a'))->toBe('••••')
        ->and($d->mask('abcd'))->toBe('••••')
        ->and($d->mask('abcde'))->toBe('ab••••')
        ->and($d->mask('ñññññ'))->toBe('ññ••••');
});

it('globs case-insensitively and escapes metacharacters', function (): void {
    expect(Glob::matches('*_KEY', 'app_key'))->toBeTrue()
        ->and(Glob::matches('A*', 'A'))->toBeTrue()
        ->and(Glob::matches('a.b', 'aXb'))->toBeFalse()
        ->and(Glob::matches('a.b', 'a.b'))->toBeTrue()
        ->and(Glob::matches('a(b)+', 'a(b)+'))->toBeTrue()
        ->and(Glob::matchesAny(['X', 'Y*'], 'YZ'))->toBeTrue()
        ->and(Glob::matchesAny([], 'YZ'))->toBeFalse();
});

it('treats a key whose value is a connection string with credentials as sensitive', function (): void {
    $d = defaultDetector();

    expect($d->isSensitive('DB_URL', 'mysql://root:SuperSecret123@localhost/db'))->toBeTrue()
        ->and($d->isSensitive('REDIS_URL', 'rediss://:pa55@cache:6379'))->toBeTrue()
        ->and($d->isSensitive('DB_URL', 'mysql://localhost/db'))->toBeFalse()
        ->and($d->isSensitive('APP_URL', 'https://user@example.com'))->toBeFalse()
        ->and($d->isSensitive('DB_URL'))->toBeFalse()
        ->and($d->isSensitive('DB_URL', null))->toBeFalse();
});

it('recognises placeholder values', function (string $value) {
    expect(defaultDetector()->isPlaceholder($value))->toBeTrue();
})->with([
    'null', '(null)', 'NULL', 'empty', '(empty)', 'true', 'false', 'root', 'admin', 'test', 'homestead', 'laravel', 'sail', 'forge',
    '${DB_PASSWORD}', 'mysql://root:${DB_PASSWORD}@db/app', '<token>', 'xxxx', 'XXX',
    'SomeRandomString', 'database_user_password', 'SomeRandomStringOf32CharsExactly', 'secret_firefly_password',
    'PLEASE_REPLACE_WITH_32_CHAR_CODE', 'your-api-key', 'changeme', 'change-me', 'an_example_value', 'placeholder', 'AbCdEfGh123',
]);

it('does not treat real-looking values as placeholders', function (string $value) {
    expect(defaultDetector()->isPlaceholder($value))->toBeFalse();
})->with([
    'sk_live_51Hx9aZ', 'hunter2', 'base64:3q2+7w==', 'whsec_abc123', 'mysql://root:pw@db/app', 'testing123', 'xx', 'rooted',
]);

it('recognises more filler values', function (string $value) {
    expect(defaultDetector()->isPlaceholder($value))->toBeTrue();
})->with(['xxxx-xxxx-xxxx', 'sk_test_xxx', 'dummy', 'none', 'TODO', 'tbd', 'n/a', '{token}', '...', '***', '---']);

it('still flags values that only contain the letter x', function () {
    expect(defaultDetector()->isPlaceholder('sk_live_ax9'))->toBeFalse();
});

it('flags secret names the first defaults missed', function (string $key) {
    expect(defaultDetector()->isSensitive($key))->toBeTrue();
})->with([
    'PASSWORD', 'SECRET', 'TOKEN', 'BEARER', 'password', 'API_TOKEN_2', 'DB_PASSWORD_READ', 'DB_PASSWD', 'OPENAI_APIKEY',
    'STRIPE_KEY_LIVE', 'AWS_ACCESS_KEY_ID', 'API_BEARER', 'AUTH_HEADER', 'X_AUTH_HEADER_VALUE',
]);

it('does not flag stock Laravel settings that only look like secrets', function (string $key) {
    expect(defaultDetector()->isSensitive($key))->toBeFalse();
})->with([
    'AUTH_PASSWORD_BROKER', 'AUTH_PASSWORD_RESET_TOKEN_TABLE', 'AUTH_PASSWORD_TIMEOUT', 'SANCTUM_TOKEN_TTL', 'JWT_TOKEN_LIFETIME', 'CACHE_KEY_PREFIX', 'SESSION_DRIVER',
]);

it('flags glued and newer secret names with the 1.2 defaults', function (string $key) {
    expect(defaultDetector()->isSensitive($key))->toBeTrue();
})->with([
    'DBPASSWORD', 'SECRETKEY', 'OAUTH_CLIENTSECRET', 'MAILPASSWORD', 'APP_PREVIOUS_KEYS', 'AZURE_STORAGE_CONNECTION_STRING',
    'DB_CONNECTION_STRING', 'GH_PAT', 'ADMIN_PW', 'SMTP_PASSWD_2',
]);

it('does not flag token prefixes', function () {
    expect(defaultDetector()->isSensitive('SANCTUM_TOKEN_PREFIX'))->toBeFalse();
});

it('lets a name listed in keys beat an except glob', function () {
    $detector = new SensitivityDetector(['STRIPE_PUBLIC_KEY'], ['*_KEY'], ['*_PUBLIC_KEY']);

    expect($detector->isSensitive('STRIPE_PUBLIC_KEY'))->toBeTrue()
        ->and($detector->isSensitive('PADDLE_PUBLIC_KEY'))->toBeFalse()
        ->and($detector->isSensitive('stripe_public_key'))->toBeTrue();
});

/**
 * Format-valid but fake samples, assembled at runtime so secret scanners (and GitHub push
 * protection) never see a literal token in this file.
 *
 * @return array<string, string>
 */
function knownSecretSamples(): array
{
    $alnum = str_repeat('a1B2', 12);

    return [
        'pem' => '-----BEGIN RSA '.'PRIVATE KEY-----\nMIIE...',
        'stripe secret' => 'sk_'.'live_'.substr($alnum, 0, 24),
        'stripe restricted' => 'rk_'.'test_'.substr($alnum, 0, 24),
        'stripe webhook' => 'whsec'.'_'.substr($alnum, 0, 32),
        'github classic' => 'gh'.'p_'.substr($alnum, 0, 36),
        'github fine-grained' => 'github'.'_pat_'.substr($alnum, 0, 40),
        'aws access key' => 'AK'.'IA'.str_repeat('Q7', 8),
        'slack' => 'xo'.'xb-'.'1234567890-abcdefABCDEF',
        'google' => 'AI'.'za'.substr($alnum, 0, 35),
        'openai' => 's'.'k-proj-'.substr($alnum, 0, 40),
        'anthropic' => 's'.'k-ant-api03-'.substr($alnum, 0, 40),
        'sendgrid' => 'S'.'G.'.substr($alnum, 0, 22).'.'.substr($alnum, 0, 43),
        'jwt' => 'ey'.'JhbGciOiJIUzI1NiJ9.ey'.'JzdWIiOiIxMjM0NTY3ODkwIn0.'.substr($alnum, 0, 30),
        'ado connection string' => 'Server=db;Database=app;User Id=sa;Pass'.'word=Pr0d!x9;',
        'azure storage' => 'DefaultEndpointsProtocol=https;AccountName=acme;Account'.'Key='.substr($alnum, 0, 40).';',
    ];
}

it('treats a value in a known secret format as sensitive under any key name', function (string $value) {
    expect(defaultDetector()->isSensitive('SOME_SETTING', $value))->toBeTrue()
        ->and(defaultDetector()->isKnownSecret($value))->toBeTrue();
})->with(knownSecretSamples());

it('does not treat ordinary values as known secrets', function (string $value) {
    expect(defaultDetector()->isKnownSecret($value))->toBeFalse()
        ->and(defaultDetector()->isSensitive('SOME_SETTING', $value))->toBeFalse();
})->with(['production', 'https://example.com', 'desk-1234567890abcdefghijklmnop', 'Server=db;Password=;', 'sk_test_xxx', 'eyJ', '12345']);

it('does not let placeholder words hide a value in a known secret format', function () {
    $token = 'gh'.'p_abcdef'.str_repeat('Z9', 15);

    expect(defaultDetector()->isPlaceholder($token))->toBeFalse()
        ->and(defaultDetector()->isPlaceholder('your-api-key'))->toBeTrue()
        ->and(defaultDetector()->isPlaceholder('sk_'.'live_'.str_repeat('x', 24)))->toBeTrue()
        ->and(defaultDetector()->isPlaceholder('Server=db;Password=${DB_PASSWORD}'))->toBeTrue();
});

it('can turn value detection off', function () {
    $detector = new SensitivityDetector([], [], [], false);
    $token = 'gh'.'p_abcdef'.str_repeat('Z9', 15);

    expect($detector->isSensitive('SOME_SETTING', $token))->toBeFalse()
        ->and($detector->isKnownSecret($token))->toBeFalse()
        ->and($detector->isPlaceholder($token))->toBeTrue()
        ->and($detector->isSensitive('DB_URL', 'mysql://root:pw@db/app'))->toBeTrue();
});

it('treats documentation and filler credentials as placeholders', function (string $value) {
    expect(defaultDetector()->isPlaceholder($value))->toBeTrue();
})->with([
    'aws docs key' => 'AKIA'.'IOSFODNN7EXAMPLE',
    'openai filler' => 's'.'k-your-openai-api-key-goes-here-1234',
    'ado filler password' => 'Server=db;User Id=sa;Pass'.'word=password;',
    'postgres default url' => 'postgres://postgres:postgres@localhost/app',
    'rabbitmq default url' => 'amqp://guest:guest@localhost:5672',
    'url with referenced password' => 'mysql://root:${DB_PASSWORD}@db/app',
    'short number' => '8',
    'six digits' => '604800',
]);

it('does not let filler shapes hide a literal credential', function (string $value) {
    expect(defaultDetector()->isPlaceholder($value))->toBeFalse()
        ->and(defaultDetector()->isFiller($value))->toBeFalse();
})->with([
    'pem inside json' => '{"type":"service_account","private_key":"-----BEGIN '.'PRIVATE KEY-----\nMIIE"}',
    'url with a real password and a referenced host' => 'postgres://app:Tr0ub4dor-real@${DB_HOST}/app',
    'seven digits' => '1234567',
]);

it('recognises more token formats', function (string $value) {
    expect(defaultDetector()->isKnownSecret($value))->toBeTrue();
})->with([
    'gitlab' => 'gl'.'pat-'.str_repeat('aB3', 7),
    'slack app token' => 'xa'.'pp-1-A0123456789-0123456789012-'.str_repeat('ab12', 8),
    'slack webhook' => 'https://hooks.slack.com/services/'.'T0123ABCD/B0123ABCD/'.str_repeat('aB3', 8),
]);

it('stays fast on huge adversarial values', function () {
    $detector = defaultDetector();
    $start = microtime(true);

    $detector->isSensitive('X', str_repeat('-eyJaaaaaaaa', 90000));
    $detector->isSensitive('X', 'a://'.str_repeat('a', 400000));
    $detector->isPlaceholder(str_repeat('-eyJaaaaaaaa', 90000));

    expect(microtime(true) - $start)->toBeLessThan(2.0);
});

it('judges filler words in a connection string by its password only', function () {
    expect(defaultDetector()->isPlaceholder('postgres://exchange_user:Tr0ub4dor-real@db/your_app'))->toBeFalse()
        ->and(defaultDetector()->isPlaceholder('postgres://app:your-password-here@db/app'))->toBeTrue();
});

it('treats frontend keys named like secrets as sensitive with the shipped defaults', function (string $key) {
    expect(defaultDetector()->isSensitive($key))->toBeTrue();
})->with(['VITE_STRIPE_SECRET_KEY', 'VITE_APP_SECRET_KEY', 'MIX_PRIVATE_KEY', 'VITE_GCP_PRIVATE_KEY']);
