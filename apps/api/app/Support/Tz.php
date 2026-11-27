<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Time helpers. Timestamps are stored in UTC; business dates (YYYY-MM-DD) are separate values in the
 * organization/shift IANA timezone. Never assume a day has 24 hours or truncate at midnight (section 8).
 */
final class Tz
{
    /** Resolve a local business date + "HH:mm" in an IANA zone to a UTC instant. */
    public static function zonedToUtc(string $date, string $hhmm, string $tz): Carbon
    {
        return Carbon::createFromFormat('Y-m-d H:i', "$date $hhmm", $tz)->seconds(0)->utc();
    }

    /** Business date of an instant in a timezone (defaults to the organization timezone). */
    public static function businessDate(\DateTimeInterface|string $instant, ?string $tz = null): string
    {
        $c = $instant instanceof \DateTimeInterface ? Carbon::instance($instant) : Carbon::parse($instant, 'UTC');

        return $c->copy()->setTimezone($tz ?? Ctx::timezone())->toDateString();
    }

    public static function today(?string $tz = null): string
    {
        return now()->setTimezone($tz ?? Ctx::timezone())->toDateString();
    }

    public static function addDays(string $date, int $days): string
    {
        return Carbon::parse($date, 'UTC')->addDays($days)->toDateString();
    }

    /** 0 = Sunday ... 6 = Saturday. */
    public static function weekday(string $date): int
    {
        return Carbon::parse($date, 'UTC')->dayOfWeek;
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) Carbon::parse($from, 'UTC')->diffInDays(Carbon::parse($to, 'UTC'), false);
    }

    /** Minutes since local midnight for an instant in a timezone. */
    public static function localMinutes(\DateTimeInterface $instant, ?string $tz = null): int
    {
        $local = Carbon::instance($instant)->setTimezone($tz ?? Ctx::timezone());

        return $local->hour * 60 + $local->minute;
    }

    /** "HH:mm" plus minutes, wrapping past midnight. */
    public static function addMinutesToClock(string $hhmm, int $minutes): string
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        $t = (($h * 60 + $m + $minutes) % 1440 + 1440) % 1440;

        return sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
    }

    /** Overlap in whole minutes of two UTC intervals. */
    public static function overlapMinutes(\DateTimeInterface $aStart, \DateTimeInterface $aEnd, \DateTimeInterface $bStart, \DateTimeInterface $bEnd): int
    {
        $start = max($aStart->getTimestamp(), $bStart->getTimestamp());
        $end = min($aEnd->getTimestamp(), $bEnd->getTimestamp());

        return $end > $start ? intdiv($end - $start, 60) : 0;
    }

    /** First day of the month containing $date, shifted by whole months. */
    public static function monthStart(string $date, int $offsetMonths = 0): string
    {
        return Carbon::parse($date, 'UTC')->startOfMonth()->addMonthsNoOverflow($offsetMonths)->toDateString();
    }

    public static function monthEnd(string $date): string
    {
        return Carbon::parse($date, 'UTC')->endOfMonth()->toDateString();
    }
}
