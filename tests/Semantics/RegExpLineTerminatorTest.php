<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * With the m flag, ^ and $ use only \n as the line end (PCRE default). JavaScript also stops at \r, \u2028 and \u2029, so CRLF text does not match.
 * Each expected value is the result of node 26.
 */

it('matches $ before \\r\\n with the m flag', function () {
    $source = <<<'JS'
return /a$/m.test('a\r\nb');
JS;

    expect(semanticsRun($source))->toBe('true');
});

it('matches lines of CRLF text with matchAll', function () {
    $source = <<<'JS'
const out = {}; for (const m of 'name: Ann\r\nage: 30\r\n'.matchAll(/^(\w+): (.*)$/gm)) out[m[1]] = m[2]; return out;
JS;

    expect(semanticsRun($source))->toBe('{"name":"Ann","age":"30"}');
});

it('matches ^ after \\r with the m flag', function () {
    $source = <<<'JS'
return 'l1\rl2'.match(/^l\d/gm);
JS;

    expect(semanticsRun($source))->toBe('["l1","l2"]');
});

it('matches $ before \\u2028 with the m flag', function () {
    $source = <<<'JS'
return /a$/m.test('a\u2028b');
JS;

    expect(semanticsRun($source))->toBe('true');
});
