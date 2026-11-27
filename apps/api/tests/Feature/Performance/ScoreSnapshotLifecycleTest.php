<?php

namespace Tests\Feature\Performance;

use App\Models\AuditEvent;
use App\Models\Notification;
use App\Models\PayComponent;
use App\Models\ScoreEvidence;
use App\Models\ScoreSnapshot;
use App\Support\Outbox;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Snapshot lifecycle (sections 13 and 16, AC07): `scores:compute` upserts provisional snapshots,
 * finalizes an ended month exactly once and never touches frozen snapshots; `score.recompute`
 * refreshes the running month idempotently.
 */
class ScoreSnapshotLifecycleTest extends TestCase
{
    use BuildsScoreInputs;

    private function june(string $persona): ?ScoreSnapshot
    {
        return ScoreSnapshot::query()->where('employee_id', $this->emp($persona))->whereDate('period_start', '2025-06-01')->first();
    }

    private function july(string $persona): ?ScoreSnapshot
    {
        return ScoreSnapshot::query()->where('employee_id', $this->emp($persona))->whereDate('period_start', '2025-07-01')->first();
    }

    public function test_seeded_final_snapshot_is_left_untouched_and_the_running_month_is_recomputed(): void
    {
        $final = ScoreSnapshot::query()->findOrFail($this->id('score-emp-ali-prev'))->getRawOriginal();
        $disputed = ScoreSnapshot::query()->findOrFail($this->id('score-emp-fatima-prev'))->getRawOriginal();
        $payBefore = PayComponent::query()->count();

        $this->artisan('scores:compute')->assertExitCode(0);

        $this->assertSame($final, ScoreSnapshot::query()->findOrFail($this->id('score-emp-ali-prev'))->getRawOriginal());
        $this->assertSame($disputed, ScoreSnapshot::query()->findOrFail($this->id('score-emp-fatima-prev'))->getRawOriginal());

        $current = ScoreSnapshot::query()->findOrFail($this->id('score-emp-ali-cur'));
        $this->assertSame('PROVISIONAL', $current->status);
        $this->assertTrue($current->computed_at->greaterThan(now()->subMinute()));
        $this->assertSame(['A', 'O', 'Q', 'D', 'L'], array_column($current->components, 'key'));
        $this->assertSame(1, ScoreSnapshot::query()->where('employee_id', $this->emp('ali'))->whereDate('period_start', $current->period_start->toDateString())->count());
        $this->assertSame($payBefore, PayComponent::query()->count());

        // Idempotent: a second run gives the same figures and no extra rows.
        $count = ScoreSnapshot::query()->count();
        $evidence = ScoreEvidence::query()->where('snapshot_id', $current->id)->count();
        $this->artisan('scores:compute')->assertExitCode(0);
        $again = ScoreSnapshot::query()->findOrFail($current->id);
        $this->assertSame($count, ScoreSnapshot::query()->count());
        $this->assertSame($evidence, ScoreEvidence::query()->where('snapshot_id', $current->id)->count());
        $this->assertSame($current->components, $again->components);
        $this->assertSame($current->weighted_score, $again->weighted_score);
        $this->assertSame($final, ScoreSnapshot::query()->findOrFail($this->id('score-emp-ali-prev'))->getRawOriginal());

        $this->artisan('scores:compute --period=nonsense')->assertExitCode(2);
    }

    public function test_previous_month_is_finalized_once_and_a_later_reopen_only_yields_a_comparison(): void
    {
        $this->travelTo($this->local('2025-07-10', '07:00'));
        $this->useDemoOrganization();
        $tasks = $this->buildNormativeExample('hira');
        $this->day('hira', '2025-07-01', 480, 480);
        $this->day('hira', '2025-07-02', 480, 240); // no work logs yet: A = 75, L = 0 over the two scheduled days

        $this->artisan('scores:compute')->assertExitCode(0);

        $june = $this->june('hira');
        $this->assertNotNull($june);
        $this->assertSame(['FINAL', 88.0, 1.0, '2025-06-30'], [$june->status, $june->weighted_score, $june->coverage_weight, $june->period_end->toDateString()]);
        $this->assertSame([1, 1], [$june->formula_version, $june->policy_version]);
        $this->assertSame(10, ScoreEvidence::query()->where('snapshot_id', $june->id)->where('component', 'A')->count());
        $this->assertSame(2, ScoreEvidence::query()->where('snapshot_id', $june->id)->where('component', 'Q')->where('source_type', 'review_decision')->count());
        $this->assertTrue(AuditEvent::query()->where('action', 'score.snapshot.finalize')->where('target_id', $june->id)->exists());

        $july = $this->july('hira');
        $this->assertSame(['PROVISIONAL', 53.6, 0.35, '2025-07-10'], [$july->status, $july->weighted_score, $july->coverage_weight, $july->period_end->toDateString()]);
        // Employees with nothing scheduled, committed or logged get no snapshot.
        $this->assertNull($this->june('bilal'));
        $this->assertNull($this->july('bilal'));

        // Later the manager reopens accepted June work and an attendance day changes.
        $frozen = $june->getRawOriginal();
        $this->travelTo($this->local('2025-07-12', '07:00'));
        $this->reopen($tasks['first']);
        $this->artisan('scores:compute')->assertExitCode(0);

        $this->assertSame($frozen, $this->june('hira')->getRawOriginal()); // frozen: not a single column changed
        $this->assertSame(1, ScoreSnapshot::query()->where('employee_id', $this->emp('hira'))->whereDate('period_start', '2025-06-01')->count());
        $comparison = AuditEvent::query()->where('action', 'score.recalculation')->where('target_id', $june->id)->get();
        $this->assertCount(1, $comparison);
        $this->assertEqualsWithDelta(88.0, $comparison[0]->change['before']['weightedScore'], 0.0001);
        $this->assertSame('FINAL', $comparison[0]->change['before']['status']);
        // O 8/20 = 40, Q 80, D 8/16 = 50 -> 0.25*90 + 0.30*40 + 0.20*80 + 0.15*50 + 0.10*95 = 67.5
        $this->assertEqualsWithDelta(67.5, $comparison[0]->change['after']['weightedScore'], 0.0001);
        $this->assertSame('PROVISIONAL', $comparison[0]->change['after']['status']);
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('ayesha'))->where('title', 'Score recalculation to review')->count());

        // Running it again records nothing new and still changes nothing.
        $this->artisan('scores:compute --period=previous')->assertExitCode(0);
        $this->assertSame(1, AuditEvent::query()->where('action', 'score.recalculation')->where('target_id', $june->id)->count());
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('ayesha'))->where('title', 'Score recalculation to review')->count());
        $this->assertSame($frozen, $this->june('hira')->getRawOriginal());
    }

    public function test_a_stale_provisional_snapshot_is_finalized_over_the_whole_month(): void
    {
        $this->travelTo($this->local('2025-06-12', '07:00'));
        $this->useDemoOrganization();
        $this->buildNormativeExample('hira');

        $this->artisan('scores:compute --employee='.$this->emp('hira'))->assertExitCode(0);
        $provisional = $this->june('hira');
        $this->assertSame(['PROVISIONAL', '2025-06-12'], [$provisional->status, $provisional->period_end->toDateString()]);
        $this->assertNull($this->june('ali')); // --employee limits the run

        // --period=current never finalizes; the nightly run after month end does, on the same row.
        $this->travelTo($this->local('2025-07-01', '07:00'));
        $this->artisan('scores:compute --period=current')->assertExitCode(0);
        $this->assertSame('PROVISIONAL', $this->june('hira')->status);

        $this->artisan('scores:compute --period=previous')->assertExitCode(0);
        $final = $this->june('hira');
        $this->assertSame($provisional->id, $final->id);
        $this->assertSame(['FINAL', 88.0, '2025-06-30'], [$final->status, $final->weighted_score, $final->period_end->toDateString()]);
    }

    public function test_score_recompute_event_refreshes_the_running_month_and_respects_frozen_snapshots(): void
    {
        $this->travelTo($this->local('2025-07-10', '07:00'));
        $this->useDemoOrganization();
        $this->day('hira', '2025-07-01', 480, 480);
        $this->day('hira', '2025-07-02', 480, 240); // no work logs yet: A = 75, L = 0 over the two scheduled days

        DB::transaction(fn () => Outbox::emit('score.recompute', ['employeeId' => $this->emp('hira')]));
        $this->useDemoOrganization();
        $snapshot = $this->july('hira');
        $this->assertSame(['PROVISIONAL', 53.6, 0.35], [$snapshot->status, $snapshot->weighted_score, $snapshot->coverage_weight]);

        // New input, same event again: the same row is updated (idempotent upsert).
        $this->day('hira', '2025-07-03', 480, 480);
        DB::transaction(fn () => Outbox::emit('score.recompute', ['employeeId' => $this->emp('hira')]));
        $this->useDemoOrganization();
        $this->assertSame(1, ScoreSnapshot::query()->where('employee_id', $this->emp('hira'))->whereDate('period_start', '2025-07-01')->count());
        $this->assertSame(59.5, $this->july('hira')->weighted_score);
        $this->assertSame(6, ScoreEvidence::query()->where('snapshot_id', $snapshot->id)->count());

        // A disputed snapshot is frozen until the dispute is resolved.
        ScoreSnapshot::query()->whereKey($snapshot->id)->update(['status' => 'DISPUTED']);
        $frozen = $this->july('hira')->getRawOriginal();
        $this->day('hira', '2025-07-04', 480, 0, 'ABSENT');
        DB::transaction(fn () => Outbox::emit('score.recompute', ['employeeId' => $this->emp('hira')]));
        $this->useDemoOrganization();
        $this->assertSame($frozen, $this->july('hira')->getRawOriginal());

        // Malformed hints are ignored instead of retried forever.
        $event = DB::transaction(fn () => Outbox::emit('score.recompute', ['employeeId' => 'nobody']));
        $this->assertSame('PROCESSED', $event->fresh()->status);
    }
}
