<?php

namespace Tests\Feature\Work;

use App\Models\ApprovalCredit;
use App\Models\AuditEvent;
use App\Models\MediaAsset;
use App\Models\Notification;
use App\Models\OutboxEvent;
use App\Models\Submission;
use App\Models\TaskBaselineRevision;
use App\Models\TaskEvent;
use Database\Seeders\Demo;
use Tests\TestCase;

/** Task lifecycle transitions (specification section 6). */
class TaskTransitionTest extends TestCase
{
    use WorkHelpers;

    private function transition(string $taskKey, array $body, ?int $version = null)
    {
        return $this->postApi('/tasks/'.$this->id($taskKey).'/transitions', $body, $version === null ? [] : $this->ifMatch($version));
    }

    public function test_draft_is_assigned_only_when_the_required_fields_are_complete(): void
    {
        $a11y = $this->id('tsk-a11y');
        $this->as('hamza');
        $incomplete = $this->transition('tsk-a11y', ['action' => 'assign'], 1);
        $this->assertApiError($incomplete, 400, 'VALIDATION_ERROR');
        $this->assertSame('Complete the required fields before assignment.', $incomplete->json('message'));
        // Only an accountable assignee is required; the reviewer is optional.
        $this->assertSame(['assigneeId'], array_keys($incomplete->json('fieldErrors')));

        $this->patchApi("/tasks/$a11y", ['assigneeId' => $this->emp('ali'), 'reviewerId' => $this->emp('zara')], $this->ifMatch(1))->assertOk()->assertJsonPath('version', 2);
        $assigned = $this->transition('tsk-a11y', ['action' => 'assign', 'creditDisposition' => 'NO_CREDIT'], 2)->assertOk();
        $assigned->assertJsonPath('state', 'ASSIGNED')->assertJsonPath('version', 3);

        $event = TaskEvent::query()->where('task_id', $a11y)->where('transition', 'assign')->firstOrFail();
        $this->assertSame(['DRAFT', 'ASSIGNED', 3, $this->emp('hamza')], [$event->from_state, $event->to_state, $event->resulting_version, $event->actor_id]);
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('ali'))->where('href', "/tasks/$a11y")->where('kind', 'ASSIGNMENT')->count());
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.transition.assign')->where('target_id', $a11y)->count());
        // Already assigned: the same action is no longer valid.
        $this->assertApiError($this->transition('tsk-a11y', ['action' => 'assign'], 3), 409, 'INVALID_TRANSITION');
    }

    public function test_only_the_assignee_starts_work_and_stale_versions_conflict(): void
    {
        $this->as('ali');
        $stale = $this->transition('tsk-hero', ['action' => 'start'], 1);
        $this->assertApiError($stale, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.version', 2)->assertJsonPath('latest.state', 'ASSIGNED');
        $this->assertApiError($this->transition('tsk-hero', ['action' => 'teleport'], 2), 400, 'VALIDATION_ERROR');

        // The reviewer can see the task but may not move it; the manager is not the assignee.
        $this->assertApiError($this->as('zara')->transition('tsk-hero', ['action' => 'start'], 2), 403, 'FORBIDDEN');
        $notMine = $this->as('hamza')->transition('tsk-hero', ['action' => 'start'], 2);
        $this->assertApiError($notMine, 409, 'INVALID_TRANSITION')->assertJsonPath('latest.state', 'ASSIGNED');
        $this->assertSame("This task can't start from assigned.", $notMine->json('message'));

        $started = $this->as('ali')->transition('tsk-hero', ['action' => 'start', 'creditDisposition' => 'NO_CREDIT'], 2)->assertOk();
        $started->assertJsonPath('state', 'IN_PROGRESS')->assertJsonPath('version', 3);
        $this->assertNotNull($started->json('actualStartAt'));
        $this->assertApiError($this->transition('tsk-hero', ['action' => 'start'], 3), 409, 'INVALID_TRANSITION');
        // An employee cannot close or cancel their own work.
        $this->assertApiError($this->transition('tsk-hero', ['action' => 'cancel', 'reason' => 'Do not want it'], 3), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->transition('tsk-logo', ['action' => 'complete'], 7), 409, 'INVALID_TRANSITION');
    }

    public function test_incomplete_predecessors_gate_the_start_until_a_manager_overrides(): void
    {
        $stationery = $this->id('tsk-stationery'); // depends on tsk-guidelines, which is still in progress
        $this->as('ali')->getApi("/tasks/$stationery")->assertJsonPath('permissions.dependencyBlocked', true);
        $gated = $this->transition('tsk-stationery', ['action' => 'start'], 2);
        $this->assertApiError($gated, 422, 'POLICY_BLOCKED');
        $this->assertSame('Blocked by 1 incomplete predecessor(s): Brand guidelines PDF. Ask your manager for an override.', $gated->json('message'));
        // The assignee cannot override the gate.
        $this->assertApiError($this->transition('tsk-stationery', ['action' => 'override_dependencies', 'reason' => 'I am ready'], 2), 409, 'INVALID_TRANSITION');

        $this->as('hamza')->getApi("/tasks/$stationery")->assertJsonPath('permissions.transitions', ['override_dependencies', 'block', 'cancel']);
        $this->assertApiError($this->transition('tsk-stationery', ['action' => 'override_dependencies'], 2), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'Record why work may start before predecessors are complete.');
        $this->transition('tsk-stationery', ['action' => 'override_dependencies', 'reason' => 'Business cards do not need the guidelines'], 2)->assertOk()
            ->assertJsonPath('state', 'ASSIGNED')->assertJsonPath('version', 3);
        $override = TaskEvent::query()->where('task_id', $stationery)->where('transition', 'dependency_override')->firstOrFail();
        $this->assertSame('Business cards do not need the guidelines', $override->reason);
        $this->assertSame($this->emp('hamza'), $override->actor_id);

        $this->as('ali')->getApi("/tasks/$stationery")->assertJsonPath('permissions.dependencyBlocked', false);
        $this->transition('tsk-stationery', ['action' => 'start'], 3)->assertOk()->assertJsonPath('state', 'IN_PROGRESS');

        // Without any override, a predecessor that gets accepted releases the gate as well (tsk-home waits on a completed task).
        $this->getApi('/tasks/'.$this->id('tsk-home'))->assertJsonPath('permissions.dependencyBlocked', false);
    }

    public function test_block_stores_the_resume_state_and_unblock_returns_there(): void
    {
        $hero = $this->id('tsk-hero');
        $this->as('ali');
        $this->assertApiError($this->transition('tsk-hero', ['action' => 'block'], 2), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'Describe the blocker.');
        $this->assertApiError($this->transition('tsk-hero', ['action' => 'block', 'reason' => 'No brand colours yet'], 2), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.responsibleParty', 'Name who is responsible for unblocking.');

        $blocked = $this->transition('tsk-hero', ['action' => 'block', 'reason' => 'No brand colours yet', 'responsibleParty' => 'Fatima (palette)'], 2)->assertOk();
        $blocked->assertJsonPath('state', 'BLOCKED')->assertJsonPath('resumeState', 'ASSIGNED')
            ->assertJsonPath('blocker', ['reason' => 'No brand colours yet', 'responsibleParty' => 'Fatima (palette)'])->assertJsonPath('version', 3);
        $this->assertSame('No brand colours yet (responsible: Fatima (palette))', TaskEvent::query()->where('task_id', $hero)->where('transition', 'block')->value('reason'));
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('hamza'))->where('title', 'Task blocked: Hero illustration')->count());
        $this->assertApiError($this->transition('tsk-hero', ['action' => 'start'], 3), 409, 'INVALID_TRANSITION');

        // The manager may unblock too; the task returns to where it was.
        $this->as('hamza')->transition('tsk-hero', ['action' => 'unblock', 'reason' => 'Palette approved'], 3)->assertOk()
            ->assertJsonPath('state', 'ASSIGNED')->assertJsonMissingPath('resumeState')->assertJsonMissingPath('blocker')->assertJsonPath('version', 4);

        // Seeded blocked task resumes In progress.
        $this->as('ali')->transition('tsk-mobile', ['action' => 'unblock'], 4)->assertOk()->assertJsonPath('state', 'IN_PROGRESS');
        $event = TaskEvent::query()->where('task_id', $this->id('tsk-mobile'))->where('transition', 'unblock')->firstOrFail();
        $this->assertSame(['BLOCKED', 'IN_PROGRESS'], [$event->from_state, $event->to_state]);
    }

    public function test_manager_closes_approved_work_unless_a_draft_with_files_is_open(): void
    {
        $logo = $this->id('tsk-logo');
        $draft = Submission::query()->create([
            'organization_id' => Demo::org(), 'task_id' => $logo, 'sequence' => 3, 'author_id' => $this->emp('ali'), 'summary' => '', 'state' => 'DRAFT', 'work_log_ids' => [],
        ]);
        $this->attachFile($draft->id, $this->media('ali'));

        $this->as('hamza');
        $this->assertApiError($this->transition('tsk-logo', ['action' => 'complete'], 7), 422, 'POLICY_BLOCKED');
        \App\Models\SubmissionFile::query()->where('submission_id', $draft->id)->delete();
        $this->transition('tsk-logo', ['action' => 'complete'], 7)->assertOk()->assertJsonPath('state', 'COMPLETED')->assertJsonPath('version', 8);
        $this->assertSame(1, $this->activeCredits($logo)); // closing does not touch the credit
        $this->getApi("/tasks/$logo")->assertJsonPath('permissions.transitions', ['reopen'])->assertJsonPath('permissions.canEdit', false);
        // Not approved yet: cannot be completed.
        $this->assertApiError($this->transition('tsk-home', ['action' => 'complete'], 4), 409, 'INVALID_TRANSITION');
    }

    public function test_cancel_needs_a_reason_records_the_credit_disposition_and_preserves_history(): void
    {
        $icons = $this->id('tsk-icons'); // REVISION_REQUESTED with an open draft (v2)
        MediaAsset::query()->whereKey($this->id('med-ico-2'))->update(['state' => 'RECEIVING']); // an upload is still in flight
        $eventsBefore = TaskEvent::query()->where('task_id', $icons)->count();

        $this->as('hamza');
        $this->assertApiError($this->transition('tsk-icons', ['action' => 'cancel', 'creditDisposition' => 'NO_CREDIT'], 5), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'Cancellation requires a reason.');
        $this->assertApiError($this->transition('tsk-icons', ['action' => 'cancel', 'reason' => 'Scope cut', 'creditDisposition' => 'FULL'], 5), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.creditDisposition', 'Choose a credit disposition.');

        $cancelled = $this->transition('tsk-icons', ['action' => 'cancel', 'reason' => 'Scope cut by client', 'creditDisposition' => 'NO_CREDIT'], 5)->assertOk();
        $cancelled->assertJsonPath('state', 'CANCELLED')->assertJsonPath('version', 6)->assertJsonMissingPath('creditDisposition');
        $task = $this->taskModel('tsk-icons');
        $this->assertSame('NO_CREDIT', $task->credit_disposition);

        // AC03: nothing is deleted — events, submissions, the review and the files are all still there.
        $this->assertSame($eventsBefore + 1, TaskEvent::query()->where('task_id', $icons)->count());
        $this->assertSame('Scope cut by client (credit: no credit)', TaskEvent::query()->where('task_id', $icons)->where('transition', 'cancel')->value('reason'));
        $this->assertSame(2, Submission::query()->where('task_id', $icons)->count());
        $this->assertSame(1, \App\Models\ReviewDecision::query()->where('task_id', $icons)->count());
        // Pending upload cleanup: the in-flight file is expired, not removed.
        $this->assertSame('EXPIRED', MediaAsset::query()->findOrFail($this->id('med-ico-2'))->state);
        $this->assertSame('AVAILABLE', MediaAsset::query()->findOrFail($this->id('med-ico-1'))->state);
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('fatima'))->where('title', 'Task cancelled: Icon set (48 icons)')->count());
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.transition.cancel')->where('target_id', $icons)->where('reason', 'Scope cut by client')->count());

        // ...and the author can no longer finalize the draft, nor can anyone move or edit the task.
        $this->getApi("/tasks/$icons")->assertJsonPath('permissions.transitions', [])->assertJsonPath('permissions.canEdit', false);
        $this->assertApiError($this->transition('tsk-icons', ['action' => 'reopen', 'reason' => 'Changed my mind'], 6), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->patchApi("/tasks/$icons", ['title' => 'Back again'], $this->ifMatch(6)), 409, 'INVALID_TRANSITION');
        $this->as('fatima');
        $this->assertApiError($this->postApi('/submissions/'.$this->id('sub-icons-2').'/submit', ['summary' => 'Trying to finalize after cancel'], $this->ifMatch(6)), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/tasks/$icons/submissions"), 403, 'FORBIDDEN');
        $this->assertSame('DRAFT', $this->submissionModel($this->id('sub-icons-2'))->state);
    }

    public function test_cancelling_accepted_work_applies_the_credit_disposition(): void
    {
        $this->as('hamza');
        // Partial credit decided by the manager: the existing credit is left alone.
        $cover = $this->id('tsk-logo');
        $this->transition('tsk-logo', ['action' => 'cancel', 'reason' => 'Rebrand abandoned', 'creditDisposition' => 'PARTIAL_BY_MANAGER'], 7)->assertOk()->assertJsonPath('state', 'CANCELLED');
        $this->assertSame(1, $this->activeCredits($cover));
        $this->assertSame('PARTIAL_BY_MANAGER', $this->taskModel('tsk-logo')->credit_disposition);

        // Remove from commitment: a baseline revision takes the points out of the plan.
        $guidelines = $this->id('tsk-guidelines');
        $removed = $this->transition('tsk-guidelines', ['action' => 'cancel', 'reason' => 'Rebrand abandoned', 'creditDisposition' => 'REMOVE_FROM_COMMITMENT'], 3)->assertOk();
        $removed->assertJsonPath('baselinePoints', '0.00')->assertJsonPath('baselineVersion', 2);
        $revision = TaskBaselineRevision::query()->where('task_id', $guidelines)->firstOrFail();
        $this->assertSame(['13.00', '0.00', 2, $this->emp('hamza')], [$revision->points_before, $revision->points_after, $revision->baseline_version, $revision->approver_id]);
        $this->assertSame('Rebrand abandoned (credit: remove from commitment)', TaskEvent::query()->where('task_id', $guidelines)->where('transition', 'cancel')->value('reason'));
    }

    public function test_reopen_reverses_the_credit_prospectively_and_requests_a_score_recompute(): void
    {
        $logo = $this->id('tsk-logo'); // APPROVED, 8.00 points credited to Ali
        $original = ApprovalCredit::query()->findOrFail($this->id('credit-tsk-logo'));
        $this->assertNull($original->reversed_at);

        $this->as('ali');
        $this->assertApiError($this->transition('tsk-logo', ['action' => 'reopen', 'reason' => 'I want another go'], 7), 409, 'INVALID_TRANSITION');
        $this->as('hamza');
        $this->assertApiError($this->transition('tsk-logo', ['action' => 'reopen'], 7), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'Reopening approved work requires a reason.');
        $this->assertSame(1, $this->activeCredits($logo));

        $reopened = $this->transition('tsk-logo', ['action' => 'reopen', 'reason' => 'Trademark conflict found'], 7)->assertOk();
        $reopened->assertJsonPath('state', 'REVISION_REQUESTED')->assertJsonPath('version', 8);

        // The original credit row is preserved (same points, submission and time) and only marked reversed...
        $after = ApprovalCredit::query()->findOrFail($original->id);
        $this->assertNotNull($after->reversed_at);
        $this->assertSame(['8.00', $original->submission_id, $this->emp('ali')], [$after->points, $after->submission_id, $after->credited_employee_id]);
        $this->assertTrue($after->credited_at->equalTo($original->credited_at));
        // ...and a new row carries the reversal.
        $reversal = ApprovalCredit::query()->where('reversal_of', $original->id)->firstOrFail();
        $this->assertSame(['-8.00', $this->emp('ali'), 1], [$reversal->points, $reversal->credited_employee_id, $reversal->baseline_version]);
        $this->assertSame(2, ApprovalCredit::query()->where('task_id', $logo)->count());
        $this->assertSame(0, $this->activeCredits($logo));
        // The original approval decision is untouched.
        $this->assertSame('APPROVE', \App\Models\ReviewDecision::query()->findOrFail($this->id('rev-logo-2'))->decision);

        $recompute = OutboxEvent::query()->where('type', 'score.recompute')->get()->pluck('payload.employeeId')->all();
        $this->assertContains($this->emp('ali'), $recompute);
        $event = TaskEvent::query()->where('task_id', $logo)->where('transition', 'reopen')->firstOrFail();
        $this->assertSame(['APPROVED', 'REVISION_REQUESTED', 'Trademark conflict found — score/payroll impact review triggered'], [$event->from_state, $event->to_state, $event->reason]);
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('ali'))->where('kind', 'REVISION')->where('title', 'Reopened: Primary logo refinement')->count());

        // The cycle can run again and ends with exactly one active credit.
        $this->as('ali');
        $draft = $this->postApi("/tasks/$logo/submissions")->assertCreated();
        $draft->assertJsonPath('sequence', 3);
        $this->attachFile($draft->json('id'), $this->media('ali'));
        $this->postApi('/submissions/'.$draft->json('id').'/submit', ['summary' => 'New mark without the conflicting shape'], $this->ifMatch(8))->assertOk();
        $task = $this->taskModel('tsk-logo');
        $this->as('zara')->postApi('/submissions/'.$draft->json('id').'/reviews', $this->approval($task), $this->ifMatch(9))->assertCreated()->assertJsonPath('taskState', 'APPROVED');
        $this->assertSame(1, $this->activeCredits($logo));
        $this->assertSame(3, ApprovalCredit::query()->where('task_id', $logo)->count());

        // Completed work can be reopened as well.
        $this->as('hamza')->transition('tsk-wire', ['action' => 'reopen', 'reason' => 'Mobile breakpoint missing'], 8)->assertOk()->assertJsonPath('state', 'REVISION_REQUESTED');
        $this->assertSame(0, $this->activeCredits($this->id('tsk-wire')));
    }
}
