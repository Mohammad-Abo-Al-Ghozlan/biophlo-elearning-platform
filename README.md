# BIOPHLO E-learning Platform

BIOPHLO brings public course discovery, a learner dashboard, and an administration workspace into one platform. The React app can run in standalone demo mode or connect to the Laravel API backed by PostgreSQL.

[Frontend preview](https://biophlo.vercel.app/) · [Engineering docs](docs/README.md) · [Local release runbook](docs/LOCAL_RELEASE_PREPARATION.md) · [Implementation progress](docs/BACKEND_PROGRESS.md)

## Current status

| Area | What works today |
| --- | --- |
| Frontend | 136 prototype routes: 37 public, 27 learner, and 72 admin. Opt-in connected mode wires core public, learner and staff workflows; unconnected screens don't show mock results. |
| Backend | Laravel 13 on PHP 8.4, with a [PostgreSQL and API baseline](docs/BACKEND_BASELINE_F05.md), liveness/readiness checks, and separate runtime and migration roles. |
| Identity | [Learner signup, password recovery, staff MFA, one active session, and scoped admin access](docs/BACKEND_SECURITY_AND_RELEASE.md) work in connected mode; hosted acceptance is pending. |
| Content APIs | Public [taxonomy reads](docs/BACKEND_TAXONOMY_C01.md), published catalog and CMS, plus permission-checked courses, [prerequisites](docs/BACKEND_PREREQUISITES_L05.md), access grants, media, cohorts, badges and notifications. |
| Learning runtime | The demo embeds two Articulate Rise SCORM 2004 samples with browser-local progress. The connected player uses pinned server-side attempts; live provider acceptance is pending. |

## Run locally

### Frontend

From the repository root, using Node.js 24:

```bash
npm ci
npm run dev
```

Open [http://127.0.0.1:4173](http://127.0.0.1:4173), or the URL Vite prints. The prototype runs without Laravel or PostgreSQL.

To use the real APIs locally, run `VITE_BIOPHLO_API_MODE=true npm run dev` after [configuring the backend for the same browser origin](docs/LOCAL_RELEASE_PREPARATION.md#local-connected-mode).

### Backend

Use PHP 8.4, Composer 2, and PostgreSQL 17. First create a dedicated local database and set up its runtime and migration users using the [backend runbook](docs/BACKEND_DEVELOPMENT.md#local-setup-f02f03). No Supabase account is needed for local development.

```bash
cd backend
[ -f .env ] || cp .env.example .env
# Configure the local database credentials in .env before migrating.
composer install
# Generate a key only on first setup, when APP_KEY is empty.
php artisan key:generate
php artisan migrate --database=pgsql_migrations
php artisan serve --host=127.0.0.1 --port=8000
```

Try `GET /up` for liveness, `GET /api/v1/health/ready` for database readiness, or `GET /api/v1/taxonomies?type=subjects` for taxonomy data. For signup and sign-in, follow the [identity runbook](docs/BACKEND_IDENTITY_I01.md). The Vercel preview is the frontend, separate from this API.

## Checks and fixtures

```bash
# Frontend checks (requires Python 3.11+ for the SCORM tests).
npm run verify:frontend
node --test scripts/fixtures/foundation.test.mjs

# Backend checks.
cd backend
composer lint
composer analyse
composer test
```

From the root, `npm run seed:fixtures` prints synthetic JSON without writing to a database. Run the migration and privilege tests only against a [disposable PostgreSQL cluster](docs/BACKEND_DEVELOPMENT.md#match-ci-locally).

## Authors

Mohammad Abo Al Ghozlan and Somaya Al Minawi.
