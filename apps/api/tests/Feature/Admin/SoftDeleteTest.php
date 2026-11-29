<?php

namespace Tests\Feature\Admin;

use App\Models\AuditEvent;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\PolicyVersion;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\ShiftAssignment;
use App\Models\ShiftTemplate;
use App\Models\Task;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Models\User;
use Tests\TestCase;

/** Soft deletes and full edit coverage for the owner (every module has add, edit and delete). */
class SoftDeleteTest extends TestCase
{
    private function audited(string $action, string $targetId): bool
    {
        return AuditEvent::query()->withoutGlobalScopes()->where('action', $action)->where('target_id', $targetId)->exists();
    }

    private function lookups(string $key): array
    {
        return array_column($this->getApi('/lookups')->assertOk()->json($key), 'id');
    }

    /* ------------------------------------------------------------ owner permissions */

    public function test_owner_holds_every_permission_and_can_grant_any_capability(): void
    {
        $all = [];
        foreach (config('rbac.roles') as $permissions) {
            foreach ($permissions as $permission) {
                $all[] = explode(':', $permission)[0];
            }
        }
        $owner = $this->as('ayesha')->getApi('/me/permissions')->assertOk()->json('permissions');
        foreach (array_unique($all) as $action) {
            $this->assertContains("$action:organization", $owner, "Owner lacks $action");
        }

        $grantable = $this->getApi('/capability-grants')->assertOk()->json('permissions');
        foreach (config('rbac.roles.OWNER') as $permission) {
            $this->assertContains($permission, $grantable);
        }
        foreach (['shift.manage:organization', 'payroll.prepare:organization', 'worklog.review:team', 'task.work:self'] as $permission) {
            $this->assertContains($permission, $grantable);
        }
        $this->postApi('/capability-grants', [
            'userId' => $this->usr('ali'), 'permission' => 'shift.manage:organization', 'validFrom' => now()->toDateString(), 'reason' => 'Covers the roster',
        ])->assertOk()->assertJsonPath('status', 'ACTIVE');
        $this->assertContains('shift.manage:organization', $this->as('ali')->getApi('/me/permissions')->json('permissions'));
        $this->as('ali')->patchApi('/shifts/'.$this->id('shift-day'), ['graceMinutes' => 12])->assertOk();
    }

    /* ------------------------------------------------------------ edits by the owner */

    public function test_owner_edits_employee_profiles_including_privileged_staff(): void
    {
        $this->as('ayesha');
        $sana = $this->emp('sana'); // HR, privileged
        $row = $this->patchApi("/employees/$sana", [
            'displayName' => 'Sana Malik-Khan', 'title' => 'Head of People', 'teamId' => $this->id('team-design'), 'managerId' => $this->emp('ayesha'),
            'workEmail' => 'Sana.K@legacypixels.test', 'workPhone' => '+92 300 1234567', 'startDate' => '2025-02-01', 'timezone' => 'Asia/Dubai',
            'avatarColor' => '#0F766E',
        ])->assertOk();
        $row->assertJsonPath('displayName', 'Sana Malik-Khan')->assertJsonPath('title', 'Head of People')->assertJsonPath('teamId', $this->id('team-design'))
            ->assertJsonPath('managerId', $this->emp('ayesha'))->assertJsonPath('workEmail', 'sana.k@legacypixels.test')
            ->assertJsonPath('timezone', 'Asia/Dubai')->assertJsonPath('avatarColor', '#0f766e')->assertJsonPath('startDate', '2025-02-01');
        $this->assertApiError($this->patchApi("/employees/$sana", ['timezone' => 'Mars/Olympus']), 400, 'VALIDATION_ERROR');

        // Only the owner edits the owner.
        $this->assertApiError($this->as('sana')->patchApi('/employees/'.$this->emp('ayesha'), ['title' => 'CEO']), 403, 'FORBIDDEN');
        $this->as('ayesha')->patchApi('/employees/'.$this->emp('ayesha'), ['title' => 'Founder'])->assertOk()->assertJsonPath('title', 'Founder');
        // HR still edits other privileged staff.
        $this->as('sana')->patchApi('/employees/'.$this->emp('bilal'), ['title' => 'Systems administrator'])->assertOk();
    }

    public function test_owner_edits_shifts_teams_and_projects(): void
    {
        $this->as('ayesha');
        $this->patchApi('/shifts/'.$this->id('shift-day'), ['graceMinutes' => 15], $this->ifMatch(1))->assertOk()->assertJsonPath('graceMinutes', 15);
        $this->patchApi('/teams/'.$this->id('team-video'), ['name' => 'Video'])->assertOk()->assertJsonPath('name', 'Video');
        $this->patchApi('/projects/'.$this->id('prj-web'), ['name' => 'Website 2026'])->assertOk()->assertJsonPath('name', 'Website 2026');
    }

    /* ------------------------------------------------------------ projects and tasks */

    public function test_deleting_a_project_soft_deletes_it_and_its_tasks(): void
    {
        $project = $this->id('prj-social');
        $taskIds = Task::query()->withoutGlobalScopes()->where('project_id', $project)->pluck('id')->all();

        $this->assertApiError($this->as('ali')->deleteApi("/projects/$project"), 403, 'FORBIDDEN'); // a member cannot manage
        $this->assertApiError($this->as('sana')->deleteApi("/projects/$project"), 404, 'NOT_FOUND'); // not visible to HR

        $this->as('ayesha');
        $this->assertContains($project, $this->lookups('projects'));
        $this->assertApiError($this->deleteApi("/projects/$project", [], $this->ifMatch(99)), 409, 'VERSION_CONFLICT');
        $this->deleteApi("/projects/$project", ['reason' => 'Cancelled by the client'])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSoftDeleted('projects', ['id' => $project]);
        foreach ($taskIds as $taskId) {
            $this->assertSoftDeleted('tasks', ['id' => $taskId]);
        }
        $this->assertTrue($this->audited('project.delete', $project));
        $this->assertNotContains($project, array_column($this->getApi('/projects')->assertOk()->json('items'), 'id'));
        $this->assertNotContains($project, $this->lookups('projects'));
        $this->assertApiError($this->getApi("/projects/$project"), 404, 'NOT_FOUND');
        // The code is free again.
        $this->assertNotNull(Project::withTrashed()->withoutGlobalScopes()->find($project));
    }

    public function test_deleting_a_task(): void
    {
        $task = $this->id('tsk-home');
        $this->assertApiError($this->as('ali')->deleteApi("/tasks/$task"), 403, 'FORBIDDEN'); // the assignee is not the manager
        $this->as('hamza')->deleteApi("/tasks/$task", ['reason' => 'Duplicate'])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSoftDeleted('tasks', ['id' => $task]);
        $this->assertTrue($this->audited('task.delete', $task));
        $this->assertNotContains($task, array_column($this->getApi('/tasks')->assertOk()->json('items'), 'id'));
        $this->assertApiError($this->getApi("/tasks/$task"), 404, 'NOT_FOUND');
    }

    /* ------------------------------------------------------------ teams */

    public function test_deleting_a_team_moves_members_to_no_team(): void
    {
        $team = $this->id('team-video');
        $this->assertApiError($this->as('sana')->deleteApi("/teams/$team"), 403, 'FORBIDDEN');

        $this->as('ayesha')->deleteApi("/teams/$team", ['reason' => 'Merged into Design'])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSoftDeleted('teams', ['id' => $team]);
        $this->assertTrue($this->audited('team.delete', $team));
        $this->assertNull(Employee::query()->withoutGlobalScopes()->find($this->emp('usman'))->team_id);
        $today = now()->toDateString();
        $this->assertSame(0, TeamMembership::query()->withoutGlobalScopes()->where('team_id', $team)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->count());
        $this->assertSame(0, ShiftAssignment::query()->withoutGlobalScopes()->where('team_id', $team)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->count());

        $this->assertNotContains($team, array_column($this->getApi('/teams')->assertOk()->json('items'), 'id'));
        $this->assertNotContains($team, $this->lookups('teams'));
        // The name can be used again.
        $this->postApi('/teams', ['name' => 'Video & Motion'])->assertOk();
    }

    /* ------------------------------------------------------------ employees */

    public function test_deleting_an_employee_closes_the_account_and_hides_the_record(): void
    {
        $fatima = $this->emp('fatima');
        $this->assertApiError($this->as('hamza')->deleteApi("/employees/$fatima"), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('bilal')->deleteApi("/employees/$fatima"), 403, 'FORBIDDEN'); // admin lacks employee.manage

        $this->as('sana');
        $this->assertApiError($this->deleteApi('/employees/'.$this->emp('sana')), 422, 'POLICY_BLOCKED'); // yourself
        $this->assertApiError($this->deleteApi('/employees/'.$this->emp('ayesha')), 422, 'POLICY_BLOCKED'); // the owner
        $this->assertApiError($this->as('ayesha')->deleteApi('/employees/'.$this->emp('ayesha')), 422, 'POLICY_BLOCKED');

        $this->as('ayesha')->deleteApi("/employees/$fatima", ['reason' => 'Left before start'])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSoftDeleted('employees', ['id' => $fatima]);
        $this->assertTrue($this->audited('employee.delete', $fatima));
        $user = User::query()->withoutGlobalScopes()->find($this->usr('fatima'));
        $this->assertSame('OFFBOARDED', $user->status);
        $this->assertSame(0, RoleAssignment::query()->withoutGlobalScopes()->where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', now()->toDateString()))->count());
        $this->assertSame('RETURN_REQUESTED', \App\Models\Asset::query()->withoutGlobalScopes()->findOrFail($this->id('ast-2'))->state);

        $this->assertNotContains($fatima, array_column($this->getApi('/employees')->assertOk()->json('items'), 'id'));
        $this->assertNotContains($fatima, $this->lookups('employees'));
        $this->assertApiError($this->getApi("/employees/$fatima"), 404, 'NOT_FOUND');
        $this->assertSame([], array_values(array_filter($this->getApi('/search?q=fatima')->json('results'), fn ($r) => $r['id'] === $fatima)));
        // The closed account no longer gets in.
        $this->assertContains($this->as('fatima')->getApi('/me')->status(), [401, 403]);
    }

    /* ------------------------------------------------------------ shifts and holidays */

    public function test_deleting_a_shift_ends_its_assignments(): void
    {
        $shift = $this->id('shift-late');
        $this->assertApiError($this->as('hamza')->deleteApi("/shifts/$shift"), 403, 'FORBIDDEN');

        $this->as('ayesha')->deleteApi("/shifts/$shift", ['reason' => 'No evening work'])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSoftDeleted('shift_templates', ['id' => $shift]);
        $this->assertTrue($this->audited('shift.delete', $shift));
        $this->assertSame(0, ShiftAssignment::query()->withoutGlobalScopes()->where('shift_template_id', $shift)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now()->toDateString()))->count());
        $this->assertGreaterThan(0, ShiftAssignment::query()->withoutGlobalScopes()->where('shift_template_id', $shift)->count()); // history kept
        $this->assertNotContains($shift, array_column($this->getApi('/shifts')->assertOk()->json('templates'), 'id'));
        $this->assertApiError($this->patchApi("/shifts/$shift", ['graceMinutes' => 5]), 404, 'NOT_FOUND');
    }

    public function test_holidays_are_edited_and_deleted(): void
    {
        $holiday = $this->id('hol-2');
        $this->assertApiError($this->as('ali')->patchApi("/holidays/$holiday", ['name' => 'Nope']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('ali')->deleteApi("/holidays/$holiday"), 403, 'FORBIDDEN');

        $this->as('ayesha');
        $this->patchApi("/holidays/$holiday", ['name' => 'Christmas & Quaid Day', 'date' => '2026-12-26'])->assertOk()
            ->assertJsonPath('name', 'Christmas & Quaid Day')->assertJsonPath('date', '2026-12-26');
        $this->assertApiError($this->patchApi("/holidays/$holiday", ['date' => '2026-08-14']), 400, 'VALIDATION_ERROR'); // taken by hol-1
        $this->assertTrue($this->audited('holiday.update', $holiday));

        $this->deleteApi("/holidays/$holiday")->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSoftDeleted('holidays', ['id' => $holiday]);
        $this->assertTrue($this->audited('holiday.delete', $holiday));
        $this->assertNotContains($holiday, array_column($this->getApi('/holidays')->assertOk()->json(), 'id'));
        $this->assertNotContains($holiday, $this->lookups('holidays'));
        $this->assertApiError($this->deleteApi("/holidays/$holiday"), 404, 'NOT_FOUND');
        // The date is free again.
        $this->postApi('/holidays', ['date' => '2026-12-26', 'name' => 'Boxing Day'])->assertOk();
        $this->assertSame(1, Holiday::query()->whereDate('date', '2026-12-26')->count());
    }

    /* ------------------------------------------------------------ assets */

    public function test_assets_are_edited_and_deleted_unless_assigned(): void
    {
        $camera = $this->id('ast-9');
        $this->assertApiError($this->as('ali')->patchApi("/assets/$camera", ['model' => 'Nope']), 403, 'FORBIDDEN');

        $this->as('ayesha');
        $this->patchApi("/assets/$camera", ['model' => 'Sony A7 IV kit', 'serial' => 'SN77813', 'condition' => 'FAIR', 'referenceDate' => '2025-03-01'], $this->ifMatch(1))->assertOk()
            ->assertJsonPath('model', 'Sony A7 IV kit')->assertJsonPath('serial', 'SN77813')->assertJsonPath('condition', 'FAIR')
            ->assertJsonPath('referenceDate', '2025-03-01')->assertJsonPath('version', 2);
        $this->assertApiError($this->patchApi("/assets/$camera", ['assetTag' => 'LP-LAP-001']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi("/assets/$camera", ['state' => 'RETIRED']), 400, 'VALIDATION_ERROR'); // state has its own action
        $this->assertTrue($this->audited('asset.update', $camera));

        $this->assertApiError($this->deleteApi('/assets/'.$this->id('ast-1')), 409, 'INVALID_TRANSITION'); // in Ali's custody
        $this->deleteApi("/assets/$camera", ['reason' => 'Sold'])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSoftDeleted('assets', ['id' => $camera]);
        $this->assertTrue($this->audited('asset.delete', $camera));
        $this->assertNotContains($camera, array_column($this->getApi('/assets')->assertOk()->json('items'), 'id'));
        $this->postApi('/assets', ['assetTag' => 'LP-CAM-030', 'serial' => 'SN9', 'type' => 'Camera', 'model' => 'Sony A7 V', 'condition' => 'NEW'])->assertOk();
    }

    /* ------------------------------------------------------------ policies */

    public function test_draft_policies_are_edited_and_unapproved_ones_deleted(): void
    {
        $draft = $this->id('pol-ret-1');
        $pending = $this->id('pol-mon-4');
        $approved = $this->id('pol-att-2');
        $this->assertApiError($this->as('ali')->patchApi("/policies/$draft", ['title' => 'Nope']), 403, 'FORBIDDEN');

        $this->as('ayesha');
        $this->patchApi("/policies/$draft", ['title' => 'Records retention v1', 'config' => ['screenshotsDays' => 21], 'effectiveFrom' => '2027-01-01'])->assertOk()
            ->assertJsonPath('title', 'Records retention v1')->assertJsonPath('config.screenshotsDays', 21)->assertJsonPath('effectiveFrom', '2027-01-01');
        $this->assertApiError($this->patchApi("/policies/$pending", ['title' => 'Changed']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->patchApi("/policies/$approved", ['title' => 'Changed']), 409, 'INVALID_TRANSITION');

        $denied = $this->deleteApi("/policies/$approved");
        $this->assertApiError($denied, 409, 'INVALID_TRANSITION');
        $this->assertStringContainsString('superseded', $denied->json('message'));

        $this->deleteApi("/policies/$pending", ['reason' => 'Withdrawn'])->assertOk()->assertExactJson(['ok' => true]);
        $this->deleteApi("/policies/$draft")->assertOk();
        $this->assertSoftDeleted('policy_versions', ['id' => $pending]);
        $this->assertTrue($this->audited('policy.delete', $pending));
        $ids = array_column($this->getApi('/policies')->assertOk()->json('items'), 'id');
        $this->assertNotContains($pending, $ids);
        $this->assertNotContains($draft, $ids);

        // A new draft takes the next free version number (deleted versions keep theirs).
        $new = $this->postApi('/policies', ['type' => 'MONITORING', 'title' => 'Tracking v5', 'summary' => 'Next proposal', 'effectiveFrom' => '2027-01-01'])->assertOk();
        $this->assertSame(5, $new->json('version'));
        $this->assertSame(1, PolicyVersion::withTrashed()->withoutGlobalScopes()->where('type', 'MONITORING')->where('version', 4)->count());
    }

    public function test_soft_deleted_template_still_resolves_for_history(): void
    {
        $this->as('ayesha')->deleteApi('/shifts/'.$this->id('shift-late'))->assertOk();
        // Without an organization in context only the soft-delete scope applies.
        $this->assertNull(ShiftTemplate::query()->find($this->id('shift-late')));
        $this->assertNotNull(ShiftTemplate::withTrashed()->find($this->id('shift-late')));
        $this->assertNotNull(Team::query()->find($this->id('team-video')));
    }
}
