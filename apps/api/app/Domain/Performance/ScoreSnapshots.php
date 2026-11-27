<?php

namespace App\Domain\Performance;

use App\Models\AuditEvent;
use App\Models\PolicyVersion;
use App\Models\ScoreEvidence;
use App\Models\ScoreSnapshot;
use App\Support\Audit;
use App\Support\Notifier;
use App\Support\Tz;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lifecycle of score snapshots (specification sections 13 and 16).
 *
 *   PROVISIONAL  the running month, recomputed nightly and on `score.recompute`
 *   FINAL        the month after it ended, computed exactly once and then frozen
 *   DISPUTED     frozen while a dispute is open
 *   OVERRIDDEN   frozen; the owner's override sits next to the preserved original
 *
 * Frozen snapshots are never recomputed. When their inputs change afterwards (reopened work, late
 * approvals, attendance corrections) the new provisional calculation is recorded as a
 * `score.recalculation` audit event for comparison and the owner is asked to review it; the snapshot
 * row itself is left exactly as it was. Scores support coaching only: nothing here touches pay.
 */
final class ScoreSnapshots
{
    public const FROZEN = ['FINAL', 'DISPUTED', 'OVERRIDDEN'];

    public const OPEN_DISPUTE = ['OPEN', 'UNDER_REVIEW'];

    public const DEFAULT_DISPUTE_WINDOW_DAYS = 7;

    public function __construct(private readonly ScoreCalculator $calculator) {}

    /* ------------------------------------------------------------------ periods and status */

    /** First day of the running month in the organization timezone. */
    public static function currentPeriodStart(): string
    {
        return Tz::monthStart(Tz::today());
    }

    public static function previousPeriodStart(): string
    {
        return Tz::monthStart(Tz::today(), -1);
    }

    public static function isFrozen(ScoreSnapshot $snapshot): bool
    {
        return in_array($snapshot->status, self::FROZEN, true);
    }

    /** True while the snapshot's month has not ended. */
    public static function isRunning(ScoreSnapshot $snapshot): bool
    {
        return $snapshot->period_start->toDateString() >= self::currentPeriodStart();
    }

    /**
     * Status of a snapshot with no open dispute: an override stays visible; a month that is still
     * running — or that was frozen by a dispute before it was ever finalized — goes back to
     * PROVISIONAL (the nightly run then finalizes it once); everything else is FINAL.
     */
    public static function baseStatus(ScoreSnapshot $snapshot): string
    {
        if ($snapshot->override) {
            return 'OVERRIDDEN';
        }
        $start = $snapshot->period_start->toDateString();
        if (self::isRunning($snapshot) || $snapshot->period_end->toDateString() < Tz::monthEnd($start)) {
            return 'PROVISIONAL';
        }

        return 'FINAL';
    }

    /** Dispute window from the SCORING policy the snapshot was computed under (proposed: seven days). */
    public static function disputeWindowDays(ScoreSnapshot $snapshot): int
    {
        $config = PolicyVersion::query()->where('type', 'SCORING')->where('version', $snapshot->policy_version)->first()?->config
            ?? PolicyVersion::approved('SCORING')?->config
            ?? [];
        $days = (int) ($config['disputeWindowDays'] ?? self::DEFAULT_DISPUTE_WINDOW_DAYS);

        return $days > 0 ? $days : self::DEFAULT_DISPUTE_WINDOW_DAYS;
    }

    /**
     * Provisional and already disputed snapshots can be disputed at any time; a finalized one within
     * the policy's window after it was computed.
     *
     * @return array{open:bool,deadline:?Carbon,days:int}
     */
    public static function disputeWindow(ScoreSnapshot $snapshot): array
    {
        $days = self::disputeWindowDays($snapshot);
        if (in_array($snapshot->status, ['PROVISIONAL', 'DISPUTED'], true)) {
            return ['open' => true, 'deadline' => null, 'days' => $days];
        }
        $deadline = $snapshot->computed_at->copy()->addDays($days);
        $running = self::isRunning($snapshot) || $snapshot->period_end->toDateString() >= Tz::today();

        return ['open' => $running || now()->lessThanOrEqualTo($deadline), 'deadline' => $deadline, 'days' => $days];
    }

    /* ------------------------------------------------------------------ compute */

    /**
     * Upsert the PROVISIONAL snapshot of the running month (period to date). Idempotent: the same
     * inputs give the same row. A frozen snapshot is left untouched.
     */
    public function refreshCurrent(string $employeeId): ?ScoreSnapshot
    {
        $today = Tz::today();
        $start = Tz::monthStart($today);

        return DB::transaction(function () use ($employeeId, $start, $today) {
            $existing = $this->forPeriod($employeeId, $start);
            if ($existing !== null && self::isFrozen($existing)) {
                $this->compare($existing);

                return $existing;
            }
            $calc = $this->calculator->compute($employeeId, $start, $today);
            if ($existing === null && $calc['coverageWeight'] <= 0) {
                return null; // nothing scheduled, committed or logged yet: no snapshot
            }

            return $this->store($existing, $employeeId, $start, $today, $calc, 'PROVISIONAL');
        });
    }

    /**
     * Finalize a month that has ended: one last calculation over the whole month, then FINAL.
     * Runs at most once per snapshot — a frozen snapshot only gets a comparison, never a new value.
     */
    public function finalize(string $employeeId, string $periodStart): ?ScoreSnapshot
    {
        $start = Tz::monthStart($periodStart);
        $end = Tz::monthEnd($start);
        if ($end >= Tz::today()) {
            return null; // the month is still running
        }

        return DB::transaction(function () use ($employeeId, $start, $end) {
            $existing = $this->forPeriod($employeeId, $start);
            if ($existing !== null && self::isFrozen($existing)) {
                $this->compare($existing);

                return $existing;
            }
            $calc = $this->calculator->compute($employeeId, $start, $end);
            if ($existing === null && $calc['coverageWeight'] <= 0) {
                return null;
            }
            $snapshot = $this->store($existing, $employeeId, $start, $end, $calc, 'FINAL');
            Audit::log('score.snapshot.finalize', 'ScoreSnapshot', $snapshot->id, [
                'after' => ['weightedScore' => $snapshot->weighted_score, 'coverageWeight' => $snapshot->coverage_weight, 'formulaVersion' => $snapshot->formula_version],
            ]);

            return $snapshot;
        });
    }

    /**
     * A fresh provisional calculation of a frozen snapshot's period, for comparison only. Returns
     * null when it matches the frozen values. A difference is recorded once per distinct result
     * (audit event) and the owner is notified the first time; the snapshot is never modified.
     */
    public function compare(ScoreSnapshot $frozen): ?array
    {
        $calc = $this->calculator->compute($frozen->employee_id, $frozen->period_start->toDateString(), $frozen->period_end->toDateString());
        $before = self::figures($frozen->weighted_score, (float) $frozen->coverage_weight, $frozen->components ?? []);
        $after = self::figures($calc['weightedScore'], $calc['coverageWeight'], $calc['components']);
        if ($before === $after) {
            return null;
        }

        $fingerprint = sha1(json_encode($after));
        $previous = AuditEvent::query()
            ->where('action', 'score.recalculation')->where('target_type', 'ScoreSnapshot')->where('target_id', $frozen->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->first();
        if (($previous?->change['after']['fingerprint'] ?? null) === $fingerprint) {
            return $calc; // this comparison is already on record
        }

        Audit::log('score.recalculation', 'ScoreSnapshot', $frozen->id, [
            'reason' => 'Inputs changed after the snapshot was frozen. Provisional recalculation recorded for comparison; the snapshot is unchanged.',
            'before' => $before + ['status' => $frozen->status],
            'after' => $after + ['status' => 'PROVISIONAL', 'formulaVersion' => $calc['formulaVersion'], 'fingerprint' => $fingerprint],
        ]);
        if ($previous === null) {
            Notifier::role(
                'OWNER', 'CORRECTION', 'Score recalculation to review',
                sprintf(
                    'Inputs changed after a %s snapshot was frozen. Provisional recalculation: %s (frozen: %s). The snapshot is unchanged.',
                    strtolower($frozen->status), self::show($calc['weightedScore']), self::show($frozen->weighted_score),
                ),
                "/scores/{$frozen->id}",
            );
        }

        return $calc;
    }

    /* ------------------------------------------------------------------ internals */

    /** The snapshot of the month starting at $periodStart (one per employee and month), locked. */
    private function forPeriod(string $employeeId, string $periodStart): ?ScoreSnapshot
    {
        return ScoreSnapshot::query()
            ->where('employee_id', $employeeId)
            ->whereDate('period_start', $periodStart)
            ->orderByDesc('period_end')
            ->lockForUpdate()
            ->first();
    }

    private function store(?ScoreSnapshot $snapshot, string $employeeId, string $start, string $end, array $calc, string $status): ScoreSnapshot
    {
        $snapshot ??= new ScoreSnapshot(['employee_id' => $employeeId, 'period_start' => $start]);
        $snapshot->forceFill([
            'period_end' => $end,
            'components' => $calc['components'],
            'coverage_weight' => $calc['coverageWeight'],
            'weighted_score' => $calc['weightedScore'],
            'status' => $status,
            'formula_version' => $calc['formulaVersion'],
            'policy_version' => $calc['policyVersion'],
            'computed_at' => now(),
        ])->save();

        // Evidence belongs to the calculation: replace it with the rows of this one.
        ScoreEvidence::query()->where('snapshot_id', $snapshot->id)->delete();
        $now = now();
        $rows = [];
        foreach ($calc['evidence'] as $e) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'organization_id' => $snapshot->organization_id,
                'snapshot_id' => $snapshot->id,
                'component' => $e['component'],
                'numerator' => $e['numerator'],
                'denominator' => $e['denominator'],
                'source_type' => $e['sourceType'],
                'source_id' => $e['sourceId'],
                'source_version' => $e['sourceVersion'],
                'label' => $e['label'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            ScoreEvidence::query()->insert($chunk);
        }

        return $snapshot;
    }

    /** The comparable figures of a calculation: score, coverage and each component's inputs. */
    private static function figures(?float $score, float $coverage, array $components): array
    {
        $out = ['weightedScore' => $score === null ? null : round($score, 1), 'coverageWeight' => round($coverage, 2), 'components' => []];
        foreach ($components as $c) {
            $out['components'][$c['key']] = [
                'value' => isset($c['value']) ? round((float) $c['value'], 2) : null,
                'numerator' => isset($c['numerator']) ? round((float) $c['numerator'], 2) : null,
                'denominator' => isset($c['denominator']) ? round((float) $c['denominator'], 2) : null,
            ];
        }

        return $out;
    }

    private static function show(?float $score): string
    {
        return $score === null ? 'N/A' : number_format($score, 1);
    }
}
