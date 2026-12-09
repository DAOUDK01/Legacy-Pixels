<?php

/*
|--------------------------------------------------------------------------
| Legacy Pixels Workforce Portal settings
|--------------------------------------------------------------------------
| Values marked "proposed" in the technical specification are defaults here and
| can be changed per environment. Policy-controlled values (screenshot cadence,
| idle threshold, retention periods...) live in approved PolicyVersion records.
*/

$env = env('APP_ENV', 'production');

return [

    // Browser portal origin: OIDC callbacks redirect back here, notification e-mails link here.
    'portal_url' => rtrim(env('PORTAL_URL', 'http://localhost:3000'), '/'),

    /*
     | Development sign-in (persona picker) that stands in for the identity provider.
     | NEVER enabled in production regardless of the env flag.
     */
    'dev_login' => $env !== 'production' && filter_var(env('PORTAL_DEV_LOGIN', in_array($env, ['local', 'testing'], true)), FILTER_VALIDATE_BOOL),

    /*
     | Email + password sign-in for accounts that have a password set (e.g. a hosting environment
     | without an identity provider). OIDC remains the recommended production sign-in.
     */
    'password_login' => filter_var(env('PORTAL_PASSWORD_LOGIN', false), FILTER_VALIDATE_BOOL),
    'password_lockout' => ['attempts' => 5, 'minutes' => 15],

    // Allows `php artisan portal:seed-demo` to load the fictional demo organization even when
    // APP_ENV=production (for a demo deployment). Never enable on a real production system.
    'allow_demo_seed' => filter_var(env('PORTAL_ALLOW_DEMO_SEED', false), FILTER_VALIDATE_BOOL),

    'session' => [
        'cookie' => 'lp_session',
        'csrf_cookie' => 'csrf_token',
        'idle_minutes' => (int) env('PORTAL_SESSION_IDLE_MINUTES', 30),      // proposed (section 4)
        'absolute_hours' => (int) env('PORTAL_SESSION_ABSOLUTE_HOURS', 12),  // proposed (section 4)
        'reauth_minutes' => (int) env('PORTAL_REAUTH_MINUTES', 10),          // sensitive approvals
        'secure' => filter_var(env('PORTAL_COOKIE_SECURE', $env === 'production'), FILTER_VALIDATE_BOOL),
        'same_site' => env('PORTAL_COOKIE_SAMESITE', 'lax'),
        'domain' => env('PORTAL_COOKIE_DOMAIN'),
    ],

    // OpenID Connect identity provider (Google Workspace by default). Section 4.
    'oidc' => [
        'issuer' => env('OIDC_ISSUER', 'https://accounts.google.com'),
        'client_id' => env('OIDC_CLIENT_ID'),
        'client_secret' => env('OIDC_CLIENT_SECRET'),
        'redirect_uri' => env('OIDC_REDIRECT_URI'),
        'hosted_domain' => env('OIDC_HOSTED_DOMAIN'),            // restrict to the Workspace domain
        'require_mfa_claim' => filter_var(env('OIDC_REQUIRE_MFA_CLAIM', false), FILTER_VALIDATE_BOOL),
        'scopes' => 'openid email profile',
    ],

    // Requests per minute. Login callbacks, exports and ingestion are limited separately (section 4).
    'rate_limits' => [
        'api' => (int) env('RATE_LIMIT_API', 600),
        'auth' => (int) env('RATE_LIMIT_AUTH', 60),
        'exports' => (int) env('RATE_LIMIT_EXPORTS', 20),
        'ingest_device' => (int) env('RATE_LIMIT_INGEST_DEVICE', 240),
        'ingest_org' => (int) env('RATE_LIMIT_INGEST_ORG', 6000),
    ],

    'idempotency_hours' => 24, // proposed retention for Idempotency-Key records (section 23)

    'invitation_days' => 7,

    // E-mail copies of notifications for people who have not changed their preferences (section 15:
    // in-app first, optional transactional e-mail). Each person can still turn it off.
    'notification_email_default' => (bool) env('PORTAL_NOTIFY_EMAIL', false),

    'uploads' => [
        'max_bytes' => (int) env('UPLOAD_MAX_BYTES', 10 * 1024 * 1024 * 1024), // proposed 10 GiB (section 7)
        'chunk_bytes' => (int) env('UPLOAD_CHUNK_BYTES', 8 * 1024 * 1024),      // proposed 8 MiB (section 18)
        'max_concurrent' => 2,
        'intent_ttl_hours' => 24,
        'spool_disk' => env('UPLOAD_SPOOL_DISK', 'spool'),
        'encrypt_spool' => filter_var(env('UPLOAD_ENCRYPT_SPOOL', true), FILTER_VALIDATE_BOOL),
        'blocked_extensions' => ['exe', 'msi', 'bat', 'cmd', 'com', 'scr', 'ps1', 'vbs', 'js', 'jar', 'sh', 'dll', 'html', 'htm', 'svgz', 'hta', 'lnk', 'apk', 'app', 'dmg', 'iso'],
        'blocked_archives' => ['rar', '7z', 'tar', 'gz', 'bz2', 'xz', 'cab'],
        // Server-side scripts and web handlers: refused as the last extension and anywhere in the
        // name ("photo.php.jpg"), so a misconfigured web server can never be tricked into running one.
        'blocked_scripts' => [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'inc',
            'asp', 'aspx', 'ascx', 'ashx', 'asmx', 'asax', 'axd', 'cshtml', 'vbhtml', 'config', 'cer', 'asa',
            'jsp', 'jspx', 'jsw', 'jsv', 'jspf', 'war',
            'py', 'pyc', 'pyo', 'pyw', 'pyz',
            'pl', 'pm', 'cgi', 'fcgi', 'rb', 'erb', 'lua', 'tcl',
            'bash', 'zsh', 'csh', 'ksh', 'psm1', 'psd1', 'vbe', 'jse', 'wsf', 'wsh', 'reg', 'scf', 'pif', 'cpl', 'msc',
            'shtml', 'shtm', 'stm', 'xhtml', 'htaccess', 'htpasswd', 'mjs', 'cjs',
        ],
        'clamav' => env('CLAMAV_COMMAND'), // e.g. "clamdscan --no-summary"; null = signature checks only
    ],

    'storage' => [
        // "local" keeps finalized media on a private disk (development); "drive" uses Google Shared Drives.
        'driver' => env('MEDIA_STORAGE_DRIVER', 'local'),
        'local_disk' => env('MEDIA_LOCAL_DISK', 'media'),
        'pool_bytes' => (int) env('MEDIA_POOL_BYTES', 2 * 1024 * 1024 * 1024 * 1024), // 2 TB pooled (section 17)
        'drive' => [
            'project_drive_id' => env('DRIVE_PROJECT_MEDIA_ID'),
            'sensitive_drive_id' => env('DRIVE_SENSITIVE_EVIDENCE_ID'),
            'hr_drive_id' => env('DRIVE_HR_DOCUMENTS_ID'),
            'credentials' => env('GOOGLE_SERVICE_ACCOUNT_JSON'), // path to key file or JSON string from a secret manager
            'scope' => env('DRIVE_SCOPE', 'https://www.googleapis.com/auth/drive.file'),
            'chunk_bytes' => 8 * 1024 * 1024, // multiple of 256 KiB
        ],
    ],

    'agent' => [
        'lease_minutes' => 5,          // proposed online session lease
        'offline_minutes' => 15,       // proposed offline continuation
        'enrollment_minutes' => 10,    // proposed enrollment code lifetime
        'max_events_per_batch' => 500,
        'max_batch_bytes' => 1024 * 1024,
        'max_interval_ms' => 15 * 60 * 1000,
        'skew_seconds' => 120,
        'heartbeat_timeout_seconds' => 180,
        'spool_bytes' => 256 * 1024 * 1024,
        'latest_version' => env('AGENT_LATEST_VERSION', '1.0.3'),
    ],

    'outbox' => [
        'max_attempts' => 10, // dead-letter after this many attempts (section 15)
    ],

    'exports' => [
        'ttl_hours' => 24, // proposed retention of temporary exports (section 16)
    ],
];
