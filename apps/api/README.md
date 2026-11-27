# Legacy Pixels Workforce API (`apps/api`)

Authoritative backend for the Legacy Pixels Workforce Portal, built to *Technical specification 1.0*
(23 Oct 2026) with **Laravel 13 / PHP 8.4**. It serves the `/v1` API the portal (`apps/portal`) calls and
the ingestion API the Windows agent calls. It owns authentication, authorization, validation, state
transitions, audit and response filtering; the portal never touches the database or storage directly.

> The specification names NestJS. This implementation uses Laravel at the product owner's request;
> the contracts (routes, JSON, error envelope, headers, state machines) follow the specification.

## Quick start (local)

Requirements: PHP 8.3+ (extensions: `pdo_sqlite` or `pdo_pgsql`, `mbstring`, `openssl`, `intl`, `curl`,
`fileinfo`, `zip`, `bcmath`, `sodium`) and Composer.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed     # SQLite + the demo organization
php artisan serve --port=8000        # http://127.0.0.1:8000/v1/health
```

Run the portal against it (in `apps/portal/.env.local`):

```
NEXT_PUBLIC_API_MODE=http
NEXT_PUBLIC_API_BASE_URL=/v1
API_PROXY_TARGET=http://127.0.0.1:8000
```

`npm run dev` in `apps/portal`, open http://localhost:3000 and pick a person. The persona picker is the
API's **development sign-in** (`PORTAL_DEV_LOGIN`), which is impossible to enable when
`APP_ENV=production`; production uses OpenID Connect.

| Command | Purpose |
| --- | --- |
| `php artisan test` | Feature and unit tests (SQLite in memory, demo data seeded once per run) |
| `php artisan migrate:fresh --seed` | Rebuild the local database with the demo organization |
| `php artisan rbac:sync` | Copy the role → permission map (`config/rbac.php`) into the database |
| `php artisan portal:bootstrap-owner <email> "<name>"` | One-time creation of the organization and first owner |
| `php artisan openapi:generate` | Regenerate `docs/openapi.json` from routes, validation rules and models |
| `php artisan schedule:work` / `queue:work` | Scheduler and queue worker (see *Background work*) |

## Architecture

```
Browser -> TLS -> Next.js (/v1 proxy) -> Laravel API -> PostgreSQL
Agent   -> TLS -> /v1/agent/* (device credential)  -> PostgreSQL -> queue -> workers
Storage broker -> Google Drive API -> restricted Shared Drives   (or a local disk in development)
```

A modular monolith. Each domain has its controllers (`app/Http/Controllers/V1/<Domain>`), services
(`app/Domain/<Domain>`), route file (`routes/v1/{public,session,device}/<domain>.php`) and tests
(`tests/Feature/<Domain>`): Identity, Work, Media, Workforce, Monitoring, Performance, Payroll, People, Admin.
Shared building blocks live in `app/Support` and are described in [`docs/CONVENTIONS.md`](docs/CONVENTIONS.md).

| Concern | Where | Notes |
| --- | --- | --- |
| Sessions | `Support/Sessions`, `Middleware/AuthenticateSession` | Opaque token in a Secure, HttpOnly, SameSite cookie; only its hash is stored. 30 min idle, 12 h absolute, revoked on logout/deactivation. |
| CSRF | same middleware | Per-session synchronizer token (`csrf_token` cookie → `X-CSRF-Token` header) on unsafe methods. |
| OIDC | `Support/Oidc`, `Identity/AuthController` | Authorization code + PKCE; issuer, audience, signature, expiry and nonce verified; linked by provider subject, invite-only. |
| Authorization | `Support/Authz`, `config/rbac.php` | `action.resource:scope`, deny by default, organization/team/project/self scopes, effective-dated role assignments and explicit capability grants. |
| Tenant boundary | `Models/Concerns/BelongsToOrganization` | Every business query is filtered by `organization_id`; cross-organization ids are invisible. |
| Errors | `Support/ErrorRenderer` | `{code, message, fieldErrors, requestId, retryable}`; never SQL or stack traces. |
| Concurrency | `Support/Versioning` | `If-Match` integer versions → 409 `VERSION_CONFLICT` with the latest record. |
| Idempotency | `Middleware/Idempotency` | `Idempotency-Key` scoped to principal + route + payload hash, 24 h. |
| Audit | `Support/Audit` | Append-only events written in the same transaction, redacted before/after. |
| Outbox | `Support/Outbox` | State change and its follow-up work commit together; relayed with backoff, dead-lettered after 10 attempts. |
| Notifications | `Support/Notifier` | After commit, de-duplicated, preference- and quiet-hours-aware; mandatory notices always delivered. |
| Money | `Support/Money`, `Support/PayrollHash` | Decimal strings (brick/math), `numeric(18,4)` storage, half-up rounding; never floats. |
| Rate limits | `AppServiceProvider` | Separate limiters for API, sign-in, exports and agent ingestion. |

### Data model

`database/migrations` implements the specification's ERD (sections 20–22): identity, work, workforce,
monitoring, performance, payroll, assets, policies, notifications, audit, outbox and platform tables.
UUID primary keys are server-generated; timestamps are UTC with business dates stored separately;
durations are integer minutes; history tables are append-only. On PostgreSQL an extra migration adds
check constraints for states/ranges and triggers that forbid updating or deleting audit, task/project
event, leave-ledger and payroll-approval rows. Partial unique indexes guarantee one active output credit
per task baseline, one open tracking session per employee and one active custodian per asset.

### Background work

| Schedule | Command | Purpose |
| --- | --- | --- |
| every minute | `outbox:relay` | Deliver pending outbox events |
| hourly | `portal:prune` | Expired idempotency keys, old sessions, stale invitations |
| see `routes/schedules/*.php` | domain commands | Attendance recomputation, tracking reconciliation, score snapshots, media housekeeping, retention, export pruning |

Run `php artisan schedule:work` (or a cron entry for `schedule:run`) and at least one `queue:work`.
Redis is used for queues, rate limits and caches in production but is never the only store for payroll,
task state or monitoring evidence.

## Production

1. PostgreSQL with persistent storage or a managed service (`DB_CONNECTION=pgsql`), Redis for
   `QUEUE_CONNECTION` and `CACHE_STORE`, `APP_ENV=production`, `APP_DEBUG=false`.
2. `php artisan migrate --force && php artisan rbac:sync`, then
   `php artisan portal:bootstrap-owner owner@example.com "Owner Name"` once (it refuses to run again).
3. Configure OIDC (`OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET`, `OIDC_REDIRECT_URI` = portal origin +
   `/v1/auth/oidc/callback`, `OIDC_HOSTED_DOMAIN`). Enforce 2-Step Verification for owner, administrator,
   HR and payroll accounts in the Workspace admin console.
4. Media: `MEDIA_STORAGE_DRIVER=drive`, the Shared Drive ids and a service-account credential from a
   secret manager. The exact OAuth scope/role combination must be proven in the storage spike
   (specification sections 17–18) before go-live.
5. Deploy the portal with `NEXT_PUBLIC_API_MODE=http` and `API_PROXY_TARGET` pointing at this API so
   cookies stay first-party. Keep the API itself off the public internet where possible.
6. Approve the organization's policies (monitoring, attendance, leave, overtime, compensation,
   retention, scoring). Retention jobs stay blocked until a retention policy is approved.

`docker-compose.yml` at the repository root starts PostgreSQL, Redis, the API, a worker, the scheduler
and the portal (`docker compose --env-file .env.docker up --build`).

## What is deliberately not here

Out of scope per the specification: CRM, sales, invoicing, revenue or profitability; bank payment
initiation; tax or statutory payroll engines; mobile, macOS or Linux agents; keystroke, clipboard,
audio, webcam or continuous screen capture. No statutory rates, deduction limits, working-hour ceilings,
holidays or leave entitlements are hardcoded — they are configuration the owner must approve.
