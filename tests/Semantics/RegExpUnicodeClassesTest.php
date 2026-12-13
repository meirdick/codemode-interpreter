<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Every pattern compiles with the PCRE u modifier, and PHP sets PCRE2_UCP with it. So \w, \d, \s and \b match Unicode letters, digits and spaces. In JavaScript they are ASCII only, also with the u flag.
 * Each expected value is the result of node 26.
 */

it('matches only ASCII word characters with \\w', function () {
    $source = <<<'JS'
return 'café crème'.match(/\w+/g);
JS;

    expect(semanticsRun($source))->toBe('["caf","cr","me"]');
});

it('matches only ASCII word characters with \\w and the u flag', function () {
    $source = <<<'JS'
return 'café'.match(/\w+/gu);
JS;

    expect(semanticsRun($source))->toBe('["caf"]');
});

it('matches only ASCII digits with \\d', function () {
    $source = <<<'JS'
return [/\d/.test('٣'), 'a٣b'.replace(/\d/g, '#')];
JS;

    expect(semanticsRun($source))->toBe('[false,"a٣b"]');
});

it('uses ASCII word boundaries with \\b', function () {
    $source = <<<'JS'
return 'naïve'.replace(/\b\w/g, (c) => c.toUpperCase());
JS;

    expect(semanticsRun($source))->toBe('"NaïVe"');
});

it('does not match U+0085 with \\s', function () {
    $source = <<<'JS'
return /\s/.test('\u0085');
JS;

    expect(semanticsRun($source))->toBe('false');
});

it('keeps the common slugify idiom', function () {
    $source = <<<'JS'
return 'Café Crème'.toLowerCase().replace(/[^\w]+/g, '-');
JS;

    expect(semanticsRun($source))->toBe('"caf-cr-me"');
});

it('does not fold the long s and Kelvin sign without the u flag', function () {
    $source = <<<'JS'
return [/s/i.test('\u017f'), /k/i.test('\u212a')];
JS;

    // node 26: [false,false]. PCRE2 before 10.43 has no (?r) and folds them: there the run refuses
    // (rule 1.4: the reference outcome or unsupported; CaselessGuard, F02).
    expect(semanticsRun($source))->toBe(CodeMode\Interpreter\Runtime\RegExpTranslator::restrictCaseless()
        ? '[false,false]'
        : 'unsupported: Case-insensitive matching of the character U+017F is not available in this runtime.');
});
