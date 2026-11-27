<?php

namespace Tests\Feature\Work;

use App\Models\ApprovalCredit;
use App\Models\MediaAsset;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use Database\Seeders\Demo;

/** Shared fixtures for the delivery tests. */
trait WorkHelpers
{
    /** A media asset as the upload broker would leave it (bytes are not part of the tests). */
    protected function media(string $uploader, string $state = 'AVAILABLE', string $name = 'deliverable.pdf', string $category = 'PROJECT_OUTPUT'): string
    {
        return MediaAsset::query()->create([
            'organization_id' => Demo::org(),
            'category' => $category,
            'name' => $name,
            'mime_type' => 'application/pdf',
            'size_bytes' => 2048,
            'state' => $state,
            'scan_result' => $state === 'AVAILABLE' ? 'CLEAN' : 'PENDING',
            'uploader_id' => $this->emp($uploader),
        ])->id;
    }

    /** Link a file to a draft, as POST /uploads does. */
    protected function attachFile(string $submissionId, string $mediaId): void
    {
        $order = (int) SubmissionFile::query()->withoutGlobalScopes()->where('submission_id', $submissionId)->max('display_order') + 1;
        SubmissionFile::query()->create([
            'organization_id' => Demo::org(),
            'submission_id' => $submissionId,
            'media_id' => $mediaId,
            'purpose' => 'OUTPUT',
            'display_order' => $order,
        ]);
    }

    protected function taskModel(string $key): Task
    {
        return Task::query()->withoutGlobalScopes()->findOrFail($this->id($key));
    }

    protected function submissionModel(string $id): Submission
    {
        return Submission::query()->withoutGlobalScopes()->findOrFail($id);
    }

    /** @return array<string,mixed> approval body with the normative rubric example (87.50) */
    protected function approval(Task $task, array $overrides = []): array
    {
        $checklist = [];
        foreach ($task->acceptance_checklist ?? [] as $item) {
            $checklist[$item['id']] = true;
        }

        return array_merge([
            'decision' => 'APPROVE',
            'taskVersion' => $task->version,
            'rubricVersion' => 1,
            'scores' => ['brief' => 90, 'technical' => 85, 'presentation' => 80, 'organization' => 100],
            'rubricComments' => [],
            'checklist' => $checklist,
            'feedback' => 'Acceptance checklist satisfied',
        ], $overrides);
    }

    protected function activeCredits(string $taskId): int
    {
        return ApprovalCredit::query()->withoutGlobalScopes()->where('task_id', $taskId)->whereNull('reversed_at')->whereNull('reversal_of')->count();
    }
}
