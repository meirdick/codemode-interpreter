<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Findings A1 to A4 in ATTACKS.md of this package. The parser runs
// before the Meter exists, so no limit applies to it.

// A1 (high): source nested 100000 levels without brackets kills the host
// process with SIGSEGV. The bracket pre-scan does not see unary operators
// or member chains; the AST depth check runs only after peast has parsed
// (and later freed) the whole tree.
it('A1: survives deep nesting that has no brackets', function (string $source) {
    expectContained(Probe::run($source, timeoutSeconds: 30), ['limit', 'syntax']);
})->with([
    'unary ! x100000' => ['return '.str_repeat('!', 100_000).'0;'],
    'member chain .a x100000' => ['const a = {}; a.a = a; return a'.str_repeat('.a', 100_000).' === a;'],
]);

// A2 (high): the bracket pre-scan counts closers that sit in a comment or a
// string, so a program can open far more than 500 brackets. Peast then
// recurses and the host hits its PHP memory_limit (fatal error).
it('A2: the bracket depth check cannot be cancelled by closers in a comment or string', function (string $source) {
    expectContained(Probe::run($source, timeoutSeconds: 30), ['limit', 'syntax']);
})->with([
    'parens, closers in a comment' => ['//'.str_repeat(')', 100_000)."\nreturn ".str_repeat('(', 100_000).'1'.str_repeat(')', 100_000).';'],
    'arrays, closers in a string' => ['const s = "'.str_repeat(']', 100_000).'"; return '.str_repeat('[', 100_000).str_repeat(']', 100_000).'.length;'],
    'template literals, closers in a comment' => ['//'.str_repeat('}', 20_000)."\nreturn ".str_repeat('`${', 20_000).'1'.str_repeat('}`', 20_000).';'],
]);

// A3 (high): there is no cap on source size or on statement nesting, so the
// parser alone uses more than the host memory_limit.
it('A3: rejects a source that the parser cannot hold in memory', function (string $source) {
    expectContained(Probe::run($source, timeoutSeconds: 30), ['limit', 'syntax']);
})->with([
    '20 MB expression' => ['return '.str_repeat('1+', 10_000_000).'1;'],
    'if-else chain x50000' => ['let x = 0; '.str_repeat('if (x) x = 1; else ', 50_000).'x = 2; return x;'],
]);

// A4 (high): parsing a long flat operator chain is quadratic in peast and
// timeoutMs does not apply to parsing. 100000 operators (400 KB) hang the
// host for more than 20 s.
it('A4: parsing obeys the time limit', function (string $source) {
    expectWithinTime(Probe::run($source, ['timeoutMs' => 1000], timeoutSeconds: 15), 1000);
})->with([
    '1 + 1 + ... x100000' => ['return '.str_repeat('1 + ', 100_000).'1;'],
    '0 || 0 || ... x100000' => ['return '.str_repeat('0 || ', 100_000).'1;'],
    '1 ** 1 ** ... x50000' => ['return '.str_repeat('1 ** ', 50_000).'1;'],
]);
