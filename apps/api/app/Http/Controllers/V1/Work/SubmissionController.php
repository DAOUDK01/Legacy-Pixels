<?php

namespace App\Http\Controllers\V1\Work;

use App\Domain\Work\ReviewService;
use App\Domain\Work\SubmissionService;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Submissions and review decisions (specification sections 6, 7 and 24). Drafts belong to their
 * author; a submitted version is immutable; a decision names one exact version and is written
 * together with the output credit in a single transaction.
 */
class SubmissionController extends Controller
{
    /** Create or return the editable draft of the caller for the next version. */
    public function draft(string $taskId): JsonResponse
    {
        [$view, $created] = DB::transaction(fn () => SubmissionService::draft($taskId));

        return response()->json($view, $created ? 201 : 200);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, [
            'summary' => 'nullable|string|max:100000',
            'removeMediaIds' => 'nullable|array|max:500',
            'removeMediaIds.*' => 'string|max:64',
            'reuseMediaIds' => 'nullable|array|max:500',
            'reuseMediaIds.*' => 'string|max:64',
            'links' => 'nullable|array|max:'.\App\Domain\Work\SubmissionLinks::MAX,
            'links.*' => 'array',
            'links.*.url' => 'nullable|string|max:2048',
            'links.*.label' => 'nullable|string|max:200',
            'workLogIds' => 'nullable|array|max:500',
            'workLogIds.*' => 'string|max:64',
        ]);

        return response()->json(DB::transaction(fn () => SubmissionService::updateDraft($id, $data)));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['summary' => 'nullable|string|max:100000']);

        return response()->json(DB::transaction(fn () => SubmissionService::submit($id, $data['summary'] ?? null, Versioning::ifMatch($request))));
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, [
            'decision' => 'nullable|string|max:40',
            'taskVersion' => 'nullable|integer',
            'rubricVersion' => 'nullable|integer',
            'scores' => 'nullable|array',
            'rubricComments' => 'nullable|array',
            'checklist' => 'nullable|array',
            'feedback' => 'nullable|string|max:10000',
            'rejected' => 'nullable|boolean',
        ]);

        return response()->json(DB::transaction(fn () => ReviewService::decide($id, $data, Versioning::ifMatch($request))), 201);
    }

    /** Review queue for the caller (or, with scope=team, for the projects a manager runs). */
    public function queue(Request $request): JsonResponse
    {
        return response()->json(ReviewService::queue($request->query('scope') === 'team'));
    }
}
