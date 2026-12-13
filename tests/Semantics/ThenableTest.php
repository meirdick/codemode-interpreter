<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * A thenable (an object with a then method) is not adopted by await, Promise.resolve or a then callback.
 * Each expected value is the result of node 26.
 */

it('adopts a thenable in await', function () {
    $source = <<<'JS'
const v = await { then(r) { r(42); } }; return v;
JS;

    expect(semanticsRun($source))->toBe('42');
});

it('adopts a thenable in Promise.resolve', function () {
    $source = <<<'JS'
return await Promise.resolve({ then(r) { r('t'); } });
JS;

    expect(semanticsRun($source))->toBe('"t"');
});

it('adopts a thenable returned from a then callback', function () {
    $source = <<<'JS'
return await Promise.resolve(1).then(() => ({ then(r) { r('from thenable'); } }));
JS;

    expect(semanticsRun($source))->toBe('"from thenable"');
});
