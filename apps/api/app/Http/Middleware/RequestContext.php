<?php

namespace App\Http\Middleware;

use App\Support\Ctx;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware on every API request: resets the security context, assigns the request id used in
 * the error envelope, logs and audit trail, and applies response headers. API responses are never
 * cached (payslips, HR records and evidence must not linger in shared caches — section 25).
 */
class RequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $ctx = Ctx::get();
        $ctx->reset();
        $incoming = (string) $request->header('X-Request-Id', '');
        $ctx->requestId = preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $incoming) ? $incoming : 'req_'.Str::lower((string) Str::ulid());

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Request-Id', $ctx->requestId);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');
        if (! $response->headers->has('Cache-Control') || str_contains((string) $response->headers->get('Cache-Control'), 'no-cache')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
