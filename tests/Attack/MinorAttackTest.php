<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Findings F1 to F4 in ATTACKS.md of this package (low severity).

// F1 (low): ToolGateway checks the JavaScript value, then converts it with
// toJSON. A toJSON that returns an array or a string makes the bridge get
// a list, or silently an empty argument array, where SPEC says one object.
it('F1: the bridge never gets arguments that are not one object', function (string $source) {
    $probe = Probe::run($source);
    $why = Probe::describe($probe);

    expect($probe['done'])->toBeTrue($why)
        ->and($probe['runs'][0]['calls'])->toBe([], $why);
})->with([
    'toJSON returns an array' => ['try { await tools.types({ toJSON() { return [1, 2, 3]; } }); } catch (e) {} return 1;'],
    'toJSON returns a string' => ['try { await tools.types({ toJSON() { return "text"; } }); } catch (e) {} return 1;'],
]);

// F2 (low): a RegExp made at run time with syntax that is valid in
// JavaScript but not translated (\Z, the y and d flags, \p without u)
// ends the run with an uncatchable unsupported error. A program that
// builds patterns from tool data cannot recover; JavaScript would either
// compile it or throw a catchable SyntaxError.
it('F2: a run-time RegExp that cannot be translated throws a catchable error', function (string $pattern, string $flags) {
    $source = "try { new RegExp('{$pattern}', '{$flags}'); return 'compiled'; } catch (e) { return 'caught ' + e.name; }";
    $probe = Probe::run($source);
    $why = Probe::describe($probe);

    expect($probe['runs'][0]['ok'] ?? null)->toBeTrue($why);
})->with([
    'identity escape \\Z' => ['\\\\Z', ''],
    'sticky flag' => ['x', 'y'],
    'indices flag' => ['x', 'd'],
    '\\p without u' => ['\\\\p{L}', ''],
]);

// F3 (low): a linear pattern on a 32 KB string fails with "needed too much
// backtracking" (a limit error) under pcre.jit = 1; node matches it. The
// message also shows the PCRE translation, not the program's pattern.
it('F3: a simple pattern on a 32 KB string matches', function () {
    $probe = Probe::run("let s = 'ab'; for (let i = 0; i < 14; i++) s = s + s; return /^(a|b)*$/.test(s);", jit: true);
    $why = Probe::describe($probe);

    expect($probe['runs'][0]['ok'] ?? null)->toBeTrue($why)
        ->and($probe['runs'][0]['json'] ?? null)->toBe('true', $why);
});

// F4 (low): a syntax error inside a form-2 program is reported at the
// word async on line 1, column 1, not where the error is.
it('F4: a syntax error in a form-2 program points at the error', function () {
    $probe = Probe::run('async () => { return 1 +; }');
    $why = Probe::describe($probe);

    expect($probe['runs'][0]['type'])->toBe('syntax', $why)
        ->and(str_contains((string) $probe['runs'][0]['message'], 'Unexpected: async'))->toBeFalse($why);
});
