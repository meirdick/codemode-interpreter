<?php

declare(strict_types=1);

use CodeMode\ErrorType;

it('runs source form 1: the body of an async function', function () {
    expect(jsValue("const a = await 1;\nreturn a + 1;"))->toBe(2);
});

it('runs source form 2: one async function', function (string $source) {
    expect(jsValue($source))->toBe(3);
})->with([
    'arrow' => ['async () => { return 1 + 2; }'],
    'arrow with semicolon' => ["async () => {\n  return 1 + 2;\n};\n"],
    'concise arrow' => ['async () => 3'],
    'function expression' => ['async function () { return 3; }'],
    'in parentheses' => ['(async () => 3)'],
    'after a comment' => ["// the program\n/* block */ async () => 3"],
    'comments and parentheses' => ['/*a*/ ( async () => 3 ) /*d*/ ; // e'],
]);

// SPEC.md rules 3.4 and 3.5.
it('treats a named async function, a function with parameters and double parentheses as form 1', function (string $source) {
    $result = runJs($source);

    expect($result->ok)->toBeTrue()
        ->and($result->noValue)->toBeTrue();
})->with([
    'named function' => ['async function main() { return 3; }'],
    'parameter' => ['async (x) => { return 1 }'],
    'double parentheses' => ['((async () => 1))'],
]);

it('treats a source that only starts like form 2 as form 1', function () {
    expect(jsValue('async function helper() { return 2; } return await helper() + 1;'))->toBe(3);
});

it('reports a syntax error with its line and column', function () {
    $result = runJs("const a = 1;\nconst = ;");

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Syntax)
        ->and($result->error->line)->toBe(2)
        ->and($result->error->message)->toStartWith('SyntaxError: ')
        ->and($result->error->message)->not->toContain('line');
});

it('reports a program that ends too early', function () {
    $result = runJs('if (true) {');

    // SPEC.md rule 3.7: an error at the end of the input is at the end of the last line.
    expect($result->error->type)->toBe(ErrorType::Syntax)
        ->and($result->error->line)->toBe(1)
        ->and($result->error->column)->toBe(12);
});

// Trial fault Q5: a missing } gave "Unexpected: )", a token of the form 1
// wrapper. Errors now come from the source alone: no token of the wrapper, and
// an error at the end of the input is at the end of the last line (rule 3.7).
it('reports a source that ends too early as the end of the input', function (string $source, int $line, int $column) {
    $result = runJs($source);

    expect($result->error->type)->toBe(ErrorType::Syntax)
        ->and($result->error->message)->toBe('SyntaxError: Unexpected end of input')
        ->and([$result->error->line, $result->error->column])->toBe([$line, $column]);
})->with([
    'missing }' => ['if (true) { return 1;', 1, 22],
    'missing } on line 3' => ["const x = 1;\nif (x) {\n  return 2;", 3, 12],
    'missing } before a last new line' => ["const x = 1;\nif (x) {\n  return 2;\n", 4, 1],
    'missing } of a loop' => ['for (const x of [1]) {', 1, 23],
    'missing } of an object' => ['const o = {a: 1', 1, 16],
    'unclosed call' => ['return f(1, 2', 1, 14],
    'unclosed array' => ['return [1, 2', 1, 13],
    'unclosed parentheses' => ['return (1 + 2', 1, 14],
    'unfinished expression' => ['return 1 +', 1, 11],
    'missing } of form 2' => ['async () => { return 1;', 1, 24],
    'unclosed call of form 2' => ['(async () => { return 1; })(', 1, 29],
]);

it('reports a stray closing token where it is in the source', function (string $source, string $message, int $line, int $column) {
    $result = runJs($source);

    expect($result->error->type)->toBe(ErrorType::Syntax)
        ->and($result->error->message)->toBe($message)
        ->and([$result->error->line, $result->error->column])->toBe([$line, $column]);
})->with([
    'stray } at the end' => ['return 1; }', "SyntaxError: Unexpected token '}'", 1, 11],
    'stray ) at the end' => ['return 1; )', "SyntaxError: Unexpected token ')'", 1, 11],
    'stray ] at the end' => ['return 1; ]', "SyntaxError: Unexpected token ']'", 1, 11],
    'stray }) at the end' => ['return 1; })', "SyntaxError: Unexpected token '}'", 1, 11],
    'stray } before more code' => ["return 1;\n}\nfoo();", "SyntaxError: Unexpected token '}'", 2, 1],
    'closes the wrapper' => ['}); globalThis.escaped = true; (async function () {', "SyntaxError: Unexpected token '}'", 1, 1],
]);

it('reports an unclosed string, template or comment inside the source', function (string $source, string $message) {
    $result = runJs($source);

    expect($result->error->type)->toBe(ErrorType::Syntax)
        ->and($result->error->message)->toBe($message)
        ->and($result->error->line)->toBe(1)
        ->and($result->error->column)->toBeGreaterThanOrEqual(1)
        ->and($result->error->column)->toBeLessThanOrEqual(mb_strlen($source) + 1);
})->with([
    'double quote' => ['return "abc', 'SyntaxError: Unterminated string'],
    'single quote' => ["return 'abc", 'SyntaxError: Unterminated string'],
    'template' => ['return `abc', 'SyntaxError: Unterminated template'],
    'template with a substitution' => ['return `a${1', 'SyntaxError: Unterminated template'],
    'comment' => ['/* comment', 'SyntaxError: Unterminated comment'],
]);

// Check finding F6: the error was one line later, or one column after the
// quote. V8 and the process runner report the opening quote.
it('reports an unclosed string at its opening quote', function (string $source, int $line, int $column) {
    $result = runJs($source);

    expect($result->error->message)->toBe('SyntaxError: Unterminated string')
        ->and([$result->error->line, $result->error->column])->toBe([$line, $column]);
})->with([
    'last line' => ['return "abc', 1, 8],
    'first of two lines' => ["const a = \"x;\nreturn a;", 1, 11],
    'middle line' => ["const a = 1;\nreturn 'abc;\nconst b = 2;", 2, 8],
    'after a comment' => ["const a = /* c */ \"x;\nreturn a;", 1, 19],
    'other quote inside' => ["const a = \"it's;\nreturn a;", 1, 11],
    'after a string' => ["const a = 'b' + \"x;\nreturn a;", 1, 17],
    'line continuation' => ["const a = \"x\\\ny;\nreturn a;", 1, 11],
    'after a multi-byte character' => ["const é = \"x;\nreturn é;", 1, 11],
]);

it('refuses a source that closes the wrapper function', function () {
    $result = runJs('}); globalThis.escaped = true; (async function () {');

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Syntax);
});

it('keeps line numbers with non-ASCII text on line 1', function () {
    $result = runJs("const s = 'héllo wörld'; return s.length;");

    expect($result->json)->toBe('11');
});

it('refuses text that is not UTF-8', function () {
    expect(runJs("return '\xff';")->error->type)->toBe(ErrorType::Syntax);
});

it('reports import and export as unsupported', function () {
    $result = runJs("import fs from 'fs';\nreturn 1;");

    expect($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toBe('Modules (import) are not available in this runtime.');
});
