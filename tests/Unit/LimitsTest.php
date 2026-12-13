<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Limits;

function expectLimit(string $source, string $message, ?Limits $limits = null, array $tools = [], ?InterpreterRunner $runner = null): void
{
    $result = runJs($source, $tools, $limits, $runner);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toContain($message);
}

it('stops a program at the step limit', function (string $source) {
    // max_steps is a setting of this runner (SPEC.md rule 8.1).
    expectLimit($source, 'Step limit exceeded: the run took more than 20000 steps.', runner: new InterpreterRunner(20_000));
})->with([
    'infinite loop' => ['while (true) {}'],
    'loop that catches everything' => ['while (true) { try { throw 1; } catch {} }'],
    'loop with finally' => ['for (;;) { try {} finally {} }'],
    'mutual recursion in a loop' => ['const f = (n) => n; for (let i = 0; ; i++) f(i);'],
    'native loop' => ['Array.from({ length: 1e6 }, (_, i) => i);'],
    'sort with a comparator' => ['const a = Array.from({ length: 5000 }, (_, i) => (i * 7919) % 5000); a.sort((x, y) => x - y);'],
    'string building' => ["let s = ''; for (let i = 0; i < 1e6; i++) s += 'x';"],
]);

it('counts steps inside built-in loops, not only per node', function () {
    $small = runJs('new Array(10).fill(0).map(x => x); return 1;')->stats['steps'];
    $large = runJs('new Array(10000).fill(0).map(x => x); return 1;')->stats['steps'];

    expect($large - $small)->toBeGreaterThanOrEqual(9990 * 3);
});

it('does not run finally blocks after a limit', function () {
    $result = runJs("try { while (true) {} } finally { console.log('finally'); }", runner: new InterpreterRunner(10_000));

    expect($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->logs)->toBe([]);
});

it('stops a program at the time limit', function () {
    $start = hrtime(true);
    expectLimit('while (true) { [1, 2, 3].map(x => x * 2); }', 'Time limit exceeded: the run took more than 200 ms.', new Limits(timeoutMs: 200), runner: new InterpreterRunner(PHP_INT_MAX));

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(1500);
});

it('checks the time limit after a slow tool call', function () {
    expectLimit('await tools.slow({}); return 1;', 'Time limit exceeded: the run took more than 100 ms.', new Limits(timeoutMs: 100), ['slow' => function () {
        usleep(220_000);

        return 1;
    }]);
});

// SPEC.md rules 7.4 and 8.7: past the call depth cap the program gets a RangeError; uncaught, it is limit.
it('caps call depth', function (string $source) {
    expectLimit($source, 'Engine limit exceeded: RangeError: Maximum call stack size exceeded');
})->with([
    'recursion of 100000' => ['function down(n) { return n === 0 ? 0 : 1 + down(n - 1); } return down(100000);'],
    'mutual recursion' => ['const a = (n) => b(n + 1); const b = (n) => a(n + 1); a(0);'],
    'recursion through callbacks' => ['const f = (n) => [n].map(f); f(0);'],
    'recursion through toString' => ['const o = { toString() { return `${o}`; } }; String(o);'],
    'recursion through JSON toJSON' => ['const o = { toJSON() { return JSON.stringify(o); } }; JSON.stringify(o);'],
]);

it('lets recursion below the cap finish', function () {
    expect(jsValue('function down(n) { return n === 0 ? 0 : 1 + down(n - 1); } return down(1000);'))->toBe(1000)
        ->and(jsValue('async function down(n) { if (n === 0) return 0; await null; return 1 + await down(n - 1); } return await down(500);'))->toBe(500);
});

it('lets the program catch a stack overflow', function () {
    expect(jsValue('function f() { return f(); } try { f(); } catch (e) { return [e.name, e.message]; }'))->toBe(['RangeError', 'Maximum call stack size exceeded']);
});

it('caps expression nesting', function (string $source) {
    $result = runJs($source);

    expect($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toContain('nest');
})->with([
    '5000 parentheses' => ['return '.str_repeat('(', 5000).'1'.str_repeat(')', 5000).';'],
    '5000 nested arrays' => ['return '.str_repeat('[', 5000).str_repeat(']', 5000).';'],
    '5000 unary operators' => ['return '.str_repeat('-', 5000).'1;'],
    '5000 additions' => ['return 1'.str_repeat(' + 1', 5000).';'],
    '5000 member reads' => ['const o = {}; return o'.str_repeat('.a', 5000).';'],
    '5000 nested blocks' => [str_repeat('{', 5000).str_repeat('}', 5000)],
]);

it('allows long but shallow programs', function () {
    expect(jsValue('const a = ['.implode(',', range(1, 5000)).']; return a.length;'))->toBe(5000)
        ->and(jsValue('return 1'.str_repeat(' + 1', 400).';'))->toBe(401);
});

it('stops memory growth before PHP runs out of memory', function (string $source) {
    expectLimit($source, 'Memory limit exceeded: a run can use at most 16777216 bytes.', new Limits(maxMemoryBytes: 16 * 1024 * 1024), runner: new InterpreterRunner(PHP_INT_MAX));
})->with([
    // 1e9 code units pass the V8 string length cap; see the test of Invalid string length below.
    'repeat 1e8' => ["'x'.repeat(1e8);"],
    'padStart 1e8' => ["'x'.padStart(1e8);"],
    'padEnd 1e8' => ["'x'.padEnd(1e8, 'ab');"],
    'string doubling' =>["let s = 'x'; while (true) s += s;"],
    'array doubling with concat' => ['let a = [1]; while (true) a = a.concat(a);'],
    'array doubling with spread' => ['let a = [1]; while (true) a = [...a, ...a];'],
    'array doubling with push' => ['const a = [1]; while (true) a.push(...a);'],
    'object growth' => ['const o = {}; for (let i = 0; ; i++) o["k" + i] = i;'],
    'map growth' => ['const m = new Map(); for (let i = 0; ; i++) m.set(i, [i]);'],
    'join of a large array' => ['new Array(1e8).join("abc");'],
    'fill of a large array' => ['new Array(1e8).fill(0);'],
    'JSON of a doubled array' => ['let a = ["x".repeat(1000)]; while (true) { a = a.concat(a); JSON.stringify(a); }'],
    'replaceAll growth' => ["let s = 'ab'; while (true) s = s.replaceAll('a', 'aa');"],
]);

// Trial fault Q4b: one string copy counted one step per character, so a 5 MB
// string ended with the step limit. Node and the process runner give the value.
it('counts a large string copy as work, not as one step per character', function (string $source, int $length) {
    $result = runJs($source, runner: new InterpreterRunner(1_000_000));

    expect($result->error?->message)->toBeNull()
        ->and($result->json)->toBe((string) $length);
})->with([
    'repeat 5 MB' => ['return "x".repeat(5 * 1024 * 1024).length;', 5_242_880],
    'padStart 5e6' => ["return 'ab'.padStart(5e6, 'x').length;", 5_000_000],
    'padEnd 5e6' => ["return 'ab'.padEnd(5e6, 'xy').length;", 5_000_000],
    'repeat in a loop' => ["let n = 0; for (let i = 0; i < 20; i++) n += 'ab'.repeat(1e6).length; return n;", 40_000_000],
]);

// Rule 7.4: past the V8 cap of 2^29 - 24 code units, V8 and the engine of the
// process runner throw a catchable RangeError. Uncaught, it is limit.
it('throws the V8 RangeError for a string past the V8 length cap', function (string $call) {
    expect(jsValue("try { {$call}; return 'made'; } catch (e) { return [e.name, e.message]; }"))->toBe(['RangeError', 'Invalid string length']);
    expectLimit("{$call};", 'Engine limit exceeded: RangeError: Invalid string length', runner: new InterpreterRunner(PHP_INT_MAX));
})->with([
    'repeat 2^29' => ["'x'.repeat(2 ** 29)"],
    'repeat 1e9' => ["'x'.repeat(1e9)"],
    'repeat of 2 code units' => ["'ab'.repeat(2 ** 28)"],
    'padStart 2^30' => ["''.padStart(2 ** 30, 'ab')"],
    'padEnd 1e9' => ["'x'.padEnd(1e9)"],
]);

it('keeps a string at the V8 length cap under the memory limit', function () {
    expectLimit("return 'x'.repeat(2 ** 29 - 24).length;", 'Memory limit exceeded: a run can use at most 67108864 bytes.', runner: new InterpreterRunner(PHP_INT_MAX));
});

// Trial fault Q4b: an array too big for the memory limit ended with the step
// limit, because the steps were counted before the memory. The process runner
// gives the memory limit for these programs.
it('reports an array too big for memory as the memory limit, not the step limit', function (string $source) {
    expectLimit($source, 'Memory limit exceeded: a run can use at most 67108864 bytes.', runner: new InterpreterRunner(1_000_000));
})->with([
    'fill' => ['return new Array(5e6).fill(0).length;'],
    'fill of 2^31' => ['return new Array(2 ** 31).fill(0).length;'],
    'Array.from of a length' => ['return Array.from({ length: 5e6 }).length;'],
    'join' => ['return new Array(5e7).join("abc").length;'],
]);

// Check finding F5: the memory estimate of a list was 64 bytes for each item,
// about three times what PHP uses, so an array of 1e6 numbers (8 MB in V8,
// about 21 MB here) got the memory limit. Node and the process runner give
// the value.
it('lets a list of 1e6 items through the memory estimate', function (string $source) {
    $result = runJs($source);

    expect($result->error?->message)->toBeNull()
        ->and($result->json)->toBe('1000000');
})->with([
    'fill' => ['return new Array(1e6).fill(0).length;'],
    'Array.from of a length' => ['return Array.from({ length: 1e6 }).length;'],
    'spread' => ['const a = new Array(1e6).fill(0); return [...a].length;'],
    'concat' => ['const a = new Array(1e6).fill(0); return a.concat([]).length;'],
    'map' => ['const a = new Array(1e6).fill(0); return a.map((x) => x).length;'],
]);

it('caps array length like JavaScript', function () {
    expect(jsValue("try { new Array(2 ** 32); } catch (e) { return e.name; }"))->toBe('RangeError');
});

it('caps the number of tool calls', function () {
    $result = runJs('for (let i = 0; i < 10; i++) await tools.ping({}); return 1;', ['ping' => fn () => 1], new Limits(maxToolCalls: 3));

    expect($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toBe('Tool call limit exceeded: a run can make at most 3 tool calls.')
        ->and($result->toolCalls)->toBe(3);
});

it('does not let a program catch a limit error', function () {
    $result = runJs('try { for (let i = 0; i < 10; i++) await tools.ping({}); } catch (e) { return "caught"; }', ['ping' => fn () => 1], new Limits(maxToolCalls: 2));

    expect($result->error->type)->toBe(ErrorType::Limit);
});

it('caps the size of the result and the logs together', function () {
    $limits = new Limits(maxOutputBytes: 1000);

    expect(runJs("return 'x'.repeat(2000);", limits: $limits)->error->type)->toBe(ErrorType::Limit)
        ->and(runJs("console.log('x'.repeat(600)); return 'y'.repeat(600);", limits: $limits)->error->type)->toBe(ErrorType::Limit)
        ->and(runJs("console.log('x'.repeat(400)); return 'y'.repeat(400);", limits: $limits)->ok)->toBeTrue();
});

it('caps catastrophic regular expression backtracking', function () {
    expectLimit("return /^(a+)+$/.test('a'.repeat(40) + 'b');", 'regular expression');
});

it('releases deep object chains without crashing', function (string $build) {
    $result = runJs("let head = null; for (let i = 0; i < 200000; i++) { {$build} } return 'built';", limits: new Limits(timeoutMs: 60_000, maxMemoryBytes: 512 * 1024 * 1024));

    expect($result->json)->toBe('"built"');
})->with([
    'linked list' => ['head = { next: head };'],
    'nested arrays' => ['head = [head];'],
    'closures' => ['const prev = head; head = () => prev;'],
    'prototype chain' => ['head = Object.create(head === null ? null : head);'],
    'maps' => ['head = new Map([[0, head]]);'],
]);

it('restores the PCRE limits of the host after a run', function () {
    $before = [ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit')];
    runJs("return /a+/.test('aaa');");

    expect([ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit')])->toBe($before);
});

it('reports steps and peak memory', function () {
    $result = runJs('let s = 0; for (let i = 0; i < 100; i++) s += i; return s;');

    expect($result->stats)->toHaveKeys(['steps', 'memoryPeakBytes'])
        ->and($result->stats['steps'])->toBeGreaterThan(500)
        ->and($result->stats['memoryPeakBytes'])->toBeGreaterThan(0);
});

// SPEC.md rule 8.6: use past the cap ends the run with limit. When PHP's memory_limit leaves less
// room than maxMemoryBytes, the runner caps the run lower, so the host process does not die.
it('keeps a run below PHP memory_limit when that is lower than maxMemoryBytes', function () {
    $before = (string) ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 48 * 1024 * 1024));
    try {
        $result = runJs("let s = 'x'; while (true) s += s;", limits: new Limits(maxMemoryBytes: 512 * 1024 * 1024));
    } finally {
        ini_set('memory_limit', $before);
    }

    expect($result->error->type)->toBe(ErrorType::Limit)
        ->and($result->error->message)->toStartWith('Memory limit exceeded: a run can use at most ');
});
