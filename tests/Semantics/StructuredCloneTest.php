<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * structuredClone gives a plain object for an Error or a RegExp, drops extra array properties, and throws a plain Error for a function.
 * Each expected value is the result of node 26.
 */

it('clones an Error as an Error', function () {
    $source = <<<'JS'
const c = structuredClone(new TypeError('bad')); return [c instanceof Error, c.message, c.name];
JS;

    expect(semanticsRun($source))->toBe('[true,"bad","TypeError"]');
});

it('clones a RegExp as a RegExp', function () {
    $source = <<<'JS'
const c = structuredClone(/ab+/gi); return [c instanceof RegExp, String(c)];
JS;

    expect(semanticsRun($source))->toBe('[true,"/ab+/gi"]');
});

it('throws DataCloneError for a function', function () {
    $source = <<<'JS'
try { structuredClone({ f() {} }); } catch (e) { return e.name; }
JS;

    expect(semanticsRun($source))->toBe('"DataCloneError"');
});
