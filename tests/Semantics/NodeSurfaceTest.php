<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * The built-in objects have the members of the node reference harness
 * (src/Builtins/NodeSurface.php, from tools/surface/build.sh). A member that
 * node has and this runtime does not is an unsupported fault when the
 * program reads it or checks for it: a typeof check or a catch would
 * otherwise take another branch than in node.
 * Each expected value is the result of node 26 with that harness.
 */

it('has the members of node where it answers', function () {
    $source = <<<'JS'
const it = [].values(); return [typeof console.table, typeof console.dir, typeof console.log, typeof Function.prototype, typeof Object.getPrototypeOf(Object.getPrototypeOf(it)).map, Object.hasOwn(Object.getPrototypeOf(it), 'map'), Object.getPrototypeOf(async function () {}) !== Function.prototype, Object.getPrototypeOf(Object.getPrototypeOf(async () => 1)) === Function.prototype, Object.hasOwn(Math, 'max'), 'map' in [], typeof [].notThere, typeof Math.notThere, Object.keys(Math)];
JS;

    expect(semanticsRun($source))->toBe('["undefined","undefined","function","function","function",false,true,true,true,true,"undefined","undefined",[]]');
});

it('has the constructor of an async function, which refuses code from a string (SPEC.md rule 13.6)', function () {
    expect(semanticsRun('return [(async () => 1).constructor.name, (async () => 1).constructor.length]'))->toBe('["AsyncFunction",1]')
        ->and(semanticsErrorType("try { (async () => 1).constructor('return 1'); } catch { return 'caught'; }"))->toBe('unsupported');
});

it('faults on a member that node has and this runtime does not', function (string $source) {
    expect(semanticsErrorType("try { return {$source}; } catch (e) { return 'caught'; }"))->toBe('unsupported');
})->with([
    'a call' => ['Promise.try(() => 1)'],
    'a string method' => ["typeof ''.anchor"],
    'a legacy RegExp static' => ['RegExp.$1'],
    'a Date method' => ['typeof new Date(0).setYear'],
    'an Object.prototype member' => ['typeof ({}).__defineGetter__'],
    'caller of a function' => ['typeof (function f() {}).caller'],
    'a member node finds earlier' => ['[].values().constructor === Object'],
]);

it('answers an existence check of a member that node has as node does, and faults on a read', function () {
    // SPEC.md rule 13.4 (version 1): a member that node has and this runtime does not is an own accessor
    // that ends the run when it is read. An existence check gives the node value; it is not a fault.
    // node: [true,true,44,"function"].
    expect(semanticsRun("return ['try' in Promise, Object.hasOwn(JSON, 'rawJSON'), Object.getOwnPropertyNames(Math).length, typeof Object.getOwnPropertyDescriptor];"))
        ->toBe('[true,true,44,"function"]')
        ->and(semanticsErrorType("try { return typeof Promise.try; } catch { return 'caught'; }"))->toBe('unsupported');
});

it('lets a program delete a member of a built-in and then read it, as node does', function () {
    // node: [true, "undefined", false].
    expect(semanticsRun("const max = Math.max; const r = [delete Math.max, typeof Math.max]; Math.max = max; return [...r, Object.hasOwn(Math, 'notThere')];"))->toBe('[true,"undefined",false]');
});

it('gives the own property names of node, in node order', function () {
    $source = <<<'JS'
const f = new Intl.DateTimeFormat('en-US'); return [Object.getOwnPropertyNames(function g(a) {}), Object.getOwnPropertyNames((a) => 1), Object.getOwnPropertyNames(Math.max), Object.getOwnPropertyNames(f), Object.hasOwn(f, 'format'), typeof f.format, Object.getOwnPropertyNames(Map)];
JS;

    expect(semanticsRun($source))->toBe('[["length","name","prototype"],["length","name"],["length","name"],[],false,"function",["length","name","prototype","groupBy"]]');
});
