<?php

namespace App\Http\Controllers\V1\Monitoring;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Screenshot;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Screenshot evidence (specification section 11). Employees always see their own captures. Anyone
 * else needs the separate monitoring.evidence.read capability for that employee AND an access
 * reason. Every read and every denial is audited; a capture under a restriction request is hidden
 * from everyone without monitoring.restrict.
 */
class EvidenceController extends Controller
{
    /** Evidence scope is independent of summary scope: "self" never reaches another employee. */
    public static function canSeeEvidence(string $employeeId): bool
    {
        return Authz::isSelf($employeeId)
            || (Authz::can('monitoring.evidence.read') && Authz::canSeeEmployee('monitoring.evidence.read', $employeeId));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $shot = $this->find($id);

        if (Authz::isSelf($shot->employee_id)) {
            Audit::log('monitoring.evidence.read', 'Screenshot', $shot->id, ['reason' => 'Own capture']);
        } else {
            // Denials are written outside any transaction so they survive the failed request.
            if (! self::canSeeEvidence($shot->employee_id)) {
                Audit::denied('monitoring.evidence.read', 'Screenshot', $shot->id, 'Missing the monitoring evidence capability');
                Api::forbidden('Viewing screenshots requires the monitoring evidence capability.');
            }
            $reason = trim((string) $request->query('reason', ''));
            if (mb_strlen($reason) < 5) {
                Audit::denied('monitoring.evidence.read', 'Screenshot', $shot->id, 'No access reason');
                Api::validation(['reason' => 'Give an access reason (at least 5 characters). It is recorded in the audit log.']);
            }
            if ($shot->restricted && ! Authz::can('monitoring.restrict')) {
                Audit::denied('monitoring.evidence.read', 'Screenshot', $shot->id, 'Capture is restricted pending a privacy review');
                Api::forbidden('This capture is restricted pending a privacy review.');
            }
            Audit::log('monitoring.evidence.read', 'Screenshot', $shot->id, ['reason' => mb_substr($reason, 0, 500)]);
        }

        return response()->json([
            'screenshot' => $shot->toApi(),
            'employeeName' => Employee::withTrashed()->whereKey($shot->employee_id)->value('display_name') ?? 'Unknown',
            'seed' => self::seed($shot->id),
        ]);
    }

    /** Request-to-restrict: access is restricted immediately while the owner reviews the request. */
    public function restrictRequest(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['reason' => 'nullable|string|max:2000']);

        $shot = DB::transaction(function () use ($id, $data): Screenshot {
            $shot = $this->find($id, true);
            if (! Authz::isSelf($shot->employee_id)) {
                Api::forbidden('Only the employee can request restriction of their own capture.');
            }
            $reason = trim((string) ($data['reason'] ?? ''));
            if (mb_strlen($reason) < 5) {
                Api::validation(['reason' => 'Tell the privacy reviewer why (at least 5 characters).']);
            }
            $shot->forceFill(['restricted' => true, 'restrict_request_reason' => $reason, 'restrict_requested_at' => now()])->save();

            $name = Employee::withTrashed()->whereKey($shot->employee_id)->value('display_name') ?? 'An employee';
            Notifier::role('OWNER', 'SECURITY', 'Screenshot restriction requested', "$name asked to restrict a capture. Access is restricted pending review.", '/tracking/team', true);
            Audit::log('monitoring.evidence.restrict_request', 'Screenshot', $shot->id, ['reason' => mb_substr($reason, 0, 500)]);

            return $shot;
        });

        return response()->json($shot->toApi());
    }

    private function find(string $id, bool $lock = false): Screenshot
    {
        $query = Screenshot::query()->when($lock, fn ($q) => $q->lockForUpdate());

        return (Str::isUuid($id) ? $query->find($id) : null) ?? Api::notFound('Screenshot not found.');
    }

    /** Deterministic seed (FNV-1a, 32 bit) for the portal's abstract placeholder render. */
    public static function seed(string $id): int
    {
        $hash = 2166136261;
        foreach (unpack('C*', $id) ?: [] as $byte) {
            $hash = (($hash ^ $byte) * 16777619) & 0xFFFFFFFF;
        }

        return $hash;
    }
}
