# Backend engineering handbook — research delivery summary

**Important:** This is a summary of the completed Deep Research report message, not the original 29-page PDF, nor a reproduction of its 71 detailed task records. The original PDF was reported as generated under the filename Biophlo_Backend_Task_Distribution_Mohammad_Somaya.pdf, but its bytes were unavailable in the current session on 2 December 2026. Add the actual PDF here when recovered. Do not treat this summary as the full task register.

**Historical only.** Use the [recreated handbook](Biophlo_Backend_Engineering_Handbook.pdf) for current task IDs and the [foundation ADRs](BACKEND_FOUNDATION_DESIGN.md) for decisions. In particular, the Supabase Auth/JWT proposal below was superseded by Laravel-owned identity and sessions.

## Scope and architecture
- Laravel domain/business-rule API; Supabase PostgreSQL, Supabase Auth (identity/MFA/JWT sessions), private Storage and selective Realtime.
- One identity system. Laravel verifies Supabase tokens and enforces business authorization, including session revocation and course access.
- Existing public, learner and admin frontend is the integration target. See frontend/BACKEND_INTEGRATION.md and frontend/ROUTE_INVENTORY.md.
- Payment implementation excluded; use authorized enrollment/access grants.

## Responsibility split
**Mohammad:** all hard tasks and selected medium tasks: architecture, database/security design, JWT verification, RBAC and MFA enforcement, one active session, RLS, private storage, course access and prerequisites, package runtime and callbacks, transactional progress/concurrency, badge-award invariants, analytics design, security regression, performance, restore testing and deployment.

**Somaya:** easy and medium tasks: CRUD, public content and taxonomy, profiles and preferences, course metadata/editor workflows, cohorts, resources, FAQs, inquiries, support, announcements, notification templates, badge definitions, list/report presentation, test fixtures and feature tests under Mohammad's interfaces. Hard permission or data-integrity decisions remain with Mohammad.

## Indicative six-sprint plan (summary, not original task IDs)
| Sprint | Mohammad | Somaya | Gate |
|---|---|---|---|
| 1 | Foundation, schema, identity, session and authorization contracts | Route/API audit, fixtures, taxonomy, CMS preparation | Stable schema and auth contracts |
| 2 | RLS, private storage, privileged actions | Catalog, content, resource and media metadata CRUD | Published public data and restricted private data |
| 3 | Access grants, prerequisites, publish invariants | Course editor, cohorts, profile and preference flows | Authorized enrollment and course access |
| 4 | SCORM runtime, package versioning, attempts and progress | Learner read models, badges, saved resources, announcements | Resume/progress tests |
| 5 | Event processing, award invariants, analytics/security | Communication, notifications, support, reporting presentation | Cross-user isolation and functional UAT |
| 6 | Performance, restore, production cutover | Regression, documentation, acceptance testing | Release readiness |

The research report proposed roughly twelve backend weeks; the schedule is provisional and must be re-estimated from the actual detailed task register, available hours and runtime-provider selection. Mohammad's ownership of all hard tasks creates a critical-path bottleneck.

## References for implementation
- https://supabase.com/docs/guides/auth/jwts
- https://supabase.com/docs/guides/auth/sessions
- https://supabase.com/docs/guides/database/postgres/row-level-security
- https://supabase.com/docs/guides/database/connecting-to-postgres
- https://supabase.com/docs/guides/platform/backups
- https://laravel.com/docs
- https://asvs.owasp.org/

This document records the research summary and an indicative integration sequence; the actual 29-page handbook and exact 71-task inventory must be recovered separately.
