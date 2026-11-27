<?php

namespace App\Http\Controllers\V1\Workforce;

use App\Domain\Workforce\Access;
use App\Domain\Workforce\Leave;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\TeamMembership;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Leave screens (specification section 9): balance, ledger, requests, team calendar and approval queue. */
class LeaveController extends Controller
{
    public function __construct(private readonly Leave $leave) {}

    /** GET /leave/balances?employeeId */
    public function balances(Request $request): JsonResponse
    {
        $employeeId = $this->employeeFor($request);

        return response()->json(['employeeId' => $employeeId, 'balances' => $this->leave->balances($employeeId)]);
    }

    /** GET /leave/ledger?employeeId&typeId */
    public function ledger(Request $request): JsonResponse
    {
        $employeeId = $this->employeeFor($request);
        $query = LeaveLedgerEntry::query()->where('employee_id', $employeeId);
        $typeId = $request->query('typeId');
        if (is_string($typeId) && $typeId !== '') {
            $query->where('type_id', $typeId);
        }
        $types = LeaveType::query()->pluck('name', 'id');
        $entries = $query->orderByDesc('effective_date')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (LeaveLedgerEntry $entry) => $entry->toApi() + ['typeName' => $types[$entry->type_id] ?? ''])->values()->all();

        return response()->json(['entries' => $entries]);
    }

    /** GET /leave-requests?scope=mine|approvals|team&from&to */
    public function index(Request $request): JsonResponse
    {
        $me = Ctx::employeeId();
        $scope = $request->query('scope', 'mine');
        $types = LeaveType::query()->pluck('name', 'id')->all();

        if ($scope === 'mine') {
            $rows = $me === null ? collect() : LeaveRequest::query()->where('employee_id', $me)->orderByDesc('created_at')->orderByDesc('id')->get();
            $names = Access::names($rows->pluck('employee_id'));

            return response()->json($rows->map(fn (LeaveRequest $l) => $this->leave->row($l, $names, $types))->values()->all());
        }

        if ($scope === 'approvals') {
            if (! Authz::can('leave.recommend') && ! Authz::can('leave.approve')) {
                Api::forbidden("You can't review leave requests.");
            }
            $query = LeaveRequest::query()->where('status', 'PENDING');
            if ($me !== null) {
                $query->where('employee_id', '!=', $me);
            }
            $rows = $query->orderByDesc('created_at')->orderByDesc('id')->get();
            $names = Access::names($rows->pluck('employee_id'));
            $out = [];
            foreach ($rows as $l) {
                $row = $this->leave->row($l, $names, $types);
                if ($row['canRecommend'] || $row['canDecide']) {
                    $out[] = $row;
                }
            }

            return response()->json($out);
        }

        // Team calendar: availability only for colleagues.
        $visible = Authz::visibleEmployees('leave.read');
        $query = LeaveRequest::query()->whereIn('status', ['APPROVED', 'PENDING']);
        if ($visible !== 'all') {
            $ids = array_fill_keys($visible, true);
            $teamId = Ctx::employee()?->team_id;
            if ($teamId !== null) {
                $today = now()->toDateString();
                $members = TeamMembership::query()->where('team_id', $teamId)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->pluck('employee_id')
                    ->merge(Employee::query()->where('team_id', $teamId)->pluck('id'));
                foreach ($members as $id) {
                    $ids[$id] = true;
                }
            }
            $query->whereIn('employee_id', array_keys($ids));
        }
        $from = $request->query('from');
        $to = $request->query('to');
        if (is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $query->whereDate('end_date', '>=', $from);
        }
        if (is_string($to) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $query->whereDate('start_date', '<=', $to);
        }
        $rows = $query->orderBy('start_date')->orderBy('id')->get();
        $names = Access::names($rows->pluck('employee_id'));
        $hr = $this->leave->isHr();

        return response()->json($rows->map(fn (LeaveRequest $l) => $hr || $l->employee_id === $me
            ? $this->leave->row($l, $names, $types)
            : $this->leave->availabilityRow($l, $names))->values()->all());
    }

    /** POST /leave-requests */
    public function store(Request $request): JsonResponse
    {
        Authz::require('leave.request');
        $me = Ctx::employeeId() ?? Api::forbidden('Only employees can request leave.');
        $data = Api::input($request, [
            'typeId' => 'nullable|string',
            'startDate' => 'nullable|string',
            'endDate' => 'nullable|string',
            'partialMinutes' => 'nullable',
            'note' => 'nullable|string|max:2000',
            'hasDocument' => 'nullable|boolean',
            'submit' => 'nullable|boolean',
        ]);

        return response()->json($this->leave->row($this->leave->create($me, $data)));
    }

    /** POST /leave-requests/{id}/decision {action, reason?} */
    public function decide(Request $request, string $id): JsonResponse
    {
        Authz::requireAny(['leave.request', 'leave.recommend', 'leave.approve']);
        $data = Api::input($request, [
            'action' => 'nullable|string',
            'reason' => 'nullable|string|max:2000',
        ]);

        return response()->json($this->leave->row($this->leave->decide($id, (string) ($data['action'] ?? ''), $data['reason'] ?? null)));
    }

    /** The employee a balance/ledger read is for: the caller, or someone visible under leave.read (404 otherwise). */
    private function employeeFor(Request $request): string
    {
        $me = Ctx::employeeId();
        $employeeId = $request->query('employeeId');
        $employeeId = is_string($employeeId) && $employeeId !== '' ? $employeeId : $me;
        if ($employeeId === null) {
            Api::notFound('No employee selected.');
        }
        if ($employeeId !== $me && (! Authz::canSeeEmployee('leave.read', $employeeId) || ! Employee::query()->whereKey($employeeId)->exists())) {
            Api::notFound('Employee not found.');
        }

        return $employeeId;
    }
}
