<?php

namespace App\Domain\Monitoring;

use App\Models\ActivityEvent;
use App\Models\TrackingSession;

/**
 * Per-application and per-domain durations of a session, aggregated from accepted activity events.
 * Quarantined events are never counted. Totals per kind are bounded by the time the session was
 * actually collecting, so overlapping intervals can never add up to more time than the session
 * (specification section 11).
 */
final class ActivitySummary
{
    /** @return list<array{label:string,kind:'APP'|'DOMAIN',minutes:int}> */
    public static function forSession(TrackingSession $session): array
    {
        $totals = ActivityEvent::query()
            ->where('session_id', $session->id)
            ->where('reconciliation_status', 'ACCEPTED')
            ->whereIn('kind', ['APP_INTERVAL', 'DOMAIN_INTERVAL'])
            ->selectRaw('kind, app, domain, SUM(duration_ms) AS total_ms')
            ->groupBy('kind', 'app', 'domain')
            ->get();

        $raw = ['APP' => [], 'DOMAIN' => []];
        foreach ($totals as $row) {
            $kind = $row->kind === 'APP_INTERVAL' ? 'APP' : 'DOMAIN';
            $label = $kind === 'APP' ? $row->app : $row->domain;
            if ($label === null || $label === '') {
                continue;
            }
            $raw[$kind][$label] = ($raw[$kind][$label] ?? 0) + ((int) $row->total_ms) / 60000;
        }

        $cap = max(0, (int) $session->active_minutes + (int) $session->idle_minutes);
        $out = [];
        foreach ($raw as $kind => $labels) {
            foreach (self::bounded($labels, $cap) as $label => $minutes) {
                $out[] = ['label' => (string) $label, 'kind' => $kind, 'minutes' => $minutes];
            }
        }
        usort($out, static fn (array $a, array $b) => [$a['kind'], $b['minutes'], $a['label']] <=> [$b['kind'], $a['minutes'], $b['label']]);

        return $out;
    }

    /**
     * Whole minutes per label whose sum never exceeds $cap. When the raw total is larger (overlapping
     * intervals), every label is scaled down proportionally.
     *
     * @param  array<string,float>  $minutes
     * @return array<string,int>
     */
    public static function bounded(array $minutes, int $cap): array
    {
        $rounded = array_map(static fn (float|int $m) => (int) round($m), $minutes);
        if (array_sum($rounded) <= $cap) {
            return $rounded;
        }
        $sum = array_sum($minutes);
        $factor = $sum > 0 ? min(1, $cap / $sum) : 0;
        $floors = array_map(static fn (float|int $m) => (int) floor($m * $factor), $minutes);
        $left = $cap - array_sum($floors);
        $fractions = array_map(static fn (float|int $m) => $m * $factor - floor($m * $factor), $minutes);
        arsort($fractions);
        foreach (array_keys($fractions) as $label) {
            if ($left <= 0) {
                break;
            }
            if ($fractions[$label] > 0) {
                $floors[$label]++;
                $left--;
            }
        }

        return $floors;
    }
}
