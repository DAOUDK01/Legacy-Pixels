<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use ReflectionMethod;
use Throwable;

/**
 * Generates the versioned OpenAPI document (specification sections 2 and 24) from the code so it
 * cannot drift: paths and methods from the router, security from the route's middleware, request
 * fields from each action's Api::input() rules, required permissions from its Authz checks, and
 * entity schemas (with examples and enums) from the models' API representation.
 *
 *   php artisan openapi:generate            # writes docs/openapi.json
 */
class OpenApiGenerate extends Command
{
    protected $signature = 'openapi:generate {--output=docs/openapi.json}';

    protected $description = 'Generate the OpenAPI 3.1 document for the /v1 API from routes, validation rules and models';

    /** Enumerations by "<Model>.<apiField>" (mirrors the database check constraints). */
    private const ENUMS = [
        'User.status' => ['INVITED', 'ACTIVE', 'SUSPENDED', 'OFFBOARDED'],
        'Employee.employmentStatus' => ['INVITED', 'ACTIVE', 'SUSPENDED', 'OFFBOARDED'],
        'Project.state' => ['DRAFT', 'ACTIVE', 'ON_HOLD', 'COMPLETED', 'ARCHIVED', 'CANCELLED'],
        'Task.state' => ['DRAFT', 'ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'REVISION_REQUESTED', 'APPROVED', 'COMPLETED', 'BLOCKED', 'CANCELLED'],
        'Task.priority' => ['LOW', 'MEDIUM', 'HIGH', 'URGENT'],
        'Submission.state' => ['DRAFT', 'SUBMITTED', 'SUPERSEDED'],
        'ReviewDecision.decision' => ['APPROVE', 'REQUEST_REVISION'],
        'MediaAsset.state' => ['INITIATED', 'RECEIVING', 'SCANNING', 'TRANSFERRING', 'AVAILABLE', 'FAILED', 'QUARANTINED', 'EXPIRED', 'DELETED'],
        'MediaAsset.category' => ['PROJECT_OUTPUT', 'PROJECT_REFERENCE', 'SCREENSHOT', 'HR_DOCUMENT', 'PAYSLIP'],
        'WorkLog.status' => ['SUBMITTED', 'APPROVED', 'REJECTED'],
        'AttendanceEvent.kind' => ['CHECK_IN', 'BREAK_START', 'BREAK_END', 'CHECK_OUT'],
        'AttendanceCorrection.status' => ['PROPOSED', 'MANAGER_VALIDATED', 'APPROVED', 'REJECTED'],
        'DailyAttendance.status' => ['PRESENT', 'LATE', 'ABSENT', 'LEAVE', 'HOLIDAY', 'INCOMPLETE', 'UNKNOWN', 'OFF'],
        'LeaveRequest.status' => ['DRAFT', 'PENDING', 'APPROVED', 'REJECTED', 'WITHDRAWN', 'CANCELLED'],
        'LeaveLedgerEntry.entryType' => ['ACCRUAL', 'ENTITLEMENT', 'CARRYOVER', 'USE', 'RESERVE', 'ADJUSTMENT', 'REVERSAL'],
        'OvertimeRequest.status' => ['PENDING', 'MANAGER_RECOMMENDED', 'PAYROLL_VALIDATED', 'REJECTED', 'FLAGGED'],
        'Device.status' => ['PENDING', 'ACTIVE', 'REVOKED'],
        'TrackingSession.state' => ['STOPPED', 'STARTING', 'ACTIVE', 'PAUSED', 'IDLE'],
        'ScoreSnapshot.status' => ['PROVISIONAL', 'FINAL', 'DISPUTED', 'OVERRIDDEN'],
        'ScoreDispute.status' => ['OPEN', 'UNDER_REVIEW', 'UPHELD', 'REJECTED'],
        'CompensationProfile.basis' => ['MONTHLY', 'HOURLY'],
        'PayrollPeriod.state' => ['OPEN', 'CLOSED'],
        'PayrollRun.state' => ['DRAFT', 'UNDER_REVIEW', 'LOCKED', 'EXPORTED', 'PAID'],
        'PayComponent.category' => ['BASE', 'BONUS', 'OVERTIME', 'DEDUCTION', 'ADJUSTMENT'],
        'PayComponent.status' => ['PROPOSED', 'APPROVED', 'REJECTED'],
        'Asset.state' => ['AVAILABLE', 'ASSIGNED', 'RETURN_REQUESTED', 'RETURNED', 'MAINTENANCE', 'RETIRED'],
        'PolicyVersion.status' => ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'SUPERSEDED'],
        'PolicyVersion.type' => ['MONITORING', 'ATTENDANCE', 'LEAVE', 'OVERTIME', 'COMPENSATION', 'RETENTION', 'SCORING'],
        'AuditEvent.result' => ['SUCCESS', 'DENIED', 'FAILED'],
    ];

    private const ENTITY_MODELS = [
        'Organization', 'User', 'Employee', 'Team', 'RoleAssignment', 'Invitation', 'Project', 'Task', 'TaskEvent', 'TaskComment',
        'MediaAsset', 'Submission', 'ReviewDecision', 'WorkLog', 'ShiftTemplate', 'Holiday', 'AttendanceEvent', 'AttendanceCorrection',
        'DailyAttendance', 'LeaveType', 'LeaveRequest', 'LeaveLedgerEntry', 'OvertimeRequest', 'Device', 'TrackingSession', 'CoverageGap',
        'Screenshot', 'IdleLabel', 'ScoreSnapshot', 'ScoreDispute', 'CompensationProfile', 'PayrollPeriod', 'PayrollRun', 'PayrollLine',
        'PayComponent', 'Payslip', 'Asset', 'AssetAssignment', 'PolicyVersion', 'Notification', 'AuditEvent',
    ];

    public function handle(): int
    {
        $paths = [];
        $tags = [];
        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            if (! str_starts_with($route->uri(), 'v1/')) {
                continue;
            }
            $path = '/'.substr($route->uri(), 3);
            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $operation = $this->operation($route, $method, $path);
                $tags[$operation['tags'][0]] = true;
                $paths[$path][strtolower($method)] = $operation;
            }
        }
        ksort($paths);
        ksort($tags);

        $document = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Legacy Pixels Workforce API',
                'version' => '1.0.0',
                'description' => implode("\n", [
                    'Authoritative API of the Legacy Pixels Workforce Portal (technical specification 1.0).',
                    '',
                    'Conventions: JSON is camelCase; timestamps are RFC 3339 UTC; dates are YYYY-MM-DD; identifiers are UUID strings;',
                    'money is a decimal string with a currency. Browser endpoints need the session cookie and, for mutations, the',
                    'X-CSRF-Token header. Mutations accept Idempotency-Key (24h, scoped to principal + route + payload hash) and use',
                    'If-Match with the integer record version; stale requests receive 409 with the latest record. List endpoints accept',
                    '`limit` (max 100) and an opaque `cursor`. Invisible and absent resources both return 404. There is no generic',
                    'unrestricted entity update endpoint.',
                ]),
            ],
            'servers' => [['url' => '/v1', 'description' => 'Proxied through the portal'], ['url' => rtrim((string) config('app.url'), '/').'/v1']],
            'tags' => array_map(static fn ($t) => ['name' => $t], array_keys($tags)),
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'sessionCookie' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => config('portal.session.cookie'), 'description' => 'Secure, HttpOnly, SameSite session cookie issued after OIDC sign-in.'],
                    'csrfToken' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-CSRF-Token', 'description' => 'Required on unsafe methods; value of the readable csrf_token cookie.'],
                    'deviceCredential' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Bound device credential issued at agent enrollment.'],
                ],
                'parameters' => [
                    'IfMatch' => ['name' => 'If-Match', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'example' => '"7"'], 'description' => 'Record version for optimistic concurrency.'],
                    'IdempotencyKey' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'maxLength' => 200]],
                    'Limit' => ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]],
                    'Cursor' => ['name' => 'cursor', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Opaque cursor from the previous page.'],
                ],
                'responses' => $this->errorResponses(),
                'schemas' => $this->schemas(),
            ],
        ];

        $output = base_path((string) $this->option('output'));
        @mkdir(dirname($output), 0777, true);
        file_put_contents($output, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        $operations = array_sum(array_map('count', $paths));
        $this->info("Wrote $output: ".count($paths)." paths, $operations operations, ".count($document['components']['schemas']).' schemas.');

        return self::SUCCESS;
    }

    private function operation(RoutingRoute $route, string $method, string $path): array
    {
        $middleware = $route->gatherMiddleware();
        $isDevice = in_array('auth.device', $middleware, true);
        $isSession = in_array('auth.session', $middleware, true);
        $mutation = $method !== 'GET';
        [$class, $action] = $this->controllerAction($route);
        $tag = $class ? (Str::between($class, 'V1\\', '\\') ?: 'Platform') : 'Platform';
        $source = $class && $action ? $this->methodSource($class, $action) : '';

        $parameters = [];
        foreach ($route->parameterNames() as $name) {
            $parameters[] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
        }
        if ($mutation) {
            $parameters[] = ['$ref' => '#/components/parameters/IdempotencyKey'];
            if (str_contains($source, 'Versioning::check(')) {
                $parameters[] = ['$ref' => '#/components/parameters/IfMatch'];
            }
        } elseif (str_contains($source, 'Api::page(') || ! str_contains($path, '{')) {
            $parameters[] = ['$ref' => '#/components/parameters/Limit'];
            $parameters[] = ['$ref' => '#/components/parameters/Cursor'];
        }
        foreach ($this->queryParameters($source) as $name) {
            if (! in_array($name, ['limit', 'cursor'], true)) {
                $parameters[] = ['name' => $name, 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']];
            }
        }

        $operation = [
            'tags' => [$tag],
            'operationId' => $class ? lcfirst(class_basename($class)).'.'.$action : Str::camel(strtolower($method).' '.str_replace(['/', '{', '}', '-'], ' ', $path)),
            'summary' => $this->summary($class, $action, $method, $path),
            'parameters' => $parameters,
            'security' => $isDevice ? [['deviceCredential' => []]] : ($isSession ? [$mutation ? ['sessionCookie' => [], 'csrfToken' => []] : ['sessionCookie' => []]] : []),
            'responses' => ['200' => ['description' => 'Success', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ];

        $permissions = $this->permissions($source);
        if ($permissions) {
            $operation['x-permissions'] = $permissions;
            $operation['description'] = 'Requires: '.implode(', ', $permissions).'. Scope (organization / team / project / self) is enforced server-side.';
        }
        if ($mutation && ($body = $this->requestBody($source))) {
            $operation['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => $body]]];
        }

        $errors = $isSession || $isDevice ? ['400', '401', '403', '404', '429'] : ['400', '404', '429'];
        if ($mutation) {
            array_push($errors, '409', '422', '503');
        }
        if (str_contains($path, 'upload') || str_contains($path, 'batches')) {
            $errors[] = '413';
        }
        sort($errors);
        foreach (array_unique($errors) as $status) {
            $operation['responses'][$status] = ['$ref' => "#/components/responses/E$status"];
        }

        return $operation;
    }

    /** @return array{0:?string,1:?string} */
    private function controllerAction(RoutingRoute $route): array
    {
        $uses = $route->getAction('uses');
        if (is_string($uses) && str_contains($uses, '@')) {
            return explode('@', $uses, 2);
        }

        return [null, null];
    }

    private function methodSource(string $class, string $action): string
    {
        try {
            $method = new ReflectionMethod($class, $action);
            $lines = file((string) $method->getFileName());

            return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        } catch (Throwable) {
            return '';
        }
    }

    private function summary(?string $class, ?string $action, string $method, string $path): string
    {
        if ($class && $action) {
            try {
                $doc = (new ReflectionMethod($class, $action))->getDocComment();
                if ($doc && preg_match('/\*\s+([^@*\/][^\n]*)/', $doc, $m)) {
                    return trim($m[1]);
                }
            } catch (Throwable) {
            }

            return Str::headline($action).' — '.$method.' '.$path;
        }

        return $method.' '.$path;
    }

    /** @return list<string> */
    private function permissions(string $source): array
    {
        preg_match_all("/Authz::(?:require|can|requireAny)\(\s*\[?\s*'([a-z.]+(?::[a-z]+)?)'/", $source, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /** @return list<string> */
    private function queryParameters(string $source): array
    {
        preg_match_all("/->query\(\s*'([A-Za-z_]+)'/", $source, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /** Best-effort schema from the action's Api::input() rule array. */
    private function requestBody(string $source): ?array
    {
        $start = strpos($source, 'Api::input(');
        if ($start === false) {
            return null;
        }
        $open = strpos($source, '[', $start);
        if ($open === false) {
            return null;
        }
        $depth = 0;
        $end = null;
        for ($i = $open, $n = strlen($source); $i < $n; $i++) {
            if ($source[$i] === '[') {
                $depth++;
            } elseif ($source[$i] === ']' && --$depth === 0) {
                $end = $i;
                break;
            }
        }
        if ($end === null) {
            return null;
        }
        $rulesSource = substr($source, $open, $end - $open + 1);
        preg_match_all("/'([A-Za-z0-9_.*]+)'\s*=>\s*(\[[^\]]*\]|'[^']*')/", $rulesSource, $matches, PREG_SET_ORDER);

        $properties = [];
        $required = [];
        foreach ($matches as [, $key, $rule]) {
            if (str_contains($key, '.')) {
                continue; // nested keys are described by their parent
            }
            $rule = trim($rule, "[]'");
            $schema = ['type' => 'string'];
            if (preg_match('/\b(integer|numeric)\b/', $rule, $t)) {
                $schema = ['type' => $t[1] === 'integer' ? 'integer' : 'number'];
            } elseif (str_contains($rule, 'boolean')) {
                $schema = ['type' => 'boolean'];
            } elseif (preg_match('/\barray\b/', $rule)) {
                $schema = ['type' => ['array', 'object']];
            } elseif (preg_match('/\bdate\b/', $rule)) {
                $schema = ['type' => 'string', 'format' => 'date-time'];
            } elseif (str_contains($rule, 'uuid')) {
                $schema = ['type' => 'string', 'format' => 'uuid'];
            }
            if (preg_match('/in:([A-Za-z0-9_,]+)/', $rule, $in)) {
                $schema['enum'] = explode(',', $in[1]);
            }
            if (preg_match('/max:(\d+)/', $rule, $max) && $schema['type'] === 'string') {
                $schema['maxLength'] = (int) $max[1];
            }
            $properties[$key] = $schema;
            if (preg_match('/(^|\|)required(\||$)/', $rule)) {
                $required[] = $key;
            }
        }
        if (! $properties) {
            return null;
        }

        return array_filter(['type' => 'object', 'additionalProperties' => false, 'properties' => $properties, 'required' => $required]);
    }

    private function errorResponses(): array
    {
        $codes = [
            '400' => ['VALIDATION_ERROR', 'Validation failed; see fieldErrors.'],
            '401' => ['AUTH_REQUIRED', 'Not signed in, session expired, or re-authentication required (REAUTH_REQUIRED).'],
            '403' => ['FORBIDDEN', 'The caller lacks the required capability.'],
            '404' => ['NOT_FOUND', 'Absent, or not visible in the caller\'s scope.'],
            '409' => ['VERSION_CONFLICT', 'VERSION_CONFLICT (with `latest`), INVALID_TRANSITION or IDEMPOTENCY_CONFLICT.'],
            '413' => ['FILE_TOO_LARGE', 'Declared file or batch exceeds the limit.'],
            '422' => ['POLICY_BLOCKED', 'An approved policy or precondition blocks the action.'],
            '429' => ['RATE_LIMITED', 'Too many requests; see Retry-After.'],
            '503' => ['DEPENDENCY_UNAVAILABLE', 'A dependency (storage, identity provider) is unavailable; retry later.'],
        ];
        $out = [];
        foreach ($codes as $status => [$code, $description]) {
            $out["E$status"] = [
                'description' => $description,
                'content' => ['application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/ErrorEnvelope'],
                    'example' => ['code' => $code, 'message' => $description, 'requestId' => 'req_01jexample', 'retryable' => in_array($status, ['429', '503'], true)],
                ]],
            ];
        }

        return $out;
    }

    private function schemas(): array
    {
        $schemas = [
            'ErrorEnvelope' => [
                'type' => 'object',
                'required' => ['code', 'message', 'requestId', 'retryable'],
                'properties' => [
                    'code' => ['type' => 'string', 'enum' => ['VALIDATION_ERROR', 'AUTH_REQUIRED', 'REAUTH_REQUIRED', 'FORBIDDEN', 'NOT_FOUND', 'VERSION_CONFLICT', 'INVALID_TRANSITION', 'IDEMPOTENCY_CONFLICT', 'FILE_TOO_LARGE', 'POLICY_BLOCKED', 'RATE_LIMITED', 'DEPENDENCY_UNAVAILABLE', 'INTERNAL_ERROR']],
                    'message' => ['type' => 'string'],
                    'fieldErrors' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    'requestId' => ['type' => 'string'],
                    'retryable' => ['type' => 'boolean'],
                    'latest' => ['description' => 'Latest record on VERSION_CONFLICT.'],
                ],
            ],
            'Page' => [
                'type' => 'object',
                'required' => ['items'],
                'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object']], 'nextCursor' => ['type' => 'string']],
            ],
            'Me' => [
                'type' => 'object',
                'required' => ['user', 'roles', 'permissions', 'organization', 'authTime', 'sessionExpiresAt'],
                'properties' => [
                    'user' => ['$ref' => '#/components/schemas/User'],
                    'employee' => ['$ref' => '#/components/schemas/Employee'],
                    'roles' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(config('rbac.roles'))]],
                    'permissions' => ['type' => 'array', 'items' => ['type' => 'string', 'example' => 'submission.review:project'], 'description' => 'action.resource:scope'],
                    'organization' => ['$ref' => '#/components/schemas/Organization'],
                    'authTime' => ['type' => 'string', 'format' => 'date-time'],
                    'sessionExpiresAt' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
        ];

        foreach (self::ENTITY_MODELS as $name) {
            $class = "App\\Models\\$name";
            try {
                $model = $class::query()->withoutGlobalScopes()->first();
                $example = $model?->toApi();
            } catch (Throwable) {
                $example = null;
            }
            if (! is_array($example) || $example === []) {
                continue;
            }
            $properties = [];
            foreach ($example as $field => $value) {
                $schema = $this->infer($value, $field);
                if (isset(self::ENUMS["$name.$field"])) {
                    $schema = ['type' => 'string', 'enum' => self::ENUMS["$name.$field"]];
                }
                $properties[$field] = $schema;
            }
            $schemas[$name] = ['type' => 'object', 'properties' => $properties, 'example' => $example];
        }
        ksort($schemas);

        return $schemas;
    }

    private function infer(mixed $value, string $field): array
    {
        return match (true) {
            is_bool($value) => ['type' => 'boolean'],
            is_int($value) => ['type' => 'integer'],
            is_float($value) => ['type' => 'number'],
            is_array($value) && array_is_list($value) => ['type' => 'array', 'items' => isset($value[0]) ? $this->infer($value[0], $field) : (object) []],
            is_array($value) => ['type' => 'object'],
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) => ['type' => 'string', 'format' => 'date-time'],
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) => ['type' => 'string', 'format' => 'date'],
            is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-/', $value) => ['type' => 'string', 'format' => 'uuid'],
            is_string($value) && preg_match('/^-?\d+\.\d{2,4}$/', $value) => ['type' => 'string', 'pattern' => '^-?\\d+(\\.\\d+)?$', 'description' => 'Decimal string (never a float).'],
            default => ['type' => 'string'],
        };
    }
}
