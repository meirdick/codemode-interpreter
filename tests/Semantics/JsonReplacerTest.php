<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * JSON.stringify with an array replacer that holds a number, or a numeric string key, fails with an internal error.
 * Each expected value is the result of node 26.
 */

it('accepts a number in the replacer array', function () {
    $source = <<<'JS'
return JSON.stringify({ a: 1, b: 2, 1: 'one' }, ['a', 1]);
JS;

    expect(semanticsRun($source))->toBe('"{\\"a\\":1,\\"1\\":\\"one\\"}"');
});

it('accepts a numeric key in the replacer array', function () {
    $source = <<<'JS'
return JSON.stringify({ a: 1, 2: 'two' }, ['2']);
JS;

    expect(semanticsRun($source))->toBe('"{\\"2\\":\\"two\\"}"');
});
