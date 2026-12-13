<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * A class with a class escape next to a hyphen, such as [\w-.], is a SyntaxError. JavaScript (Annex B, no u flag) reads the hyphen as a literal. The common e-mail pattern uses this form.
 * Each expected value is the result of node 26.
 */

it('accepts [\\w-.] as a class with a literal hyphen', function () {
    $source = <<<'JS'
return /^[\w-.]+$/.test('a-b.c');
JS;

    expect(semanticsRun($source))->toBe('true');
});

it('accepts the common e-mail pattern', function () {
    $source = <<<'JS'
return ['ann@example.com', 'bad@'].map((e) => /^[\w-\.]+@([\w-]+\.)+[\w-]{2,4}$/.test(e));
JS;

    expect(semanticsRun($source))->toBe('[true,false]');
});

it('accepts a class escape as a range end', function () {
    $source = <<<'JS'
return [new RegExp('[a-\\d]').test('-'), new RegExp('[\\d-x]').test('-')];
JS;

    expect(semanticsRun($source))->toBe('[true,true]');
});
