<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Values\Teardown;
use CodeMode\Limits;

/**
 * Counts and caps the resources of one run: steps, wall time, memory, call
 * depth, tool calls and output. Each cap ends the run with a limit fault.
 *
 * The Meter exists before the parser runs, so parsing counts against the
 * time and memory limits too. Three inputs reach check():
 * - step() and steps(): one per evaluated node or built-in iteration.
 * - work(): bytes that a built-in or an operator reads or writes in one
 *   PHP call (a string scan, a copy). Large strings make one step slow,
 *   so work, not only steps, decides when the clock is read.
 * - tick(): one per syntax node that the parser builds.
 */
final class Meter
{
    /** Check time and memory once every this many steps. */
    private const CHECK_EVERY = 128;

    /** Check time and memory after this many bytes of work. */
    private const WORK_CHECK = 262_144;

    /** Estimated bytes of one array item or object property. */
    public const ITEM_BYTES = 64;

    /**
     * Estimated bytes of one item of a PHP list (a packed array): a zval of
     * 16 bytes, twice for the doubling of its storage. A value that the item
     * holds is counted when it is made.
     */
    public const LIST_ITEM_BYTES = 32;

    /**
     * Estimated bytes of one key in a key list (Object.keys, for...in): a
     * new string of 32 bytes and its list item. Measured: 49 bytes.
     */
    public const KEY_BYTES = 64;

    /**
     * Estimated bytes of one [key, value] pair of PHP (Object.entries,
     * spread, Object.assign): an array of 56 bytes, its 8 slots of 16
     * bytes and its list item. Measured: 233 bytes.
     */
    public const ENTRY_BYTES = 256;

    /** Nested calls before a RangeError, as V8's stack overflow. SPEC.md rule 8.7 asks for at least 1000. */
    public const MAX_CALL_DEPTH = 1100;

    /** The default step cap, a setting of this runner (rule 8.1). */
    public const DEFAULT_MAX_STEPS = 10_000_000;

    public int $steps = 0;

    public int $depth = 0;

    public int $toolCalls = 0;

    public int $outputBytes = 0;

    public int $peakBytes = 0;

    private int $work = 0;

    private int $ticks = 0;

    private float $deadline;

    /** hrtime in ms when the program started (rule 8.2), or when the Meter was made. */
    public float $startedMs;

    private readonly int $memoryBase;

    /** maxMemoryBytes, or less when PHP's memory_limit leaves less room (rule 8.6). */
    public readonly int $memoryCap;

    /** Room that the run leaves below PHP's memory_limit for the host and the end of the run. */
    private const HOST_HEADROOM = 24 * 1024 * 1024;

    /**
     * Room that the run leaves between the memory that PHP took from the
     * system (memory_get_usage(true)) and memory_limit: the allocations
     * between two checks, a new 2 MB chunk of the Zend allocator and the
     * end of the run.
     */
    private const SYSTEM_HEADROOM = 16 * 1024 * 1024;

    /** PHP's memory_limit in bytes when the Meter was made; 0 when there is no limit. */
    private readonly int $phpLimit;

    /** Makes the error of a call past MAX_CALL_DEPTH: a RangeError that the program can catch (rule 7.4). */
    public ?\Closure $onOverflow = null;

    public function __construct(public readonly Limits $limits, public readonly int $maxSteps = self::DEFAULT_MAX_STEPS)
    {
        $this->startedMs = hrtime(true) / 1e6;
        $this->deadline = $this->startedMs + $limits->timeoutMs;
        $this->memoryBase = memory_get_usage();
        $phpLimit = ini_parse_quantity((string) ini_get('memory_limit'));
        $this->phpLimit = max(0, $phpLimit);
        $this->memoryCap = $phpLimit <= 0
            ? $limits->maxMemoryBytes
            // The memory in use, not the memory that PHP took from the system: freed blocks of an
            // earlier run stay with PHP and would make the cap smaller for no reason (F14).
            : max(0, min($limits->maxMemoryBytes, $phpLimit - $this->memoryBase - self::HOST_HEADROOM));
    }

    /** The program starts now: timeoutMs counts from here (rule 8.2). */
    public function start(): void
    {
        $this->startedMs = hrtime(true) / 1e6;
        $this->deadline = $this->startedMs + $this->limits->timeoutMs;
    }

    /** Milliseconds since the program start. */
    public function elapsedMs(): float
    {
        return hrtime(true) / 1e6 - $this->startedMs;
    }

    public function pastDeadline(): bool
    {
        return hrtime(true) / 1e6 > $this->deadline;
    }

    public function timeFault(): ProgramFault
    {
        return ProgramFault::limitOf('limitTime', ['n' => $this->limits->timeoutMs]);
    }

    public function step(): void
    {
        if (++$this->steps > $this->maxSteps) {
            $this->stepsExceeded();
        }
        if ($this->steps % self::CHECK_EVERY === 0) {
            $this->check();
        }
    }

    /** Count the iterations of a loop inside a built-in, before the loop runs. */
    public function steps(int|float $count): void
    {
        if ($count <= 0) {
            return;
        }
        if ($this->steps + $count > $this->maxSteps) {
            $this->steps = $this->maxSteps + 1;
            $this->stepsExceeded();
        }
        $before = intdiv($this->steps, self::CHECK_EVERY);
        $this->steps += (int) $count;
        if (intdiv($this->steps, self::CHECK_EVERY) !== $before) {
            $this->check();
        }
    }

    /** Count bytes that one PHP call reads or writes. Reads the clock after enough work. */
    public function work(int $bytes): void
    {
        $this->work += $bytes;
        if ($this->work >= self::WORK_CHECK) {
            $this->work = 0;
            $this->check();
        }
    }

    /**
     * Before one PHP or ICU call that cannot be stopped inside: a limit
     * fault now when the call, at a low estimate of its cost per byte, would
     * end after the time limit. The work still counts as work().
     */
    public function ahead(int $bytes, float $nanosecondsPerByte): void
    {
        if ($bytes >= self::WORK_CHECK && hrtime(true) / 1e6 + $bytes * $nanosecondsPerByte / 1e6 > $this->deadline) {
            $this->check();
            throw $this->timeFault();
        }
        $this->work($bytes);
    }

    /** One syntax node built by the parser. */
    public function tick(): void
    {
        if (++$this->ticks % self::CHECK_EVERY === 0) {
            $this->check();
        }
    }

    public function check(): void
    {
        if (hrtime(true) / 1e6 > $this->deadline) {
            throw $this->timeFault();
        }
        Teardown::drain();
        $this->reserve(0);
    }

    /** Fail before an allocation of this many bytes would pass the memory limit. */
    public function reserve(int|float $bytes): void
    {
        if ($this->measure() + $bytes > $this->memoryCap) {
            throw ProgramFault::limitOf('limitMemory', ['n' => $this->memoryCap]);
        }
        if ($this->phpLimit > 0 && memory_get_usage(true) + $bytes > $this->phpLimit - self::SYSTEM_HEADROOM) {
            $this->systemMemoryLeft($bytes);
        }
    }

    /**
     * Rule 8.6: the host process must not die. PHP checks memory_limit
     * against the memory that it took from the system, not against the
     * memory in use, and the two can differ by a factor of 2: a string of
     * 1 to 2 MB takes a full 2 MB chunk of the Zend allocator. So a run
     * far below its cap (memory in use) can still end the host with a fatal
     * error. Before it does, this ends the run with limit. PHP itself frees
     * its caches before that fatal error, so this does it first too
     * (gc_mem_caches()); then only real growth counts. The message names
     * the memory that the run had when it stopped, as the cap in use.
     */
    private function systemMemoryLeft(int|float $bytes): void
    {
        gc_mem_caches();
        if (memory_get_usage(true) + $bytes > $this->phpLimit - self::SYSTEM_HEADROOM) {
            throw ProgramFault::limitOf('limitMemory', ['n' => max(0, min($this->memoryCap, $this->measure()))]);
        }
    }

    /**
     * A list grows to $count items. PHP doubles an array's storage at each
     * power of two; at large sizes the Meter checks the next block first.
     */
    public function grow(int $count): void
    {
        if ($count >= 65_536 && ($count & ($count - 1)) === 0) {
            $this->reserve($count * 32);
        }
    }

    /**
     * Bytes that one native call (a PCRE match) can still take: below the
     * cap of the run and below PHP's memory_limit less SYSTEM_HEADROOM.
     */
    public function room(): int
    {
        $room = $this->memoryCap - $this->measure();
        if ($this->phpLimit > 0) {
            $room = min($room, $this->phpLimit - self::SYSTEM_HEADROOM - memory_get_usage(true));
        }

        return max(0, $room);
    }

    /** Memory used since the run started; updates the peak. */
    public function measure(): int
    {
        $used = memory_get_usage() - $this->memoryBase;
        if ($used > $this->peakBytes) {
            $this->peakBytes = $used;
        }

        return $used;
    }

    public function enter(): void
    {
        if (++$this->depth > self::MAX_CALL_DEPTH) {
            $this->depth--;
            if ($this->onOverflow !== null) {
                throw ($this->onOverflow)();
            }

            throw ProgramFault::limitOf('limitEngine', ['text' => 'RangeError: Maximum call stack size exceeded']);
        }
    }

    public function leave(): void
    {
        $this->depth--;
    }


    /** Output bytes still free under maxOutputBytes. */
    public function outputLeft(): int
    {
        return max(0, $this->limits->maxOutputBytes - $this->outputBytes);
    }

    public function output(int $bytes): void
    {
        $this->outputBytes += $bytes;
        if ($this->outputBytes > $this->limits->maxOutputBytes) {
            $this->outputExceeded();
        }
    }

    public function outputExceeded(): never
    {
        throw ProgramFault::limitOf('limitOutput', ['n' => $this->limits->maxOutputBytes]);
    }

    private function stepsExceeded(): never
    {
        throw ProgramFault::limit("Step limit exceeded: the run took more than {$this->maxSteps} steps.");
    }
}
