<?php

namespace Tests\Feature\Work;

use App\Domain\Performance\ScoreCalculator;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Support\Ctx;
use Database\Seeders\Demo;
use Tests\TestCase;

/**
 * Every field of the New task form is optional: an empty task lands in the organization's
 * "General tasks" project as an untitled draft with no due date and 0 points.
 */
class OptionalTaskFieldsTest extends TestCase
{
    use WorkHelpers;

    private function general(): ?Project
    {
        return Project::query()->withoutGlobalScopes()->where('organization_id', Demo::org())->where('code', 'GENERAL')->first();
    }

    public function test_an_empty_task_is_created_in_the_general_project_with_defaults(): void
    {
        $this->assertNull($this->general());
        $created = $this->as('hamza')->postApi('/tasks', [])->assertCreated();
        $created->assertJsonPath('state', 'DRAFT')->assertJsonPath('version', 1);
        $id = $created->json('id');

        $general = $this->general();
        $this->assertNotNull($general);
        $this->assertSame('General tasks', $general->name);
        $this->assertSame('ACTIVE', $general->state);
        $this->assertSame($this->emp('hamza'), $general->manager_id);
        $this->assertSame([$this->emp('hamza')], ProjectMember::query()->withoutGlobalScopes()->where('project_id', $general->id)->pluck('employee_id')->all());

        $detail = $this->getApi("/tasks/$id")->assertOk();
        $detail->assertJsonPath('task.projectId', $general->id)->assertJsonPath('task.title', 'Untitled task')
            ->assertJsonPath('task.baselinePoints', '0.00')->assertJsonPath('task.priority', 'MEDIUM')
            ->assertJsonPath('task.dueAt', null)->assertJsonPath('task.baselineDueAt', null)
            ->assertJsonPath('task.brief', '')->assertJsonPath('task.acceptanceChecklist', [])
            ->assertJsonPath('task.assigneeId', null)->assertJsonPath('task.reviewerId', null);

        // Empty strings from a form count as "not given".
        $this->postApi('/tasks', ['projectId' => '', 'title' => '  ', 'baselinePoints' => '', 'dueAt' => '', 'priority' => '', 'assigneeId' => '', 'reviewerId' => ''])->assertCreated();
    }

    public function test_a_second_empty_task_reuses_the_general_project(): void
    {
        $this->as('hamza');
        $first = $this->postApi('/tasks', [])->assertCreated()->json('id');
        $second = $this->postApi('/tasks', [])->assertCreated()->json('id');
        $this->assertSame(1, Project::query()->withoutGlobalScopes()->where('code', 'GENERAL')->count());
        $this->assertSame(Task::query()->withoutGlobalScopes()->find($first)->project_id, Task::query()->withoutGlobalScopes()->find($second)->project_id);

        // The owner (organization scope) can always add to it.
        $this->as('ayesha')->postApi('/tasks', [])->assertCreated();
        $this->assertSame(1, Project::query()->withoutGlobalScopes()->where('code', 'GENERAL')->count());
    }

    public function test_a_team_manager_who_does_not_manage_general_gets_the_project_error(): void
    {
        $this->as('ayesha')->postApi('/tasks', [])->assertCreated();
        $this->assertSame($this->emp('ayesha'), $this->general()->manager_id);

        $this->assertApiError($this->as('hamza')->postApi('/tasks', []), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.projectId', 'Choose a project you manage.');
    }

    public function test_a_soft_deleted_general_project_is_replaced(): void
    {
        $this->as('hamza')->postApi('/tasks', [])->assertCreated();
        $old = $this->general();
        Task::query()->withoutGlobalScopes()->where('project_id', $old->id)->delete();
        $old->delete();

        $id = $this->postApi('/tasks', [])->assertCreated()->json('id');
        $task = Task::query()->withoutGlobalScopes()->find($id);
        $this->assertNotSame($old->id, $task->project_id);
        $this->assertSame('GENERAL', Project::query()->withoutGlobalScopes()->find($task->project_id)->code);
    }

    public function test_assigning_without_a_reviewer_defaults_to_the_project_manager(): void
    {
        $this->as('hamza');
        $created = $this->postApi('/tasks', ['projectId' => $this->id('prj-web'), 'assigneeId' => $this->emp('ali'), 'assignNow' => true])->assertCreated();
        $created->assertJsonPath('state', 'ASSIGNED');
        $this->assertSame($this->emp('hamza'), Task::query()->withoutGlobalScopes()->find($created->json('id'))->reviewer_id);

        // Assigned later through the transition: same default.
        $draft = $this->postApi('/tasks', ['projectId' => $this->id('prj-web'), 'assigneeId' => $this->emp('fatima')])->assertCreated()->json('id');
        $this->postApi("/tasks/$draft/transitions", ['action' => 'assign'], $this->ifMatch(1))->assertOk()->assertJsonPath('state', 'ASSIGNED');
        $this->assertSame($this->emp('hamza'), Task::query()->withoutGlobalScopes()->find($draft)->reviewer_id);

        // The manager assigned to their own task is never their own reviewer.
        $own = $this->postApi('/tasks', ['projectId' => $this->id('prj-web'), 'assigneeId' => $this->emp('hamza'), 'assignNow' => true])->assertCreated()->json('id');
        $this->assertNull(Task::query()->withoutGlobalScopes()->find($own)->reviewer_id);
    }

    public function test_submitting_a_task_without_a_reviewer_is_rejected_clearly(): void
    {
        $this->as('hamza');
        $id = $this->postApi('/tasks', ['projectId' => $this->id('prj-web'), 'assigneeId' => $this->emp('hamza'), 'assignNow' => true])->assertCreated()->json('id');
        $this->postApi("/tasks/$id/transitions", ['action' => 'start'], $this->ifMatch(2))->assertOk();
        $draft = $this->postApi("/tasks/$id/submissions")->assertCreated()->json('id');
        $this->attachFile($draft, $this->media('hamza'));

        $r = $this->postApi("/submissions/$draft/submit", ['summary' => 'Finished deliverable attached'], $this->ifMatch(3));
        $this->assertApiError($r, 409, 'INVALID_TRANSITION')->assertJsonPath('message', 'This task has no reviewer yet. Ask the project manager to set one.');
        $this->assertSame('IN_PROGRESS', Task::query()->withoutGlobalScopes()->find($id)->state);
    }

    public function test_a_task_without_a_due_date_is_never_overdue_and_reports_still_work(): void
    {
        // An assigned task with no due date for Ali.
        $this->as('hamza');
        $id = $this->postApi('/tasks', ['projectId' => $this->id('prj-web'), 'title' => 'Someday', 'assigneeId' => $this->emp('ali'), 'baselinePoints' => '2', 'assignNow' => true])->assertCreated()->json('id');

        $this->as('ali');
        $dash = $this->getApi('/dashboard')->assertOk();
        $overdueBefore = $dash->json('myTasks.overdue');
        $this->assertNotContains($id, array_column($this->getApi('/tasks?overdue=1')->json('items'), 'id'));
        // Undated tasks sort after dated ones.
        $items = $this->getApi('/tasks?mine=1')->assertOk()->json('items');
        $this->assertSame($id, end($items)['id']);
        // Keyset paging walks across the undated tail too.
        $seen = [];
        $cursor = null;
        do {
            $page = $this->getApi('/tasks?mine=1&limit=3'.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk();
            $seen = array_merge($seen, array_column($page->json('items'), 'id'));
            $cursor = $page->json('nextCursor');
        } while ($cursor);
        $this->assertSame(array_column($items, 'id'), $seen);

        // Organization dashboard, reports and scores tolerate it.
        $this->as('ayesha')->getApi('/dashboard')->assertOk();
        $aging = $this->getApi('/reports/task-status-aging')->assertOk();
        $row = collect($aging->json('rows'))->firstWhere('task', 'Someday');
        $this->assertNotNull($row);
        $this->assertSame('No', $row['overdue']);
        $this->assertNull($row['due']);
        $this->getApi('/reports/workload')->assertOk();
        $this->getApi('/reports/project-progress')->assertOk();
        $this->getApi('/reports/score-components')->assertOk();

        Ctx::setOrganization(Demo::org());
        $score = app(ScoreCalculator::class)->compute($this->emp('ali'), now()->subDays(60)->toDateString(), now()->addDays(60)->toDateString());
        $this->assertNotContains($id, array_column(array_filter($score['evidence'], fn ($e) => ($e['sourceType'] ?? $e['type'] ?? null) === 'task'), 'sourceId'));
        $this->assertIsArray($score['components']);
        $this->assertIsInt($overdueBefore);
    }

    public function test_existing_validations_still_apply(): void
    {
        $this->as('hamza');
        $this->assertApiError($this->postApi('/tasks', ['assigneeId' => $this->emp('kamran')]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.assigneeId', 'Assignment to an inactive employee is rejected.');
        $this->assertApiError($this->postApi('/tasks', ['reviewerId' => $this->emp('kamran')]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reviewerId', 'The reviewer is not an active employee.');
        $this->assertApiError($this->postApi('/tasks', ['dependencyIds' => ['7b0e5a0e-0000-4000-8000-000000000000']]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.dependencyIds', 'Unknown predecessor task.');
        $this->assertApiError($this->postApi('/tasks', ['baselinePoints' => '1.234']), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['baselinePoints']]);
        $this->assertApiError($this->postApi('/tasks', ['dueAt' => 'next week']), 400, 'VALIDATION_ERROR')
            ->assertJsonStructure(['fieldErrors' => ['dueAt']]);
        // assignNow still needs someone to assign to.
        $this->assertApiError($this->postApi('/tasks', ['assignNow' => true]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.assigneeId', 'Choose an accountable assignee.');
        // Employees still cannot create tasks.
        $this->assertApiError($this->as('ali')->postApi('/tasks', []), 403, 'FORBIDDEN');
        $this->assertNull($this->general());
    }

    public function test_a_due_date_can_be_cleared_on_a_draft(): void
    {
        $this->as('hamza');
        $id = $this->postApi('/tasks', ['projectId' => $this->id('prj-web'), 'dueAt' => '2027-01-15T12:00:00Z'])->assertCreated()->json('id');
        $this->patchApi("/tasks/$id", ['dueAt' => null], $this->ifMatch(1))->assertOk()->assertJsonPath('dueAt', null)->assertJsonPath('baselineDueAt', null);
        $this->patchApi("/tasks/$id", ['dueAt' => '2027-02-01T12:00:00Z'], $this->ifMatch(2))->assertOk()->assertJsonPath('dueAt', '2027-02-01T12:00:00.000Z');
    }
}
