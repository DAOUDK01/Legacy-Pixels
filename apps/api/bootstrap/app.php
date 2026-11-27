<?php

use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\AuthenticateSession;
use App\Http\Middleware\Idempotency;
use App\Http\Middleware\PaginateLists;
use App\Http\Middleware\RequestContext;
use App\Support\ApiException;
use App\Support\ErrorRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'v1', // specification section 23: base path /v1
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The API is deployed behind the portal's reverse proxy / a load balancer and is not exposed directly,
        // so forwarded headers are trusted. Restrict this list if the API is ever published directly.
        $middleware->trustProxies(at: '*');

        // Global, so even unmatched routes get a request id, the error envelope and no-store headers.
        $middleware->prepend(RequestContext::class);

        $middleware->alias([
            'auth.session' => AuthenticateSession::class,
            'auth.device' => AuthenticateDevice::class,
            'idempotent' => Idempotency::class,
            'paginate' => PaginateLists::class,
        ]);

        // Authentication must run before throttling and idempotency so they can key on the principal.
        $middleware->priority([
            RequestContext::class,
            AuthenticateSession::class,
            AuthenticateDevice::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            Idempotency::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            PaginateLists::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ApiException::class]);
        // This application only serves the JSON API: every error uses the specification's envelope.
        $exceptions->render(fn (Throwable $e) => ErrorRenderer::render($e));
    })->create();
