<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsDate;
use CodeMode\Interpreter\Values\JsDateTimeFormat;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * The Intl object with one member, Intl.DateTimeFormat (see
 * LocaleDateFormat). A read of another member of Intl that an engine has
 * (Intl.NumberFormat, Intl.Collator, ...) is an unsupported fault that the
 * program cannot catch, and so is an existence check of it
 * (Interpreter::guardExistence).
 */
final class IntlBuiltins
{
    /** Members of Intl in node 26 that this runtime does not have, with advice. */
    public const ABSENT = [
        'Collator' => 'Use localeCompare.',
        'NumberFormat' => 'Use toLocaleString, toFixed and padStart.',
        'PluralRules' => 'Compare the number with 1.',
        'RelativeTimeFormat' => 'Compute the difference and build the text.',
        'ListFormat' => 'Use join.',
        'DisplayNames' => 'Use a lookup object.',
        'Segmenter' => 'Use split or a regular expression.',
        'Locale' => 'Use locale tags as strings.',
        'DurationFormat' => 'Compute the parts and build the text.',
        'getCanonicalLocales' => 'Use the locale tags en-US, en-GB or en-CA.',
        'supportedValuesOf' => 'Use the IANA time zone names directly.',
    ];

    public static function install(Realm $realm): void
    {
        $intl = $realm->newObject();
        $intl->tag = 'Intl';
        $realm->intl = $intl;
        $realm->defineGlobal('Intl', $intl);

        $proto = $realm->newObject();
        $proto->tag = 'Intl.DateTimeFormat';
        $make = static function (Interpreter $in, array $args) use ($proto): JsDateTimeFormat {
            $locales = Args::at($args, 0);
            $locale = LocaleDateFormat::locale($in, $locales);
            if ($locale === null) {
                throw LocaleDateFormat::unsupportedLocale($in, $locales, 'Intl.DateTimeFormat');
            }
            $options = Args::at($args, 1);
            if ($options === null) {
                throw $in->error('TypeError', 'Intl.DateTimeFormat called on null or undefined');
            }
            $object = new JsDateTimeFormat($proto, LocaleDateFormat::create($in, $locale, $options, 'any', 'date'));
            // format is a getter that gives a bound function in JavaScript; here it is an own bound function.
            $object->setHidden('format', $in->realm->function('', 1, static fn (Interpreter $in, mixed $self, array $args): string => $object->formatter->format($in, self::time($in, Args::at($args, 0)))));

            return $object;
        };
        $constructor = $realm->function('DateTimeFormat', 0, static fn (Interpreter $in, mixed $self, array $args): JsDateTimeFormat => $make($in, $args), $make);
        $constructor->setHidden('prototype', $proto);
        $proto->setHidden('constructor', $constructor);
        $intl->setHidden('DateTimeFormat', $constructor);

        $realm->method($constructor, 'supportedLocalesOf', 1, static function (Interpreter $in, mixed $self, array $args): JsArray {
            $found = [];
            foreach (Locale::requested($in, Args::at($args, 0)) as $tag) {
                $locale = LocaleDateFormat::locale($in, $tag);
                if ($locale === null) {
                    throw LocaleDateFormat::unsupportedLocale($in, $tag, 'Intl.DateTimeFormat.supportedLocalesOf');
                }
                $found[$locale] = $locale;
            }

            return $in->realm->newArray(array_values($found));
        });

        $method = static function (string $name, int $arity, \Closure $body) use ($realm, $proto): void {
            $realm->method($proto, $name, $arity, static function (Interpreter $in, mixed $self, array $args) use ($name, $body): mixed {
                if (! $self instanceof JsDateTimeFormat) {
                    throw $in->error('TypeError', "Method Intl.DateTimeFormat.prototype.{$name} called on incompatible receiver ".$in->describeValue($self));
                }

                return $body($in, $self, $args);
            });
        };
        $method('formatToParts', 1, static function (Interpreter $in, JsDateTimeFormat $self, array $args): JsArray {
            $parts = [];
            foreach ($self->formatter->parts($in, self::time($in, Args::at($args, 0))) as [$type, $value]) {
                $parts[] = $in->realm->newObject(['type' => $type, 'value' => $value]);
            }

            return $in->realm->newArray($parts);
        });
        $method('resolvedOptions', 0, static function (Interpreter $in, JsDateTimeFormat $self, array $args): JsObject {
            $formatter = $self->formatter;

            return $in->realm->newObject(['locale' => $formatter->locale, 'calendar' => 'gregory', 'numberingSystem' => 'latn', 'timeZone' => $formatter->timeZone] + $formatter->resolvedFields());
        });
        foreach (['formatRange', 'formatRangeToParts'] as $name) {
            $method($name, 2, static fn (Interpreter $in, JsDateTimeFormat $self, array $args): never => throw ProgramFault::unsupported("Intl.DateTimeFormat.prototype.{$name}", $in->line(), 'Format both dates with format and join them.'));
        }
    }

    /** The time value of a format argument: now when it is undefined, else ToNumber. NaN is a RangeError. */
    private static function time(Interpreter $in, mixed $date): float
    {
        $time = match (true) {
            $date === JsUndefined::Value => $in->realm->clock->nowMs(),
            $date instanceof JsDate => $date->time,
            default => (float) $in->toNum($date),
        };
        if (is_nan($time) || abs($time) > 8.64e15) {
            throw $in->error('RangeError', 'Invalid time value');
        }

        return floor($time);
    }
}
