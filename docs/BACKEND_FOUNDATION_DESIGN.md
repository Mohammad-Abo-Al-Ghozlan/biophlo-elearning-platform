# BIOPHLO backend foundation — F01, F02, F03, R01

Working baseline for implementation; reviewer: Somaya Al Minawi. Accountable: Mohammad Abo Al Ghozlan. Source of scope: [Backend Engineering Handbook](Biophlo_Backend_Engineering_Handbook.pdf), pp. 3–9, 11 (F01–F03), 22 (R01). This document records engineering decisions; it is not a customer sign-off.

## System design

```mermaid
flowchart TD
    SPA["React SPA · unchanged UI"] --> API["Laravel API · identity and policy boundary"]
    API --> DB["Supabase PostgreSQL · private biophlo schema"]
    API --> Storage["Supabase private storage · later"]
    API --> Runtime["Managed learning runtime · later"]
    Runtime --> Inbox["Authenticated event inbox · later"]
    Inbox --> DB
    Release["Migration job · separate login"] --> DB
```

**This change ships the Laravel process, service health endpoints, DB ownership/bootstrap, CI, and runtime spike only.** The SPA remains a prototype and does not call the API. Hosted project provisioning and policy activation are pending operator access; this branch supplies their setup and verification steps. Storage implementation, auth endpoints, product migrations, workers, managed runtime launch, and ingestion are downstream. Preview and production tests never share data or credentials.

## F01 — Architecture decisions

| ADR | Decision | Rationale / boundary |
|---|---|---|
| F01-001 · Repo and hosting | Keep the Vercel React/Vite project at root; add a separate Laravel 13 / PHP 8.4 service in `backend/`. Keep GitHub as the repository and Laravel migrations as the single schema history. | No React redesign, Inertia migration, or PHP running through the Vercel SPA rewrite. Build/deploy independently. Environments: local, hosted development if needed, staging, production. Use same-origin reverse proxy or approved sibling domains in production (not wildcard credentialed CORS). |
| F01-002 · Identity | **Laravel alone owns identity and authorization.** Design for Argon2id, email verification, Fortify TOTP/recovery, Sanctum first-party session cookies, CSRF and a server-side one-active-session register. Do not configure Supabase Auth or trust browser JWTs. | Supersedes the earlier proposed Supabase Auth design. Finalizing a verified MFA login rotates the session, replaces the active session in a transaction, and invalidates the previous session on its next protected request. Revocation, recovery and privileged re-checks belong to I01–I09, not to the health skeleton. |
| F01-003 · Permissions | Deny by default; permissions are server-owned. Learner: own records and active grants. Instructor: assigned course/workspace only, no role delegation. Content/support staff: only explicit functions. Admin: explicitly authorized management actions; security and provider settings use separate permissions. Workers receive IDs and reload authoritative state. | Route prefixes and the demo role switcher grant no permissions. No unaudited impersonation. Permission matrices and ownership checks get peer review before exposure. |
| F01-004 · Entitlements | Manual grants replace paid access in this phase. Proposed baseline: six calendar months from activation with no month overflow; UTC instants; start inclusive, end exclusive; revocation wins. A purpose-built preview may expose the first approved lesson, not the paid package. | Proposed policy only; confirm calendar/timezone and preview rules before L04/L07/L08. No checkout, invoices, payment analytics or monetary rewards; no reliance on mock lifetime defaults. |
| F01-005 · Achievements | Badge definitions, awards and approved non-monetary rewards are in scope later; formal certificate issuance/revocation/verification is **deferred by default**. | Avoid treating the existing badges/certificate routes as evidence of implementation. Ola must approve A04 before implementation or public verification. |
| F01-006 · Managed runtime | Shortlist SCORM Cloud first for the sandbox; Rustici Engine (managed hosted) is the fallback if contractual or technical requirements fail. Use standard SCORM 2004 4th-edition ZIPs for production version pinning. Consider connected exports only as a separately approved mode. | The current same-origin browser shim is not a production LMS or authoritative learning record. xAPI/cmi5 remain optional pending package-specific verification. See [R01 runbook and ADR](SCORM_RUNTIME_SPIKE.md). |

### Open decisions and release gates

| Decision | Owner | Required before |
|---|---|---|
| Confirm architecture/identity ADR with reviewer; record domain/proxy and email-provider decision. | Mohammad with Somaya; Ola confirms external product constraints | Auth contract sign-off (F05/I01) |
| Approve expiry semantics, manual-grant exceptions, preview audience and first lesson availability. | Ola; Mohammad turns approval into contract | Entitlements, previews and launches (L04/L07/L08) |
| Approve assigned instructor workspace/permissions and formal certificate deferral or scope. | Ola with Mohammad | Instructor policies and A04 |
| Approve provider, regions/subprocessors (learner data **and** connected assets), DPA/retention/export, cost cap, iframe/revocation and version policy. | Ola (commercial/privacy go/no-go), Mohammad (technical acceptance) | Provider coupling (R02/R04/R05) or real learner data |
| Provision dedicated Supabase projects and confirm private schema, TLS and connection limit; activate CI enforcement. | Mohammad / repo and project administrators | First staging deployment or protected merge, respectively |

## F02 — Database and health contract

| Identity | Use | Grants |
|---|---|---|
| Project administration login | One-time bootstrap in each dedicated DB; never deployed in Laravel | Creates two named logins and the private schema; sets independent passwords |
| `biophlo_migrator` | Provisioned release job and local migrations only | Owns `biophlo` + Laravel migration history and objects, no DB/role creation, no admin or cross-environment access |
| `biophlo_runtime` | API and future bounded workers | Schema USAGE and per-object grants only; initial health marker is SELECT-only; cannot create/drop application schema or inspect the migration ledger |

- Database traffic uses direct TLS or Supavisor **session** pooler (port 5432), with `verify-full` and a mounted provider CA. Transaction pooler is not the baseline. Only local/test loopback accepts `disable`. No project URLs, secrets, private storage keys or production data in Git or frontend env.
- `GET /up` is process liveness. `GET /api/v1/health/ready` checks the expected runtime login and migrated marker, returning `200 {"status":"ok"}` or `503 {"status":"unavailable"}` without a connection string, SQL error, or version. The application schema is not exposed through Supabase Data API. Laravel checks permissions; a server connection is not a substitute for RLS.
- Budget direct/session DB slots before scaling: minimum per process is 1 active connection; peak = API replicas × PHP workers + worker replicas × concurrency + scheduled/release/health/interactive overhead. Initial **example**, not a project measurement: 2 API replicas × 3 workers + 2 background workers + 2 spare runtime slots = 10, below the starting runtime cap of 12; migration cap 4; reserve additional capacity for platform/admin and pooler. Check actual project limits and provider pool metrics before raising replicas. Never boot the HTTP service with the migrator password.

## F03 — Git and quality gate

Feature branches target `main` by PR; Somaya reviews Mohammad's foundation contracts. Secretless PR CI runs frontend typecheck/lint/build/routes/audit, PHP lint/static analysis/test/audit, a fresh PostgreSQL privilege/migration smoke test, and offline SCORM evidence. Require the two named checks and an independent approval on protected `main`; no force pushes, silent audit exemptions, or deploy credentials on PR runners. GitHub policy activation/negative merge test are repository-admin actions, separately verified from local checks.

## R01 — Managed runtime boundary

The browser embeds only a scoped provider launch on an isolated origin. A later authorized Laravel launch checks session and entitlement and reuses the learner/version registration on resume. Vendor postbacks trigger idempotent reconciliation against the provider API. Laravel owns access and awards; the provider reports learning facts. Completion, success, score, and percent remain independent/nullable: neither a missing score nor a completed-only export is a fail. Freeze or version structural changes and verify rollback/resume before promising automatic content updates. Sandbox evidence and no-go criteria are in the [R01 runbook](SCORM_RUNTIME_SPIKE.md).
