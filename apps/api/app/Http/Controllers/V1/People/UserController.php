<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\AccessControl;
use App\Domain\People\Directory;
use App\Domain\People\StatusChanges;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Portal accounts: roles, status, last sign-in, MFA — and immediate deactivation (section 4). */
class UserController extends Controller
{
    public function index(): JsonResponse
    {
        Authz::require('role.assign');
        $users = User::query()->get();
        $employees = Employee::withTrashed()->whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');
        $roles = Directory::rolesByUser($users->pluck('id')->all());

        $items = $users->map(function (User $user) use ($employees, $roles): array {
            /** @var Employee|null $employee */
            $employee = $employees->get($user->id);

            return Api::compact([
                'id' => $user->id,
                'email' => $user->email,
                'status' => $user->status,
                'lastLogin' => Api::ts($user->last_login),
                'mfaEnrolled' => (bool) $user->mfa_enrolled,
                'employeeId' => $employee?->id,
                'name' => Directory::userLabel($user, $employee),
                'roles' => $roles[$user->id] ?? [],
            ]);
        })->sort(fn (array $a, array $b) => strcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']))->values()->all();

        return response()->json(['items' => $items]);
    }

    /** Deactivation has suspension semantics: sessions, device keys and tracking stop immediately. */
    public function deactivate(Request $request, string $id): JsonResponse
    {
        Authz::require('user.deactivate');
        Api::input($request, ['reason' => 'nullable|string|max:1000']);

        DB::transaction(function () use ($request, $id): void {
            $user = User::query()->lockForUpdate()->find($id);
            if ($user === null) {
                Api::notFound('User not found.');
            }
            if ($user->id === Ctx::userId()) {
                Api::policyBlocked("You can't deactivate your own account.");
            }
            if (AccessControl::isLastActiveOwner($user->id)) {
                Api::policyBlocked('The organization must keep at least one active owner.');
            }
            StatusChanges::deactivateUser($user, Api::reason($request));
        });

        return response()->json(['ok' => true]);
    }
}
