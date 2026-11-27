<?php

namespace App\Domain\Monitoring;

use App\Models\Organization;
use App\Models\TrackingSession;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Notifier;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Reconciliation of running sessions (specification sections 10 and 12), scheduled every minute.
 *
 * For sessions with a real agent: when telemetry stops arriving, or the lease is not refreshed, the
 * silent period becomes unknown coverage (HEARTBEAT_TIMEOUT / LEASE_EXPIRED) — never idle and never
 * worked time. Once the offline allowance has run out the session is stopped visibly with a stop
 * reason. The employee is notified, so a collection failure is never hidden.
 */
final class Reconciler
{
    /** @return array{sessions:int,gaps:int,stopped:int} */
    public static function run(): array
    {
        $stats = ['sessions' => 0, 'gaps' => 0, 'stopped' => 0];
        foreach (Organization::query()->pluck('id') as $organizationId) {
            Ctx::forOrganization($organizationId, static function () use (&$stats): void {
                foreach (TrackingSession::query()->whereNull('ended_at')->pluck('id') as $id) {
                    DB::transaction(static function () use ($id, &$stats): void {
                        $session = TrackingSession::query()->lockForUpdate()->find($id);
                        if ($session === null || ! $session->isOpen()) {
                            return;
                        }
                        $outcome = self::reconcile($session, now());
                        $stats['sessions']++;
                        $stats['gaps'] += $outcome === 'gap' ? 1 : 0;
                        $stats['stopped'] += $outcome === 'stopped' ? 1 : 0;
                    });
                }
            });
        }

        return $stats;
    }

    /** @return 'ok'|'gap'|'stopped' */
    public static function reconcile(TrackingSession $session, CarbonInterface $now): string
    {
        if ($session->simulated) {
            SessionClock::refresh($session, $now)->save(); // no agent to supervise; keep counters current

            return 'ok';
        }
        if (self::expired($session, $now)) {
            self::expire($session);

            return 'stopped';
        }

        $leaseExpired = $session->authorization_expires_at->getTimestamp() < $now->getTimestamp();
        $silentFor = $now->getTimestamp() - CoverageGaps::heartbeat($session)->getTimestamp();
        $opened = false;
        if ($session->isCollecting() && ($leaseExpired || $silentFor > (int) config('portal.agent.heartbeat_timeout_seconds', 180))) {
            $opened = CoverageGaps::extendOutage($session, $now, $leaseExpired ? 'LEASE_EXPIRED' : 'HEARTBEAT_TIMEOUT');
            if ($opened) {
                Notifier::employee($session->employee_id, 'SYNC_FAILURE', 'Tracking coverage gap',
                    'The desktop agent stopped reporting. The time since then is shown as unknown coverage — never as idle or worked time — until its data arrives.',
                    "/tracking/sessions/{$session->id}");
            }
        }
        if ($leaseExpired) {
            $session->offline = true; // a connectivity flag, not permission to keep tracking
        }
        SessionClock::refresh($session, $now)->save();

        return $opened ? 'gap' : 'ok';
    }

    /** True when the lease and the offline allowance have both run out. */
    public static function expired(TrackingSession $session, CarbonInterface $now): bool
    {
        return ! $session->simulated && $session->isOpen() && $now->getTimestamp() > SessionClock::authorityDeadline($session)->getTimestamp();
    }

    /**
     * Stop a session whose authority ran out. It ends at the last instant the agent was allowed to
     * collect; evidence it spooled before then may still be uploaded and removes the gap again.
     */
    public static function expire(TrackingSession $session): void
    {
        $deadline = SessionClock::authorityDeadline($session);
        if ($session->isCollecting()) {
            CoverageGaps::extendOutage($session, $deadline, 'LEASE_EXPIRED');
        }
        $session->offline = true;
        SessionService::stop($session, 'LEASE_EXPIRED', $deadline);
        Audit::log('tracking.session.stop', 'TrackingSession', $session->id, ['reason' => 'Lease and offline allowance expired.']);
        Notifier::employee($session->employee_id, 'SYNC_FAILURE', 'Tracking stopped',
            'The desktop agent could not renew its authorization, so the session was stopped. Any time without data is shown as unknown coverage. Start a new session in the agent to continue.',
            "/tracking/sessions/{$session->id}");
    }
}
