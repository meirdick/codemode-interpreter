<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * toPrecision and toExponential round exact binary ties half-even (sprintf). JavaScript rounds them up.
 * Each expected value is the result of node 26.
 */

it('rounds exact ties up in toPrecision', function () {
    $source = <<<'JS'
return [(25).toPrecision(1), (125).toPrecision(2), (35).toPrecision(1)];
JS;

    expect(semanticsRun($source))->toBe('["3e+1","1.3e+2","4e+1"]');
});

it('rounds exact ties up in toExponential', function () {
    $source = <<<'JS'
return [(1.25).toExponential(1), (2.5).toExponential(0), (1.125).toExponential(2), (25).toExponential(0)];
JS;

    expect(semanticsRun($source))->toBe('["1.3e+0","3e+0","1.13e+0","3e+1"]');
});
