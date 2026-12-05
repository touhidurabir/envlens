<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Analysis\Finding;
use Touhidurabir\EnvLens\Analysis\FindingCode;
use Touhidurabir\EnvLens\Analysis\Severity;
use Touhidurabir\EnvLens\Env\EnvFile;

/** @return array{commit: string, date: string, path: string, blob: string} */
function version(string $commit, string $date, string $path, string $blob): array
{
    return ['commit' => str_pad($commit, 40, '0'), 'date' => $date, 'path' => $path, 'blob' => $blob];
}

it('reports each sensitive key committed in an env file once per path, oldest commit first', function () {
    $versions = [
        version('c3', '2026-03-01T00:00:00+00:00', '.env', 'b3'),
        version('c2', '2026-02-01T00:00:00+00:00', '.env', 'b2'),
        version('c1', '2026-01-01T10:00:00+00:00', '.env', 'b1'),
    ];
    $contents = [
        'b1' => "APP_NAME=Shop\nDB_PASSWORD=first-pass-1\n",
        'b2' => "DB_PASSWORD=second-pass-2\nSTRIPE_SECRET=sk-live-9\n",
        'b3' => "DB_PASSWORD=second-pass-2\n",
    ];

    $found = analyzer()->history($versions, $contents, null);

    expect(array_map(fn (Finding $f) => $f->key, $found))->toBe(['DB_PASSWORD', 'STRIPE_SECRET'])
        ->and($found[0]->code)->toBe(FindingCode::HistorySecret)
        ->and($found[0]->severity())->toBe(Severity::Warning)
        ->and($found[0]->file)->toBe('.env')
        ->and($found[0]->message)->toBe('DB_PASSWORD was committed in .env: 2 values, first in c1000000 on 2026-01-01')
        ->and($found[1]->message)->toBe('STRIPE_SECRET was committed in .env: 1 value, first in c2000000 on 2026-02-01')
        ->and(json_encode($found))->not->toContain('first-pass-1')->not->toContain('second-pass-2');
});

it('says whether a committed value is still the one in use', function () {
    $versions = [version('c1', '2026-01-01T00:00:00+00:00', '.env', 'b1')];
    $contents = ['b1' => "DB_PASSWORD=still-here-1\nMAIL_PASSWORD=old-mail-1\nREDIS_PASSWORD=gone-1\nAPI_SECRET=old-api-1\n"];
    $current = EnvFile::fromString("DB_PASSWORD=still-here-1\nMAIL_PASSWORD=rotated-2\nAPI_SECRET=\n", '/app/.env');

    $found = analyzer()->history($versions, $contents, $current);

    expect($found[0]->detail)->toBe('.env since c1000000 2026-01-01 · still in use')
        ->and($found[0]->hint)->toContain('Rotate DB_PASSWORD now')
        ->and($found[1]->detail)->toBe('.env since c1000000 2026-01-01 · changed since')
        ->and($found[1]->hint)->toContain('was revoked')
        ->and($found[2]->detail)->toBe('.env since c1000000 2026-01-01 · not in .env now')
        ->and($found[3]->detail)->toBe('.env since c1000000 2026-01-01 · empty in .env now');
});

it('skips filler, empty values, non-sensitive keys and allowed keys', function () {
    $versions = [version('c1', '2026-01-01T00:00:00+00:00', '.env.example', 'b1')];
    $contents = ['b1' => "DB_PASSWORD=password\nMAIL_PASSWORD=\nAPP_NAME=Shop\nAPP_SECRET=public-demo\nREDIS_PASSWORD=\${X}\n"];

    expect(analyzer(allowValues: ['APP_SECRET'])->history($versions, $contents, null))->toBe([]);
});

it('reports the same key separately for each path, and ignores versions it could not read', function () {
    $versions = [
        version('c2', '2026-02-01T00:00:00+00:00', 'deploy/.env.production', 'b2'),
        version('c1', '2026-01-01T00:00:00+00:00', '.env', 'b1'),
        version('c0', '2025-12-01T00:00:00+00:00', '.env', 'unreadable'),
    ];
    $contents = ['b1' => "DB_PASSWORD=one-real-1\n", 'b2' => "DB_PASSWORD=one-real-1\n"];

    $found = analyzer()->history($versions, $contents, null);

    expect(array_map(fn (Finding $f) => $f->file, $found))->toBe(['.env', 'deploy/.env.production'])
        ->and($found[0]->detail)->toBe('.env since c1000000 2026-01-01');
});
