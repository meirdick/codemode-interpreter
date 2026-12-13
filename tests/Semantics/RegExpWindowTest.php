<?php

declare(strict_types=1);

// Pcre::search tries a window of start positions in each PCRE call on a long
// subject (TimeAttackTest C4). The first match must be the same as in one
// plain call: the index, the groups, lastIndex, ^ and lookbehind at the
// start of a window, multibyte text. Expected values are from node 26.
it('gives the same first match as one PCRE call on a long subject', function (string $source, string $json) {
    expect(jsJson($source))->toBe($json);
})->with([
    'exec index far from the start' => ['const s = \'x\'.repeat(100000) + \'ab12\'; return /[a-z]\\d+/.exec(s).index;', '100001'],
    'lookbehind at a window edge' => ['const s = \'a\'.repeat(70000) + \'bb\'; return /(?<=a)b+/.exec(s).index;', '70000'],
    'multiline ^ far from the start' => ['const s = \'x\'.repeat(50000) + \'\\nfoo\'; return /^fo+/m.exec(s).index;', '50001'],
    '^ without m after lastIndex' => ['const r = /^x+/g; r.lastIndex = 5; return r.exec(\'x\'.repeat(50000));', 'null'],
    'two-byte characters' => ['const s = \'é\'.repeat(60000) + \'zz9\'; return /z+\\d/.exec(s).index;', '60000'],
    'characters above U+FFFF' => ['const s = \'\\u{1F600}\'.repeat(40000) + \'q1\'; return /q\\d+/u.exec(s).index;', '80000'],
    'matchAll over many windows' => ['const s = (\'ab \' + \'x\'.repeat(997)).repeat(300); return [...s.matchAll(/a\\w*/g)].length;', '300'],
    'global replace' => ['return \'1-\'.repeat(20000).replace(/\\d+/g, \'n\').length;', '40000'],
    'split' => ['return (\'a,\'.repeat(100000) + \'end\').split(/,+/).length;', '100001'],
    'empty match at the end' => ['return /y*$/.exec(\'x\'.repeat(60000)).index;', '60000'],
    'search' => ['return (\'x\'.repeat(80000) + \'needle\').search(/ne+dle/);', '80000'],
    'backreference far from the start' => ['const s = \'ab\'.repeat(40000) + \'cc\'; return /(\\w)\\1/.exec(s).index;', '80000'],
    'lookahead with a quantifier far from the start' => ['const s = \'ab\'.repeat(40000) + \'ccd\'; return /c(?=c*d)/.exec(s).index;', '80000'],
    'sticky at a far lastIndex' => ['const r = /a+/y; r.lastIndex = 60000; return r.exec(\'b\'.repeat(60000) + \'aaa\')[0];', '"aaa"'],
    'a match longer than a window' => ['return /x+y/.exec(\'x\'.repeat(100000) + \'y\')[0].length;', '100001'],
    'first alternative that matches at the first start' => ['return /b+|a+b+/.exec(\'x\'.repeat(1000) + \'aab\')[0];', '"aab"'],
    'groups of a far match' => ['const m = /(\\d+)-(\\d+)/.exec(\'.\'.repeat(90000) + \'12-345\'); return [m.index, m[1], m[2]];', '[90000,"12","345"]'],
    'no match' => ['return /z\\d+/.test(\'x\'.repeat(200000));', 'false'],
]);

it('sorts patterns by the cost of one start position', function (string $source, int $kind) {
    expect(CodeMode\Interpreter\Builtins\RegExpBuiltins::costKind($source))->toBe($kind);
})->with([
    'literal' => ['foo|bar', CodeMode\Interpreter\Runtime\Pcre::PLAIN],
    'lookahead without a quantifier' => ['a(?=bc)', CodeMode\Interpreter\Runtime\Pcre::PLAIN],
    'named group' => ['(?<year>\d\d)-x', CodeMode\Interpreter\Runtime\Pcre::PLAIN],
    'quantifier' => ['\d+', CodeMode\Interpreter\Runtime\Pcre::QUANTIFIED],
    'optional' => ['colou?r', CodeMode\Interpreter\Runtime\Pcre::QUANTIFIED],
    'braces' => ['a{2,5}', CodeMode\Interpreter\Runtime\Pcre::QUANTIFIED],
    'bounded quantifier in a lookahead' => ['x(?=a{1,3})', CodeMode\Interpreter\Runtime\Pcre::QUANTIFIED],
    'quantifier after a lookahead' => ['(?=a)a*', CodeMode\Interpreter\Runtime\Pcre::QUANTIFIED],
    'quantifier in a lookahead' => ['(?=(a*))', CodeMode\Interpreter\Runtime\Pcre::RESCANS],
    'quantifier in a lookbehind' => ['(?<!x+)y', CodeMode\Interpreter\Runtime\Pcre::RESCANS],
    'unbounded braces in a lookahead' => ['(?=a{2,})', CodeMode\Interpreter\Runtime\Pcre::RESCANS],
    'backreference' => ['(\w)\1', CodeMode\Interpreter\Runtime\Pcre::RESCANS],
    'named backreference' => ['(?<c>\w)\k<c>', CodeMode\Interpreter\Runtime\Pcre::RESCANS],
    'digit and star in a class' => ['[\1*+?]', CodeMode\Interpreter\Runtime\Pcre::PLAIN],
    'escaped star' => ['a\*b', CodeMode\Interpreter\Runtime\Pcre::PLAIN],
]);

it('finds the byte that each match starts with', function (string $source, string $flags, ?string $lead) {
    expect(CodeMode\Interpreter\Builtins\RegExpBuiltins::leadByte($source, $flags))->toBe($lead);
})->with([
    'letter' => ['foo\d+', '', 'f'],
    'letter with a plus' => ['a+b', 'g', 'a'],
    'escaped dot' => ['\.\w+', '', '.'],
    'optional letter' => ['a?b', '', null],
    'letter with braces' => ['a{0,2}b', '', null],
    'alternation' => ['foo|bar', '', null],
    'flag i' => ['foo', 'i', null],
    'class' => ['[ab]c', '', null],
    'escape class' => ['\d+', '', null],
    'caret' => ['^foo', '', null],
    'group' => ['(foo)+', '', null],
    'non-ASCII letter' => ['éa', 'u', null],
]);

it('gives the first match after a jump to the lead byte', function (string $source, string $json) {
    expect(jsJson($source))->toBe($json);
})->with([
    'lead byte far away' => ["const s = 'x'.repeat(100000) + 'foo12 foo34'; return /foo\\d+/.exec(s);", '["foo12"]'],
    'lead byte without a match after it' => ["const s = ('f' + 'x'.repeat(999)).repeat(100) + 'foo9'; return /foo\\d/.exec(s).index;", '100000'],
    'lead byte that never comes' => ["return /q\\w+/.test('x'.repeat(100000));", 'false'],
    'global with lead byte' => ["const s = ('ab'.repeat(5000) + 'k1 ').repeat(20); return s.match(/k\\d+/g).length;", '20'],
]);
