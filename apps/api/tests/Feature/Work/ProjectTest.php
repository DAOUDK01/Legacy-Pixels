<?php

namespace Tests\Feature\Work;

use App\Models\AuditEvent;
use App\Models\MediaAsset;
use App\Models\Project;
use App\Models\ProjectEvent;
use App\Models\ProjectMember;
use Tests\TestCase;

/** Projects: list, creation, workspace, settings and lifecycle (specification section 5). */
class ProjectTest extends TestCase
{
    use WorkHelpers;

    private function body(array $overrides = []): array
    {
        return array_merge([
            'code' => 'pack-27',
            'name' => 'Packaging 2027',
            'brief' => 'New packaging line',
            'externalReference' => 'Ref PK-1',
            'managerId' => $this->emp('hamza'),
            'plannedStart' => '2027-01-05',
            'plannedEnd' => '2027-03-31',
            'memberIds' => [$this->emp('ali'), $this->emp('hira')],
        ], $overrides);
    }

    public function test_target_end_date_is_optional(): void
    {
        $body = $this->body(['code' => 'open-27']);
        unset($body['plannedEnd']);
        $created = $this->as('ayesha')->postApi('/projects', $body)->assertCreated();
        $created->assertJsonPath('plannedEnd', null);
        $id = $created->json('id');

        // It can be set later, must not be before the start, and can be cleared again.
        $this->assertApiError($this->patchApi("/projects/$id", ['plannedEnd' => '2026-01-01'], $this->ifMatch(1)), 400, 'VALIDATION_ERROR');
        $this->patchApi("/projects/$id", ['plannedEnd' => '2027-06-30'], $this->ifMatch(1))->assertOk()->assertJsonPath('plannedEnd', '2027-06-30');
        $this->patchApi("/projects/$id", ['plannedEnd' => null], $this->ifMatch(2))->assertOk()->assertJsonPath('plannedEnd', null);
    }

    public function test_list_is_scoped_filtered_and_sorted_by_code(): void
    {
        $owner = $this->as('ayesha')->getApi('/projects')->assertOk();
        $this->assertSame(['BRAND-REFRESH', 'CAT-2026', 'SOC-DEC', 'VID-Q4', 'WEB-2026'], array_column($owner->json('items'), 'code'));
        $owner->assertJsonPath('items.0.taskCounts', ['total' => 5, 'completed' => 1]);
        $this->assertEqualsCanonicalizing([$this->emp('zara'), $this->emp('ali'), $this->emp('fatima')], $owner->json('items.0.memberIds'));
        $owner->assertJsonMissingPath('items.0.createdBy')->assertJsonMissingPath('nextCursor');

        // An employee sees only the projects they belong to or work on.
        $codes = array_column($this->as('usman')->getApi('/projects')->assertOk()->json('items'), 'code');
        $this->assertSame(['VID-Q4'], $codes);

        $this->as('ayesha');
        $this->assertSame(['BRAND-REFRESH', 'WEB-2026'], array_column($this->getApi('/projects?state=ACTIVE')->json('items'), 'code'));
        $this->assertSame(['VID-Q4'], array_column($this->getApi('/projects?q=vx-31')->json('items'), 'code'));
        $this->assertSame([], $this->getApi('/projects?managerId='.$this->emp('ali'))->json('items'));
        $this->assertCount(5, $this->getApi('/projects?managerId='.$this->emp('hamza'))->json('items'));

        // HR has no project.read permission at organization level, but is an employee: only own projects (none).
        $this->assertSame([], $this->as('sana')->getApi('/projects')->assertOk()->json('items'));
    }

    public function test_list_pages_with_keyset_cursors(): void
    {
        $this->as('ayesha');
        $seen = [];
        $cursor = null;
        do {
            $page = $this->getApi('/projects?limit=2'.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk();
            $this->assertLessThanOrEqual(2, count($page->json('items')));
            $seen = array_merge($seen, array_column($page->json('items'), 'code'));
            $cursor = $page->json('nextCursor');
        } while ($cursor);
        $this->assertSame(['BRAND-REFRESH', 'CAT-2026', 'SOC-DEC', 'VID-Q4', 'WEB-2026'], $seen);
        $this->assertApiError($this->getApi('/projects?limit=2&cursor=nonsense'), 400, 'VALIDATION_ERROR');
    }

    public function test_manager_creates_a_draft_project_with_members_and_audit(): void
    {
        $created = $this->as('hamza')->postApi('/projects', $this->body())->assertCreated();
        $created->assertJsonPath('code', 'PACK-27')->assertJsonPath('state', 'DRAFT')->assertJsonPath('version', 1)
            ->assertJsonPath('plannedStart', '2027-01-05')->assertJsonPath('taskCounts', ['total' => 0, 'completed' => 0])
            ->assertJsonPath('memberIds', [$this->emp('ali'), $this->emp('hira')]);
        $id = $created->json('id');

        $this->assertSame(2, ProjectMember::query()->where('project_id', $id)->count());
        $this->assertSame(1, ProjectEvent::query()->where('project_id', $id)->where('transition', 'create')->count());
        $this->assertSame(1, AuditEvent::query()->where('action', 'project.create')->where('target_id', $id)->count());
        // Visible to the creator immediately and to its members, not to others.
        $this->getApi("/projects/$id")->assertOk()->assertJsonPath('permissions.canCreateTask', true);
        $this->as('ali')->getApi("/projects/$id")->assertOk()->assertJsonPath('permissions.canManage', false);
        $this->assertApiError($this->as('usman')->getApi("/projects/$id"), 404, 'NOT_FOUND');
    }

    public function test_project_creation_is_validated_and_denied_to_employees(): void
    {
        $this->assertApiError($this->as('ali')->postApi('/projects', $this->body()), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('nadia')->postApi('/projects', $this->body()), 403, 'FORBIDDEN');

        $this->as('hamza');
        $bad = $this->postApi('/projects', $this->body([
            'code' => 'x', 'name' => ' ', 'managerId' => $this->emp('kamran'), 'plannedEnd' => '2026-12-01', 'memberIds' => [],
        ]));
        $this->assertApiError($bad, 400, 'VALIDATION_ERROR');
        $this->assertEqualsCanonicalizing(['code', 'name', 'managerId', 'plannedEnd', 'memberIds'], array_keys($bad->json('fieldErrors')));

        // Code is unique per organization (case-insensitive input is upper-cased).
        $dup = $this->postApi('/projects', $this->body(['code' => 'web-2026']));
        $this->assertApiError($dup, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.code', 'This code is already used in the organization.');
        // A team manager cannot create a project for another manager; inactive members and unknown keys are rejected.
        $this->assertApiError($this->postApi('/projects', $this->body(['managerId' => $this->emp('zara')])), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.managerId', 'Team managers can only create projects they manage.');
        $this->assertApiError($this->postApi('/projects', $this->body(['memberIds' => [$this->emp('kamran')]])), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.memberIds', 'All members must be active employees.');
        $this->assertApiError($this->postApi('/projects', $this->body(['state' => 'ACTIVE'])), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.state', 'Unknown property.');
        // The owner may create a project for any active manager.
        $this->as('ayesha')->postApi('/projects', $this->body(['managerId' => $this->emp('zara')]))->assertCreated();
    }

    public function test_workspace_payload_has_tasks_activity_deliverables_and_permissions(): void
    {
        $brand = $this->id('prj-brand');
        $ws = $this->as('hamza')->getApi("/projects/$brand")->assertOk();
        $ws->assertJsonStructure([
            'project' => ['id', 'code', 'name', 'state', 'managerId', 'plannedStart', 'plannedEnd', 'memberIds', 'taskCounts', 'version'],
            'tasks' => [['id', 'title', 'state', 'projectCode', 'projectName', 'dependencyBlocked', 'dependencyIds']],
            'activity' => [['id', 'at', 'kind', 'title']],
            'deliverables' => [['review' => ['id', 'decision', 'weightedQuality'], 'submission' => ['id', 'sequence', 'media'], 'task' => ['id', 'title']]],
            'permissions' => ['canManage', 'canCreateTask', 'transitions'],
        ]);
        $this->assertCount(5, $ws->json('tasks'));
        $ws->assertJsonPath('permissions.transitions', ['hold', 'complete', 'cancel'])->assertJsonPath('permissions.canManage', true);
        $ws->assertJsonPath('deliverables.0.review.weightedQuality', '87.50')->assertJsonPath('deliverables.0.submission.sequence', 2);
        $stationery = collect($ws->json('tasks'))->firstWhere('id', $this->id('tsk-stationery'));
        $this->assertTrue($stationery['dependencyBlocked']);

        // A member only sees their own tasks in the workspace and cannot manage.
        $mine = $this->as('fatima')->getApi("/projects/$brand")->assertOk();
        $this->assertEqualsCanonicalizing([$this->id('tsk-palette'), $this->id('tsk-icons')], array_column($mine->json('tasks'), 'id'));
        $mine->assertJsonPath('permissions.transitions', [])->assertJsonPath('permissions.canCreateTask', false);

        $this->assertApiError($this->as('usman')->getApi("/projects/$brand"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/projects/not-a-uuid'), 404, 'NOT_FOUND');
    }

    public function test_settings_update_uses_optimistic_concurrency_and_effective_dated_members(): void
    {
        $web = $this->id('prj-web');
        $this->as('hamza');
        $stale = $this->patchApi("/projects/$web", ['name' => 'Website 2026'], $this->ifMatch(9));
        $this->assertApiError($stale, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.version', 1)->assertJsonPath('latest.code', 'WEB-2026');

        $ok = $this->patchApi("/projects/$web", [
            'name' => 'Website 2026', 'brief' => '', 'memberIds' => [$this->emp('zara'), $this->emp('ali'), $this->emp('hira')],
        ], $this->ifMatch(1))->assertOk();
        $ok->assertJsonPath('name', 'Website 2026')->assertJsonPath('version', 2)->assertJsonMissingPath('brief');
        $this->assertEqualsCanonicalizing([$this->emp('zara'), $this->emp('ali'), $this->emp('hira')], $ok->json('memberIds'));
        // Fatima's membership is ended, not deleted.
        $ended = ProjectMember::query()->where('project_id', $web)->where('employee_id', $this->emp('fatima'))->firstOrFail();
        $this->assertNotNull($ended->effective_to);
        $this->assertSame(1, AuditEvent::query()->where('action', 'project.update')->where('target_id', $web)->count());

        $bad = $this->patchApi("/projects/$web", ['plannedEnd' => '2020-01-01', 'memberIds' => [], 'managerId' => $this->emp('kamran')], $this->ifMatch(2));
        $this->assertEqualsCanonicalizing(['plannedEnd', 'memberIds', 'managerId'], array_keys($this->assertApiError($bad, 400, 'VALIDATION_ERROR')->json('fieldErrors')));

        // Members and other employees cannot edit; invisible projects are 404.
        $this->assertApiError($this->as('ali')->patchApi("/projects/$web", ['name' => 'Mine'], $this->ifMatch(2)), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('usman')->patchApi("/projects/$web", ['name' => 'Mine'], $this->ifMatch(2)), 404, 'NOT_FOUND');
        $this->assertSame('Website 2026', Project::query()->findOrFail($web)->name);
    }

    public function test_lifecycle_transitions_follow_the_state_machine(): void
    {
        $social = $this->id('prj-social');
        $this->as('hamza');
        $this->postApi("/projects/$social/transitions", ['action' => 'activate'], $this->ifMatch(1))->assertOk()->assertJsonPath('state', 'ACTIVE')->assertJsonPath('version', 2);
        // Hold needs a reason; a stale version conflicts; an impossible move is an invalid transition.
        $this->assertApiError($this->postApi("/projects/$social/transitions", ['action' => 'hold'], $this->ifMatch(2)), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi("/projects/$social/transitions", ['action' => 'hold', 'reason' => 'Budget review'], $this->ifMatch(1)), 409, 'VERSION_CONFLICT');
        $this->postApi("/projects/$social/transitions", ['action' => 'hold', 'reason' => 'Budget review'], $this->ifMatch(2))->assertOk()->assertJsonPath('state', 'ON_HOLD');
        $invalid = $this->postApi("/projects/$social/transitions", ['action' => 'archive'], $this->ifMatch(3));
        $this->assertApiError($invalid, 409, 'INVALID_TRANSITION')->assertJsonPath('latest.state', 'ON_HOLD');
        $this->assertSame('Cannot archive a project that is on hold.', $invalid->json('message'));
        $this->assertApiError($this->postApi("/projects/$social/transitions", ['action' => 'explode']), 400, 'VALIDATION_ERROR');

        $this->postApi("/projects/$social/transitions", ['action' => 'cancel', 'reason' => 'Client withdrew'], $this->ifMatch(3))->assertOk()->assertJsonPath('state', 'CANCELLED');
        // Cancelled projects are read-only and can be archived; unarchive restores the prior state.
        $this->assertApiError($this->patchApi("/projects/$social", ['name' => 'X']), 422, 'POLICY_BLOCKED');
        $archived = $this->postApi("/projects/$social/transitions", ['action' => 'archive'])->assertOk()->assertJsonPath('state', 'ARCHIVED');
        $this->assertNotNull($archived->json('archivedAt'));
        $this->getApi("/projects/$social")->assertOk()->assertJsonPath('permissions.transitions', ['unarchive'])->assertJsonPath('permissions.canManage', false);
        $this->assertApiError($this->postApi("/projects/$social/transitions", ['action' => 'unarchive']), 400, 'VALIDATION_ERROR');
        $this->postApi("/projects/$social/transitions", ['action' => 'unarchive', 'reason' => 'Needed for audit'])->assertOk()
            ->assertJsonPath('state', 'CANCELLED')->assertJsonMissingPath('archivedAt');

        $events = ProjectEvent::query()->where('project_id', $social)->orderBy('resulting_version')->pluck('transition')->all();
        $this->assertSame(['activate', 'hold', 'cancel', 'archive', 'unarchive'], $events);
        $this->assertSame($this->emp('hamza'), ProjectEvent::query()->where('project_id', $social)->value('actor_id'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'project.cancel')->where('target_id', $social)->where('reason', 'Client withdrew')->count());

        // Only the manager (or organization scope) may transition.
        $this->assertApiError($this->as('ali')->postApi('/projects/'.$this->id('prj-web').'/transitions', ['action' => 'hold', 'reason' => 'nope']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('usman')->postApi('/projects/'.$this->id('prj-web').'/transitions', ['action' => 'hold', 'reason' => 'nope']), 404, 'NOT_FOUND');
        $this->as('ayesha')->postApi('/projects/'.$this->id('prj-web').'/transitions', ['action' => 'hold', 'reason' => 'Owner pause'])->assertOk();
    }

    public function test_completion_requires_closed_tasks_no_pending_reviews_and_no_pending_transfers(): void
    {
        $this->as('hamza');
        $web = $this->id('prj-web');
        $blocked = $this->postApi("/projects/$web/transitions", ['action' => 'complete'], $this->ifMatch(1));
        $this->assertApiError($blocked, 422, 'POLICY_BLOCKED');
        $this->assertSame('Completion is blocked: 4 task(s) not completed or cancelled, 1 pending review(s), 0 pending transfer(s).', $blocked->json('message'));
        $this->assertSame('ACTIVE', Project::query()->findOrFail($web)->state);

        // A finished project can be reopened (with a reason) and completed again.
        $catalog = $this->id('prj-catalog');
        $this->assertApiError($this->postApi("/projects/$catalog/transitions", ['action' => 'reopen'], $this->ifMatch(1)), 400, 'VALIDATION_ERROR');
        $this->postApi("/projects/$catalog/transitions", ['action' => 'reopen', 'reason' => 'Late correction'], $this->ifMatch(1))->assertOk()->assertJsonPath('state', 'ACTIVE');

        // A transfer still in flight for a draft blocks completion even when every task is closed.
        $draft = \App\Models\Submission::query()->create([
            'organization_id' => \Database\Seeders\Demo::org(), 'task_id' => $this->id('tsk-cat-cover'), 'sequence' => 2,
            'author_id' => $this->emp('ali'), 'summary' => '', 'state' => 'DRAFT', 'work_log_ids' => [],
        ]);
        $mediaId = $this->media('ali', 'TRANSFERRING');
        $this->attachFile($draft->id, $mediaId);
        $pending = $this->postApi("/projects/$catalog/transitions", ['action' => 'complete'], $this->ifMatch(2));
        $this->assertApiError($pending, 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('0 task(s) not completed or cancelled, 0 pending review(s), 1 pending transfer(s)', $pending->json('message'));

        MediaAsset::query()->whereKey($mediaId)->update(['state' => 'AVAILABLE']);
        $this->postApi("/projects/$catalog/transitions", ['action' => 'complete'], $this->ifMatch(2))->assertOk()->assertJsonPath('state', 'COMPLETED')->assertJsonPath('version', 3);
    }
}
