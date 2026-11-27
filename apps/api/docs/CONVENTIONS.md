# API conventions (read before writing any domain code)

Laravel 13 / PHP 8.4 API for the Legacy Pixels Workforce Portal. It replaces the portal's in-browser
mock API (`apps/portal/src/mock`) and **must serve the same `/v1` routes with the same JSON** so the
existing Next.js portal works unchanged when `NEXT_PUBLIC_API_MODE=http`.

## The contract

- The **mock handler for your domain is the executable contract**: `apps/portal/src/mock/handlers/<domain>.ts`.
  Port every route with the same path, method, query parameters, request body keys, response shape,
  HTTP status and error `code`. Response DTO types live in `apps/portal/src/lib/api/<domain>.ts` and
  `apps/portal/src/lib/types.ts`. The pages that consume them are in `apps/portal/src/app/(portal)`.
- Where the mock simulated something (timers, in-memory arrays, fake progress), implement the real
  behaviour the specification describes, but keep the wire format.
- Where the mock and the specification disagree, the specification wins — note it in your report.
- JSON is camelCase; timestamps RFC 3339 UTC; dates `YYYY-MM-DD`; ids are UUID strings; money is a
  decimal string. Optional fields are **omitted**, not `null` (models' `toApi()` already does this).
- Ids that the portal renders with `<Person id>` (assigneeId, reviewerId, actorId, preparedBy,
  proposedBy, approvedBy on business records, ...) are **employee ids**. Audit actors are **user ids**.

## Layout

```
app/Http/Controllers/V1/<Domain>/   controllers (thin: authorize, validate, call services, shape JSON)
app/Domain/<Domain>/                services, calculators, state machines
app/Outbox/Handlers/                outbox handlers (type "media.scan" -> class MediaScan)
app/Jobs/, app/Console/Commands/    queued jobs, artisan commands
routes/v1/public/<domain>.php       no principal (rare)
routes/v1/session/<domain>.php      portal user (session cookie + CSRF)  <- almost everything
routes/v1/device/<domain>.php       device principal (Windows agent)
routes/schedules/<domain>.php       Schedule::command(...) entries
tests/Feature/<Domain>/             feature tests
database/migrations/                add NEW files (2026_01_02_<domain>_*.php) if you need columns
```

Route files contain only `Route::get('/tasks', [TaskController::class, 'index']);` style lines — the
`/v1` prefix and the middleware (auth, throttle, idempotency, list paging) are applied by `routes/api.php`.
Declare literal routes before parameterised ones (`/tasks/new` before `/tasks/{id}`).

**Do not edit shared files**: anything in `app/Support`, `app/Http/Middleware`, `app/Models/BaseModel.php`,
`app/Models/Concerns`, `bootstrap/`, `config/`, `routes/api.php`, `routes/console.php`, existing
migrations, `database/seeders`, `tests/TestCase.php`, `app/Http/Controllers/V1/Identity`. If something
there is truly missing, make the smallest additive `Edit` and report it. Models: you may add
relationships/helpers to models **owned by your domain** (listed in your brief) with small additive edits.

## Helpers you must use (all in `App\Support`)

```php
Ctx::get()            // ->user (User), ->employee (?Employee), ->org, ->session, ->roles, ->permissions, ->device
Ctx::employeeId(); Ctx::userId(); Ctx::orgId(); Ctx::timezone(); Ctx::org();
Ctx::forOrganization($orgId, fn () => ...)          // jobs/commands: scope queries to an organization

Authz::can('payroll.approve')                        // any scope; 'payroll.approve:organization' = exact
Authz::require('task.manage');                       // 403 FORBIDDEN
Authz::scopeOf('task.read')                          // 'organization'|'team'|'project'|'self'|null
Authz::visibleEmployees('attendance.read')           // 'all' | list<employee id>
Authz::canSeeEmployee('leave.read', $employeeId); Authz::scopeToEmployees($query, 'leave.read');
Authz::visibleProjectIds(); Authz::canSeeProject($id); Authz::canSeeTask($task); Authz::scopeToVisibleTasks($query);
Authz::managedEmployeeIds($managerEmployeeId); Authz::usersWithRole('HR'); Authz::hasRole('OWNER');
Authz::reauthFresh(); Authz::requireReauth();        // 401 REAUTH_REQUIRED (sensitive approvals, 10 min)

Api::input($request, ['title' => 'required|string|max:200', ...])   // validates AND rejects unknown keys -> 400
Api::reason($request)                                // trimmed "reason" (min 3 chars) or 400
Api::fail($status, $code, $message, ['fieldErrors' => [...], 'latest' => ...]);
Api::validation(['field' => 'message']); Api::forbidden(); Api::notFound(); Api::invalidTransition($msg);
Api::policyBlocked($msg); Api::unavailable($msg);
Api::list($models)                                   // -> array of ->toApi()
Api::page($query, $request, 'created_at', 'desc', fn ($m) => $m->toApi(), ['extra' => 1])  // keyset pages
Api::ts($carbon)                                     // RFC 3339 with milliseconds

Versioning::check($request, $model);                 // If-Match -> 409 VERSION_CONFLICT with `latest`
Versioning::checkValue($bodyVersion, $model); Versioning::bump($model);   // then $model->save()

Audit::log('task.transition.assign', 'Task', $task->id, ['reason' => $r, 'before' => [...], 'after' => [...]]);
Audit::denied('monitoring.evidence.read', 'Screenshot', $id, 'No access reason');

Notifier::employee($employeeId, 'ASSIGNMENT', $title, $body, "/tasks/{$id}");   // after-commit, deduped, prefs-aware
Notifier::role('HR', 'LEAVE_DECISION', $title, $body, '/leave/approvals');
Outbox::emit('score.recompute', ['employeeId' => $id]);                           // async follow-up work

Money::add/sub/mul/div/fixed/sum/cmp/line(...)       // decimal strings via brick/math — NEVER floats for money
PayrollHash::forRun($run); PayrollHash::totals($run, $currency);
Rubric::weightedQuality($scores); Rubric::scoreErrors(); Rubric::commentErrors();   // 90/85/80/100 -> "87.50"
Score::productivity(['A'=>..]); Score::ratio100(); Score::quality();               // 90/80/85/100/95 -> 88.0
Tz::zonedToUtc($date, 'HH:mm', $tz); Tz::businessDate($instant); Tz::today(); Tz::addDays(); Tz::weekday();
PolicyVersion::approved('MONITORING'); PolicyVersion::value('ATTENDANCE', 'autoCloseHours', 2);
Sessions::revokeAllForUser($userId);
```

Error codes: `VALIDATION_ERROR` 400, `AUTH_REQUIRED` 401, `REAUTH_REQUIRED` 401, `FORBIDDEN` 403,
`NOT_FOUND` 404 (also for records that exist but are not visible), `VERSION_CONFLICT` / `INVALID_TRANSITION` 409,
`FILE_TOO_LARGE` 413, `POLICY_BLOCKED` 422, `RATE_LIMITED` 429, `DEPENDENCY_UNAVAILABLE` 503.

## Rules

1. **Authorization on every route, server-side, deny by default.** Resolve records through the scope
   helpers; a guessed id must return 404, not data. List endpoints filter by scope.
2. **Every mutation runs in `DB::transaction()`**; lock the aggregate you are transitioning with
   `->lockForUpdate()` and re-check state inside the transaction. Rely on the unique indexes in the
   migrations as the last line of defence (a `UniqueConstraintViolationException` renders as 409).
3. **Audit** critical mutations and sensitive reads inside the same transaction.
4. **Notifications/outbox** are emitted inside the transaction; they are delivered only after commit.
5. Validate with `Api::input` (it rejects unknown properties). Never pass request arrays to `create()`.
6. History is append-only (task/project events, attendance events, leave ledger, audit, approvals):
   corrections are new rows. Never hard-delete business records.
7. Organization boundary: models using `BelongsToOrganization` are filtered automatically; look up
   related ids through those models so cross-organization references fail.
8. Portable SQL only (tests run on SQLite, production on PostgreSQL): no `ILIKE`, JSON operators or
   vendor date functions. Use `whereRaw('LOWER(col) LIKE ?')`, `whereDate`, and filter JSON in PHP.
9. No `env()` outside `config/`. No floats for money. No secrets, SQL or stack traces in responses/logs.
10. Portal dates: compare/derive business dates with `Tz` in the organization timezone.

## Models

All models are in `app/Models` (generated; one per table in `database/migrations`). `->toApi()` returns
the camelCase API shape (nulls omitted). Read the migration for column names. JSON columns hold
API-shaped camelCase data. Key identifiers: `Task::OPEN_STATES`, `MediaAsset::PENDING_STATES`.

## Demo data and tests

`database/seeders/DemoSeeder.php` seeds the same organization as the portal mock, once per test process.
Each test runs in a rolled-back transaction, so mutate freely.

```php
class TaskLifecycleTest extends \Tests\TestCase
{
    public function test_assignee_can_start(): void
    {
        $task = $this->id('tsk-hero');                       // deterministic demo ids (see Demo::id)
        $this->as('ali')->postApi("/tasks/$task/transitions", ['action' => 'start'], $this->ifMatch(2))
            ->assertOk()->assertJsonPath('state', 'IN_PROGRESS');
        $this->assertApiError($this->as('fatima')->getApi("/tasks/$task"), 404, 'NOT_FOUND');
    }
}
```

Personas: `ayesha` owner, `bilal` admin, `sana` HR, `omar` payroll, `hamza` manager (Design + Video),
`zara` reviewer, `ali` `fatima` `usman` `hira` employees, `nadia` auditor (no employee record),
`kamran` suspended. Helpers: `as()`, `getApi/postApi/patchApi/putApi/deleteApi` (paths relative to `/v1`),
`ifMatch($version)`, `id('tsk-home')`, `emp('ali')`, `usr('ali')`, `assertApiError($r, 409, 'INVALID_TRANSITION')`,
`expireReauth()`, `reauthenticate()`, plus Laravel's `travelTo()`.

Write feature tests for every route: the happy path, each permission boundary (another employee, a
role without the capability), each invalid transition, and the acceptance criteria named in your brief.

### Running PHP (it is not on PATH in a fresh shell)

```bash
export PATH="/c/Users/Global Computers M/AppData/Local/Microsoft/WinGet/Packages/PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe:$PATH"
cd "/d/Programs/Full Stack/Legacy_Pixels/apps/api"
php -l app/Domain/Work/TaskTransitions.php          # syntax check
php artisan test tests/Feature/Work                 # run ONLY your folder
php artisan route:list --path=v1/tasks
```

Other domains are being written at the same time. Run only your own test folder; if a failure comes
from a file you do not own (another domain's route/controller mid-edit), wait a minute and retry —
do not fix or modify their files. Do not run `migrate:fresh` against `database/database.sqlite`,
do not start servers, and do not use git.

## Cross-domain touch points

- `daily_attendance` rows are the contract between Workforce (writes them via
  `App\Domain\Workforce\AttendanceSummaries`) and Performance / Payroll / reports (read them). Readers
  must create the rows they need in tests rather than depend on the seeder having materialized them.
- Optional outbox hints other domains may emit: `score.recompute {employeeId}` (Performance handles),
  `attendance.recompute {employeeId, from, to}` (Workforce handles). An event without a handler is
  retried and never breaks the emitting request.
- `MediaAsset.state === 'AVAILABLE'` is the only thing Work needs from Media to accept a submission.
- Device revocation and session revocation on suspension/offboarding: update `devices`/`tracking_sessions`
  directly and call `Sessions::revokeAllForUser()`.
