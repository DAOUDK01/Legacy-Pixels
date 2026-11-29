<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\AccessControl;
use App\Domain\People\Directory;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Effective-dated role assignments with scope (specification section 3). Every change is audited;
 * only the owner grants or ends privileged roles; auditors get access for a defined period.
 */
class RoleAssignmentController extends Controller
{
    public function index(): JsonResponse
    {
        Authz::require('role.assign');
        $assignments = RoleAssignment::query()->get();
        $users = User::query()->whereIn('id', $assignments->pluck('user_id')->unique())->get()->keyBy('id');
        $employees = Employee::withTrashed()->whereIn('user_id', $users->keys())->get()->keyBy('user_id');
        $scopeIds = $assignments->pluck('scope_id')->filter()->unique();
        $teams = Team::withTrashed()->whereIn('id', $scopeIds)->pluck('name', 'id');
        $projects = Project::withTrashed()->whereIn('id', $scopeIds)->pluck('code', 'id');

        $items = $assignments->map(function (RoleAssignment $ra) use ($users, $employees, $teams, $projects): array {
            $user = $users->get($ra->user_id);
            $row = $ra->toApi();
            $row['userName'] = $user !== null ? Directory::userLabel($user, $employees->get($ra->user_id)) : $ra->user_id;
            if ($ra->scope_id !== null && ($scopeName = $teams[$ra->scope_id] ?? $projects[$ra->scope_id] ?? null) !== null) {
                $row['scopeName'] = $scopeName;
            }

            return $row;
        })->sort(fn (array $a, array $b) => strcasecmp($a['userName'], $b['userName']) ?: strcmp($a['role'], $b['role']) ?: strcmp($a['id'], $b['id']))->values()->all();

        return response()->json(['items' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        Authz::require('role.assign');
        $data = Api::input($request, [
            'userId' => 'nullable|string',
            'role' => 'nullable|string',
            'scopeType' => 'nullable|string',
            'scopeId' => 'nullable|string',
            'validFrom' => 'nullable|string',
            'validTo' => 'nullable|string',
            'reason' => 'nullable|string|max:1000',
        ]);
        $userId = (string) ($data['userId'] ?? '');
        $role = (string) ($data['role'] ?? '');
        $scopeType = (string) ($data['scopeType'] ?? 'organization');
        $scopeId = ($data['scopeId'] ?? '') !== '' ? (string) $data['scopeId'] : null;
        $validFrom = (string) ($data['validFrom'] ?? '');
        $validTo = ($data['validTo'] ?? '') !== '' ? (string) $data['validTo'] : null;
        $reason = trim((string) ($data['reason'] ?? ''));

        $isDate = static fn (string $v): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
        $errors = [];
        $user = $userId !== '' ? User::query()->find($userId) : null;
        if ($user === null) {
            $errors['userId'] = 'Choose a person.';
        } elseif ($user->status === 'OFFBOARDED') {
            $errors['userId'] = 'This account is offboarded.';
        }
        if (! in_array($role, AccessControl::roleKeys(), true)) {
            $errors['role'] = 'Choose a role.';
        }
        if (! in_array($scopeType, AccessControl::SCOPE_TYPES, true)) {
            $errors['scopeType'] = 'Choose a scope.';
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
        }
        if (in_array($scopeType, ['team', 'project'], true)) {
            $exists = $scopeId !== null && ($scopeType === 'team' ? Team::query()->whereKey($scopeId)->exists() : Project::query()->whereKey($scopeId)->exists());
            if (! $exists) {
                $errors['scopeId'] = 'Choose a scope.';
            }
        } else {
            $scopeId = null;
        }
        if ($role === 'AUDITOR' && $validTo === null) {
            $errors['validTo'] = 'Auditor access must have a defined end date.';
        }
        if (mb_strlen($reason) < 3) {
            $errors['reason'] = 'A reason is required.';
        }
        if ($errors !== []) {
            Api::validation($errors);
        }

        $privileged = AccessControl::isPrivileged($role);
        if ($privileged && ! Authz::hasRole('OWNER')) {
            Audit::denied('role.assign', 'User', $user->id, "Only the owner can assign privileged roles ($role)");
            Api::forbidden('Only the owner can assign privileged roles.');
        }
        if ($privileged && $user->id === Ctx::userId()) {
            Api::policyBlocked("You can't change your own privileged roles.");
        }

        $assignment = DB::transaction(function () use ($user, $role, $scopeType, $scopeId, $validFrom, $validTo, $reason, $privileged): RoleAssignment {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $today = now()->toDateString();
            $duplicate = RoleAssignment::query()->where('user_id', $user->id)->where('role', $role)
                ->when($scopeId === null, fn ($q) => $q->whereNull('scope_id'), fn ($q) => $q->where('scope_id', $scopeId))
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
                ->exists();
            if ($duplicate) {
                Api::validation(['role' => 'This person already has this role in this scope.']);
            }
            $assignment = RoleAssignment::query()->create([
                'user_id' => $user->id,
                'role' => $role,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
                'approved_by' => Ctx::userId(),
            ]);
            Audit::log('role.assign', 'RoleAssignment', $assignment->id, [
                'reason' => $reason,
                'after' => ['userId' => $user->id, 'role' => $role, 'scopeType' => $scopeType, 'scopeId' => $scopeId, 'validFrom' => $validFrom, 'validTo' => $validTo],
            ]);
            if ($privileged) {
                $name = Directory::userLabel($user, Employee::withTrashed()->where('user_id', $user->id)->first());
                Notifier::role('OWNER', 'SECURITY', 'Privileged role assigned', "$name was granted $role.", '/admin?tab=roles', true);
            }

            return $assignment;
        });

        return response()->json($assignment->refresh()->toApi());
    }

    public function end(Request $request, string $id): JsonResponse
    {
        Authz::require('role.assign');
        Api::input($request, ['reason' => 'nullable|string|max:1000']);

        $existing = RoleAssignment::query()->find($id);
        if ($existing === null) {
            Api::notFound('Role assignment not found.');
        }
        if (AccessControl::isPrivileged($existing->role) && ! Authz::hasRole('OWNER')) {
            Audit::denied('role.end', 'RoleAssignment', $existing->id, 'Only the owner can end privileged roles');
            Api::forbidden('Only the owner can end privileged roles.');
        }

        $assignment = DB::transaction(function () use ($request, $id): RoleAssignment {
            $assignment = RoleAssignment::query()->lockForUpdate()->findOrFail($id);
            $privileged = AccessControl::isPrivileged($assignment->role);
            if (AccessControl::endingLeavesNoOwner($assignment)) {
                Api::policyBlocked('The organization must keep at least one owner.');
            }
            if ($privileged && $assignment->user_id === Ctx::userId()) {
                Api::policyBlocked("You can't change your own privileged roles.");
            }
            if ($assignment->valid_to !== null && $assignment->valid_to->toDateString() < now()->toDateString()) {
                Api::invalidTransition('This role assignment has already ended.');
            }
            $reason = Api::reason($request);
            $before = ['validTo' => $assignment->valid_to?->toDateString()];
            AccessControl::endNow($assignment);
            Audit::log('role.end', 'RoleAssignment', $assignment->id, [
                'reason' => $reason,
                'before' => $before + ['userId' => $assignment->user_id, 'role' => $assignment->role],
                'after' => ['validTo' => $assignment->valid_to->toDateString()],
            ]);
            if ($privileged) {
                $user = User::query()->find($assignment->user_id);
                $name = $user !== null ? Directory::userLabel($user, Employee::withTrashed()->where('user_id', $user->id)->first()) : $assignment->user_id;
                Notifier::role('OWNER', 'SECURITY', 'Privileged role ended', "$name no longer holds {$assignment->role}.", '/admin?tab=roles', true);
            }

            return $assignment;
        });

        return response()->json($assignment->refresh()->toApi());
    }
}
