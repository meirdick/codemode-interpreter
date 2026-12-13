<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * One test for each finding of the version 1 verification of this runner
 * (F03 to F19) and for the version 1 rules that changed after the build.
 * Each expected value is the result of the node 26 reference harness
 * (packages/codemode/reference/run-node.mjs) for the same program.
 */

it('runs the jobs of Promise.prototype.finally in node order (F03)', function () {
    $source = 'const log = []; Promise.resolve().then(() => log.push(1)).then(() => log.push(2)).then(() => log.push(3)).then(() => log.push(4)).then(() => log.push(5)); Promise.reject(0).finally(() => {}).catch(() => log.push("c")); Promise.resolve(0).finally(() => {}).then(() => log.push("t")); await null; await null; await null; await null; await null; await null; return log;';

    expect(semanticsRun($source))->toBe('[1,2,3,4,"c","t",5]');
});

it('keeps a thrown error of the finally callback and the value of the promise', function () {
    expect(semanticsRun('const a = await Promise.resolve(1).finally(() => 2); const b = await Promise.reject(3).finally(() => 4).catch(e => e); const c = await Promise.resolve(1).finally(() => { throw 5 }).catch(e => e); return [a, b, c];'))
        ->toBe('[1,3,5]');
});

it('matches a sticky regexp only at lastIndex in replace, match, search and matchAll (F04)', function () {
    $source = 'const y = /a/y; y.lastIndex = 1; const r = ["baa".replace(/a/y, "x"), "aab".replace(/a/gy, "x"), "baa".match(/a/y), "baa".search(/a/y), "aba".replaceAll(/a/gy, "x"), "baa".replace(y, "x"), y.lastIndex]; const g = /a/g; g.lastIndex = 2; r.push([..."aaaa".matchAll(g)].length, g.lastIndex); return r;';

    expect(semanticsRun($source))->toBe('["baa","xxb",null,-1,"xba","bxa",2,2,2]');
});

it('gives an error no own message when the message is undefined (F06)', function () {
    expect(semanticsRun('return [new Error(undefined).hasOwnProperty("message"), new TypeError().hasOwnProperty("message"), new AggregateError([], undefined).hasOwnProperty("message"), new Error(undefined).message, String(new RangeError())];'))
        ->toBe('[false,false,false,"","RangeError"]');
});

it('gives the whole method definition as the source text of a method (F07)', function () {
    expect(semanticsRun('const o = { f() { return 1 }, async g() {}, ["c" + "k"]() {}, \'q x\'(a) { return a } }; return [String(o.f), String(o.g), String(o.ck), String(o["q x"])];'))
        ->toBe('["f() { return 1 }","async g() {}","[\"c\" + \"k\"]() {}","\'q x\'(a) { return a }"]');
});

it('gives the Math values of V8, not of the C library (F09, rule 13.11)', function () {
    expect(semanticsRun('return [Math.sin(1e22), Math.cos(1e300), Math.tan(1.5707963267948966), Math.acosh(1.0000001), Math.sinh(0.7), Math.cbrt(3), Math.log10(2), Math.atan2(-1e-254, 1e179), Math.hypot(1e200, 1e200, 3), Math.pow(2, 0.5), 1.1 ** 2, Math.expm1(1e-5), Math.asinh(-3.5), Math.atanh(0.3), Math.log1p(1e-17)];'))
        ->toBe('[-0.8522008497671888,-0.5753861119575491,16331239353195370,0.0004472135919037347,0.7585837018395334,1.4422495703074083,0.3010299956639812,0,1.414213562373095e+200,1.4142135623730951,1.2100000000000002,0.000010000050000166668,-1.9657204716496515,0.30951960420311175,1e-17]')
        ->and(semanticsRun('return Object.is(Math.atan2(-1e-254, 1e179), -0);'))->toBe('true');
});

it('gives the global object the prototype of the reference (F10)', function () {
    expect(semanticsRun('const p = Object.getPrototypeOf(globalThis); return [p === Object.prototype, Object.getPrototypeOf(p) === Object.prototype, Object.getOwnPropertyNames(p), p.constructor === Object];'))
        ->toBe('[false,true,["constructor"],true]');
});

it('keeps the wrapper object of a primitive this in Array.prototype.concat (F11)', function () {
    expect(semanticsRun('const a = Array.prototype.concat.call(1, 2); return [JSON.stringify(a), a[0] instanceof Number, Array.prototype.concat.call("ab")[0] instanceof String, Array.prototype.join.call("abc", "-")];'))
        ->toBe('["[1,2]",true,true,"a-b-c"]');
});

it('makes JSON.parse past its depth a stack overflow: limit when not caught (F13, rules 1.5 and 7.4)', function () {
    expect(semanticsRun('try { JSON.parse("[".repeat(5000) + "]".repeat(5000)); return "parsed"; } catch (e) { return [e.name, e.message]; }'))
        ->toBe('["RangeError","Maximum call stack size exceeded"]')
        ->and(semanticsErrorType('return JSON.parse("[".repeat(5000) + "]".repeat(5000)).length;'))->toBe('limit');
});

it('lets a program define the name of a function and keeps the call working (F19)', function () {
    expect(semanticsRun('const f = tools.echo; Object.defineProperty(f, "name", { value: "secret" }); const d = Object.getOwnPropertyDescriptor(f, "name"); return [f.name, d.writable, d.enumerable, d.configurable, (await f({ a: 1 })).a];'))
        ->toBe('["secret",false,false,true,1]');
});

it('makes tools read-only and gives node descriptors (rule 4.1, F05)', function () {
    expect(semanticsRun('const d = Object.getOwnPropertyDescriptor(globalThis, "tools"); const c = Object.getOwnPropertyDescriptor(console, "log"); return [d.writable, d.enumerable, d.configurable, c.writable, c.enumerable, c.configurable, Object.keys(globalThis), (() => { try { tools = 1; return "assigned" } catch (e) { return e.name } })()];'))
        ->toBe('[false,false,false,true,true,true,[],"TypeError"]');
});

it('sorts with the TimSort of V8, also with a comparator that is not consistent (rule 13.10)', function () {
    $source = 'let s = 7; const r = () => (s = (s * 16807) % 2147483647) / 2147483647; const a = Array.from({ length: 300 }, () => Math.floor(r() * 50)); let calls = 0; const b = a.slice().sort((x, y) => { calls++; return r() < 0.5 ? -1 : 1 }); const c = a.toSorted((x, y) => { calls++; return x % 7 - y % 7 }); return [calls, b.slice(0, 20), c.slice(0, 20)];';

    expect(semanticsRun($source))->toBe('[3721,[9,49,14,47,38,27,4,28,8,1,30,26,48,24,18,43,44,21,10,19],[0,14,35,28,7,14,21,14,28,21,14,21,35,7,49,7,0,0,0,28]]');
});

it('serializes the result before the run ends: toJSON logs are kept, a tool call is not sent (rule 6.3)', function () {
    $result = runnerAt('2024-03-15T12:00:00Z')->run('return { toJSON() { console.log("in toJSON"); tools.echo({ x: 1 }); return { v: 1 } } };', $bridge = new CodeMode\Testing\FakeBridge(['echo' => fn (array $a) => $a]));

    expect($result->json)->toBe('{"v":1}')
        ->and($result->logs)->toBe(['in toJSON'])
        ->and($result->toolCalls)->toBe(0)
        ->and($bridge->calls)->toBe([]);
});

it('refuses case-insensitive matching on a character whose case class differs in PCRE (F02)', function (string $source) {
    expect(semanticsErrorType("try { return {$source}; } catch { return 'caught'; }"))->toBe('unsupported');
})->with([
    'the Ohm sign in the subject' => ["/ω/i.test('\\u2126')"],
    'the Ohm sign in the pattern' => ["/\\u2126/i.test('ω')"],
    'a class range over the Angstrom sign' => ["/[\\u2100-\\u2200]/i.test('å')"],
    'capital sharp s' => ["/ß/i.test('\\u1E9E')"],
    'a u-mode pair of newer Unicode' => ["/\\u0390/iu.test('\\u1FD3')"],
    'one class holds å, the next the Angstrom sign' => ["/[\\u0031-\\u0264][\\u03c2-\\ufb06]/i.test('ßå')"],
    'a backreference over k and the Kelvin sign' => ["/(.)\\1/i.test('k\\u212A')"],
    '\\W with iu and the long s' => ["/\\W/iu.test('ſ')"],
]);

it('refuses a class range over the surrogates without u on a subject above U+FFFF', function () {
    // node matches half of the pair: ["\udd70Σ"]. This runtime cannot give that string.
    expect(semanticsErrorType("return /[\\u03d1-\\ufb05][\\u0398-\\u03b8]/.exec('ϑÅ\\u{10D70}Σ');"))->toBe('unsupported');
});

it('still matches Greek, German and ASCII text case-insensitively as node does', function () {
    // node: [true,true,true,true,true,true,true].
    expect(semanticsRun("return [/σ/i.test('ς'), /straße/i.test('STRAßE'), /[a-z]+/i.test('Ärger'), /θ/i.test('ϑ'), /k/i.test('K'), /s/iu.test('S'), /[α-ω]+/i.test('ΑΒΓ')];"))
        ->toBe('[true,true,true,true,true,true,true]');
});

it('names the cap of this runtime when a regular expression backtracks too much (F15, rule 8.8)', function () {
    expect(semanticsRun('return /(a+)+$/.test("a".repeat(40) + "b");'))
        ->toBe('limit: Engine limit exceeded: the regular expression /(a+)+$/ passed the backtracking cap of this runtime (1000000 steps).');
});

it('treats a missing global as the non-configurable accessor of the reference in defineProperty', function () {
    // node: ["TypeError","ok","ok","TypeError","ok","TypeError","TypeError","TypeError"].
    expect(semanticsRun('const r = []; for (const d of [{ value: 1 }, {}, { enumerable: false }, { enumerable: true }, { configurable: false }, { configurable: true }, { get() { return 1 } }, { writable: false }]) { try { Object.defineProperty(globalThis, "fetch", d); r.push("ok") } catch (e) { r.push(e.name) } } return r;'))
        ->toBe('["TypeError","ok","ok","TypeError","ok","TypeError","TypeError","TypeError"]');
});

it('writes the shortest digits of a number, also at a power of 2 (found in this step)', function () {
    // At a power of 2 the nearest 16 digits do not read back; the next digits up do, and V8 writes those.
    expect(semanticsRun('return [String(2 ** -24), String(7.120236347223045e-307)];'))->toBe('["5.960464477539063e-8","7.120236347223045e-307"]');
});

it('gives the pow() value of V8 for an integer power past 2^53 (found in this step)', function () {
    expect(semanticsRun('return [(-17) ** 22, 13 ** 29, 17 ** 13, Math.pow(9, 17), 2 ** 53, 3 ** 30];'))
        ->toBe('[1.1745628765211484e+27,2.0153812643461114e+32,9904578032905938,16677181699666570,9007199254740992,205891132094649]');
});
