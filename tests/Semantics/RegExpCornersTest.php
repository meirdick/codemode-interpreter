<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Less common RegExp behavior differs: a backreference to an unset group, long Unicode property names, flags order, sticky and hasIndices properties, source escaping, RegExp.escape.
 * Each expected value is the result of node 26.
 */

it('matches a backreference to an unset group as empty', function () {
    $source = <<<'JS'
return [/(a)?b\1/.exec('b'), /(?:(a)|b)\1/.exec('b')];
JS;

    expect(semanticsRun($source))->toBe('[["b",null],["b",null]]');
});

it('accepts long Unicode property names', function () {
    $source = <<<'JS'
return /\p{Letter}+/u.exec('héllo1')[0];
JS;

    expect(semanticsRun($source))->toBe('"héllo"');
});

it('gives flags in canonical order', function () {
    $source = <<<'JS'
return new RegExp('a', 'mig').flags;
JS;

    expect(semanticsRun($source))->toBe('"gim"');
});

it('has the sticky and hasIndices properties', function () {
    $source = <<<'JS'
return [/a/.sticky, /a/.hasIndices];
JS;

    expect(semanticsRun($source))->toBe('[false,false]');
});

it('escapes the source', function () {
    $source = <<<'JS'
return [new RegExp('a/b').source, new RegExp('').source, String(new RegExp('\n'))];
JS;

    expect(semanticsRun($source))->toBe('["a\\\\/b","(?:)","/\\\\n/"]');
});

it('escapes a leading letter or digit in RegExp.escape', function () {
    $source = <<<'JS'
return [RegExp.escape('a.b'), RegExp.escape('x-y')];
JS;

    expect(semanticsRun($source))->toBe('["\\\\x61\\\\.b","\\\\x78\\\\x2dy"]');
});
