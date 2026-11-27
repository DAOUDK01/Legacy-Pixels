<?php

namespace App\Domain\Performance;

use App\Models\ScoreDispute;
use App\Models\ScoreSnapshot;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Human review of scores (specification section 13): the employee sees the inputs and can dispute
 * them, a resolver records the outcome, and the owner can override with evidence while the original
 * calculation is preserved. None of this creates or changes pay.
 */
final class ScoreReview
{
    public const COMPONENTS = ['A', 'O', 'Q', 'D', 'L'];

    public const DECISIONS = ['UNDER_REVIEW', 'UPHELD', 'REJECTED'];

    /** A snapshot the caller may see, or 404 (a guessed id is indistinguishable from a missing one). */
    public static function visibleSnapshot(string $id): ScoreSnapshot
    {
        Authz::require('score.read');
        // A malformed id never reaches a uuid column (PostgreSQL would reject the query instead of 404).
        $snapshot = Str::isUuid($id) ? ScoreSnapshot::query()->find($id) : null;
        if ($snapshot === null || ! Authz::canSeeEmployee('score.read', $snapshot->employee_id)) {
            Api::notFound('Score snapshot not found.');
        }

        return $snapshot;
    }

    /** ScoreDetail: the snapshot with its disputes and what the caller may do with it. */
    public static function detail(ScoreSnapshot $snapshot): array
    {
        $isOwn = Authz::isSelf($snapshot->employee_id);
        $window = ScoreSnapshots::disputeWindow($snapshot);
        $disputes = ScoreDispute::query()->where('snapshot_id', $snapshot->id)->orderByDesc('created_at')->orderByDesc('id')->get();
        $hasOpenDispute = $disputes->contains(fn (ScoreDispute $d) => in_array($d->status, ScoreSnapshots::OPEN_DISPUTE, true));

        $blocked = null;
        if (! $isOwn) {
            $blocked = 'Only the employee can dispute their own score.';
        } elseif (! Authz::can('score.dispute')) {
            $blocked = 'Your role cannot raise disputes.';
        } elseif (! $window['open']) {
            $blocked = "The {$window['days']}-day dispute window for this finalized period has closed.";
        } elseif ($hasOpenDispute) {
            $blocked = 'You already have an open dispute on this snapshot.';
        }

        return Api::compact([
            'snapshot' => $snapshot->toApi(),
            'disputes' => Api::list($disputes),
            'isOwn' => $isOwn,
            'canDispute' => $blocked === null,
            'disputeBlockedReason' => $blocked,
            'disputeDeadline' => Api::ts($window['deadline']),
            'canOverride' => Authz::can('score.override') && ! $isOwn,
            'canResolve' => Authz::can('score.dispute.resolve') && ! $isOwn,
        ]);
    }

    /** The employee disputes their own snapshot; it is frozen as DISPUTED until every dispute is resolved. */
    public function raiseDispute(string $snapshotId, ?string $component, string $reason): ScoreDispute
    {
        return DB::transaction(function () use ($snapshotId, $component, $reason) {
            $snapshot = ScoreSnapshot::query()->lockForUpdate()->find($snapshotId) ?? Api::notFound('Score snapshot not found.');
            $detail = self::detail($snapshot); // re-checked under the lock: window, ownership, duplicates
            if (! $detail['canDispute']) {
                Api::policyBlocked($detail['disputeBlockedReason'] ?? 'Dispute not allowed.');
            }

            $dispute = ScoreDispute::query()->create([
                'snapshot_id' => $snapshot->id,
                'employee_id' => $snapshot->employee_id,
                'component' => $component,
                'reason' => $reason,
                'status' => 'OPEN',
            ]);
            if (! $snapshot->override) {
                $snapshot->forceFill(['status' => 'DISPUTED'])->save();
            }

            Audit::log('score.dispute.create', 'ScoreSnapshot', $snapshot->id, ['reason' => $reason]);
            Notifier::role(
                'OWNER', 'CORRECTION', 'New score dispute',
                (Ctx::employee()?->display_name ?? 'An employee').' disputed '.($component ? "component $component" : 'their score').'.',
                "/scores/{$snapshot->id}",
            );

            return $dispute->fresh();
        });
    }

    /** A dispute the caller may decide: it exists, is not their own and is not resolved yet. */
    public static function decidableDispute(string $id, bool $lock = false): ScoreDispute
    {
        $query = ScoreDispute::query();
        $dispute = (Str::isUuid($id) ? ($lock ? $query->lockForUpdate() : $query)->find($id) : null) ?? Api::notFound('Dispute not found.');
        if (Authz::isSelf($dispute->employee_id)) {
            Api::forbidden('You cannot resolve your own dispute.');
        }
        if (in_array($dispute->status, ['UPHELD', 'REJECTED'], true)) {
            Api::invalidTransition('This dispute is already resolved.');
        }

        return $dispute;
    }

    /**
     * Record UNDER_REVIEW, UPHELD or REJECTED. Upholding does not change the score by itself (that
     * takes an owner override with evidence); once no dispute is open the snapshot returns to its
     * base status.
     */
    public function decide(string $disputeId, string $status, string $resolution): ScoreDispute
    {
        return DB::transaction(function () use ($disputeId, $status, $resolution) {
            $dispute = self::decidableDispute($disputeId, true);
            $resolved = $status !== 'UNDER_REVIEW';
            $before = $dispute->status;
            $dispute->forceFill(array_filter([
                'status' => $status,
                'resolution' => $resolution !== '' ? $resolution : null,
                'reviewer_id' => Ctx::employeeId() ?? Ctx::userId(),
                'resolved_at' => $resolved ? now() : null,
            ], static fn ($v) => $v !== null))->save();

            if ($resolved) {
                $snapshot = ScoreSnapshot::query()->lockForUpdate()->find($dispute->snapshot_id);
                $stillOpen = ScoreDispute::query()->where('snapshot_id', $dispute->snapshot_id)->where('id', '!=', $dispute->id)
                    ->whereIn('status', ScoreSnapshots::OPEN_DISPUTE)->exists();
                if ($snapshot !== null && ! $stillOpen) {
                    $snapshot->forceFill(['status' => ScoreSnapshots::baseStatus($snapshot)])->save();
                }
            }

            Audit::log('score.dispute.'.strtolower($status), 'ScoreDispute', $dispute->id, [
                'reason' => $resolution !== '' ? $resolution : null,
                'before' => ['status' => $before],
                'after' => ['status' => $status],
            ]);
            Notifier::employee(
                $dispute->employee_id, 'CORRECTION',
                'Score dispute '.($status === 'UNDER_REVIEW' ? 'under review' : strtolower($status)),
                $resolution !== '' ? $resolution : 'Your dispute is being reviewed.',
                "/scores/{$dispute->snapshot_id}",
            );

            return $dispute;
        });
    }

    /**
     * Owner override with evidence. The computed score and components stay on the snapshot untouched
     * (and a copy of the original is kept inside the override record); the snapshot is frozen as
     * OVERRIDDEN.
     */
    public function override(string $snapshotId, float $score, string $reason, string $evidence): ScoreSnapshot
    {
        return DB::transaction(function () use ($snapshotId, $score, $reason, $evidence) {
            $snapshot = ScoreSnapshot::query()->lockForUpdate()->find($snapshotId) ?? Api::notFound('Score snapshot not found.');
            if (Authz::isSelf($snapshot->employee_id)) {
                Api::forbidden('You cannot override your own score.');
            }

            $previous = $snapshot->override;
            $before = ['score' => $previous['score'] ?? $snapshot->weighted_score, 'status' => $snapshot->status];
            $snapshot->forceFill([
                'override' => [
                    'score' => round($score, 1),
                    'reason' => "$reason (evidence: $evidence)",
                    'by' => Ctx::employeeId() ?? Ctx::userId(),
                    'at' => Api::ts(now()),
                    'evidence' => $evidence,
                    'original' => $previous['original'] ?? [
                        'weightedScore' => $snapshot->weighted_score,
                        'coverageWeight' => $snapshot->coverage_weight,
                        'status' => $snapshot->status,
                        'computedAt' => Api::ts($snapshot->computed_at),
                        'components' => $snapshot->components,
                    ],
                ],
                'status' => 'OVERRIDDEN',
            ])->save();

            Audit::log('score.override', 'ScoreSnapshot', $snapshot->id, [
                'reason' => $reason,
                'before' => $before,
                'after' => ['score' => $snapshot->override['score'], 'original' => $snapshot->weighted_score, 'evidence' => $evidence],
            ]);
            Notifier::employee(
                $snapshot->employee_id, 'CORRECTION', 'Score override recorded',
                'The owner recorded an override with evidence. Your original computed score is preserved.',
                "/scores/{$snapshot->id}",
            );

            return $snapshot;
        });
    }
}
