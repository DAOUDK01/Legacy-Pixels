<?php

namespace App\Support;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Request/response helpers shared by every controller.
 *
 * Conventions (specification section 23): JSON is camelCase, timestamps are RFC 3339 UTC,
 * dates are YYYY-MM-DD, identifiers are UUID strings and money is a decimal string.
 */
final class Api
{
    /* ----------------------------------------------------------------- errors */

    /** @return never */
    public static function fail(int $status, string $code, string $message, array $extra = []): never
    {
        throw new ApiException(
            $status,
            $code,
            $message,
            $extra['fieldErrors'] ?? null,
            $extra['latest'] ?? null,
            $extra['retryable'] ?? null,
            $extra['headers'] ?? [],
        );
    }

    /** 400 VALIDATION_ERROR with per-field messages. @return never */
    public static function validation(array $fieldErrors, string $message = 'Some fields need attention.'): never
    {
        self::fail(400, 'VALIDATION_ERROR', $message, ['fieldErrors' => $fieldErrors]);
    }

    public static function forbidden(string $message = 'You do not have permission to perform this action.'): never
    {
        self::fail(403, 'FORBIDDEN', $message);
    }

    /** Invisible and absent scoped resources are indistinguishable (404 for both). */
    public static function notFound(string $message = 'Not found.'): never
    {
        self::fail(404, 'NOT_FOUND', $message);
    }

    public static function invalidTransition(string $message): never
    {
        self::fail(409, 'INVALID_TRANSITION', $message);
    }

    public static function policyBlocked(string $message): never
    {
        self::fail(422, 'POLICY_BLOCKED', $message);
    }

    public static function unavailable(string $message): never
    {
        self::fail(503, 'DEPENDENCY_UNAVAILABLE', $message, ['retryable' => true]);
    }

    /* ----------------------------------------------------------------- input */

    /**
     * Validate a JSON body against Laravel rules AND reject unknown properties
     * (prevents mass assignment, section 23). Keys are the camelCase names the client sends.
     *
     * @param  array<string,mixed>  $rules  e.g. ['title' => 'required|string|max:200', 'dueAt' => 'nullable|date']
     * @param  array<string,string>  $messages
     * @return array<string,mixed> validated data (only declared keys)
     */
    public static function input(Request $request, array $rules, array $messages = [], bool $allowUnknown = false): array
    {
        $data = $request->json()->all();
        if ($data === [] && ! $request->isJson()) {
            $data = $request->request->all();
        }

        $errors = [];
        if (! $allowUnknown) {
            $declared = [];
            foreach (array_keys($rules) as $key) {
                $declared[explode('.', $key)[0]] = true;
            }
            foreach (array_keys($data) as $key) {
                if (! isset($declared[$key])) {
                    $errors[$key] = 'Unknown property.';
                }
            }
        }

        $validator = Validator::make($data, $rules, $messages);
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $field => $msgs) {
                $errors[$field] ??= $msgs[0];
            }
        }
        if ($errors) {
            self::validation($errors);
        }

        return $validator->validated();
    }

    /** Trimmed reason required for destructive/consequential actions (section 4). */
    public static function reason(Request $request, string $key = 'reason', int $min = 3): string
    {
        $reason = trim((string) $request->input($key, ''));
        if (mb_strlen($reason) < $min) {
            self::validation([$key => 'A reason is required.']);
        }

        return $reason;
    }

    /* ----------------------------------------------------------------- output */

    /** Shallow snake_case -> camelCase of array keys. JSON columns are stored already API-shaped. */
    public static function camel(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            $out[is_string($key) ? Str::camel($key) : $key] = $value;
        }

        return $out;
    }

    /** Drop null values so optional TypeScript fields are absent rather than null. */
    public static function compact(array $row): array
    {
        return array_filter($row, static fn ($v) => $v !== null);
    }

    /** Map a collection/array of models (or arrays) to their API representation. */
    public static function list(iterable $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = is_object($item) && method_exists($item, 'toApi') ? $item->toApi() : ($item instanceof Arrayable ? $item->toArray() : $item);
        }

        return $out;
    }

    /**
     * Keyset ("cursor") pagination for a query: limit max 100, opaque cursor, deterministic id tie-breaker.
     * Returns a JsonResponse of { items, nextCursor } that the PaginateLists middleware will not touch.
     *
     * @param  callable|null  $map  fn(Model): array — defaults to ->toApi()
     * @param  array<string,mixed>  $extra  extra top-level keys merged into the response
     */
    public static function page(Builder $query, Request $request, string $orderColumn = 'created_at', string $direction = 'desc', ?callable $map = null, array $extra = []): JsonResponse
    {
        $limit = max(1, min((int) ($request->query('limit', 50) ?: 50), 100));
        $direction = strtolower($direction) === 'asc' ? 'asc' : 'desc';
        $op = $direction === 'asc' ? '>' : '<';
        $table = $query->getModel()->getTable();
        $key = $query->getModel()->getKeyName();

        if ($cursor = $request->query('cursor')) {
            $decoded = json_decode(base64_decode((string) $cursor, true) ?: '', true);
            if (! is_array($decoded) || count($decoded) !== 2) {
                self::fail(400, 'VALIDATION_ERROR', 'Invalid cursor.');
            }
            [$value, $id] = $decoded;
            $query->where(function (Builder $q) use ($table, $orderColumn, $key, $op, $value, $id) {
                if ($value === null) {
                    $q->whereNull("$table.$orderColumn")->where("$table.$key", $op, $id);
                } else {
                    $q->where("$table.$orderColumn", $op, $value)
                        ->orWhere(fn (Builder $q2) => $q2->where("$table.$orderColumn", $value)->where("$table.$key", $op, $id));
                }
            });
        }

        $rows = $query->orderBy("$table.$orderColumn", $direction)->orderBy("$table.$key", $direction)->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $next = null;
        if ($hasMore && ($last = $rows->last())) {
            $raw = $last->getRawOriginal($orderColumn);
            $next = base64_encode(json_encode([$raw, $last->getKey()]));
        }

        $items = $rows->map($map ?? static fn ($m) => $m->toApi())->values()->all();

        return self::paged(array_merge($extra, ['items' => $items], $next ? ['nextCursor' => $next] : []));
    }

    /** Mark an already paginated payload so the PaginateLists middleware leaves it alone. */
    public static function paged(array $payload): JsonResponse
    {
        return response()->json($payload)->header('X-Paginated', '1');
    }

    /** RFC 3339 UTC with milliseconds, matching JavaScript's Date#toISOString(). */
    public static function ts(\DateTimeInterface|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $date = $value instanceof \DateTimeInterface ? \Illuminate\Support\Carbon::instance($value) : \Illuminate\Support\Carbon::parse($value, 'UTC');

        return $date->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function searchMatches(?string $needle, ?string ...$fields): bool
    {
        if ($needle === null || $needle === '') {
            return true;
        }
        $needle = mb_strtolower($needle);
        foreach ($fields as $field) {
            if ($field !== null && str_contains(mb_strtolower($field), $needle)) {
                return true;
            }
        }

        return false;
    }
}
