<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Less common language behavior differs.
 * Each expected value is the result of node 26.
 */

it('keeps this in a parenthesized optional call', function () {
    $source = <<<'JS'
const o = { v: 7, m() { return this.v; } }; return (o?.m)();
JS;

    expect(semanticsRun($source))->toBe('7');
});

it('deletes through an optional chain', function () {
    $source = <<<'JS'
const o = { a: { b: 1 } }; delete o?.a.b; return o;
JS;

    expect(semanticsRun($source))->toBe('{"a":{}}');
});

it('accepts an array-like in apply', function () {
    $source = <<<'JS'
return Math.max.apply(null, { length: 2, 0: 5, 1: 3 });
JS;

    expect(semanticsRun($source))->toBe('5');
});

it('constructs with a bound function', function () {
    $source = <<<'JS'
function P(x, y) { this.x = x; this.y = y; } const B = P.bind(null, 1); const p = new B(2); return [p.x, p.y];
JS;

    expect(semanticsRun($source))->toBe('[1,2]');
});

it('has a TDZ for later parameters in defaults', function () {
    $source = <<<'JS'
const b = 'outer'; function f(a = b, b = 1) { return a; } try { return f(); } catch (e) { return e.name; }
JS;

    expect(semanticsRun($source))->toBe('"ReferenceError"');
});

it('infers names for parenthesized functions', function () {
    $source = <<<'JS'
const x = (() => {}); const y = (function () {}); return [x.name, y.name];
JS;

    expect(semanticsRun($source))->toBe('["x","y"]');
});

it('gives the source text in Function.prototype.toString', function () {
    $source = <<<'JS'
function named(a, b) { return a + b; } return [String(named), String(() => 1)];
JS;

    expect(semanticsRun($source))->toBe('["function named(a, b) { return a + b; }","() => 1"]');
});

it('sets the prototype with __proto__ in a literal', function () {
    $source = <<<'JS'
const o = { __proto__: { x: 1 }, y: 2 }; return [o.x, Object.keys(o)];
JS;

    expect(semanticsRun($source))->toBe('[1,["y"]]');
});

it('rejects bad entries in Object.fromEntries', function () {
    $source = <<<'JS'
const out = []; for (const input of [[1], ['ab']]) { try { Object.fromEntries(input); out.push('ok'); } catch (e) { out.push(e.name); } } return out;
JS;

    expect(semanticsRun($source))->toBe('["TypeError","TypeError"]');
});

it('enforces Object.freeze in strict mode', function () {
    $source = <<<'JS'
'use strict';
const o = Object.freeze({ a: 1 }); try { o.a = 2; return 'assigned'; } catch (e) { return [e.name, Object.isFrozen(o)]; }
JS;

    expect(semanticsRun($source))->toBe('["TypeError",true]');
});

it('enforces writable false from defineProperty in strict mode', function () {
    $source = <<<'JS'
'use strict';
const o = {}; Object.defineProperty(o, 'x', { value: 1, writable: false }); try { o.x = 2; return 'assigned'; } catch (e) { return e.name; }
JS;

    expect(semanticsRun($source))->toBe('"TypeError"');
});

it('gives the builtin tags in Object.prototype.toString', function () {
    $source = <<<'JS'
return [Object.prototype.toString.call(JSON), Object.prototype.toString.call(Math), Object.prototype.toString.call([].values())];
JS;

    expect(semanticsRun($source))->toBe('["[object JSON]","[object Math]","[object Array Iterator]"]');
});

it('lists the own message of an Error', function () {
    $source = <<<'JS'
return Object.getOwnPropertyNames(new Error('x')).includes('message');
JS;

    expect(semanticsRun($source))->toBe('true');
});

it('parses a JSON lone surrogate escape', function () {
    $source = <<<'JS'
return JSON.parse('"\\ud800"').length;
JS;

    expect(semanticsRun($source))->toBe('1');
});
