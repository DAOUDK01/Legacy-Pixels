<?php

namespace App\Http\Controllers\V1\Payroll;

use App\Domain\Payroll\ApprovalService;
use App\Domain\Payroll\PayrollRuns;
use App\Domain\Payroll\RunPresenter;
use App\Http\Controllers\Controller;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Payroll periods and runs (specification sections 14 and 24). Every route requires payroll.read at
 * least; an administrator without that grant is refused (AC01). Reads of a run are audited.
 */
class PayrollRunController extends Controller
{
    public function __construct(private readonly PayrollRuns $runs, private readonly ApprovalService $approvals) {}

    /** GET /payroll/periods — newest first, each with its run revisions. */
    public function periods(): JsonResponse
    {
        Authz::require('payroll.read');
        $runs = PayrollRun::query()->orderByDesc('revision')->get()->groupBy('period_id');

        return response()->json(PayrollPeriod::query()->orderByDesc('start_date')->orderByDesc('id')->get()->map(
            fn (PayrollPeriod $period) => $period->toApi() + ['runs' => Api::list($runs[$period->id] ?? [])],
        )->all());
    }

    /** GET /payroll-runs?periodId= */
    public function index(Request $request): JsonResponse
    {
        Authz::require('payroll.read');
        $query = PayrollRun::query();
        $periodId = $request->query('periodId');
        if (is_string($periodId) && $periodId !== '') {
            Str::isUuid($periodId) ? $query->where('period_id', $periodId) : $query->whereRaw('1 = 0');
        }

        return response()->json(['items' => Api::list($query->orderByDesc('created_at')->orderByDesc('revision')->get())]);
    }

    /** POST /payroll-runs {periodId} — generate the draft for an open period. */
    public function store(Request $request): JsonResponse
    {
        Authz::require('payroll.prepare');
        $data = Api::input($request, ['periodId' => 'nullable|string']);

        return response()->json($this->runs->create($data['periodId'] ?? null)->toApi());
    }

    /** GET /payroll-runs/{id} */
    public function show(string $id): JsonResponse
    {
        $run = PayrollRuns::visible($id);
        Audit::log('payroll.run.read', 'PayrollRun', $run->id);

        return response()->json(RunPresenter::detail($run));
    }

    /** POST /payroll-runs/{id}/submit-review */
    public function submitReview(Request $request, string $id): JsonResponse
    {
        Api::input($request, []);

        return response()->json(RunPresenter::detail($this->runs->submitForReview($request, $id)));
    }

    /** POST /payroll-runs/{id}/owner-exception {employeeId, reason} */
    public function ownerException(Request $request, string $id): JsonResponse
    {
        Authz::require('payroll.approve');
        $data = Api::input($request, ['employeeId' => 'nullable|string', 'reason' => 'nullable|string|max:2000']);
        $run = $this->runs->recordOwnerException($request, $id, (string) ($data['employeeId'] ?? ''), trim((string) ($data['reason'] ?? '')));

        return response()->json(RunPresenter::detail($run));
    }

    /** POST /payroll-runs/{id}/approve — If-Match + {inputHash, reauthenticationProof, reason}. */
    public function approve(Request $request, string $id): JsonResponse
    {
        Authz::require('payroll.approve');
        $data = Api::input($request, [
            'inputHash' => 'nullable|string|max:80',
            'reauthenticationProof' => 'nullable|string|max:255',
            'reason' => 'nullable|string|max:2000',
        ]);

        return response()->json($this->approvals->approve(
            $request,
            $id,
            (string) ($data['inputHash'] ?? ''),
            trim((string) ($data['reauthenticationProof'] ?? '')),
            trim((string) ($data['reason'] ?? '')),
        ));
    }

    /** POST /payroll-runs/{id}/exports */
    public function export(Request $request, string $id): JsonResponse
    {
        Api::input($request, []);

        return response()->json($this->runs->export($id));
    }

    /** POST /payroll-runs/{id}/mark-paid {paymentReference, paidDate} */
    public function markPaid(Request $request, string $id): JsonResponse
    {
        if (! Authz::can('payroll.export') && ! Authz::can('payroll.approve')) {
            Api::forbidden('You cannot mark payroll paid.');
        }
        $data = Api::input($request, ['paymentReference' => 'nullable|string', 'paidDate' => 'nullable|string']);
        $run = $this->runs->markPaid($request, $id, trim((string) ($data['paymentReference'] ?? '')), (string) ($data['paidDate'] ?? ''));

        return response()->json(RunPresenter::detail($run));
    }

    /** POST /payroll-runs/{id}/reopen {reason} — owner reason, new revision. */
    public function reopen(Request $request, string $id): JsonResponse
    {
        Authz::require('payroll.reopen');
        $data = Api::input($request, ['reason' => 'nullable|string|max:2000']);

        return response()->json($this->runs->reopen($request, $id, trim((string) ($data['reason'] ?? '')))->toApi());
    }
}
