<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use ErrorException;

/**
 * The only place that calls preg_* with program patterns. Patterns come
 * from RegExpTranslator. The PCRE limits are set by HostGuard for the run.
 * A PCRE failure ends the run with a clear message that shows the
 * program's own pattern.
 *
 * PHP cannot stop one preg_match call, so search() keeps the cost of each
 * call small (rules 8.3 and 8.6):
 * - Memory: each pattern starts with (*LIMIT_HEAP=n). PCRE keeps one
 *   frame for each backtracking level, and a frame holds all groups: 10000
 *   levels of a pattern with 8000 groups take 1.3 GB. PCRE 10.42 and later
 *   (PHP 8.3 and later) takes the frames from PHP's memory_limit, older
 *   PCRE takes them from the system. n is at most half of the memory that
 *   the run has left.
 * - Time: one call tries each start position, and the work at one start
 *   position that reads the rest of the subject is not counted by a PCRE
 *   limit. So on a long subject one call tries only a window of start
 *   positions (\G, a lazy skip and \K give the same first match as one
 *   plain call), and the clock is read between calls. The longer the
 *   subject, the smaller the window.
 * - A pattern that reads the subject again at one start position (a
 *   lookaround with an unbounded quantifier, or a backreference) gets a
 *   lower match limit, (*LIMIT_MATCH=n), on a long subject: each PCRE step
 *   can then read the whole subject.
 */
final class Pcre
{
    /** Cost kinds of a pattern (RegExpBuiltins::costKind). */
    public const PLAIN = 0;

    public const QUANTIFIED = 1;

    public const RESCANS = 2;

    /** The depth limit for a retry without JIT, after the JIT stack ran out. */
    private const RETRY_DEPTH_LIMIT = 100_000;

    /** Up to this many bytes after the offset, one plain call: the worst case is small. */
    private const WINDOW_FROM = 256;

    /** Estimated character steps of one call: about 50 to 200 ms. */
    private const CALL_STEPS = 50_000_000;

    /** The most start positions in one call. */
    private const MAX_WINDOW = 32_768;

    /** The lowest match limit of a pattern that reads the subject again. */
    private const MIN_RESCAN_LIMIT = 16;

    /** The lowest frame memory of one match, in KiB: 10000 levels of a pattern with about 100 groups. */
    private const MIN_HEAP_KIB = 2048;

    /** The most patterns in $variants before it is cleared. */
    private const MAX_VARIANTS = 256;

    /** @var array<string, array<string, string>> patterns with limits and windows, by base pattern */
    private static array $variants = [];

    /** @var (\Closure(int, string, string=, int=): bool)|null the warning handler of one preg_match call */
    private static ?\Closure $jitQuiet = null;

    public static function compiles(string $pcre): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match($pcre, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * One match at or after a byte offset, with byte offsets of groups. A
     * sticky match ($anchored) tries the offset only. $kind is the cost
     * kind of the pattern: PLAIN, QUANTIFIED or RESCANS. $lead is an ASCII
     * byte that each match starts with, or null: a window then starts at
     * the next such byte (strpos), as PCRE's own start search does.
     *
     * @return array<int|string, array{0: string|null, 1: int}>|null
     */
    public static function search(Meter $meter, string $pcre, string $subject, int $offset, bool $anchored, int $kind, string $shown, ?string $lead = null): ?array
    {
        $heap = self::heapKiB($meter);
        $length = strlen($subject);
        $left = $length - $offset;
        $rescans = $kind === self::RESCANS;
        if ($anchored || $kind === self::PLAIN || $left <= self::WINDOW_FROM) {
            $limit = $rescans ? self::rescanLimit($left) : 0;
            [$found, $match, $error] = self::exec(self::variant($pcre, $heap, $limit, $anchored ? 1 : 0), $subject, $offset);
            if ($error !== PREG_NO_ERROR) {
                throw self::fault($error, $pcre, $shown, $heap, $limit);
            }

            return $found === 1 ? $match : null;
        }
        $ascii = Utf16::kind($subject) === 0;
        $position = $offset;
        while (true) {
            if ($lead !== null) {
                $next = strpos($subject, $lead, $position);
                if ($next === false) {
                    return null;
                }
                $position = $next;
            }
            $left = $length - $position;
            $window = self::window($left);
            $limit = $rescans ? self::rescanLimit($left) : 0;
            if ($limit > 0) {
                // A few PCRE steps for each start position, so a window seldom needs one call per position.
                $window = min($window, max(1, $limit >> 2));
            }
            [$found, $match, $error] = self::exec(self::variant($pcre, $heap, $limit, $window), $subject, $position);
            if ($error !== PREG_NO_ERROR) {
                if ($window === 1 || ($error !== PREG_BACKTRACK_LIMIT_ERROR && $error !== PREG_RECURSION_LIMIT_ERROR)) {
                    throw self::fault($error, $pcre, $shown, $heap, $limit);
                }
                // All start positions of a window share one match limit. In one plain call
                // each start position has its own, so try them one at a time.
                [$found, $match] = self::oneByOne($meter, $pcre, $subject, $position, $window, $heap, $limit, $shown);
            }
            if ($found === 1) {
                return $match;
            }
            $advance = $window;
            $span = $ascii ? min($window, $left) : self::charCount($subject, $position, $window, $advance);
            if ($span < $window) {
                return null;
            }
            $position += $advance;
            $meter->check();
        }
    }

    /**
     * One match at or after a byte offset, in one call.
     *
     * @return array<int|string, array{0: string|null, 1: int}>|null
     */
    public static function matchAt(string $pcre, string $subject, int $offset, string $shown = '', int $heapKiB = 0, int $matchLimit = 0): ?array
    {
        [$found, $match, $error] = self::exec(self::variant($pcre, $heapKiB, $matchLimit, 0), $subject, $offset);
        if ($error !== PREG_NO_ERROR) {
            throw self::fault($error, $pcre, $shown, $heapKiB, $matchLimit);
        }

        return $found === 1 ? $match : null;
    }

    /**
     * The start positions of one window, each in its own anchored call.
     *
     * @return array{0: int, 1: array<int|string, array{0: string|null, 1: int}>|null}
     */
    private static function oneByOne(Meter $meter, string $pcre, string $subject, int $position, int $window, int $heap, int $limit, string $shown): array
    {
        $length = strlen($subject);
        $anchored = self::variant($pcre, $heap, $limit, 1);
        for ($i = 0; $i < $window && $position <= $length; $i++) {
            [$found, $match, $error] = self::exec($anchored, $subject, $position);
            if ($error !== PREG_NO_ERROR) {
                throw self::fault($error, $pcre, $shown, $heap, $limit);
            }
            if ($found === 1) {
                return [1, $match];
            }
            if ($meter->pastDeadline()) {
                throw $meter->timeFault();
            }
            $position += self::charLength($subject, $position);
        }

        return [0, null];
    }

    /**
     * One preg_match call. After the JIT stack ran out, one retry without JIT.
     *
     * @return array{0: int|false, 1: array<int|string, array{0: string|null, 1: int}>, 2: int}
     */
    private static function exec(string $pcre, string $subject, int $offset): array
    {
        $found = self::match($pcre, $subject, $offset, $match);
        if (preg_last_error() === PREG_JIT_STACKLIMIT_ERROR) {
            // The JIT stack is small. The interpreter of PCRE keeps its
            // frames on the heap and matches the same pattern with a
            // depth limit. (*NO_JIT) gives a new cache entry without JIT.
            $plain = $pcre[0].'(*NO_JIT)'.substr($pcre, 1);
            $found = self::withoutJit(static function () use ($plain, $subject, $offset, &$match): int|false {
                return preg_match($plain, $subject, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset);
            });
        }

        return [$found, $match, preg_last_error()];
    }

    /**
     * preg_match that does not stop on a JIT warning. PCRE cannot compile
     * each pattern with its JIT: a pattern with some thousand groups gives
     * "Allocation of JIT memory failed" (PCRE 10.44) or "JIT compilation
     * failed" (PCRE 10.47). PHP then gives a warning and matches without
     * JIT, with the same result. The handler of a run (HostGuard) throws on
     * each warning, so without this the run ended with unsupported.
     *
     * @param  array<int|string, array{0: string|null, 1: int}>|null  $match
     */
    private static function match(string $pcre, string $subject, int $offset, ?array &$match): int|false
    {
        set_error_handler(self::$jitQuiet ??= static function (int $level, string $message, string $file = '', int $line = 0): bool {
            if (str_contains($message, 'JIT')) {
                return true;
            }
            if (($level & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
                return true;
            }

            throw new ErrorException($message, 0, $level, $file, $line);
        });
        try {
            return preg_match($pcre, $subject, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset);
        } finally {
            restore_error_handler();
        }
    }

    /** @param  \Closure(): (int|false)  $match */
    private static function withoutJit(\Closure $match): int|false
    {
        $jit = ini_get('pcre.jit');
        $depth = ini_get('pcre.recursion_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.recursion_limit', (string) self::RETRY_DEPTH_LIMIT);
        try {
            return $match();
        } finally {
            ini_set('pcre.jit', $jit === false ? '1' : $jit);
            ini_set('pcre.recursion_limit', $depth === false ? (string) HostGuard::RECURSION_LIMIT : $depth);
        }
    }

    /**
     * The pattern with limits, and with a window when $window > 0 (1: the
     * offset only). Kept, so that PHP's PCRE cache finds the same string.
     */
    private static function variant(string $pcre, int $heapKiB, int $matchLimit, int $window): string
    {
        $key = $heapKiB.':'.$matchLimit.':'.$window;
        if (isset(self::$variants[$pcre][$key])) {
            return self::$variants[$pcre][$key];
        }
        if (count(self::$variants) >= self::MAX_VARIANTS) {
            self::$variants = [];
        }
        $pattern = match (true) {
            $window === 1 => $pcre.'A',
            $window > 1 => self::windowed($pcre, $window),
            default => $pcre,
        };

        return self::$variants[$pcre][$key] = self::limited($pattern, $heapKiB, $matchLimit);
    }

    /** The pattern with its own limits first. PCRE reads (*LIMIT_...) only at the start, and only to lower a limit. */
    private static function limited(string $pcre, int $heapKiB, int $matchLimit): string
    {
        $head = ($heapKiB > 0 ? '(*LIMIT_HEAP='.$heapKiB.')' : '').($matchLimit > 0 ? '(*LIMIT_MATCH='.$matchLimit.')' : '');

        return $head === '' ? $pcre : $pcre[0].$head.substr($pcre, 1);
    }

    /**
     * The pattern that tries $window start positions from the offset, in
     * order: \G anchors at the offset, a lazy skip of 0 to $window - 1
     * characters selects the start, \K makes it the start of the match.
     * The translator puts (*UTF) and (?r) first; they stay first.
     */
    private static function windowed(string $pcre, int $window): string
    {
        $end = (int) strrpos($pcre, '/');
        $inner = substr($pcre, 1, $end - 1);
        $head = str_starts_with($inner, '(*UTF)(?r)') ? 10 : (str_starts_with($inner, '(*UTF)') ? 6 : 0);

        return '/'.substr($inner, 0, $head).'\G[\s\S]{0,'.($window - 1).'}?\K(?:'.substr($inner, $head).')/'.substr($pcre, $end + 1);
    }

    /** Start positions in one call, for this many bytes after the first: a power of 2, so few patterns go to PHP's cache. */
    private static function window(int $left): int
    {
        return self::floorPow2(min(self::MAX_WINDOW, intdiv(self::CALL_STEPS, max(1, $left))));
    }

    /** The match limit of a pattern that reads the subject again; 0 keeps the limit of the run. */
    private static function rescanLimit(int $left): int
    {
        $limit = self::floorPow2(max(self::MIN_RESCAN_LIMIT, intdiv(self::CALL_STEPS, max(1, $left))));

        return $limit >= HostGuard::BACKTRACK_LIMIT ? 0 : $limit;
    }

    /**
     * The frame memory of one match in KiB: half of the room, rounded down
     * to a power of 2. PCRE doubles the frames when it needs more, and holds
     * the old and the new frames for a moment: 1.5 times the limit.
     */
    private static function heapKiB(Meter $meter): int
    {
        return max(self::MIN_HEAP_KIB, self::floorPow2(intdiv($meter->room(), 2048)));
    }

    private static function floorPow2(int $value): int
    {
        return $value < 2 ? 1 : 1 << (strlen(decbin($value)) - 1);
    }

    /** Characters from a byte offset, at most $most; their bytes go to $bytes. */
    private static function charCount(string $subject, int $offset, int $most, int &$bytes): int
    {
        $chunk = mb_substr(substr($subject, $offset, 4 * $most), 0, $most, 'UTF-8');
        $bytes = strlen($chunk);

        return mb_strlen($chunk, 'UTF-8');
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

    private static function fault(int $error, string $pcre, string $shown, int $heapKiB, int $matchLimit): ProgramFault
    {
        if ($shown === '') {
            $shown = '/'.substr($pcre, 1, (int) strrpos($pcre, '/') - 1).'/';
        }
        $shown = Text::cut($shown, 200);
        // Rule 8.8: an internal cap of this runtime ends the run with limit. The message names the cap (F15).
        $reason = match ($error) {
            PREG_BACKTRACK_LIMIT_ERROR => 'passed the backtracking cap of this runtime ('.($matchLimit > 0 ? $matchLimit : (int) ini_get('pcre.backtrack_limit')).' steps)',
            PREG_RECURSION_LIMIT_ERROR => 'passed the recursion cap of this runtime ('.(int) ini_get('pcre.recursion_limit').' levels)',
            PREG_JIT_STACKLIMIT_ERROR => 'passed the JIT stack cap of PCRE',
            // PHP gives the heap limit error of PCRE as an internal error.
            PREG_INTERNAL_ERROR => $heapKiB > 0
                ? 'passed the memory cap of this runtime for one match ('.$heapKiB.' KiB)'
                : 'failed in PCRE ('.preg_last_error_msg().')',
            default => 'failed in PCRE ('.preg_last_error_msg().')',
        };

        return ProgramFault::limit("Engine limit exceeded: the regular expression {$shown} {$reason}.");
    }
}
