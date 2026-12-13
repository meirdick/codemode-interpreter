<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Number.prototype.toLocaleString rounds the binary value with half-even ties and ignores several options. ICU rounds the shortest decimal form half-up.
 * Each expected value is the result of node 26.
 */

it('rounds two-decimal prices like ICU', function () {
    $source = <<<'JS'
return [1.005, 1.015, 2.675, 10.005, 0.125].map((p) => p.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
JS;

    expect(semanticsRun($source))->toBe('["1.01","1.02","2.68","10.01","0.13"]');
});

it('rounds currency like ICU', function () {
    $source = <<<'JS'
return [1.005, 2.675].map((p) => p.toLocaleString("en-US", { style: "currency", currency: "USD" }));
JS;

    expect(semanticsRun($source))->toBe('["$1.01","$2.68"]');
});

it('rounds with the default three fraction digits like ICU', function () {
    $source = <<<'JS'
return [(1.0005).toLocaleString(), (9.9995).toLocaleString()];
JS;

    expect(semanticsRun($source))->toBe('["1.001","10"]');
});

it('keeps the sign of negative zero', function () {
    $source = <<<'JS'
return (-0).toLocaleString();
JS;

    expect(semanticsRun($source))->toBe('"-0"');
});

it('uses the currency digits and symbols of ICU', function () {
    $source = <<<'JS'
return [(1234.5).toLocaleString("en-US", { style: "currency", currency: "JPY" }), (1234.5).toLocaleString("en-US", { style: "currency", currency: "CAD" }), (1234.5).toLocaleString("en-US", { style: "currency", currency: "INR" }), (1234.5).toLocaleString("en-US", { style: "currency", currency: "AUD" })];
JS;

    expect(semanticsRun($source))->toBe('["¥1,235","CA$1,234.50","₹1,234.50","A$1,234.50"]');
});

it('applies maximumSignificantDigits', function () {
    $source = <<<'JS'
return (1234.5678).toLocaleString("en-US", { maximumSignificantDigits: 3 });
JS;

    expect(semanticsRun($source))->toBe('"1,230"');
});

it('applies compact notation', function () {
    if (! CodeMode\Interpreter\Builtins\Locale::intl() || ! defined('NumberFormatter::DECIMAL_COMPACT_SHORT')) {
        // A skip in the body: ->skip() gives a deprecation of Pest on PHP 8.6.
        $this->markTestSkipped('needs the intl extension and PHP 8.5 or later; else this is an unsupported fault (WithoutIntlTest, next test)');
    }
    $source = <<<'JS'
return (1234567).toLocaleString("en-US", { notation: "compact" });
JS;

    expect(semanticsRun($source))->toBe('"1.2M"');
});

it('ends compact notation with an unsupported fault when PHP has no compact number format', function () {
    if (! CodeMode\Interpreter\Builtins\Locale::intl() || defined('NumberFormatter::DECIMAL_COMPACT_SHORT')) {
        $this->markTestSkipped('only for PHP before 8.5 with intl');
    }
    // NumberFormatter::DECIMAL_COMPACT_SHORT came in PHP 8.5. Before it, intl
    // has no compact form, and a decimal form ("1,234,567") is a silent wrong answer (rule 13.1).
    $result = (new CodeMode\Interpreter\InterpreterRunner)->run("try {\n  return (1234567).toLocaleString('en-US', { notation: 'compact' });\n} catch {\n  return 'fallback';\n}", new CodeMode\Testing\FakeBridge);

    expect($result->ok)->toBeFalse()
        ->and($result->error?->type)->toBe(CodeMode\ErrorType::Unsupported)
        ->and($result->error->message)->toContain("notation 'compact'")
        ->and($result->error->message)->toContain('PHP 8.5');
});

it('applies minimumIntegerDigits', function () {
    $source = <<<'JS'
return [(5).toLocaleString("en-US", { minimumIntegerDigits: 2 }), (12).toLocaleString("en-US", { minimumIntegerDigits: 3 })];
JS;

    expect(semanticsRun($source))->toBe('["05","012"]');
});

it('formats numbers of 1e21 and more with grouping', function () {
    $source = <<<'JS'
return (1e21).toLocaleString();
JS;

    expect(semanticsRun($source))->toBe('"1,000,000,000,000,000,000,000"');
});

it('uses the locale form of elements in Array.prototype.toLocaleString', function () {
    $source = <<<'JS'
return [1234.5, 0.5].toLocaleString();
JS;

    expect(semanticsRun($source))->toBe('"1,234.5,0.5"');
});
