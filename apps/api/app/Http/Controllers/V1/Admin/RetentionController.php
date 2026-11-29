<?php

namespace App\Http\Controllers\V1\Admin;

use App\Domain\Admin\Lookup;
use App\Domain\Admin\Retention;
use App\Http\Controllers\Controller;
use App\Models\ActivityEvent;
use App\Models\Employee;
use App\Models\ExportJob;
use App\Models\MediaAsset;
use App\Models\RetentionHold;
use App\Models\Screenshot;
use App\Models\TrackingSession;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Retention overview and legal/policy holds (specification sections 11, 19, 29). A hold explicitly
 * prevents automated purge; placing and releasing one needs a reason and is audited.
 */
class RetentionController extends Controller
{
    private const MODELS = [
        'Screenshot' => Screenshot::class,
        'ActivityEvent' => ActivityEvent::class,
        'TrackingSession' => TrackingSession::class,
        'MediaAsset' => MediaAsset::class,
        'ExportJob' => ExportJob::class,
        'Employee' => Employee::class,
    ];

    public function show(): JsonResponse
    {
        Authz::require('admin.settings', 'Administration access required.');

        return response()->json(Retention::summary());
    }

    public function holds(Request $request): JsonResponse
    {
        Authz::require('admin.settings', 'Administration access required.');
        $holds = RetentionHold::query()
            ->when($request->query('active') === 'true', fn ($q) => $q->whereNull('released_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->get();

        return response()->json(['items' => $this->dtos($holds->all())]);
    }

    public function placeHold(Request $request): JsonResponse
    {
        Authz::require('admin.settings', 'Administration access required.');
        $data = Api::input($request, [
            'targetType' => ['required', 'string', Rule::in(Retention::HOLD_TARGETS)],
            'targetId' => 'nullable|uuid',
            'employeeId' => 'nullable|uuid',
            'reason' => 'nullable|string|max:2000',
        ], [
            'targetType.required' => 'Choose what to hold.',
            'targetType.in' => 'Choose what to hold.',
            'targetId.uuid' => 'Record not found.',
            'employeeId.uuid' => 'Choose an employee.',
        ]);
        $reason = Api::reason($request);
        $type = $data['targetType'];
        $targetId = $data['targetId'] ?? null;
        $employeeId = $data['employeeId'] ?? null;

        if ($type === 'Employee') {
            // An employee-wide hold is stored against the employee; either key may carry the id.
            $employeeId ??= $targetId;
            $targetId = null;
            if ($employeeId === null) {
                Api::validation(['employeeId' => 'Choose an employee.']);
            }
        }
        if ($type === 'MediaAsset' && $targetId === null) {
            Api::validation(['targetId' => 'Choose the media record to hold.']);
        }
        // Ids are resolved inside the organization, so a hold can never reference another tenant's record.
        if ($employeeId !== null && Employee::withTrashed()->whereKey($employeeId)->doesntExist()) {
            Api::validation(['employeeId' => 'Choose an employee.']);
        }
        if ($targetId !== null && self::MODELS[$type]::query()->whereKey($targetId)->doesntExist()) {
            Api::validation(['targetId' => 'Record not found.']);
        }

        $hold = DB::transaction(function () use ($type, $targetId, $employeeId, $reason): RetentionHold {
            $hold = RetentionHold::query()->create([
                'target_type' => $type,
                'target_id' => $targetId,
                'employee_id' => $employeeId,
                'reason' => $reason,
                'placed_by' => Ctx::userId(),
            ]);
            Audit::log('retention.hold.place', 'RetentionHold', $hold->id, [
                'reason' => $reason,
                'after' => array_filter(['targetType' => $type, 'targetId' => $targetId, 'employeeId' => $employeeId], static fn ($v) => $v !== null),
            ]);

            return $hold;
        });

        return response()->json($this->dtos([$hold])[0]);
    }

    public function releaseHold(Request $request, string $id): JsonResponse
    {
        Authz::require('admin.settings', 'Administration access required.');
        Api::input($request, ['reason' => 'nullable|string|max:2000']);

        $hold = DB::transaction(function () use ($request, $id): RetentionHold {
            $hold = (Lookup::uuid($id) ? RetentionHold::query()->lockForUpdate()->find($id) : null) ?? Api::notFound('Hold not found.');
            if ($hold->released_at !== null) {
                Api::invalidTransition('This hold has already been released.');
            }
            $reason = Api::reason($request);
            $hold->forceFill(['released_at' => now()])->save();
            Audit::log('retention.hold.release', 'RetentionHold', $hold->id, [
                'reason' => $reason,
                'before' => ['active' => true],
                'after' => ['active' => false, 'targetType' => $hold->target_type],
            ]);

            return $hold;
        });

        return response()->json($this->dtos([$hold])[0]);
    }

    /** @param list<RetentionHold> $holds */
    private function dtos(array $holds): array
    {
        $names = Lookup::employeeNames();
        $userIds = array_values(array_filter(array_map(static fn (RetentionHold $h) => $h->placed_by, $holds)));
        $users = User::query()->whereIn('id', $userIds)->get()->keyBy('id');
        $employeeByUser = Employee::withTrashed()->whereIn('user_id', $userIds)->pluck('display_name', 'user_id');

        return array_map(static function (RetentionHold $h) use ($names, $users, $employeeByUser): array {
            $user = $h->placed_by !== null ? $users->get($h->placed_by) : null;

            return array_filter([
                'id' => $h->id,
                'targetType' => $h->target_type,
                'targetId' => $h->target_id,
                'employeeId' => $h->employee_id,
                'employeeName' => $h->employee_id !== null ? ($names[$h->employee_id] ?? 'Unknown') : null,
                'reason' => $h->reason,
                'placedBy' => $h->placed_by,
                'placedByName' => $h->placed_by !== null ? ($employeeByUser[$h->placed_by] ?? $user?->display_name ?? $user?->email) : null,
                'active' => $h->released_at === null,
                'releasedAt' => Api::ts($h->released_at),
                'createdAt' => Api::ts($h->created_at),
            ], static fn ($v) => $v !== null);
        }, $holds);
    }
}
