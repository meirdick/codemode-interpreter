<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Array destructuring treats a null element as missing: the binding gets undefined and a default applies (Interpreter::bind uses ?? JsUndefined).
 * Each expected value is the result of node 26.
 */

it('keeps a null element in array destructuring', function () {
    $source = <<<'JS'
const [a] = [null]; return [a === null, typeof a];
JS;

    expect(semanticsRun($source))->toBe('[true,"object"]');
});

it('does not apply a default to a null element', function () {
    $source = <<<'JS'
const [b = 'def'] = [null]; return b;
JS;

    expect(semanticsRun($source))->toBe('null');
});

it('keeps null values in Object.entries loops', function () {
    $source = <<<'JS'
const out = []; for (const [k, v] of Object.entries({ x: null, y: 1 })) out.push({ k, v }); return out;
JS;

    expect(semanticsRun($source))->toBe('[{"k":"x","v":null},{"k":"y","v":1}]');
});

it('keeps null values when destructuring Map entries', function () {
    $source = <<<'JS'
const m = new Map([['a', null], ['b', 0]]); const out = {}; for (const [k, v] of m) out[k] = v; return out;
JS;

    expect(semanticsRun($source))->toBe('{"a":null,"b":0}');
});

it('keeps null in array parameter patterns', function () {
    $source = <<<'JS'
return [[1, null]].map(([x, y]) => y === null);
JS;

    expect(semanticsRun($source))->toBe('[true]');
});

it('keeps null from tool results', function () {
    $source = <<<'JS'
const r = await tools.echo({ pair: ['k', null] }); const [key, value] = r.pair; return { key, value };
JS;

    expect(semanticsRun($source))->toBe('{"key":"k","value":null}');
});
