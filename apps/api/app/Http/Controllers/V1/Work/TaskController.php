<?php

namespace App\Http\Controllers\V1\Work;

use App\Domain\Work\Collaboration;
use App\Domain\Work\Presenter;
use App\Domain\Work\TaskListing;
use App\Domain\Work\TaskService;
use App\Domain\Work\TaskTransitions;
use App\Domain\Work\WorkAccess;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tasks (specification sections 5 and 6): list/board query, creation, workspace, edits, lifecycle
 * transitions, dependency links, comments and reference attachments. Every record is resolved through
 * WorkAccess, so a task the caller may not see is a 404.
 */
class TaskController extends Controller
{
    private const FIELDS = [
        'title' => 'nullable|string|max:255',
        'brief' => 'nullable|string|max:20000',
        'acceptanceChecklist' => 'nullable|array|max:100',
        'assigneeId' => 'nullable|string|max:64',
        'reviewerId' => 'nullable|string|max:64',
        'priority' => 'nullable|string|max:20',
        'baselinePoints' => 'nullable',
        'estimateMinutes' => 'nullable|integer|min:0|max:600000',
        'noEstimateReason' => 'nullable|string|max:255',
        'dueAt' => 'nullable|string|max:40',
    ];

    public function index(Request $request): JsonResponse
    {
        return Api::paged(TaskListing::page($request));
    }

    public function store(Request $request): JsonResponse
    {
        $data = Api::input($request, self::FIELDS + [
            'projectId' => 'nullable|string|max:64',
            'dependencyIds' => 'nullable|array|max:100',
            'dependencyIds.*' => 'string|max:64',
            'assignNow' => 'nullable|boolean',
        ]);

        return response()->json(DB::transaction(fn () => TaskService::create($data)), 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(Presenter::taskDetail(WorkAccess::task($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, self::FIELDS + [
            'reason' => 'nullable|string|max:2000',
            'baselineDueChange' => 'nullable|boolean',
        ]);
        $task = DB::transaction(fn () => TaskService::update($id, $data, Versioning::ifMatch($request)));

        return response()->json($task->toApi());
    }

    /** DELETE /tasks/{id} {reason?} — soft delete. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['reason' => 'nullable|string|max:2000']);
        $reason = trim((string) ($data['reason'] ?? ''));
        DB::transaction(fn () => TaskService::delete($id, $reason !== '' ? $reason : null, Versioning::ifMatch($request)));

        return response()->json(['ok' => true]);
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, [
            'action' => 'nullable|string|max:40',
            'reason' => 'nullable|string|max:2000',
            'responsibleParty' => 'nullable|string|max:200',
            'creditDisposition' => 'nullable|string|max:40',
        ]);
        $task = DB::transaction(fn () => TaskTransitions::apply($id, $data, Versioning::ifMatch($request)));

        return response()->json($task->toApi());
    }

    public function addDependency(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['predecessorId' => 'nullable|string|max:64']);
        $task = DB::transaction(fn () => TaskService::addDependency($id, $data['predecessorId'] ?? null, Versioning::ifMatch($request)));

        return response()->json($task->toApi());
    }

    public function removeDependency(Request $request, string $id, string $predecessorId): JsonResponse
    {
        $task = DB::transaction(fn () => TaskService::removeDependency($id, $predecessorId, Versioning::ifMatch($request)));

        return response()->json($task->toApi());
    }

    public function comment(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['body' => 'nullable|string|max:20000', 'anchor' => 'nullable|array:submissionId,mediaId']);
        $comment = DB::transaction(fn () => Collaboration::comment($id, $data));

        return response()->json($comment->toApi(), 201);
    }

    /** Beyond the portal mock: comment edits by their author, preserving the previous text. */
    public function editComment(Request $request, string $id, string $commentId): JsonResponse
    {
        $data = Api::input($request, ['body' => 'nullable|string|max:20000']);
        $comment = DB::transaction(fn () => Collaboration::editComment($id, $commentId, $data));

        return response()->json($comment->toApi());
    }

    /** Beyond the portal mock: attach an available reference file to the task. */
    public function attach(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['mediaId' => 'nullable|string|max:64', 'purpose' => 'nullable|string|max:20']);
        $attachment = DB::transaction(fn () => Collaboration::attach($id, $data));

        return response()->json(Presenter::attachments([$attachment])[0], 201);
    }

    /** Beyond the portal mock: remove an attachment as a tombstone (history is kept). */
    public function detach(string $id, string $attachmentId): JsonResponse
    {
        $attachment = DB::transaction(fn () => Collaboration::detach($id, $attachmentId));

        return response()->json(Presenter::attachments([$attachment])[0]);
    }
}
