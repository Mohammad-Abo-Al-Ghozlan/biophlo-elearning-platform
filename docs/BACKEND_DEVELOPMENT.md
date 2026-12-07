# Backend development and release runbook

## Local setup (F02/F03)

Requirements: PHP 8.4 with PDO PostgreSQL, mbstring, XML and curl; Composer 2; PostgreSQL 17 server/client; Node 24 and Python 3.11+ for the repo checks. Use Bash (WSL is suitable on Windows).

1. Start a **dedicated** local PostgreSQL 17 cluster (native or Docker, bound only to loopback). Create an empty `biophlo_dev` database with an admin account. Run the one-time bootstrap as its owner. Never run it in a shared DB or against a hosted/production DB for a local test.

   ```bash
   cd backend
   psql -h 127.0.0.1 -U postgres -d biophlo_dev -W -f database/bootstrap/roles.sql
   psql -h 127.0.0.1 -U postgres -d biophlo_dev -W -c '\password biophlo_runtime'
   psql -h 127.0.0.1 -U postgres -d biophlo_dev -W -c '\password biophlo_migrator'
   ```

   Adjust the admin role and port to your **local** cluster. Assign distinct passwords. The checked-in SQL creates logins without passwords; don't put passwords in SQL variables or command arguments. Use a single fresh cluster for this setup so role names won't collide.

2. Copy the example, set the local port and credentials in the ignored `.env`, and run:

   ```bash
   cp .env.example .env
   # Set credentials in .env before running the migration.
   composer install
   php artisan key:generate
   php artisan migrate --database=pgsql_migrations --force
   php artisan serve --host=127.0.0.1 --port=8000
   ```

   `GET http://127.0.0.1:8000/up` is independent of PostgreSQL. `GET http://127.0.0.1:8000/api/v1/health/ready` returns `200 {"status":"ok"}` with the migrated runtime login and `503 {"status":"unavailable"}` if it cannot read the marker. For a deployed process, give it only the runtime credential; local setup may retain both credentials in the ignored local file for convenience. Start the frontend from the repo root with `npm ci` and `npm run dev` for demo mode, or use the [connected development and release runbook](LOCAL_RELEASE_PREPARATION.md#local-connected-mode) to proxy auth and API calls to Laravel.

### Match CI locally

From the repo root:

```bash
npm ci --no-audit
npm run verify:frontend
cd backend
composer validate --strict
composer install --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
composer audit --locked --abandoned=fail
composer lint
composer analyse
composer test
```

For the migration/privilege suite, start a **second fresh disposable cluster** with an empty database named `biophlo_ci`; set `PGUSER` and `PGPASSWORD` to its administrator (inject the password locally; never paste it into the command or Git). Use the actual local port:

```bash
BIOPHLO_DISPOSABLE_DB=1 DB_HOST=127.0.0.1 DB_PORT=54329 DB_DATABASE=biophlo_ci \
  bash scripts/verify-postgres.sh
```

The harness creates fresh logins with generated passwords, migrates twice, and asserts readiness and permission denial in rollback-only test transactions. It refuses non-loopback hosts, a different database name, or a missing disposability flag. Never point test code at a real project. For a TLS-specific run, configure the test server with a trusted IP-SAN certificate for `127.0.0.1`, and export `DB_SSLMODE=verify-full` and `DB_SSLROOTCERT=/path/to/test-ca.pem`. The PostgreSQL suite then also checks the connection actually used TLS.

## Hosted Supabase handoff (F02)

Provision separate dev/staging/prod projects **before** deployment. Record tenant, region, PostgreSQL major, pooler mode, backup/restore owner and connection budget; do not reuse projects, service keys or storage credentials across environments. Use a direct 5432 TLS connection when reachable and the **session** pooler on 5432 if IPv4 compatibility is needed. For the session pooler use the documented `biophlo_runtime.<project-ref>` / `biophlo_migrator.<project-ref>` usernames. Confirm both actually map to the expected SQL users, not to `postgres`.

1. As the project DB owner, review [the bootstrap SQL](../backend/database/bootstrap/roles.sql) on a new non-production project. Never run it on a shared existing database. Bootstrap roles and set their passwords using a trusted psql connection with `sslmode=verify-full`. Keep `biophlo` out of Supabase's exposed schemas; if the project does not use the Data API, disable it. Do not use Supabase Auth for application users.
2. Mount the applicable provider CA for the connection endpoint; set `DB_SSLMODE=verify-full`, `DB_SSLROOTCERT`, `APP_ENV=production` (or `staging`), and `APP_DEBUG=false`. Use a bounded OS `PGCONNECT_TIMEOUT`. Run `php artisan migrate --database=pgsql_migrations --force --no-interaction` in a one-off release job with **only** its designated secrets. Neither the migration credential nor an env/config cache containing it belongs in the runtime image. Build Laravel's config cache in the deployed runtime with secrets injected if you use caching.
3. Start API and probe readiness from ingress using runtime credentials. Point the PHP server document root at `backend/public`; never serve the backend project root. Check TLS, connection count, default grants, role separation, and rollback/backup strategy before opening traffic. For this marker migration, rollback removes readiness until reapplied; coordinate with whichever deployment is live. Fail the staging promotion if `biophlo_runtime` owns tables/schema or if the hosted DB enforces different grants. Do not run destructive smoke SQL against staging/production; use read-only privilege checks there.

## Turn on main protection (F03)

Workflow: [BIOPHLO quality](../.github/workflows/quality.yml). Exact required check names: **BIOPHLO Frontend** and **BIOPHLO Backend** (select the GitHub Actions source where offered). No PR job receives hosted Supabase, SCORM, or production deployment credentials.

After both jobs report once on GitHub, a repository administrator enables a ruleset targeting `main` or equivalent branch protection with:

- Require a PR with one independent approval, dismiss approvals after new commits, and require resolved conversations.
- Require both named status checks, from GitHub Actions, and an up-to-date branch. If the repo later enables merge queue, add `merge_group` to the workflow first.
- Block force pushes and deletion. Apply rules to administrators, with no routine bypass. Verify plan availability on this private repository.
- Validate with a disposable PR that deliberately fails one job, confirm it cannot merge, then fix it and confirm green checks plus peer approval allow merge. Record evidence in the progress log. Do not weaken checks to get an emergency merge through.

The GitHub connection used for initial work could not access branch-protection settings. Required checks are **configured in code, not confirmed enforced on GitHub**. See [GitHub's protected branch guide](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches).

References: [Laravel support windows](https://laravel.com/docs/13.x/releases), [Supabase connection modes](https://supabase.com/docs/guides/database/connecting-to-postgres), [Supabase custom roles on shared pooler](https://supabase.com/kb/troubleshooting/tenant-or-user-not-found).
