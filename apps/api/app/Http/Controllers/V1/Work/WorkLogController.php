<?php

namespace App\Http\Controllers\V1\Work;

use App\Domain\Work\WorkLogService;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Work logs (specification sections 12 and 21): the assignee logs time against a task; a manager with
 * worklog.review decides on the logs of the people they manage, never on their own.
 */
class WorkLogController extends Controller
{
    public function forTask(string $taskId): JsonResponse
    {
        return response()->json(['items' => WorkLogService::forTask($taskId)]);
    }

    public function store(Request $request, string $taskId): JsonResponse
    {
        $data = Api::input($request, [
            'businessDate' => 'nullable|string|max:10',
            'durationMinutes' => 'nullable|integer',
            'description' => 'nullable|string|max:2000',
            'source' => 'nullable|string|max:20',
            'startAt' => 'nullable|string|max:40',
            'endAt' => 'nullable|string|max:40',
        ]);
        $log = DB::transaction(fn () => WorkLogService::create($taskId, $data));

        return response()->json($log->toApi(), 201);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(WorkLogService::listing([
            'scope' => $request->query('scope'),
            'status' => $request->query('status'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ]));
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, [
            'decision' => 'nullable|string|max:20',
            'approvedMinutes' => 'nullable|integer',
            'reason' => 'nullable|string|max:255',
        ]);
        $log = DB::transaction(fn () => WorkLogService::decide($id, $data));

        return response()->json($log->toApi());
    }
}
