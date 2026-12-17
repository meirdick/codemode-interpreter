<?php

declare(strict_types=1);

use CodeMode\ProgramInput;

it('reads the record as a frozen input', function () {
    $result = runJs('return input.n + 1;', [], null, null, null, ['n' => 6]);

    expect($result->ok)->toBeTrue()
        ->and($result->json)->toBe('7');
});

it('gives null when the run passes no record', function () {
    expect(jsJson('return input'))->toBe('null');
});

it('refuses a write to input', function () {
    $result = runJs('input.n = 2; return input.n;', [], null, null, null, ['n' => 1]);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type->value)->toBe('runtime')
        ->and($result->error->message)->toContain('TypeError');
});

it('ends a 501-level record with limit before the program', function () {
    $value = null;
    for ($i = 0; $i < 501; $i++) {
        $value = [$value];
    }
    $result = runJs('return 1;', [], null, null, null, $value);

    expect($result->ok)->toBeFalse()
        ->and($result->error->message)->toBe(ProgramInput::LIMIT)
        ->and($result->toolCalls)->toBe(0);
});
