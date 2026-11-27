<?php

namespace Tests\Feature\Workforce;

use App\Domain\Workforce\AttendanceSummaries;
use App\Models\Holiday;
use App\Support\Ctx;
use App\Support\Tz;
use Database\Seeders\Demo;
use Tests\TestCase;

/**
 * Shared helpers for the workforce tests. Time-dependent scenarios run on a quiet future week (no
 * seeded attendance, leave or holidays) reached with travelTo(), so they do not depend on the clock
 * the demo data was seeded at.
 */
abstract class WorkforceTestCase extends TestCase
{
    protected const TZ = 'Asia/Karachi';

    /** Run a callback inside the demo organization (services outside an HTTP request). */
    protected function inOrg(callable $callback): mixed
    {
        return Ctx::forOrganization(Demo::org(), $callback);
    }

    protected function summaries(): AttendanceSummaries
    {
        return app(AttendanceSummaries::class);
    }

    protected function day(string $persona, string $date): array
    {
        return $this->inOrg(fn () => $this->summaries()->compute($this->emp($persona), $date));
    }

    protected function today(): string
    {
        return Tz::today(self::TZ);
    }

    protected function d(int $offset): string
    {
        return Tz::addDays($this->today(), $offset);
    }

    /** A Monday at least five weeks after the real today whose Monday–Saturday has no holiday. */
    protected function quietMonday(): string
    {
        $date = Tz::addDays(Tz::businessDate(new \DateTimeImmutable('now'), self::TZ), 35);
        while (true) {
            while (Tz::weekday($date) !== 1) {
                $date = Tz::addDays($date, 1);
            }
            $clear = $this->inOrg(fn () => ! Holiday::query()->whereDate('date', '>=', $date)->whereDate('date', '<=', Tz::addDays($date, 6))->exists());
            if ($clear) {
                return $date;
            }
            $date = Tz::addDays($date, 7);
        }
    }

    /** Move the clock to a local time in the organization timezone. Sign in (again) afterwards. */
    protected function travelToLocal(string $date, string $hhmm): void
    {
        $this->travelTo(Tz::zonedToUtc($date, $hhmm, self::TZ));
    }

    protected function local(string $date, string $hhmm): string
    {
        return Tz::zonedToUtc($date, $hhmm, self::TZ)->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Record a web attendance event as a persona at a local time. */
    protected function punch(string $persona, string $kind, string $date, string $hhmm): \Illuminate\Testing\TestResponse
    {
        $this->travelToLocal($date, $hhmm);

        return $this->as($persona)->postApi('/attendance/events', ['kind' => $kind]);
    }
}
