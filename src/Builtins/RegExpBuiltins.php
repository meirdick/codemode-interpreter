<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\ErrorType;
use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\CaselessGuard;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\JsThrow;
use CodeMode\Interpreter\Runtime\Pcre;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Runtime\RegExpTranslator;
use CodeMode\Interpreter\Runtime\Utf16;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsRegExp;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * RegExp and the match machinery that String methods share. Matching runs
 * on PCRE with the u modifier, so indices count code points, like strings
 * in this runtime. Each match in a loop is one step.
 */
final class RegExpBuiltins
{
    public static function install(Realm $realm): void
    {
        $make = static function (Interpreter $in, array $args): JsRegExp {
            $pattern = Args::at($args, 0);
            $flags = Args::at($args, 1);
            if ($pattern instanceof JsRegExp) {
                $source = $pattern->source;
                $flags = $flags === JsUndefined::Value ? $pattern->flags : $in->toStr($flags);
            } else {
                $source = $pattern === JsUndefined::Value ? '(?:)' : $in->toStr($pattern);
                $flags = $flags === JsUndefined::Value ? '' : $in->toStr($flags);
            }
            return self::compile($in, $source, $flags);
        };
        $regExp = $realm->constructor('RegExp', 2, $realm->regExpProto, static fn (Interpreter $in, mixed $self, array $args): JsRegExp => $make($in, $args), $make);
        $realm->method($regExp, 'escape', 1, static function (Interpreter $in, mixed $self, array $args): string {
            $text = Args::at($args, 0);
            if (! is_string($text)) {
                throw $in->error('TypeError', 'RegExp.escape requires a string');
            }

            return self::escapeText($text, $in);
        });

        $proto = $realm->regExpProto;
        $realm->method($proto, 'exec', 1, static function (Interpreter $in, mixed $self, array $args): ?JsArray {
            $regExp = self::this($in, $self);
            $subject = $in->toStr(Args::at($args, 0));
            $match = self::execute($in, $regExp, $subject);

            return $match === null ? null : self::matchArray($in, $match, $subject, $regExp);
        });
        $realm->method($proto, 'test', 1, static fn (Interpreter $in, mixed $self, array $args): bool => self::execute($in, self::this($in, $self), $in->toStr(Args::at($args, 0))) !== null);
        $realm->method($proto, 'toString', 0, static function (Interpreter $in, mixed $self, array $args): string {
            $regExp = self::this($in, $self);

            return '/'.$regExp->shownSource().'/'.$regExp->canonicalFlags();
        });
    }

    /**
     * A regexp made at run time. A pattern that JavaScript rejects throws a
     * SyntaxError that the program can catch. A pattern that JavaScript
     * accepts but this runtime cannot run (the flag v) ends the run with an
     * unsupported fault: a catch block must not hide it.
     */
    public static function compile(Interpreter $in, string $source, string $flags): JsRegExp
    {
        // The pattern translation is one PHP call (about 50 ns a byte).
        $in->meter->ahead(strlen($source), 25);
        try {
            return $in->realm->newRegExp($source, $flags, true);
        } catch (ProgramFault $fault) {
            if ($fault->type === ErrorType::Syntax) {
                throw $in->error('SyntaxError', preg_replace('/^SyntaxError: /', '', $fault->getMessage()) ?? $fault->getMessage());
            }
            if ($fault->type === ErrorType::Unsupported) {
                throw $fault->withLine($in->line());
            }

            throw $fault;
        }
    }

    /**
     * exec semantics: a global regexp starts at lastIndex and updates it.
     *
     * @return array{0: int, 1: int, 2: list<string|null>, 3: array<string, string|null>}|null
     */
    public static function execute(Interpreter $in, JsRegExp $regExp, string $subject): ?array
    {
        $in->meter->step();
        $global = $regExp->global() || $regExp->sticky();
        $start = 0;
        if ($global) {
            $lastIndex = Conv::toIntegerOrInfinity($in->toNum($regExp->get('lastIndex')));
            if ($lastIndex > Utf16::length($subject)) {
                $regExp->set('lastIndex', 0);

                return null;
            }
            $in->meter->work(strlen($subject));
            $start = Utf16::byteOffset($subject, (int) max(0, $lastIndex));
        }
        $match = self::matchFrom($in, $regExp, $subject, $start, $regExp->sticky());
        if ($global) {
            $regExp->set('lastIndex', $match === null ? 0 : Utf16::index($subject, $match[1]));
        }

        return $match;
    }

    /**
     * Every match from a byte offset (global) or the first match, ignoring lastIndex.
     *
     * @return list<array{0: int, 1: int, 2: list<string|null>, 3: array<string, string|null>}>
     */
    public static function matches(Interpreter $in, JsRegExp $regExp, string $subject, bool $all, int $offset = 0): array
    {
        $matches = [];
        $length = strlen($subject);
        // A sticky regexp matches only at the position where the last match ended (ECMAScript 22.2.7.2).
        $sticky = $regExp->sticky();
        while ($offset <= $length) {
            $in->meter->step();
            $match = self::matchFrom($in, $regExp, $subject, $offset, $sticky);
            if ($match === null) {
                break;
            }
            $matches[] = $match;
            if (! $all) {
                break;
            }
            $offset = $match[1] > $match[0] ? $match[1] : $match[1] + self::advance($regExp, $subject, $match[1]);
        }

        return $matches;
    }

    /**
     * Byte start, byte end, numbered groups and named groups of one match.
     *
     * @return array{0: int, 1: int, 2: list<string|null>, 3: array<string, string|null>}|null
     */
    public static function matchFrom(Interpreter $in, JsRegExp $regExp, string $subject, int $byteOffset, bool $anchored = false): ?array
    {
        self::guard($regExp, $subject);
        if ($regExp->costKind === null) {
            // A regexp literal in a loop is a new object each time: the plan is kept by flags and source.
            if (count(self::$plans) >= 256) {
                self::$plans = [];
            }
            [$regExp->costKind, $regExp->leadByte] = self::$plans[$regExp->flags.'/'.$regExp->source] ??= [self::costKind($regExp->source), self::leadByte($regExp->source, $regExp->flags)];
        }
        $found = Pcre::search($in->meter, $regExp->pcre, $subject, $byteOffset, $anchored, $regExp->costKind, '/'.$regExp->source.'/'.$regExp->flags, $regExp->leadByte);
        if ($found === null) {
            return null;
        }
        $groups = [];
        $named = [];
        $spans = [];
        foreach ($found as $key => [$text, $offset]) {
            if (is_int($key)) {
                $spans[$key] = $text === null ? null : [$offset, $offset + strlen($text)];
                if ($key > 0) {
                    $groups[] = $text;
                }
            } else {
                $named[$key] = $text;
                $spans[$key] = $text === null ? null : [$offset, $offset + strlen($text)];
            }
        }

        return [$found[0][1], $found[0][1] + strlen((string) $found[0][0]), $groups, $named, $spans];
    }

    /** @param  array{0: int, 1: int, 2: list<string|null>, 3: array<string, string|null>}  $match */
    public static function matchArray(Interpreter $in, array $match, string $subject, ?JsRegExp $regExp = null): JsArray
    {
        $items = [substr($subject, $match[0], $match[1] - $match[0])];
        foreach ($match[2] as $group) {
            $items[] = $group ?? JsUndefined::Value;
        }
        $array = $in->realm->newArray($items);
        $array->set('index', Utf16::index($subject, $match[0]));
        $array->set('input', $subject);
        $array->set('groups', self::groupsObject($in, $match[3]));
        if ($regExp !== null && str_contains($regExp->flags, 'd')) {
            $array->set('indices', self::indices($in, $match, $subject));
        }

        return $array;
    }

    /** The indices array of the d flag: [start, end] in characters for the match and each group. */
    private static function indices(Interpreter $in, array $match, string $subject): JsArray
    {
        $pair = static fn (?array $span): mixed => $span === null ? JsUndefined::Value : $in->realm->newArray([Utf16::index($subject, $span[0]), Utf16::index($subject, $span[1])]);
        $items = [];
        $named = [];
        foreach ($match[4] ?? [] as $key => $span) {
            if (is_int($key)) {
                $items[] = $pair($span);
            } else {
                $named[$key] = $span;
            }
        }
        $array = $in->realm->newArray($items);
        if ($named === []) {
            $array->set('groups', JsUndefined::Value);
        } else {
            $groups = new JsObject(null);
            foreach ($named as $name => $span) {
                $groups->set(Conv::key($name), $pair($span));
            }
            $array->set('groups', $groups);
        }

        return $array;
    }

    /** Bytes of text that RegExp.escape handles per meter charge. */
    private const ESCAPE_CHUNK = 65536;

    /**
     * RegExp.escape: a string that matches the text as it is, in any
     * context of a pattern. The text is handled in chunks, each charged to
     * the meter (time) and reserved (memory) before it is built.
     */
    public static function escapeText(string $text, ?Interpreter $in = null): string
    {
        $out = '';
        $offset = 0;
        $length = strlen($text);
        if ($length > 0) {
            // A leading ASCII letter or digit is written as \xHH.
            $first = mb_substr(mb_strcut($text, 0, 4), 0, 1);
            if (strlen($first) === 1 && ctype_alnum($first)) {
                $out = sprintf('\\x%02x', ord($first));
                $offset = 1;
            }
        }
        while ($offset < $length) {
            $chunk = mb_strcut($text, $offset, self::ESCAPE_CHUNK);
            if ($chunk === '') {
                // A broken byte at the cut: take one byte so the loop moves on.
                $chunk = substr($text, $offset, 1);
            }
            $offset += strlen($chunk);
            $in?->meter->work(strlen($chunk) * 8);
            $in?->meter->reserve(strlen($chunk) * 6);
            $escaped = preg_replace_callback(
                '/[\^$\\\\.*+?()[\]{}|\/,\-=<>#&!%:;@~\'`"\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]/u',
                static function (array $m): string {
                    $char = $m[0];
                    $code = mb_ord($char);

                    return match (true) {
                        str_contains('^$\\.*+?()[]{}|/', $char) => '\\'.$char,
                        $char === "\t" => '\\t',
                        $char === "\n" => '\\n',
                        $char === "\x0B" => '\\v',
                        $char === "\f" => '\\f',
                        $char === "\r" => '\\r',
                        $code <= 0xFF => sprintf('\\x%02x', $code),
                        default => sprintf('\\u%04x', $code),
                    };
                },
                $chunk,
            );
            if ($escaped === null) {
                throw new \LogicException('RegExp.escape: the text is not valid UTF-8.');
            }
            $out .= $escaped;
        }

        return $out;
    }

    /** @param  array<string, string|null>  $named */
    public static function groupsObject(Interpreter $in, array $named): mixed
    {
        if ($named === []) {
            return JsUndefined::Value;
        }
        $groups = new JsObject(null);
        foreach ($named as $name => $text) {
            $groups->set(Conv::key($name), $text ?? JsUndefined::Value);
        }

        return $groups;
    }

    public static function toRegExp(Interpreter $in, mixed $value, string $flags = ''): JsRegExp
    {
        if ($value instanceof JsRegExp) {
            return $value;
        }
        return self::compile($in, $value === JsUndefined::Value ? '(?:)' : $in->toStr($value), $flags);
    }

    /**
     * Replace matches of a regexp: global replaces all, else the first.
     */
    public static function replace(Interpreter $in, JsRegExp $regExp, string $subject, mixed $replacement): string
    {
        $out = '';
        $last = 0;
        if ($regExp->global()) {
            $regExp->set('lastIndex', 0);
            $found = self::matches($in, $regExp, $subject, true);
        } else {
            // One RegExpExec: a sticky regexp starts at lastIndex and updates it.
            $one = self::execute($in, $regExp, $subject);
            $found = $one === null ? [] : [$one];
        }
        foreach ($found as $match) {
            $out .= substr($subject, $last, $match[0] - $last);
            $matched = substr($subject, $match[0], $match[1] - $match[0]);
            $out .= self::replacement($in, $replacement, $matched, $match[0], $subject, $match[2], $match[3]);
            $last = $match[1];
            if (strlen($out) > 65536) {
                $in->meter->reserve(strlen($out));
            }
        }
        if ($regExp->global()) {
            $regExp->set('lastIndex', 0);
        }

        return $out.substr($subject, $last);
    }

    /**
     * The text for one match: the result of a function, or a template with $ patterns.
     *
     * @param  list<string|null>  $groups
     * @param  array<string, string|null>  $named
     */
    public static function replacement(Interpreter $in, mixed $replacement, string $matched, int $byteIndex, string $subject, array $groups, array $named): string
    {
        if ($replacement instanceof JsFunction) {
            $in->meter->work($byteIndex);
            $position = Utf16::index($subject, $byteIndex);
            $args = [$matched];
            foreach ($groups as $group) {
                $args[] = $group ?? JsUndefined::Value;
            }
            $args[] = $position;
            $args[] = $subject;
            if ($named !== []) {
                $args[] = self::groupsObject($in, $named);
            }

            return $in->toStr($in->call($replacement, JsUndefined::Value, $args));
        }
        $template = $in->toStr($replacement);
        if (! str_contains($template, '$')) {
            return $template;
        }

        $size = strlen($template);
        preg_match_all('/\$(\$|&|`|\'|\d{1,2}|<([^>]*)>)/', $template, $tokens);
        foreach ($tokens[1] as $token) {
            $size += match ($token) {
                '&' => strlen($matched),
                '`' => $byteIndex,
                "'" => strlen($subject) - $byteIndex - strlen($matched),
                default => 0,
            };
        }
        if ($size > 65536) {
            $in->meter->reserve($size);
            $in->meter->work($size);
        }

        return preg_replace_callback('/\$(\$|&|`|\'|\d{1,2}|<([^>]*)>)/', static function (array $m) use ($matched, $byteIndex, $subject, $groups, $named): string {
            return match (true) {
                $m[1] === '$' => '$',
                $m[1] === '&' => $matched,
                $m[1] === '`' => substr($subject, 0, $byteIndex),
                $m[1] === "'" => substr($subject, $byteIndex + strlen($matched)),
                isset($m[2]) => $named === [] ? $m[0] : (string) ($named[$m[2]] ?? ''),
                default => self::numberedGroup($m[1], $groups),
            };
        }, $template) ?? $template;
    }

    /** @param  list<string|null>  $groups */
    private static function numberedGroup(string $digits, array $groups): string
    {
        $number = (int) $digits;
        if ($number >= 1 && $number <= count($groups)) {
            return (string) $groups[$number - 1];
        }
        if (strlen($digits) === 2 && (int) $digits[0] >= 1 && (int) $digits[0] <= count($groups)) {
            return $groups[(int) $digits[0] - 1].$digits[1];
        }

        return '$'.$digits;
    }

    /** @return list<string|JsUndefined> */
    public static function split(Interpreter $in, JsRegExp $regExp, string $subject, int $limit): array
    {
        if ($subject === '') {
            return self::matchFrom($in, $regExp, $subject, 0) === null ? [''] : [];
        }
        $parts = [];
        $last = 0;
        $offset = 0;
        $length = strlen($subject);
        while ($offset < $length && count($parts) < $limit) {
            $in->meter->step();
            $match = self::matchFrom($in, $regExp, $subject, $offset);
            if ($match === null || $match[0] >= $length) {
                break;
            }
            if ($match[1] === $last || ($match[0] === $match[1] && $match[0] === $last)) {
                $offset = $match[0] + self::advance($regExp, $subject, $match[0]);

                continue;
            }
            $parts[] = substr($subject, $last, $match[0] - $last);
            foreach ($match[2] as $group) {
                $parts[] = $group ?? JsUndefined::Value;
            }
            $last = $match[1];
            $offset = $match[1] > $match[0] ? $match[1] : $match[1] + self::advance($regExp, $subject, $match[1]);
        }
        $parts[] = substr($subject, $last);

        return array_slice($parts, 0, $limit);
    }

    /**
     * How much one start position of the pattern can cost, for Pcre::search:
     * - Pcre::PLAIN: no quantifier and no backreference. The work at one
     *   start position is at most the length of the pattern.
     * - Pcre::QUANTIFIED: a quantifier. One start position can read the
     *   rest of the subject, or backtrack up to the match limit.
     * - Pcre::RESCANS: a backreference, or a lookaround with an unbounded
     *   quantifier in it. Each PCRE step can read the whole subject again.
     */
    public static function costKind(string $source): int
    {
        $kind = Pcre::PLAIN;
        $groups = [];
        $lookarounds = 0;
        $inClass = false;
        $length = strlen($source);
        for ($i = 0; $i < $length; $i++) {
            $char = $source[$i];
            if ($char === '\\') {
                $next = $source[$i + 1] ?? '';
                if (! $inClass && (($next >= '1' && $next <= '9') || $next === 'k')) {
                    return Pcre::RESCANS;
                }
                $i++;

                continue;
            }
            if ($inClass) {
                $inClass = $char !== ']';

                continue;
            }
            if ($char === '[') {
                $inClass = true;
            } elseif ($char === '(') {
                $lookaround = in_array(substr($source, $i + 1, 2), ['?=', '?!'], true) || in_array(substr($source, $i + 1, 3), ['?<=', '?<!'], true);
                $groups[] = $lookaround;
                $lookarounds += $lookaround ? 1 : 0;
                if (($source[$i + 1] ?? '') === '?') {
                    // The ? of a group, not a quantifier.
                    $i++;
                }
            } elseif ($char === ')') {
                $lookarounds -= array_pop($groups) === true ? 1 : 0;
            } elseif ($char === '*' || $char === '+' || $char === '?' || ($char === '{' && preg_match('/\G\{\d/', $source, $m, 0, $i) === 1)) {
                $unbounded = $char === '*' || $char === '+' || ($char === '{' && preg_match('/\G\{\d+,\}/', $source, $m, 0, $i) === 1);
                if ($lookarounds > 0 && $unbounded) {
                    return Pcre::RESCANS;
                }
                $kind = Pcre::QUANTIFIED;
            }
        }

        return $kind;
    }

    /**
     * An ASCII byte that each match of the pattern starts with, or null.
     * Only a plain first character that is not optional, in a pattern with
     * no alternation and without the flag i (case folding can match other
     * characters).
     */
    public static function leadByte(string $source, string $flags): ?string
    {
        if ($source === '' || str_contains($flags, 'i') || str_contains($source, '|')) {
            return null;
        }
        $char = $source[0];
        $at = 1;
        if ($char === '\\') {
            // An escaped punctuation character is that character.
            $char = $source[1] ?? '';
            $at = 2;
            if ($char === '' || ctype_alnum($char) || ord($char) >= 0x80) {
                return null;
            }
        } elseif (ord($char) >= 0x80 || str_contains('^$.|?*+()[]{}/', $char)) {
            return null;
        }
        $next = $source[$at] ?? '';

        return $next === '?' || $next === '*' || $next === '{' ? null : $char;
    }

    /**
     * The bytes to step over after an empty match. Without the u flag
     * JavaScript steps one code unit, into a surrogate pair: this runtime
     * cannot, so that case is unsupported.
     */
    private static function advance(JsRegExp $regExp, string $subject, int $byteOffset): int
    {
        $length = self::charLength($subject, $byteOffset);
        if ($length === 4 && ! self::unicode($regExp)) {
            throw ProgramFault::unsupported('An empty match of a regular expression without the u flag before a character above U+FFFF');
        }

        return $length;
    }

    private static function unicode(JsRegExp $regExp): bool
    {
        return str_contains($regExp->flags, 'u') || str_contains($regExp->flags, 'v');
    }

    /** A pattern part that can match one half of a surrogate pair without the u flag: ., [^...], \D, \W, \S, a surrogate escape, a literal above U+FFFF. */
    private const SPLITS_PAIRS = '/(?:^|[^\\\\])(?:\\\\\\\\)*\\.|\\[\\^|\\\\[DWS]|\\\\u[dD][89a-fA-F]|[\\xF0-\\xF4]/';

    /** @var array<string, array{0: int, 1: string|null}> cost kind and lead byte by flags and source */
    private static array $plans = [];

    private static ?string $checked = null;

    /** @var \WeakReference<JsRegExp>|null */
    private static ?\WeakReference $checkedFor = null;

    /**
     * PCRE matches UTF-8 code points. JavaScript matches UTF-16 code units
     * without the u flag. The two agree on text with no character above
     * U+FFFF and on patterns that cannot split a surrogate pair. Text with
     * a lone surrogate is never passed to PCRE.
     */
    private static function guard(JsRegExp $regExp, string $subject): void
    {
        if ($subject === self::$checked && self::$checkedFor?->get() === $regExp) {
            return;
        }
        if (str_contains($regExp->flags, 'i') && ($code = CaselessGuard::inSubject($regExp->source, self::unicode($regExp), RegExpTranslator::restrictCaseless(), $subject)) !== null) {
            throw RegExpTranslator::caselessFault($code);
        }
        if (Utf16::kind($subject) !== 2) {
            self::$checked = $subject;
            self::$checkedFor = \WeakReference::create($regExp);

            return;
        }
        if (Utf16::hasLone($subject)) {
            throw ProgramFault::unsupported('A regular expression on a string with a lone surrogate');
        }
        if (! self::unicode($regExp) && (preg_match(self::SPLITS_PAIRS, $regExp->source) === 1 || self::rangeOverSurrogates($regExp->source))) {
            throw ProgramFault::unsupported('A regular expression without the u flag that can match half of a character above U+FFFF');
        }
        self::$checked = $subject;
        self::$checkedFor = \WeakReference::create($regExp);
    }

    /** True when a class range of the pattern spans U+D800 to U+DFFF: without u it can match half of a pair. */
    private static function rangeOverSurrogates(string $source): bool
    {
        $bound = '(\\\\u[0-9a-fA-F]{4}|\\\\x[0-9a-fA-F]{2}|[^\\\\\]])';
        if (preg_match_all('/'.$bound.'-'.$bound.'/u', $source, $ranges, PREG_SET_ORDER) < 1) {
            return false;
        }
        $code = static fn (string $bound): int => strlen($bound) > 1 && $bound[0] === '\\' ? (int) hexdec(substr($bound, 2)) : mb_ord($bound, 'UTF-8');
        foreach ($ranges as [, $from, $to]) {
            if ($code($from) <= 0xDFFF && $code($to) >= 0xD800) {
                return true;
            }
        }

        return false;
    }

    private static function charLength(string $subject, int $byteOffset): int
    {
        $byte = ord($subject[$byteOffset] ?? "\0");

        return match (true) {
            $byte >= 0xF0 => 4,
            $byte >= 0xE0 => 3,
            $byte >= 0xC0 => 2,
            default => 1,
        };
    }

    private static function this(Interpreter $in, mixed $self): JsRegExp
    {
        if (! $self instanceof JsRegExp) {
            throw $in->error('TypeError', 'RegExp method called on a value that is not a regular expression');
        }

        return $self;
    }
}
