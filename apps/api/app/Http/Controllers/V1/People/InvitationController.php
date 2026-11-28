<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\AccessControl;
use App\Domain\People\Invitations;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\Team;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Invitations (specification section 4): only to an approved organization and role; links are single
 * use and expire; only the owner may invite into privileged roles.
 */
class InvitationController extends Controller
{
    /** HR and administrators hold user.invite; the owner may always invite (privileged roles need them). */
    private function authorizeInviter(): void
    {
        if (! Authz::can('user.invite') && ! Authz::hasRole('OWNER')) {
            Api::forbidden();
        }
    }

    public function index(): JsonResponse
    {
        $this->authorizeInviter();
        Invitations::expireStale();

        return response()->json(['items' => Api::list(Invitation::query()->orderByDesc('created_at')->orderByDesc('id')->get())]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeInviter();
        $data = Api::input($request, [
            'email' => 'nullable|string|max:190',
            'role' => 'nullable|string',
            'teamId' => 'nullable|string',
            'validTo' => 'nullable|date_format:Y-m-d',
        ]);
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $role = (string) ($data['role'] ?? '');
        $teamId = (string) ($data['teamId'] ?? '');
        $validTo = $data['validTo'] ?? null;

        $token = '';
        $invitation = DB::transaction(function () use ($email, $role, $teamId, $validTo, &$token): Invitation {
            Invitations::expireStale();
            $errors = [];
            if ($email === '' || ! preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email)) {
                $errors['email'] = 'Enter a valid work email.';
            } elseif (User::query()->where('email', $email)->where('status', '!=', 'INVITED')->exists()) {
                $errors['email'] = 'This person already has an account.';
            } elseif (Invitation::query()->where('email', $email)->where('status', 'PENDING')->exists()) {
                $errors['email'] = 'A pending invitation already exists.';
            }
            if (! in_array($role, AccessControl::roleKeys(), true)) {
                $errors['role'] = 'Choose a role.';
            }
            $team = null;
            if ($teamId !== '' && ($team = Team::query()->find($teamId)) === null) {
                $errors['teamId'] = 'Choose a team.';
            }
            if ($validTo !== null && $validTo < now()->toDateString()) {
                $errors['validTo'] = 'The end date must not be in the past.';
            }
            if ($errors !== []) {
                Api::validation($errors);
            }
            if (AccessControl::isPrivileged($role) && ! Authz::hasRole('OWNER')) {
                Api::forbidden('Only the owner can invite privileged roles.');
            }

            [$invitation, $token] = Invitations::create($email, $role, $team, $role === 'AUDITOR' ? $validTo : null);
            Audit::log('invitation.create', 'Invitation', $invitation->id, ['after' => ['email' => $email, 'role' => $role, 'teamId' => $team?->id]]);

            return $invitation;
        });

        // The link is returned once, to the inviter, so it can be shared when e-mail is not available.
        return response()->json($invitation->refresh()->toApi() + ['inviteUrl' => Invitations::link($token)]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $this->authorizeInviter();
        $data = Api::input($request, ['reason' => 'nullable|string|max:1000']);

        $invitation = DB::transaction(function () use ($id, $data): Invitation {
            $invitation = Invitation::query()->lockForUpdate()->find($id);
            if ($invitation === null) {
                Api::notFound('Invitation not found.');
            }
            Invitations::revoke($invitation);
            $reason = trim((string) ($data['reason'] ?? ''));
            Audit::log('invitation.revoke', 'Invitation', $invitation->id, ['reason' => $reason !== '' ? $reason : null, 'before' => ['status' => 'PENDING'], 'after' => ['status' => 'REVOKED']]);

            return $invitation;
        });

        return response()->json($invitation->toApi());
    }
}
