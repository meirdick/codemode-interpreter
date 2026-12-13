<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * SPEC.md rule 3.2: every program runs in strict mode. Each expected value
 * is the result of the reference (packages/codemode/reference/run-node.mjs).
 */

it('binds this as strict code does: undefined for a plain call', function () {
    $source = <<<'JS'
function f() { return typeof this; } function g() { return this === globalThis; } const o = { m() { return this === o; } }; function P() { this.a = 1; } function s() { return typeof this; } return [typeof this, this === globalThis, f(), g(), o.m(), new P().a, s(), (() => typeof this)(), [1].map(function () { return this === globalThis; })[0], f.call(null)];
JS;

    expect(semanticsRun($source))->toBe('["undefined",false,"undefined",false,true,1,"undefined","undefined",false,"object"]');
});

it('keeps this undefined after a "use strict" directive at the top of the program', function () {
    $source = "'use strict';\nfunction f() { return typeof this; } return [typeof this, f(), (() => typeof this)(), [1].map(function () { return typeof this; })[0]];";

    expect(semanticsRun($source))->toBe('["undefined","undefined","undefined","undefined"]');
});

it('passes a primitive this as it is', function () {
    expect(semanticsRun("function f() { return typeof this; }\nreturn [f.call('a'), f.call(1)];"))->toBe('["string","number"]');
});

it('keeps a function declared in a block in its block', function () {
    expect(semanticsRun('const out = []; out.push(typeof f); if (true) { function f() { return 1; } } try { out.push(f()); } catch (e) { out.push(e.name); } return out;'))
        ->toBe('["undefined","ReferenceError"]')
        ->and(semanticsRun("'use strict';\n{ function f() { return 1; } } try { return f(); } catch (e) { return e.name; }"))->toBe('"ReferenceError"');
});

it('accepts a var and a function of one name at the top of a function body', function () {
    expect(semanticsRun('var f = 0; function f() { return 1; } return typeof f;'))->toBe('"number"');
});

it('gives a syntax error for two function declarations of one name in a block', function () {
    expect(semanticsRun('{ function f() { return 1; } function f() { return 2; } } return f();'))->toBe("syntax: SyntaxError: Identifier 'f' has already been declared");
});

it('throws a TypeError for a write or a delete that cannot happen', function () {
    $source = <<<'JS'
const out = []; for (const f of [() => { Object.freeze({ x: 1 }).x = 2; }, () => { Object.seal({}).y = 1; }, () => { 'abc'.x = 1; }, () => { undefined = 1; }, () => { (function g() {}).length = 1; }, () => delete Object.freeze({ x: 1 }).x, () => delete 'abc'[0], () => delete function () {}.prototype]) { try { f(); out.push('no'); } catch (e) { out.push(e.name); } } return out;
JS;

    expect(semanticsRun($source))->toBe('["TypeError","TypeError","TypeError","TypeError","TypeError","TypeError","TypeError","TypeError"]');
});

it('keeps any writable and configurable mix of a property, as node does', function () {
    // Contract version 1: the runtime keeps writable and configurable apart (F19), so these give the node value.
    // Programs run as strict code. node: ["TypeError",1,2], ["TypeError","TypeError",1].
    expect(semanticsRun("const o = {}; Object.defineProperty(o, 'x', { value: 1, writable: true }); o.x = 2; try { delete o.x } catch (e) { return [e.name, Object.getOwnPropertyDescriptor(o, 'x').configurable ? 1 : 0, o.x] }"))->toBe('["TypeError",0,2]')
        ->and(semanticsRun("const o = { x: 1 }; Object.defineProperty(o, 'x', { writable: false }); const r = []; try { o.x = 2 } catch (e) { r.push(e.name) } r.push(delete o.x, 'x' in o); return r;"))->toBe('["TypeError",true,false]');
});

it('faults on a delete of a function length or name, which this runtime cannot keep', function () {
    expect(semanticsErrorType("try { function f(a) {} delete f.length; return f.length; } catch (e) { return 'caught'; }"))->toBe('unsupported');
});
