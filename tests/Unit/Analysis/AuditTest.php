<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Analysis\AuditReport;
use Touhidurabir\EnvLens\Analysis\EnvAnalyzer;
use Touhidurabir\EnvLens\Analysis\Finding;
use Touhidurabir\EnvLens\Analysis\FindingCode;
use Touhidurabir\EnvLens\Analysis\Severity;
use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Scanning\UsageIndex;
use Touhidurabir\EnvLens\Security\SensitivityDetector;

it('flags env() outside config unless allowed', function () {
    $report = analyzer(['app/Legacy/*'])->audit(EnvFile::fromString("DB_HOST=x\n"), null, analysisIndex());
    $files = array_map(fn (Finding $f) => $f->file, findingsOf($report, FindingCode::EnvOutsideConfig));

    expect($files)->toContain('app/Services/Pay.php')->not->toContain('app/Legacy/allowed.php');
    expect(findingsOf($report, FindingCode::EnvOutsideConfig)[0]->severity())->toBe(Severity::Error);
});

it('produces findings with table severities and readable messages', function () {
    $env = EnvFile::fromString("DB_HOST=x\nDB_HOST=y\nORPHAN=1\n BAD LINE\n");
    $example = EnvFile::fromString("DB_HOST=\nAPP_KEY=\n");
    $r = analyzer()->audit($env, $example, analysisIndex());

    $missing = findingsOf($r, FindingCode::MissingRequired);
    expect(array_map(fn ($f) => $f->key, $missing))->toContain('APP_KEY')
        ->and(collect($missing)->firstWhere('key', 'APP_KEY')->message)
        ->toBe('APP_KEY is required by config (app.key) but missing from .env')
        ->and($missing[0]->severity())->toBe(Severity::Error)
        ->and(findingsOf($r, FindingCode::DuplicateKey)[0]->key)->toBe('DB_HOST')
        ->and(findingsOf($r, FindingCode::DuplicateKey)[0]->severity())->toBe(Severity::Warning)
        ->and(findingsOf($r, FindingCode::UnusedKey)[0]->key)->toBe('ORPHAN')
        ->and(findingsOf($r, FindingCode::UnusedKey)[0]->severity())->toBe(Severity::Info)
        ->and(findingsOf($r, FindingCode::ExampleDrift)[0]->key)->toBe('ORPHAN')
        ->and(findingsOf($r, FindingCode::MissingWithDefault))->not->toBeEmpty()
        ->and(findingsOf($r, FindingCode::Syntax))->not->toBeEmpty();
});

it('skips example drift without an example', function () {
    $r = analyzer()->audit(EnvFile::fromString("ORPHAN=1\n"), null, analysisIndex());

    expect(findingsOf($r, FindingCode::ExampleDrift))->toBe([]);
});

it('groups usages by file', function () {
    $r = analyzer()->audit(EnvFile::fromString(''), null, analysisIndex());

    expect(array_keys($r->usagesByFile))->toContain('app/Services/Pay.php');
});

it('computes worst and has', function () {
    $dup = new AuditReport([], [new Finding(FindingCode::DuplicateKey, 'x')]);
    $none = new AuditReport([], []);

    expect($dup->has(Severity::Warning))->toBeTrue()
        ->and($dup->has(Severity::Error))->toBeFalse()
        ->and($dup->worst())->toBe(Severity::Warning)
        ->and($none->worst())->toBeNull()
        ->and($none->has(Severity::Info))->toBeFalse();
});

it('orders severities', function () {
    expect(Severity::Error->atLeast(Severity::Warning))->toBeTrue()
        ->and(Severity::Info->atLeast(Severity::Warning))->toBeFalse()
        ->and(Severity::Info->atLeast(Severity::Info))->toBeTrue();
});

it('masks sensitive literal defaults in audit json but shows non-sensitive ones', function () {
    $analyzer = new EnvAnalyzer(new SensitivityDetector(['DB_PORT'], [], []), [], []);
    $json = json_encode($analyzer->audit(EnvFile::fromString(''), null, analysisIndex()), JSON_THROW_ON_ERROR);

    expect($json)->not->toContain('3306')->and($json)->toContain('127.0.0.1');
});

it('reports a config key without a default as required only when the example declares it', function () {
    $env = EnvFile::fromString("DB_HOST=x\n");
    $declared = analyzer()->audit($env, EnvFile::fromString("APP_KEY=\n"), analysisIndex());
    $undeclared = analyzer()->audit($env, EnvFile::fromString("DB_HOST=\n"), analysisIndex());

    $required = collect(findingsOf($declared, FindingCode::MissingRequired))->firstWhere('key', 'APP_KEY');
    $optional = collect(findingsOf($undeclared, FindingCode::MissingOptional))->firstWhere('key', 'APP_KEY');

    expect($required)->not->toBeNull()
        ->and($required->severity())->toBe(Severity::Error)
        ->and(collect(findingsOf($undeclared, FindingCode::MissingRequired))->firstWhere('key', 'APP_KEY'))->toBeNull()
        ->and($optional)->not->toBeNull()
        ->and($optional->severity())->toBe(Severity::Info)
        ->and(FindingCode::MissingOptional->value)->toBe('missing-optional');
});

it('reports a key listed in envlens.required as required', function () {
    $r = analyzer(required: ['APP_*'])->audit(EnvFile::fromString("DB_HOST=x\n"), null, analysisIndex());

    expect(collect(findingsOf($r, FindingCode::MissingRequired))->pluck('key')->all())->toContain('APP_KEY')
        ->not->toContain('X');
});

it('reports a key used only in code as optional, not as having a default', function () {
    $r = analyzer()->audit(EnvFile::fromString("DB_HOST=x\n"), null, analysisIndex());
    $payment = collect(findingsOf($r, FindingCode::MissingOptional))->firstWhere('key', 'PAYMENT_URL');

    expect($payment)->not->toBeNull()
        ->and($payment->message)->toBe('PAYMENT_URL is used in code but not set in .env')
        ->and(collect(findingsOf($r, FindingCode::MissingWithDefault))->pluck('key')->all())
        ->not->toContain('PAYMENT_URL')->not->toContain('HOME_TITLE')->toContain('DB_PORT');
});

it('reports scanner warnings as scan-warning findings', function () {
    $index = new UsageIndex([], ['Could not parse config/syntax.php: boom']);
    $r = analyzer()->audit(EnvFile::fromString(''), null, $index);
    $warnings = findingsOf($r, FindingCode::ScanWarning);

    expect(FindingCode::ScanWarning->value)->toBe('scan-warning')
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0]->message)->toBe('Could not parse config/syntax.php: boom')
        ->and($warnings[0]->severity())->toBe(Severity::Warning)
        ->and(findingsOf($r, FindingCode::Syntax))->toBe([]);
});

it('treats a key matching envlens.optional as not required, even when the example lists it', function () {
    $index = analysisIndex();
    $example = EnvFile::fromString("APP_KEY=\n");
    $env = EnvFile::fromString("DB_HOST=x\n");

    expect(analyzer()->isRequired('APP_KEY', $index, $example))->toBeTrue()
        ->and(analyzer(optional: ['APP_*'])->isRequired('APP_KEY', $index, $example))->toBeFalse();

    expect(findingsOf(analyzer(optional: ['APP_KEY'])->audit($env, $example, $index), FindingCode::MissingRequired))->toBe([]);
});

it('lets envlens.required beat envlens.optional', function () {
    expect(analyzer(required: ['APP_KEY'], optional: ['APP_KEY'])->isRequired('APP_KEY', analysisIndex(), EnvFile::fromString('')))->toBeTrue();
});

it('reports a real-looking secret in the example file without its value', function (string $example, string $key, int $line) {
    $r = analyzer()->audit(EnvFile::fromString("DB_HOST=x\n"), EnvFile::fromString($example), analysisIndex());
    $found = findingsOf($r, FindingCode::ExampleSecret);

    expect($found)->toHaveCount(1)
        ->and($found[0]->key)->toBe($key)
        ->and($found[0]->line)->toBe($line)
        ->and($found[0]->severity())->toBe(Severity::Warning)
        ->and($found[0]->hint)->toContain('rotate')
        ->and(json_encode($r))->not->toContain('sk_live');
})->with([
    'plain' => ["A=1\nSTRIPE_SECRET=sk_live_x\n", 'STRIPE_SECRET', 2],
    'commented out' => ["# STRIPE_SECRET=sk_live_x\n", 'STRIPE_SECRET', 1],
    'commented with export' => ["A=1\n\n#export STRIPE_SECRET=\"sk_live_x\"\n", 'STRIPE_SECRET', 3],
    'hidden by a later blank line' => ["API_SECRET=sk_live_x\nAPI_SECRET=\n", 'API_SECRET', 1],
    'CRLF' => ["A=1\r\n# STRIPE_SECRET=sk_live_x\r\n", 'STRIPE_SECRET', 2],
]);

it('does not report placeholders, non-sensitive lines or allowed keys as secrets', function () {
    $example = EnvFile::fromString("MAIL_PASSWORD=null\nREDIS_PASSWORD=(null)\nAPP_KEY=\n# DB_HOST=127.0.0.1\n# DB_PASSWORD=secret\nDB_PASSWORD=\"\${REAL}\"\n");

    expect(findingsOf(analyzer()->audit(EnvFile::fromString("A=1\n"), $example, analysisIndex()), FindingCode::ExampleSecret))->toBe([]);

    $allowed = EnvFile::fromString("STRIPE_SECRET=sk_test_shared\n");
    expect(findingsOf(analyzer(allowValues: ['STRIPE_*'])->audit(EnvFile::fromString("A=1\n"), $allowed, analysisIndex()), FindingCode::ExampleSecret))->toBe([]);
});

it('does not check the env file itself for example secrets', function () {
    $r = analyzer()->audit(EnvFile::fromString("STRIPE_SECRET=sk_live_x\n"), null, analysisIndex());

    expect(findingsOf($r, FindingCode::ExampleSecret))->toBe([]);
});

it('does not call a key read directly unused, and finds no fault with how it is read', function () {
    $index = new UsageIndex([], [], [], ['VIA_GETENV']);
    $report = analyzer()->audit(EnvFile::fromString("VIA_GETENV=1\n"), null, $index);

    expect(findingsOf($report, FindingCode::UnusedKey))->toBe([])
        ->and(findingsOf($report, FindingCode::EnvOutsideConfig))->toBe([]);
});

it('flags a sensitive key with the same value in the env file and the example file', function () {
    $env = EnvFile::fromString("DB_PASSWORD=MyPasswordProd2024!\nAPP_NAME=Shop\nSTRIPE_SECRET=your-stripe-secret\n", '/app/.env');
    $example = EnvFile::fromString("DB_PASSWORD=MyPasswordProd2024!\nAPP_NAME=Shop\nSTRIPE_SECRET=your-stripe-secret\n", '/app/.env.example');

    $found = findingsOf(analyzer()->audit($env, $example, analysisIndex()), FindingCode::ExampleMatchesEnv);

    expect(array_map(fn (Finding $f) => $f->key, $found))->toBe(['DB_PASSWORD', 'STRIPE_SECRET'])
        ->and($found[0]->severity())->toBe(Severity::Warning)
        ->and($found[0]->file)->toBe('/app/.env.example')
        ->and($found[0]->line)->toBe(1)
        ->and($found[0]->message)->toContain('same value in .env and .env.example')
        ->and(json_encode($found))->not->toContain('MyPasswordProd2024');
});

it('does not flag matching filler, references, empty values or allowed keys', function () {
    $lines = "DB_PASSWORD=password\nREDIS_PASSWORD=null\nMAIL_PASSWORD=\nAWS_SECRET=\${OTHER}\nPUSHER_SECRET=<secret>\nAPP_SECRET=allowed-on-purpose\n";
    $env = EnvFile::fromString($lines);
    $example = EnvFile::fromString($lines, '/app/.env.example');

    $report = analyzer(allowValues: ['APP_SECRET'])->audit($env, $example, analysisIndex());

    expect(findingsOf($report, FindingCode::ExampleMatchesEnv))->toBe([]);
});

it('does not report a key twice when example-secret already reports it', function () {
    $env = EnvFile::fromString("DB_PASSWORD=hunter2prod\n");
    $example = EnvFile::fromString("DB_PASSWORD=hunter2prod\n", '/app/.env.example');

    $report = analyzer()->audit($env, $example, analysisIndex());

    expect(findingsOf($report, FindingCode::ExampleSecret))->toHaveCount(1)
        ->and(findingsOf($report, FindingCode::ExampleMatchesEnv))->toBe([]);
});

it('does not flag different values or non-sensitive keys', function () {
    $env = EnvFile::fromString("DB_PASSWORD=your-local-one\nAPP_NAME=Shop\n");
    $example = EnvFile::fromString("DB_PASSWORD=your-password-here\nAPP_NAME=Shop\n", '/app/.env.example');

    expect(findingsOf(analyzer()->audit($env, $example, analysisIndex()), FindingCode::ExampleMatchesEnv))->toBe([]);
});

it('flags secrets in frontend keys, by name or by reference, in both files', function () {
    $env = EnvFile::fromString("STRIPE_SECRET=sk\nVITE_STRIPE_SECRET=\nVITE_PAYMENTS=\"\${STRIPE_SECRET}\"\nVITE_APP_NAME=\"\${APP_NAME}\"\n", '/app/.env');
    $example = EnvFile::fromString("VITE_STRIPE_SECRET=\nMIX_DB_PASSWORD=\n", '/app/.env.example');

    $found = findingsOf(analyzer()->audit($env, $example, analysisIndex()), FindingCode::SecretInFrontend);

    expect(array_map(fn (Finding $f) => $f->key.' '.$f->detail, $found))->toBe([
        'VITE_STRIPE_SECRET .env:2',
        'VITE_PAYMENTS .env:3 · references STRIPE_SECRET',
        'MIX_DB_PASSWORD .env.example:2',
    ])->and($found[0]->severity())->toBe(Severity::Error)
        ->and($found[1]->message)->toBe('VITE_PAYMENTS is a frontend key holding a secret (references STRIPE_SECRET)');
});

it('leaves frontend keys the except list allows alone, such as stock Pusher and Reverb keys', function () {
    $analyzer = new EnvAnalyzer(new SensitivityDetector([], ['*_KEY', '*SECRET*'], ['VITE_*_KEY']), [], [], frontend: ['VITE_*']);
    $env = EnvFile::fromString("PUSHER_APP_KEY=abc\nVITE_PUSHER_APP_KEY=\"\${PUSHER_APP_KEY}\"\nVITE_REVERB_APP_KEY=\"\${REVERB_APP_KEY}\"\n");

    expect(findingsOf($analyzer->audit($env, null, analysisIndex()), FindingCode::SecretInFrontend))->toBe([]);
});

it('flags secrets in frontend keys of the example file in the CI contract', function () {
    $example = EnvFile::fromString("VITE_OPENAI_SECRET=\n", '/app/.env.example');

    $found = findingsOf(analyzer()->contract($example, analysisIndex()), FindingCode::SecretInFrontend);

    expect($found)->toHaveCount(1)->and($found[0]->severity())->toBe(Severity::Error);
});

it('flags a known secret format in an excepted frontend key', function () {
    $analyzer = new EnvAnalyzer(new SensitivityDetector([], ['*_KEY'], ['VITE_*_KEY']), [], [], frontend: ['VITE_*']);
    $env = EnvFile::fromString('VITE_STRIPE_KEY=sk_'.'live_'.str_repeat('a1B2', 6)."\nVITE_PUSHER_APP_KEY=abc123\n");

    $found = findingsOf($analyzer->audit($env, null, analysisIndex()), FindingCode::SecretInFrontend);

    expect(array_map(fn (Finding $f) => $f->key, $found))->toBe(['VITE_STRIPE_KEY']);
});

it('follows frontend references to keys that are secret by name or by value, excepted names included', function () {
    $analyzer = new EnvAnalyzer(new SensitivityDetector([], ['*_KEY', '*SECRET*'], ['VITE_*_KEY']), [], [], frontend: ['VITE_*']);
    $env = EnvFile::fromString(implode("\n", [
        'STRIPE_SECRET=sk',
        'DATABASE_URL=postgres://app:Tr0ub4dor-real@db/app',
        'PUSHER_APP_KEY=abc',
        'VITE_STRIPE_SECRET_KEY="${STRIPE_SECRET}"',
        'VITE_DB="${DATABASE_URL}"',
        'VITE_PUSHER_APP_KEY="${PUSHER_APP_KEY}"',
        'VITE_HOST="${APP_URL}"',
        'STRIPE_KEY=sk_'.'live_'.str_repeat('a1B2', 6),
        'VITE_STRIPE_KEY="${STRIPE_KEY}"',
    ])."\n");

    $found = findingsOf($analyzer->audit($env, null, analysisIndex()), FindingCode::SecretInFrontend);

    expect(array_map(fn (Finding $f) => $f->key.' '.$f->detail, $found))->toBe([
        'VITE_STRIPE_SECRET_KEY .env:4 · references STRIPE_SECRET',
        'VITE_DB .env:5 · references DATABASE_URL',
        'VITE_STRIPE_KEY .env:9 · references STRIPE_KEY',
    ]);
});
