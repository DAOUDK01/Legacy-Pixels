<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\AccessControl;
use App\Domain\People\Directory;
use App\Http\Controllers\Controller;
use App\Models\CapabilityGrant;
use App\Models\Employee;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Explicit additional capabilities (specification section 3): salary, private HR documents and
 * screenshots are never implied by an administrator or auditor role — the owner grants them
 * explicitly, effective-dated and audited. Emergency access is time-limited, reasoned and audited,
 * and every owner is notified. Authz merges active grants into the holder's permissions.
 */
class CapabilityGrantController extends Controller
{
    private function ownerOnly(): void
    {
        if (! Authz::hasRole('OWNER')) {
            Api::forbidden('Only the owner can manage capability grants.');
        }
    }

    public function index(): JsonResponse
    {
        $this->ownerOnly();
        $grants = CapabilityGrant::query()->orderByDesc('created_at')->orderByDesc('id')->get();

        return response()->json([
            'items' => $this->dtos($grants),
            'permissions' => AccessControl::grantablePermissions(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ownerOnly();
        $data = Api::input($request, [
            'userId' => 'nullable|string',
            'permission' => 'nullable|string',
            'validFrom' => 'nullable|string',
            'validTo' => 'nullable|string',
            'reason' => 'nullable|string|max:250',
            'emergency' => 'nullable|boolean',
        ]);
        $userId = (string) ($data['userId'] ?? '');
        $permission = (string) ($data['permission'] ?? '');
        $validFrom = (string) ($data['validFrom'] ?? '');
        $validTo = ($data['validTo'] ?? '') !== '' ? (string) $data['validTo'] : null;
        $reason = trim((string) ($data['reason'] ?? ''));
        $emergency = (bool) ($data['emergency'] ?? false);
        $today = now()->toDateString();

        $isDate = static fn (string $v): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
        $errors = [];
        $user = $userId !== '' ? User::query()->find($userId) : null;
        if ($user === null) {
            $errors['userId'] = 'Choose a person.';
        } elseif ($user->status !== 'ACTIVE') {
            $errors['userId'] = 'Capabilities can only be granted to active accounts.';
        }
        if (! in_array($permission, AccessControl::grantablePermissions(), true)) {
            $errors['permission'] = 'Choose a known capability.';
        }
        if ($validFrom === '') {
            $errors['validFrom'] = 'Start date is required.';
        } elseif (! $isDate($validFrom)) {
            $errors['validFrom'] = 'Enter a valid date.';
        }
        if ($validTo !== null && ! $isDate($validTo)) {
            $errors['validTo'] = 'Enter a valid date.';
        } elseif ($validTo !== null && $validFrom !== '' && $validTo < $validFrom) {
            $errors['validTo'] = 'End date must be after the start date.';
        } elseif ($validTo !== null && $validTo < $today) {
            $errors['validTo'] = 'The end date must not be in the past.';
        }
        if ($emergency && ! isset($errors['validTo'])) {
            $limit = now()->addDays(AccessControl::EMERGENCY_MAX_DAYS)->toDateString();
            if ($validTo === null) {
                $errors['validTo'] = 'Emergency access must have an end date.';
            } elseif ($validTo > $limit) {
                $errors['validTo'] = 'Emergency access is limited to '.AccessControl::EMERGENCY_MAX_DAYS.' days.';
            }
        }
        if (mb_strlen($reason) < 3) {
            $errors['reason'] = 'A reason is required.';
        }
        if ($errors !== []) {
            Api::validation($errors);
        }

        $grant = DB::transaction(function () use ($user, $permission, $validFrom, $validTo, $reason, $emergency, $today): CapabilityGrant {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $duplicate = CapabilityGrant::query()->where('user_id', $user->id)->where('permission', $permission)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))->exists();
            if ($duplicate) {
                Api::validation(['permission' => 'This person already has this capability.']);
            }
            $grant = CapabilityGrant::query()->create([
                'user_id' => $user->id,
                'permission' => $permission,
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
                'reason' => $reason,
                'emergency' => $emergency,
                'approved_by' => Ctx::userId(),
            ]);
            Audit::log($emergency ? 'capability.grant.emergency' : 'capability.grant', 'CapabilityGrant', $grant->id, [
                'reason' => $reason,
                'after' => ['userId' => $user->id, 'permission' => $permission, 'validFrom' => $validFrom, 'validTo' => $validTo, 'emergency' => $emergency],
            ]);
            if ($emergency) {
                $name = Directory::userLabel($user, Employee::withTrashed()->where('user_id', $user->id)->first());
                Notifier::role('OWNER', 'SECURITY', 'Emergency access granted', "$name was granted $permission until $validTo. The reason is recorded in the audit log.", '/admin?tab=roles', true);
            }

            return $grant;
        });

        return response()->json($this->dtos(collect([$grant->refresh()]))[0]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $this->ownerOnly();
        Api::input($request, ['reason' => 'nullable|string|max:1000']);

        $grant = DB::transaction(function () use ($request, $id): CapabilityGrant {
            $grant = CapabilityGrant::query()->lockForUpdate()->find($id);
            if ($grant === null) {
                Api::notFound('Capability grant not found.');
            }
            if ($grant->revoked_at !== null) {
                Api::invalidTransition('This capability grant is already revoked.');
            }
            $reason = Api::reason($request);
            $grant->forceFill(['revoked_at' => now()])->save();
            Audit::log('capability.revoke', 'CapabilityGrant', $grant->id, [
                'reason' => $reason,
                'before' => ['userId' => $grant->user_id, 'permission' => $grant->permission, 'revoked' => false],
                'after' => ['revoked' => true],
            ]);

            return $grant;
        });

        return response()->json($this->dtos(collect([$grant->refresh()]))[0]);
    }

    /**
     * @param  Collection<int,CapabilityGrant>  $grants
     * @return list<array<string,mixed>>
     */
    private function dtos(Collection $grants): array
    {
        $users = User::query()->whereIn('id', $grants->pluck('user_id')->unique())->get()->keyBy('id');
        $employees = Employee::withTrashed()->whereIn('user_id', $users->keys())->get()->keyBy('user_id');
        $today = now()->toDateString();

        return $grants->map(function (CapabilityGrant $grant) use ($users, $employees, $today): array {
            $row = $grant->toApi();
            $row['emergency'] = (bool) $grant->emergency;
            $user = $users->get($grant->user_id);
            $row['userName'] = $user !== null ? Directory::userLabel($user, $employees->get($grant->user_id)) : $grant->user_id;
            $from = $grant->valid_from->toDateString();
            $to = $grant->valid_to?->toDateString();
            $row['status'] = match (true) {
                $grant->revoked_at !== null => 'REVOKED',
                $to !== null && $to < $today => 'EXPIRED',
                $from > $today => 'SCHEDULED',
                default => 'ACTIVE',
            };

            return $row;
        })->values()->all();
    }
}
