<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use Closure;

/**
 * V8's TimSort (third_party/v8/builtins/array-sort.tq), line for line: the
 * same runs, binary insertion, merge order and galloping, so the
 * comparator gets the same calls in the same order as in node, also when
 * it is not consistent (SPEC.md rule 13.10).
 */
final class TimSort
{
    private const MIN_GALLOP_WINS = 7;

    /** @var list<mixed> */
    private array $work;

    private int $minGallop = self::MIN_GALLOP_WINS;

    /** @var list<array{0: int, 1: int}> pending runs: base and length */
    private array $runs = [];

    /**
     * @param  Closure(mixed, mixed): (int|float)  $compare  below 0 when the first value sorts first
     * @param  Closure(int): void  $reserve  called with the item count before a temporary copy
     */
    private function __construct(private readonly Closure $compare, private readonly Closure $reserve) {}

    /**
     * @param  list<mixed>  $values
     * @param  Closure(mixed, mixed): (int|float)  $compare
     * @param  Closure(int): void  $reserve
     * @param  bool  $small  Array.prototype.sort: below 8 values, one binary insertion sort (toSorted always runs TimSort)
     * @return list<mixed>
     */
    public static function sort(array $values, Closure $compare, Closure $reserve, bool $small = false): array
    {
        $length = count($values);
        if ($length < 2) {
            return $values;
        }
        $state = new self($compare, $reserve);
        $state->work = $values;
        if ($small && $length < 8) {
            $state->binaryInsertionSort(0, 0, $length);

            return $state->work;
        }
        $remaining = $length;
        $low = 0;
        $minRun = self::minRunLength($remaining);
        while ($remaining !== 0) {
            $run = $state->countAndMakeRun($low, $low + $remaining);
            if ($run < $minRun) {
                $forced = min($minRun, $remaining);
                $state->binaryInsertionSort($low, $low + $run, $low + $forced);
                $run = $forced;
            }
            $state->runs[] = [$low, $run];
            $state->mergeCollapse();
            $low += $run;
            $remaining -= $run;
        }
        $state->mergeForceCollapse();

        return $state->work;
    }

    private static function minRunLength(int $n): int
    {
        $r = 0;
        while ($n >= 64) {
            $r |= $n & 1;
            $n >>= 1;
        }

        return $n + $r;
    }

    private function order(mixed $a, mixed $b): int|float
    {
        return ($this->compare)($a, $b);
    }

    private function countAndMakeRun(int $lowArg, int $high): int
    {
        $low = $lowArg + 1;
        if ($low === $high) {
            return 1;
        }
        $runLength = 2;
        $previous = $this->work[$low];
        $descending = $this->order($previous, $this->work[$low - 1]) < 0;
        for ($i = $low + 1; $i < $high; $i++) {
            $current = $this->work[$i];
            $order = $this->order($current, $previous);
            if ($descending ? $order >= 0 : $order < 0) {
                break;
            }
            $previous = $current;
            $runLength++;
        }
        if ($descending) {
            for ($from = $lowArg, $to = $lowArg + $runLength - 1; $from < $to; $from++, $to--) {
                [$this->work[$from], $this->work[$to]] = [$this->work[$to], $this->work[$from]];
            }
        }

        return $runLength;
    }

    private function binaryInsertionSort(int $low, int $startArg, int $high): void
    {
        $start = $low === $startArg ? $startArg + 1 : $startArg;
        for (; $start < $high; $start++) {
            $left = $low;
            $right = $start;
            $pivot = $this->work[$start];
            while ($left < $right) {
                $mid = $left + (($right - $left) >> 1);
                if ($this->order($pivot, $this->work[$mid]) < 0) {
                    $right = $mid;
                } else {
                    $left = $mid + 1;
                }
            }
            for ($p = $start; $p > $left; $p--) {
                $this->work[$p] = $this->work[$p - 1];
            }
            $this->work[$left] = $pivot;
        }
    }

    private function invariant(int $n): bool
    {
        if ($n < 2) {
            return true;
        }

        return $this->runs[$n - 2][1] > $this->runs[$n - 1][1] + $this->runs[$n][1];
    }

    private function mergeCollapse(): void
    {
        while (count($this->runs) > 1) {
            $n = count($this->runs) - 2;
            if (! $this->invariant($n + 1) || ! $this->invariant($n)) {
                if ($this->runs[$n - 1][1] < $this->runs[$n + 1][1]) {
                    $n--;
                }
                $this->mergeAt($n);
            } elseif ($this->runs[$n][1] <= $this->runs[$n + 1][1]) {
                $this->mergeAt($n);
            } else {
                break;
            }
        }
    }

    private function mergeForceCollapse(): void
    {
        while (count($this->runs) > 1) {
            $n = count($this->runs) - 2;
            if ($n > 0 && $this->runs[$n - 1][1] < $this->runs[$n + 1][1]) {
                $n--;
            }
            $this->mergeAt($n);
        }
    }

    private function mergeAt(int $i): void
    {
        [$baseA, $lengthA] = $this->runs[$i];
        [$baseB, $lengthB] = $this->runs[$i + 1];
        $this->runs[$i] = [$baseA, $lengthA + $lengthB];
        array_splice($this->runs, $i + 1, 1);

        $k = $this->gallopRight($this->work, $this->work[$baseB], $baseA, $lengthA, 0);
        $baseA += $k;
        $lengthA -= $k;
        if ($lengthA === 0) {
            return;
        }
        $lengthB = $this->gallopLeft($this->work, $this->work[$baseA + $lengthA - 1], $baseB, $lengthB, $lengthB - 1);
        if ($lengthB === 0) {
            return;
        }
        if ($lengthA <= $lengthB) {
            $this->mergeLow($baseA, $lengthA, $baseB, $lengthB);
        } else {
            $this->mergeHigh($baseA, $lengthA, $baseB, $lengthB);
        }
    }

    /**
     * The leftmost position in a sorted range where key can go: a[pos - 1] < key <= a[pos].
     *
     * @param  list<mixed>  $array
     */
    private function gallopLeft(array $array, mixed $key, int $base, int $length, int $hint): int
    {
        $lastOfs = 0;
        $offset = 1;
        if ($this->order($array[$base + $hint], $key) < 0) {
            $maxOfs = $length - $hint;
            while ($offset < $maxOfs) {
                if ($this->order($array[$base + $hint + $offset], $key) >= 0) {
                    break;
                }
                $lastOfs = $offset;
                $offset = ($offset << 1) + 1;
            }
            $offset = min($offset, $maxOfs);
            $lastOfs += $hint;
            $offset += $hint;
        } else {
            $maxOfs = $hint + 1;
            while ($offset < $maxOfs) {
                if ($this->order($array[$base + $hint - $offset], $key) < 0) {
                    break;
                }
                $lastOfs = $offset;
                $offset = ($offset << 1) + 1;
            }
            $offset = min($offset, $maxOfs);
            $tmp = $lastOfs;
            $lastOfs = $hint - $offset;
            $offset = $hint - $tmp;
        }
        $lastOfs++;
        while ($lastOfs < $offset) {
            $m = $lastOfs + (($offset - $lastOfs) >> 1);
            if ($this->order($array[$base + $m], $key) < 0) {
                $lastOfs = $m + 1;
            } else {
                $offset = $m;
            }
        }

        return $offset;
    }

    /**
     * The rightmost position in a sorted range where key can go: a[pos - 1] <= key < a[pos].
     *
     * @param  list<mixed>  $array
     */
    private function gallopRight(array $array, mixed $key, int $base, int $length, int $hint): int
    {
        $lastOfs = 0;
        $offset = 1;
        if ($this->order($key, $array[$base + $hint]) < 0) {
            $maxOfs = $hint + 1;
            while ($offset < $maxOfs) {
                if ($this->order($key, $array[$base + $hint - $offset]) >= 0) {
                    break;
                }
                $lastOfs = $offset;
                $offset = ($offset << 1) + 1;
            }
            $offset = min($offset, $maxOfs);
            $tmp = $lastOfs;
            $lastOfs = $hint - $offset;
            $offset = $hint - $tmp;
        } else {
            $maxOfs = $length - $hint;
            while ($offset < $maxOfs) {
                if ($this->order($key, $array[$base + $hint + $offset]) < 0) {
                    break;
                }
                $lastOfs = $offset;
                $offset = ($offset << 1) + 1;
            }
            $offset = min($offset, $maxOfs);
            $lastOfs += $hint;
            $offset += $hint;
        }
        $lastOfs++;
        while ($lastOfs < $offset) {
            $m = $lastOfs + (($offset - $lastOfs) >> 1);
            if ($this->order($key, $array[$base + $m]) < 0) {
                $offset = $m;
            } else {
                $lastOfs = $m + 1;
            }
        }

        return $offset;
    }

    private function mergeLow(int $baseA, int $lengthA, int $baseB, int $lengthB): void
    {
        ($this->reserve)($lengthA);
        $temp = array_slice($this->work, $baseA, $lengthA);
        $dest = $baseA;
        $cursorTemp = 0;
        $cursorB = $baseB;
        $this->work[$dest++] = $this->work[$cursorB++];
        $copyB = false;
        if (--$lengthB === 0) {
            goto succeed;
        }
        if ($lengthA === 1) {
            goto copyB;
        }
        $minGallop = $this->minGallop;
        while (true) {
            $winsA = 0;
            $winsB = 0;
            while (true) {
                if ($this->order($this->work[$cursorB], $temp[$cursorTemp]) < 0) {
                    $this->work[$dest++] = $this->work[$cursorB++];
                    $winsB++;
                    $lengthB--;
                    $winsA = 0;
                    if ($lengthB === 0) {
                        goto succeed;
                    }
                    if ($winsB >= $minGallop) {
                        break;
                    }
                } else {
                    $this->work[$dest++] = $temp[$cursorTemp++];
                    $winsA++;
                    $lengthA--;
                    $winsB = 0;
                    if ($lengthA === 1) {
                        goto copyB;
                    }
                    if ($winsA >= $minGallop) {
                        break;
                    }
                }
            }
            $minGallop++;
            $first = true;
            while ($winsA >= self::MIN_GALLOP_WINS || $winsB >= self::MIN_GALLOP_WINS || $first) {
                $first = false;
                $minGallop = max(1, $minGallop - 1);
                $this->minGallop = $minGallop;
                $winsA = $this->gallopRight($temp, $this->work[$cursorB], $cursorTemp, $lengthA, 0);
                if ($winsA > 0) {
                    for ($c = 0; $c < $winsA; $c++) {
                        $this->work[$dest + $c] = $temp[$cursorTemp + $c];
                    }
                    $dest += $winsA;
                    $cursorTemp += $winsA;
                    $lengthA -= $winsA;
                    if ($lengthA === 1) {
                        goto copyB;
                    }
                    if ($lengthA === 0) {
                        goto succeed;
                    }
                }
                $this->work[$dest++] = $this->work[$cursorB++];
                if (--$lengthB === 0) {
                    goto succeed;
                }
                $winsB = $this->gallopLeft($this->work, $temp[$cursorTemp], $cursorB, $lengthB, 0);
                if ($winsB > 0) {
                    for ($c = 0; $c < $winsB; $c++) {
                        $this->work[$dest + $c] = $this->work[$cursorB + $c];
                    }
                    $dest += $winsB;
                    $cursorB += $winsB;
                    $lengthB -= $winsB;
                    if ($lengthB === 0) {
                        goto succeed;
                    }
                }
                $this->work[$dest++] = $temp[$cursorTemp++];
                if (--$lengthA === 1) {
                    goto copyB;
                }
            }
            $minGallop++;
            $this->minGallop = $minGallop;
        }
        succeed:
        for ($c = 0; $c < $lengthA; $c++) {
            $this->work[$dest + $c] = $temp[$cursorTemp + $c];
        }

        return;
        copyB:
        for ($c = 0; $c < $lengthB; $c++) {
            $this->work[$dest + $c] = $this->work[$cursorB + $c];
        }
        $this->work[$dest + $lengthB] = $temp[$cursorTemp];
    }

    private function mergeHigh(int $baseA, int $lengthA, int $baseB, int $lengthB): void
    {
        ($this->reserve)($lengthB);
        $temp = array_slice($this->work, $baseB, $lengthB);
        $dest = $baseB + $lengthB - 1;
        $cursorTemp = $lengthB - 1;
        $cursorA = $baseA + $lengthA - 1;
        $this->work[$dest--] = $this->work[$cursorA--];
        if (--$lengthA === 0) {
            goto succeed;
        }
        if ($lengthB === 1) {
            goto copyA;
        }
        $minGallop = $this->minGallop;
        while (true) {
            $winsA = 0;
            $winsB = 0;
            while (true) {
                if ($this->order($temp[$cursorTemp], $this->work[$cursorA]) < 0) {
                    $this->work[$dest--] = $this->work[$cursorA--];
                    $winsA++;
                    $lengthA--;
                    $winsB = 0;
                    if ($lengthA === 0) {
                        goto succeed;
                    }
                    if ($winsA >= $minGallop) {
                        break;
                    }
                } else {
                    $this->work[$dest--] = $temp[$cursorTemp--];
                    $winsB++;
                    $lengthB--;
                    $winsA = 0;
                    if ($lengthB === 1) {
                        goto copyA;
                    }
                    if ($winsB >= $minGallop) {
                        break;
                    }
                }
            }
            $minGallop++;
            $first = true;
            while ($winsA >= self::MIN_GALLOP_WINS || $winsB >= self::MIN_GALLOP_WINS || $first) {
                $first = false;
                $minGallop = max(1, $minGallop - 1);
                $this->minGallop = $minGallop;
                $k = $this->gallopRight($this->work, $temp[$cursorTemp], $baseA, $lengthA, $lengthA - 1);
                $winsA = $lengthA - $k;
                if ($winsA > 0) {
                    $dest -= $winsA;
                    $cursorA -= $winsA;
                    for ($c = $winsA; $c >= 1; $c--) {
                        $this->work[$dest + $c] = $this->work[$cursorA + $c];
                    }
                    $lengthA -= $winsA;
                    if ($lengthA === 0) {
                        goto succeed;
                    }
                }
                $this->work[$dest--] = $temp[$cursorTemp--];
                if (--$lengthB === 1) {
                    goto copyA;
                }
                $k = $this->gallopLeft($temp, $this->work[$cursorA], 0, $lengthB, $lengthB - 1);
                $winsB = $lengthB - $k;
                if ($winsB > 0) {
                    $dest -= $winsB;
                    $cursorTemp -= $winsB;
                    for ($c = 1; $c <= $winsB; $c++) {
                        $this->work[$dest + $c] = $temp[$cursorTemp + $c];
                    }
                    $lengthB -= $winsB;
                    if ($lengthB === 1) {
                        goto copyA;
                    }
                    if ($lengthB === 0) {
                        goto succeed;
                    }
                }
                $this->work[$dest--] = $this->work[$cursorA--];
                if (--$lengthA === 0) {
                    goto succeed;
                }
            }
            $minGallop++;
            $this->minGallop = $minGallop;
        }
        succeed:
        if ($lengthB > 0) {
            $start = $dest - ($lengthB - 1);
            for ($c = 0; $c < $lengthB; $c++) {
                $this->work[$start + $c] = $temp[$c];
            }
        }

        return;
        copyA:
        $dest -= $lengthA;
        $cursorA -= $lengthA;
        for ($c = $lengthA; $c >= 1; $c--) {
            $this->work[$dest + $c] = $this->work[$cursorA + $c];
        }
        $this->work[$dest] = $temp[$cursorTemp];
    }
}
