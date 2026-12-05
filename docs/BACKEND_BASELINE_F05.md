# F05 — Database and API baseline

Proposed for peer review against the [F04 screen-action register](frontend/F04_SCREEN_ACTION_CONTRACT_REGISTER.md) and the [engineering handbook](Biophlo_Backend_Engineering_Handbook.pdf#page=12). This baseline preserves the work merged in PR #14: L01, L02, L06, A01, Q06 and T07. It does not grant production access or approve product decisions.

## Model

```mermaid
erDiagram
    USERS ||--o{ USER_ROLES : has
    ROLES ||--o{ USER_ROLES : assigns
    USERS o|--o{ SESSIONS : authenticates
```

```mermaid
erDiagram
    COURSES ||--o{ COURSE_TAXONOMIES : classifies
    TAXONOMIES ||--o{ COURSE_TAXONOMIES : protects
    COURSES ||--o{ COURSE_MODULES : orders
    COURSE_MODULES ||--o{ COURSE_LESSONS : orders
```

| Area | Constraints and owner |
| --- | --- |
| Identity | Mohammad owns `users`, `roles`, `user_roles` and `sessions`. Canonical lowercase email is unique; status is `active` or `suspended`; credentials are hashes. The database rejects duplicate memberships and unknown IDs. A PostgreSQL row policy limits runtime role assignment to `learner`. I05 owns permissions and instructor assignments; I06 owns privileged changes. |
| Session and rate limits | Framework session IDs are opaque strings, not UUIDs. Unauthenticated sessions have no user FK; a deleted identity cannot leave sessions behind. Sessions contain encrypted Laravel payloads, not entitlements. Supporting cache keys are strings; the database cache is shared across Laravel processes. I04 owns one-active-session enforcement. |
| Taxonomy, courses and cohorts | Keep the existing C01/L01/L02/L06 migrations. The typed C01 foreign key protects taxonomy assignments; course/outline workflows retain their existing status and order rules. I05 adds verified identity bindings and any FKs/backfills for instructor and learner UUIDs represented in the current draft workflows, before those grants are enabled. L03 owns publication and release versions; L07 owns access history. |
| Other modules | Somaya owns the assigned content, outline, roster, badge and notification migrations. Mohammad owns storage isolation (C04), trusted runtime events (R02–R06), permission boundaries (I05), and audit/retention (I09/D06). Do not add speculative tables from the screen inventory. |

### Migration rules

- Use UUIDs for domain IDs, UTC `timestamptz`, documented enum/check constraints, database uniqueness for concurrent writes, and foreign keys with named deletion semantics. Index referencing columns and filter/sort keys when they are not covered by existing indexes.
- Prefer restrictive deletion for independent records; cascade only for dependent data such as sessions or join rows. Use archived states for content that should remain referenceable. A transaction must cover multi-table writes with shared invariants.
- Laravel migrations under `backend/database/migrations` are authoritative. Keep DDL with `biophlo_migrator` in the private `biophlo` schema; grant only specific operations to `biophlo_runtime`. Do not run this against hosted projects as part of a local test.
- Retention baseline: do not persist device IP or user agent with sessions; do not log credentials, signed links or session payloads. The initial idle session lifetime is 120 minutes; old sessions can be cleaned using the indexed last activity. Product/account retention and audit retention need owner approval, not an automatic deletion job.

## API baseline

The [OpenAPI base](API_BASELINE.openapi.json) covers health, identity, the public course catalog, and the F07 taxonomy CRUD example. It includes shared error and pagination schemas. See the [F07 CRUD reference](BACKEND_TAXONOMY_C01.md#f07-crud-reference) for the reusable Laravel resources, requests, and test helpers.

- Business reads and writes live under `/api/v1`. Laravel's cookie and identity endpoints use their conventional root paths.
- Return a resource in `data`; lists return `data` and `meta: {page, per_page, total}`. Defaults: page 1, page size 50, maximum 100; order with an explicit tie-breaker. Use allowlisted query filters and stable IDs.
- Return Laravel field-level `errors` with 422, 401 if not signed in, 403 if denied, 404 for missing or intentionally concealed records, 409 for state/reference conflicts, 419 for CSRF failure, and 429 for throttling. Clients can branch on documented domain `code` values (for example, `taxonomy_in_use`); do not parse human messages.
- Return a server-issued UUID in `X-Request-ID`, including error responses. Existing JSON bodies remain compatible. Do not trust a caller-supplied correlation ID as the server ID.

Review remaining ownership and contract decisions before enabling privileged APIs. F05 does not build password reset (I02), MFA (I03), active-session replacement (I04), or RBAC (I05).
