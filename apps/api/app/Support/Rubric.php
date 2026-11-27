<?php

namespace App\Support;

/**
 * Quality rubric v1 (specification section 7): brief adherence 40%, technical correctness 30%,
 * presentation 20%, source organization 10%. Each item scores 0–100; a comment is required below 60.
 * Normative example (section 24): 90, 85, 80, 100 -> "87.50".
 */
final class Rubric
{
    public const VERSION = 1;

    public const COMMENT_REQUIRED_BELOW = 60;

    /** key => [label, weight in percent] */
    public const ITEMS = [
        'brief' => ['Brief adherence', 40],
        'technical' => ['Technical correctness', 30],
        'presentation' => ['Presentation', 20],
        'organization' => ['Source organization', 10],
    ];

    /** @return array<string,string> field errors keyed "scores.<item>" */
    public static function scoreErrors(mixed $scores): array
    {
        $errors = [];
        foreach (self::ITEMS as $key => [$label]) {
            $v = is_array($scores) ? ($scores[$key] ?? null) : null;
            if (! is_int($v) || $v < 0 || $v > 100) {
                $errors["scores.$key"] = "$label must be a whole number from 0 to 100.";
            }
        }

        return $errors;
    }

    /** Weighted quality computed in integer hundredths (no float drift). */
    public static function weightedQuality(array $scores): string
    {
        $hundredths = 0;
        foreach (self::ITEMS as $key => [, $weight]) {
            $hundredths += ((int) $scores[$key]) * $weight;
        }

        return sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }

    /** @return array<string,string> field errors keyed "comments.<item>" */
    public static function commentErrors(array $scores, array $comments): array
    {
        $errors = [];
        foreach (self::ITEMS as $key => [$label]) {
            if (((int) ($scores[$key] ?? 0)) < self::COMMENT_REQUIRED_BELOW && trim((string) ($comments[$key] ?? '')) === '') {
                $errors["comments.$key"] = 'A comment is required when '.mb_strtolower($label).' is below '.self::COMMENT_REQUIRED_BELOW.'.';
            }
        }

        return $errors;
    }
}
