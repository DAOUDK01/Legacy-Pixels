<?php

namespace Tests\Feature\Performance;

use App\Models\AuditEvent;
use App\Models\Notification;
use App\Models\PayComponent;
use App\Models\ScoreDispute;
use App\Models\ScoreSnapshot;
use App\Support\Api;
use Database\Seeders\Demo;
use Tests\TestCase;

/**
 * Score snapshots, disputes and overrides over the seeded demo snapshots (specification section 13):
 * scope (self / team / organization), the dispute window, duplicate disputes, resolution and the
 * owner override. Scores are for coaching only — nothing here may create pay.
 */
class ScoreApiTest extends TestCase
{
    private function snap(string $persona, string $period = 'prev'): string
    {
        return $this->id("score-emp-$persona-$period");
    }

    /** A snapshot for someone outside Hamza's teams (Sana reports to the owner). */
    private function snapshotFor(string $persona, array $extra = []): ScoreSnapshot
    {
        $template = ScoreSnapshot::query()->findOrFail($this->snap('ali'));

        return ScoreSnapshot::query()->create($extra + [
            'organization_id' => Demo::org(), 'employee_id' => $this->emp($persona),
            'period_start' => $template->period_start->toDateString(), 'period_end' => $template->period_end->toDateString(),
            'components' => $template->components, 'coverage_weight' => 1, 'weighted_score' => 91.0, 'status' => 'FINAL',
            'formula_version' => 1, 'policy_version' => 1, 'computed_at' => now()->subDay(),
        ]);
    }

    /* ------------------------------------------------------------------ scope */

    public function test_employee_sees_only_their_own_snapshots(): void
    {
        $list = $this->as('ali')->getApi('/scores')->assertOk();
        $list->assertJsonPath('scope', 'self')->assertJsonPath('currentPeriodStart', now()->setTimezone('Asia/Karachi')->startOfMonth()->toDateString());
        $this->assertCount(2, $list->json('items'));
        foreach ($list->json('items') as $item) {
            $this->assertSame($this->emp('ali'), $item['employeeId']);
        }
        // Newest period first.
        $this->assertSame([$this->snap('ali', 'cur'), $this->snap('ali')], array_column($list->json('items'), 'id'));

        // A colleague's snapshot is not there, whether listed, filtered or fetched by id.
        $this->assertSame([], $this->getApi('/scores?employeeId='.$this->emp('fatima'))->assertOk()->json('items'));
        $this->assertApiError($this->getApi('/scores/'.$this->snap('fatima')), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/scores/'.$this->snap('fatima', 'cur').'/disputes', ['reason' => 'This is not my score at all.']), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/scores/not-a-uuid'), 404, 'NOT_FOUND');
        $this->assertSame([], $this->getApi('/disputes')->assertOk()->json('items'));
    }

    public function test_snapshot_shape_matches_the_portal_contract(): void
    {
        $detail = $this->as('ali')->getApi('/scores/'.$this->snap('ali'))->assertOk();
        $this->assertSame(['snapshot', 'disputes', 'isOwn', 'canDispute', 'disputeBlockedReason', 'disputeDeadline', 'canOverride', 'canResolve'], array_keys($detail->json()));
        $snapshot = $detail->json('snapshot');
        $this->assertSame(['id', 'employeeId', 'periodStart', 'periodEnd', 'components', 'coverageWeight', 'weightedScore', 'status', 'formulaVersion', 'computedAt'], array_keys($snapshot));
        $this->assertEqualsWithDelta(88.0, $snapshot['weightedScore'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $snapshot['coverageWeight'], 0.0001);
        $this->assertSame('FINAL', $snapshot['status']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $snapshot['periodStart']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $snapshot['computedAt']);
        $this->assertSame(['A', 'O', 'Q', 'D', 'L'], array_column($snapshot['components'], 'key'));
        $this->assertSame(['key', 'label', 'weight', 'numerator', 'denominator', 'value', 'provisional', 'explanation', 'sources'], array_keys($snapshot['components'][1]));
        $this->assertSame(['type', 'id', 'label'], array_keys($snapshot['components'][1]['sources'][0]));
        $detail->assertJsonPath('isOwn', true)->assertJsonPath('canOverride', false)->assertJsonPath('canResolve', false)->assertJsonPath('disputes', []);

        // A partial-coverage snapshot keeps N/A components as explicit nulls.
        $hira = $this->as('hira')->getApi('/scores/'.$this->snap('hira'))->assertOk();
        $this->assertNull($hira->json('snapshot.components.1.value'));
        $this->assertArrayHasKey('value', $hira->json('snapshot.components.1'));
        $this->assertEqualsWithDelta(0.35, $hira->json('snapshot.coverageWeight'), 0.0001);
    }

    public function test_manager_sees_team_and_owner_sees_everyone(): void
    {
        $outside = $this->snapshotFor('sana');

        $team = $this->as('hamza')->getApi('/scores')->assertOk()->assertJsonPath('scope', 'team');
        $employees = collect($team->json('items'))->pluck('employeeId')->unique();
        foreach (['ali', 'fatima', 'usman', 'hira', 'zara'] as $member) {
            $this->assertContains($this->emp($member), $employees);
        }
        $this->assertNotContains($this->emp('sana'), $employees);
        $this->getApi('/scores/'.$this->snap('usman'))->assertOk()->assertJsonPath('isOwn', false)->assertJsonPath('canDispute', false)
            ->assertJsonPath('disputeBlockedReason', 'Only the employee can dispute their own score.')
            ->assertJsonPath('canOverride', false)->assertJsonPath('canResolve', false);
        $this->assertApiError($this->getApi("/scores/{$outside->id}"), 404, 'NOT_FOUND');

        // Period filter: previous = periods before the running month, sorted by score.
        $previous = $this->getApi('/scores?period=previous')->assertOk()->json('items');
        $this->assertCount(5, $previous);
        $this->assertSame(array_map(fn ($p) => $this->emp($p), ['zara', 'fatima', 'hira', 'ali', 'usman']), array_column($previous, 'employeeId'));
        $this->assertNull($previous[2]['components'][1]['value']); // Hira: no committed output, normalized score
        $current = $this->getApi('/scores?period=current')->assertOk()->json('items');
        $this->assertCount(3, $current);
        foreach ($current as $item) {
            $this->assertSame('PROVISIONAL', $item['status']);
        }
        $this->assertCount(2, $this->getApi('/scores?employeeId='.$this->emp('fatima'))->json('items'));
        // The disputes queue is visible to the manager but only a resolver may decide.
        $this->assertSame([$this->id('dsp-1')], array_column($this->getApi('/disputes?status=open')->assertOk()->json('items'), 'id'));

        $all = $this->as('ayesha')->getApi('/scores')->assertOk()->assertJsonPath('scope', 'organization');
        $this->assertCount(9, $all->json('items'));
        $this->getApi("/scores/{$outside->id}")->assertOk()->assertJsonPath('canOverride', true)->assertJsonPath('canResolve', true);

        // Generic list paging keeps the extra keys.
        $page = $this->getApi('/scores?limit=4')->assertOk();
        $this->assertCount(4, $page->json('items'));
        $this->assertNotNull($page->json('nextCursor'));
        $this->assertSame('organization', $page->json('scope'));
    }

    public function test_roles_without_score_permissions_are_denied(): void
    {
        $this->assertApiError($this->as('nadia')->getApi('/scores'), 403, 'FORBIDDEN');
        $this->assertApiError($this->getApi('/scores/'.$this->snap('ali')), 403, 'FORBIDDEN');
        $this->assertApiError($this->getApi('/disputes'), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi('/disputes/'.$this->id('dsp-1').'/decision', ['status' => 'UPHELD', 'resolution' => 'Checked.']), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi('/scores/'.$this->snap('ali').'/override', ['score' => 90, 'reason' => 'Because', 'evidence' => 'Doc']), 403, 'FORBIDDEN');

        // An administrator only has an employee's view of scores: their own, nothing else.
        $this->as('bilal')->getApi('/scores')->assertOk()->assertJsonPath('scope', 'self')->assertJsonPath('items', []);
        $this->assertApiError($this->getApi('/scores/'.$this->snap('ali')), 404, 'NOT_FOUND');

        $this->assertApiError($this->asGuest()->getApi('/scores'), 401, 'AUTH_REQUIRED');
    }

    /* ------------------------------------------------------------------ disputes */

    public function test_employee_disputes_a_provisional_snapshot_and_cannot_open_a_second_dispute(): void
    {
        $id = $this->snap('ali', 'cur');
        $this->as('ali')->getApi("/scores/$id")->assertOk()->assertJsonPath('canDispute', true)
            ->assertJsonMissingPath('disputeBlockedReason')->assertJsonMissingPath('disputeDeadline');

        $payBefore = PayComponent::query()->count();
        $created = $this->postApi("/scores/$id/disputes", ['component' => 'O', 'reason' => 'The guidelines task is due later this month.'])->assertStatus(201);
        $this->assertSame(['id', 'snapshotId', 'employeeId', 'component', 'reason', 'status', 'createdAt'], array_keys($created->json()));
        $created->assertJsonPath('snapshotId', $id)->assertJsonPath('employeeId', $this->emp('ali'))->assertJsonPath('component', 'O')->assertJsonPath('status', 'OPEN');

        $detail = $this->getApi("/scores/$id")->assertOk();
        $detail->assertJsonPath('snapshot.status', 'DISPUTED')->assertJsonPath('disputes.0.id', $created->json('id'))
            ->assertJsonPath('canDispute', false)->assertJsonPath('disputeBlockedReason', 'You already have an open dispute on this snapshot.');
        $this->assertApiError($this->postApi("/scores/$id/disputes", ['reason' => 'A second dispute on the same snapshot.']), 422, 'POLICY_BLOCKED');
        $this->assertSame(1, ScoreDispute::query()->where('snapshot_id', $id)->count());

        // Audited, the owner is notified after commit, and no pay record was created.
        $this->assertTrue(AuditEvent::query()->where('action', 'score.dispute.create')->where('target_id', $id)->where('actor_id', $this->usr('ali'))->exists());
        $notice = Notification::query()->where('user_id', $this->usr('ayesha'))->where('title', 'New score dispute')->first();
        $this->assertSame('Ali Hassan disputed component O.', $notice?->body);
        $this->assertSame("/scores/$id", $notice?->href);
        $this->assertSame($payBefore, PayComponent::query()->count());

        // Rejecting it returns the running month to PROVISIONAL (it is recomputed again from then on).
        $this->as('ayesha')->postApi('/disputes/'.$created->json('id').'/decision', ['status' => 'REJECTED', 'resolution' => 'Due date confirmed with the manager.'])->assertOk();
        $this->assertSame('PROVISIONAL', ScoreSnapshot::query()->findOrFail($id)->status);
    }

    public function test_dispute_validation_and_ownership_rules(): void
    {
        $id = $this->snap('ali', 'cur');
        $short = $this->as('ali')->postApi("/scores/$id/disputes", ['reason' => 'too short']);
        $this->assertApiError($short, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'Describe what looks wrong (at least 10 characters).');
        $bad = $this->postApi("/scores/$id/disputes", ['reason' => 'The attendance input looks wrong.', 'component' => 'X']);
        $this->assertApiError($bad, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.component', 'Unknown component.');
        $unknown = $this->postApi("/scores/$id/disputes", ['reason' => 'The attendance input looks wrong.', 'status' => 'UPHELD']);
        $this->assertApiError($unknown, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.status', 'Unknown property.');
        $this->assertSame('PROVISIONAL', ScoreSnapshot::query()->findOrFail($id)->status);

        // Only the employee disputes their own score: not the manager, not the owner.
        $manager = $this->as('hamza')->postApi("/scores/$id/disputes", ['reason' => 'Raising this on behalf of Ali.']);
        $this->assertApiError($manager, 422, 'POLICY_BLOCKED')->assertJsonPath('message', 'Only the employee can dispute their own score.');
        $this->assertApiError($this->as('ayesha')->postApi("/scores/$id/disputes", ['reason' => 'Raising this on behalf of Ali.']), 422, 'POLICY_BLOCKED');
        $this->assertSame(0, ScoreDispute::query()->where('snapshot_id', $id)->count());

        // A whole-score dispute has no component.
        $whole = $this->as('ali')->postApi("/scores/$id/disputes", ['reason' => 'Several inputs look out of date.', 'component' => ''])->assertStatus(201);
        $whole->assertJsonMissingPath('component');
    }

    public function test_finalized_snapshot_can_be_disputed_only_inside_the_policy_window(): void
    {
        $id = $this->snap('ali');
        // Seeded: finalized eight days ago, so the seven-day window has closed.
        $closed = $this->as('ali')->getApi("/scores/$id")->assertOk();
        $closed->assertJsonPath('canDispute', false)->assertJsonPath('disputeBlockedReason', 'The 7-day dispute window for this finalized period has closed.');
        $this->assertApiError($this->postApi("/scores/$id/disputes", ['reason' => 'The output input is missing a task.']), 422, 'POLICY_BLOCKED');

        // Finalized two days ago: open until computed_at + 7 days.
        $computedAt = now()->subDays(2)->startOfSecond();
        ScoreSnapshot::query()->whereKey($id)->update(['computed_at' => $computedAt]);
        $open = $this->getApi("/scores/$id")->assertOk();
        $open->assertJsonPath('canDispute', true)->assertJsonPath('disputeDeadline', Api::ts($computedAt->copy()->addDays(7)))->assertJsonMissingPath('disputeBlockedReason');

        $this->travelTo(now()->addDays(4));
        $this->as('ali')->getApi("/scores/$id")->assertOk()->assertJsonPath('canDispute', true);

        $this->travelTo(now()->addDays(2));
        $late = $this->as('ali')->postApi("/scores/$id/disputes", ['reason' => 'The output input is missing a task.']);
        $this->assertApiError($late, 422, 'POLICY_BLOCKED')->assertJsonPath('message', 'The 7-day dispute window for this finalized period has closed.');
        $this->assertSame('FINAL', ScoreSnapshot::query()->findOrFail($id)->status);

        // Inside the window the dispute is accepted and the snapshot becomes DISPUTED.
        $this->travelBack();
        $this->as('ali')->postApi("/scores/$id/disputes", ['reason' => 'The output input is missing a task.'])->assertStatus(201);
        $this->assertSame('DISPUTED', ScoreSnapshot::query()->findOrFail($id)->status);
    }

    public function test_seeded_open_dispute_blocks_a_duplicate_and_is_listed_with_its_period(): void
    {
        $id = $this->snap('fatima');
        $detail = $this->as('fatima')->getApi("/scores/$id")->assertOk();
        $detail->assertJsonPath('snapshot.status', 'DISPUTED')->assertJsonPath('disputes.0.id', $this->id('dsp-1'))->assertJsonPath('disputes.0.component', 'D')
            ->assertJsonPath('canDispute', false)->assertJsonPath('disputeBlockedReason', 'You already have an open dispute on this snapshot.')
            ->assertJsonMissingPath('disputeDeadline');
        $this->assertApiError($this->postApi("/scores/$id/disputes", ['reason' => 'Raising the same point once more.']), 422, 'POLICY_BLOCKED');

        $snapshot = ScoreSnapshot::query()->findOrFail($id);
        $mine = $this->getApi('/disputes')->assertOk();
        $this->assertCount(1, $mine->json('items'));
        $mine->assertJsonPath('items.0.id', $this->id('dsp-1'))->assertJsonPath('items.0.status', 'OPEN')
            ->assertJsonPath('items.0.periodStart', $snapshot->period_start->toDateString())->assertJsonPath('items.0.periodEnd', $snapshot->period_end->toDateString());

        $this->assertCount(1, $this->as('ayesha')->getApi('/disputes?status=open')->assertOk()->json('items'));
        $this->assertCount(1, $this->getApi('/disputes?status=OPEN')->json('items'));
        $this->assertCount(0, $this->getApi('/disputes?status=UPHELD')->json('items'));
        $this->assertCount(1, $this->getApi('/disputes')->json('items'));
    }

    public function test_resolver_moves_a_dispute_through_review_to_a_final_decision(): void
    {
        $dispute = $this->id('dsp-1');
        $snapshot = $this->snap('fatima');
        $scoreBefore = ScoreSnapshot::query()->findOrFail($snapshot)->weighted_score;

        // Managers can read the queue but cannot decide; unknown ids are 404.
        $this->assertApiError($this->as('hamza')->postApi("/disputes/$dispute/decision", ['status' => 'UPHELD', 'resolution' => 'Baseline moved.']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('ayesha')->postApi('/disputes/'.$this->id('dsp-missing').'/decision', ['status' => 'UPHELD', 'resolution' => 'Baseline moved.']), 404, 'NOT_FOUND');

        $invalid = $this->postApi("/disputes/$dispute/decision", ['status' => 'OPEN']);
        $this->assertApiError($invalid, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.status', 'Choose under review, upheld or rejected.');
        $missing = $this->postApi("/disputes/$dispute/decision", ['status' => 'UPHELD', 'resolution' => 'ok']);
        $this->assertApiError($missing, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.resolution', 'Record the outcome and evidence considered.');

        $review = $this->postApi("/disputes/$dispute/decision", ['status' => 'UNDER_REVIEW', 'resolution' => ''])->assertOk();
        $review->assertJsonPath('status', 'UNDER_REVIEW')->assertJsonMissingPath('resolution');
        $this->assertSame('DISPUTED', ScoreSnapshot::query()->findOrFail($snapshot)->status);
        $this->assertSame('Your dispute is being reviewed.', Notification::query()->where('user_id', $this->usr('fatima'))->where('title', 'Score dispute under review')->value('body'));

        $resolution = 'Baseline revision approved on the icon set; deadline input corrected by override.';
        $upheld = $this->postApi("/disputes/$dispute/decision", ['status' => 'UPHELD', 'resolution' => $resolution])->assertOk();
        $this->assertSame(['id', 'snapshotId', 'employeeId', 'component', 'reason', 'status', 'resolution', 'createdAt'], array_keys($upheld->json()));
        $upheld->assertJsonPath('status', 'UPHELD')->assertJsonPath('resolution', $resolution);

        // Upholding does not change the score; with no dispute left the finalized month is FINAL again.
        $after = ScoreSnapshot::query()->findOrFail($snapshot);
        $this->assertSame('FINAL', $after->status);
        $this->assertSame($scoreBefore, $after->weighted_score);
        $row = ScoreDispute::query()->findOrFail($dispute);
        $this->assertSame($this->emp('ayesha'), $row->reviewer_id);
        $this->assertNotNull($row->resolved_at);
        $this->assertTrue(AuditEvent::query()->where('action', 'score.dispute.upheld')->where('target_type', 'ScoreDispute')->where('target_id', $dispute)->exists());
        $this->assertSame($resolution, Notification::query()->where('user_id', $this->usr('fatima'))->where('title', 'Score dispute upheld')->value('body'));

        $again = $this->postApi("/disputes/$dispute/decision", ['status' => 'REJECTED', 'resolution' => 'Changed my mind.']);
        $this->assertApiError($again, 409, 'INVALID_TRANSITION');
        $this->assertSame('UPHELD', ScoreDispute::query()->findOrFail($dispute)->status);
        $this->assertCount(1, $this->getApi('/disputes?status=UPHELD')->json('items'));
        $this->assertCount(0, $this->getApi('/disputes?status=open')->json('items'));
    }

    public function test_nobody_resolves_a_dispute_on_their_own_score(): void
    {
        $own = $this->snapshotFor('ayesha', ['status' => 'PROVISIONAL']);
        $dispute = $this->as('ayesha')->postApi("/scores/{$own->id}/disputes", ['reason' => 'My own attendance input looks wrong.'])->assertStatus(201)->json('id');
        $this->getApi("/scores/{$own->id}")->assertOk()->assertJsonPath('isOwn', true)->assertJsonPath('canResolve', false)->assertJsonPath('canOverride', false);

        $denied = $this->postApi("/disputes/$dispute/decision", ['status' => 'UPHELD', 'resolution' => 'I agree with myself.']);
        $this->assertApiError($denied, 403, 'FORBIDDEN')->assertJsonPath('message', 'You cannot resolve your own dispute.');
        $this->assertSame('OPEN', ScoreDispute::query()->findOrFail($dispute)->status);
    }

    /* ------------------------------------------------------------------ override */

    public function test_owner_override_requires_evidence_and_preserves_the_original_score(): void
    {
        $id = $this->snap('ali');
        $before = ScoreSnapshot::query()->findOrFail($id);
        $payBefore = PayComponent::query()->count();

        $this->assertApiError($this->as('hamza')->postApi("/scores/$id/override", ['score' => 95, 'reason' => 'Great month', 'evidence' => 'Notes']), 403, 'FORBIDDEN');

        $invalid = $this->as('ayesha')->postApi("/scores/$id/override", ['score' => 101, 'reason' => 'no', 'evidence' => '']);
        $this->assertApiError($invalid, 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.score', 'Enter a score between 0 and 100.')
            ->assertJsonPath('fieldErrors.reason', 'A reason is required.')
            ->assertJsonPath('fieldErrors.evidence', 'Reference the evidence for this override.');
        $noEvidence = $this->postApi("/scores/$id/override", ['score' => 91, 'reason' => 'Deadline input was wrong']);
        $this->assertApiError($noEvidence, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.evidence', 'Reference the evidence for this override.');
        $this->assertNull(ScoreSnapshot::query()->findOrFail($id)->override);

        $ok = $this->postApi("/scores/$id/override", ['score' => 91.26, 'reason' => 'Late flag used the old baseline', 'evidence' => 'Baseline revision BR-118'])->assertOk();
        $ok->assertJsonPath('snapshot.status', 'OVERRIDDEN')->assertJsonPath('snapshot.override.by', $this->emp('ayesha'))
            ->assertJsonPath('snapshot.override.reason', 'Late flag used the old baseline (evidence: Baseline revision BR-118)')
            ->assertJsonPath('isOwn', false)->assertJsonPath('canOverride', true);
        $this->assertSame(['score', 'reason', 'by', 'at'], array_keys($ok->json('snapshot.override')));
        $this->assertEqualsWithDelta(91.3, $ok->json('snapshot.override.score'), 0.0001);
        $this->assertEqualsWithDelta(88.0, $ok->json('snapshot.weightedScore'), 0.0001); // the original stays

        $after = ScoreSnapshot::query()->findOrFail($id);
        $this->assertSame('OVERRIDDEN', $after->status);
        $this->assertSame(88.0, $after->weighted_score);
        $this->assertSame($before->components, $after->components);
        $this->assertEquals($before->computed_at, $after->computed_at);
        $this->assertSame('Baseline revision BR-118', $after->override['evidence']);
        $this->assertEqualsWithDelta(88.0, $after->override['original']['weightedScore'], 0.0001);
        $this->assertSame('FINAL', $after->override['original']['status']);
        $this->assertSame($before->components, $after->override['original']['components']);

        $audit = AuditEvent::query()->where('action', 'score.override')->where('target_id', $id)->firstOrFail();
        $this->assertSame('Late flag used the old baseline', $audit->reason);
        $this->assertEqualsWithDelta(88.0, $audit->change['before']['score'], 0.0001);
        $this->assertSame('FINAL', $audit->change['before']['status']);
        $this->assertEqualsWithDelta(91.3, $audit->change['after']['score'], 0.0001);
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('ali'))->where('title', 'Score override recorded')->exists());
        $this->assertSame($payBefore, PayComponent::query()->count()); // coaching only: never a pay line

        // The employee sees the override next to the preserved original.
        $mine = $this->as('ali')->getApi("/scores/$id")->assertOk();
        $this->assertEqualsWithDelta(91.3, $mine->json('snapshot.override.score'), 0.0001);
        $this->assertEqualsWithDelta(88.0, $mine->json('snapshot.weightedScore'), 0.0001);
        $mine->assertJsonPath('snapshot.status', 'OVERRIDDEN');
    }

    public function test_owner_cannot_override_their_own_score(): void
    {
        $own = $this->snapshotFor('ayesha');
        $denied = $this->as('ayesha')->postApi("/scores/{$own->id}/override", ['score' => 100, 'reason' => 'I deserve it', 'evidence' => 'Trust me']);
        $this->assertApiError($denied, 403, 'FORBIDDEN')->assertJsonPath('message', 'You cannot override your own score.');
        $fresh = ScoreSnapshot::query()->findOrFail($own->id);
        $this->assertNull($fresh->override);
        $this->assertSame('FINAL', $fresh->status);
    }

    public function test_an_override_survives_dispute_resolution(): void
    {
        $id = $this->snap('fatima');
        $scoreBefore = ScoreSnapshot::query()->findOrFail($id)->weighted_score;
        $this->as('ayesha')->postApi("/scores/$id/override", ['score' => 94, 'reason' => 'Deadline input corrected', 'evidence' => 'Baseline revision on the icon set'])
            ->assertOk()->assertJsonPath('snapshot.status', 'OVERRIDDEN');
        $this->postApi('/disputes/'.$this->id('dsp-1').'/decision', ['status' => 'UPHELD', 'resolution' => 'Corrected through the override.'])->assertOk();

        $snapshot = ScoreSnapshot::query()->findOrFail($id);
        $this->assertSame('OVERRIDDEN', $snapshot->status);
        $this->assertSame($scoreBefore, $snapshot->weighted_score);
    }
}
