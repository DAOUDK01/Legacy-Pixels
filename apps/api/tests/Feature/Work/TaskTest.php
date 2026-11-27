<?php

namespace Tests\Feature\Work;

use App\Models\AuditEvent;
use App\Models\Notification;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskBaselineRevision;
use App\Models\TaskComment;
use App\Models\TaskDependency;
use App\Models\TaskEvent;
use App\Support\Tz;
use Tests\TestCase;

/** Tasks: list/board, creation, workspace, edits, dependencies, comments and attachments (sections 5–6). */
class TaskTest extends TestCase
{
    use WorkHelpers;

    private function newTask(array $overrides = []): array
    {
        return array_merge([
            'projectId' => $this->id('prj-web'),
            'title' => 'Footer design',
            'brief' => 'Deliver desktop and mobile footer layouts',
            'acceptanceChecklist' => ['Source file', 'Approved export'],
            'assigneeId' => $this->emp('ali'),
            'reviewerId' => $this->emp('zara'),
            'priority' => 'HIGH',
            'baselinePoints' => '8',
            'estimateMinutes' => 240,
            'dueAt' => '2027-01-15T12:00:00.000Z',
        ], $overrides);
    }

    /* ------------------------------------------------------------------ list */

    public function test_list_is_limited_to_visible_tasks_and_sorted_by_due_date(): void
    {
        $mine = $this->as('ali')->getApi('/tasks?mine=1')->assertOk();
        $mine->assertJsonPath('total', 7)->assertJsonMissingPath('nextCursor');
        $titles = array_column($mine->json('items'), 'title');
        $this->assertSame('Catalogue cover', $titles[0]);
        $this->assertSame('Stationery set', $titles[6]);
        $due = array_column($mine->json('items'), 'dueAt');
        $sorted = $due;
        sort($sorted);
        $this->assertSame($sorted, $due);
        $mine->assertJsonPath('items.0.projectCode', 'CAT-2026')->assertJsonPath('items.0.projectName', 'Product Catalog 2026')
            ->assertJsonPath('items.0.baselinePoints', '3.00')->assertJsonPath('items.0.dependencyBlocked', false);
        $stationery = collect($mine->json('items'))->firstWhere('id', $this->id('tsk-stationery'));
        $this->assertTrue($stationery['dependencyBlocked']);
        $this->assertSame([$this->id('tsk-guidelines')], $stationery['dependencyIds']);

        // AC01: an employee never receives another employee's tasks, whatever the filter.
        foreach (['/tasks', '/tasks?assigneeId='.$this->emp('fatima'), '/tasks?projectId='.$this->id('prj-video'), '/tasks?includeClosed=1&q=e'] as $uri) {
            foreach ($this->getApi($uri)->assertOk()->json('items') as $row) {
                $this->assertSame($this->emp('ali'), $row['assigneeId']);
            }
        }
        $this->getApi('/tasks?assigneeId='.$this->emp('fatima'))->assertJsonPath('total', 0);

        // Reviewer: tasks they review. Manager: every task of the projects they run. Auditor: read-only organization scope.
        $this->as('zara')->getApi('/tasks')->assertOk()->assertJsonPath('total', 14);
        $this->as('hamza')->getApi('/tasks')->assertOk()->assertJsonPath('total', 16);
        $this->as('nadia')->getApi('/tasks?mine=1')->assertOk()->assertJsonPath('total', 0);
        $this->getApi('/tasks')->assertJsonPath('total', 16);
    }

    public function test_list_filters(): void
    {
        $this->as('ayesha');
        $ids = fn (string $query) => array_column($this->getApi("/tasks?$query")->assertOk()->json('items'), 'id');

        $this->assertEqualsCanonicalizing([$this->id('tsk-palette'), $this->id('tsk-home')], $ids('state=SUBMITTED'));
        $this->assertCount(4, $ids('state=SUBMITTED,DRAFT'));
        $this->assertSame([$this->id('tsk-home')], $ids('priority=URGENT'));
        $this->assertCount(3, $ids('projectId='.$this->id('prj-video')));
        $this->assertCount(4, $ids('assigneeId='.$this->emp('fatima')));
        $this->assertSame([], $ids('reviewerId='.$this->emp('zara').'&state=DRAFT'));
        $this->assertSame([], $ids('projectId=not-a-uuid'));
        $this->assertSame([$this->id('tsk-hero')], $ids('overdue=1'));
        $this->assertSame([$this->id('tsk-hero')], $ids('q=HERO'));
        $this->assertSame([], $ids('q='.urlencode('100%')));

        $today = Tz::today('Asia/Karachi');
        $window = $ids('dueFrom='.$today.'&dueTo='.Tz::addDays($today, 4));
        $this->assertEqualsCanonicalizing([$this->id('tsk-icons'), $this->id('tsk-palette'), $this->id('tsk-ep1'), $this->id('tsk-mobile')], $window);

        $byPriority = $this->getApi('/tasks?sort=priority')->json('items');
        $this->assertSame($this->id('tsk-home'), $byPriority[0]['id']);
        $rank = ['URGENT' => 0, 'HIGH' => 1, 'MEDIUM' => 2, 'LOW' => 3];
        $ranks = array_map(fn ($row) => $rank[$row['priority']], $byPriority);
        $sorted = $ranks;
        sort($sorted);
        $this->assertSame($sorted, $ranks);

        // Cancelled tasks are hidden unless asked for.
        Task::query()->whereKey($this->id('tsk-social-1'))->update(['state' => 'CANCELLED']);
        $this->getApi('/tasks')->assertJsonPath('total', 15);
        $this->getApi('/tasks?includeClosed=1')->assertJsonPath('total', 16);
        $this->assertSame([$this->id('tsk-social-1')], $ids('state=CANCELLED'));
    }

    public function test_list_pages_with_keyset_cursors_in_both_sort_orders(): void
    {
        $this->as('hamza');
        foreach (['', '&sort=priority'] as $sort) {
            $all = array_column($this->getApi('/tasks?includeClosed=1'.$sort)->json('items'), 'id');
            $this->assertCount(16, $all);
            $seen = [];
            $cursor = null;
            $pages = 0;
            do {
                $page = $this->getApi('/tasks?includeClosed=1&limit=5'.$sort.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk();
                $page->assertJsonPath('total', 16);
                $seen = array_merge($seen, array_column($page->json('items'), 'id'));
                $cursor = $page->json('nextCursor');
                $pages++;
            } while ($cursor && $pages < 10);
            $this->assertSame(4, $pages);
            $this->assertSame($all, $seen);
        }
        $this->assertApiError($this->getApi('/tasks?cursor=garbage'), 400, 'VALIDATION_ERROR');
    }

    /* ------------------------------------------------------------------ create */

    public function test_manager_creates_a_draft_task(): void
    {
        $created = $this->as('hamza')->postApi('/tasks', $this->newTask(['dependencyIds' => [$this->id('tsk-home')]]))->assertCreated();
        $created->assertJsonPath('state', 'DRAFT')->assertJsonPath('version', 1);
        $this->assertSame(['id', 'state', 'version'], array_keys($created->json()));
        $id = $created->json('id');

        $detail = $this->getApi("/tasks/$id")->assertOk();
        $detail->assertJsonPath('task.baselinePoints', '8.00')->assertJsonPath('task.rubricVersion', 1)->assertJsonPath('task.baselineVersion', 1)
            ->assertJsonPath('task.dueAt', '2027-01-15T12:00:00.000Z')->assertJsonPath('task.baselineDueAt', '2027-01-15T12:00:00.000Z')
            ->assertJsonPath('task.acceptanceChecklist', [['id' => 'c1', 'label' => 'Source file'], ['id' => 'c2', 'label' => 'Approved export']])
            ->assertJsonPath('task.dependencyIds', [$this->id('tsk-home')])
            ->assertJsonPath('events.0.transition', 'create')->assertJsonPath('events.0.actorId', $this->emp('hamza'))
            ->assertJsonPath('permissions.transitions', ['assign', 'cancel']);
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.create')->where('target_id', $id)->count());
    }

    public function test_create_and_assign_in_one_step_notifies_the_assignee(): void
    {
        $created = $this->as('hamza')->postApi('/tasks', $this->newTask(['assignNow' => true]))->assertCreated();
        $created->assertJsonPath('state', 'ASSIGNED')->assertJsonPath('version', 2);
        $id = $created->json('id');
        $this->assertSame(['create', 'assign'], TaskEvent::query()->where('task_id', $id)->orderBy('resulting_version')->pluck('transition')->all());
        $notice = Notification::query()->where('user_id', $this->usr('ali'))->where('href', "/tasks/$id")->firstOrFail();
        $this->assertSame('ASSIGNMENT', $notice->kind);
        $this->assertSame('New task: Footer design', $notice->title);

        // Required before assignment: brief, assignee, reviewer, estimate (or reason) and acceptance criteria.
        $missing = $this->postApi('/tasks', ['projectId' => $this->id('prj-web'), 'title' => 'Bare', 'baselinePoints' => '1', 'dueAt' => '2027-01-15T12:00:00Z', 'assignNow' => true]);
        $this->assertApiError($missing, 400, 'VALIDATION_ERROR');
        $this->assertEqualsCanonicalizing(['brief', 'assigneeId', 'reviewerId', 'estimateMinutes', 'acceptanceChecklist'], array_keys($missing->json('fieldErrors')));
    }

    public function test_task_creation_guards(): void
    {
        // Only managers of the project (or organization scope) create tasks.
        $this->assertApiError($this->as('ali')->postApi('/tasks', $this->newTask()), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('zara')->postApi('/tasks', $this->newTask()), 403, 'FORBIDDEN');
        $this->as('ayesha')->postApi('/tasks', $this->newTask())->assertCreated();

        $this->as('hamza');
        // AC03: assignment to an inactive employee is rejected (suspended and not-yet-active alike).
        foreach (['kamran', 'maryam'] as $inactive) {
            $r = $this->postApi('/tasks', $this->newTask(['assigneeId' => $this->emp($inactive)]));
            $this->assertApiError($r, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.assigneeId', 'Assignment to an inactive employee is rejected.');
        }
        $this->assertApiError($this->postApi('/tasks', $this->newTask(['reviewerId' => $this->emp('kamran')])), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reviewerId', 'The reviewer is not an active employee.');

        $bad = $this->postApi('/tasks', $this->newTask(['title' => '', 'baselinePoints' => '8.123', 'dueAt' => 'tomorrow', 'dependencyIds' => ['7b0e5a0e-0000-4000-8000-000000000000'], 'priority' => 'ASAP']));
        $this->assertEqualsCanonicalizing(['title', 'baselinePoints', 'dueAt', 'dependencyIds', 'priority'], array_keys($this->assertApiError($bad, 400, 'VALIDATION_ERROR')->json('fieldErrors')));

        $this->assertApiError($this->postApi('/tasks', $this->newTask(['projectId' => '7b0e5a0e-0000-4000-8000-000000000000'])), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.projectId', 'Choose a project you manage.');
        $this->assertApiError($this->postApi('/tasks', $this->newTask(['version' => 9])), 400, 'VALIDATION_ERROR');

        // Archived projects accept no new work.
        \App\Models\Project::query()->whereKey($this->id('prj-catalog'))->update(['state' => 'ARCHIVED']);
        $this->assertApiError($this->postApi('/tasks', $this->newTask(['projectId' => $this->id('prj-catalog')])), 422, 'POLICY_BLOCKED');
    }

    /* ------------------------------------------------------------------ detail */

    public function test_task_detail_payload_and_role_specific_permissions(): void
    {
        $home = $this->id('tsk-home');
        $ali = $this->as('ali')->getApi("/tasks/$home")->assertOk();
        $ali->assertJsonStructure([
            'task' => ['id', 'projectId', 'title', 'brief', 'acceptanceChecklist', 'assigneeId', 'reviewerId', 'state', 'priority', 'baselinePoints', 'baselineDueAt', 'dueAt', 'baselineVersion', 'rubricVersion', 'dependencyIds', 'version', 'createdAt', 'updatedAt'],
            'project' => ['id', 'code', 'name', 'state', 'managerId', 'memberIds'],
            'events' => [['id', 'taskId', 'transition', 'actorId', 'toState', 'occurredAt', 'resultingVersion']],
            'comments' => [['id', 'taskId', 'authorId', 'body', 'createdAt']],
            'submissions' => [['id', 'taskId', 'sequence', 'authorId', 'summary', 'state', 'mediaIds', 'workLogIds', 'media' => [['id', 'name', 'mimeType', 'sizeBytes', 'state']]]],
            'reviews', 'predecessors', 'successors', 'workLogs', 'audit', 'attachments',
            'permissions' => ['isManager', 'isAssignee', 'isReviewer', 'canEdit', 'canSubmit', 'canReview', 'canComment', 'canLogWork', 'selfReviewBlocked', 'dependencyBlocked', 'transitions'],
        ]);
        $ali->assertJsonPath('task.state', 'SUBMITTED')->assertJsonPath('task.version', 4)->assertJsonPath('project.code', 'WEB-2026')
            ->assertJsonPath('permissions.isAssignee', true)->assertJsonPath('permissions.isManager', false)->assertJsonPath('permissions.canSubmit', false)
            ->assertJsonPath('permissions.canComment', true)->assertJsonPath('permissions.canLogWork', true)->assertJsonPath('permissions.transitions', [])
            ->assertJsonPath('events.0.transition', 'submitted')->assertJsonPath('submissions.0.sequence', 1);
        $this->assertCount(3, $ali->json('submissions.0.media'));
        $this->assertCount(2, $ali->json('comments'));
        $ali->assertJsonMissingPath('submissions.0.media.0.driveId')->assertJsonMissingPath('task.createdBy');
        // The predecessor belongs to someone else: state only, no title.
        $ali->assertJsonPath('predecessors.0', ['id' => $this->id('tsk-wire'), 'title' => 'Restricted task', 'state' => 'COMPLETED', 'visible' => false]);
        foreach ($ali->json('workLogs') as $log) {
            $this->assertSame($this->emp('ali'), $log['employeeId']);
        }

        $zara = $this->as('zara')->getApi("/tasks/$home")->assertOk();
        $zara->assertJsonPath('permissions.isReviewer', true)->assertJsonPath('permissions.canReview', true)->assertJsonPath('permissions.canEdit', false)
            ->assertJsonPath('predecessors.0.title', 'Homepage wireframes')->assertJsonPath('workLogs', []);

        $hamza = $this->as('hamza')->getApi("/tasks/$home")->assertOk();
        $hamza->assertJsonPath('permissions.isManager', true)->assertJsonPath('permissions.canEdit', true)->assertJsonPath('permissions.transitions', ['cancel']);
        $this->assertNotEmpty($hamza->json('workLogs'));
        $this->getApi('/tasks/'.$this->id('tsk-wire'))->assertOk()->assertJsonPath('successors.0.id', $home);

        // Draft submissions are visible to their author and managers only.
        $icons = $this->id('tsk-icons');
        $this->assertSame([2, 1], array_column($this->getApi("/tasks/$icons")->json('submissions'), 'sequence'));
        $this->assertSame([1], array_column($this->as('zara')->getApi("/tasks/$icons")->json('submissions'), 'sequence'));
        $this->assertSame([2, 1], array_column($this->as('fatima')->getApi("/tasks/$icons")->json('submissions'), 'sequence'));
    }

    public function test_another_employee_gets_404_on_every_task_endpoint(): void
    {
        // AC01: Fatima cannot read or change Ali's task by guessing its id.
        $hero = $this->id('tsk-hero');
        $this->as('fatima');
        $this->assertApiError($this->getApi("/tasks/$hero"), 404, 'NOT_FOUND');
        $this->assertApiError($this->patchApi("/tasks/$hero", ['title' => 'Mine now']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/tasks/$hero/transitions", ['action' => 'start']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/tasks/$hero/dependencies", ['predecessorId' => $this->id('tsk-palette')]), 404, 'NOT_FOUND');
        $this->assertApiError($this->deleteApi("/tasks/$hero/dependencies/".$this->id('tsk-palette')), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/tasks/$hero/comments", ['body' => 'Hello there']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/tasks/$hero/submissions"), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi("/tasks/$hero/work-logs"), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/tasks/$hero/work-logs", ['businessDate' => Tz::today('Asia/Karachi'), 'durationMinutes' => 30, 'description' => 'Sneaky']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/tasks/$hero/attachments", ['mediaId' => $this->id('med-pal-2')]), 404, 'NOT_FOUND');
        // Ali's submission on another task is equally out of reach.
        $this->assertApiError($this->patchApi('/submissions/'.$this->id('sub-home-1'), ['summary' => 'x']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/submissions/'.$this->id('sub-home-1').'/submit', ['summary' => 'Take over this work']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/submissions/'.$this->id('sub-home-1').'/reviews', ['decision' => 'APPROVE']), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/tasks/not-a-uuid'), 404, 'NOT_FOUND');
        $this->assertSame('Hero illustration', $this->taskModel('tsk-hero')->title);
        $this->assertApiError($this->asGuest()->getApi("/tasks/$hero"), 401, 'AUTH_REQUIRED');
    }

    /* ------------------------------------------------------------------ edit */

    public function test_manager_edits_with_if_match_and_gets_latest_on_conflict(): void
    {
        $hero = $this->id('tsk-hero');
        $this->as('hamza');
        $stale = $this->patchApi("/tasks/$hero", ['title' => 'Hero art'], $this->ifMatch(1));
        $this->assertApiError($stale, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.version', 2)->assertJsonPath('latest.title', 'Hero illustration');

        $ok = $this->patchApi("/tasks/$hero", ['title' => 'Hero art', 'priority' => 'URGENT', 'estimateMinutes' => 600], $this->ifMatch(2))->assertOk();
        $ok->assertJsonPath('title', 'Hero art')->assertJsonPath('priority', 'URGENT')->assertJsonPath('estimateMinutes', 600)->assertJsonPath('version', 3)->assertJsonPath('baselineVersion', 1);
        $this->assertSame('edit', TaskEvent::query()->where('task_id', $hero)->where('resulting_version', 3)->value('transition'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.update')->where('target_id', $hero)->count());
        $this->assertSame(0, TaskBaselineRevision::query()->where('task_id', $hero)->count());

        $this->assertApiError($this->patchApi("/tasks/$hero", ['state' => 'APPROVED'], $this->ifMatch(3)), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi("/tasks/$hero", ['title' => ' ', 'priority' => 'NOW'], $this->ifMatch(3)), 400, 'VALIDATION_ERROR');
        // The assignee and the reviewer cannot edit; closed tasks cannot be edited at all.
        $this->assertApiError($this->as('ali')->patchApi("/tasks/$hero", ['title' => 'Mine']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('zara')->patchApi("/tasks/$hero", ['title' => 'Mine']), 403, 'FORBIDDEN');
        $closed = $this->as('hamza')->patchApi('/tasks/'.$this->id('tsk-wire'), ['title' => 'Reopened?']);
        $this->assertApiError($closed, 409, 'INVALID_TRANSITION')->assertJsonPath('latest.state', 'COMPLETED');
    }

    public function test_deadline_and_points_changes_need_a_reason_and_are_recorded_as_baseline_revisions(): void
    {
        $guidelines = $this->id('tsk-guidelines'); // IN_PROGRESS, work has started
        $this->as('hamza');
        $before = $this->taskModel('tsk-guidelines');

        $r = $this->patchApi("/tasks/$guidelines", ['dueAt' => '2027-02-01T13:00:00.000Z'], $this->ifMatch(3));
        $this->assertApiError($r, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'Deadline changes require a reason.');
        $r = $this->patchApi("/tasks/$guidelines", ['baselinePoints' => '21'], $this->ifMatch(3));
        $this->assertApiError($r, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'Changing planned output points after work begins requires a reason.');

        // Operational deadline change: the agreed baseline stays, old/new date, reason and approver are stored.
        $moved = $this->patchApi("/tasks/$guidelines", ['dueAt' => '2027-02-01T13:00:00.000Z', 'reason' => 'Client moved the print date'], $this->ifMatch(3))->assertOk();
        $moved->assertJsonPath('dueAt', '2027-02-01T13:00:00.000Z')->assertJsonPath('baselineDueAt', $before->toApi()['baselineDueAt'])
            ->assertJsonPath('baselineVersion', 1)->assertJsonPath('version', 4);
        $rev = TaskBaselineRevision::query()->where('task_id', $guidelines)->firstOrFail();
        $this->assertSame(1, $rev->baseline_version);
        $this->assertTrue($rev->due_before->equalTo($before->due_at));
        $this->assertSame('2027-02-01T13:00:00.000Z', \App\Support\Api::ts($rev->due_after));
        $this->assertSame('Client moved the print date', $rev->reason);
        $this->assertSame($this->emp('hamza'), $rev->approver_id);
        $this->assertSame('baseline_revision', TaskEvent::query()->where('task_id', $guidelines)->where('resulting_version', 4)->value('transition'));

        // Points and a re-baselined deadline create a new baseline version.
        $rebased = $this->patchApi("/tasks/$guidelines", [
            'baselinePoints' => '21', 'dueAt' => '2027-02-10T13:00:00.000Z', 'baselineDueChange' => true, 'reason' => 'Scope grew to 40 pages',
        ], $this->ifMatch(4))->assertOk();
        $rebased->assertJsonPath('baselinePoints', '21.00')->assertJsonPath('baselineVersion', 2)->assertJsonPath('baselineDueAt', '2027-02-10T13:00:00.000Z');
        $rev = TaskBaselineRevision::query()->where('task_id', $guidelines)->where('baseline_version', 2)->firstOrFail();
        $this->assertSame('13.00', $rev->points_before);
        $this->assertSame('21.00', $rev->points_after);
        $this->assertSame('Scope grew to 40 pages', $rev->reason);

        // In Draft the plan is still open: no reason, no baseline revision.
        $draft = $this->id('tsk-a11y');
        $this->patchApi("/tasks/$draft", ['baselinePoints' => '5.5', 'dueAt' => '2027-03-01T13:00:00Z'], $this->ifMatch(1))->assertOk()
            ->assertJsonPath('baselinePoints', '5.50')->assertJsonPath('baselineVersion', 1)->assertJsonPath('baselineDueAt', '2027-03-01T13:00:00.000Z');
        $this->assertSame(0, TaskBaselineRevision::query()->where('task_id', $draft)->count());

        // Acceptance criteria are frozen once work has been submitted.
        $frozen = $this->patchApi('/tasks/'.$this->id('tsk-home'), ['acceptanceChecklist' => ['Something else']]);
        $this->assertApiError($frozen, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.acceptanceChecklist', 'Acceptance criteria are frozen once work has been submitted.');
    }

    public function test_reviewer_reassignment_is_audited_and_assignee_rules_hold(): void
    {
        $home = $this->id('tsk-home');
        $this->as('hamza');
        $this->assertApiError($this->patchApi("/tasks/$home", ['reviewerId' => $this->emp('hamza')], $this->ifMatch(4)), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'Reassignment requires a reason.');
        $this->patchApi("/tasks/$home", ['reviewerId' => $this->emp('hamza'), 'reason' => 'Zara is on leave'], $this->ifMatch(4))->assertOk()
            ->assertJsonPath('reviewerId', $this->emp('hamza'))->assertJsonPath('version', 5);
        $this->assertSame('reassign_reviewer', TaskEvent::query()->where('task_id', $home)->where('resulting_version', 5)->value('transition'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.reviewer.reassign')->where('target_id', $home)->where('reason', 'Zara is on leave')->count());
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('hamza'))->where('title', 'Review assigned: Homepage design')->count());

        // AC03: an inactive employee cannot be assigned; an assigned task keeps an accountable assignee.
        $r = $this->patchApi("/tasks/$home", ['assigneeId' => $this->emp('kamran'), 'reason' => 'Cover'], $this->ifMatch(5));
        $this->assertApiError($r, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.assigneeId', 'Assignment to an inactive employee is rejected.');
        $r = $this->patchApi("/tasks/$home", ['assigneeId' => null, 'reason' => 'Nobody'], $this->ifMatch(5));
        $this->assertApiError($r, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.assigneeId', 'An assigned task must keep an accountable assignee.');
        $this->assertSame($this->emp('ali'), $this->taskModel('tsk-home')->assignee_id);
    }

    /* ------------------------------------------------------------------ dependencies */

    public function test_dependency_graph_rejects_self_links_duplicates_and_cycles(): void
    {
        $hero = $this->id('tsk-hero');
        $mobile = $this->id('tsk-mobile');
        $this->as('hamza');

        $added = $this->postApi("/tasks/$hero/dependencies", ['predecessorId' => $mobile], $this->ifMatch(2))->assertOk();
        $added->assertJsonPath('dependencyIds', [$mobile])->assertJsonPath('version', 3);
        $this->assertSame('Depends on Mobile layouts for inner pages', TaskEvent::query()->where('task_id', $hero)->where('transition', 'dependency_add')->value('reason'));
        $this->getApi("/tasks/$hero")->assertJsonPath('permissions.dependencyBlocked', true)->assertJsonPath('predecessors.0.id', $mobile);

        $err = fn ($response) => $this->assertApiError($response, 400, 'VALIDATION_ERROR')->json('fieldErrors.predecessorId');
        $this->assertSame('A task cannot depend on itself.', $err($this->postApi("/tasks/$hero/dependencies", ['predecessorId' => $hero])));
        $this->assertSame('This dependency already exists.', $err($this->postApi("/tasks/$hero/dependencies", ['predecessorId' => $mobile])));
        $this->assertSame('Unknown task.', $err($this->postApi("/tasks/$hero/dependencies", ['predecessorId' => '7b0e5a0e-0000-4000-8000-000000000000'])));
        $this->assertSame('Unknown task.', $err($this->postApi("/tasks/$hero/dependencies", [])));
        // AC03: a direct cycle (mobile -> hero -> mobile) and a transitive one (logo -> stationery -> guidelines -> logo).
        $this->assertSame('This would create a dependency cycle.', $err($this->postApi("/tasks/$mobile/dependencies", ['predecessorId' => $hero])));
        $this->assertSame('This would create a dependency cycle.', $err($this->postApi('/tasks/'.$this->id('tsk-logo').'/dependencies', ['predecessorId' => $this->id('tsk-stationery')])));
        $this->assertSame(0, TaskDependency::query()->where('successor_id', $this->id('tsk-logo'))->count());

        $this->assertApiError($this->postApi("/tasks/$hero/dependencies", ['predecessorId' => $this->id('tsk-home')], $this->ifMatch(2)), 409, 'VERSION_CONFLICT');
        $this->assertApiError($this->as('ali')->postApi("/tasks/$hero/dependencies", ['predecessorId' => $this->id('tsk-home')]), 403, 'FORBIDDEN');
        $this->assertApiError($this->deleteApi("/tasks/$hero/dependencies/$mobile"), 403, 'FORBIDDEN');

        $removed = $this->as('hamza')->deleteApi("/tasks/$hero/dependencies/$mobile", [], $this->ifMatch(3))->assertOk();
        $removed->assertJsonPath('dependencyIds', [])->assertJsonPath('version', 4);
        $this->assertApiError($this->deleteApi("/tasks/$hero/dependencies/$mobile"), 404, 'NOT_FOUND');
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.dependency.remove')->where('target_id', $hero)->count());
    }

    /* ------------------------------------------------------------------ comments & attachments */

    public function test_comments_can_be_anchored_and_edits_preserve_history(): void
    {
        $home = $this->id('tsk-home');
        $posted = $this->as('ali')->postApi("/tasks/$home/comments", ['body' => '  Exports are in the zip.  '])->assertCreated();
        $posted->assertJsonPath('body', 'Exports are in the zip.')->assertJsonPath('authorId', $this->emp('ali'))->assertJsonPath('taskId', $home)->assertJsonMissingPath('anchor');
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('zara'))->where('title', 'New comment on Homepage design')->count());

        $anchored = $this->as('zara')->postApi("/tasks/$home/comments", [
            'body' => 'Spacing is off on the mobile export.', 'anchor' => ['submissionId' => $this->id('sub-home-1'), 'mediaId' => $this->id('med-home-3')],
        ])->assertCreated();
        $anchored->assertJsonPath('anchor', ['submissionId' => $this->id('sub-home-1'), 'mediaId' => $this->id('med-home-3')]);

        $this->assertApiError($this->postApi("/tasks/$home/comments", ['body' => 'x', 'anchor' => ['submissionId' => $this->id('sub-palette-1')]]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi("/tasks/$home/comments", ['body' => 'x', 'anchor' => ['submissionId' => $this->id('sub-home-1'), 'mediaId' => $this->id('med-pal-1')]]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi("/tasks/$home/comments", ['body' => '   ']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.body', 'Write a comment.');
        $this->assertApiError($this->postApi("/tasks/$home/comments", ['body' => str_repeat('a', 4001)]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.body', 'Comments are limited to 4000 characters.');
        // The auditor can read the task but is not a participant.
        $this->assertApiError($this->as('nadia')->postApi("/tasks/$home/comments", ['body' => 'Audit note']), 403, 'FORBIDDEN');

        // Edits: author only, previous text kept.
        $id = $posted->json('id');
        $this->assertApiError($this->as('hamza')->patchApi("/tasks/$home/comments/$id", ['body' => 'Rewritten by manager']), 403, 'FORBIDDEN');
        $edited = $this->as('ali')->patchApi("/tasks/$home/comments/$id", ['body' => 'Exports are in layout.zip.'])->assertOk();
        $edited->assertJsonPath('body', 'Exports are in layout.zip.');
        $this->assertNotNull($edited->json('editedAt'));
        $this->patchApi("/tasks/$home/comments/$id", ['body' => 'Exports are in layout.zip (v2).'])->assertOk();
        $row = TaskComment::query()->findOrFail($id);
        $this->assertSame(['Exports are in the zip.', 'Exports are in layout.zip.'], array_column($row->edit_history, 'body'));
        $this->assertApiError($this->patchApi("/tasks/$home/comments/$id", ['body' => '']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi('/tasks/'.$this->id('tsk-hero')."/comments/$id", ['body' => 'Wrong task']), 404, 'NOT_FOUND');
        $this->assertContains('Exports are in layout.zip (v2).', array_column($this->getApi("/tasks/$home")->json('comments'), 'body'));
    }

    public function test_attachments_are_removed_as_tombstones(): void
    {
        $hero = $this->id('tsk-hero');
        $reference = $this->media('ali', 'AVAILABLE', 'moodboard.pdf', 'PROJECT_REFERENCE');
        $this->as('ali');
        $this->assertApiError($this->postApi("/tasks/$hero/attachments", ['mediaId' => $this->media('ali', 'SCANNING')]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi("/tasks/$hero/attachments", ['mediaId' => $this->id('med-pal-2')]), 400, 'VALIDATION_ERROR'); // someone else's file

        $added = $this->postApi("/tasks/$hero/attachments", ['mediaId' => $reference])->assertCreated();
        $added->assertJsonPath('mediaId', $reference)->assertJsonPath('purpose', 'REFERENCE')->assertJsonPath('addedBy', $this->emp('ali'))->assertJsonPath('media.name', 'moodboard.pdf');
        $id = $added->json('id');
        $this->assertApiError($this->postApi("/tasks/$hero/attachments", ['mediaId' => $reference]), 400, 'VALIDATION_ERROR');
        $this->getApi("/tasks/$hero")->assertJsonPath('attachments.0.id', $id);

        // The reviewer may not remove someone else's attachment; the uploader (or a manager) may.
        $this->assertApiError($this->as('zara')->deleteApi("/tasks/$hero/attachments/$id"), 403, 'FORBIDDEN');
        $this->as('ali')->deleteApi("/tasks/$hero/attachments/$id")->assertOk()->assertJsonPath('removedBy', $this->emp('ali'));
        $this->getApi("/tasks/$hero")->assertJsonPath('attachments', []);
        $row = TaskAttachment::query()->findOrFail($id); // history is kept
        $this->assertNotNull($row->removed_at);
        $this->assertSame('AVAILABLE', \App\Models\MediaAsset::query()->findOrFail($reference)->state);
        $this->assertApiError($this->deleteApi("/tasks/$hero/attachments/$id"), 404, 'NOT_FOUND');
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.attachment.remove')->where('target_id', $hero)->count());
    }
}
