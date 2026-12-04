# Biophlo engineering documentation

Frontend repository: biophlo-elearning-platform. This directory records the existing frontend and the planned Laravel/Supabase integration. The implemented frontend is a prototype with local/demo persistence; backend functionality is not implied by screen count.

| Document | Purpose |
|---|---|
| [Frontend architecture](frontend/ARCHITECTURE.md) | Stack, setup, runtime, source structure, limitations and quality checks |
| [Route inventory](frontend/ROUTE_INVENTORY.md) | All 136 routes derived from current source: 37 public, 27 student, 72 admin |
| [F04 screen-action contract register](frontend/F04_SCREEN_ACTION_CONTRACT_REGISTER.md) | Route-level actions, editor fields, prototype persistence, proposed DTOs and endpoint ownership |
| [Backend integration](frontend/BACKEND_INTEGRATION.md) | Proposed API/domain contracts, ownership, integration sequence and scope gaps |
| [Backend research summary](BACKEND_RESEARCH_SUMMARY.md) | Summary of research report, responsibility split and provisional sprint plan |

## F06 Foundation fixtures

Run these commands from the repository root. The first prints the fixture bundle as JSON. The second checks repeatability, IDs, references and synthetic accounts.

```sh
node scripts/seed-fixtures.mjs
node --test scripts/fixtures/foundation.test.mjs
```

The [fixture bundle](../scripts/fixtures/foundation.mjs) includes synthetic users, categories, courses, resources, cohorts and memberships. It covers verified, unverified and suspended learners, public published and private draft content, and a learner shared by two cohorts. The [factories](../scripts/fixtures/factories.mjs) use stable fixture keys and fixed timestamps so tests can reuse individual records. Give each record a unique key within its entity type. Test identities use `biophlo.example.test` and carry no credentials.

The command emits data without a database connection. F06 database seeding depends on the F05 migrations and approved identity setup. After those land, map the bundle to the Laravel models and managed test identities, and verify that running the database seeder twice leaves one row per fixture. The fixture resource entries provide metadata for mapping to test assets. [Engineering handbook, F05 and F06](Biophlo_Backend_Engineering_Handbook.pdf#page=12)

## Missing original artifact
The original 29-page Biophlo_Backend_Task_Distribution_Mohammad_Somaya.pdf could not be retrieved from the research session for this commit. Place the actual PDF in docs/ when available. The summary is not a substitute for the original 71-task register.

## Deployed frontend
- Public: https://biophlo.vercel.app/
- Admin: https://biophlo.vercel.app/admin
- Student: https://biophlo.vercel.app/student

## Maintenance
Update these documents with route, data-contract and architecture changes. Separate observed frontend behavior from proposed backend design. Payment is intentionally outside the current backend implementation scope. Never commit credentials, private learner records or actual secrets.
