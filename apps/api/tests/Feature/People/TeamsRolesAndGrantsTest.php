<?php

namespace Tests\Feature\People;

use App\Domain\People\AccessControl;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\RoleAssignment;
use App\Models\TeamMembership;
use App\Support\Ctx;
use Tests\TestCase;

/** Teams, effective-dated role assignments and explicit capability grants (specification section 3). */
class TeamsRolesAndGrantsTest extends TestCase
{
    private function permissions(string $persona): array
    {
        return $this->as($persona)->getApi('/me/permissions')->assertOk()->json('permissions');
    }

    private function secondOwner(string $persona = 'omar'): void
    {
        RoleAssignment::query()->create([
            'organization_id' => $this->id('org-legacy-pixels'), 'user_id' => $this->usr($persona), 'role' => 'OWNER',
            'scope_type' => 'organization', 'valid_from' => now()->subDay()->toDateString(), 'approved_by' => $this->usr('ayesha'),
        ]);
    }

    /* ------------------------------------------------------------ teams */

    public function test_teams_list_shows_manager_and_members_limited_to_visible_people(): void
    {
        $teams = collect($this->as('ayesha')->getApi('/teams')->assertOk()->json('items'))->keyBy('name');
        $this->assertSame(['Design', 'Operations', 'Video & Motion'], $teams->keys()->all());
        $this->assertSame('Hamza Qureshi', $teams['Design']['managerName']);
        $this->assertSame($this->emp('hamza'), $teams['Design']['managerEmployeeId']);
        $this->assertEqualsCanonicalizing(
            [$this->emp('zara'), $this->emp('ali'), $this->emp('fatima'), $this->emp('kamran'), $this->emp('maryam')],
            $teams['Design']['memberIds'],
        );
        $this->assertSame(1, $teams['Design']['version']);

        // An employee sees the team structure but only member ids they are allowed to see.
        $own = collect($this->as('ali')->getApi('/teams')->assertOk()->json('items'))->keyBy('name');
        $this->assertSame([$this->emp('ali')], $own['Design']['memberIds']);
        $this->assertSame([], $own['Operations']['memberIds']);
    }

    public function test_team_creation(): void
    {
        foreach (['ali', 'hamza', 'sana', 'omar'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi('/teams', ['name' => 'Illustration']), 403, 'FORBIDDEN');
        }
        $team = $this->as('bilal')->postApi('/teams', ['name' => '  Illustration ', 'managerEmployeeId' => $this->emp('zara')])->assertOk()
            ->assertJsonPath('name', 'Illustration')->assertJsonPath('managerEmployeeId', $this->emp('zara'))
            ->assertJsonPath('managerName', 'Zara Khan')->assertJsonPath('memberIds', [])->assertJsonPath('version', 1);
        $this->assertTrue(AuditEvent::query()->where('action', 'team.create')->where('target_id', $team->json('id'))->exists());

        // The portal sends an empty string for "no manager".
        $this->postApi('/teams', ['name' => 'Copy', 'managerEmployeeId' => ''])->assertOk()->assertJsonMissingPath('managerEmployeeId');
        $this->assertApiError($this->postApi('/teams', ['name' => 'illustration']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.name', 'A team with this name exists.');
        $this->assertApiError($this->postApi('/teams', ['name' => ' ']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.name', 'Team name is required.');
        $this->assertApiError($this->postApi('/teams', ['name' => 'Ghost', 'managerEmployeeId' => $this->id('nobody')]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/teams', ['name' => 'Extra', 'organizationId' => $this->id('other')]), 400, 'VALIDATION_ERROR');
    }

    public function test_team_update_maintains_membership_rows_and_manager_visibility(): void
    {
        $video = $this->id('team-video');
        $sana = $this->emp('sana');
        $this->assertNotContains('Sana Malik', collect($this->as('hamza')->getApi('/employees')->json('items'))->pluck('displayName'));

        $updated = $this->as('ayesha')->patchApi("/teams/$video", [
            'name' => 'Video', 'managerEmployeeId' => $this->emp('hamza'), 'memberIds' => [$this->emp('usman'), $sana],
        ], $this->ifMatch(1))->assertOk()->assertJsonPath('name', 'Video')->assertJsonPath('version', 2);
        $this->assertEqualsCanonicalizing([$this->emp('usman'), $sana], $updated->json('memberIds'));

        // Hira's row is closed (not deleted) and Sana's is opened.
        $hira = TeamMembership::query()->withoutGlobalScopes()->where('team_id', $video)->where('employee_id', $this->emp('hira'))->get();
        $this->assertCount(1, $hira);
        $this->assertNotNull($hira[0]->effective_to);
        $this->assertTrue(TeamMembership::query()->withoutGlobalScopes()->where('team_id', $video)->where('employee_id', $sana)->whereNull('effective_to')->exists());
        $audit = AuditEvent::query()->where('action', 'team.update')->where('target_id', $video)->first();
        $this->assertSame('Video & Motion', $audit->change['before']['name']);
        $this->assertSame([$sana], $audit->change['after']['added']);

        // Membership drives what the team's manager can see.
        $this->assertContains('Sana Malik', collect($this->as('hamza')->getApi('/employees')->json('items'))->pluck('displayName'));
        $this->as('ayesha')->patchApi("/teams/$video", ['memberIds' => [$this->emp('usman')]], $this->ifMatch(2))->assertOk()->assertJsonPath('memberIds', [$this->emp('usman')]);
        $this->assertNotContains('Sana Malik', collect($this->as('hamza')->getApi('/employees')->json('items'))->pluck('displayName'));
        $this->assertApiError($this->getApi("/employees/$sana"), 404, 'NOT_FOUND');
    }

    public function test_team_update_rules_and_version_conflict(): void
    {
        $design = $this->id('team-design');
        $this->assertApiError($this->as('sana')->patchApi("/teams/$design", ['name' => 'Studio']), 403, 'FORBIDDEN');
        $this->as('bilal');
        $this->assertApiError($this->patchApi('/teams/'.$this->id('team-none'), ['name' => 'Studio']), 404, 'NOT_FOUND');
        $this->assertApiError($this->patchApi("/teams/$design", ['name' => 'Operations']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.name', 'A team with this name exists.');
        $this->assertApiError($this->patchApi("/teams/$design", ['name' => '']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi("/teams/$design", ['memberIds' => [$this->id('nobody')]]), 400, 'VALIDATION_ERROR');

        Employee::query()->withoutGlobalScopes()->whereKey($this->emp('hira'))->update(['employment_status' => 'OFFBOARDED']);
        $this->assertApiError($this->patchApi("/teams/$design", ['memberIds' => [$this->emp('ali'), $this->emp('hira')]]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.memberIds', "Offboarded employees can't be added to a team.");

        $this->patchApi("/teams/$design", ['name' => 'Design Studio', 'managerEmployeeId' => ''], $this->ifMatch(1))->assertOk()
            ->assertJsonPath('version', 2)->assertJsonMissingPath('managerEmployeeId');
        $conflict = $this->patchApi("/teams/$design", ['name' => 'Stale name'], $this->ifMatch(1));
        $this->assertApiError($conflict, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.name', 'Design Studio')->assertJsonPath('latest.version', 2);
        $this->assertIsArray($conflict->json('latest.memberIds'));
    }

    /* ------------------------------------------------------------ role assignments */

    public function test_role_assignments_list(): void
    {
        $list = $this->as('ayesha')->getApi('/role-assignments')->assertOk();
        $names = collect($list->json('items'))->pluck('userName')->all();
        $sorted = $names;
        usort($sorted, 'strcasecmp');
        $this->assertSame($sorted, $names);
        $manager = collect($list->json('items'))->first(fn ($r) => $r['role'] === 'MANAGER');
        $this->assertSame('Hamza Qureshi', $manager['userName']);
        $this->assertSame('team', $manager['scopeType']);
        $this->assertSame('Design', $manager['scopeName']);
        $auditor = collect($list->json('items'))->first(fn ($r) => $r['role'] === 'AUDITOR');
        $this->assertSame('Nadia Iqbal', $auditor['userName']);
        $this->assertNotEmpty($auditor['validTo']);
        $this->assertSame($this->usr('ayesha'), $auditor['approvedBy']);

        $this->as('bilal')->getApi('/role-assignments')->assertOk();
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/role-assignments'), 403, 'FORBIDDEN');
        }
    }

    public function test_assigning_a_scoped_role_takes_effect_and_is_audited(): void
    {
        $this->assertNotContains('submission.review:project', $this->permissions('ali'));
        $today = now()->toDateString();
        $created = $this->as('bilal')->postApi('/role-assignments', [
            'userId' => $this->usr('ali'), 'role' => 'REVIEWER', 'scopeType' => 'project', 'scopeId' => $this->id('prj-brand'),
            'validFrom' => $today, 'reason' => 'Covering reviews for the brand project',
        ])->assertOk()->assertJsonPath('role', 'REVIEWER')->assertJsonPath('scopeType', 'project')
            ->assertJsonPath('scopeId', $this->id('prj-brand'))->assertJsonPath('validFrom', $today)
            ->assertJsonPath('approvedBy', $this->usr('bilal'))->assertJsonPath('version', 1)->assertJsonMissingPath('validTo');

        $this->assertContains('submission.review:project', $this->permissions('ali'));
        $audit = AuditEvent::query()->where('action', 'role.assign')->where('target_id', $created->json('id'))->first();
        $this->assertSame('Covering reviews for the brand project', $audit->reason);
        $this->assertSame('REVIEWER', $audit->change['after']['role']);

        $duplicate = $this->as('bilal')->postApi('/role-assignments', [
            'userId' => $this->usr('ali'), 'role' => 'REVIEWER', 'scopeType' => 'project', 'scopeId' => $this->id('prj-brand'), 'validFrom' => $today, 'reason' => 'Again',
        ]);
        $this->assertApiError($duplicate, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.role', 'This person already has this role in this scope.');

        // A grant scheduled for the future is not in effect yet.
        $this->postApi('/role-assignments', [
            'userId' => $this->usr('fatima'), 'role' => 'REVIEWER', 'scopeType' => 'project', 'scopeId' => $this->id('prj-web'),
            'validFrom' => now()->addDays(5)->toDateString(), 'reason' => 'Starts next week',
        ])->assertOk();
        $this->assertNotContains('submission.review:project', $this->permissions('fatima'));
    }

    public function test_role_assignment_validation(): void
    {
        $this->as('ayesha');
        $base = ['userId' => $this->usr('ali'), 'role' => 'MANAGER', 'scopeType' => 'team', 'scopeId' => $this->id('team-video'), 'validFrom' => now()->toDateString(), 'reason' => 'Team lead cover'];
        $cases = [
            'userId' => [['userId' => $this->id('usr-nobody')], 'Choose a person.'],
            'role' => [['role' => 'GOD'], 'Choose a role.'],
            'validFrom' => [['validFrom' => ''], 'Start date is required.'],
            'validTo' => [['validTo' => now()->subDays(3)->toDateString()], 'End date must be after the start date.'],
            'scopeId' => [['scopeId' => ''], 'Choose a scope.'],
            'reason' => [['reason' => 'x'], 'A reason is required.'],
            'scopeType' => [['scopeType' => 'galaxy'], 'Choose a scope.'],
        ];
        foreach ($cases as $field => [$override, $message]) {
            $this->assertApiError($this->postApi('/role-assignments', array_merge($base, $override)), 400, 'VALIDATION_ERROR')->assertJsonPath("fieldErrors.$field", $message);
        }
        // A scope id must reference a real team/project of this organization.
        $this->assertApiError($this->postApi('/role-assignments', array_merge($base, ['scopeId' => $this->id('prj-brand')])), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.scopeId', 'Choose a scope.');
        $this->assertApiError($this->postApi('/role-assignments', $base + ['organizationId' => 'x']), 400, 'VALIDATION_ERROR');
        $this->postApi('/role-assignments', $base)->assertOk()->assertJsonPath('scopeId', $this->id('team-video'));
    }

    public function test_auditor_access_must_have_an_end_date(): void
    {
        $this->as('ayesha');
        $body = ['userId' => $this->usr('zara'), 'role' => 'AUDITOR', 'scopeType' => 'organization', 'validFrom' => now()->toDateString(), 'reason' => 'Internal audit Q4'];
        $this->assertApiError($this->postApi('/role-assignments', $body), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.validTo', 'Auditor access must have a defined end date.');
        $to = now()->addDays(14)->toDateString();
        $this->postApi('/role-assignments', $body + ['validTo' => $to])->assertOk()->assertJsonPath('validTo', $to);
        $this->assertContains('audit.read:organization', $this->permissions('zara'));

        // Read-only for the defined period: after it the access is gone without any action.
        $this->travelTo(now()->addDays(15));
        $this->assertNotContains('audit.read:organization', $this->permissions('zara'));
    }

    public function test_only_the_owner_grants_privileged_roles_and_not_to_themselves(): void
    {
        $body = ['userId' => $this->usr('ali'), 'role' => 'HR', 'scopeType' => 'organization', 'validFrom' => now()->toDateString(), 'reason' => 'HR assistant'];
        foreach (['OWNER', 'ADMIN', 'HR', 'PAYROLL'] as $role) {
            $this->assertApiError($this->as('bilal')->postApi('/role-assignments', ['role' => $role] + $body), 403, 'FORBIDDEN');
        }
        $this->assertTrue(AuditEvent::query()->where('action', 'role.assign')->where('actor_id', $this->usr('bilal'))->where('result', 'DENIED')->exists());
        $this->assertNotContains('employee.manage:organization', $this->permissions('ali'));
        // An administrator cannot escalate themselves either.
        $this->assertApiError($this->as('bilal')->postApi('/role-assignments', ['userId' => $this->usr('bilal'), 'role' => 'OWNER'] + $body), 403, 'FORBIDDEN');

        $this->as('ayesha')->postApi('/role-assignments', $body)->assertOk()->assertJsonPath('role', 'HR');
        $this->assertContains('employee.manage:organization', $this->permissions('ali'));
        $notice = Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ayesha'))->where('title', 'Privileged role assigned')->first();
        $this->assertSame('SECURITY', $notice->kind);
        $this->assertStringContainsString('Ali Hassan', $notice->body);

        // You cannot change your own privileged roles.
        $own = $this->as('ayesha')->postApi('/role-assignments', ['userId' => $this->usr('ayesha'), 'role' => 'PAYROLL'] + $body);
        $this->assertApiError($own, 422, 'POLICY_BLOCKED');
        $this->assertSame(0, \App\Models\RoleAssignment::query()->withoutGlobalScopes()->where('user_id', $this->usr('ayesha'))->where('role', 'PAYROLL')->count());
    }

    public function test_ending_a_role_takes_effect_on_the_next_request(): void
    {
        $id = $this->id('ra-zara-reviewer');
        $this->assertContains('submission.review:project', $this->permissions('zara'));
        $this->assertApiError($this->as('sana')->postApi("/role-assignments/$id/end", ['reason' => 'No capability']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('bilal')->postApi("/role-assignments/$id/end", []), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'A reason is required.');

        $ended = $this->as('bilal')->postApi("/role-assignments/$id/end", ['reason' => 'Moved off review duty'])->assertOk()->assertJsonPath('version', 2);
        $this->assertSame(now()->subDay()->toDateString(), $ended->json('validTo'));
        $this->assertNotContains('submission.review:project', $this->permissions('zara'));
        $this->assertSame('Moved off review duty', AuditEvent::query()->where('action', 'role.end')->where('target_id', $id)->value('reason'));

        $this->assertApiError($this->as('bilal')->postApi("/role-assignments/$id/end", ['reason' => 'Twice']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/role-assignments/'.$this->id('ra-none').'/end', ['reason' => 'Unknown']), 404, 'NOT_FOUND');
        // History is kept.
        $this->assertTrue(RoleAssignment::query()->withoutGlobalScopes()->whereKey($id)->exists());

        // A role granted today ends immediately as well.
        $today = $this->as('bilal')->postApi('/role-assignments', ['userId' => $this->usr('ali'), 'role' => 'REVIEWER', 'scopeType' => 'project', 'scopeId' => $this->id('prj-brand'), 'validFrom' => now()->toDateString(), 'reason' => 'Mistake'])->assertOk();
        $this->postApi('/role-assignments/'.$today->json('id').'/end', ['reason' => 'Granted by mistake'])->assertOk();
        $this->assertNotContains('submission.review:project', $this->permissions('ali'));
    }

    public function test_only_the_owner_ends_privileged_roles_and_the_last_owner_role_is_protected(): void
    {
        $hr = $this->id('ra-sana-hr');
        $this->assertApiError($this->as('bilal')->postApi("/role-assignments/$hr/end", ['reason' => 'Admin overreach']), 403, 'FORBIDDEN');
        $this->assertTrue(AuditEvent::query()->where('action', 'role.end')->where('target_id', $hr)->where('result', 'DENIED')->exists());
        $this->assertContains('employee.manage:organization', $this->permissions('sana'));

        // The only owner cannot end their own OWNER role.
        $owner = $this->id('ra-ayesha-owner');
        $blocked = $this->as('ayesha')->postApi("/role-assignments/$owner/end", ['reason' => 'Stepping down']);
        $this->assertApiError($blocked, 422, 'POLICY_BLOCKED')->assertJsonPath('message', 'The organization must keep at least one owner.');
        Ctx::forOrganization($this->id('org-legacy-pixels'), function () use ($owner): void {
            $this->assertTrue(AccessControl::endingLeavesNoOwner(RoleAssignment::query()->findOrFail($owner)));
        });

        // With a second owner: nobody changes their own privileged role, but the other owner can.
        $this->secondOwner('omar');
        $self = $this->as('ayesha')->postApi("/role-assignments/$owner/end", ['reason' => 'Stepping down']);
        $this->assertApiError($self, 422, 'POLICY_BLOCKED')->assertJsonPath('message', "You can't change your own privileged roles.");
        $this->as('omar')->postApi("/role-assignments/$owner/end", ['reason' => 'Ownership transferred'])->assertOk();
        $this->assertNotContains('payroll.approve:organization', $this->permissions('ayesha'));

        // The owner ends another privileged role.
        $this->as('omar')->postApi("/role-assignments/$hr/end", ['reason' => 'Role change'])->assertOk();
        $this->assertNotContains('employee.manage:organization', $this->permissions('sana'));
    }

    /* ------------------------------------------------------------ capability grants */

    public function test_capability_grants_are_owner_only(): void
    {
        $body = ['userId' => $this->usr('bilal'), 'permission' => 'monitoring.evidence.read:organization', 'validFrom' => now()->toDateString(), 'reason' => 'Agent incident investigation'];
        foreach (['bilal', 'sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/capability-grants'), 403, 'FORBIDDEN');
            $this->assertApiError($this->postApi('/capability-grants', $body), 403, 'FORBIDDEN');
        }
        $this->assertNotContains('monitoring.evidence.read:organization', $this->permissions('bilal'));

        $grant = $this->as('ayesha')->postApi('/capability-grants', $body)->assertOk()
            ->assertJsonPath('userName', 'Bilal Ahmed')->assertJsonPath('status', 'ACTIVE')->assertJsonPath('emergency', false)
            ->assertJsonPath('approvedBy', $this->usr('ayesha'))->assertJsonPath('reason', 'Agent incident investigation');
        $this->assertContains('monitoring.evidence.read:organization', $this->permissions('bilal'));
        $this->assertTrue(AuditEvent::query()->where('action', 'capability.grant')->where('target_id', $grant->json('id'))->where('reason', 'Agent incident investigation')->exists());

        $list = $this->as('ayesha')->getApi('/capability-grants')->assertOk();
        $this->assertSame($grant->json('id'), $list->json('items.0.id'));
        $this->assertContains('compensation.read:organization', $list->json('permissions'));

        $this->assertApiError($this->as('bilal')->postApi('/capability-grants/'.$grant->json('id').'/revoke', ['reason' => 'Not mine']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('ayesha')->postApi('/capability-grants/'.$grant->json('id').'/revoke', []), 400, 'VALIDATION_ERROR');
        $this->postApi('/capability-grants/'.$grant->json('id').'/revoke', ['reason' => 'Investigation closed'])->assertOk()->assertJsonPath('status', 'REVOKED');
        $this->assertNotContains('monitoring.evidence.read:organization', $this->permissions('bilal'));
        $this->assertSame('Investigation closed', AuditEvent::query()->where('action', 'capability.revoke')->where('target_id', $grant->json('id'))->value('reason'));
        $this->assertApiError($this->as('ayesha')->postApi('/capability-grants/'.$grant->json('id').'/revoke', ['reason' => 'Twice']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/capability-grants/'.$this->id('cg-none').'/revoke', ['reason' => 'Unknown']), 404, 'NOT_FOUND');
    }

    public function test_capability_grant_validation(): void
    {
        $this->as('ayesha');
        $base = ['userId' => $this->usr('nadia'), 'permission' => 'payroll.read:organization', 'validFrom' => now()->toDateString(), 'reason' => 'Payroll audit'];
        $cases = [
            'userId' => [['userId' => $this->id('usr-nobody')], 'Choose a person.'],
            'permission' => [['permission' => 'payroll.read'], 'Choose a known capability.'],
            'validFrom' => [['validFrom' => 'tomorrow'], 'Enter a valid date.'],
            'validTo' => [['validTo' => now()->subDays(2)->toDateString()], 'End date must be after the start date.'],
            'reason' => [['reason' => ''], 'A reason is required.'],
        ];
        foreach ($cases as $field => [$override, $message]) {
            $this->assertApiError($this->postApi('/capability-grants', array_merge($base, $override)), 400, 'VALIDATION_ERROR')->assertJsonPath("fieldErrors.$field", $message);
        }
        $this->assertApiError($this->postApi('/capability-grants', array_merge($base, ['permission' => 'everything.do:organization'])), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/capability-grants', array_merge($base, ['userId' => $this->usr('kamran')])), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/capability-grants', $base + ['approvedBy' => $this->usr('nadia')]), 400, 'VALIDATION_ERROR');

        $this->postApi('/capability-grants', $base + ['validTo' => now()->addDays(20)->toDateString()])->assertOk();
        $this->assertApiError($this->postApi('/capability-grants', $base), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.permission', 'This person already has this capability.');

        // The grant lapses on its own after the end date.
        $this->assertContains('payroll.read:organization', $this->permissions('nadia'));
        $this->travelTo(now()->addDays(21));
        $this->assertNotContains('payroll.read:organization', $this->permissions('nadia'));
        $this->assertSame('EXPIRED', $this->as('ayesha')->getApi('/capability-grants')->json('items.0.status'));
    }

    public function test_emergency_access_is_time_limited_reasoned_audited_and_owners_are_notified(): void
    {
        $this->secondOwner('omar');
        $this->as('ayesha');
        $base = ['userId' => $this->usr('bilal'), 'permission' => 'compensation.read:organization', 'validFrom' => now()->toDateString(), 'reason' => 'Payroll officer unreachable before the deadline', 'emergency' => true];

        $this->assertApiError($this->postApi('/capability-grants', $base), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.validTo', 'Emergency access must have an end date.');
        $this->assertApiError($this->postApi('/capability-grants', $base + ['validTo' => now()->addDays(8)->toDateString()]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.validTo', 'Emergency access is limited to 7 days.');
        $this->assertApiError($this->postApi('/capability-grants', array_merge($base, ['validTo' => now()->addDays(3)->toDateString(), 'reason' => ''])), 400, 'VALIDATION_ERROR');
        $this->assertSame(0, CapabilityGrant::query()->withoutGlobalScopes()->count());

        $to = now()->addDays(7)->toDateString();
        $grant = $this->postApi('/capability-grants', $base + ['validTo' => $to])->assertOk()->assertJsonPath('emergency', true)->assertJsonPath('validTo', $to)->assertJsonPath('status', 'ACTIVE');
        $this->assertContains('compensation.read:organization', $this->permissions('bilal'));

        $audit = AuditEvent::query()->where('action', 'capability.grant.emergency')->where('target_id', $grant->json('id'))->first();
        $this->assertSame('Payroll officer unreachable before the deadline', $audit->reason);
        foreach (['ayesha', 'omar'] as $owner) {
            $notice = Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr($owner))->where('title', 'Emergency access granted')->first();
            $this->assertNotNull($notice, "$owner is notified");
            $this->assertSame('SECURITY', $notice->kind);
            $this->assertTrue((bool) $notice->mandatory);
        }

        // It ends by itself after the limit.
        $this->travelTo(now()->addDays(8));
        $this->assertNotContains('compensation.read:organization', $this->permissions('bilal'));
    }
}
