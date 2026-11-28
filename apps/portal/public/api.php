<?php

/*
 | Entry point for /v1 when the portal's static files and the Laravel API share one document root
 | (cPanel hosting). .htaccess rewrites /v1/* here; this file cannot be requested directly.
 | The Laravel application lives outside the web root. Looked up, in order:
 |   1. next to this file in the repository (apps/portal/out -> apps/api)
 |   2. the cPanel Git checkout (~/repositories/legacy-pixels/apps/api), used when the built
 |      portal is copied into public_html/<subdomain> by .cpanel.yml
 */
$candidates = [
    __DIR__.'/../../api/public/index.php',
    dirname(__DIR__, 2).'/repositories/legacy-pixels/apps/api/public/index.php',
];
foreach ($candidates as $entry) {
    if (is_file($entry)) {
        require $entry;

        return;
    }
}
http_response_code(503);
header('Content-Type: application/json');
echo '{"code":"DEPENDENCY_UNAVAILABLE","message":"API is not installed.","requestId":"none","retryable":true}';
