<?php

namespace App\Domain\Work;

use App\Models\AuditEvent;
use App\Models\MediaAsset;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ReviewDecision;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskDependency;
use App\Models\TaskEvent;
use App\Models\WorkLog;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;

/**
 * Builds the delivery DTOs the portal expects (apps/portal/src/lib/api/work.ts): TaskRow,
 * SubmissionView, TaskDetail and ProjectDetail. Lists are assembled with bulk queries.
 */
final class Presenter
{
    /* ------------------------------------------------------------------ projects */

    /**
     * @param  iterable<Project>  $projects
     * @return list<array<string,mixed>>
     */
    public static function projects(iterable $projects): array
    {
        $list = [];
        foreach ($projects as $project) {
            $list[] = $project;
        }
        if ($list === []) {
            return [];
        }
        $ids = array_map(static fn (Project $p) => $p->id, $list);

        $today = now()->toDateString();
        $members = array_fill_keys($ids, []);
        $rows = ProjectMember::query()->whereIn('project_id', $ids)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->orderBy('created_at')->get(['project_id', 'employee_id']);
        foreach ($rows as $row) {
            if (! in_array($row->employee_id, $members[$row->project_id], true)) {
                $members[$row->project_id][] = $row->employee_id;
            }
        }

        $counts = array_fill_keys($ids, ['total' => 0, 'completed' => 0]);
        $states = Task::query()->toBase()->whereIn('project_id', $ids)
            ->selectRaw('project_id, state, COUNT(*) AS n')->groupBy('project_id', 'state')->get();
        foreach ($states as $row) {
            $counts[$row->project_id]['total'] += (int) $row->n;
            if (in_array($row->state, WorkAccess::DONE, true)) {
                $counts[$row->project_id]['completed'] += (int) $row->n;
            }
        }

        return array_map(static fn (Project $p) => $p->toApiWith($members[$p->id], $counts[$p->id]), $list);
    }

    /** Project workspace: overview, tasks, activity, deliverables and what the caller may do. */
    public static function projectDetail(Project $project): array
    {
        $tasks = Authz::scopeToVisibleTasks(Task::query()->where('project_id', $project->id))->orderBy('due_at')->orderBy('id')->get();
        $rows = self::taskRows($tasks);
        $rowById = [];
        foreach ($rows as $row) {
            $rowById[$row['id']] = $row;
        }
        $taskIds = array_keys($rowById);

        $activity = [];
        if ($taskIds !== []) {
            $events = TaskEvent::query()->whereIn('task_id', $taskIds)->orderByDesc('occurred_at')->orderByDesc('resulting_version')->limit(60)->get();
            foreach ($events as $event) {
                $activity[] = array_filter([
                    'id' => $event->id,
                    'at' => Api::ts($event->occurred_at),
                    'actorId' => $event->actor_id,
                    'kind' => 'task',
                    'taskId' => $event->task_id,
                    'title' => ($rowById[$event->task_id]['title'] ?? '').': '.($event->from_state ? $event->from_state.' → ' : '').$event->to_state,
                    'reason' => $event->reason,
                ], static fn ($v) => $v !== null);
            }
        }
        $audits = AuditEvent::query()->where('target_type', 'Project')->where('target_id', $project->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(60)->get();
        foreach ($audits as $audit) {
            $title = preg_replace('/^project\./', 'Project ', $audit->action, 1);
            $activity[] = array_filter([
                'id' => $audit->id,
                'at' => Api::ts($audit->occurred_at),
                'actorLabel' => $audit->actor_label,
                'kind' => 'project',
                'title' => str_replace(['.', '_'], ' ', $title),
                'reason' => $audit->reason,
            ], static fn ($v) => $v !== null);
        }
        usort($activity, static fn (array $a, array $b) => strcmp($b['at'], $a['at']));
        $activity = array_slice($activity, 0, 60);

        $deliverables = [];
        if ($taskIds !== []) {
            $reviews = ReviewDecision::query()->where('decision', 'APPROVE')->whereIn('task_id', $taskIds)->orderByDesc('decided_at')->get();
            $views = [];
            foreach (self::submissions(Submission::query()->whereIn('id', $reviews->pluck('submission_id'))->get()) as $view) {
                $views[$view['id']] = $view;
            }
            foreach ($reviews as $review) {
                if (isset($views[$review->submission_id])) {
                    $deliverables[] = ['review' => $review->toApi(), 'submission' => $views[$review->submission_id], 'task' => $rowById[$review->task_id]];
                }
            }
        }

        $manage = WorkAccess::canManageProject($project);
        $state = $project->state;

        return [
            'project' => $project->toApi(),
            'tasks' => $rows,
            'activity' => $activity,
            'deliverables' => $deliverables,
            'permissions' => [
                'canManage' => $manage && ! in_array($state, ['ARCHIVED', 'CANCELLED'], true),
                'canCreateTask' => $manage && in_array($state, ['DRAFT', 'ACTIVE', 'ON_HOLD'], true),
                'transitions' => $manage ? ProjectService::transitionsFrom($state) : [],
            ],
        ];
    }

    /* ------------------------------------------------------------------ tasks */

    /**
     * Task rows with project code/name and the dependency flag.
     *
     * @param  iterable<Task>  $tasks
     * @return list<array<string,mixed>>
     */
    public static function taskRows(iterable $tasks): array
    {
        $list = [];
        foreach ($tasks as $task) {
            $list[] = $task;
        }
        if ($list === []) {
            return [];
        }
        [$deps, $blocked] = Dependencies::forTasks($list);
        $projectIds = array_values(array_unique(array_map(static fn (Task $t) => $t->project_id, $list)));
        $projects = Project::query()->whereIn('id', $projectIds)->get(['id', 'code', 'name'])->keyBy('id');

        $rows = [];
        foreach ($list as $task) {
            $project = $projects->get($task->project_id);
            $rows[] = $task->toApiWith($deps[$task->id]) + [
                'projectCode' => $project?->code ?? '',
                'projectName' => $project?->name ?? '',
                'dependencyBlocked' => $blocked[$task->id],
            ];
        }

        return $rows;
    }

    public static function taskRow(Task $task): array
    {
        return self::taskRows([$task])[0];
    }

    /** Full task workspace (brief, history, comments, submissions, reviews, work logs, audit). */
    public static function taskDetail(Task $task): array
    {
        $me = Ctx::employeeId();
        $project = WorkAccess::projectOf($task);
        $perms = WorkAccess::permissions($task, $project);

        // Draft submissions are visible to their author and to managers only.
        $submissions = Submission::query()->where('task_id', $task->id)->orderByDesc('sequence')->get()
            ->filter(fn (Submission $s) => $s->state !== 'DRAFT' || ($me !== null && $s->author_id === $me) || $perms['isManager'])
            ->values();

        $workLogs = WorkLog::query()->where('task_id', $task->id)
            ->when(! $perms['isManager'], fn ($q) => $me === null ? $q->whereRaw('1 = 0') : $q->where('employee_id', $me))
            ->orderByDesc('business_date')->orderByDesc('created_at')->get();

        $attachments = TaskAttachment::query()->where('task_id', $task->id)->whereNull('removed_at')->orderBy('created_at')->get();

        return [
            'task' => $task->toApi(),
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'state' => $project->state,
                'managerId' => $project->manager_id,
                'memberIds' => $project->memberIds(),
            ],
            'events' => Api::list(TaskEvent::query()->where('task_id', $task->id)->orderByDesc('occurred_at')->orderByDesc('resulting_version')->get()),
            'comments' => Api::list(TaskComment::query()->where('task_id', $task->id)->orderBy('created_at')->orderBy('id')->get()),
            'submissions' => self::submissions($submissions),
            'reviews' => Api::list(ReviewDecision::query()->where('task_id', $task->id)->orderByDesc('decided_at')->get()),
            'predecessors' => self::dependencyRefs($task->dependencyIds()),
            'successors' => self::dependencyRefs(TaskDependency::query()->where('predecessor_id', $task->id)->orderBy('created_at')->pluck('successor_id')->all()),
            'workLogs' => Api::list($workLogs),
            'audit' => Api::list(AuditEvent::query()->where('target_type', 'Task')->where('target_id', $task->id)
                ->orderByDesc('occurred_at')->orderByDesc('id')->limit(30)->get()),
            'attachments' => self::attachments($attachments),
            'permissions' => $perms,
        ];
    }

    /**
     * Dependency references. A linked task the caller may not open is reported with its state only:
     * the title is withheld so the dependency graph cannot be used to read other people's work.
     *
     * @param  list<string>  $ids
     * @return list<array{id:string,title:string,state:string,visible:bool}>
     */
    public static function dependencyRefs(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $tasks = Task::query()->whereIn('id', $ids)->get()->keyBy('id');
        $refs = [];
        foreach ($ids as $id) {
            $task = $tasks->get($id);
            if ($task === null) {
                continue;
            }
            $visible = Authz::canSeeTask($task);
            $refs[] = ['id' => $task->id, 'title' => $visible ? $task->title : 'Restricted task', 'state' => $task->state, 'visible' => $visible];
        }

        return $refs;
    }

    /* ------------------------------------------------------------------ submissions & attachments */

    /**
     * Submissions with their media, in the order given.
     *
     * @param  iterable<Submission>  $submissions
     * @return list<array<string,mixed>>
     */
    public static function submissions(iterable $submissions): array
    {
        $list = [];
        foreach ($submissions as $submission) {
            $list[] = $submission;
        }
        if ($list === []) {
            return [];
        }
        $ids = array_map(static fn (Submission $s) => $s->id, $list);
        $files = array_fill_keys($ids, []);
        $links = SubmissionFile::query()->whereIn('submission_id', $ids)->orderBy('display_order')->orderBy('created_at')->orderBy('id')->get(['submission_id', 'media_id']);
        foreach ($links as $link) {
            $files[$link->submission_id][] = $link->media_id;
        }
        $media = MediaAsset::query()->whereIn('id', $links->pluck('media_id')->unique()->values())->get()->keyBy('id');

        $views = [];
        foreach ($list as $submission) {
            $view = $submission->toApiWith($files[$submission->id]);
            $view['media'] = [];
            foreach ($files[$submission->id] as $mediaId) {
                if ($asset = $media->get($mediaId)) {
                    $view['media'][] = $asset->toApi();
                }
            }
            $views[] = $view;
        }

        return $views;
    }

    public static function submission(Submission $submission): array
    {
        return self::submissions([$submission])[0];
    }

    /**
     * @param  iterable<TaskAttachment>  $attachments
     * @return list<array<string,mixed>>
     */
    public static function attachments(iterable $attachments): array
    {
        $list = [];
        foreach ($attachments as $attachment) {
            $list[] = $attachment;
        }
        if ($list === []) {
            return [];
        }
        $media = MediaAsset::query()->whereIn('id', array_map(static fn (TaskAttachment $a) => $a->media_id, $list))->get()->keyBy('id');

        return array_map(static fn (TaskAttachment $a) => array_filter([
            'id' => $a->id,
            'taskId' => $a->task_id,
            'mediaId' => $a->media_id,
            'purpose' => $a->purpose,
            'addedBy' => $a->added_by,
            'createdAt' => Api::ts($a->created_at),
            'removedAt' => Api::ts($a->removed_at),
            'removedBy' => $a->removed_by,
            'media' => $media->get($a->media_id)?->toApi(),
        ], static fn ($v) => $v !== null), $list);
    }
}
