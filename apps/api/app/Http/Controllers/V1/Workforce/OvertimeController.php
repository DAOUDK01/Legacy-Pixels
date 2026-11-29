<?php

namespace App\Http\Controllers\V1\Workforce;

use App\Domain\Workforce\Access;
use App\Domain\Workforce\Overtime;
use App\Http\Controllers\Controller;
use App\Models\OvertimeRequest;
use App\Models\Task;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Overtime requests (specification section 9): request -> manager recommendation -> payroll validation. */
class OvertimeController extends Controller
{
    public function __construct(private readonly Overtime $overtime) {}

    /** GET /overtime-requests?scope=mine|team */
    public function index(Request $request): JsonResponse
    {
        $me = Ctx::employeeId();
        $query = OvertimeRequest::query();
        if ($request->query('scope', 'mine') === 'mine') {
            if ($me === null) {
                return response()->json([]);
            }
            $query->where('employee_id', $me);
        } else {
            if (! Authz::can('overtime.read')) {
                Api::forbidden("You can't view team overtime.");
            }
            Authz::scopeToEmployees($query, 'overtime.read');
            if ($me !== null) {
                $query->where('employee_id', '!=', $me);
            }
        }
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->get();
        $names = Access::names($rows->pluck('employee_id'));
        $titles = Task::withTrashed()->whereIn('id', $rows->pluck('task_id')->filter()->unique()->values())->pluck('title', 'id')->all();

        return response()->json($rows->map(fn (OvertimeRequest $o) => $this->overtime->row($o, $names, $titles))->values()->all());
    }

    /** POST /overtime-requests */
    public function store(Request $request): JsonResponse
    {
        Authz::require('overtime.request');
        $me = Ctx::employeeId() ?? Api::forbidden('Only employees can request overtime.');
        $data = Api::input($request, [
            'date' => 'nullable|string',
            'taskId' => 'nullable|string',
            'requestedMinutes' => 'nullable',
            'reason' => 'nullable|string|max:2000',
        ]);

        return response()->json($this->overtime->row($this->overtime->create($me, $data)));
    }

    /** POST /overtime-requests/{id}/decision {action, approvedMinutes?, rateBasis?, multiplier?, reason?, approvalToWork?} */
    public function decide(Request $request, string $id): JsonResponse
    {
        Authz::requireAny(['overtime.request', 'overtime.recommend', 'overtime.validate']);
        $data = Api::input($request, [
            'action' => 'nullable|string',
            'approvedMinutes' => 'nullable',
            'rateBasis' => 'nullable|string',
            'multiplier' => 'nullable',
            'reason' => 'nullable|string|max:2000',
            'approvalToWork' => 'nullable|boolean',
        ]);

        return response()->json($this->overtime->row($this->overtime->decide($id, $data)));
    }
}
