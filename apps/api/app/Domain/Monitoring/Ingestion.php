<?php

namespace App\Domain\Monitoring;

use App\Models\ActivityEvent;
use App\Models\Device;
use App\Models\IdleLabel;
use App\Models\TrackingSession;
use App\Support\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Agent telemetry ingestion (specification section 12).
 *
 *  - (device_id, event_id) is unique: replayed events are reported as duplicates, never stored twice;
 *  - events with an unknown kind, an invalid interval, outside the session's authority, predating the
 *    device's enrollment or carrying another policy version are rejected with a reason and not stored;
 *  - events whose timestamps disagree with the server clock beyond the skew threshold are kept as
 *    QUARANTINED for review, never counted, and flagged as unknown coverage;
 *  - a hole in the device sequence becomes a SEQUENCE_GAP coverage gap — no events are invented;
 *  - only an executable name and a bare domain are stored; any other property an agent sends
 *    (command lines, window titles, keys, clipboard or message content) is never read.
 *
 * Must run inside a transaction holding locks on the device and the session; the caller answers the
 * agent only after that transaction has committed.
 */
final class Ingestion
{
    public const KINDS = ['APP_INTERVAL', 'DOMAIN_INTERVAL', 'IDLE_INTERVAL', 'URL_UNAVAILABLE', 'HEARTBEAT'];

    private const MAX_SEQ = 9007199254740991;

    /**
     * @param  array{batchId?:?string,policyVersion?:?int,sentAt?:?string,events?:?array}  $batch
     * @return array{batchId:string,accepted:list<string>,duplicates:list<string>,rejected:list<array{eventId:string,reason:string}>,nextExpectedSeq:int}
     */
    public static function ingest(Device $device, TrackingSession $session, array $batch): array
    {
        $now = now();
        $nowTs = $now->getTimestamp();
        $skew = SessionClock::skewSeconds();
        $maxMs = (int) config('portal.agent.max_interval_ms', 15 * 60 * 1000);
        $batchSkewed = ! empty($batch['sentAt']) && abs($nowTs - Carbon::parse($batch['sentAt'])->getTimestamp()) > $skew;

        $events = array_map(static fn (mixed $raw) => self::normalize($raw, $maxMs), array_values($batch['events'] ?? []));
        // Device order, so a hole in the sequence is seen where it happened; malformed events come first.
        usort($events, static fn (array $a, array $b) => ($a['seq'] ?? -1) <=> ($b['seq'] ?? -1));

        $seen = [];
        $ids = array_values(array_unique(array_filter(array_column($events, 'eventId'), static fn ($id) => $id !== '')));
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (ActivityEvent::query()->where('device_id', $device->id)->whereIn('event_id', $chunk)->pluck('event_id') as $id) {
                $seen[$id] = true;
            }
        }

        $result = ['batchId' => (string) ($batch['batchId'] ?? Str::uuid()), 'accepted' => [], 'duplicates' => [], 'rejected' => []];
        $expected = (int) $device->next_seq;
        $rows = [];
        $covered = [];
        $previous = null;          // last event accepted in this batch (device order)
        $sequenceGap = false;
        $quarantinedSeconds = 0;
        $quarantined = 0;
        $simulatedIdleMs = 0;
        $retainUntil = $now->copy()->addDays(MonitoringPolicy::retentionDays('rawEventsDays', 90));
        $enrolledAt = $device->enrolled_at?->getTimestamp();

        foreach ($events as $ev) {
            $id = $ev['eventId'];
            if (($ev['error'] ?? null) !== null && $ev['seq'] === null) {
                $result['rejected'][] = ['eventId' => $id, 'reason' => $ev['error']];

                continue;
            }
            if (isset($seen[$id])) {
                $result['duplicates'][] = $id;

                continue;
            }
            // From here on the event was received: it advances the sequence even when it is rejected.
            $gapBefore = $ev['seq'] > $expected;
            $expected = max($expected, $ev['seq'] + 1);

            $reason = $ev['error'] ?? null;
            $status = 'ACCEPTED';
            if ($reason === null) {
                [$from, $to] = [intdiv($ev['startMs'], 1000), intdiv($ev['startMs'] + $ev['durationMs'], 1000)];
                $policyVersion = $ev['policyVersion'] ?? (isset($batch['policyVersion']) ? (int) $batch['policyVersion'] : null);
                if (SessionClock::outsideAuthority($session, $from, $to)) {
                    $reason = 'OUTSIDE_SESSION_AUTHORITY';
                } elseif ($enrolledAt !== null && $from < $enrolledAt) {
                    $reason = 'PREDATES_ENROLLMENT';
                } elseif ($policyVersion !== null && $policyVersion !== (int) $session->policy_version) {
                    $reason = 'POLICY_VERSION_MISMATCH';
                } elseif ($batchSkewed || $to > $nowTs + $skew) {
                    // Ambiguous rather than forbidden: keep it for review, never count it.
                    $reason = 'CLOCK_SKEW';
                    $status = 'QUARANTINED';
                }
            }
            if ($reason !== null && $status === 'ACCEPTED') {
                $result['rejected'][] = ['eventId' => $id, 'reason' => $reason];

                continue;
            }

            $start = Carbon::createFromTimestampMs($ev['startMs'], 'UTC');
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'organization_id' => $session->organization_id,
                'device_id' => $device->id,
                'session_id' => $session->id,
                'event_id' => $id,
                'seq' => $ev['seq'],
                'kind' => $ev['kind'],
                'start_at' => $start,
                'duration_ms' => $ev['durationMs'],
                'app' => $ev['app'],
                'domain' => $ev['domain'],
                'received_at' => $now, // recorded independently of the device clock
                'reconciliation_status' => $status,
                'retention_until' => $retainUntil,
            ];
            $seen[$id] = true;

            if ($status === 'QUARANTINED') {
                $result['rejected'][] = ['eventId' => $id, 'reason' => $reason];
                $quarantined++;
                $quarantinedSeconds += intdiv($ev['durationMs'], 1000);

                continue;
            }

            if ($gapBefore) {
                // Missing device events: unknown coverage between the neighbours, never fabricated events.
                CoverageGaps::record($session, self::endOfPrevious($session, $device, $ev['seq'], $previous, $start), $start, 'SEQUENCE_GAP');
                $sequenceGap = true;
            }
            $previous = $ev;
            $result['accepted'][] = $id;
            if ($to > $from) {
                $covered[] = [$from, $to];
            }
            if ($ev['kind'] === 'IDLE_INTERVAL' && $ev['durationMs'] > 0) {
                self::idleCandidate($session, $from, $to);
                $simulatedIdleMs += $ev['durationMs'];
            }
        }

        foreach (array_chunk($rows, 50) as $chunk) {
            ActivityEvent::query()->insert($chunk);
        }
        $device->forceFill(['next_seq' => $expected])->save();

        if ($quarantined > 0) {
            $end = min($nowTs, ($session->ended_at ?? $session->paused_at ?? $now)->getTimestamp());
            CoverageGaps::record($session, Carbon::createFromTimestamp($end - $quarantinedSeconds, 'UTC'), Carbon::createFromTimestamp($end, 'UTC'), 'CLOCK_SKEW');
        }
        if ($session->isOpen()) {
            // The agent is reporting again: an outage that reconciliation opened lasted until now.
            if (($outage = CoverageGaps::openOutage($session)) !== null) {
                $outage->forceFill(['end_at' => $now])->save();
            }
            $session->last_heartbeat_at = $now;
        }
        CoverageGaps::recover($session, $covered);

        if ($session->simulated) {
            $session->idle_minutes += (int) round($simulatedIdleMs / 60000);
        }
        SessionClock::refresh($session, $now);
        $session->save();

        if ($sequenceGap) {
            Notifier::employee($session->employee_id, 'SYNC_FAILURE', 'Tracking data gap',
                "Some activity data from {$device->hostname} did not arrive. The missing time is shown as unknown coverage, never as idle or worked time.",
                "/tracking/sessions/{$session->id}");
        }
        if ($quarantined > 0) {
            Notifier::employee($session->employee_id, 'SYNC_FAILURE', 'Device clock mismatch',
                "The clock on {$device->hostname} disagrees with the server by more than ".intdiv($skew, 60).' minutes. The affected time is shown as unknown coverage until it is reviewed.',
                "/tracking/sessions/{$session->id}");
        }

        return $result + ['nextExpectedSeq' => $expected];
    }

    /**
     * Read only the allowed properties of one event; everything else is ignored.
     *
     * @return array{eventId:string,seq:?int,error?:string,kind?:string,startMs?:int,durationMs?:int,app?:?string,domain?:?string,policyVersion?:?int}
     */
    private static function normalize(mixed $raw, int $maxMs): array
    {
        if (! is_array($raw)) {
            return ['eventId' => '', 'seq' => null, 'error' => 'MALFORMED_EVENT'];
        }
        $id = $raw['eventId'] ?? null;
        if ($id === null || $id === '') {
            return ['eventId' => '', 'seq' => null, 'error' => 'MISSING_EVENT_ID'];
        }
        if ((! is_string($id) && ! is_int($id)) || strlen((string) $id) > 64) {
            return ['eventId' => is_scalar($id) ? mb_substr((string) $id, 0, 64) : '', 'seq' => null, 'error' => 'INVALID_EVENT_ID'];
        }
        $id = (string) $id;
        $seq = $raw['seq'] ?? null;
        if (! is_int($seq) || $seq < 0 || $seq > self::MAX_SEQ) {
            return ['eventId' => $id, 'seq' => null, 'error' => 'INVALID_SEQUENCE'];
        }
        $event = ['eventId' => $id, 'seq' => $seq];
        $kind = $raw['kind'] ?? null;
        if (! is_string($kind) || ! in_array($kind, self::KINDS, true)) {
            return $event + ['error' => 'UNKNOWN_KIND'];
        }
        $startMs = self::instantMs($raw['start'] ?? null);
        $duration = $raw['durationMs'] ?? null;
        if ($duration === null && $startMs !== null && ($endMs = self::instantMs($raw['end'] ?? null)) !== null) {
            $duration = $endMs - $startMs; // interval bounds instead of a monotonic duration
        }
        if ($startMs === null || ! is_int($duration) || $duration < 0 || $duration > $maxMs) {
            return $event + ['error' => 'INVALID_INTERVAL'];
        }
        $policyVersion = $raw['policyVersion'] ?? null;

        return $event + [
            'kind' => $kind,
            'startMs' => $startMs,
            'durationMs' => $duration,
            'app' => Privacy::executable($raw['app'] ?? null),
            'domain' => $kind === 'DOMAIN_INTERVAL' ? Privacy::domainOnly($raw['domain'] ?? null) : null,
            'policyVersion' => is_int($policyVersion) ? $policyVersion : ($policyVersion === null ? null : -1),
        ];
    }

    /** RFC 3339 instant -> UNIX milliseconds, or null when it is not one. */
    private static function instantMs(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:?\d{2})$/i', $value) !== 1) {
            return null;
        }
        try {
            return (int) Carbon::parse($value)->getPreciseTimestamp(3);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Where the evidence before a sequence hole ends: the previous accepted event of this session. */
    private static function endOfPrevious(TrackingSession $session, Device $device, int $seq, ?array $previous, Carbon $fallback): Carbon
    {
        if ($previous !== null) {
            $end = Carbon::createFromTimestampMs($previous['startMs'] + $previous['durationMs'], 'UTC');
        } else {
            $row = ActivityEvent::query()->where('session_id', $session->id)->where('device_id', $device->id)
                ->where('reconciliation_status', 'ACCEPTED')->where('seq', '<', $seq)->orderByDesc('seq')->first();
            $end = $row !== null ? $row->start_at->copy()->addMilliseconds($row->duration_ms) : $session->started_at->copy();
        }

        return $end->getTimestamp() > $fallback->getTimestamp() ? $fallback : $end;
    }

    /**
     * A candidate idle interval the employee may label (meeting, offline work...). Consecutive idle
     * events of one idle period extend the same candidate.
     */
    private static function idleCandidate(TrackingSession $session, int $from, int $to): void
    {
        $start = Carbon::createFromTimestamp($from, 'UTC');
        $end = Carbon::createFromTimestamp($to, 'UTC');
        $existing = IdleLabel::query()->where('session_id', $session->id)
            ->where('start_at', '<=', $start)->where('end_at', '>=', $start->copy()->subSeconds(5))
            ->orderByDesc('end_at')->first();
        if ($existing !== null) {
            if ($existing->end_at->getTimestamp() < $to) {
                $existing->forceFill(['end_at' => $end])->save();
            }

            return;
        }
        IdleLabel::query()->create(['session_id' => $session->id, 'start_at' => $start, 'end_at' => $end]);
    }
}
