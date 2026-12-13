<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use Collator;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Text;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * Locale-aware compare. With the intl extension the ICU Collator gives the
 * same order as node (both use ICU and CLDR). Without intl, AsciiCollation
 * gives the same order for printable ASCII text in an English locale; other
 * text or locales are an unsupported fault, never a guessed order.
 */
final class Locale
{
    /** @var array<string, Collator> */
    private static array $collators = [];

    /** Most cached ICU objects per kind. The caches live as long as the PHP process, so they are bounded. */
    public const CACHE_SIZE = 64;

    /**
     * Tests set this to run the paths for a host without the intl extension
     * on a host that has it. A program cannot reach it.
     *
     * @internal
     */
    public static bool $withoutIntl = false;

    /** True when the intl extension is loaded (and a test does not turn it off). */
    public static function intl(): bool
    {
        return ! self::$withoutIntl && class_exists(Collator::class) && class_exists(\NumberFormatter::class);
    }

    /** Most tags in a locales argument. A longer list is an unsupported fault. */
    private const MAX_TAGS = 16;

    /**
     * The tags of a locales argument, as CanonicalizeLocaleList reads them:
     * undefined gives none, a string gives one, null is a TypeError, an
     * array or an array-like object gives its items in order (each must be
     * a string or an object), and another primitive gives none. Each tag
     * must be a valid language tag, else a RangeError as in node. Doubles
     * (same tag in another case) are dropped.
     *
     * @return list<string>
     */
    public static function requested(Interpreter $in, mixed $locales): array
    {
        self::check($in, $locales);
        if ($locales === JsUndefined::Value) {
            return [];
        }
        if ($locales === null) {
            throw $in->error('TypeError', 'Cannot convert undefined or null to object');
        }
        if (is_string($locales)) {
            $items = [$locales];
        } elseif ($locales instanceof JsObject) {
            if ($locales instanceof JsArray) {
                $length = $locales->length;
            } else {
                $number = $in->toNum($in->getProperty($locales, 'length'));
                $length = is_nan((float) $number) || $number <= 0 ? 0 : (float) floor($number);
            }
            if ($length > self::MAX_TAGS) {
                throw ProgramFault::unsupported('A list of more than '.self::MAX_TAGS.' locales', $in->line(), 'Pass one locale tag.');
            }
            $items = [];
            for ($k = 0; $k < $length; $k++) {
                $present = $locales instanceof JsArray ? array_key_exists($k, $locales->items) || $locales->has($k) : $locales->has($k);
                if (! $present) {
                    continue;
                }
                $item = $locales instanceof JsArray && array_key_exists($k, $locales->items) ? $locales->items[$k] : $in->getProperty($locales, $k);
                if (! is_string($item) && ! $item instanceof JsObject) {
                    throw $in->error('TypeError', 'Language ID should be string or object.');
                }
                $items[] = $in->toStr($item);
            }
        } else {
            return [];
        }
        $tags = [];
        foreach ($items as $tag) {
            $valid = self::validTag($tag);
            if ($valid === null) {
                throw ProgramFault::unsupported('A language tag with a -t- extension or of more than 1000 characters', $in->line(), 'Pass a plain locale tag such as en-US.');
            }
            if (! $valid) {
                throw $in->error('RangeError', 'Invalid language tag: '.$tag);
            }
            $tags[strtolower($tag)] ??= $tag;
        }

        return array_values($tags);
    }

    /**
     * SPEC.md rule 13.9: each locale of a locales argument must be one of
     * Profile::LOCALES, in any case, else the run ends with unsupported.
     * As in the reference: a list is an array; an item that is neither a
     * string nor an object is skipped (the API throws its own TypeError).
     */
    public static function check(Interpreter $in, mixed $locales): void
    {
        if ($locales === JsUndefined::Value) {
            return;
        }
        $list = $locales instanceof JsArray ? $in->listOf($locales) : [$locales];
        foreach ($list as $item) {
            if (! is_string($item) && ! $item instanceof JsObject) {
                continue;
            }
            $tag = $in->toStr($item);
            if (! \CodeMode\Profile::acceptsLocale($tag)) {
                throw ProgramFault::fixed('locale', ['locale' => \CodeMode\Interpreter\Runtime\Utf16::toHost($tag)]);
            }
        }
    }

    /**
     * A structurally valid Unicode BCP 47 locale id, as ECMA-402
     * IsStructurallyValidLanguageTag checks it: language, script, region,
     * variants (no double), extensions (no double singleton) and a private
     * use part. Null when this runtime cannot tell: a tag with a -t-
     * extension (its grammar is not checked here) or a very long tag.
     */
    public static function validTag(string $tag): ?bool
    {
        if (strlen($tag) > 1000 || preg_match('/-t-/i', $tag) === 1) {
            return null;
        }
        if (preg_match('/^[a-z]{2,3}(?:-[a-z]{4})?(?:-(?:[a-z]{2}|\d{3}))?((?:-(?:[a-z0-9]{5,8}|\d[a-z0-9]{3}))*)((?:-[0-9a-wyz](?:-[a-z0-9]{2,8})+)*)(?:-x(?:-[a-z0-9]{1,8})+)?$|^[a-z]{5,8}(?:-[a-z]{4})?(?:-(?:[a-z]{2}|\d{3}))?((?:-(?:[a-z0-9]{5,8}|\d[a-z0-9]{3}))*)((?:-[0-9a-wyz](?:-[a-z0-9]{2,8})+)*)(?:-x(?:-[a-z0-9]{1,8})+)?$/i', $tag, $m) !== 1) {
            return false;
        }
        $variants = strtolower(($m[1] ?? '').($m[3] ?? ''));
        $extensions = strtolower(($m[2] ?? '').($m[4] ?? ''));
        $list = array_values(array_filter(explode('-', $variants)));
        if (count($list) !== count(array_unique($list))) {
            return false;
        }
        $singletons = [];
        foreach (explode('-', $extensions) as $subtag) {
            if (strlen($subtag) === 1) {
                if (isset($singletons[$subtag])) {
                    return false;
                }
                $singletons[$subtag] = true;
            }
        }

        return ! isset($singletons['u']) || self::validUnicodeExtension($extensions);
    }

    /** The -u- extension: attributes (3 to 8), then keys (2) each with types (3 to 8). */
    private static function validUnicodeExtension(string $extensions): bool
    {
        preg_match('/(?:^|-)u((?:-[a-z0-9]{2,8})+?)(?=-[0-9a-z]-|$)/', $extensions, $m);
        $keys = false;
        $seen = [];
        foreach (array_values(array_filter(explode('-', $m[1] ?? ''))) as $subtag) {
            if (strlen($subtag) === 2) {
                if (preg_match('/^[a-z0-9][a-z]$/', $subtag) !== 1) {
                    return false;
                }
                $keys = true;
                $seen[$subtag] = true;
            } elseif ($keys && strlen($subtag) < 3) {
                return false;
            }
        }

        return true;
    }

    /**
     * True for an English tag with no script, variant or extension: en, or
     * en with a region (en-US, en-GB, en-001). Without intl, these are the
     * tags that localeCompare and toLocaleString follow.
     */
    public static function plainEnglish(string $tag): bool
    {
        return preg_match('/^en(?:-(?:[a-z]{2}|\d{3}))?$/i', $tag) === 1;
    }

    /** True when a tag has an extension (-u-, -t-, ...) or a private use part. */
    public static function hasExtension(string $tag): bool
    {
        return preg_match('/-[0-9a-z]-/i', $tag) === 1;
    }

    public static function compare(Interpreter $in, string $a, string $b, mixed $locales, mixed $options): int
    {
        $get = static fn (string $key): mixed => $options instanceof JsObject ? $options->get($key) : JsUndefined::Value;
        $numeric = Conv::truthy($get('numeric'));
        $sensitivity = $get('sensitivity');
        $sensitivity = is_string($sensitivity) ? $sensitivity : 'variant';
        $punctuation = Conv::truthy($get('ignorePunctuation'));
        $caseFirst = $get('caseFirst');
        $tags = self::requested($in, $locales);
        $tag = $tags[0] ?? 'en';
        if (! self::intl()) {
            $advice = 'Without the intl extension, localeCompare orders printable ASCII text in English only. Compare with < and > for other text.';
            if (! self::plainEnglish($tag)) {
                throw ProgramFault::unsupported('localeCompare with the locale '.Text::cut($tag, 40), $in->line(), $advice);
            }
            if (! AsciiCollation::covers($a) || ! AsciiCollation::covers($b)) {
                throw ProgramFault::unsupported('localeCompare of text outside printable ASCII', $in->line(), $advice);
            }
            foreach (['usage' => 'sort', 'collation' => 'default'] as $name => $plain) {
                $value = $get($name);
                if ($value !== JsUndefined::Value && $in->toStr($value) !== $plain) {
                    throw ProgramFault::unsupported("localeCompare with the option {$name}", $in->line(), $advice);
                }
            }

            return AsciiCollation::compare($a, $b, $sensitivity, $numeric, $punctuation, $caseFirst === 'upper', $in->meter);
        }
        if (count($tags) > 1 && ! self::plainEnglish($tag)) {
            // node takes the first tag that its ICU has; PHP's ICU can have another set.
            throw ProgramFault::unsupported('localeCompare with a list of locales that does not start with an English tag', $in->line(), 'Pass one locale tag.');
        }
        $id = str_replace('-', '_', $tag);
        $key = implode('|', [$id, $numeric ? 1 : 0, $sensitivity, $punctuation ? 1 : 0, is_string($caseFirst) ? $caseFirst : '']);
        if (! isset(self::$collators[$key]) && count(self::$collators) >= self::CACHE_SIZE) {
            self::$collators = [];
        }
        $collator = self::$collators[$key] ??= self::collator($id, $numeric, $sensitivity, $punctuation, is_string($caseFirst) ? $caseFirst : '');
        // One ICU call; a numeric compare of long digit runs takes about 20 ns a byte.
        $in->meter->ahead(strlen($a) + strlen($b), 5);
        $order = $collator->compare($a, $b);

        return $order === false ? strcmp($a, $b) <=> 0 : $order;
    }

    private static function collator(string $id, bool $numeric, string $sensitivity, bool $punctuation, string $caseFirst): Collator
    {
        $collator = new Collator($id);
        $collator->setStrength(match ($sensitivity) {
            'base', 'case' => Collator::PRIMARY,
            'accent' => Collator::SECONDARY,
            default => Collator::TERTIARY,
        });
        if ($sensitivity === 'case') {
            $collator->setAttribute(Collator::CASE_LEVEL, Collator::ON);
        }
        if ($numeric) {
            $collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
        }
        if ($punctuation) {
            $collator->setAttribute(Collator::ALTERNATE_HANDLING, Collator::SHIFTED);
        }
        if ($caseFirst === 'upper' || $caseFirst === 'lower') {
            $collator->setAttribute(Collator::CASE_FIRST, $caseFirst === 'upper' ? Collator::UPPER_FIRST : Collator::LOWER_FIRST);
        }

        return $collator;
    }
}
