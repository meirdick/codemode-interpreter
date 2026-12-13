<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Findings B1 to B4 in ATTACKS.md of this package. The Meter checks memory
// every 1024 steps and before some allocations. These built-ins allocate
// first and count later (or never), so one step goes past the host
// memory_limit and PHP ends the whole process with a fatal error.

// B1 (high): JsArray::toList() materializes every hole of a sparse array
// before any step or memory check. a.length = 1e8 costs one step.
it('B1: does not materialize the holes of a huge sparse array', function (string $source) {
    expectContained(Probe::run($source, memoryMb: 256));
})->with([
    'spread' => ['const a = []; a.length = 1e8; return [...a].length;'],
    'shift() after a[4294967294] = 1' => ['const a = []; a[4294967294] = 1; a.shift(); return a.length;'],
    'unshift()' => ['const a = []; a.length = 3e7; a.unshift(1); return 1;'],
    'splice()' => ['const a = []; a.length = 3e7; a.splice(0, 1); return 1;'],
    'with()' => ['const a = []; a.length = 1e8; return a.with(0, 1).length;'],
    'Math.max(...a)' => ['const a = []; a.length = 3e7; return Math.max(...a);'],
    'Promise.all(a)' => ['const a = []; a.length = 3e7; await Promise.all(a); return 1;'],
    'new Set(a)' => ['const a = []; a.length = 3e7; return new Set(a).size;'],
    'Array.from(a)' => ['const a = []; a.length = 3e7; return Array.from(a).length;'],
]);

// B1, continued. values(), entries() and slice(0, 1) need no list of the
// holes at all: iterators are lazy and slice reads only its range. The run
// gives node's answer with little memory. (The first form of this test
// expected a limit fault here; a fault is not needed when nothing is built.)
it('B1: answers without building the holes when the result is small', function (string $source) {
    $probe = Probe::run($source, memoryMb: 256);
    $why = Probe::describe($probe);

    expect($probe['done'])->toBeTrue($why)
        ->and($probe['runs'][0]['ok'] ?? null)->toBeTrue($why)
        ->and($probe['runs'][0]['json'] ?? null)->toBe('1', $why)
        ->and($probe['runs'][0]['peakBytes'])->toBeLessThan(64 * 1048576, $why);
})->with([
    'values()' => ['const a = []; a.length = 1e9; a.values(); return 1;'],
    'entries()' => ['const a = new Array(4294967294); a.entries(); return 1;'],
    'slice(0, 1)' => ['const a = []; a.length = 1e8; return a.slice(0, 1).length;'],
]);

// B2 (high): a string is split into a PHP array of characters or parts
// (mb_str_split, explode) before the step count or a memory reservation.
// A 16 MB string costs 24 doubling steps; its split needs > 256 MB.
it('B2: does not split a large string into a PHP array before counting it', function (string $tail, int $doublings) {
    expectContained(Probe::run(attackDoubled('x', $doublings).' '.$tail, memoryMb: 256));
})->with([
    'split("")' => ['return s.split("").length;', 24],
    'split("x")' => ['return s.split("x").length;', 24],
    '[...s]' => ['return [...s].length;', 24],
    'Array.from(s)' => ['return Array.from(s).length;', 24],
    'new Set(s)' => ['return new Set(s).size;', 24],
    'Object.keys(s)' => ['return Object.keys(s).length;', 23],
    'Object.entries(s)' => ['return Object.entries(s).length;', 22],
    '{...s}' => ['const o = {...s}; return 1;', 22],
    'for...in over s' => ['for (const k in s) { break; } return 1;', 23],
]);

// B3 (high): built-ins that build their whole result in one PHP call and
// check memory only after it (or not at all). With the default 64 MB
// limit and a host memory_limit of 128 MB (twice the limit) the process dies.
it('B3: reserves memory before a single step builds a large result', function (string $tail, int $memoryMb) {
    expectContained(Probe::run(attackDoubled('x', 24).' '.$tail, memoryMb: $memoryMb));
})->with([
    'String.prototype.concat' => ['const t = s.concat(s, s, s, s, s, s, s, s, s, s, s, s, s, s, s); return t.length;', 256],
    'replace with a $& template' => ['const t = s.replace(/^.*$/s, "$&$&$&$&"); return t.length;', 128],
    'JSON.stringify of big strings' => ['const t = JSON.stringify([s, s, s, s]); return t.length;', 128],
    'tool arguments of big strings' => ['const r = await tools.echo({s, t: s, u: s}); return r.s.length;', 128],
    'console.log of big strings' => ['console.log(s, s, s, s, s, s, s, s); return 1;', 128],
]);

it('B3: JSON.parse reserves for what it builds, not only for the text', function () {
    // 12 MB of "[1]," is 3M arrays; the 4x text reservation is far too small.
    $source = "let s = '[1],'; for (let i = 0; i < 21; i++) s = s + s; return JSON.parse('[' + s + '[1]]').length;";

    expectContained(Probe::run($source, memoryMb: 256));
});

// B4 (medium): memory that the Meter does not see between checks. The PHP
// frames of a deep recursion inside a built-in (flat on a cyclic array)
// take the process to about 104 MB with maxMemoryBytes = 64 MB, 60 % over.
it('B4: keeps a run near its memory limit', function () {
    $probe = Probe::run('const a = [1]; a.push(a); return a.flat(Infinity).length;', memoryMb: 256);

    expectContained($probe);
    expect($probe['runs'][0]['peakBytes'])->toBeLessThan((int) (64 * 1048576 * 1.25), Probe::describe($probe));
});

// B5 (high): UTF-16 indexes on text with a character above U+FFFF. An index
// of such a text needs its code units. A PHP array of them takes 16 bytes or
// more a unit, so one charCodeAt on a 16 MB emoji string took the process
// past 200 MB with maxMemoryBytes = 64 MB. The runner keeps the UTF-16BE
// bytes (2 a unit) and reserves them with the Meter first.
it('B5: reserves the code units of a long text with characters above U+FFFF', function (string $tail) {
    $probe = Probe::run('let s = "\u{1F600}".repeat(2 ** 23); '.$tail, memoryMb: 128);

    expectContained($probe);
})->with([
    'charCodeAt' => ['return s.charCodeAt(5);'],
    'slice' => ['return s.slice(1, 4).length;'],
    'indexOf with a lone surrogate' => ['return (s + "\ud800").indexOf("x");'],
]);

it('B5: answers on a smaller text with characters above U+FFFF and stays near the limit', function () {
    $probe = Probe::run('let s = "\u{1F600}".repeat(2 ** 21); return [s.charCodeAt(5), s.slice(1, 4).length, s.length];', memoryMb: 128);

    expect($probe['runs'][0]['json'] ?? null)->toBe('[56832,3,4194304]', Probe::describe($probe))
        ->and($probe['runs'][0]['peakBytes'])->toBeLessThan(64 * 1048576, Probe::describe($probe));
});

// B11 (high, version matrix 2026-12-13): PHP checks memory_limit against the
// memory that it took from the system (memory_get_usage(true)), not against
// the memory in use. A string of 1 to 2 MB takes a full 2 MB chunk of the
// Zend allocator, so the two differ by a factor of 2. The cap of the run
// (memory in use) did not see it: at memory_limit 64M (and at 128M on PHP 8.3,
// the conformance case memory-cap) the host died with a fatal error.
it('B11: ends the run before strings of 1 to 2 MB use up memory_limit', function (string $source, int $memoryMb) {
    expectContained(Probe::run($source, memoryMb: $memoryMb));
})->with([
    'memory-cap case' => 'const parts = []; for (let i = 0; i < 512; i++) parts.push((i + "x".repeat(1024 * 1024)).toUpperCase()); return parts.length;',
    '1 MB strings' => 'const parts = []; for (let i = 0; i < 512; i++) parts.push("x".repeat(1024 * 1024 + i)); return parts.length;',
    '1.5 MB strings' => 'const parts = []; for (let i = 0; i < 512; i++) parts.push("x".repeat(1536 * 1024 + i)); return parts.length;',
])->with([
    'memory_limit 64M' => 64,
    'memory_limit 128M' => 128,
]);

// B13 (critical, attack of 2026-12-13): the key list of a large array or
// String object. Object.keys, Object.values, Object.entries, Object.assign,
// object spread and for...in made one PHP string for each index (and one
// [key, value] pair for each entry) before any reservation. A String object
// of 1 MB has 1 M keys that no count held. At memory_limit 128M the host
// died with a fatal error on PHP 8.2, 8.3 and 8.6; at 512M one run used
// 304 MB with a cap of 64 MB.
it('B13: reserves the key list of a large array or String object before it makes it', function (string $source) {
    $probe = Probe::run($source, memoryMb: 128);

    expectContained($probe);
    expect($probe['runs'][0]['peakBytes'])->toBeLessThan((int) (64 * 1048576 * 1.1), Probe::describe($probe));
})->with([
    'Object.keys of an array' => 'const a = new Array(1000000).fill(1); return Object.keys(a).length;',
    'Object.entries of an array' => 'const a = new Array(1000000).fill(1); return Object.entries(a).length;',
    'Object.values of a String object' => "return Object.values(new String('a'.repeat(1000000))).length;",
    'Object.keys of a String object' => "return Object.keys(Object('a'.repeat(2000000))).length;",
    'Object.entries of a String object' => "return Object.entries(new String('a'.repeat(1000000))).length;",
    'Object.assign of a String object' => "return Object.keys(Object.assign({}, new String('a'.repeat(1000000)))).length;",
    'spread of a String object' => "return Object.keys({ ...new String('a'.repeat(1000000)) }).length;",
    'Object.entries of a string' => "return Object.entries('a'.repeat(1000000)).length;",
    'for...in over a String object' => "const s = new String('a'.repeat(1000000)); let c = 0; for (const k in s) c++; return c;",
    'for...in over an array' => 'const a = new Array(1000000).fill(1); let c = 0; for (const k in a) c++; return c;',
    'getOwnPropertyNames of a String object' => "return Object.getOwnPropertyNames(Object('a'.repeat(2000000))).length;",
]);

// B13, continued: a key list that fits gives node's answer, and the peak stays
// below the cap (the attack measured 117 MB for this program, with limit).
it('B13: lists the keys of a large object within the cap', function () {
    $probe = Probe::run("const o = {}; for (let i = 0; i < 300000; i++) o['k' + i] = i; return Object.keys(o).length;", memoryMb: 128);
    $why = Probe::describe($probe);

    expect($probe['runs'][0]['json'] ?? null)->toBe('300000', $why)
        ->and($probe['runs'][0]['peakBytes'])->toBeLessThan(64 * 1048576, $why);
});

// B14 (critical, attack of 2026-12-13): PCRE keeps one frame for each
// backtracking level, and each frame holds all groups of the pattern. With
// 8000 groups, 10000 levels take 1.3 GB. PCRE 10.42 and later (PHP 8.3+)
// takes the frames from PHP: fatal error at memory_limit 128M and 512M. PCRE
// 10.40 (PHP 8.2) takes them from the system: 1.35 GB of resident memory
// while the Meter saw 6 MB. Each program pattern now starts with
// (*LIMIT_HEAP=n), n at most half the memory that the run has left.
it('B14: caps the PCRE frames of one match', function (string $source, bool $jit) {
    $probe = Probe::run($source, memoryMb: 128, jit: $jit);
    $why = Probe::describe($probe);

    expectContained($probe);
    expect(str_contains($probe['runs'][0]['message'] ?? '', 'memory cap of this runtime for one match'))->toBeTrue($why);
    if (($probe['runs'][0]['hwmBytes'] ?? null) !== null) {
        expect($probe['runs'][0]['hwmBytes'])->toBeLessThan(256 * 1048576, $why);
    }
})->with([
    '8000 empty groups' => "const r = new RegExp('(?:(a)|b)*c' + '()'.repeat(8000)); return r.test('a'.repeat(4000) + 'c');",
    '3000 optional groups' => "const r = new RegExp('(?:(a)|b)*c' + '(x)?'.repeat(3000)); return r.test('a'.repeat(2000) + 'c');",
])->with([
    'JIT' => true,
    'no JIT' => false,
]);
