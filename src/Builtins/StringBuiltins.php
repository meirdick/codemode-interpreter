<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use Closure;
use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Runtime\Utf16;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsIterator;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsPrimitiveWrapper;
use CodeMode\Interpreter\Values\JsRegExp;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * String and String.prototype. Lengths and indexes count UTF-16 code units
 * (SPEC.md rule 13.8); see Runtime\Utf16 for the representation.
 */
final class StringBuiltins
{
    public static function install(Realm $realm): void
    {
        $string = $realm->constructor(
            'String',
            1,
            $realm->stringProto,
            static fn (Interpreter $in, mixed $self, array $args): string => $args === [] ? '' : $in->toStr($args[0]),
            static fn (Interpreter $in, array $args): JsObject => new JsPrimitiveWrapper($in->realm->stringProto, $args === [] ? '' : $in->toStr($args[0])),
        );
        $realm->method($string, 'fromCharCode', 1, static function (Interpreter $in, mixed $self, array $args): string {
            $units = [];
            foreach ($args as $arg) {
                $units[] = Conv::toUint32($in->toNum($arg)) & 0xFFFF;
            }

            $in->meter->reserve(count($units) * 3);

            return Utf16::fromUnits($units);
        });
        $realm->method($string, 'fromCodePoint', 1, static function (Interpreter $in, mixed $self, array $args): string {
            $text = '';
            foreach ($args as $arg) {
                $code = $in->toNum($arg);
                if (! is_int($code) || $code < 0 || $code > 0x10FFFF) {
                    throw $in->error('RangeError', 'Invalid code point '.$in->toStr($arg));
                }
                $text .= Utf16::chr($code);
            }

            return Utf16::normalize($text);
        });

        $proto = $realm->stringProto;
        $method = static function (string $name, int $arity, Closure $body) use ($realm, $proto): void {
            $realm->method($proto, $name, $arity, static function (Interpreter $in, mixed $self, array $args) use ($name, $body): mixed {
                if ($self === null || $self === JsUndefined::Value) {
                    throw $in->error('TypeError', "String.prototype.{$name} called on null or undefined");
                }

                return $body($in, $self instanceof JsPrimitiveWrapper && is_string($self->primitive) ? $self->primitive : $in->toStr($self), $args);
            });
        };

        foreach (['toString', 'valueOf'] as $name) {
            $realm->method($proto, $name, 0, static function (Interpreter $in, mixed $self, array $args) use ($name): string {
                if (is_string($self)) {
                    return $self;
                }
                if ($self instanceof JsPrimitiveWrapper && is_string($self->primitive)) {
                    return $self->primitive;
                }

                throw $in->error('TypeError', "String.prototype.{$name} requires that 'this' be a String");
            });
        }
        $method('at', 1, static function (Interpreter $in, string $self, array $args): mixed {
            $index = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));
            $length = Utf16::length($self);
            if ($index < 0) {
                $index += $length;
            }

            return $index < 0 || $index >= $length ? JsUndefined::Value : Utf16::charAt($self, (int) $index);
        });
        $method('charAt', 1, static function (Interpreter $in, string $self, array $args): string {
            $index = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));

            return $index < 0 || is_float($index) ? '' : Utf16::charAt($self, $index);
        });
        foreach (['charCodeAt', 'codePointAt'] as $name) {
            $method($name, 1, static function (Interpreter $in, string $self, array $args) use ($name): mixed {
                $index = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));
                $code = $index < 0 || is_float($index) ? null : ($name === 'charCodeAt' ? Utf16::unitAt($self, $index) : Utf16::codePointAt($self, $index));
                if ($code === null) {
                    return $name === 'charCodeAt' ? NAN : JsUndefined::Value;
                }

                return $code;
            });
        }
        $method('indexOf', 1, static function (Interpreter $in, string $self, array $args): int {
            $search = $in->toStr(Args::at($args, 0));
            $from = (int) min(max(0, Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 1)))), Utf16::length($self));

            return Utf16::indexOf($self, $search, $from);
        });
        $method('lastIndexOf', 1, static function (Interpreter $in, string $self, array $args): int {
            $search = $in->toStr(Args::at($args, 0));
            $length = Utf16::length($self);
            $from = Args::given($args, 1) ? $in->toNum($args[1]) : INF;
            $from = is_nan((float) $from) ? $length : (int) min(max(0, Conv::toIntegerOrInfinity($from)), $length);

            return Utf16::lastIndexOf($self, $search, $from);
        });
        $method('includes', 1, static function (Interpreter $in, string $self, array $args): bool {
            $search = self::searchString($in, Args::at($args, 0), 'includes');

            return Utf16::indexOf($self, $search, self::position($in, $args, 1, Utf16::length($self))) !== -1;
        });
        $method('startsWith', 1, static function (Interpreter $in, string $self, array $args): bool {
            $search = self::searchString($in, Args::at($args, 0), 'startsWith');
            $start = self::position($in, $args, 1, Utf16::length($self));

            return Utf16::substring($self, $start, $start + Utf16::length($search)) === $search;
        });
        $method('endsWith', 1, static function (Interpreter $in, string $self, array $args): bool {
            $search = self::searchString($in, Args::at($args, 0), 'endsWith');
            $length = Utf16::length($self);
            $end = Args::given($args, 1) && $args[1] !== JsUndefined::Value ? self::position($in, $args, 1, $length) : $length;
            $start = $end - Utf16::length($search);

            return $start >= 0 && Utf16::substring($self, $start, $end) === $search;
        });
        $method('slice', 2, static function (Interpreter $in, string $self, array $args): string {
            $length = Utf16::length($self);
            $start = Conv::relativeIndex($in->toNum(Args::at($args, 0)), $length);
            $end = Args::given($args, 1) && $args[1] !== JsUndefined::Value ? Conv::relativeIndex($in->toNum($args[1]), $length) : $length;

            return Utf16::substring($self, $start, $end);
        });
        $method('substring', 2, static function (Interpreter $in, string $self, array $args): string {
            $length = Utf16::length($self);
            $start = self::position($in, $args, 0, $length);
            $end = Args::given($args, 1) && $args[1] !== JsUndefined::Value ? self::position($in, $args, 1, $length) : $length;
            [$start, $end] = [min($start, $end), max($start, $end)];

            return Utf16::substring($self, $start, $end);
        });
        $method('substr', 2, static function (Interpreter $in, string $self, array $args): string {
            $length = Utf16::length($self);
            $start = Conv::relativeIndex($in->toNum(Args::at($args, 0)), $length);
            $count = Args::given($args, 1) && $args[1] !== JsUndefined::Value ? (int) max(0, min(Conv::toIntegerOrInfinity($in->toNum($args[1])), $length - $start)) : $length - $start;

            return Utf16::substring($self, $start, $start + $count);
        });
        foreach (['toLowerCase' => false, 'toUpperCase' => true, 'toLocaleLowerCase' => false, 'toLocaleUpperCase' => true] as $name => $upper) {
            $method($name, 0, static function (Interpreter $in, string $self, array $args) use ($name, $upper): string {
                if (str_starts_with($name, 'toLocale')) {
                    // Rule 13.9: every API that takes a locale checks it.
                    Locale::check($in, Args::at($args, 0));
                }

                return self::changeCase($in, $self, $upper);
            });
        }
        $method('trim', 0, static fn (Interpreter $in, string $self, array $args): string => Conv::trim($self));
        $method('trimStart', 0, static fn (Interpreter $in, string $self, array $args): string => Conv::trim($self, true, false));
        $method('trimEnd', 0, static fn (Interpreter $in, string $self, array $args): string => Conv::trim($self, false, true));
        foreach (['padStart' => true, 'padEnd' => false] as $name => $atStart) {
            $method($name, 2, static function (Interpreter $in, string $self, array $args) use ($atStart): string {
                $target = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));
                $fill = Args::given($args, 1) ? $in->toStr($args[1]) : ' ';
                $missing = $target - Utf16::length($self);
                if ($missing <= 0 || $fill === '') {
                    return $self;
                }
                self::checkLength($in, $target);
                // One copy, not a loop: it counts as work and memory, not as one step per code unit.
                $in->meter->reserve($missing * strlen($fill));
                $in->meter->work((int) $missing * strlen($fill));
                $fillLength = Utf16::length($fill);
                $pad = Utf16::normalize(str_repeat($fill, intdiv((int) $missing, $fillLength))).Utf16::substring($fill, 0, (int) $missing % $fillLength);
                $pad = Utf16::normalize($pad);

                return $atStart ? Utf16::concat($pad, $self) : Utf16::concat($self, $pad);
            });
        }
        $method('repeat', 1, static function (Interpreter $in, string $self, array $args): string {
            $count = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));
            if ($count < 0 || is_infinite((float) $count)) {
                throw $in->error('RangeError', 'Invalid count value: '.$in->toStr(Args::at($args, 0)));
            }
            if ($self === '' || $count == 0) {
                return '';
            }
            self::checkLength($in, Utf16::length($self) * $count);
            // One copy, not a loop: it counts as work and memory, not as one step per repetition.
            $in->meter->reserve(strlen($self) * $count);
            $in->meter->work(strlen($self) * (int) $count);

            return Utf16::normalize(str_repeat($self, (int) $count));
        });
        $method('concat', 1, static function (Interpreter $in, string $self, array $args): string {
            $parts = [$self];
            $total = strlen($self);
            foreach ($args as $arg) {
                $part = $in->toStr($arg);
                $total += strlen($part);
                $parts[] = $part;
            }
            $in->meter->reserve($total);

            return Utf16::normalize(implode('', $parts));
        });
        $method('split', 2, static function (Interpreter $in, string $self, array $args): JsArray {
            $separator = Args::at($args, 0);
            $limit = Args::given($args, 1) ? Conv::toUint32($in->toNum($args[1])) : 0xFFFFFFFF;
            if ($limit === 0) {
                return $in->realm->newArray();
            }
            if ($separator instanceof JsRegExp) {
                return $in->realm->newArray(RegExpBuiltins::split($in, $separator, $self, $limit));
            }
            if ($separator === JsUndefined::Value) {
                return $in->realm->newArray([$self]);
            }
            $separator = $in->toStr($separator);
            if ($separator === '') {
                $parts = $in->units($self);
            } elseif (Utf16::hasLone($separator) || (Utf16::hasLone($self) && Utf16::hasAstral($self))) {
                // A separator that is half of a pair: split on code units.
                $parts = [];
                $start = 0;
                $searchLength = Utf16::length($separator);
                while (count($parts) < $limit && ($found = Utf16::indexOf($self, $separator, $start)) !== -1) {
                    $in->meter->step();
                    $parts[] = Utf16::substring($self, $start, $found);
                    $start = $found + $searchLength;
                }
                $parts[] = Utf16::substring($self, $start, Utf16::length($self));
            } else {
                $count = substr_count($self, $separator) + 1;
                $in->meter->reserve(min($count, $limit) * Meter::ITEM_BYTES + strlen($self));
                $in->meter->steps(min($count, $limit));
                $parts = explode($separator, $self, $count > $limit ? $limit + 1 : PHP_INT_MAX);
            }

            return $in->realm->newArray(count($parts) > $limit ? array_slice($parts, 0, $limit) : $parts);
        });
        foreach (['replace' => false, 'replaceAll' => true] as $name => $all) {
            $method($name, 2, static function (Interpreter $in, string $self, array $args) use ($name, $all): string {
                $pattern = Args::at($args, 0);
                $replacement = Args::at($args, 1);
                if ($pattern instanceof JsRegExp) {
                    if ($all && ! $pattern->global()) {
                        throw $in->error('TypeError', 'replaceAll must be called with a global RegExp');
                    }

                    return RegExpBuiltins::replace($in, $pattern, $self, $replacement);
                }

                return self::replaceString($in, $self, $in->toStr($pattern), $replacement, $all, $name);
            });
        }
        $method('match', 1, static function (Interpreter $in, string $self, array $args): mixed {
            $regExp = RegExpBuiltins::toRegExp($in, Args::at($args, 0));
            if (! $regExp->global()) {
                $match = RegExpBuiltins::execute($in, $regExp, $self);

                return $match === null ? null : RegExpBuiltins::matchArray($in, $match, $self, $regExp);
            }
            $regExp->set('lastIndex', 0);
            $found = [];
            foreach (RegExpBuiltins::matches($in, $regExp, $self, true) as $match) {
                $found[] = substr($self, $match[0], $match[1] - $match[0]);
            }

            return $found === [] ? null : $in->realm->newArray($found);
        });
        $method('matchAll', 1, static function (Interpreter $in, string $self, array $args): JsIterator {
            $regExp = RegExpBuiltins::toRegExp($in, Args::at($args, 0), 'g');
            if (! $regExp->global()) {
                throw $in->error('TypeError', 'matchAll must be called with a global RegExp');
            }
            // The iterator works on a copy that starts at lastIndex (ECMAScript 22.2.6.9).
            $lastIndex = Conv::toIntegerOrInfinity($in->toNum($regExp->get('lastIndex')));
            $start = $lastIndex > Utf16::length($self) ? strlen($self) + 1 : Utf16::byteOffset($self, (int) max(0, $lastIndex));
            $results = [];
            foreach (RegExpBuiltins::matches($in, $regExp, $self, true, $start) as $match) {
                $results[] = RegExpBuiltins::matchArray($in, $match, $self, $regExp);
            }

            return $in->realm->newIterator($results, 'RegExp String Iterator');
        });
        $method('search', 1, static function (Interpreter $in, string $self, array $args): int {
            $regExp = RegExpBuiltins::toRegExp($in, Args::at($args, 0));
            // search runs from index 0 and keeps lastIndex; a sticky regexp matches only at 0.
            $match = RegExpBuiltins::matchFrom($in, $regExp, $self, 0, $regExp->sticky());

            return $match === null ? -1 : Utf16::index($self, $match[0]);
        });
        $method('localeCompare', 1, static function (Interpreter $in, string $self, array $args): int {
            $that = $in->toStr(Args::at($args, 0));
            Locale::check($in, Args::at($args, 1));

            return Locale::compare($in, $self, $that, Args::at($args, 1), Args::at($args, 2));
        });
        $method('normalize', 0, static function (Interpreter $in, string $self, array $args): string {
            $form = Args::given($args, 0) ? $in->toStr($args[0]) : 'NFC';
            $forms = ['NFC' => 16, 'NFD' => 4, 'NFKC' => 32, 'NFKD' => 8];
            if (! isset($forms[$form])) {
                throw $in->error('RangeError', 'The normalization form should be one of NFC, NFD, NFKC, NFKD');
            }
            if (Locale::$withoutIntl || ! class_exists(\Normalizer::class)) {
                // ASCII text is the same in every form; other text needs the Unicode data of intl.
                if (preg_match('/^[\x00-\x7F]*$/D', $self) === 1) {
                    return $self;
                }

                throw ProgramFault::unsupported('normalize of text outside ASCII without the intl extension', $in->line(), 'Compare or store the text as it is.');
            }

            $in->meter->reserve(strlen($self) * 3);

            return \Normalizer::normalize($self, $forms[$form]) ?: $self;
        });
    }

    /** A result longer than the V8 cap is the V8 RangeError, before any memory is reserved (rule 7.4). */
    private static function checkLength(Interpreter $in, int|float $length): void
    {
        if ($length > Utf16::MAX_LENGTH) {
            throw $in->error('RangeError', 'Invalid string length');
        }
    }

    /** @param  list<mixed>  $args */
    private static function position(Interpreter $in, array $args, int $index, int $length): int
    {
        return (int) min(max(0, Conv::toIntegerOrInfinity($in->toNum(Args::at($args, $index)))), $length);
    }

    private static function searchString(Interpreter $in, mixed $value, string $method): string
    {
        if ($value instanceof JsRegExp) {
            throw $in->error('TypeError', "First argument to String.prototype.{$method} must not be a regular expression");
        }

        return $in->toStr($value);
    }

    private static function replaceString(Interpreter $in, string $subject, string $search, mixed $replacement, bool $all, string $method): string
    {
        $searchLength = strlen($search);
        if ($all && $searchLength > 0 && is_string($replacement) && ! str_contains($replacement, '$')) {
            $count = substr_count($subject, $search);
            $in->meter->reserve(strlen($subject) + $count * max(0, strlen($replacement) - $searchLength));
            $in->meter->steps($count);

            return str_replace($search, $replacement, $subject);
        }
        $out = '';
        $last = 0;
        $offset = 0;
        while (($found = strpos($subject, $search, $offset)) !== false) {
            $in->meter->step();
            $out .= substr($subject, $last, $found - $last).RegExpBuiltins::replacement($in, $replacement, $search, $found, $subject, [], []);
            $last = $found + $searchLength;
            if (strlen($out) > 65536) {
                $in->meter->reserve(strlen($out));
            }
            if (! $all) {
                break;
            }
            $offset = $searchLength === 0 ? $found + max(1, strlen(Utf16::charAt(substr($subject, $found), 0))) : $last;
            if ($offset > strlen($subject)) {
                break;
            }
        }

        return Utf16::normalize($out.substr($subject, $last));
    }

    /** Upper or lower case by Unicode rules. A lone surrogate stays as it is. */
    private static function changeCase(Interpreter $in, string $self, bool $upper): string
    {
        if (preg_match('/[\x80-\xFF]/', $self) !== 1) {
            return $upper ? strtoupper($self) : strtolower($self);
        }
        $in->meter->reserve(strlen($self) * 3);

        return Utf16::mapValid($self, static fn (string $text): string => $upper ? mb_strtoupper($text, 'UTF-8') : mb_strtolower($text, 'UTF-8'));
    }

}
