<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\RegExpTranslator;

it('translates JavaScript patterns to PCRE that matches the same text', function (string $pattern, string $flags, string $subject, bool $matches) {
    $pcre = (new RegExpTranslator)->translate($pattern, $flags, 1);

    expect(preg_match($pcre, $subject))->toBe($matches ? 1 : 0);
})->with([
    'dot does not match a line break' => ['a.c', '', "a\nc", false],
    'dot does not match U+2028' => ['a.c', '', "a\u{2028}c", false],
    'dot with s flag' => ['a.c', 's', "a\nc", true],
    'empty negated class matches anything' => ['a[^]c', '', "a\nc", true],
    'empty class matches nothing' => ['a[]c', '', 'ac', false],
    'dollar is the end, not before a final newline' => ['x$', '', "x\n", false],
    'whitespace includes no-break space' => ['^\s$', '', "\u{00A0}", true],
    'whitespace includes BOM' => ['^\s$', '', "\u{FEFF}", true],
    'unicode escape' => ['é', '', 'é', true],
    'surrogate pair escape' => ['😀', '', '😀', true],
    'code point escape' => ['\u{1F600}', 'u', '😀', true],
    'hex escape' => ['\x41', '', 'A', true],
    'control escape' => ['\cJ', '', "\n", true],
    'named group and backreference' => ['(?<q>[\'"]).*\k<q>', '', '"x"', true],
    'numbered backreference' => ['(a)\1', '', 'aa', true],
    'lookbehind' => ['(?<=\$)\d+', '', '$45', true],
    'case insensitive non-ASCII' => ['é', 'i', 'É', true],
    'multiline anchor' => ['^b', 'm', "a\nb", true],
    'backspace in class' => ['[\b]', '', "\x08", true],
    'unicode property' => ['^\p{Lu}+$', 'u', 'ÀB', true],
]);

it('refuses PCRE-only syntax', function (string $pattern, string $needle) {
    expect(fn () => (new RegExpTranslator)->translate($pattern, '', 4))
        ->toThrow(fn (ProgramFault $fault) => expect($fault->type)->toBeIn([ErrorType::Unsupported, ErrorType::Syntax])
            ->and($fault->getMessage())->toContain($needle)
            ->and($fault->getMessage())->not->toContain('line')
            ->and($fault->jsLine)->toBe(4));
})->with([
    'backtracking verb' => ['(*SKIP)a', '(*'],
    'inline option' => ['(?i)a', '(?i'],
    'comment group' => ['(?#x)a', '(?#'],
    'recursion' => ['(?R)', '(?R'],
    'possessive quantifier' => ['a++', 'nothing to repeat'],
    'atomic group' => ['(?>a)', '(?>'],
    'PCRE escape \A' => ['\Aa', '\A'],
    'PCRE escape \z' => ['a\z', '\z'],
]);

it('gives a catchable SyntaxError for a bad pattern built at run time', function () {
    expect(jsValue("try { new RegExp('(a'); } catch (e) { return [e.name, e instanceof SyntaxError]; }"))->toBe(['SyntaxError', true]);
});

it('advances past empty matches in global mode', function () {
    expect(jsValue("return ['abc'.replace(/x*/g, '-'), 'aé'.split(/(?:)/u), [...'ab'.matchAll(/(?:)/g)].map(m => m.index)];"))
        ->toBe(['-a-b-c-', ['a', 'é'], [0, 1, 2]]);
});

it('uses code point indexes in match results', function () {
    expect(jsValue("const m = 'éé-x'.match(/x/); return [m.index, 'ééx'.search(/x/), 'aéb'.replace(/b/, (m, i) => i)];"))->toBe([3, 2, 'aé2']);
});
