# Biophlo engineering documentation

Frontend repository: biophlo-elearning-platform. This directory records the existing frontend and the planned Laravel/Supabase integration. The implemented frontend is a prototype with local/demo persistence; backend functionality is not implied by screen count.

| Document | Purpose |
|---|---|
| [Frontend architecture](frontend/ARCHITECTURE.md) | Stack, setup, runtime, source structure, limitations and quality checks |
| [Route inventory](frontend/ROUTE_INVENTORY.md) | All 136 routes derived from current source: 37 public, 27 student, 72 admin |
| [F04 screen-action contract register](frontend/F04_SCREEN_ACTION_CONTRACT_REGISTER.md) | Route-level actions, editor fields, prototype persistence, proposed DTOs and endpoint ownership |
| [Backend integration](frontend/BACKEND_INTEGRATION.md) | Proposed API/domain contracts, ownership, integration sequence and scope gaps |
| [Backend research summary](BACKEND_RESEARCH_SUMMARY.md) | Summary of research report, responsibility split and provisional sprint plan |

## Missing original artifact
The original 29-page Biophlo_Backend_Task_Distribution_Mohammad_Somaya.pdf could not be retrieved from the research session for this commit. Place the actual PDF in docs/ when available. The summary is not a substitute for the original 71-task register.

## Deployed frontend
- Public: https://biophlo.vercel.app/
- Admin: https://biophlo.vercel.app/admin
- Student: https://biophlo.vercel.app/student

## Maintenance
Update these documents with route, data-contract and architecture changes. Separate observed frontend behavior from proposed backend design. Payment is intentionally outside the current backend implementation scope. Never commit credentials, private learner records or actual secrets.
