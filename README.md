# Legacy Pixels Workforce Portal

Internal workforce portal: assigned work, reviewed deliverables, attendance, transparent authorized
activity tracking, HR records and owner-approved payroll. Built to *Technical specification 1.0*.

| Path | What | Stack |
| --- | --- | --- |
| [`apps/portal`](apps/portal) | Browser portal | Next.js 15, TypeScript, Tailwind, TanStack Query |
| [`apps/api`](apps/api) | Authoritative API, workers, scheduler | Laravel 13, PHP 8.4, PostgreSQL, Redis |
| `docker-compose.yml` | Local/staging stack | PostgreSQL 18, Redis 7, API, worker, scheduler, portal |

The portal runs in two modes:

- **mock** (default, what is deployed as the public demo): data is simulated in the browser.
- **http**: the portal talks to the Laravel API through its own `/v1` proxy.

## Run everything locally

```bash
npm install                 # installs the portal
npm run api:setup           # composer install, .env, app key, database + demo data
npm run api:serve           # API on http://127.0.0.1:8000
```

In a second terminal, create `apps/portal/.env.local`:

```
NEXT_PUBLIC_API_MODE=http
NEXT_PUBLIC_API_BASE_URL=/v1
API_PROXY_TARGET=http://127.0.0.1:8000
```

```bash
npm run dev                 # portal on http://localhost:3000
```

Tests: `npm test` (portal) and `npm run api:test` (API).

Not built yet: the Windows desktop agent (the API side it talks to exists), production Google Shared
Drive credentials and the operational handover items in specification sections 27–30.
