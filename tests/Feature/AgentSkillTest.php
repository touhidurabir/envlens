<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

const SKILL = __DIR__.'/../../resources/boost/skills/envlens/SKILL.md';
const GUIDELINE = __DIR__.'/../../resources/boost/guidelines/core.blade.php';

it('has the front matter agents look for', function () {
    $skill = (string) file_get_contents(SKILL);

    expect($skill)->toStartWith("---\nname: envlens\n")
        ->toMatch('/^description: ".*\.env.*"$/m')
        ->toMatch('/^license: MIT$/m');
});

it('only names commands and options that exist', function (string $file) {
    $commands = Artisan::all();
    preg_match_all('/php artisan (env:[a-z-]+)([^\n`|]*)/', (string) file_get_contents($file), $uses, PREG_SET_ORDER);

    expect($uses)->not->toBeEmpty();

    foreach ($uses as [, $name, $rest]) {
        expect($commands)->toHaveKey($name);
        preg_match_all('/--([a-z][a-z-]*)/', $rest, $options);

        foreach ($options[1] as $option) {
            expect($commands[$name]->getDefinition()->hasOption($option))->toBeTrue("{$name} has no --{$option}");
        }
    }
})->with([SKILL, GUIDELINE]);

it('tells agents not to read env files', function (string $file) {
    expect(strtolower((string) file_get_contents($file)))->toContain('never')->toContain('.env');
})->with([SKILL, GUIDELINE]);

it('sends the user to a separate terminal for secrets', function () {
    expect((string) file_get_contents(SKILL))->toContain('separate terminal');
});

it('keeps the guideline free of Blade syntax', function () {
    expect((string) file_get_contents(GUIDELINE))->not->toContain('{{')->not->toMatch('/(^|\s)@[a-z]/m');
});
