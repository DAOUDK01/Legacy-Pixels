<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Operator switches kept in the organization settings (specification sections 12, 29):
 *
 *  - `agentKillSwitch`  — server kill switch: no new tracking sessions, collection stops at the next
 *                         lease refresh (read by the monitoring domain).
 *  - `driveUnavailable` — operator pause of media finalization during a Drive outage or quota problem;
 *                         uploads stay pending in the spool (read by the media domain).
 *
 * Every change needs a reason, is audited and notifies administrators and owners as a security notice.
 */
class OperationsController extends Controller
{
    private const SWITCHES = ['agentKillSwitch', 'driveUnavailable'];

    public function show(): JsonResponse
    {
        Authz::require('admin.settings');

        return response()->json($this->dto(Ctx::org()));
    }

    public function update(Request $request): JsonResponse
    {
        Authz::require('admin.settings');
        $data = Api::input($request, [
            'agentKillSwitch' => 'nullable|boolean',
            'driveUnavailable' => 'nullable|boolean',
            'reason' => 'nullable|string|max:1000',
        ]);
        $reason = Api::reason($request);
        $requested = [];
        foreach (self::SWITCHES as $switch) {
            if (isset($data[$switch])) {
                $requested[$switch] = filter_var($data[$switch], FILTER_VALIDATE_BOOL);
            }
        }
        if ($requested === []) {
            Api::validation(['agentKillSwitch' => 'Choose at least one switch to change.']);
        }

        $org = DB::transaction(function () use ($requested, $reason): Organization {
            $org = Organization::query()->whereKey(Ctx::orgId())->lockForUpdate()->firstOrFail();
            $before = [];
            $after = [];
            foreach ($requested as $switch => $value) {
                $current = (bool) $org->setting($switch, false);
                if ($current !== $value) {
                    $before[$switch] = $current;
                    $after[$switch] = $value;
                    $org->putSetting($switch, $value);
                }
            }
            if ($after !== []) {
                Audit::log('operations.update', 'Organization', $org->id, ['reason' => $reason, 'before' => $before, 'after' => $after]);
                $actor = Ctx::employee()?->display_name ?? Ctx::user()?->display_name ?? Ctx::user()?->email ?? 'An operator';
                foreach ($after as $switch => $value) {
                    [$title, $body, $href] = $this->notice($switch, $value, $actor, $reason);
                    foreach (['ADMIN', 'OWNER'] as $role) {
                        Notifier::role($role, 'SECURITY', $title, $body, $href, true);
                    }
                }
            }

            return $org;
        });
        Ctx::get()->org = $org;

        return response()->json($this->dto($org));
    }

    /** @return array{0:string,1:string,2:string} */
    private function notice(string $switch, bool $on, string $actor, string $reason): array
    {
        return match ([$switch, $on]) {
            ['agentKillSwitch', true] => ['Agent kill switch turned on', "$actor disabled new tracking sessions; collection stops at the next lease refresh. Reason: $reason", '/admin?tab=devices'],
            ['agentKillSwitch', false] => ['Agent kill switch turned off', "$actor re-enabled tracking sessions. Reason: $reason", '/admin?tab=devices'],
            ['driveUnavailable', true] => ['Media finalization paused', "$actor marked Drive as unavailable; uploads stay pending in the spool. Reason: $reason", '/admin?tab=storage'],
            default => ['Media finalization resumed', "$actor marked Drive as available again. Reason: $reason", '/admin?tab=storage'],
        };
    }

    private function dto(Organization $org): array
    {
        $out = [];
        foreach (self::SWITCHES as $switch) {
            $out[$switch] = (bool) $org->setting($switch, false);
        }
        $last = AuditEvent::query()->where('action', 'operations.update')->orderByDesc('occurred_at')->orderByDesc('id')->first();
        if ($last !== null) {
            $out['lastChange'] = array_filter([
                'at' => Api::ts($last->occurred_at),
                'by' => $last->actor_label,
                'reason' => $last->reason,
                'changes' => $last->change['after'] ?? null,
            ], static fn ($v) => $v !== null);
        }

        return $out;
    }
}
