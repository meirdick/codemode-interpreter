<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Error messages differ from V8. Programs that test e.message, and the model that reads the error, see other text.
 * Each expected value is the result of node 26.
 */

it('gives the V8 message for a read of undefined', function () {
    $source = <<<'JS'
const o = {}; try { o.a.b; } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"Cannot read properties of undefined (reading \'b\')"');
});

it('gives the V8 message for a write to undefined', function () {
    $source = <<<'JS'
let u; try { u.x = 1; } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"Cannot set properties of undefined (setting \'x\')"');
});

it('gives the V8 message for assignment to a const', function () {
    $source = <<<'JS'
const c = 1; try { c = 2; } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"Assignment to constant variable."');
});

it('gives the V8 message for a computed call that is not a function', function () {
    $source = <<<'JS'
const o = {}; try { o['foo'](); } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"o.foo is not a function"');
});

it('gives the V8 message for a method call on a literal', function () {
    $source = <<<'JS'
try { [1].foo(); } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"[1].foo is not a function"');
});

it('gives the V8 message for destructuring null', function () {
    $source = <<<'JS'
try { const { a } = null; } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"Cannot destructure property \'a\' of \'null\' as it is null."');
});

it('gives the V8 message for a non-iterable object', function () {
    $source = <<<'JS'
try { const [x] = {}; } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"{} is not iterable"');
});

it('gives the V8 message for bad JSON', function () {
    $source = <<<'JS'
try { JSON.parse('{bad'); } catch (e) { return e.message; }
JS;

    expect(semanticsRun($source))->toBe('"Expected property name or \'}\' in JSON at position 1 (line 1 column 2)"');
});
