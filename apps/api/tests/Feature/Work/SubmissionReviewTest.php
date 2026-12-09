<?php

namespace Tests\Feature\Work;

use App\Models\ApprovalCredit;
use App\Models\AuditEvent;
use App\Models\MediaAsset;
use App\Models\Notification;
use App\Models\OutboxEvent;
use App\Models\ReviewDecision;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\TaskBaselineRevision;
use App\Models\TaskEvent;
use App\Models\WorkLog;
use Database\Seeders\Demo;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\TestCase;

/** Submissions, revision review and the approval transaction (sections 6, 7, 24; AC02, AC03). */
class SubmissionReviewTest extends TestCase
{
    use WorkHelpers;

    public function test_ac02_submit_revise_resubmit_approve_yields_two_immutable_versions_and_one_credit(): void
    {
        $task = $this->id('tsk-guidelines'); // Ali, IN_PROGRESS v3, reviewer Zara, 13.00 points

        // v1
        $this->as('ali');
        $d1 = $this->postApi("/tasks/$task/submissions")->assertCreated();
        $d1->assertJsonPath('sequence', 1)->assertJsonPath('state', 'DRAFT')->assertJsonPath('previousMedia', [])->assertJsonPath('media', []);
        $v1 = $d1->json('id');
        $this->postApi("/tasks/$task/submissions")->assertOk()->assertJsonPath('id', $v1); // the same draft is returned
        $fileA = $this->media('ali', 'AVAILABLE', 'guidelines.indd');
        $this->attachFile($v1, $fileA);
        $submitted = $this->postApi("/submissions/$v1/submit", ['summary' => 'First full draft of the guidelines'], $this->ifMatch(3))->assertOk();
        $submitted->assertJsonPath('submission.state', 'SUBMITTED')->assertJsonPath('submission.sequence', 1)->assertJsonPath('submission.media.0.id', $fileA)
            ->assertJsonPath('task.state', 'SUBMITTED')->assertJsonPath('task.version', 4);
        $this->assertNotNull($submitted->json('submission.frozenAt'));
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('zara'))->where('href', "/tasks/$task/review")->count());

        // revision requested
        $this->as('zara');
        $rev = $this->postApi("/submissions/$v1/reviews", ['decision' => 'REQUEST_REVISION', 'taskVersion' => 4, 'feedback' => 'Imagery chapter is missing.', 'checklist' => ['c1' => true], 'rejected' => true], $this->ifMatch(4))->assertCreated();
        $rev->assertJsonPath('taskState', 'REVISION_REQUESTED')->assertJsonPath('taskVersion', 5)->assertJsonMissingPath('quality');
        $this->assertSame(0, $this->activeCredits($task));
        $decision = ReviewDecision::query()->findOrFail($rev->json('reviewId'));
        $this->assertTrue($decision->rejected);
        $this->assertSame(['c1' => true, 'c2' => false, 'c3' => false], $decision->checklist);

        // v2 reuses the unchanged file by reference and adds one
        $this->as('ali');
        $d2 = $this->postApi("/tasks/$task/submissions")->assertCreated();
        $d2->assertJsonPath('sequence', 2)->assertJsonPath('previousMedia.0.id', $fileA);
        $v2 = $d2->json('id');
        $fileB = $this->media('ali', 'AVAILABLE', 'imagery.pdf');
        $this->attachFile($v2, $fileB);
        $this->patchApi("/submissions/$v2", ['reuseMediaIds' => [$fileA, $this->id('med-pal-1')], 'summary' => 'Added the imagery chapter'])->assertOk()
            ->assertJsonPath('mediaIds', [$fileB, $fileA]); // a file of another task is not reusable
        $this->postApi("/submissions/$v2/submit", [], $this->ifMatch(5))->assertOk()->assertJsonPath('task.version', 6)->assertJsonPath('submission.summary', 'Added the imagery chapter');
        $this->assertSame('SUPERSEDED', $this->submissionModel($v1)->state);

        // approve
        $model = $this->taskModel('tsk-guidelines');
        $this->as('zara');
        $ok = $this->postApi("/submissions/$v2/reviews", $this->approval($model), $this->ifMatch(6))->assertCreated();
        $ok->assertExactJson(['reviewId' => $ok->json('reviewId'), 'taskState' => 'APPROVED', 'taskVersion' => 7, 'quality' => '87.50']);

        // two immutable submissions
        $this->assertSame(['SUPERSEDED', 'SUBMITTED'], Submission::query()->where('task_id', $task)->orderBy('sequence')->pluck('state')->all());
        $this->as('ali');
        foreach ([$v1, $v2] as $id) {
            $this->assertApiError($this->patchApi("/submissions/$id", ['summary' => 'Rewrite', 'removeMediaIds' => [$fileA]]), 409, 'INVALID_TRANSITION');
            $this->assertApiError($this->postApi("/submissions/$id/submit", ['summary' => 'Submit it once more']), 409, 'INVALID_TRANSITION');
        }
        $this->assertSame('First full draft of the guidelines', $this->submissionModel($v1)->summary);
        $this->assertSame(1, SubmissionFile::query()->where('submission_id', $v1)->count());
        $this->assertSame(2, SubmissionFile::query()->where('submission_id', $v2)->count());

        // exactly one active credit, on the accepted version, for the baseline points
        $credits = ApprovalCredit::query()->where('task_id', $task)->get();
        $this->assertCount(1, $credits);
        $this->assertSame([$v2, $this->emp('ali'), '13.00', 1], [$credits[0]->submission_id, $credits[0]->credited_employee_id, $credits[0]->points, $credits[0]->baseline_version]);
        $review = ReviewDecision::query()->findOrFail($ok->json('reviewId'));
        $this->assertSame(['87.50', 1, $this->emp('zara')], [$review->weighted_quality, $review->rubric_version, $review->reviewer_id]);
        $this->assertSame('v2 approved (quality 87.50)', TaskEvent::query()->where('task_id', $task)->where('transition', 'approve')->value('reason'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'submission.review.approve')->where('target_id', $v2)->count());
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('ali'))->where('kind', 'REVIEW_APPROVED')->where('href', "/tasks/$task")->where('title', 'Brand guidelines PDF approved')->count());
        $this->assertContains($this->emp('ali'), OutboxEvent::query()->where('type', 'score.recompute')->get()->pluck('payload.employeeId')->all());

        // a repeated approval fails safely: stale version, then wrong state; still one decision and one credit
        $this->as('zara');
        $this->assertApiError($this->postApi("/submissions/$v2/reviews", $this->approval($model), $this->ifMatch(6)), 409, 'VERSION_CONFLICT')->assertJsonPath('latest.version', 7);
        $this->assertApiError($this->postApi("/submissions/$v2/reviews", $this->approval($this->taskModel('tsk-guidelines')), $this->ifMatch(7)), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/submissions/$v1/reviews", ['decision' => 'REQUEST_REVISION', 'feedback' => 'Once more please']), 409, 'INVALID_TRANSITION');
        $this->assertSame(1, ReviewDecision::query()->where('submission_id', $v2)->count());
        $this->assertSame(1, ApprovalCredit::query()->where('task_id', $task)->count());
        $this->assertSame('APPROVED', $this->taskModel('tsk-guidelines')->state);
    }

    public function test_ac02_idempotent_retry_replays_the_original_approval(): void
    {
        $home = $this->taskModel('tsk-home');
        $sub = $this->id('sub-home-1');
        $headers = $this->ifMatch(4) + ['Idempotency-Key' => 'approve-home-1'];
        $first = $this->as('zara')->postApi("/submissions/$sub/reviews", $this->approval($home), $headers)->assertCreated();
        $second = $this->postApi("/submissions/$sub/reviews", $this->approval($home), $headers)->assertCreated();
        $this->assertSame($first->json('reviewId'), $second->json('reviewId'));
        $this->assertSame(1, ApprovalCredit::query()->where('task_id', $home->id)->count());
        $this->assertSame(1, ReviewDecision::query()->where('submission_id', $sub)->count());
    }

    public function test_ac02_self_review_missing_media_and_stale_version_fail_without_side_effects(): void
    {
        $home = $this->taskModel('tsk-home');
        $sub = $this->id('sub-home-1');
        $untouched = function () use ($sub): void {
            $task = $this->taskModel('tsk-home');
            $this->assertSame(['SUBMITTED', 4], [$task->state, $task->version]);
            $this->assertSame(0, ReviewDecision::query()->where('submission_id', $sub)->count());
            $this->assertSame(0, ApprovalCredit::query()->where('task_id', $task->id)->count());
        };

        // Stale task version (header or body).
        $this->as('zara');
        $this->assertApiError($this->postApi("/submissions/$sub/reviews", $this->approval($home), $this->ifMatch(3)), 409, 'VERSION_CONFLICT')->assertJsonPath('latest.version', 4);
        $this->assertApiError($this->postApi("/submissions/$sub/reviews", $this->approval($home, ['taskVersion' => 2])), 409, 'VERSION_CONFLICT');
        $untouched();

        // Missing / non-AVAILABLE media blocks approval (but a revision can still be requested).
        foreach (['QUARANTINED', 'DELETED', 'TRANSFERRING'] as $state) {
            MediaAsset::query()->whereKey($this->id('med-home-2'))->update(['state' => $state]);
            $this->assertApiError($this->postApi("/submissions/$sub/reviews", $this->approval($home), $this->ifMatch(4)), 422, 'POLICY_BLOCKED');
            $untouched();
        }
        MediaAsset::query()->whereKey($this->id('med-home-2'))->update(['state' => 'AVAILABLE']);

        // Without the capability, or without being the assigned reviewer: forbidden.
        $this->assertApiError($this->as('ali')->postApi("/submissions/$sub/reviews", $this->approval($home)), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('hamza')->postApi("/submissions/$sub/reviews", $this->approval($home)), 403, 'FORBIDDEN');
        $untouched();

        // Self-review: the reviewer becomes the assignee; submission may stand but approval is blocked until reassignment.
        $this->as('hamza')->patchApi("/tasks/{$home->id}", ['assigneeId' => $this->emp('zara'), 'reason' => 'Ali is off sick'], $this->ifMatch(4))->assertOk();
        $this->as('zara')->getApi("/tasks/{$home->id}")->assertJsonPath('permissions.selfReviewBlocked', true)->assertJsonPath('permissions.canReview', false);
        $self = $this->postApi("/submissions/$sub/reviews", $this->approval($this->taskModel('tsk-home')));
        $this->assertApiError($self, 403, 'FORBIDDEN');
        $this->assertSame('You cannot review your own work. Ask the manager to reassign the review.', $self->json('message'));
        $this->assertSame(0, ReviewDecision::query()->where('submission_id', $sub)->count());
        $this->assertSame(0, ApprovalCredit::query()->where('task_id', $home->id)->count());
    }

    public function test_review_input_is_validated(): void
    {
        $home = $this->taskModel('tsk-home');
        $sub = $this->id('sub-home-1');
        $this->as('zara');
        $errors = fn (array $body) => $this->assertApiError($this->postApi("/submissions/$sub/reviews", $body), 400, 'VALIDATION_ERROR')->json('fieldErrors');

        $this->assertArrayHasKey('decision', $errors(['decision' => 'REJECT']));
        $this->assertSame(['feedback' => 'Give actionable feedback (at least 10 characters).'], $errors(['decision' => 'REQUEST_REVISION', 'feedback' => 'Redo']));
        $this->assertSame(['checklist' => 'All acceptance criteria must be met to approve.'], $errors($this->approval($home, ['checklist' => ['c1' => true, 'c2' => false]])));
        $this->assertSame(['rubric' => 'Score every rubric item with a whole number 0–100.'], $errors($this->approval($home, ['scores' => ['brief' => 90, 'technical' => 101, 'presentation' => 80]])));
        $this->assertSame(['rubric' => 'This task uses rubric v1.'], $errors($this->approval($home, ['rubricVersion' => 2])));
        $low = $errors($this->approval($home, ['scores' => ['brief' => 90, 'technical' => 55, 'presentation' => 80, 'organization' => 100]]));
        $this->assertSame(['rubric.technical' => 'A comment is required when technical correctness is below 60.'], $low);
        $this->assertSame(0, ReviewDecision::query()->where('submission_id', $sub)->count());

        // With the comment the low score is accepted: 90*.4 + 55*.3 + 80*.2 + 100*.1 = 78.50
        $ok = $this->postApi("/submissions/$sub/reviews", $this->approval($home, [
            'scores' => ['brief' => 90, 'technical' => 55, 'presentation' => 80, 'organization' => 100], 'rubricComments' => ['technical' => 'Export sizes are wrong.'], 'feedback' => '',
        ]))->assertCreated()->assertJsonPath('quality', '78.50');
        $review = ReviewDecision::query()->findOrFail($ok->json('reviewId'));
        $this->assertSame(['technical' => 'Export sizes are wrong.'], $review->rubric_comments);
        $this->assertSame('Approved.', $review->feedback);
    }

    public function test_ac03_a_second_decision_on_the_same_submission_gets_409_and_the_indexes_are_the_last_line_of_defence(): void
    {
        $home = $this->taskModel('tsk-home');
        $sub = $this->id('sub-home-1');
        $this->as('zara');
        // Two reviewers' requests carrying the same task version: exactly one valid transition.
        $this->postApi("/submissions/$sub/reviews", ['decision' => 'REQUEST_REVISION', 'feedback' => 'Hero CTA uses the old token.'], $this->ifMatch(4))->assertCreated();
        $this->assertApiError($this->postApi("/submissions/$sub/reviews", $this->approval($home), $this->ifMatch(4)), 409, 'VERSION_CONFLICT');
        $this->assertApiError($this->postApi("/submissions/$sub/reviews", $this->approval($home, ['taskVersion' => 5]), $this->ifMatch(5)), 409, 'INVALID_TRANSITION');
        $this->assertSame(1, ReviewDecision::query()->where('submission_id', $sub)->count());
        $this->assertSame(['REVISION_REQUESTED', 5], [$this->taskModel('tsk-home')->state, $this->taskModel('tsk-home')->version]);
        $this->assertSame(0, ApprovalCredit::query()->where('task_id', $home->id)->count());

        // A decision that slipped in concurrently (task not yet moved) is caught by the existence check...
        $palette = $this->taskModel('tsk-palette');
        $paletteSub = $this->id('sub-palette-1');
        ReviewDecision::query()->create([
            'organization_id' => Demo::org(), 'submission_id' => $paletteSub, 'task_id' => $palette->id, 'reviewer_id' => $this->emp('zara'),
            'decision' => 'REQUEST_REVISION', 'rubric_version' => 1, 'feedback' => 'Concurrent decision', 'decided_at' => now(),
        ]);
        $this->assertApiError($this->postApi("/submissions/$paletteSub/reviews", $this->approval($palette), $this->ifMatch(4)), 409, 'INVALID_TRANSITION');
        $this->assertSame(0, ApprovalCredit::query()->where('task_id', $palette->id)->count());
        // ...and the unique index refuses a second decision row outright.
        try {
            ReviewDecision::query()->create([
                'organization_id' => Demo::org(), 'submission_id' => $paletteSub, 'task_id' => $palette->id, 'reviewer_id' => $this->emp('zara'),
                'decision' => 'APPROVE', 'rubric_version' => 1, 'decided_at' => now(),
            ]);
            $this->fail('A second decision on the same submission was stored.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, ReviewDecision::query()->where('submission_id', $paletteSub)->count());
        }
    }

    public function test_ac03_duplicate_credit_is_refused_by_the_index_and_the_whole_approval_rolls_back(): void
    {
        $home = $this->taskModel('tsk-home');
        $sub = $this->id('sub-home-1');
        // An active credit for this task baseline already exists (as if a concurrent approval had just committed it).
        ApprovalCredit::query()->create([
            'organization_id' => Demo::org(), 'task_id' => $home->id, 'baseline_version' => 1, 'submission_id' => $sub,
            'credited_employee_id' => $this->emp('ali'), 'points' => '8.00', 'credited_at' => now(),
        ]);
        $events = TaskEvent::query()->where('task_id', $home->id)->count();

        $r = $this->as('zara')->postApi("/submissions/$sub/reviews", $this->approval($home), $this->ifMatch(4));
        $this->assertApiError($r, 409, 'INVALID_TRANSITION');
        // Nothing of the failed approval survives: no decision, no event, no state change, still one credit.
        $this->assertSame(0, ReviewDecision::query()->where('submission_id', $sub)->count());
        $this->assertSame($events, TaskEvent::query()->where('task_id', $home->id)->count());
        $this->assertSame(['SUBMITTED', 4], [$this->taskModel('tsk-home')->state, $this->taskModel('tsk-home')->version]);
        $this->assertSame(1, ApprovalCredit::query()->where('task_id', $home->id)->count());
    }

    public function test_ac03_reassignment_preserves_attribution_and_stops_the_previous_assignee_finalizing(): void
    {
        $icons = $this->id('tsk-icons'); // Fatima, REVISION_REQUESTED v5, v1 reviewed, draft v2 open
        $draft = $this->id('sub-icons-2');
        $uploading = $this->media('fatima', 'RECEIVING', 'sprite.svg');
        $this->attachFile($draft, $uploading);
        $logs = WorkLog::query()->where('task_id', $icons)->where('employee_id', $this->emp('fatima'))->count();
        $this->assertGreaterThan(0, $logs);

        $this->as('hamza');
        $this->assertApiError($this->patchApi("/tasks/$icons", ['assigneeId' => $this->emp('ali')], $this->ifMatch(5)), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.reason', 'Reassignment requires a reason.');
        $this->patchApi("/tasks/$icons", ['assigneeId' => $this->emp('ali'), 'reason' => 'Fatima moved to the web project'], $this->ifMatch(5))->assertOk()
            ->assertJsonPath('assigneeId', $this->emp('ali'))->assertJsonPath('state', 'REVISION_REQUESTED')->assertJsonPath('version', 6)->assertJsonPath('baselineVersion', 1);

        // History: event, audit, baseline revision with before/after assignee; prior submissions and time stay Fatima's.
        $this->assertSame('reassign', TaskEvent::query()->where('task_id', $icons)->where('resulting_version', 6)->value('transition'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'task.reassign')->where('target_id', $icons)->count());
        $rev = TaskBaselineRevision::query()->where('task_id', $icons)->firstOrFail();
        $this->assertSame([$this->emp('fatima'), $this->emp('ali'), 'Fatima moved to the web project', $this->emp('hamza')], [$rev->assignee_before, $rev->assignee_after, $rev->reason, $rev->approver_id]);
        $this->assertSame($this->emp('fatima'), $this->submissionModel($this->id('sub-icons-1'))->author_id);
        $this->assertSame($logs, WorkLog::query()->where('task_id', $icons)->where('employee_id', $this->emp('fatima'))->count());
        $this->assertSame(1, ReviewDecision::query()->where('task_id', $icons)->count());
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('ali'))->where('title', 'Task reassigned to you: Icon set (48 icons)')->count());
        $this->assertSame(1, Notification::query()->where('user_id', $this->usr('fatima'))->where('title', 'Task reassigned: Icon set (48 icons)')->count());

        // The open draft is frozen (kept, attributed to Fatima); its in-flight upload is expired.
        $frozen = $this->submissionModel($draft);
        $this->assertSame(['SUPERSEDED', $this->emp('fatima')], [$frozen->state, $frozen->author_id]);
        $this->assertNull($frozen->submitted_at);
        $this->assertSame('EXPIRED', MediaAsset::query()->findOrFail($uploading)->state);
        $this->assertSame('AVAILABLE', MediaAsset::query()->findOrFail($this->id('med-ico-2'))->state);

        // Fatima can no longer finalize or even open the task.
        $this->as('fatima');
        $this->assertApiError($this->postApi("/submissions/$draft/submit", ['summary' => 'Finishing my version anyway'], $this->ifMatch(6)), 404, 'NOT_FOUND');
        $this->assertApiError($this->patchApi("/submissions/$draft", ['summary' => 'Still mine']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->getApi("/tasks/$icons"), 404, 'NOT_FOUND');

        // Ali continues with a new version and may reuse the files that were already available.
        $next = $this->as('ali')->postApi("/tasks/$icons/submissions")->assertCreated();
        $next->assertJsonPath('sequence', 3)->assertJsonPath('authorId', $this->emp('ali'));
        $this->assertContains($this->id('med-ico-2'), array_column($next->json('previousMedia'), 'id'));
        $this->patchApi('/submissions/'.$next->json('id'), ['reuseMediaIds' => [$this->id('med-ico-2')], 'summary' => 'Consistent stroke weight, sprite and library added'])->assertOk();
        $this->postApi('/submissions/'.$next->json('id').'/submit', [], $this->ifMatch(6))->assertOk()->assertJsonPath('task.state', 'SUBMITTED');
        // Approval credits the author of the accepted version.
        $this->as('zara')->postApi('/submissions/'.$next->json('id').'/reviews', $this->approval($this->taskModel('tsk-icons')))->assertCreated();
        $this->assertSame($this->emp('ali'), ApprovalCredit::query()->where('task_id', $icons)->value('credited_employee_id'));
    }

    public function test_draft_rules_and_submit_validation(): void
    {
        $icons = $this->id('tsk-icons');
        $draft = $this->id('sub-icons-2');

        // Only the assignee prepares a submission, and only while in progress or awaiting revision.
        $this->assertApiError($this->as('zara')->postApi("/tasks/$icons/submissions"), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('hamza')->postApi("/tasks/$icons/submissions"), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('ali')->postApi('/tasks/'.$this->id('tsk-hero').'/submissions'), 403, 'FORBIDDEN');
        // Drafts belong to their author: nobody else can edit or submit them, not even the manager.
        $this->assertApiError($this->as('hamza')->patchApi("/submissions/$draft", ['summary' => 'Manager edit']), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi("/submissions/$draft/submit", ['summary' => 'Manager submits it']), 404, 'NOT_FOUND');

        $this->as('fatima');
        $existing = $this->postApi("/tasks/$icons/submissions")->assertOk();
        $existing->assertJsonPath('id', $draft)->assertJsonPath('sequence', 2)->assertJsonPath('media.0.id', $this->id('med-ico-2'));

        $log = WorkLog::query()->where('task_id', $icons)->where('employee_id', $this->emp('fatima'))->firstOrFail();
        $foreign = WorkLog::query()->where('employee_id', $this->emp('ali'))->firstOrFail();
        $this->patchApi("/submissions/$draft", ['summary' => 'Short', 'workLogIds' => [$log->id], 'reuseMediaIds' => [$this->id('med-ico-1')]])->assertOk()
            ->assertJsonPath('summary', 'Short')->assertJsonPath('workLogIds', [$log->id])->assertJsonPath('mediaIds', [$this->id('med-ico-2'), $this->id('med-ico-1')]);
        $this->assertApiError($this->patchApi("/submissions/$draft", ['workLogIds' => [$foreign->id]]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi("/submissions/$draft", ['state' => 'SUBMITTED']), 400, 'VALIDATION_ERROR');

        // Not ready: note too short and a file still being scanned.
        $scanning = $this->media('fatima', 'SCANNING', 'library.fig');
        $this->attachFile($draft, $scanning);
        $notReady = $this->postApi("/submissions/$draft/submit", [], $this->ifMatch(5));
        $this->assertApiError($notReady, 400, 'VALIDATION_ERROR');
        $this->assertSame("The submission isn't ready yet.", $notReady->json('message'));
        $this->assertSame([
            'summary' => 'Describe the delivered work (at least 10 characters).',
            'files' => '1 file(s) are not available yet. Wait for scanning and transfer to finish.',
        ], $notReady->json('fieldErrors'));

        $this->patchApi("/submissions/$draft", ['removeMediaIds' => [$scanning, $this->id('med-ico-1'), $this->id('med-ico-2')]])->assertOk()->assertJsonPath('mediaIds', []);
        $this->assertSame('SCANNING', MediaAsset::query()->findOrFail($scanning)->state); // only the link is removed
        $empty = $this->postApi("/submissions/$draft/submit", ['summary' => 'Consistent stroke weight everywhere'], $this->ifMatch(5));
        $this->assertApiError($empty, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.files', 'Attach at least one file or link.');

        // Links: only absolute http(s) addresses; the list is replaced as a whole.
        foreach (['javascript:alert(1)', 'data:text/html,x', 'figma.com/file/x', 'https://exa mple.com', 'ftp://files.example.com/a', 'https://localhost/x'] as $bad) {
            $this->assertApiError($this->patchApi("/submissions/$draft", ['links' => [['url' => $bad]]]), 400, 'VALIDATION_ERROR');
        }
        $linked = $this->patchApi("/submissions/$draft", ['links' => [
            ['url' => 'https://www.figma.com/file/abc/Icons', 'label' => 'Figma file'],
            ['url' => 'https://www.figma.com/file/abc/Icons'],
            ['url' => 'http://drive.example.com/folder?id=1'],
        ]])->assertOk();
        $this->assertCount(2, $linked->json('links'));
        $this->assertSame('Figma file', $linked->json('links.0.label'));
        $this->patchApi("/submissions/$draft", ['links' => []])->assertOk()->assertJsonPath('links', []);
        $this->patchApi("/submissions/$draft", ['links' => [['url' => 'https://www.figma.com/file/abc/Icons', 'label' => 'Figma file']]])->assertOk();

        $this->patchApi("/submissions/$draft", ['reuseMediaIds' => [$this->id('med-ico-1')]])->assertOk();
        $this->assertApiError($this->postApi("/submissions/$draft/submit", ['summary' => 'Consistent stroke weight everywhere'], $this->ifMatch(4)), 409, 'VERSION_CONFLICT');
        $this->assertSame('DRAFT', $this->submissionModel($draft)->state);
        $done = $this->postApi("/submissions/$draft/submit", ['summary' => 'Consistent stroke weight everywhere'], $this->ifMatch(5))->assertOk();
        $done->assertJsonPath('task.state', 'SUBMITTED')->assertJsonPath('task.version', 6)->assertJsonPath('submission.sequence', 2);
        $done->assertJsonPath('submission.links.0.url', 'https://www.figma.com/file/abc/Icons'); // frozen with the version
        $this->assertApiError($this->patchApi("/submissions/$draft", ['links' => []]), 409, 'INVALID_TRANSITION');
        $this->assertSame('SUPERSEDED', $this->submissionModel($this->id('sub-icons-1'))->state);
        $this->assertSame('Version 2', TaskEvent::query()->where('task_id', $icons)->where('transition', 'submit')->value('reason'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'submission.submit')->where('target_id', $draft)->count());
        $this->assertApiError($this->postApi("/tasks/$icons/submissions"), 403, 'FORBIDDEN'); // nothing to prepare while under review
    }

    public function test_review_queue_for_reviewer_and_manager(): void
    {
        $mine = $this->as('zara')->getApi('/reviews')->assertOk();
        $mine->assertJsonPath('canSeeTeam', false);
        $this->assertSame([$this->id('tsk-home'), $this->id('tsk-palette')], array_column(array_column($mine->json('items'), 'task'), 'id')); // oldest submission first
        $mine->assertJsonPath('items.0.submission.id', $this->id('sub-home-1'))->assertJsonPath('items.0.selfReview', false)->assertJsonPath('items.0.priorDecisions', 0)
            ->assertJsonPath('items.0.task.projectCode', 'WEB-2026');
        $this->assertCount(3, $mine->json('items.0.submission.media'));
        $this->assertCount(7, $mine->json('recent'));
        $mine->assertJsonStructure(['recent' => [['review' => ['id', 'decision', 'decidedAt'], 'taskTitle', 'sequence']]]);
        // scope=team is ignored for someone who manages nothing.
        $this->assertCount(2, $this->getApi('/reviews?scope=team')->json('items'));

        $manager = $this->as('hamza')->getApi('/reviews')->assertOk();
        $manager->assertJsonPath('items', [])->assertJsonPath('canSeeTeam', true)->assertJsonPath('recent', []);
        $this->assertCount(2, $this->getApi('/reviews?scope=team')->json('items'));

        $this->as('ali')->getApi('/reviews?scope=team')->assertOk()->assertJsonPath('items', [])->assertJsonPath('canSeeTeam', false);
        $this->as('nadia')->getApi('/reviews')->assertOk()->assertJsonPath('items', []);
    }
}
