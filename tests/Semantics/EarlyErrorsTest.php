<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Some early errors of strict-mode JavaScript are not reported. The interpreter runs programs that a real engine (and so the other runners) rejects.
 * Each expected value is the result of node 26.
 */

it('rejects a duplicate let', function () {
    $source = <<<'JS'
let x = 1; let x = 2; return x;
JS;

    expect(semanticsErrorType($source))->toBe('syntax');
});

it('rejects let and var with the same name', function () {
    $source = <<<'JS'
let y = 1; var y = 2; return y;
JS;

    expect(semanticsErrorType($source))->toBe('syntax');
});

it('rejects a duplicate const in a block', function () {
    $source = <<<'JS'
{ const a = 1; const a = 2; } return 'ran';
JS;

    expect(semanticsErrorType($source))->toBe('syntax');
});

it('rejects a let that redeclares a parameter', function () {
    $source = <<<'JS'
function f(a) { let a = 2; return a; } return f(1);
JS;

    expect(semanticsErrorType($source))->toBe('syntax');
});

it('rejects an octal escape in strict mode', function () {
    $source = <<<'JS'
return '\101';
JS;

    // Every program is strict (SPEC.md rule 3.2): a syntax error.
    expect(semanticsErrorType($source))->toBe('syntax');
});

it('rejects a legacy octal literal in strict mode', function () {
    $source = <<<'JS'
return 010;
JS;

    // Every program is strict (SPEC.md rule 3.2): a syntax error.
    expect(semanticsErrorType($source))->toBe('syntax');
});

it('rejects delete of an identifier in strict mode', function () {
    $source = <<<'JS'
let x = 1; return delete x;
JS;

    // Every program is strict (SPEC.md rule 3.2): a syntax error.
    expect(semanticsErrorType($source))->toBe('syntax');
});

it('rejects a unary operator before **', function () {
    $source = <<<'JS'
return -2 ** 2;
JS;

    expect(semanticsErrorType($source))->toBe('syntax');
});
