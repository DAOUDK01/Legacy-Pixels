<?php

namespace App\Domain\Monitoring;

use App\Models\CoverageGap;
use App\Models\TrackingSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Unknown coverage (specification section 12). A gap states that the server has no evidence for a
 * period; it is never relabelled as idle or worked time and no events are invented to fill it. When
 * the missing evidence does arrive later (an offline spool, an out-of-order batch) the covered part
 * of the gap is removed again — recovery uses real events only.
 */
final class CoverageGaps
{
    /** An agent that stopped reporting: grows until it reports again or the session is stopped. */
    public const OUTAGE = ['HEARTBEAT_TIMEOUT', 'LEASE_EXPIRED'];

    private const RECOVERABLE = ['SEQUENCE_GAP', 'HEARTBEAT_TIMEOUT', 'LEASE_EXPIRED'];

    public static function record(TrackingSession $session, CarbonInterface $start, CarbonInterface $end, string $reason): CoverageGap
    {
        if ($start->getTimestamp() < $session->started_at->getTimestamp()) {
            $start = $session->started_at;
        }
        if ($end->getTimestamp() < $start->getTimestamp()) {
            $end = $start;
        }

        return CoverageGap::query()->create(['session_id' => $session->id, 'start_at' => $start, 'end_at' => $end, 'reason' => $reason]);
    }

    /** The outage gap that began at the session's last heartbeat, if reconciliation already opened one. */
    public static function openOutage(TrackingSession $session): ?CoverageGap
    {
        return CoverageGap::query()->where('session_id', $session->id)->whereIn('reason', self::OUTAGE)
            ->where('start_at', self::heartbeat($session))->first();
    }

    /**
     * Create or extend the outage gap from the last heartbeat until $until.
     * Returns true when the gap was newly created (the moment to notify the employee).
     */
    public static function extendOutage(TrackingSession $session, CarbonInterface $until, string $reason): bool
    {
        $from = self::heartbeat($session);
        if ($until->getTimestamp() <= $from->getTimestamp()) {
            return false;
        }
        $gap = self::openOutage($session);
        if ($gap === null) {
            self::record($session, $from, $until, $reason);

            return true;
        }
        if ($until->getTimestamp() > $gap->end_at->getTimestamp()) {
            $gap->end_at = $until;
        }
        if ($reason === 'LEASE_EXPIRED') {
            $gap->reason = $reason; // a heartbeat timeout that outlived the lease
        }
        $gap->save();

        return false;
    }

    /**
     * Remove the parts of recoverable gaps that accepted events now cover.
     *
     * @param  list<array{0:int,1:int}>  $covered  [from, to) UNIX timestamps of accepted events
     */
    public static function recover(TrackingSession $session, array $covered): void
    {
        $covered = Intervals::merge($covered, 1);
        if ($covered === []) {
            return;
        }
        $from = Carbon::createFromTimestamp($covered[0][0], 'UTC');
        $to = Carbon::createFromTimestamp(max(array_column($covered, 1)), 'UTC');
        $gaps = CoverageGap::query()->where('session_id', $session->id)->whereIn('reason', self::RECOVERABLE)
            ->where('start_at', '<', $to)->where('end_at', '>', $from)->get();

        foreach ($gaps as $gap) {
            $original = [$gap->start_at->getTimestamp(), $gap->end_at->getTimestamp()];
            if ($original[1] <= $original[0]) {
                continue; // a zero-length marker is a health alert, not a measurable period
            }
            $left = Intervals::subtract([$original], $covered);
            if ($left === [$original]) {
                continue;
            }
            if ($left === []) {
                $gap->delete(); // derived health data, fully explained by real evidence

                continue;
            }
            foreach ($left as $i => [$a, $b]) {
                $attributes = ['start_at' => Carbon::createFromTimestamp($a, 'UTC'), 'end_at' => Carbon::createFromTimestamp($b, 'UTC')];
                if ($i === 0) {
                    $gap->forceFill($attributes)->save();
                } else {
                    CoverageGap::query()->create($attributes + ['session_id' => $session->id, 'reason' => $gap->reason]);
                }
            }
        }
    }

    public static function heartbeat(TrackingSession $session): Carbon
    {
        return $session->last_heartbeat_at ?? $session->started_at;
    }
}
