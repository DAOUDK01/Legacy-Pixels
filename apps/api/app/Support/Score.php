<?php

namespace App\Support;

/**
 * Productivity score (specification section 13): P = 0.25A + 0.30O + 0.20Q + 0.15D + 0.10L.
 * Every component is normalized to 0–100. Components without a valid denominator are N/A (null) and
 * excluded; the result is then normalized over the applicable weights and is NOT the full comparable
 * score. Normative example: A=90, O=80, Q=85, D=100, L=95 -> 88.0.
 */
final class Score
{
    public const FORMULA_VERSION = 1;

    /** Weights in hundredths. */
    public const WEIGHTS = ['A' => 25, 'O' => 30, 'Q' => 20, 'D' => 15, 'L' => 10];

    public const LABELS = [
        'A' => 'Attendance',
        'O' => 'Approved output',
        'Q' => 'Quality',
        'D' => 'Deadlines',
        'L' => 'Work-log accuracy',
    ];

    /** 100 x min(num/den, 1), or null when the denominator is not valid. */
    public static function ratio100(int|float $numerator, int|float $denominator): ?float
    {
        if ($denominator <= 0) {
            return null;
        }

        return round(min(100 * $numerator / $denominator, 100), 2);
    }

    /**
     * @param  array<string,int|float|null>  $values  keyed A, O, Q, D, L
     * @return array{score:?float,coverageWeight:float,comparable:bool}
     */
    public static function productivity(array $values): array
    {
        $weighted = 0.0;
        $coverage = 0;
        foreach (self::WEIGHTS as $key => $weight) {
            $v = $values[$key] ?? null;
            if ($v === null) {
                continue;
            }
            $weighted += $v * $weight;
            $coverage += $weight;
        }
        if ($coverage === 0) {
            return ['score' => null, 'coverageWeight' => 0.0, 'comparable' => false];
        }

        return [
            'score' => round($weighted / $coverage, 1),
            'coverageWeight' => $coverage / 100,
            'comparable' => $coverage === 100,
        ];
    }

    /**
     * Q = sum(points x rubric) / sum(points). Zero-point tasks cannot skew the weighted average.
     *
     * @param  iterable<array{points:int|float|string,quality:int|float|string}>  $tasks
     */
    public static function quality(iterable $tasks): ?float
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($tasks as $t) {
            $points = (float) $t['points'];
            if ($points <= 0) {
                continue;
            }
            $num += $points * (float) $t['quality'];
            $den += $points;
        }

        return $den > 0 ? round($num / $den, 2) : null;
    }
}
