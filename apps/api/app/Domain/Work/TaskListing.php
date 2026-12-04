<?php

namespace App\Domain\Work;

use App\Models\Task;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Http\Request;

/**
 * Task list and board query (specification section 5): filters by project, assignee, reviewer,
 * status, priority, due date and text, limited to the tasks the caller may see, with keyset paging
 * ordered by (priority,) due date and id.
 */
final class TaskListing
{
    private const PRIORITY_RANK = "CASE priority WHEN 'URGENT' THEN 0 WHEN 'HIGH' THEN 1 WHEN 'MEDIUM' THEN 2 ELSE 3 END";

    /** @return array{items:list<array<string,mixed>>,nextCursor?:string,total:int} */
    public static function page(Request $request): array
    {
        Authz::require('task.read');
        $me = Ctx::employeeId();
        $query = Authz::scopeToVisibleTasks(Task::query());

        if ($request->query('mine') === '1') {
            $me === null ? $query->whereRaw('1 = 0') : $query->where('assignee_id', $me);
        }
        foreach (['projectId' => 'project_id', 'assigneeId' => 'assignee_id', 'reviewerId' => 'reviewer_id'] as $param => $column) {
            $value = $request->query($param);
            if ($value !== null && $value !== '') {
                WorkAccess::isUuid($value) ? $query->where($column, $value) : $query->whereRaw('1 = 0');
            }
        }
        $state = $request->query('state');
        if (is_string($state) && $state !== '') {
            $query->whereIn('state', array_values(array_filter(array_map('trim', explode(',', $state)))));
        } elseif ($request->query('includeClosed') !== '1') {
            $query->where('state', '!=', 'CANCELLED');
        }
        $priority = $request->query('priority');
        if (is_string($priority) && $priority !== '') {
            $query->where('priority', $priority);
        }
        // Due-date filters are business dates in the organization timezone.
        $tz = Ctx::timezone();
        $dueFrom = self::date($request->query('dueFrom'));
        if ($dueFrom !== null) {
            $query->where('due_at', '>=', Tz::zonedToUtc($dueFrom, '00:00', $tz));
        }
        $dueTo = self::date($request->query('dueTo'));
        if ($dueTo !== null) {
            $query->where('due_at', '<', Tz::zonedToUtc(Tz::addDays($dueTo, 1), '00:00', $tz));
        }
        if ($request->query('overdue') === '1') {
            $query->whereNotIn('state', [...WorkAccess::TERMINAL, ...WorkAccess::DONE, 'SUBMITTED'])->where('due_at', '<', now());
        }
        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $query->where(fn ($q) => $q->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("LOWER(COALESCE(brief, '')) LIKE ? ESCAPE '!'", [$like]));
        }

        $total = (clone $query)->count();
        $byPriority = $request->query('sort') === 'priority';
        $limit = max(1, min((int) ($request->query('limit', 100) ?: 100), 100));

        if ($cursor = $request->query('cursor')) {
            $decoded = json_decode(base64_decode((string) $cursor, true) ?: '', true);
            if (! is_array($decoded) || count($decoded) !== 3 || ! (is_string($decoded[1]) || $decoded[1] === null) || ! is_string($decoded[2]) || ($byPriority && ! is_int($decoded[0]))) {
                Api::fail(400, 'VALIDATION_ERROR', 'Invalid cursor.');
            }
            [$rank, $due, $id] = $decoded;
            // Undated tasks sort after every dated one (ordered by id among themselves).
            $afterDue = $due === null
                ? static fn ($q) => $q->whereNull('due_at')->where('id', '>', $id)
                : static fn ($q) => $q->whereNull('due_at')
                    ->orWhere('due_at', '>', $due)
                    ->orWhere(fn ($q2) => $q2->where('due_at', $due)->where('id', '>', $id));
            if ($byPriority) {
                $query->where(fn ($q) => $q->whereRaw(self::PRIORITY_RANK.' > ?', [$rank])
                    ->orWhere(fn ($q2) => $q2->whereRaw(self::PRIORITY_RANK.' = ?', [$rank])->where($afterDue)));
            } else {
                $query->where($afterDue);
            }
        }
        if ($byPriority) {
            $query->orderByRaw(self::PRIORITY_RANK);
        }
        $tasks = $query->orderByDue()->orderBy('id')->limit($limit + 1)->get();

        $next = null;
        if ($tasks->count() > $limit) {
            $tasks = $tasks->take($limit)->values();
            $last = $tasks->last();
            $next = base64_encode(json_encode([$byPriority ? self::rank($last->priority) : null, $last->getRawOriginal('due_at'), $last->id]));
        }

        return ['items' => Presenter::taskRows($tasks)] + ($next !== null ? ['nextCursor' => $next] : []) + ['total' => $total];
    }

    private static function rank(string $priority): int
    {
        return ['URGENT' => 0, 'HIGH' => 1, 'MEDIUM' => 2][$priority] ?? 3;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
