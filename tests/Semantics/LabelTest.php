<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Labeled statements: label: on for, for...of, for...in, while, do...while,
 * a block, an if and a switch, with break label and continue label, also
 * through try/finally and await. Each expected value is node 26's.
 */

it('runs break label and continue label like node', function () {
    expect(semanticsRun((string) file_get_contents(__DIR__.'/../Fixtures/labels.js')))
        ->toBe('["00","01","10","11","20","21",3,"in",11,12,"p","f0","f1","f2","done","if",3,[1,2,3,6]]');
});

it('gives the early SyntaxError of node for a wrong label', function (string $source, string $message) {
    // SPEC.md rule 7.7: the position is in RunError::$line and $column, not in the message.
    expect(semanticsRun($source))->toBe("syntax: SyntaxError: {$message}");
})->with([
    'undefined label' => ['a: for(;;){ break b; }', "Undefined label 'b'"],
    'continue to a block' => ['a: { for(;;) { continue a; } }', "Illegal continue statement: 'a' does not denote an iteration statement"],
    'label declared twice' => ['a: a: for(;;){}', "Label 'a' has already been declared"],
    'break across a function' => ['a: for(;;) { (() => { break a; })() }', "Undefined label 'a'"],
]);

it('allows the same label on two statements one after the other', function () {
    expect(semanticsRun('a: { } a: for (;;) { break a; } return 1'))->toBe('1');
});

it('keeps a labeled break inside a switch for the label', function () {
    $source = <<<'JS'
const out = [];
loop: for (const x of [1, 2, 3]) {
  switch (x) {
    case 2: break loop;
    default: out.push(x);
  }
}
return out;
JS;

    expect(semanticsRun($source))->toBe('[1]');
});
