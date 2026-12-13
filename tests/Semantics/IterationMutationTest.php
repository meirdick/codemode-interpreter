<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Array callbacks, for...in, and Map and Set iteration walk a snapshot. JavaScript reads the live object: changes made during the walk are seen.
 * Each expected value is the result of node 26.
 */

it('sees a change to a later element in forEach', function () {
    $source = <<<'JS'
const a = [1, 2, 3]; const seen = []; a.forEach((x, i) => { if (i === 0) a[1] = 99; seen.push(x); }); return seen;
JS;

    expect(semanticsRun($source))->toBe('[1,99,3]');
});

it('sees a change to a later element in map', function () {
    $source = <<<'JS'
const a = [1, 2, 3]; return a.map((x, i) => { if (i === 0) a[2] = 30; return x; });
JS;

    expect(semanticsRun($source))->toBe('[1,2,30]');
});

it('sees splice during forEach', function () {
    $source = <<<'JS'
const a = [1, 2, 3, 4]; const seen = []; a.forEach((x) => { seen.push(x); if (x === 2) a.splice(2, 1); }); return seen;
JS;

    expect(semanticsRun($source))->toBe('[1,2,4]');
});

it('sees a change in reduce', function () {
    $source = <<<'JS'
const a = [1, 2, 3]; return a.reduce((s, x, i) => { if (i === 0) a[2] = 11; return s + x; }, 0);
JS;

    expect(semanticsRun($source))->toBe('14');
});

it('skips a key deleted during for...in', function () {
    $source = <<<'JS'
const o = { a: 1, b: 2, c: 3 }; const keys = []; for (const k in o) { keys.push(k); if (k === 'a') delete o.b; } return keys;
JS;

    expect(semanticsRun($source))->toBe('["a","c"]');
});

it('skips a Map key deleted during iteration', function () {
    $source = <<<'JS'
const m = new Map([['a', 1], ['b', 2], ['c', 3]]); const keys = []; for (const [k] of m) { keys.push(k); if (k === 'a') m.delete('b'); } return keys;
JS;

    expect(semanticsRun($source))->toBe('["a","c"]');
});

it('visits a Map key added during iteration', function () {
    $source = <<<'JS'
const m = new Map([['a', 1], ['b', 2]]); const keys = []; for (const [k] of m) { keys.push(k); if (k === 'b') m.set('z', 3); } return keys;
JS;

    expect(semanticsRun($source))->toBe('["a","b","z"]');
});

it('sees Set changes during iteration', function () {
    $source = <<<'JS'
const s = new Set([1, 2, 3]); const seen = []; for (const v of s) { seen.push(v); if (v === 1) { s.delete(2); s.add(4); } } return seen;
JS;

    expect(semanticsRun($source))->toBe('[1,3,4]');
});
