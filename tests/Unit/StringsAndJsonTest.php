<?php

declare(strict_types=1);

it('counts string length and indexes in UTF-16 code units, as node does', function () {
    // SPEC.md rule 2.6. A half of a pair is a lone surrogate. JSON.stringify writes it as \ud83d;
    // in the result JSON it becomes U+FFFD (rule 5.6).
    expect(jsJson("const s = 'a😀b'; return [s.length, JSON.stringify(s[1]), s.slice(1, 3), s.charCodeAt(1), s.codePointAt(1), [...s].length, 'é'.length, s[1]];"))
        ->toBe('[4,"\\"\\\\ud83d\\"","😀",55357,128512,3,1,"'."\u{FFFD}".'"]');
});

it('compares strings by code point', function () {
    expect(jsValue("return ['a' < 'b', 'Z' < 'a', 'é' > 'z', ['é', 'e', 'z'].sort()];"))->toBe([true, true, true, ['e', 'z', 'é']]);
});

it('escapes JSON strings like JavaScript', function () {
    expect(jsValue("return JSON.stringify(['\\u2028', '/', '\\u0007', '\"', 'é']);"))
        ->toBe("[\"\u{2028}\",\"/\",\"\\u0007\",\"\\\"\",\"é\"]");
});

it('keeps a lone surrogate in a string, and writes U+FFFD for it in the result JSON', function () {
    // SPEC.md rules 2.6 and 5.6.
    expect(jsValue("return ['\\ud800'.length, '\\ud800' === '\\ufffd', '\\ud83d' + '\\ude00' === '😀'];"))->toBe([1, false, true])
        ->and(jsJson("return '\\ud800';"))->toBe("\"\u{FFFD}\"");
});

it('reports a cycle in JSON.stringify as a TypeError', function () {
    expect(jsValue("const a = {}; a.self = a; try { JSON.stringify(a); } catch (e) { return [e.name, e.message]; }"))
        ->toBe(['TypeError', 'Converting circular structure to JSON']);
});

it('keeps JSON number forms exact', function () {
    expect(jsJson('return [1e21, 1e-7, 0.1 + 0.2, -0, 2 ** 53, 1.5e300, 123456789.125];'))
        ->toBe('[1e+21,1e-7,0.30000000000000004,0,9007199254740992,1.5e+300,123456789.125]');
});

it('parses JSON keys in JavaScript property order', function () {
    expect(jsJson('return Object.keys(JSON.parse(\'{"b":1,"10":2,"a":3,"2":4,"-1":5}\'));'))->toBe('["2","10","b","a","-1"]');
});

it('turns a JSON parse error into a SyntaxError the program can catch', function () {
    expect(jsValue("try { JSON.parse('[1,]'); } catch (e) { return e instanceof SyntaxError; }"))->toBeTrue();
});
