<?php

/*
 | Entry point for /v1 when the portal's static files and the Laravel API share one document root
 | (cPanel hosting). .htaccess rewrites /v1/* here; this file cannot be requested directly.
 | The Laravel application lives outside the web root: ../../api (apps/api in the repository).
 */
require __DIR__.'/../../api/public/index.php';
