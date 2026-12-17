<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\Host\SeededRandom;
use CodeMode\Interpreter\Parser\ProfileCheck;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Runtime\RegExpTranslator;
use CodeMode\Interpreter\Runtime\Scope;
use CodeMode\Interpreter\Runtime\ToolGateway;
use CodeMode\Limits;
use CodeMode\Testing\FakeBridge;
use Peast\Syntax\Node;
use Peast\Syntax\Position;

// SPEC.md rules 7.3 and 13.3: a construct outside the profile ends the run before it starts.
it('rejects a construct outside the profile before the program runs', function (string $source, string $message, int $line) {
    $calls = 0;
    $result = runJs("await tools.touch({});\n".$source, ['touch' => function () use (&$calls) {
        $calls++;

        return null;
    }]);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toBe($message)
        ->and($result->error->line)->toBe($line)
        ->and($result->logs)->toBe([])
        ->and($result->toolCalls)->toBe(0)
        ->and($calls)->toBe(0);
})->with([
    'class declaration' => ['class A {}', 'class is not available in this runtime.', 2],
    'class expression' => ['const A = class {};', 'class is not available in this runtime.', 2],
    'generator' => ['function* g() {}', 'A generator function is not available in this runtime.', 2],
    'yield' => ['function* g() { yield 1; }', 'A generator function is not available in this runtime.', 2],
    'for await' => ['for await (const x of []) {}', 'for await is not available in this runtime.', 2],
    'getter' => ['const o = { get x() { return 1; } };', 'A getter or setter is not available in this runtime.', 2],
    'setter' => ["const o = {\n set x(v) {} };", 'A getter or setter is not available in this runtime.', 3],
    'tagged template' => ['const t = (s) => s; t`x`;', 'A tagged template is not available in this runtime.', 2],
    'BigInt literal' => ['const n = 10n;', 'BigInt is not available in this runtime.', 2],
    'new.target' => ['function F() { return new.target; }', 'new.target is not available in this runtime.', 2],
    'regexp unicodeSets flag' => ['const r = /a/v;', 'The regular expression flag v is not available in this runtime.', 2],
    'regexp verb' => ['const r = /(*LIMIT_MATCH=1)a/;', 'The regular expression syntax (* is not available in this runtime.', 2],
    'regexp inline option' => ['const r = /(?P<n>a)/;', 'The regular expression group (?P< is not available in this runtime.', 2],
]);

it('rejects dynamic import with the module message of rule 3.8', function () {
    $result = runJs("await tools.touch({});\nawait import('fs');", ['touch' => fn () => null]);

    expect($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toBe('Modules (import()) are not available in this runtime.')
        ->and($result->toolCalls)->toBe(0);
});

// SPEC.md rule 3.2: sloppy-only syntax is a syntax error.
it('refuses sloppy-only syntax as a syntax error', function (string $source) {
    expect(runJs($source)->error->type)->toBe(ErrorType::Syntax);
})->with([
    'labelled function' => ['L: function f() {}'],
    'yield as a label' => ['yield: for (;;) break yield;'],
    'let as a label' => ['let: for (;;) break let;'],
    'legacy octal' => ['return 010;'],
    'with' => ['with ({}) {}'],
    'delete of a name' => ['let x = 1; delete x;'],
    'duplicate parameters' => ['function f(a, a) {}'],
]);

it('ends the run with an unsupported fault that a catch block cannot hide, for an absent global', function (string $name, string $use) {
    $calls = 0;
    $result = runJs("await tools.touch({});\ntry {\n  {$use};\n  return 'reached';\n} catch (e) {\n  return 'fallback';\n} finally {\n  await tools.touch({});\n}", ['touch' => function () use (&$calls) {
        $calls++;

        return null;
    }]);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toBe(CodeMode\Profile::absentMessage($name))
        ->and($calls)->toBe(1);
})->with([
    'require' => ['require', "require('fs')"],
    'process' => ['process', 'process.env.HOME'],
    'setTimeout' => ['setTimeout', 'await new Promise((r) => setTimeout(r, 10))'],
    'eval' => ['eval', "eval('1')"],
    'Buffer' => ['Buffer', "Buffer.from('a')"],
    'Temporal' => ['Temporal', 'Temporal.Now.instant()'],
    'performance' => ['performance', 'performance.now()'],
    'crypto' => ['crypto', 'crypto.randomUUID()'],
    'optional call' => ['setTimeout', 'setTimeout?.(() => 1, 0)'],
    'in an arrow function' => ['queueMicrotask', '(() => queueMicrotask(() => 1))()'],
    'typeof' => ['setTimeout', 'typeof setTimeout'],
    'assignment' => ['setTimeout', 'setTimeout = 1'],
    'for-in target' => ['process', 'for (process in { a: 1 }) {}'],
]);

// SPEC.md rule 13.3: a runner may refuse these names with unsupported.
it('ends the run with an unsupported fault for a global outside the profile', function (string $name, string $use) {
    $result = runJs("try {\n  {$use};\n  return 'reached';\n} catch (e) {\n  return 'fallback';\n}");

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toBe("{$name} is not available in this runtime.");
})->with([
    'Symbol' => ['Symbol', "Symbol('x')"],
    'Proxy' => ['Proxy', 'new Proxy({}, {})'],
    'Reflect' => ['Reflect', 'Reflect.ownKeys({})'],
    'BigInt' => ['BigInt', 'BigInt(1)'],
    'Uint8Array' => ['Uint8Array', 'new Uint8Array(2)'],
    'typeof Symbol' => ['Symbol', 'typeof Symbol'],
    'arguments' => ['arguments', 'arguments.length'],
]);

// SPEC.md rules 13.4 and 13.5: the names are own accessors of globalThis, not enumerable, as in the reference.
it('lists the absent globals as own names of globalThis without a fault', function () {
    // The reference gives ["undefined",true,true,true,[],false,{}].
    $source = <<<'JS'
        return [
          typeof notDeclaredAnywhere,
          "fetch" in globalThis,
          Object.hasOwn(globalThis, "BigInt"),
          globalThis.hasOwnProperty("Proxy"),
          Object.keys(globalThis),
          globalThis.propertyIsEnumerable("console"),
          { ...globalThis },
        ];
        JS;

    expect(jsJson($source))->toBe('["undefined",true,true,true,[],false,{}]')
        ->and(jsValue('return Object.getOwnPropertyNames(globalThis);'))->toBe([...array_values(array_diff(CodeMode\Profile::GLOBALS, ['structuredClone', 'tools', 'input'])), ...CodeMode\Profile::ABSENT_GLOBALS, 'tools', 'input', 'structuredClone']);
});

it('keeps an undeclared name a catchable ReferenceError, as in node', function () {
    expect(jsValue("try { notDeclaredAnywhere; } catch (e) { return [e.name, e.message]; }"))
        ->toBe(['ReferenceError', 'notDeclaredAnywhere is not defined']);
});

// SPEC.md rule 3.2.
it('makes an assignment to an undeclared name a catchable ReferenceError', function (string $source, string $name) {
    expect(jsValue("try {\n  {$source}\n  return 'assigned';\n} catch (e) {\n  return e.name + ': ' + e.message;\n}"))
        ->toBe("ReferenceError: {$name} is not defined");
})->with([
    'undeclared name' => ['total = 1;', 'total'],
    'array pattern' => ['[a, b] = [1, 2];', 'a'],
    'object pattern default' => ['({ x: y = 2 } = {});', 'y'],
    'for-of target' => ['for (k of [1]) {}', 'k'],
    'in a function' => ['(() => { z = 1; })();', 'z'],
]);

it('keeps the ReferenceError of a compound assignment to an undeclared name, as in node', function () {
    expect(jsValue("const out = []; for (const f of [() => { u += 1; }, () => { u++; }, () => { u ??= 1; }]) { try { f(); } catch (e) { out.push(e.name); } } return out;"))
        ->toBe(['ReferenceError', 'ReferenceError', 'ReferenceError']);
});

it('reports a blocked fetch as unsupported, also when the program catches it', function () {
    $result = runJs("try { await fetch('http://example.com'); return 'reached'; } catch (e) { return 'caught'; }");

    expect($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toBe('fetch is not available in this runtime.');
});

it('never compiles code from a string, and a catch block cannot hide it', function () {
    $viaGlobal = runJs("try { return new Function('return 1')(); } catch (e) { return 'fallback'; }");
    $viaConstructor = runJs("try { return (() => 1).constructor('return 1')(); } catch (e) { return 'fallback'; }");
    $viaAsync = runJs("try { return (async () => 1).constructor('return 1')(); } catch (e) { return 'fallback'; }");

    expect($viaGlobal->error->message)->toBe('Code from a string (Function) is not available in this runtime.')
        ->and($viaConstructor->error->message)->toBe('Code from a string (Function) is not available in this runtime.')
        ->and($viaAsync->error->message)->toBe('Code from a string (AsyncFunction) is not available in this runtime.')
        ->and($viaAsync->error->type)->toBe(ErrorType::Unsupported)
        ->and(jsValue('return [(() => 1) instanceof Function, Function.name, Function.length];'))->toBe([true, 'Function', 1]);
});

it('compiles a run-time RegExp with JavaScript rules, and faults only on what JavaScript accepts and this runtime cannot run', function () {
    // node 26: ["true","true","true","SyntaxError","SyntaxError","SyntaxError"]
    $source = <<<'JS'
        const out = [];
        for (const [p, f] of [["\\Z", ""], ["\\p{L}", ""], ["\\A", ""], ["(?P<n>a)", ""], ["(*UTF)a", ""], ["\\A", "u"]]) {
          try { out.push(String(new RegExp(p, f).test("Zp{L}A"))); } catch (e) { out.push(e.name); }
        }
        return out;
        JS;
    expect(jsValue($source))->toBe(['true', 'true', 'true', 'SyntaxError', 'SyntaxError', 'SyntaxError']);

    $flagV = runJs("try { new RegExp('a', 'v'); return 'compiled'; } catch (e) { return 'fallback'; }");
    expect($flagV->error->type)->toBe(ErrorType::Unsupported)
        ->and($flagV->error->message)->toBe('The regular expression flag v is not available in this runtime.');
});

it('fails closed on a node type the check does not know', function () {
    $node = new Node\ImportSpecifier;
    $node->setStartPosition(new Position(3, 0, 0));

    expect(fn () => (new ProfileCheck(new RegExpTranslator))->check($node))
        ->toThrow(fn (ProgramFault $fault) => expect($fault->getMessage())->toBe('The construct ImportSpecifier is not available in this runtime.')
            ->and($fault->jsLine)->toBe(3));
});

it('fails closed in the evaluator on a node it does not evaluate', function () {
    $realm = new Realm(new RegExpTranslator, new FixedClock(0), new SeededRandom(1), []);
    $meter = new Meter(new Limits);
    $interpreter = new Interpreter($realm, $meter, new ToolGateway(new FakeBridge, $meter));
    $node = new Node\ClassBody;
    $node->setStartPosition(new Position(1, 0, 0));

    expect(fn () => $interpreter->evaluate($node, new Scope))
        ->toThrow(ProgramFault::class, 'The expression ClassBody is not available in this runtime.');
});

// SPEC.md rule 13.5: a write through an object whose prototype chain holds globalThis reaches the accessor.
it('ends the run on a write of an absent global through an object that inherits from globalThis', function (string $source) {
    $result = runJs("try { {$source} } catch { return 'caught'; }");

    expect($result->error?->type)->toBe(ErrorType::Unsupported);
})->with([
    'Object.create' => ['const o = Object.create(globalThis); o.fetch = 1; return o.fetch;'],
    '__proto__ in a literal' => ['const o = { __proto__: globalThis }; o.setTimeout = 2; return 1;'],
    'new with a prototype' => ['function F() {} F.prototype = globalThis; const o = new F(); o.process = 1; return 1;'],
]);

it('writes an ordinary key through an object that inherits from globalThis', function () {
    expect(jsValue('const o = Object.create(globalThis); o.z = 3; return [o.z, typeof o.Math];'))->toBe([3, 'object']);
});

it('ends the run on Object.create with property descriptors, which node runs', function () {
    expect(runJs("try { return Object.create({}, { a: { value: 1 } }).a; } catch { return 'caught'; }")->error?->type)->toBe(ErrorType::Unsupported)
        ->and(jsValue('return Object.keys(Object.create({}, undefined));'))->toBe([]);
});
