<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * The escape \0 in a string or template literal gives a backslash and the digit 0, not U+0000.
 * Each expected value is the result of node 26.
 */

it('reads \\0 as U+0000 in a string literal', function () {
    $source = <<<'JS'
return ['\0'.length, '\0'.charCodeAt(0), 'a\0b'.split('\0')];
JS;

    expect(semanticsRun($source))->toBe('[1,0,["a","b"]]');
});

it('reads \\0 as U+0000 in a template literal', function () {
    $source = <<<'JS'
return `a\0b`.length;
JS;

    expect(semanticsRun($source))->toBe('3');
});

it('matches U+0000 written as \\0 with a regex', function () {
    $source = <<<'JS'
return 'a\0'.replace(/\0/g, '0');
JS;

    expect(semanticsRun($source))->toBe('"a0"');
});
