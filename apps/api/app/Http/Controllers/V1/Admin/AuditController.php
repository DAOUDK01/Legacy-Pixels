<?php

namespace App\Http\Controllers\V1\Admin;

use App\Domain\Admin\Lookup;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Audit search (specification section 16). Read-only: the trail is append-only and the before/after
 * payloads are returned exactly as stored, i.e. already redacted. Searching the audit log is itself a
 * sensitive read and is audited (one event per request).
 */
class AuditController extends Controller
{
    private const RESULTS = ['SUCCESS', 'DENIED', 'FAILED'];

    public function index(Request $request): JsonResponse
    {
        Authz::require('audit.read');
        $filters = $this->filters($request);
        $tz = Ctx::timezone();

        $query = AuditEvent::query();
        if ($filters['actor'] !== null) {
            $actor = $filters['actor'];
            $query->where(function (Builder $q) use ($actor): void {
                $q->whereRaw("LOWER(actor_label) LIKE ? ESCAPE '!'", [Lookup::contains($actor)])->orWhere('actor_id', $actor);
            });
        }
        if ($filters['action'] !== null) {
            $query->whereRaw("LOWER(action) LIKE ? ESCAPE '!'", [Lookup::prefix($filters['action'])]);
        }
        if ($filters['targetType'] !== null) {
            $query->where('target_type', $filters['targetType']);
        }
        if ($filters['result'] !== null) {
            $query->where('result', $filters['result']);
        }
        // The period is given in organization business dates; events are stored in UTC.
        if ($filters['from'] !== null) {
            $query->where('occurred_at', '>=', Tz::zonedToUtc($filters['from'], '00:00', $tz));
        }
        if ($filters['to'] !== null) {
            $query->where('occurred_at', '<', Tz::zonedToUtc(Tz::addDays($filters['to'], 1), '00:00', $tz));
        }
        if ($filters['q'] !== null) {
            $like = Lookup::contains($filters['q']);
            $query->where(function (Builder $q) use ($like): void {
                foreach (['action', 'target_id', 'reason', 'actor_label'] as $column) {
                    $q->orWhereRaw("LOWER($column) LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        $total = (clone $query)->count();
        $targetTypes = AuditEvent::query()->distinct()->orderBy('target_type')->pluck('target_type')->all();
        $response = Api::page($query, $request, 'occurred_at', 'desc', null, ['total' => $total, 'targetTypes' => $targetTypes]);

        // Logged after the page is built so a search never lists its own access record.
        Audit::log('audit.search', 'AuditLog', Ctx::orgId(), [
            'after' => ['filters' => array_filter($filters, static fn ($v) => $v !== null), 'matches' => $total],
        ]);

        return $response;
    }

    /** @return array{actor:?string,action:?string,targetType:?string,result:?string,from:?string,to:?string,q:?string} */
    private function filters(Request $request): array
    {
        $out = [];
        $errors = [];
        foreach (['actor', 'action', 'targetType', 'result', 'from', 'to', 'q'] as $key) {
            $value = $request->query($key);
            $value = is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
            if ($value !== null && mb_strlen($value) > 200) {
                $errors[$key] = 'Too long.';
            }
            $out[$key] = $value;
        }
        foreach (['from', 'to'] as $key) {
            if ($out[$key] !== null && ! (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $out[$key], $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                $errors[$key] = 'Use a date like 2026-01-31.';
            }
        }
        if ($out['result'] !== null && ! in_array($out['result'], self::RESULTS, true)) {
            $errors['result'] = 'Choose SUCCESS, DENIED or FAILED.';
        }
        if ($errors) {
            Api::validation($errors);
        }

        return $out;
    }
}
