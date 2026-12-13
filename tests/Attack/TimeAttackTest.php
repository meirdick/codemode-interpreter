<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Findings C1 and C2 in ATTACKS.md of this package. The Meter checks the
// wall time every 1024 steps. A built-in call is one step, whatever it costs.

// C1 (high): string built-ins cost O(length) per call. A loop of about 6
// steps per call reaches the next time check only after ~170 calls.
// parseInt(s, 16) on 32 MB ran 88 s with timeoutMs = 1000.
//
// Load-sensitive: the margin is wall time, and one step on a string of 8 to
// 32 MB is slow when other processes share the CPU (3001 ms under the load of
// the version matrix, 2026-12-13). A margin of 4 s still fails the fault,
// which ran 88 s.
it('C1: obeys the time limit when each step is a costly string built-in', function (string $prefix, string $loop) {
    expectWithinTime(Probe::run($prefix.' '.$loop, ['timeoutMs' => 1000], timeoutSeconds: 20), 1000, marginMs: 4000);
})->with([
    'parseInt(s, 16) on 8 MB' => [attackDoubled('f', 23), 'for (;;) parseInt(s, 16);'],
    'encodeURIComponent on 4 MB' => [attackDoubled('é', 21), 'for (;;) encodeURIComponent(s);'],
    'Number(s) on 32 MB' => [attackDoubled('1', 25), 'for (;;) Number(s);'],
    'decodeURI on 24 MB' => [attackDoubled('%41', 23), 'for (;;) decodeURI(s);'],
    'toLowerCase on 16 MB' => [attackDoubled('X', 24), 'for (;;) s.toLowerCase();'],
    'normalize on 8 MB' => [attackDoubled('é', 22), 'for (;;) s.normalize("NFD");'],
    'localeCompare on 8 MB' => [attackDoubled('x', 23), 'const t = s + "y"; for (;;) s.localeCompare(t);'],
]);

// C3 (high, found by the verify tests): one call of a built-in
// that scans its input in a PHP loop, or in one ICU or PHP call, did not
// read the clock inside. Date.parse of 16 MB ran 4.9 s with timeoutMs =
// 1000 and the run ended ok; RegExp.escape built one PHP string per
// character. localeCompare takes the ICU path when the child PHP has intl
// (also with -n when intl is built in); tests/Verify/NewBuiltinLimitsTest
// covers the ASCII path.
it('C3: obeys the time limit inside one call over a long string', function (string $source) {
    $probe = Probe::run($source, ['timeoutMs' => 200], timeoutSeconds: 20);

    // A call that ends in time may give its answer; one that does not must stop at the limit.
    // A date text outside SPEC.md rule 13.7 ends the run with unsupported before the parser reads it.
    $outcome = ($probe['runs'][0]['ok'] ?? false) ? 'ok' : ($probe['runs'][0]['type'] ?? null);
    expect(in_array($outcome, str_contains($source, 'Date') ? ['ok', 'limit', 'unsupported'] : ['ok', 'limit'], true))->toBeTrue(Probe::describe($probe));
    expectWithinTime($probe, 200, 400);
})->with([
    'Date.parse of 8 MB of spaces' => ["let sp = ' '; for (let i = 0; i < 23; i++) sp = sp + sp; return Date.parse('Dec 1 2026' + sp + '10:00');"],
    'Date.parse of an ISO text with 8 MB of digits' => [attackDoubled('1', 23).' return Date.parse("2026-12-01T10:00:00." + s + "Z");'],
    'Date.parse of a toString text with 8 MB in the zone name' => [attackDoubled('a', 23).' return Date.parse("Tue Dec 01 2026 10:00:00 GMT+0000 (" + s + ")");'],
    'new Date of 8 MB of letters' => [attackDoubled('a', 23).' return new Date("1 " + s).getTime();'],
    'Date.parse of 8 MB in parentheses' => [attackDoubled('a', 23).' return Date.parse("(" + s);'],
    'localeCompare on 8 MB' => [attackDoubled('a', 23).' return s.localeCompare(s.slice(0, -1) + "b");'],
    'RegExp.escape of 8 MB' => [attackDoubled('a', 23).' return RegExp.escape(s).length;'],
    'parseInt(s, 36) of 8 MB' => [attackDoubled('a', 23).' return parseInt(s, 36);'],
    'new RegExp of 8 MB' => [attackDoubled('a', 23).' return new RegExp(s).source.length;'],
    'decodeURIComponent of 8 MB' => [attackDoubled('%41', 21).' return decodeURIComponent(s).length;'],
]);

// C2 (high): property keys that are multiples of 2^20 all fall in one PHP
// hash bucket, so building an object from them is O(n^2) inside one
// built-in call. Object.fromEntries of 131072 such keys runs 11.7 s with
// timeoutMs = 1000 and the run still ends ok.
it('C2: obeys the time limit when keys collide in the PHP hash table', function () {
    $source = 'const e = Array.from({length: 131072}, (_, i) => [i * 1048576, 0]); Object.fromEntries(e); return 1;';

    expectWithinTime(Probe::run($source, ['timeoutMs' => 1000], timeoutSeconds: 30), 1000);
});

// C4 (high, attack of 2026-12-13): one regexp call does work that no PCRE
// limit counts. PCRE tries each start position in one call; the scan of a
// greedy quantifier and the work of a lookahead or a backreference are not
// backtracking, and the match limit starts again at each start position.
// /(?=(a*))\1[bc]/ on 300000 characters ran 27 to 35 s with timeoutMs =
// 10000, and the run ended ok. Pcre::search now tries a window of start
// positions in each call and reads the clock between calls; a pattern that
// reads the subject again at one start position gets a lower match limit.
// With JIT, PCRE skips the start positions inside the run of a leading greedy
// quantifier, so /a*[bc]/ ended ok in 0.1 ms; a window has no such skip. The
// run may end ok or with limit, but not after the time limit.
it('C4: obeys the time limit inside one regexp call on a long subject', function (string $source, bool $jit) {
    $probe = Probe::run($source, ['timeoutMs' => 1000], timeoutSeconds: 60, jit: $jit);

    $outcome = ($probe['runs'][0]['ok'] ?? false) ? 'ok' : ($probe['runs'][0]['type'] ?? null);
    expect(in_array($outcome, ['ok', 'limit'], true))->toBeTrue(Probe::describe($probe));
    expectWithinTime($probe, 1000);
})->with([
    'lookahead and backreference' => "return /(?=(a*))\\1[bc]/.test('a'.repeat(300000));",
    'lookahead and backreference in replace' => "return 'a'.repeat(400000).replace(/(?=(a*))\\1[bc]/, 'x').length;",
    'greedy scan at each start' => "return /a*[bc]/.test('a'.repeat(300000));",
    'backtracking at each start' => "return /(x+x+)+[yz]/.test(('x'.repeat(19) + 'w').repeat(4000));",
    'lookahead in a repeated group' => "return /(?:(?=a*)a)*[bc]/.test('a'.repeat(1000000));",
])->with([
    'JIT' => true,
    'no JIT' => false,
]);
