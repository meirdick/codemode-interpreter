<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Medium and low: the runner faults or gives another error where node
 * (the corpus harness, a sloppy script) gives an answer. No wrong answer,
 * but a program that works in node fails here, or its error text differs.
 */

it('refuses a labelled function declaration as strict code does (SPEC.md rule 3.2)', function (): void {
    // The reference: syntax error, "In strict mode code, functions can only be declared at top level or inside a block."
    expect(verifyRun('L: function f() { return 1; } return f();')->error?->type)->toBe(CodeMode\ErrorType::Syntax);
});

it('accepts useGrouping "false" as node does (medium)', function (): void {
    // node: a non-empty string is not "false" here; it gives "12,345.5". The runner gives an unsupported fault.
    $result = verifyRun("return (12345.5).toLocaleString('en-US', { useGrouping: 'false' });");
    expect($result->ok && $result->json === '"12,345.5"')->toBeTrue(verifyDescribe($result));
});

it('reads an upper-case English locale tag without intl as node does (medium)', function (): void {
    CodeMode\Interpreter\Builtins\Locale::$withoutIntl = true;
    try {
        $result = verifyRun("return (1234.5).toLocaleString('EN-us');");
    } finally {
        CodeMode\Interpreter\Builtins\Locale::$withoutIntl = false;
    }
    expect($result->ok && $result->json === '"1,234.5"')->toBeTrue(verifyDescribe($result));
});

it('names Number.prototype.toLocaleString in the option RangeError (low)', function (): void {
    expectNodeOrUnsupported(
        "try { return (1.5).toLocaleString('en-US', { style: 'money' }); } catch (e) { return e.message; }",
        json_encode('Value money out of range for Number.prototype.toLocaleString options property style'),
    );
});
