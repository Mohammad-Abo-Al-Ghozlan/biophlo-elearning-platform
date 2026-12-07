# Biophlo engineering documentation

Repository: biophlo-elearning-platform. The React app defaults to standalone demo mode. Opt-in connected mode uses the Laravel and PostgreSQL APIs for the flows documented below.

| Document | Purpose |
|---|---|
| [Frontend architecture](frontend/ARCHITECTURE.md) | Stack, setup, runtime, source structure, limitations and quality checks |
| [Route inventory](frontend/ROUTE_INVENTORY.md) | All 136 routes derived from current source: 37 public, 27 student, 72 admin |
| [F04 screen-action contract register](frontend/F04_SCREEN_ACTION_CONTRACT_REGISTER.md) | Route-level actions, editor fields, prototype persistence, proposed DTOs and endpoint ownership |
| [Backend engineering handbook](Biophlo_Backend_Engineering_Handbook.pdf) | Recreated 69-task working register and release gates |
| [Foundation system design](BACKEND_FOUNDATION_DESIGN.md) | F01 decisions, F02 trust boundaries, F03 gates, R01 runtime design |
| [Database and API baseline](BACKEND_BASELINE_F05.md) | F05 ERDs, migration ownership, constraints, retention and API conventions |
| [OpenAPI contract](API_BASELINE.openapi.json) | Health, identity, public course catalog and the F07 taxonomy CRUD example |
| [Learner identity](BACKEND_IDENTITY_I01.md) | I01 local browser flow, signup, verification, sessions and security boundaries |
| [Identity, course publication, and storage](BACKEND_SECURITY_AND_RELEASE.md) | I02–I05, L03, C04 and T01 API contracts, policy, scheduling and rollout |
| [Development and release runbook](BACKEND_DEVELOPMENT.md) | Local/CI commands, Supabase provisioning and branch protection |
| [Local release preparation](LOCAL_RELEASE_PREPARATION.md) | Connected frontend, disposable restore drill, release checklist, SCORM and email sandbox acceptance |
| [Taxonomy API](BACKEND_TAXONOMY_C01.md) | C01 routes, taxonomy schema and permissions handoff |
| [Course metadata API](BACKEND_COURSES_L01.md) | L01 draft course routes, field validation and I05 permissions handoff |
| [Course outline API](BACKEND_COURSE_OUTLINE_L02.md) | L02 modules, lessons, reordering and preview flags |
| [Course prerequisites](BACKEND_PREREQUISITES_L05.md) | L05 graph checks, versioned requirements, audited exceptions, and the launch boundary |
| [Cohort API](BACKEND_COHORTS_L06.md) | L06 cohort metadata, scoped rosters and bulk membership |
| [Achievements API](BACKEND_ACHIEVEMENTS_A01.md) | A01 badge definitions, artwork validation, reward configuration, and award service handoff |
| [Notifications API](BACKEND_NOTIFICATIONS_Q06.md) | Q06 inbox, preferences, typed events, and notification templates |
| [Admin owner handbook](ADMIN_OWNER_HANDBOOK_T07.md) | T07 operating guide for content, courses, access, badges, support, and exports |
| [Admin user acceptance log](T07_UAT_LOG.md) | T07 owner exercises, verification evidence, feedback, and sign-off |
| [SCORM runtime spike](SCORM_RUNTIME_SPIKE.md) | R01 provider shortlist, sample evidence and sandbox acceptance |
| [Progress log](BACKEND_PROGRESS.md) | Mohammad's implementation, test evidence, pending gates and ownership |
| [Platform backend delivery](BACKEND_PLATFORM_DELIVERY.md) | Remaining task implementation, route contracts, and provider/staging gates |
| [Backend integration](frontend/BACKEND_INTEGRATION.md) | Proposed API/domain contracts and frontend ownership |
| [Backend research summary](BACKEND_RESEARCH_SUMMARY.md) | Historical context, not the current architecture baseline |

## F06 Foundation fixtures

After [setting up and migrating the local backend](BACKEND_DEVELOPMENT.md#local-setup-f02f03), run the Artisan command from `backend`:

```sh
php artisan fixtures:seed-foundation
```

The command uses the migration connection on loopback for `biophlo_dev` in the `local` environment or `biophlo_ci` in `testing`. A second run preserves existing records and the published course version. The seed creates active cohorts, synthetic staff and learners, category assignments, course outlines, and resource metadata. The public fixture course goes through the normal publication workflow. The resource fixtures include metadata for a study guide and a worksheet. See the [C06 library contract](frontend/BACKEND_INTEGRATION.md#c06-resources-and-past-papers-api) to attach an approved PDF to a draft.

Run these from the repository root to inspect the bundle, regenerate the manifest used by Laravel, or test the factories:

```sh
node scripts/seed-fixtures.mjs
node scripts/seed-fixtures.mjs --write
node --test scripts/fixtures/foundation.test.mjs
```

The [fixture source](../scripts/fixtures/foundation.mjs) covers verified, unverified and suspended learners, public published and private draft content, and a learner shared by two cohorts. The [factories](../scripts/fixtures/factories.mjs) use stable fixture keys and fixed timestamps. Give each record a unique key within its entity type and regenerate the [Laravel manifest](../backend/database/fixtures/foundation.json) after edits. Test identities use `biophlo.example.test`. The seeder hashes a random throwaway password per new account and discards the plaintext. The manifest is credential-free.

The PostgreSQL integration test verifies repeatability, publication, collision rollback, and the environment guard. [Integration test](../backend/tests/Feature/FoundationFixtureSeederTest.php) · [Engineering handbook, F05 and F06](Biophlo_Backend_Engineering_Handbook.pdf#page=12)

## Missing original artifact
The original 29-page Biophlo_Backend_Task_Distribution_Mohammad_Somaya.pdf could not be retrieved from the research session for this commit. Place the actual PDF in docs/ when available. The summary is not a substitute for the original 71-task register.

## Deployed frontend
- Public: https://biophlo.vercel.app/
- Admin: https://biophlo.vercel.app/admin
- Student: https://biophlo.vercel.app/student

## Maintenance
Update these documents with route, data-contract and architecture changes. Separate observed frontend behavior from proposed backend design. Payment is intentionally outside the current backend implementation scope. Never commit credentials, private learner records or actual secrets.
