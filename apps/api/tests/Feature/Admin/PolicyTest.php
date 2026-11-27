<?php

namespace Tests\Feature\Admin;

use App\Models\AuditEvent;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\PolicyVersion;
use Tests\TestCase;

/** Versioned policies: draft, submit, owner approval, supersede, impact preview (sections 12, 15, 28). */
class PolicyTest extends TestCase
{
    private function draftBody(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'ATTENDANCE',
            'title' => 'Attendance & shifts v3',
            'summary' => 'Grace period extended to 15 minutes.',
            'config' => ['graceMinutes' => 15, 'autoCloseHours' => 2, 'webCheckInAllowed' => true],
            'effectiveFrom' => now()->addDays(14)->toDateString(),
        ];
    }

    public function test_list_is_sorted_by_type_and_version_with_impact_and_approver(): void
    {
        $items = $this->as('bilal')->getApi('/policies')->assertOk()->json('items');
        $this->assertCount(8, $items);
        $keys = array_map(static fn ($p) => $p['type'].sprintf('%05d', 99999 - $p['version']), $items);
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys);

        $v4 = collect($items)->firstWhere('id', $this->id('pol-mon-4'));
        $this->assertSame('PENDING_APPROVAL', $v4['status']);
        $this->assertSame('Changes vs v3: screenshotCadenceMinutes 10 → 15. Collection scope change: all 3 enrolled employees must acknowledge v4 before new sessions start.', $v4['impact']);
        $this->assertArrayNotHasKey('approverName', $v4);

        $v3 = collect($items)->firstWhere('id', $this->id('pol-mon-3'));
        $this->assertSame('Ayesha Raza', $v3['approverName']);
        $this->assertSame($this->emp('ayesha'), $v3['approvedBy']);
        $this->assertStringStartsWith('No configuration changes vs the approved version.', $v3['impact']);

        $retention = collect($items)->firstWhere('id', $this->id('pol-ret-1'));
        $this->assertSame('Changes vs v—: screenshotsDays unset → 30, rawEventsDays unset → 90, exportsHours unset → 24. Approval enables retention jobs and removes a production release blocker.', $retention['impact']);
        // Internal columns never leave the API.
        $this->assertArrayNotHasKey('approvalRationale', $v3);
        $this->assertArrayNotHasKey('createdBy', $v3);
    }

    public function test_only_policy_readers_can_list(): void
    {
        $this->as('sana')->getApi('/policies')->assertOk();
        foreach (['ali', 'hamza', 'omar', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/policies'), 403, 'FORBIDDEN');
        }
    }

    public function test_admin_drafts_the_next_version_with_an_impact_preview(): void
    {
        $response = $this->as('bilal')->postApi('/policies', $this->draftBody())->assertOk();
        $response->assertJsonPath('type', 'ATTENDANCE')->assertJsonPath('version', 3)->assertJsonPath('status', 'DRAFT')
            ->assertJsonPath('config.graceMinutes', 15);
        $active = Employee::query()->withoutGlobalScopes()->where('employment_status', 'ACTIVE')->count();
        $this->assertSame("Changes vs v2: graceMinutes 10 → 15. Affects $active active employees from the effective date; history keeps its original policy version.", $response->json('impact'));

        $policy = PolicyVersion::query()->withoutGlobalScopes()->findOrFail($response->json('id'));
        $this->assertSame($this->emp('bilal'), $policy->created_by);
        $this->assertTrue(AuditEvent::query()->withoutGlobalScopes()->where('action', 'policy.draft')->where('target_id', $policy->id)->exists());
        // The approved version is untouched until the owner approves the draft.
        $this->assertSame('APPROVED', PolicyVersion::query()->withoutGlobalScopes()->find($this->id('pol-att-2'))->status);
    }

    public function test_draft_copies_the_latest_configuration_when_none_is_given(): void
    {
        $body = $this->draftBody(['type' => 'LEAVE', 'title' => 'Leave policy v2']);
        unset($body['config']);
        $this->as('sana')->postApi('/policies', $body)->assertOk()
            ->assertJsonPath('version', 2)->assertJsonPath('config.annualDays', 20)
            ->assertJsonPath('impact', 'No configuration changes vs the approved version. Affects '
                .Employee::query()->withoutGlobalScopes()->where('employment_status', 'ACTIVE')->count()
                .' active employees from the effective date; history keeps its original policy version.');
    }

    public function test_draft_validation_and_permissions(): void
    {
        $bad = $this->as('bilal')->postApi('/policies', ['title' => ' ', 'config' => ['a' => ['nested' => 1]]]);
        $this->assertApiError($bad, 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.type', 'Choose a policy type.')
            ->assertJsonPath('fieldErrors.title', 'Title is required.')
            ->assertJsonPath('fieldErrors.summary', 'Summary is required.')
            ->assertJsonPath('fieldErrors.effectiveFrom', 'Effective date is required.');

        $this->assertApiError($this->postApi('/policies', $this->draftBody(['type' => 'SALES'])), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.type', 'Choose a policy type.');
        $this->assertApiError($this->postApi('/policies', $this->draftBody(['config' => ['a' => ['nested' => 1]]])), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['config']]);
        $this->assertApiError($this->postApi('/policies', $this->draftBody(['status' => 'APPROVED'])), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.status', 'Unknown property.');

        foreach (['ali', 'hamza', 'omar', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi('/policies', $this->draftBody()), 403, 'FORBIDDEN');
        }
        $this->assertSame(8, PolicyVersion::query()->withoutGlobalScopes()->count());
    }

    public function test_submit_moves_a_draft_to_pending_and_notifies_the_owner(): void
    {
        $id = $this->id('pol-ret-1');
        $before = Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ayesha'))->count();
        $this->as('bilal')->postApi("/policies/$id/submit")->assertOk()->assertJsonPath('status', 'PENDING_APPROVAL');

        $notice = Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ayesha'))->where('title', 'Policy awaiting approval')->latest('created_at')->first();
        $this->assertNotNull($notice);
        $this->assertSame($before + 1, Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ayesha'))->count());
        $this->assertTrue((bool) $notice->mandatory);
        $this->assertSame('/admin?tab=policies', $notice->href);

        $this->assertApiError($this->postApi("/policies/$id/submit"), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/policies/'.$this->id('nope').'/submit'), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/policies/not-a-uuid/submit'), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('ali')->postApi('/policies/'.$this->id('pol-ret-1').'/submit'), 403, 'FORBIDDEN');
    }

    public function test_only_the_owner_approves_and_a_rationale_is_required(): void
    {
        $id = $this->id('pol-ret-1');
        foreach (['bilal', 'sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi("/policies/$id/approve", ['reason' => 'Looks fine']), 403, 'FORBIDDEN');
        }
        $this->assertSame('DRAFT', PolicyVersion::query()->withoutGlobalScopes()->find($id)->status);

        $this->assertApiError($this->as('ayesha')->postApi("/policies/$id/approve", ['reason' => ' ']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'Record the approval rationale.');
        $this->assertApiError($this->postApi('/policies/'.$this->id('missing').'/approve', ['reason' => 'Approved']), 404, 'NOT_FOUND');
        // An already approved version cannot be approved again (checked before the rationale, as in the portal contract).
        $this->assertApiError($this->postApi('/policies/'.$this->id('pol-att-2').'/approve'), 409, 'INVALID_TRANSITION');
    }

    public function test_approval_records_rationale_and_supersedes_the_previous_version_atomically(): void
    {
        $draft = $this->as('bilal')->postApi('/policies', $this->draftBody())->assertOk()->json('id');
        $effective = now()->addDays(30)->toDateString();

        $approved = $this->as('ayesha')->postApi("/policies/$draft/approve", ['reason' => 'Agreed with HR on 12 Nov', 'effectiveFrom' => $effective])->assertOk();
        $approved->assertJsonPath('status', 'APPROVED')->assertJsonPath('approvedBy', $this->emp('ayesha'))->assertJsonPath('effectiveFrom', $effective);
        $this->assertNotNull($approved->json('approvedAt'));
        $this->assertStringStartsWith('No configuration changes vs the approved version.', $approved->json('impact'));

        $policy = PolicyVersion::query()->withoutGlobalScopes()->find($draft);
        $this->assertSame('Agreed with HR on 12 Nov', $policy->approval_rationale);
        // Exactly one approved version per type; the old one is kept as history, not rewritten.
        $previous = PolicyVersion::query()->withoutGlobalScopes()->find($this->id('pol-att-2'));
        $this->assertSame('SUPERSEDED', $previous->status);
        $this->assertSame(10, $previous->config['graceMinutes']);
        $this->assertSame(1, PolicyVersion::query()->withoutGlobalScopes()->where('type', 'ATTENDANCE')->where('status', 'APPROVED')->count());
        $this->assertSame(15, PolicyVersion::value('ATTENDANCE', 'graceMinutes'));

        $audit = AuditEvent::query()->withoutGlobalScopes()->where('action', 'policy.approve')->where('target_id', $draft)->first();
        $this->assertSame('Agreed with HR on 12 Nov', $audit->reason);
        $this->assertSame([2], $audit->change['after']['supersededVersions']);
        $this->assertSame($this->usr('ayesha'), $audit->actor_id);

        // Non-monitoring approvals leave the active monitoring policy version alone.
        $this->assertSame(3, Organization::query()->find($this->id('org-legacy-pixels'))->active_policy_version);
        $this->assertApiError($this->postApi("/policies/$draft/approve", ['reason' => 'again']), 409, 'INVALID_TRANSITION');
    }

    public function test_approving_a_monitoring_policy_activates_it_and_requires_a_new_acknowledgement_from_every_active_employee(): void
    {
        $id = $this->id('pol-mon-4');
        $this->as('ayesha')->postApi("/policies/$id/approve", ['reason' => 'Privacy review complete'])->assertOk()->assertJsonPath('status', 'APPROVED');

        $this->assertSame(4, Organization::query()->find($this->id('org-legacy-pixels'))->active_policy_version);
        $this->getApi('/admin/organization')->assertJsonPath('activePolicyVersion', 4);
        $this->assertSame('SUPERSEDED', PolicyVersion::query()->withoutGlobalScopes()->find($this->id('pol-mon-3'))->status);

        $active = Employee::query()->withoutGlobalScopes()->where('employment_status', 'ACTIVE')->whereNotNull('user_id')->pluck('user_id');
        $this->assertGreaterThanOrEqual(10, $active->count());
        foreach ($active as $userId) {
            $notice = Notification::query()->withoutGlobalScopes()->where('user_id', $userId)->where('title', 'Acknowledge monitoring policy v4')->first();
            $this->assertNotNull($notice, "user $userId was not asked to acknowledge");
            $this->assertSame('POLICY_ACK', $notice->kind);
            $this->assertTrue((bool) $notice->mandatory);
            $this->assertSame('/tracking', $notice->href);
        }
        // Suspended and merely invited people are not asked.
        foreach (['kamran', 'maryam', 'nadia'] as $persona) {
            $this->assertFalse(Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr($persona))->where('title', 'Acknowledge monitoring policy v4')->exists());
        }
    }

    public function test_approving_the_retention_policy_unblocks_retention(): void
    {
        $this->as('ayesha')->getApi('/admin/retention')->assertOk()->assertJsonPath('policyApproved', false)->assertJsonPath('policyStatus', 'DRAFT');
        $this->postApi('/policies/'.$this->id('pol-ret-1').'/approve', ['reason' => 'Records schedule agreed'])->assertOk();
        $this->getApi('/admin/retention')->assertOk()->assertJsonPath('policyApproved', true)->assertJsonPath('policyStatus', 'APPROVED')->assertJsonMissingPath('blockedReason');
    }
}
