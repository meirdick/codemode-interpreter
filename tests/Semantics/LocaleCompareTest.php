<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * localeCompare is a lowercase strcmp, not a collation. Accented letters sort after z, punctuation sorts in byte order, and the numeric option ignores leading zeros differently from ICU. The intl extension (Collator) is present.
 * Each expected value is the result of node 26.
 */

it('sorts accented names next to their base letter', function () {
    $source = <<<'JS'
return ['Zoë', 'anna', 'Émile', 'bob', 'Ángel'].sort((a, b) => a.localeCompare(b));
JS;

    expect(semanticsRun($source))->toBe('["Ángel","anna","bob","Émile","Zoë"]');
})->skip(! CodeMode\Interpreter\Builtins\Locale::intl(), 'needs the intl extension; without it this is an unsupported fault (WithoutIntlTest)');

it('compares accented and plain letters like ICU', function () {
    $source = <<<'JS'
return ['é'.localeCompare('f'), 'ä'.localeCompare('b'), 'Ö'.localeCompare('p')];
JS;

    expect(semanticsRun($source))->toBe('[-1,-1,-1]');
})->skip(! CodeMode\Interpreter\Builtins\Locale::intl(), 'needs the intl extension; without it this is an unsupported fault (WithoutIntlTest)');

it('orders punctuation like ICU', function () {
    $source = <<<'JS'
return ['x.y', 'x_y', 'x-y', 'x y', 'xy'].sort((a, b) => a.localeCompare(b));
JS;

    expect(semanticsRun($source))->toBe('["x y","x_y","x-y","x.y","xy"]');
});

it('treats accents as equal with sensitivity base', function () {
    $source = <<<'JS'
return ['a'.localeCompare('á', undefined, { sensitivity: 'base' }), 'a'.localeCompare('A', undefined, { sensitivity: 'accent' }), 'a'.localeCompare('á', undefined, { sensitivity: 'accent' })];
JS;

    expect(semanticsRun($source))->toBe('[0,0,-1]');
})->skip(! CodeMode\Interpreter\Builtins\Locale::intl(), 'needs the intl extension; without it this is an unsupported fault (WithoutIntlTest)');

it('sorts numeric strings with leading zeros like ICU', function () {
    $source = <<<'JS'
return ['file10.txt', 'file02.txt', 'file1.txt', 'File1.txt', 'file2.txt'].sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));
JS;

    expect(semanticsRun($source))->toBe('["file1.txt","File1.txt","file02.txt","file2.txt","file10.txt"]');
});
