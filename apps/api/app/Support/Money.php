<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Fixed-precision money (specification section 14): never floating point. Values are decimal strings;
 * storage is numeric(18,4). Calculate at high precision, round each displayed payable component to
 * currency minor units half-up, then sum the displayed components.
 */
final class Money
{
    public const SCALE = 4;

    public static function dec(string|int|float|null $value): BigDecimal
    {
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }
        if (is_float($value)) {
            $value = number_format($value, 6, '.', '');
        }

        return BigDecimal::of((string) $value);
    }

    public static function isValid(mixed $value): bool
    {
        return is_string($value) || is_int($value) ? (bool) preg_match('/^-?\d+(\.\d+)?$/', (string) $value) : false;
    }

    public static function add(string|int|null ...$values): string
    {
        $sum = BigDecimal::zero();
        foreach ($values as $v) {
            $sum = $sum->plus(self::dec($v));
        }

        return (string) $sum->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    public static function sub(string|int|null $a, string|int|null $b): string
    {
        return (string) self::dec($a)->minus(self::dec($b))->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    public static function mul(string|int|null $a, string|int|null $b): string
    {
        return (string) self::dec($a)->multipliedBy(self::dec($b))->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    public static function div(string|int|null $a, string|int|null $b, int $scale = 10): string
    {
        return (string) self::dec($a)->dividedBy(self::dec($b), $scale, RoundingMode::HalfUp);
    }

    /** Round to currency minor units (half-up) and format with exactly $digits decimals. */
    public static function fixed(string|int|null $value, int $digits = 2): string
    {
        return (string) self::dec($value)->toScale($digits, RoundingMode::HalfUp);
    }

    public static function cmp(string|int|null $a, string|int|null $b): int
    {
        return self::dec($a)->compareTo(self::dec($b));
    }

    public static function isNegative(string|int|null $value): bool
    {
        return self::dec($value)->isNegative();
    }

    /** Sum already-displayed amounts. */
    public static function sum(iterable $values, int $digits = 2): string
    {
        $sum = BigDecimal::zero();
        foreach ($values as $v) {
            $sum = $sum->plus(self::dec($v));
        }

        return (string) $sum->toScale($digits, RoundingMode::HalfUp);
    }

    /**
     * Net payable = base + approved bonuses + approved overtime - approved deductions (section 14).
     * Only APPROVED components count. Example (normative): 100000 + 5000 + 2500 - 1000 = 106500.00.
     *
     * @param  iterable<array{category:string,amount:string,status:string}>  $components
     * @return array{gross:string,deductions:string,net:string,negative:bool}
     */
    public static function line(iterable $components, int $minorDigits = 2): array
    {
        $gross = BigDecimal::zero();
        $deductions = BigDecimal::zero();
        foreach ($components as $c) {
            $c = is_array($c) ? $c : $c->toArray();
            if (($c['status'] ?? null) !== 'APPROVED') {
                continue;
            }
            $amount = self::dec($c['amount'])->toScale($minorDigits, RoundingMode::HalfUp);
            if ($c['category'] === 'DEDUCTION') {
                $deductions = $deductions->plus($amount);
            } else { // BASE, BONUS, OVERTIME, ADJUSTMENT
                $gross = $gross->plus($amount);
            }
        }
        $net = $gross->minus($deductions);

        return [
            'gross' => (string) $gross->toScale($minorDigits),
            'deductions' => (string) $deductions->toScale($minorDigits),
            'net' => (string) $net->toScale($minorDigits),
            'negative' => $net->isNegative(),
        ];
    }
}
