<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use App\Support\Api;
use App\Support\Ctx;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key support for mutations (specification section 23). Keys are scoped to the
 * principal + route and bound to a hash of the payload, retained 24 hours (proposed):
 *  - same key + same body  -> the original response is replayed (the operation runs once);
 *  - same key + different body -> 409;
 *  - a retry while the first attempt is still running -> 409 (retryable).
 */
class Idempotency
{
    /**
     * Request attribute a controller sets when its response carries a secret shown only once (a
     * generated password): the response is then not kept for replay, so the secret is never at rest.
     */
    public const NO_STORE = 'idempotency.no_store';

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if ($key === '' || in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }
        if (strlen($key) > 200) {
            Api::fail(400, 'VALIDATION_ERROR', 'Idempotency-Key is too long.');
        }

        $ctx = Ctx::get();
        $principal = $ctx->device ? 'device:'.$ctx->device->id : ($ctx->user ? 'user:'.$ctx->user->id : 'anon:'.$request->ip());
        $scope = hash('sha256', implode('|', [$principal, $request->getMethod(), $request->path(), $key]));
        $bodyHash = hash('sha256', $request->getContent());

        $existing = IdempotencyKey::query()->where('scope_hash', $scope)->first();
        if ($existing !== null && $existing->expires_at->isPast()) {
            $existing->delete();
            $existing = null;
        }

        if ($existing === null) {
            try {
                $existing = IdempotencyKey::query()->create([
                    'scope_hash' => $scope,
                    'body_hash' => $bodyHash,
                    'expires_at' => now()->addHours((int) config('portal.idempotency_hours', 24)),
                ]);
            } catch (UniqueConstraintViolationException) {
                Api::fail(409, 'IDEMPOTENCY_CONFLICT', 'This request is already being processed.', ['retryable' => true]);
            }
        } else {
            if (! hash_equals($existing->body_hash, $bodyHash)) {
                Api::fail(409, 'IDEMPOTENCY_CONFLICT', 'Idempotency key reused with a different request body.');
            }
            if ($existing->status_code === null) {
                Api::fail(409, 'IDEMPOTENCY_CONFLICT', 'This request is already being processed.', ['retryable' => true]);
            }

            return response()->json($existing->response, $existing->status_code)->header('Idempotent-Replay', 'true');
        }

        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (\Throwable $e) {
            $existing->delete();
            throw $e;
        }

        // Keep deterministic outcomes; let the client retry server/dependency failures with the same key.
        if ($request->attributes->get(self::NO_STORE) === true) {
            $existing->delete();
        } elseif ($response->getStatusCode() < 500 && $response instanceof JsonResponse) {
            $existing->forceFill(['status_code' => $response->getStatusCode(), 'response' => $response->getData(true)])->save();
        } else {
            $existing->delete();
        }

        return $response;
    }
}
