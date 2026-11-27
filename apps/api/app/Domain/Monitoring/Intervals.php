<?php

namespace App\Domain\Monitoring;

/**
 * Half-open interval arithmetic on UNIX timestamps ([from, to) pairs). Used to keep active, idle,
 * paused and unknown time mutually exclusive: overlapping intervals are merged before they are
 * measured, so the same minute is never counted twice (specification section 11).
 */
final class Intervals
{
    /**
     * Sorted, non-overlapping union. Intervals closer than $tolerance seconds are joined.
     *
     * @param  list<array{0:int,1:int}>  $intervals
     * @return list<array{0:int,1:int}>
     */
    public static function merge(array $intervals, int $tolerance = 0): array
    {
        $intervals = array_values(array_filter($intervals, static fn (array $i) => $i[1] > $i[0]));
        usort($intervals, static fn (array $a, array $b) => $a[0] <=> $b[0]);

        $out = [];
        foreach ($intervals as [$from, $to]) {
            $last = count($out) - 1;
            if ($last >= 0 && $from <= $out[$last][1] + $tolerance) {
                $out[$last][1] = max($out[$last][1], $to);
            } else {
                $out[] = [$from, $to];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0:int,1:int}>  $intervals
     * @return list<array{0:int,1:int}>
     */
    public static function clip(array $intervals, int $from, int $to): array
    {
        $out = [];
        foreach ($intervals as [$a, $b]) {
            $a = max($a, $from);
            $b = min($b, $to);
            if ($b > $a) {
                $out[] = [$a, $b];
            }
        }

        return $out;
    }

    /**
     * Everything in $a that is not covered by $b.
     *
     * @param  list<array{0:int,1:int}>  $a
     * @param  list<array{0:int,1:int}>  $b
     * @return list<array{0:int,1:int}>
     */
    public static function subtract(array $a, array $b): array
    {
        $b = self::merge($b);
        $out = [];
        foreach (self::merge($a) as [$from, $to]) {
            $cursor = $from;
            foreach ($b as [$cut, $until]) {
                if ($until <= $cursor) {
                    continue;
                }
                if ($cut >= $to) {
                    break;
                }
                if ($cut > $cursor) {
                    $out[] = [$cursor, $cut];
                }
                $cursor = max($cursor, $until);
                if ($cursor >= $to) {
                    break;
                }
            }
            if ($cursor < $to) {
                $out[] = [$cursor, $to];
            }
        }

        return $out;
    }

    /** Total length in seconds of the union of the intervals. */
    public static function seconds(array $intervals): int
    {
        $total = 0;
        foreach (self::merge($intervals) as [$from, $to]) {
            $total += $to - $from;
        }

        return $total;
    }

    /** True when [from, to) overlaps any of the intervals. */
    public static function overlaps(array $intervals, int $from, int $to): bool
    {
        foreach ($intervals as [$a, $b]) {
            if ($to > $a && $from < $b) {
                return true;
            }
        }

        return false;
    }
}
