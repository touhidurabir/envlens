<?php

declare(strict_types=1);

use Touhidurabir\EnvLens\Env\EnvFile;
use Touhidurabir\EnvLens\Mutation\ChangeType;
use Touhidurabir\EnvLens\Mutation\KeySetter;
use Touhidurabir\EnvLens\Security\SensitivityDetector;

function setter(): KeySetter
{
    return new KeySetter(new SensitivityDetector(['APP_KEY'], ['*SECRET*', '*PASSWORD*'], []));
}

it('accepts the key names phpdotenv can parse', function (string $key, bool $valid): void {
    expect(setter()->isValidName($key))->toBe($valid);
})->with([
    ['APP_URL', true], ['app.url', true], ['1A', true], ['_X', true],
    ['A-B', false], ['A B', false], ['', false], ['.A', false], ["A\n", false],
]);

it('knows a key from the target, the example, or the code', function (): void {
    $index = analysisIndex();
    $target = EnvFile::fromString("ONLY_HERE=1\n");
    $example = EnvFile::fromString("IN_EXAMPLE=\n");

    expect(setter()->isKnown('ONLY_HERE', $target, $example, $index))->toBeTrue()
        ->and(setter()->isKnown('IN_EXAMPLE', $target, $example, $index))->toBeTrue()
        ->and(setter()->isKnown('APP_URL', $target, null, $index))->toBeTrue()
        ->and(setter()->isKnown('NOBODY_KNOWS', $target, $example, $index))->toBeFalse();
});

it('lists the lines of a key defined more than once', function (): void {
    $file = EnvFile::fromString("A=1\nB=1\nC=1\n# x\nB=2\n");

    expect(setter()->duplicateLines($file, 'B'))->toBe([2, 5])
        ->and(setter()->duplicateLines($file, 'A'))->toBe([]);
});

it('plans an update, an add, or nothing', function (): void {
    $file = EnvFile::fromString("A=1\n");

    expect(setter()->change($file, 'A', '2')?->type)->toBe(ChangeType::Update)
        ->and(setter()->change($file, 'B', '2')?->type)->toBe(ChangeType::Add)
        ->and(setter()->change($file, 'A', '1'))->toBeNull();
});

it('treats an empty value as a change from a key with no value', function (): void {
    expect(setter()->change(EnvFile::fromString("A\n"), 'A', '')?->type)->toBe(ChangeType::Update);
});

it('finds secrets by name, by the new value, by the current value, or when forced', function (): void {
    $s = setter();

    expect($s->isSecret('STRIPE_SECRET', 'x', null, false))->toBeTrue()
        ->and($s->isSecret('DEPLOY_VALUE', 'ghp_'.str_repeat('a', 36), null, false))->toBeTrue()
        ->and($s->isSecret('DEPLOY_VALUE', 'plain', 'ghp_'.str_repeat('a', 36), false))->toBeTrue()
        ->and($s->isSecret('APP_NAME', 'plain', null, true))->toBeTrue()
        ->and($s->isSecret('APP_NAME', 'plain', 'Laravel', false))->toBeFalse();
});

it('lists the other env files that lack the key', function (): void {
    $dir = fixtureProject('basic');
    file_put_contents($dir.'/.env', "A=1\n");
    file_put_contents($dir.'/.env.staging', "B=1\n");
    file_put_contents($dir.'/.env.testing', "A=2\n");
    file_put_contents($dir.'/.env.encrypted', 'x');
    mkdir($dir.'/.env.d');

    $files = array_map('basename', setter()->otherFiles($dir, $dir.'/.env', 'A'));
    sort($files);

    expect($files)->toBe(['.env.example', '.env.staging']);
});

it('leaves symlinked env files out of the other files', function (): void {
    $dir = fixtureProject('basic');
    $outside = fixtureProject('basic');
    file_put_contents($dir.'/.env', "A=1\n");
    symlink($outside.'/.env', $dir.'/.env.linked');

    expect(array_map('basename', setter()->otherFiles($dir, $dir.'/.env', 'A')))->toBe(['.env.example']);
})->skipOnWindows();
