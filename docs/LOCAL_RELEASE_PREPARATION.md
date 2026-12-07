# BIOPHLO local release preparation

This runbook covers the work that does not need a hosted Supabase project. Connected mode is opt-in; the existing Vercel demo is unchanged. No hosted database, production deployment, provider enrollment, or outgoing test email was created by this work.

| Gate | Ready without hosted Supabase | Separate sign-off |
| --- | --- | --- |
| T04 · Frontend integration | Same-origin React → Laravel → PostgreSQL flow, with real learner and staff actions. | Complete the remaining screen/action mapping and run browser and staging acceptance before replacing the demo. |
| T05 · Deployment | Connected release builder, separated migrator preflight, Nginx/PHP-FPM and scheduler templates, read-only smoke check. | Choose the host and verify its TLS, storage, mail, scanner, worker, secrets and connection limits against staging. |
| T06 · Restore | Synthetic schema, course releases, seed data and access boundaries restored and compared on PostgreSQL 17. | Rehearse an isolated hosted restore, including media and keys; agree real retention, RPO, and RTO. |
| T07/T08 · Handover and release prep | Operating checklist, stop conditions, rollback and reproducible evidence. | Owner acceptance, hosted readiness, and explicit go-live approval. |
| R01/R08 · SCORM | Package- and attempt-scoped contract checks, local replay/update/rollback tests, and a guarded live sandbox verifier. | Approved vendor app and exports; real iframe, cross-browser resume, connected updates and callback delivery. |
| Q07 · Email | Outbox test recipients, signed delivery/bounce verifier, local deduplication and suppression checks. | Approved Resend sender, key and reachable HTTPS signing endpoint. |

## Local connected mode

Install Node 24, PHP 8.4 and Composer 2, PostgreSQL 17 with `initdb`, `pg_ctl`, `psql`, `pg_dump` and `pg_restore` on `PATH`, and PHP's curl, mbstring, XML, zip and PDO PostgreSQL extensions. Use a non-root account for the disposable cluster scripts.

1. In `backend/`, follow the [dedicated PostgreSQL bootstrap](BACKEND_DEVELOPMENT.md#local-setup-f02f03). Keep the runtime and migration passwords in the ignored backend environment. Set `APP_URL=http://127.0.0.1:4173` and `SESSION_SECURE_COOKIE=false` for local HTTP only. Keep `BIOPHLO_RUNTIME_ENABLED` and `BIOPHLO_MAIL_ENABLED` off. Set `MAIL_MAILER=smtp` with a local mail catcher if you need to open verification/reset links. The default array transport does not send outside the app.
2. Run `composer install`, `php artisan key:generate` **on first setup only**, and `php artisan migrate --database=pgsql_migrations`. Optional `php artisan fixtures:seed-foundation` creates synthetic course fixtures with random throwaway passwords, not known demo logins. Register a synthetic learner in the UI and verify it through the local mail catcher. For first owner setup use the existing `identity:bootstrap-owner` command on a verified account with the migrator credential. Staff sign-in requires TOTP. Do not reuse developer fixtures or their credentials for staging or production.
3. Start Laravel: `php artisan serve --host=127.0.0.1 --port=8000`. From the repo root start Vite:

   ```bash
   npm ci
   VITE_BIOPHLO_API_MODE=true npm run dev
   ```

   Open `http://127.0.0.1:4173`. Use the exact IP and port, not `localhost`. Vite forwards the API, auth and health routes; the browser sees one origin. Omit the flag for the original demo. Use `BIOPHLO_LOCAL_API_TARGET` to change the loopback Laravel port. For `vite preview` the default frontend port is 4174; rebuild with the connected flag and also set Laravel's `APP_URL` to that origin before using auth.

4. To see scheduled work locally, run `php artisan schedule:work` separately. ClamAV is required before media and SCORM uploads can move out of quarantine. Never change production scanning to accept unscanned files.

### Connected coverage and limits

- **Public:** Published catalog and outline, signed PDF previews, resources and past papers, videos and FAQ, taxonomies, contact, and CMS sections. Published navigation, footer, logo and favicon are read from Laravel. An unpublished page is not populated from demo copy. There is no simulated newsletter signup.
- **Learner:** Registration, verification, recovery and sessions; profile, course access, outline, fullscreen player entry, progress and attempts, badge images and rewards, inbox, settings, saved references, Q&A, messages and support. Runtime disabled is shown as unavailable. No browser-local score or completion is treated as authoritative.
- **Staff:** TOTP and recovery, draft course and lesson creation, publication and draft-outline preview, access grants, SCORM package and release controls, badge and reward setup, core settings, structured page/menu drafts, media, directory/status, support, reports, exports and enrollment import. Some management pages are read-only. Full route-level parity, client-side SEO presentation, translations, commerce/certificates and remaining unconnected editors are not part of this cutover candidate.

### Rehearsal commands

```bash
npm run verify:frontend
cd backend
composer lint
composer analyse
composer test
bash scripts/verify-connected.sh
bash scripts/rehearse-restore.sh
```

The last two scripts create their own loopback cluster and randomized credentials, disable paid providers, and clean up only their temporary lab. Use `BIOPHLO_BROWSER_PG_PORT` or `BIOPHLO_DRILL_PORT` if the dedicated test ports are in use. The HTTP check requires Vite port 4173 and Laravel port 8000 to be free. It uses separate cookie jars and real HTTP requests, not a browser rendering audit. Set `BIOPHLO_LAB_KEEP=1` only to retain disposable logs or the dump for inspection. Run `scripts/verify-postgres.sh` against a [different fresh disposable `biophlo_ci` cluster](BACKEND_DEVELOPMENT.md#match-ci-locally) for the full API and role suite.

The backup rehearsal takes a custom-format archive of the `biophlo` schema, restores it transactionally into a fresh database in the lab cluster, and checks migrations, fixture counts, the release snapshot digest, and least-privilege reads. It is a schema/data rehearsal; PostgreSQL login roles, app encryption keys, media and provider records require a coordinated recovery plan. The fixture duration is not a production recovery target.

## Release handover checklist

- [ ] **Build and review.** From a reviewed commit run `bash ops/build-release.sh /absolute/new-output-directory <git-ref>`. Check `sha256sum -c SHA256SUMS` inside that directory. The bundle contains the connected SPA and production PHP dependencies without either environment file, a demo SCORM tree or development dependencies. Record the revision and checksum. Do not reuse the standalone Vercel build as an authenticated production app.
- [ ] **Stage the host.** Deploy distinct frontend artifacts under `/srv/biophlo/current/frontend` and the backend under `/srv/biophlo/current/backend`. Adapt `ops/nginx/` (log format goes in `http` context; Laravel snippet is included only in its locations), `ops/php-fpm.conf.example`, and `ops/systemd/`. Set exact TLS hostname and paths; validate with `nginx -t`, PHP-FPM config test, and `systemd-analyze verify` on the target before starting services. The PHP master is dedicated to BIOPHLO. Mount persistent storage outside the release tree, give the service user only the write paths it needs (Laravel `storage` and `bootstrap/cache`), and configure the dedicated S3 buckets and ClamAV signature updates before accepting uploads.
- [ ] **Separate secrets and deadlines.** Use the backend host secret store or its root-readable `/etc/biophlo/runtime.env`; never add real env files, migration passwords, signing keys, or provider secrets to Git or `VITE_*`. Keep `APP_DEBUG=false`, same-origin `APP_URL`, exact proxy boundaries, `verify-full` database TLS with trusted CA, secure session cookies and distinct environment keys. Limit worker/API concurrency to the DB budget. Keep verification and download tokens, credentials, and raw callback payloads out of logs. The access-log template omits query strings, auth and cookies; check error logging and retention on the actual host too.
- [ ] **Migrate in a one-off job.** Apply the approved [hosted role bootstrap](BACKEND_DEVELOPMENT.md#hosted-supabase-handoff-f02) first. Run `bash ops/migrate-hosted.sh` only in the approved staging/release job, with `BIOPHLO_ALLOW_HOSTED_MIGRATION=1`, the migrator secret and no runtime password or config cache. Verify runtime-only `php artisan ops:preflight` after migration. Do not run destructive smoke SQL on a shared host.
- [ ] **Check workers and ingress.** Enable `biophlo-php.service` and `biophlo-scheduler.timer`. Run `bash ops/smoke.sh https://<approved-origin>` and verify role denial, sign-in and MFA, unpublished content visibility, private download, learner access/revocation, scoped reports and upload rejection. `/up` is process liveness, `/api/v1/health/ready` checks the database, and `/api/v1/health/scheduler` checks a recent tick. A tick is not evidence that any particular job succeeded; inspect queue health, failures and age separately.
- [ ] **Recover and agree limits.** Confirm backup retention, encrypted off-host recovery for database and private media, app-key recovery, ownership and alerts. Restore to a separately bootstrapped target, then run role/collection checks and compare data and media samples. Record actual recovery time and data loss, with no credentials or user data in the log.
- [ ] **Review sign-off.** Mohammad and Somaya record the staging results. Ola reviews the student and admin flows, real provider/privacy and cost, and approves the release window. Use the [owner walkthrough](ADMIN_OWNER_HANDBOOK_T07.md) and [acceptance log](T07_UAT_LOG.md). Stage provider-dependent features off until their individual gates pass.
- [ ] **Rollback plan.** Retain the previous verified release and its configuration. If critical auth, authorization, callback or restore checks fail, stop promotion; disable affected features and revert the app artifact **only if** the migrated schema still supports it. If not, use an approved forward fix or isolated restore plan; do not blindly reverse data migrations or overwrite the production database. Reload PHP-FPM after changing releases so it does not serve stale PHP/OPcache; re-run smoke and record the decision.

## R01/R08 · Approved SCORM sandbox

Requires Ola's permission to use specific exports, a separate SCORM Cloud application and cost approval. No hosted Supabase is necessary: use fresh local `biophlo_dev` bound to `127.0.0.1`. Configure `BIOPHLO_PROVIDER_SANDBOX=true`, `BIOPHLO_RUNTIME_ENABLED=true`, the app credentials, separate postback Basic credentials, and `APP_URL` at the approved HTTPS ingress. Expose only the authorized integration callbacks to the provider; restrict portal/administration to the test team. Do not expose the local dev server, database or logs. Use synthetic verified learners with `@biophlo.example.test` in this isolated environment.

1. Queue only approved SCORM 2004 4th-edition ZIPs: standard single-lesson **Cobots** and multi-lesson **Digital Citizenship**, plus an approved quiz-tracked variant. Scan, run `php artisan learning:work`, confirm `ready`, then select the package for its published release. Each new standard archive has an immutable package identity; a Rise edit does not create a new BIOPHLO listing.
2. Launch in the student dashboard. Confirm embedded fullscreen and return; pause at a reproducible checkpoint, sign out, sign in in a fresh browser/profile, and resume from the same attempt. Include a later lesson in the multi-lesson sample. Observe mobile and stricter third-party-cookie settings. Do not relax iframe origin/CSP restrictions to hide a failure.
3. Complete both samples, take a passing and failing graded attempt, and compare the exact expected fields. With the sandbox attempt UUID from the staff Attempts report run, for example:

   ```bash
   php artisan sandbox:scorm-check "$attempt_uuid" --confirm-sandbox \
     --completion=completed --success=not-reported --score=not-reported --require-postback
   ```

   Set expected values to match that export's tracking settings. The verifier fetches results with app credentials, checks pinned registration/package/version/pseudonym, and prints only normalized metrics and the accepted callback count. Unreported scores are not zero. The command does not itself prove where the player resumed; observe that in the browser.
4. Replace a standard package selection with a new approved export. Check that a fresh enrollment launches the new selection while an existing attempt resumes the old selection. Re-select the previous package and test both new and already-pinned attempts. For a **connected** package separately, publish a content-only change in Rise and observe it without re-upload; then test structural changes against a synthetic enrollment. Record whether resume survives and what the reset switch does. A live content update is not a new BIOPHLO release, guaranteed automatic catalog integration, or proof of a frozen course snapshot.
5. Record sample/version, expected vs. actual completion, success, nullable score, bookmark, fullscreen and signed/credentialed callback results in a redacted log. Never save reusable links, IDs tied to real learners, packages or raw provider data in Git. Remove sandbox access and disable unused toggles after acceptance. See the [R01 spike](SCORM_RUNTIME_SPIKE.md) and [SCORM Cloud postbacks](https://cloud.scorm.com/docs/v2/guides/postback/).

## Q07 · Approved Resend delivery and bounce sandbox

Use a **fresh** dedicated loopback PostgreSQL sandbox and approved sender/domain with a limited sending key. Enable `BIOPHLO_PROVIDER_SANDBOX=true` and `BIOPHLO_MAIL_ENABLED=true`. Configure the verified From address and `RESEND_WEBHOOK_SECRET` for `POST /api/v1/integrations/mail/events` on the approved HTTPS origin. Subscribe it to `email.delivered` and `email.bounced`. Do not reuse a database containing user mail jobs, point a provider at a public dev server, or test with a real student address.

```bash
php artisan sandbox:mail-queue --confirm-sandbox
php artisan mail:deliver-outbox
php artisan sandbox:mail-check "$delivered_outbox_uuid" "$bounced_outbox_uuid"
```

Use the two **outbox** UUIDs printed by the first command. Only Resend's [designated test recipients](https://resend.com/docs/dashboard/emails/send-test-emails) are queued. Allow asynchronous webhook delivery and re-run `mail-check` until both signed events appear or record the failure. A 2xx send acceptance is not proof of delivery. A previously bounced recipient is suppressed in this database, so start a new isolated lab for a fresh provider bounce test. The local regression covers invalid-signature rejection, replay deduplication, suppression and deletion of secret-bearing outbox content; actual signed provider delivery is a separate acceptance check.
