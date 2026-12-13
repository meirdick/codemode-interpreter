<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use ErrorException;

/**
 * The host settings that one run changes, and their restore. Each run
 * owns its own guard object, so nested runs (a tool that runs code mode
 * itself) restore in the right order.
 *
 * - PCRE limits: lowered for program patterns.
 * - An error handler: a PHP warning or notice that interpreter code raises
 *   becomes an internal error of the run. It never reaches the host's
 *   error output with a host path. Deprecations are dropped.
 * - The C library locale: LC_NUMERIC and LC_CTYPE are "C" for the run. A
 *   host locale with a comma decimal changes sprintf('%f') (toFixed), and
 *   LC_CTYPE changes ctype_* and PHP's PCRE tables for patterns without /u.
 *
 * During a tool call the guard is suspended: host code runs with the
 * host's own settings and error handler.
 */
final class HostGuard
{
    public const BACKTRACK_LIMIT = 1_000_000;

    public const RECURSION_LIMIT = 10_000;

    /** The locale categories that the run sets to "C". */
    private const LOCALE_CATEGORIES = [LC_NUMERIC, LC_CTYPE];

    /** @var array{0: string|false, 1: string|false, 2: string|false} */
    private array $host;

    /** @var array<int, string|false> the host's locale per category */
    private array $hostLocale = [];

    private bool $active = false;

    private function __construct()
    {
        $this->host = [ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit'), ini_get('pcre.jit')];
        foreach (self::LOCALE_CATEGORIES as $category) {
            $this->hostLocale[$category] = setlocale($category, '0');
        }
    }

    public static function enter(): self
    {
        $guard = new self;
        $guard->resume();

        return $guard;
    }

    /** Give the host its own settings back, for a tool call. */
    public function suspend(): void
    {
        if (! $this->active) {
            return;
        }
        restore_error_handler();
        [$backtrack, $recursion, $jit] = $this->host;
        if ($backtrack !== false) {
            ini_set('pcre.backtrack_limit', $backtrack);
        }
        if ($recursion !== false) {
            ini_set('pcre.recursion_limit', $recursion);
        }
        if ($jit !== false) {
            ini_set('pcre.jit', $jit);
        }
        foreach ($this->hostLocale as $category => $locale) {
            if ($locale !== false && $locale !== 'C') {
                setlocale($category, $locale);
            }
        }
        $this->active = false;
    }

    /** Apply the run's settings again after a tool call. */
    public function resume(): void
    {
        if ($this->active) {
            return;
        }
        ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);
        ini_set('pcre.recursion_limit', (string) self::RECURSION_LIMIT);
        foreach ($this->hostLocale as $category => $locale) {
            if ($locale !== 'C') {
                setlocale($category, 'C');
            }
        }
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
            if (($level & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
                return true;
            }

            throw new ErrorException($message, 0, $level, $file, $line);
        });
        $this->active = true;
    }

    public function leave(): void
    {
        $this->suspend();
    }
}
