# Frontend-to-backend integration plan

**Status:** Proposed contract, not implemented endpoints. Based on inspected frontend source and the team's Laravel + Supabase decision. Payment excluded. Use this alongside ROUTE_INVENTORY.md; confirm details against each component before implementation.

The identity, access and runtime decisions in the [foundation design](../BACKEND_FOUNDATION_DESIGN.md) govern this plan. The [C01 backend taxonomy API](../BACKEND_TAXONOMY_C01.md) is implemented; the frontend and admin identity/permissions are not yet wired.

## Design rules
- Laravel owns identity/MFA and business authorization with Argon2id, verified email and server-side active sessions. Fortify and Sanctum cookie/CSRF are the proposed integration; do not wire Supabase Auth as a second identity provider.
- Supabase PostgreSQL stores domain records; Laravel migrations are authoritative. Private Storage for restricted content. No privileged keys in browser/VITE variables.
- Use one versioned API root, e.g. /api/v1. Standardize pagination, filtering, UUIDs, ISO-8601 UTC timestamps, error codes and field-level errors. All write permissions checked server-side.
- Use a centralized typed request layer; handle 401 (including revoked sessions), 403, 404, 409, 422, 429 and 5xx. Avoid stale responses and duplicate submissions. Server-generated IDs replace hard-coded example paths.
- The `biophlo` application schema is not exposed via the Supabase Data API. Storage service credentials bypass RLS and must remain server-only.
- First-party cookies, CSRF, exact origins, CSP and revocation require explicit integration tests; never trust an arbitrary browser role or user ID.

## Proposed contract by screen family

| Frontend feature | Proposed Laravel endpoints (relative to /api/v1) | Domain data | Primary owner |
|---|---|---|---|
| Home/about/instructor/legal/navigation/branding | GET /site; GET /pages/{slug}; admin content CRUD | pages, content_blocks, navigation, site_settings | Somaya |
| Catalog and details | GET /courses; GET /courses/{slug}; GET /taxonomies | courses, taxonomies, modules, lessons | Somaya; Mohammad access boundary |
| Resources/papers/videos | GET /resources; GET /resources/{slug}; GET /past-papers; GET /videos; authorized download | resources, papers, videos, media | Somaya; Mohammad storage |
| FAQ/testimonials/contact | GET /faqs; GET /testimonials; POST /contact-inquiries | faqs, testimonials, inquiries | Somaya |
| Registration/login/email/reset/MFA | Laravel auth/MFA flow; GET /me; DELETE /sessions/{id}; session activation stays server-side after MFA | identity, profiles, session registry | Mohammad |
| Student dashboard/courses | GET /me/dashboard; GET /me/enrollments; GET /me/courses/{id} | enrollment, progress, course | Mohammad access; Somaya read models |
| Course player/modules | GET /me/courses/{id}/modules; POST /learning/launches; provider postback and server reconciliation (not trusted browser progress) | packages, versions, attempts, progress | Mohammad |
| Student progress/attempts | GET /me/progress; GET /me/attempts | progress, attempts | Mohammad calculation; Somaya UI read endpoints |
| Badges and rewards | GET /me/badges; GET /me/rewards; admin badge CRUD; POST /me/rewards/{id}/redeem | badge_definitions, awards, rules, redemptions | Somaya definitions; Mohammad atomic awards/redemption |
| Announcements | GET /me/announcements; admin CRUD/publish | announcements, audience rules | Somaya |
| Q&A/messages | GET/POST /questions; POST /questions/{id}/answers; GET/POST /conversations/{id}/messages | questions, answers, conversations, messages | Somaya workflow; Mohammad privacy/authorization |
| Notifications | GET /me/notifications; PATCH /me/notifications/{id} | notifications, preferences | Somaya |
| Saved resources/profile/preferences | GET/PUT /me/profile; GET/PUT /me/preferences; GET/POST/DELETE /me/saved | profiles, preferences, saved_resources | Somaya |
| Support | GET/POST /me/tickets; GET /me/tickets/{id}; POST /me/tickets/{id}/messages | tickets, ticket_messages | Somaya |
| Admin user management | GET /admin/users; admin profile/invite/status operations | profiles, roles, permissions | Mohammad privileged operations; Somaya lists |
| Admin cohorts | admin cohort/member CRUD | cohorts, cohort_members | Somaya |
| Admin course editor | admin courses/modules/lessons CRUD and reorder; POST /admin/courses/{id}/publish | courses, modules, lessons | Somaya CRUD; Mohammad publish/access invariants |
| Admin package upload | POST /admin/packages; GET /admin/packages/{id}; POST /admin/packages/{id}/publish | packages, package_versions, validation jobs | Mohammad |
| Admin prerequisites/enrollments | admin prerequisites; POST /admin/enrollments; POST /admin/enrollments/{id}/revoke | prerequisites, enrollments, access grants | Mohammad |
| Admin media library | admin media metadata CRUD; POST /admin/media/uploads | media, storage objects | Somaya metadata; Mohammad signed access |
| Admin analytics/exports | GET /admin/reports/{type}; POST /admin/exports; GET /admin/exports/{id} | activity, aggregates, export jobs | Mohammad aggregation; Somaya formatting |
| Admin security | GET /admin/audit-logs; GET /admin/security/events; session revocation | audit logs, session history | Mohammad |
| Admin platform settings | GET/PATCH /admin/settings/{group} | typed settings, templates | Somaya safe content settings; Mohammad security/provider settings |

Use explicit instructor assignment and student ownership checks; admin URL prefixes alone are not security. All paths are proposals requiring OpenAPI approval. Avoid putting commerce-specific data in current API contracts.

## Course editor field audit
Observed draft fields include title, subtitle, slug, short/full description, instructor, subject, category, level, language, curriculum, exam board, grade, objectives, requirements, promo video, access duration, enrollment dates, seat limit, visibility, drip content, completion badge, prerequisites, SEO, publish state and nested modules/lessons. Lessons include title/type/duration/preview. Pricing, tax and coupon fields also exist in the mock but are deferred. Validate enumerations, ordered children, unique slug, published-state requirements, time windows and ownership. Resolve the existing mock's lifetime access default against the proposed six-month access requirement.

## Articulate/SCORM integration
Existing routes:
- /student/learn/cobots-robots-as-teammates
- /student/learn/digital-citizenship-for-schools
- /admin/articulate and /admin/articulate/upload

The current upload form collects ZIP filename, standard, launch file, completion rule, passing score and notes. Its apparent validation is local simulation. Do not trust that checkmark state. Server must enforce actual size limits, archive traversal/bomb protection, manifest validation, immutable versioning, isolation of executable package content and authorized launch. Use a compatible runtime/provider for SCORM 2004 rather than treating demo JavaScript as a complete LMS. Confirm supported xAPI/cmi5 requirements, callback authentication and event replay behavior. Preserve fullscreen and resume UX, test single and multi-lesson courses. Never promise automatic Rise authoring synchronization without a supported integration.

## Known scope gaps
- Student /certificates URLs display badges; public certificate verification remains in inventory. Decide whether formal certificates remain in scope before implementing their issuance.
- Badge rewards can mention discounts; exclude monetary rewards for this phase. Free access awards require entitlement rules and explicit approval.
- Commerce routes (cart, checkout, billing, pricing, refunds, revenue, payment settings) stay deferred. Hide/disable real transactions; do not build payment endpoints.
- Instructor routes are not listed as a separate shell in the inventory. Confirm instructor workspace approach and permissions.
- Prototype detail routes are fixed examples; replace with parameterized routes.
- Public legal copy, accessibility claims, retention and policy text require client approval.

## Migration sequence
1. Freeze approved UI and agree OpenAPI/DTOs and error contract.
2. Implement auth/session/RBAC plus dynamic IDs; keep private routes inaccessible without valid authority.
3. Connect taxonomy, catalog, CMS, resources and media.
4. Connect course editor, enrollment/access and learner dashboard.
5. Integrate runtime launch, attempt/resume and badges.
6. Connect communication, support, notification and reporting flows.
7. Remove demo user/business records and fake success paths; run authorization and cross-user tests, UAT and deployment checks.

## Definition of done per integrated screen
- Real API success, validation, empty, loading, unauthorized and unavailable states.
- Server authorization verified for direct API calls and ID substitution.
- Mutation survives reload and appears in the other authorized workspace.
- No privileged credential, fabricated result or sensitive learner data in browser logs/storage.
- Tests and contract updated; actual behavior documented.
