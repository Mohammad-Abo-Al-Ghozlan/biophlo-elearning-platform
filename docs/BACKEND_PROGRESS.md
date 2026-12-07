# BIOPHLO backend progress

## 3 December 2026 — F01, F02, F03, R01

**Date:** 3 December 2026 · **Implementer:** Mohammad Abo Al Ghozlan · **Peer review:** Somaya Al Minawi, pending

**Work branch:** `feat/backend-foundation`, based on `main` at `005bbff`. See the [system design and decisions](BACKEND_FOUNDATION_DESIGN.md) first. This log separates completed repository work from environment verification and approval.

| Item | Implemented / verified | Still needed to close the gate |
|---|---|---|
| **F01 · Architecture and scope** | Recorded six decisions covering repository layout, Laravel-owned identity and permissions, manual entitlement expiry, badges vs. certificates, and the runtime boundary. Reconciled the earlier Supabase Auth integration plan so it no longer proposes a competing source of identity. | Somaya reviews the contracts. Ola confirms expiry/preview, instructor scope, certificate deferral and provider policy before the dependent tasks ship. |
| **F02 · Laravel/Supabase foundation** | Bootstrapped Laravel 13 / PHP 8.4 in `backend/` with liveness and a database-aware readiness endpoint. Added private PostgreSQL schema, named runtime/migrator roles, a minimal reversible baseline migration, `verify-full` TLS policy, and ignored env/credential configuration. Verified locally with PostgreSQL 17.12. | Mohammad provisions separate Supabase environments and verifies their grants, direct/session pooler and TLS on staging before promotion. No hosted database was provisioned or mutated. |
| **F03 · Git and CI** | Added two GitHub Actions jobs, the PR template, and local parity commands. Fixed compatible npm dependency versions flagged by the audit without changing package ranges. Validated workflow syntax and ran both sets of checks locally. | Push for peer review. A repo admin must enable `main` protection after checks appear and demonstrate that a failing PR cannot merge. Repo connector did not have access to the protection settings; hosted CI hasn't run for this branch. |
| **R01 · SCORM feasibility** | Compared managed providers, inspected both actual Rise manifests, tested synthetic single-/multi-lesson resume and score/completion behavior, and documented the exact demo resume bug fixed. Added a sanitized evidence reader and repeatable sandbox acceptance plan. | Ola approves sandbox use of the packages, vendor/cost/region; Mohammad runs real launch/resume/completion, graded and callback tests with both packages. **Managed runtime feasibility is not yet signed off.** |

## Verification evidence

| Check | Outcome |
|---|---|
| `npm run verify:frontend` | Passed. 136 routes verified; TypeScript, ESLint and Vite build passed. Runtime suite: 4 Node tests and 5 Python tests passed. npm audit reported zero vulnerabilities after the lockfile fixes. |
| Composer validate/install/platform checks, audit, PHP lint/Pint, Larastan and `composer test` | Passed with PHP 8.4.28. 11 PHPUnit tests / 22 assertions. Composer reported no security advisories. |
| Fresh PostgreSQL bootstrap and migration | Passed on two disposable PostgreSQL 17.12 clusters: one over certificate-verified TLS, one using a non-superuser DB owner with `CREATEROLE` and the local CI connection mode. Second migration run was a no-op. The TLS suite verified the actual backend used TLS. |
| Runtime privilege and readiness checks | 8 PostgreSQL tests per cluster. Runtime login read the health marker; PostgreSQL rejected creating tables in either schema, creating or dropping a schema, reading the migration ledger, deleting the health marker, and `SET ROLE biophlo_migrator`. Failed readiness returns a generic 503; process liveness is independent. |
| Workflow / repo hygiene | `actionlint`, shell syntax check, and Git whitespace checks passed. Examples are blank where real secrets belong. No supplied ZIP, credential, raw vendor payload, learner data, or generated dependency tree was added. |
| SCORM samples | Both ZIPs identify as 2004 4th Edition with one manifest SCO and a hosted Rise launcher reference. The local course-shaped traces passed; no private package was uploaded or executed against a provider. See the [R01 evidence and sandbox plan](SCORM_RUNTIME_SPIKE.md). |

## Handoff

1. **Somaya:** Review F01 decisions, the bootstrap privileges, and the two quality jobs; continue F04 frontend contract inventory without treating mock actions as backend behavior.
2. **Mohammad / repository administrator:** Run GitHub CI and activate [required checks and review on `main`](BACKEND_DEVELOPMENT.md#turn-on-main-protection-f03); verify a failed PR is blocked.
3. **Mohammad / project owner:** Provision isolated Supabase projects and check the staged TLS/role rollout. F05 is next after F02 and Somaya's F04 audit; do not start product migrations from screen mocks alone.
4. **Ola and Mohammad:** Approve a synthetic, isolated provider sandbox and finish R01 evidence before R02/R04 provider coupling or real learner data.

No app-auth rollout, billing, public certificate verification, production package ingestion, or external deployment is implied by this work.

## 4 December 2026 — C01 taxonomy CRUD

**Implemented by:** Mohammad Abo Al Ghozlan (picked up from Somaya) · **Branch:** `feat/c01-taxonomies`, based on the local backend foundation at `d2bddc6`.

Implemented ordered, paginated public reads and capability-gated admin CRUD for subjects, categories, curricula, exam boards, grades, and levels. PostgreSQL enforces type-scoped slug uniqueness, including for archived entries. Archive hides entries from public lists; a restrictive consumer FK prevents deleting a referenced entry and the API returns 409 without removing the reference.

- `composer lint`, `composer analyse`, and `composer test` passed (17 tests); unauthorized admin routes and missing grants fail closed.
- The PostgreSQL 17.12 suite passed in both local and certificate-verified TLS modes (15 tests each). It exercised all six types, stable pagination, duplicate slugs, archive visibility, cross-type ID rejection, runtime privilege restrictions, and actual referenced-delete rejection. The C01 migration also rolled back and reapplied successfully on the disposable TLS database.
- `npm run verify:frontend` passed. No frontend wiring or hosted rollout was performed.

Before release, review the [C01 contract](BACKEND_TAXONOMY_C01.md) against F05 and wire real admin authentication and authorization (I01/I05). Future course and resource schemas must use restrictive taxonomy foreign keys; the FK in this task's tests is not a shipped course or resource schema.

## 4 December 2026 — F05 database/API baseline and I01 learner identity

**Owner:** Mohammad Abo Al Ghozlan · **Reviewer:** Somaya Al Minawi, pending · **Branch:** `feat/f05-i01-foundation`, based on `main` at `dbb2192`.

| Task | Implemented and verified locally | Still needed |
| --- | --- | --- |
| **F05 · Database and API baseline** | Added the [ERDs, constraints, retention rules, and migration ownership](BACKEND_BASELINE_F05.md), identity/session/cache migrations, the [OpenAPI base](API_BASELINE.openapi.json), and per-response request IDs. Existing module payloads and migrations remain compatible. | Somaya reviews constraints and the API contract; validate runtime grants and TLS on isolated Supabase staging before promotion. |
| **I01 · Authoritative identity** | Added [Fortify/Sanctum learner signup, sign-in, verification, current identity, and sign-out](BACKEND_IDENTITY_I01.md). Runtime role assignment is limited to learners in PostgreSQL. Existing learner inbox access requires an active, verified account; admin capability gates stay closed by default. | Review auth and the same-origin deployment boundary, verify real mail delivery on staging, and wire up the frontend after the remaining identity policies are in place. |

Verification: 68 backend tests without PostgreSQL and 45 tests against disposable PostgreSQL 17 passed. Fresh migration, repeat migration, and rollback/reapply of the two new migrations passed. The PostgreSQL suite verified invalid record rejection, generic login failures, role limits, session rotation/revocation, verified inbox access, and cookie flags. A local HTTP smoke test returned 419 without a CSRF token and confirmed registration, login, sign-out, and the unverified identity gate. PHP lint/Pint, Larastan, OpenAPI lint, the 136-route frontend build and runtime checks, and the fixture tests all passed.

**Next for Mohammad:** I05 (permission policies and ownership checks) is the priority because it unblocks L03 course publication. I02 (verification/reset hardening) and I03 (MFA and recovery codes) can proceed independently; I04 (one active session) follows I03. No deployment or hosted database change was made.

F05/I01 was merged through [PR #15](https://github.com/Mohammad-Abo-Al-Ghozlan/biophlo-elearning-platform/pull/15) at `8f8c98d` after both GitHub quality jobs passed.

## 4 December 2026 — L05 course prerequisites

**Owner:** Mohammad Abo Al Ghozlan · **Reviewer:** Somaya Al Minawi, pending · **Branch:** `feat/l05-course-prerequisites`.

Implemented the [versioned prerequisite graph and its admin API](BACKEND_PREREQUISITES_L05.md). PostgreSQL serializes graph updates, and the API rejects stale, self-referential, and cyclic edits. Per-learner exceptions require a separate scoped permission, apply to one course and prerequisite version, and are recorded with the actor and reason in an append-only audit table.

Verified 69 backend tests without PostgreSQL and 51 tests against disposable PostgreSQL 17, including graph concurrency, authoritative completion checks, override scope and revocation, and database enforcement of append-only audit history. Fresh migration, repeat migration, and rollback/reapply passed. Frontend regression checks passed without UI changes.

**Still pending:** I05 policies for the new admin capabilities, L03 immutable release snapshots, and launch wiring to trusted completion evidence. The guard denies unmet prerequisites, but the current prototype player does not use it. No hosted backend or database changes were made.

## I02–I05, L03, C04 and T01 — identity and release backend

Work branch: `feat/identity-publication-storage`, based on `main` after [L05 / PR #16](https://github.com/Mohammad-Abo-Al-Ghozlan/biophlo-elearning-platform/pull/16). See the [design, API and rollout runbook](BACKEND_SECURITY_AND_RELEASE.md).

| Task | Repository implementation |
| --- | --- |
| I02 | Expiring, one-use verification/reset tokens, generic recovery responses, and session revocation with a fixed security notice. |
| I03 | Mandatory staff TOTP, learner opt-in, replay checks, and single-use recovery codes. |
| I04 | PostgreSQL-backed active pointer, rotation and revocation on logout, reset, and suspension. |
| I05 | Persisted roles and permissions, course assignment scoping, and last-owner protection. |
| L03 | Validated publication workflow, scheduled release command, immutable snapshots including L05 prerequisites. |
| C04 | Expiring upload intents, signature validation, separate storage, scan quarantine and account-bound downloads. |
| T01 | Exact origin and trusted proxy boundaries, HTTPS and secure headers, CSRF, rates and redacted failures. |

Local evidence: 71 PHP tests without PostgreSQL and 60 with disposable PostgreSQL, plus frontend checks and static analysis. Fresh migration, repeat migration and rollback/reapply passed. In a two-server loopback HTTP test, missing CSRF returned 419, an untrusted origin returned 403, and two simultaneous sign-ins left exactly one authorized browser.

I05 and L03 now supply the authorization and publication boundaries needed by L05. Production still requires hosted SMTP/storage/scan and proxy checks, frontend integration, scheduler configuration, and the separate learner launch and entitlement work. No hosted database or bucket was modified.

## 7 December 2026 — Work that does not require hosted Supabase

Branch: `feat/local-release-preparation`, based on `main` at `9970d0e` ([PR #20](https://github.com/Mohammad-Abo-Al-Ghozlan/biophlo-elearning-platform/pull/20)). See the [local release preparation runbook](LOCAL_RELEASE_PREPARATION.md).

| Item | Local evidence | Outstanding acceptance |
| --- | --- | --- |
| T04 | Opt-in connected React app. HTTP checks exercise real staff MFA, course and CMS publication, access grants, learner outlines, single-session revocation and support privacy. The demo remains the default; unmapped actions do not simulate writes in connected mode. | Remaining route-level parity and hosted browser approval. |
| T05 / T07–T08 prep | Added connected release build, host/scheduler templates, read-only preflight and smoke, and the handover and rollback checklist. Verified release checksum and exclusions, and tested the packaged SPA/API through Nginx TLS and PHP-FPM over loopback TCP. | Target host validation (including the production Unix socket and service units), owner acceptance, and release approval. |
| T06 | PostgreSQL 17.12 lab restored 27 migrations, one seeded published course/release, two taxonomies, and six synthetic accounts. Release digest and restored role assertions matched. | Hosted restore including storage and key recovery; owner-confirmed targets. |
| R01/R08 | Local SCORM traces and regression tests for completion, authenticated reconciliation and stable attempt/package binding after update and rollback. Guarded sandbox verifier plus live test protocol. | Real provider playback/fullscreen, cross-browser resume, connected Rise updates and vendor callbacks. |
| Q07 | Local fakes verified the outbox, signature rejection, delivery and bounce, replay deduplication and suppression. Guarded command checks for the actual signed delivery results. | Delivery and bounce from the approved Resend sandbox. |

Verification: 74 backend tests plus 96 PostgreSQL tests; type checking, lint, route inventory, local SCORM/client tests and Vite build passed. No hosted project, provider credentials, learner data, or remote deployment was used.
