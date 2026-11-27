<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Optimistic concurrency (specification section 6): mutations supply `If-Match: "<version>"`;
 * stale requests receive 409 VERSION_CONFLICT with the latest record so the portal can show a comparison.
 */
final class Versioning
{
    public static function ifMatch(Request $request): ?int
    {
        $header = $request->header('If-Match');
        if ($header === null || $header === '') {
            return null;
        }
        $value = trim((string) $header, " \t\"");
        if (str_starts_with($value, 'W/')) {
            $value = trim(substr($value, 2), '"');
        }

        return ctype_digit($value) ? (int) $value : -1;
    }

    /**
     * @param  bool  $required  when true a missing If-Match header is itself a validation error
     * @param  mixed  $latest  payload returned as `latest` (defaults to $model->toApi())
     */
    public static function check(Request $request, Model $model, bool $required = false, mixed $latest = null): void
    {
        $expected = self::ifMatch($request);
        if ($expected === null) {
            if ($required) {
                Api::fail(400, 'VALIDATION_ERROR', 'If-Match header with the record version is required.');
            }

            return;
        }
        if ($expected !== (int) $model->getAttribute('version')) {
            self::conflict($model, $latest);
        }
    }

    /** Compare against a version sent in the body (e.g. reviews send `taskVersion`). */
    public static function checkValue(?int $expected, Model $model, mixed $latest = null): void
    {
        if ($expected !== null && $expected !== (int) $model->getAttribute('version')) {
            self::conflict($model, $latest);
        }
    }

    public static function conflict(Model $model, mixed $latest = null): never
    {
        Api::fail(409, 'VERSION_CONFLICT', 'This record changed since you opened it. Review the latest version and retry.', [
            'latest' => $latest ?? (method_exists($model, 'toApi') ? $model->toApi() : $model->toArray()),
        ]);
    }

    /** Increment the integer version (call once per committed mutation, before save()). */
    public static function bump(Model $model): Model
    {
        $model->setAttribute('version', (int) $model->getAttribute('version') + 1);

        return $model;
    }
}
