<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Less common number behavior differs: toString with a radix stops after 20 fraction digits, JSON.parse loses -0, and Math.exp(1) is not Math.E.
 * Each expected value is the result of node 26.
 */

it('gives all fraction digits in toString(2)', function () {
    $source = <<<'JS'
return (0.1).toString(2);
JS;

    expect(semanticsRun($source))->toBe('"0.0001100110011001100110011001100110011001100110011001101"');
});

it('keeps -0 from JSON.parse', function () {
    $source = <<<'JS'
return Object.is(JSON.parse('-0'), -0);
JS;

    expect(semanticsRun($source))->toBe('true');
});

it('gives Math.E for Math.exp(1)', function () {
    $source = <<<'JS'
return Math.exp(1) === Math.E;
JS;

    expect(semanticsRun($source))->toBe('true');
});
