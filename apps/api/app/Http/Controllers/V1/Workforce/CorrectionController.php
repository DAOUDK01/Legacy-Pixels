<?php

namespace App\Http\Controllers\V1\Workforce;

use App\Domain\Workforce\Access;
use App\Domain\Workforce\Corrections;
use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrection;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Attendance corrections: employee proposes -> manager validates -> HR approves or rejects (section 8). */
class CorrectionController extends Controller
{
    public function __construct(private readonly Corrections $corrections) {}

    /** GET /attendance/corrections?scope=mine|team */
    public function index(Request $request): JsonResponse
    {
        $me = Ctx::employeeId();
        $query = AttendanceCorrection::query();
        if ($request->query('scope', 'mine') === 'mine') {
            if ($me === null) {
                return response()->json([]);
            }
            $query->where('employee_id', $me);
        } else {
            if (! Authz::can('attendance.recommend') && ! Authz::can('attendance.approve')) {
                Api::forbidden("You can't review corrections.");
            }
            Authz::scopeToEmployees($query, 'attendance.read');
            if ($me !== null) {
                $query->where('employee_id', '!=', $me);
            }
        }
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->get();
        $names = Access::names($rows->pluck('employee_id'));

        return response()->json($rows->map(fn (AttendanceCorrection $c) => $this->corrections->row($c, $names))->values()->all());
    }

    /** POST /attendance/corrections */
    public function store(Request $request): JsonResponse
    {
        Authz::require('attendance.correct');
        $me = Ctx::employeeId() ?? Api::forbidden('Only employees can propose corrections.');
        $data = Api::input($request, [
            'businessDate' => 'nullable|string',
            'proposedCheckIn' => 'nullable|string',
            'proposedCheckOut' => 'nullable|string',
            'reason' => 'nullable|string|max:2000',
        ]);

        return response()->json($this->corrections->row($this->corrections->propose($me, $data)));
    }

    /** POST /attendance/corrections/{id}/decision {decision: VALIDATE|APPROVE|REJECT, reason?} */
    public function decide(Request $request, string $id): JsonResponse
    {
        Authz::requireAny(['attendance.recommend', 'attendance.approve', 'attendance.correct']);
        $data = Api::input($request, [
            'decision' => 'nullable|string',
            'reason' => 'nullable|string|max:2000',
        ]);

        return response()->json($this->corrections->row($this->corrections->decide($id, (string) ($data['decision'] ?? ''), $data['reason'] ?? null)));
    }
}
