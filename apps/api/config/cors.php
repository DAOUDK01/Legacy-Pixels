<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing
|--------------------------------------------------------------------------
| The recommended deployment proxies /v1 through the portal (Next.js rewrite),
| which makes API calls same-origin and needs no CORS at all. If the browser
| must call the API on another origin, list the portal origin(s) here: only
| those origins may send the session cookie.
*/

return [
    'paths' => ['v1/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('PORTAL_URL', 'http://localhost:3000')))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Accept', 'If-Match', 'Idempotency-Key', 'X-CSRF-Token', 'X-Request-Id', 'Content-Range', 'Authorization'],
    'exposed_headers' => ['X-Request-Id', 'Retry-After', 'Idempotent-Replay', 'Content-Range', 'Accept-Ranges', 'Content-Disposition'],
    'max_age' => 600,
    'supports_credentials' => true,
];
