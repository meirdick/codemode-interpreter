<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Less common Map and Set behavior differs: -0 keys from the constructor, intersection order, iterator helpers.
 * Each expected value is the result of node 26.
 */

it('normalizes a -0 key in the Map constructor', function () {
    $source = <<<'JS'
const m = new Map([[-0, 1]]); return Object.is([...m.keys()][0], -0);
JS;

    expect(semanticsRun($source))->toBe('false');
});

it('orders Set intersection like the spec', function () {
    $source = <<<'JS'
return [...new Set([1, 2, 3, 4]).intersection(new Set([4, 3]))];
JS;

    expect(semanticsRun($source))->toBe('[4,3]');
});

it('has the iterator helpers drop, take, reduce, some, every and find', function () {
    $source = <<<'JS'
const it = () => new Map([['a', 1], ['b', 2], ['c', 3]]).values(); return [[...it().drop(1)], [...it().take(2)], it().reduce((s, x) => s + x, 0), it().some((x) => x > 2), it().every((x) => x > 0), it().find((x) => x > 1)];
JS;

    expect(semanticsRun($source))->toBe('[[2,3],[1,2],6,true,true,2]');
});
