<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * A float with an integer value (3.0 from JSON.parse or from a PHP tool result) is not accepted where an integer is needed: new Array(n), array length and String.fromCodePoint throw RangeError (is_int checks).
 * Each expected value is the result of node 26.
 */

it('accepts a float count from JSON.parse in new Array', function () {
    $source = <<<'JS'
const v = JSON.parse('{"n": 3.0}'); return new Array(v.n).length;
JS;

    expect(semanticsRun($source))->toBe('3');
});

it('accepts a float length from JSON.parse', function () {
    $source = <<<'JS'
const v = JSON.parse('{"m": 2.0}'); const a = [1, 2, 3, 4]; a.length = v.m; return a;
JS;

    expect(semanticsRun($source))->toBe('[1,2]');
});

it('accepts a float code point from JSON.parse', function () {
    $source = <<<'JS'
const v = JSON.parse('{"c": 65.0}'); return String.fromCodePoint(v.c);
JS;

    expect(semanticsRun($source))->toBe('"A"');
});

it('accepts a float count from a PHP tool result', function () {
    $source = <<<'JS'
const f = await tools.floaty({}); return [new Array(f.count).length, String.fromCodePoint(62 + f.count)];
JS;

    expect(semanticsRun($source))->toBe('[3,"A"]');
});
