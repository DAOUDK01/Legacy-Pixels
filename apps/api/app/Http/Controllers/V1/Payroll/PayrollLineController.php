<?php

namespace App\Http\Controllers\V1\Payroll;

use App\Domain\Payroll\ComponentService;
use App\Domain\Payroll\RunPresenter;
use App\Http\Controllers\Controller;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Employee payroll lines and their components: proposer, approver and evidence on every line. */
class PayrollLineController extends Controller
{
    public function __construct(private readonly ComponentService $components) {}

    /** GET /payroll-lines/{id} — audited read of one employee's pay. */
    public function show(string $id): JsonResponse
    {
        Authz::require('payroll.read');
        $line = (Str::isUuid($id) ? PayrollLine::query()->find($id) : null) ?? Api::notFound('Payroll line not found.');
        $run = PayrollRun::query()->findOrFail($line->run_id);
        Audit::log('payroll.line.read', 'PayrollLine', $line->id);

        return response()->json(RunPresenter::line($line, $run));
    }

    /** POST /payroll-lines/{id}/components — propose a bonus, overtime, deduction or adjustment. */
    public function addComponent(Request $request, string $id): JsonResponse
    {
        Authz::require('payroll.prepare');
        $data = Api::input($request, [
            'category' => 'nullable',
            'amount' => 'nullable',
            'description' => 'nullable',
            'evidence' => 'nullable',
            'otRateBasis' => 'nullable',
            'correctionOf' => 'nullable',
        ]);

        return response()->json($this->components->propose($request, $id, $data)->toApi());
    }

    /** POST /payroll-components/{id}/decision {decision, reason} */
    public function decide(Request $request, string $id): JsonResponse
    {
        if (! Authz::can('payroll.approve') && ! Authz::can('overtime.validate')) {
            Api::forbidden('You cannot approve this component.');
        }
        $data = Api::input($request, ['decision' => 'nullable', 'reason' => 'nullable']);
        $scalar = static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '';

        return response()->json($this->components->decide($request, $id, $scalar($data['decision'] ?? null), $scalar($data['reason'] ?? null))->toApi());
    }
}
