<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * String.prototype.normalize('NFKC') uses Normalizer flag 48, which is NFKC_Casefold: it also changes the case.
 * Each expected value is the result of node 26.
 */

it('keeps the case in NFKC', function () {
    $source = <<<'JS'
return ['ÅＡﬁ①'.normalize('NFKC'), 'ABC'.normalize('NFKC')];
JS;

    expect(semanticsRun($source))->toBe('["ÅAfi1","ABC"]');
});
