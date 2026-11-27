<?php

namespace App\Domain\Monitoring;

use App\Models\ActivityEvent;
use App\Models\CoverageGap;
use App\Models\TrackingSession;
use App\Support\Api;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Time accounting and collection authority for a tracking session (specification sections 10-12).
 *
 * Minutes: the session span is split into paused, unknown, idle and active time, in that order of
 * precedence, so the four are mutually exclusive and never add up to more than the session.
 *  - paused  = pause windows (server-recorded);
 *  - unknown = union of coverage gaps outside pauses (never converted to idle or worked time);
 *  - idle    = accepted candidate idle intervals;
 *  - active  = what remains.
 *
 * Authority: evidence is only accepted for instants between the session start and the moment the
 * session stopped, was paused, or ran out of lease plus offline allowance.
 */
final class SessionClock
{
    public static function leaseMinutes(): int
    {
        return max(1, (int) config('portal.agent.lease_minutes', 5));
    }

    public static function offlineMinutes(): int
    {
        return max(0, (int) config('portal.agent.offline_minutes', 15));
    }

    public static function skewSeconds(): int
    {
        return max(0, (int) config('portal.agent.skew_seconds', 120));
    }

    /**
     * Last instant the agent may still collect without a new lease: the offline allowance counted
     * from the last successful authorization, and never earlier than the lease itself.
     */
    public static function authorityDeadline(TrackingSession $session): Carbon
    {
        return $session->authorization_expires_at->copy()->addMinutes(max(0, self::offlineMinutes() - self::leaseMinutes()));
    }

    /**
     * Pause windows as [from, to) timestamps; the open pause (if any) runs until $until.
     *
     * @return list<array{0:int,1:int}>
     */
    public static function pauseIntervals(TrackingSession $session, int $until): array
    {
        $out = [];
        foreach ($session->pause_windows ?? [] as $window) {
            $out[] = [Carbon::parse($window['from'])->getTimestamp(), Carbon::parse($window['to'])->getTimestamp()];
        }
        if ($session->paused_at !== null) {
            $out[] = [$session->paused_at->getTimestamp(), max($until, $session->paused_at->getTimestamp())];
        }

        return $out;
    }

    /** Close the open pause at $at and remember it as a window. */
    public static function closePause(TrackingSession $session, CarbonInterface $at): void
    {
        if ($session->paused_at === null) {
            return;
        }
        $to = $at->getTimestamp() < $session->paused_at->getTimestamp() ? $session->paused_at : $at;
        $windows = $session->pause_windows ?? [];
        $windows[] = ['from' => Api::ts($session->paused_at), 'to' => Api::ts($to)];
        $session->pause_windows = $windows;
        $session->paused_at = null;
    }

    /**
     * True when [from, to] (UNIX seconds) is not covered by the session's collection authority:
     * before the start, after a stop, inside or after a pause, or after lease + offline allowance.
     */
    public static function outsideAuthority(TrackingSession $session, int $from, int $to): bool
    {
        if ($from < $session->started_at->getTimestamp() - self::skewSeconds()) {
            return true;
        }
        $limit = $session->ended_at !== null
            ? $session->ended_at->getTimestamp()
            : ($session->simulated ? PHP_INT_MAX : self::authorityDeadline($session)->getTimestamp());
        if ($to > $limit) {
            return true;
        }
        if ($session->paused_at !== null && $to > $session->paused_at->getTimestamp()) {
            return true;
        }
        $closed = array_filter(self::pauseIntervals($session, 0), static fn (array $w) => $w[1] > $w[0]);

        return Intervals::overlaps($closed, $from, max($to, $from + 1));
    }

    /**
     * Recompute the session's minute counters as of $now (in memory; the caller saves when it is
     * mutating). Simulated sessions keep the demo behaviour: minutes derived from elapsed time.
     */
    public static function refresh(TrackingSession $session, ?CarbonInterface $now = null): TrackingSession
    {
        $now ??= now();
        if ($session->simulated) {
            self::tick($session, $now);

            return $session;
        }

        $start = $session->started_at->getTimestamp();
        $end = max($start, ($session->ended_at ?? $now)->getTimestamp());
        $total = (int) round(($end - $start) / 60);

        $pauses = Intervals::clip(self::pauseIntervals($session, $end), $start, $end);
        $paused = ($session->pause_windows === null && $session->paused_at === null)
            ? (int) $session->paused_minutes // rows that predate recorded pause windows keep their stored value
            : (int) round(Intervals::seconds($pauses) / 60);
        $paused = min($paused, $total);

        $gaps = CoverageGap::query()->where('session_id', $session->id)->get(['start_at', 'end_at'])
            ->map(static fn (CoverageGap $g) => [$g->start_at->getTimestamp(), $g->end_at->getTimestamp()])->all();
        $unknownSeconds = Intervals::seconds(Intervals::subtract(Intervals::clip($gaps, $start, $end), $pauses));
        $unknown = min((int) round($unknownSeconds / 60), max(0, $total - $paused));

        $idleMs = (int) ActivityEvent::query()->where('session_id', $session->id)->where('kind', 'IDLE_INTERVAL')
            ->where('reconciliation_status', 'ACCEPTED')->sum('duration_ms');
        $idle = $idleMs > 0 ? (int) round($idleMs / 60000) : (int) $session->idle_minutes;
        $idle = min($idle, max(0, $total - $paused - $unknown));

        $session->paused_minutes = $paused;
        $session->unknown_minutes = $unknown;
        $session->idle_minutes = $idle;
        $session->active_minutes = max(0, $total - $paused - $unknown - $idle);

        return $session;
    }

    /** Demo sessions have no agent behind them: the running bucket absorbs the elapsed time. */
    private static function tick(TrackingSession $session, CarbonInterface $now): void
    {
        if ($session->state === 'STOPPED') {
            return;
        }
        $total = max(0, (int) round(($now->getTimestamp() - $session->started_at->getTimestamp()) / 60));
        if ($session->isCollecting()) {
            $session->active_minutes = max(0, $total - $session->idle_minutes - $session->paused_minutes - $session->unknown_minutes);
            $session->authorization_expires_at = Carbon::instance($now)->addMinutes(self::leaseMinutes());
            $session->screenshot_count = intdiv($session->active_minutes, MonitoringPolicy::screenshotCadenceMinutes());
        } elseif ($session->state === 'PAUSED') {
            $session->paused_minutes = max(0, $total - $session->active_minutes - $session->idle_minutes - $session->unknown_minutes);
        }
    }
}
