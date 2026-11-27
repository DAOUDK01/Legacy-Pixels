<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\AssetRegister;
use App\Domain\People\Directory;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetCase;
use App\Models\Employee;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use App\Support\Versioning;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Asset register and custody (specification section 15, AC10). Employees see only assets in their
 * own custody; asset.manage is required for every mutation except the custodian's acknowledgement.
 */
class AssetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Authz::require('asset.read');
        $visible = AssetRegister::visibleCustodians();
        $q = trim((string) $request->query('q', ''));
        $type = (string) $request->query('type', '');
        $state = (string) $request->query('state', '');
        $employeeId = (string) $request->query('employeeId', '');

        $all = Asset::query()->when($visible !== 'all', fn ($b) => $b->whereIn('assigned_employee_id', $visible))->orderBy('asset_tag')->orderBy('id')->get();
        $items = $all
            ->filter(fn (Asset $a) => $type === '' || $a->type === $type)
            ->filter(fn (Asset $a) => $state === '' || $a->state === $state)
            ->filter(fn (Asset $a) => $employeeId === '' || $a->assigned_employee_id === $employeeId)
            ->filter(fn (Asset $a) => Api::searchMatches($q, $a->asset_tag, $a->model, $a->serial, $a->type))
            ->values();

        return response()->json([
            'items' => AssetRegister::rows($items),
            'types' => $all->pluck('type')->unique()->sort()->values()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Authz::require('asset.manage');
        $data = Api::input($request, [
            'assetTag' => 'nullable|string|max:60',
            'serial' => 'nullable|string|max:120',
            'type' => 'nullable|string|max:60',
            'model' => 'nullable|string|max:120',
            'condition' => 'nullable|string',
            'referenceDate' => 'nullable|date_format:Y-m-d',
        ]);
        $tag = trim((string) ($data['assetTag'] ?? ''));
        $serial = trim((string) ($data['serial'] ?? ''));
        $type = trim((string) ($data['type'] ?? ''));
        $model = trim((string) ($data['model'] ?? ''));
        $condition = (string) ($data['condition'] ?? 'NEW');

        $asset = DB::transaction(function () use ($data, $tag, $serial, $type, $model, $condition): Asset {
            $errors = [];
            if ($tag === '') {
                $errors['assetTag'] = 'Asset tag is required.';
            } elseif (Asset::query()->whereRaw('LOWER(asset_tag) = ?', [mb_strtolower($tag)])->exists()) {
                $errors['assetTag'] = 'This asset tag already exists.';
            }
            if ($serial === '') {
                $errors['serial'] = 'Serial is required.';
            }
            if ($type === '') {
                $errors['type'] = 'Type is required.';
            }
            if ($model === '') {
                $errors['model'] = 'Model is required.';
            }
            if (! in_array($condition, AssetRegister::CONDITIONS, true)) {
                $errors['condition'] = 'Choose a condition.';
            }
            if ($errors !== []) {
                Api::validation($errors);
            }
            $asset = Asset::query()->create([
                'asset_tag' => $tag,
                'serial' => $serial,
                'type' => $type,
                'model' => $model,
                'condition' => $condition,
                'state' => 'AVAILABLE',
                'reference_date' => $data['referenceDate'] ?? null,
            ]);
            Audit::log('asset.create', 'Asset', $asset->id, ['after' => ['assetTag' => $tag, 'type' => $type, 'model' => $model, 'condition' => $condition]]);

            return $asset;
        });

        return response()->json(AssetRegister::row($asset->refresh()));
    }

    /** Issue an AVAILABLE asset to an ACTIVE employee. One active custodian — also under a race. */
    public function assign(Request $request, string $id): JsonResponse
    {
        Authz::require('asset.manage');
        $data = Api::input($request, ['employeeId' => 'nullable|string', 'issueCondition' => 'nullable|string|max:250']);

        try {
            $row = DB::transaction(function () use ($request, $id, $data): array {
                $asset = AssetRegister::find($id, true);
                Versioning::check($request, $asset, false, AssetRegister::row($asset));
                $employee = ($data['employeeId'] ?? '') !== '' ? Employee::query()->find($data['employeeId']) : null;
                if ($employee === null) {
                    Api::validation(['employeeId' => 'Choose an employee.']);
                }
                if ($employee->employment_status !== 'ACTIVE') {
                    Api::validation(['employeeId' => 'Assets can only be issued to active employees.']);
                }
                $condition = trim((string) ($data['issueCondition'] ?? ''));
                if ($condition === '') {
                    Api::validation(['issueCondition' => 'Record the condition at issue.']);
                }
                if ($asset->state !== 'AVAILABLE') {
                    Api::invalidTransition('Asset is '.strtolower(str_replace('_', ' ', $asset->state)).', not available.');
                }
                if (AssetRegister::activeAssignment($asset->id) !== null) {
                    Api::invalidTransition('This asset already has an active custodian.');
                }

                // asset_assignments_one_active (partial unique index) is the last line of defence.
                AssetAssignment::query()->create([
                    'asset_id' => $asset->id,
                    'employee_id' => $employee->id,
                    'issued_at' => now(),
                    'issue_condition' => $condition,
                    'issued_by' => Ctx::employeeId(),
                ]);
                $asset->state = 'ASSIGNED';
                $asset->assigned_employee_id = $employee->id;
                Versioning::bump($asset);
                $asset->save();

                AssetRegister::event($asset, 'ASSIGNED', $condition, $employee->id);
                Notifier::employee($employee->id, 'ASSET_ACTION', "Asset issued: {$asset->asset_tag}", "{$asset->model} was assigned to you. Please acknowledge receipt.", '/assets');
                Audit::log('asset.assign', 'Asset', $asset->id, ['before' => ['state' => 'AVAILABLE'], 'after' => ['state' => 'ASSIGNED', 'employeeId' => $employee->id]]);

                return AssetRegister::row($asset);
            });
        } catch (UniqueConstraintViolationException) {
            Api::invalidTransition('This asset already has an active custodian.');
        }

        return response()->json($row);
    }

    public function returnRequest(Request $request, string $id): JsonResponse
    {
        Authz::require('asset.manage');
        $data = Api::input($request, ['reason' => 'nullable|string|max:500']);

        $row = DB::transaction(function () use ($request, $id, $data): array {
            $asset = AssetRegister::find($id, true);
            Versioning::check($request, $asset, false, AssetRegister::row($asset));
            if ($asset->state !== 'ASSIGNED') {
                Api::invalidTransition('Only assigned assets can have a return requested.');
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            $asset->state = 'RETURN_REQUESTED';
            Versioning::bump($asset);
            $asset->save();

            AssetRegister::event($asset, 'RETURN_REQUESTED', $reason !== '' ? $reason : null, $asset->assigned_employee_id);
            Notifier::employee($asset->assigned_employee_id, 'ASSET_ACTION', "Return requested: {$asset->asset_tag}", "Please return {$asset->model} to HR.", '/assets');
            Audit::log('asset.return_request', 'Asset', $asset->id, ['reason' => $reason !== '' ? $reason : null, 'before' => ['state' => 'ASSIGNED'], 'after' => ['state' => 'RETURN_REQUESTED']]);

            return AssetRegister::row($asset);
        });

        return response()->json($row);
    }

    /** Record the return: closes the assignment; the asset is RETURNED until it is made available again. */
    public function recordReturn(Request $request, string $id): JsonResponse
    {
        Authz::require('asset.manage');
        $data = Api::input($request, ['returnCondition' => 'nullable|string|max:250', 'condition' => 'nullable|string']);

        $row = DB::transaction(function () use ($request, $id, $data): array {
            $asset = AssetRegister::find($id, true);
            Versioning::check($request, $asset, false, AssetRegister::row($asset));
            if (! in_array($asset->state, ['ASSIGNED', 'RETURN_REQUESTED'], true)) {
                Api::invalidTransition("This asset isn't checked out.");
            }
            $returnCondition = trim((string) ($data['returnCondition'] ?? ''));
            if ($returnCondition === '') {
                Api::validation(['returnCondition' => 'Record the condition on return.']);
            }
            $condition = ($data['condition'] ?? '') !== '' ? (string) $data['condition'] : null;
            if ($condition !== null && ! in_array($condition, AssetRegister::CONDITIONS, true)) {
                Api::validation(['condition' => 'Choose a condition.']);
            }

            $from = $asset->state;
            $holderId = $asset->assigned_employee_id;
            $assignment = AssetRegister::activeAssignment($asset->id, true);
            if ($assignment !== null) {
                $assignment->forceFill(['returned_at' => now(), 'return_condition' => $returnCondition])->save();
            }
            $asset->state = 'RETURNED';
            $asset->assigned_employee_id = null;
            if ($condition !== null) {
                $asset->condition = $condition;
            }
            Versioning::bump($asset);
            $asset->save();

            AssetRegister::event($asset, 'RETURNED', $returnCondition, $holderId);
            Notifier::employee($holderId, 'ASSET_ACTION', "Return recorded: {$asset->asset_tag}", "{$asset->model} is no longer in your custody.", '/assets');
            Audit::log('asset.return', 'Asset', $asset->id, ['before' => ['state' => $from, 'employeeId' => $holderId], 'after' => ['state' => 'RETURNED', 'condition' => $asset->condition]]);

            return AssetRegister::row($asset);
        });

        return response()->json($row);
    }

    /** Only the current custodian can acknowledge receipt; repeating it changes nothing. */
    public function acknowledge(string $id): JsonResponse
    {
        $row = DB::transaction(function () use ($id): array {
            $asset = AssetRegister::find($id, true);
            $assignment = AssetRegister::activeAssignment($asset->id, true);
            if ($assignment === null || Ctx::employeeId() === null || $assignment->employee_id !== Ctx::employeeId()) {
                Api::forbidden('Only the current custodian can acknowledge receipt.');
            }
            if ($assignment->acknowledged_at === null) {
                $assignment->forceFill(['acknowledged_at' => now()])->save();
                AssetRegister::event($asset, 'ACKNOWLEDGED', null, $assignment->employee_id);
                Audit::log('asset.acknowledge', 'Asset', $asset->id);
            }

            return AssetRegister::row($asset);
        });

        return response()->json($row);
    }

    public function state(Request $request, string $id): JsonResponse
    {
        Authz::require('asset.manage');
        $data = Api::input($request, ['state' => 'nullable|string', 'reason' => 'nullable|string|max:500']);

        $row = DB::transaction(function () use ($request, $id, $data): array {
            $asset = AssetRegister::find($id, true);
            Versioning::check($request, $asset, false, AssetRegister::row($asset));
            $to = (string) ($data['state'] ?? '');
            $from = $asset->state;
            if (! in_array($to, AssetRegister::STATE_TRANSITIONS[$from] ?? [], true)) {
                Api::invalidTransition("Can't move an asset from ".strtolower($from).' to '.strtolower($to !== '' ? $to : 'nothing').'.');
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            if (in_array($to, ['RETIRED', 'MAINTENANCE'], true) && mb_strlen($reason) < 3) {
                Api::validation(['reason' => 'A reason is required.']);
            }
            $asset->state = $to;
            Versioning::bump($asset);
            $asset->save();

            AssetRegister::event($asset, 'STATE', strtolower($from).' → '.strtolower($to).' by '.Directory::actorName().($reason !== '' ? ": $reason" : ''));
            Audit::log('asset.state', 'Asset', $asset->id, ['reason' => $reason !== '' ? $reason : null, 'before' => ['state' => $from], 'after' => ['state' => $to]]);

            return AssetRegister::row($asset);
        });

        return response()->json($row);
    }

    /** Loss or damage opens a review case for HR. It never creates a payroll deduction. */
    public function damageCase(Request $request, string $id): JsonResponse
    {
        Authz::require('asset.manage');
        $data = Api::input($request, ['description' => 'nullable|string|max:2000']);

        $case = DB::transaction(function () use ($id, $data): AssetCase {
            $asset = AssetRegister::find($id, true);
            $description = trim((string) ($data['description'] ?? ''));
            if (mb_strlen($description) < 5) {
                Api::validation(['description' => 'Describe the loss or damage.']);
            }
            $case = AssetCase::query()->create([
                'asset_id' => $asset->id,
                'employee_id' => $asset->assigned_employee_id,
                'description' => $description,
                'status' => 'OPEN',
                'opened_by' => Ctx::employeeId() ?? Ctx::userId(),
                'opened_at' => now(),
            ]);
            $before = ['condition' => $asset->condition];
            $asset->condition = 'DAMAGED';
            Versioning::bump($asset);
            $asset->save();

            AssetRegister::event($asset, 'DAMAGE_CASE', 'Review case opened by '.Directory::actorName().": $description (no automatic payroll deduction)", $asset->assigned_employee_id);
            Notifier::employee($asset->assigned_employee_id, 'ASSET_ACTION', "Review case opened: {$asset->asset_tag}", 'HR opened a loss or damage review for an asset in your custody. Nothing is deducted from pay automatically.', '/assets');
            Audit::log('asset.damage_case', 'Asset', $asset->id, ['reason' => $description, 'before' => $before, 'after' => ['condition' => 'DAMAGED', 'caseId' => $case->id]]);

            return $case;
        });

        return response()->json(AssetRegister::caseDto($case->refresh()));
    }

    public function history(string $id): JsonResponse
    {
        $asset = AssetRegister::find($id);

        return response()->json([
            'asset' => AssetRegister::row($asset),
            'entries' => AssetRegister::history($asset),
            'cases' => AssetRegister::openCases($asset),
        ]);
    }
}
