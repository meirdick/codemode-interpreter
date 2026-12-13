<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Less common Array behavior differs: holes, explicit undefined arguments, thisArg, copyWithin, generic calls on array-likes.
 * Each expected value is the result of node 26.
 */

it('keeps holes in reverse', function () {
    $source = <<<'JS'
const a = [1, , 3]; a.reverse(); return [1 in a, Object.keys(a)];
JS;

    expect(semanticsRun($source))->toBe('[false,["0","2"]]');
});

it('fills holes with undefined in toSorted', function () {
    $source = <<<'JS'
return Object.keys([1, , 3].toSorted());
JS;

    expect(semanticsRun($source))->toBe('["0","1","2"]');
});

it('treats an explicit undefined fromIndex in lastIndexOf as 0', function () {
    $source = <<<'JS'
return [1, 2, 1].lastIndexOf(1, undefined);
JS;

    expect(semanticsRun($source))->toBe('0');
});

it('passes thisArg to the Array.from mapper', function () {
    $source = <<<'JS'
return Array.from([1, 2], function (x) { return x + this.k; }, { k: 10 });
JS;

    expect(semanticsRun($source))->toBe('[11,12]');
});

it('has copyWithin', function () {
    $source = <<<'JS'
return [1, 2, 3, 4, 5].copyWithin(0, 3);
JS;

    expect(semanticsRun($source))->toBe('[4,5,3,4,5]');
});

it('runs Array.prototype methods on array-likes', function () {
    $source = <<<'JS'
return [Array.prototype.map.call({ length: 2, 0: 'a', 1: 'b' }, (x) => x + x), Array.prototype.join.call({ length: 2, 0: 'x', 1: 'y' }, '-')];
JS;

    expect(semanticsRun($source))->toBe('[["aa","bb"],"x-y"]');
});
