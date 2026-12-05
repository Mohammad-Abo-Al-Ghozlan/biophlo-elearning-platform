# Frontend-to-backend integration plan

**Status:** Integration plan based on the inspected frontend and the team's Laravel + Supabase decision. The C02, C05, C06, and Q01 sections record the implemented APIs. Use this alongside ROUTE_INVENTORY.md.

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
| Home/about/instructor/legal/navigation/branding | GET /site; GET /pages/{slug}; admin content drafts and publication | pages, content_blocks, menus, site_settings | Somaya |
| Catalog and details | GET /courses; GET /courses/{slug}; GET /taxonomies | courses, taxonomies, modules, lessons | Somaya; Mohammad access boundary |
| Resources/papers/videos | GET /resources; GET /resources/{slug}; GET /past-papers; GET /videos; authorized download | resources, papers, videos, media | Somaya; Mohammad storage |
| FAQ/testimonials/contact | GET /faqs; GET /testimonials; POST /contact-inquiries | faqs, testimonials, inquiries | Somaya |
| Registration/login/email/reset/MFA | Laravel auth/MFA flow; GET /me; DELETE /sessions/{id}; session activation stays server-side after MFA | identity, profiles, session registry | Mohammad |
| Student dashboard/courses | GET /me/dashboard; GET /me/enrollments; GET /me/courses/{id} | enrollment, progress, course | Mohammad access; Somaya read models |
| Course player/modules | GET /me/courses/{id}/modules; POST /learning/launches; provider postback and server reconciliation (not trusted browser progress) | packages, versions, attempts, progress | Mohammad |
| Student progress/attempts | GET /me/progress; GET /me/attempts | progress, attempts | Mohammad calculation; Somaya UI read endpoints |
| Badges and rewards | GET /me/badges; GET /me/rewards; admin badge CRUD; POST /me/rewards/{id}/redeem | badge_definitions, awards, rules, redemptions | Somaya definitions; Mohammad atomic awards/redemption |
| Announcements | GET /me/announcements; admin CRUD/publish | announcements, audience rules, learner read receipts | Somaya |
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

Use explicit instructor assignment and student ownership checks. Confirm proposed paths against the backend contract before wiring a screen.

## C02 structured content API

| Method | Path under `/api/v1` | Behavior |
| --- | --- | --- |
| GET | `/site` | Returns the published `navigation` and `footer`. Before publication, their link and group arrays are empty |
| GET | `/pages/{slug}` | Returns the current published page, or `404` before its first publication |
| GET | `/admin/content` | Lists supported pages and menus with their draft and published versions |
| GET, PUT | `/admin/content/pages/{slug}` | Reads or replaces a page draft |
| POST | `/admin/content/pages/{slug}/publish` | Publishes the current page draft version |
| GET, PUT | `/admin/content/menus/{menuKey}` | Reads or replaces the `navigation` or `footer` draft |
| POST | `/admin/content/menus/{menuKey}/publish` | Publishes the current menu draft version |

Owners and admins with `manage-content` can manage drafts and publish. Admin GET returns `404` until the first draft is saved. PUT replaces the entire draft using the current `version`, or `0` on first save. The response includes the new draft `version` and `published_version`. To publish, send `{ "version": 1 }` with the latest saved version. A stale save or publish returns `409`. Publishing the same current version again preserves its publication time. Public responses serve the previous release until the new draft is published.

Pages require `title` and one to thirty ordered `blocks`. Each block has exactly `type` and `payload`. C02 serves English pages.

| Slug | Block sequence and fields |
| --- | --- |
| `home` | First `hero` has `heading`, `summary`, and optional `cta` with `label` and `target_path`. Following `section` blocks have `heading` and `body` |
| `about` | One or more `section` blocks with `heading` and `body` |
| `instructor` | First `profile` has `name`, `role`, and `bio`. Following `section` blocks have `heading` and `body` |
| `privacy`, `terms`, `cookies`, `accessibility` | A top-level `effective_on` date in `YYYY-MM-DD` and one or more `legal_section` blocks with `heading` and `body`. The same slug is used for the public API path |

Navigation takes `links`, an ordered list of `{ "label": "Courses", "target_path": "/courses" }` entries. Footer takes ordered `groups`, each with `heading` and `links`, and optional `copyright`. Link and block positions follow array order. Destinations are same-site paths such as `/courses` and `/legal/privacy`, with an optional fragment such as `/#overview`. Text fields are plain text and should be rendered as text. The API rejects raw markup, unrecognized content fields, and destinations such as `javascript:` or `//external.example`.

Example initial home draft for `PUT /api/v1/admin/content/pages/home`:

```json
{
  "version": 0,
  "title": "Biology basics",
  "blocks": [
    { "type": "hero", "payload": { "heading": "Learn biology", "summary": "Start with the structure of a cell." } }
  ]
}
```

## C05 media library API

| Method | Path under `/api/v1` | Behavior |
| --- | --- | --- |
| GET | `/admin/media` | Lists permitted media metadata. Supports `q` for literal filename or alt-text search, `kind=image\|document`, exact `tag`, `status`, `page`, and `per_page` |
| GET, PATCH | `/admin/media/{id}` | Reads metadata or updates `alt_text`, `tags`, and `archived`. Send `archived: false` to restore an item |
| GET | `/admin/media/{id}/references` | Lists referenced badge, course, course release, resource, and past-paper IDs for a global media manager |
| DELETE | `/admin/media/{id}` | Removes an unreferenced asset through C04 storage and returns `204`. A referenced asset returns `409 media_in_use` |

Owners and admins with `manage-media` can manage all assets. Instructors with `manage-own-media` can manage their own assets. The default list shows nonarchived assets. Set `status=archived` to list archived items. Metadata includes the storage-verified filename, MIME type, size and status, editable alt text and tags, and a reference count. Tags are up to 20 distinct lowercase words or hyphenated phrases, each at most 40 characters. An empty array clears tags and `null` clears alt text.

Attach a ready, authorized public image with `cover_media_id` in the course draft API. Send `null` to detach it from the draft. Publication captures the cover in the immutable release and `/courses` exposes its relative `cover_image_url`. Historical releases retain their media references. Badge definitions attach verified artwork through `image_media_id` using the existing badge API. Replacing artwork moves the reference. Retiring a badge keeps its artwork reference.

Archive also returns `409 media_in_use` for a referenced file. Archiving stops image delivery and invalidates access through previously issued signed links while the item is archived. DELETE marks the file unavailable before purging its stored copies. Retry DELETE by ID if storage is temporarily unavailable. Uploads, public image delivery, and account-bound signed downloads use the existing C04 endpoints. Library responses expose media identifiers and metadata. The storage service keeps object keys and digests internal.

## C06 resources and past papers API

| Method | Path under `/api/v1` | Behavior |
| --- | --- | --- |
| GET | `/resources`, `/past-papers` | Lists published public records with `data` and paging `meta` |
| GET | `/resources/{slug}`, `/past-papers/{slug}` | Returns published public detail. Draft, archived, private, and unlisted records return `404` |
| GET | `/resources/{id}/download`, `/past-papers/{id}/download` | Issues a five-minute signed link with the safe file name, accessible label, and MIME type |
| GET, POST | `/admin/resources`, `/admin/past-papers` | Lists records across states or creates a draft with `201` |
| GET, PATCH, DELETE | `/admin/resources/{id}`, `/admin/past-papers/{id}` | Reads metadata, edits a draft, or deletes a draft or archived item with `204` |
| POST | `/admin/resources/{id}/publish`, `/admin/past-papers/{id}/publish` | Publishes a draft. Use `{ "action": "draft" }` to take it offline for editing or `{ "action": "archived" }` to archive it |

Owners and admins with `manage-library` manage the library. Both public lists accept `q`, `subject_id`, `level_id`, `curriculum_id`, `page`, and `per_page`. Resources also accept `type` and `category_id`. Past papers also accept `board_id`, `year`, and `session`. Searches match a literal, case-insensitive phrase. Admin lists additionally accept `status` and `visibility`.

A draft requires `slug` and `title`. Resources accept `type` (`study_guide`, `worksheet`, `diagram_pack`, `revision_notes`, `checklist`, or `guided_notes`), `summary`, `body`, `author`, `license`, `course_id`, and the taxonomy IDs. To publish a resource, supply readable body text or attach a ready PDF using `asset_media_id` and describe it with `file_label`. Foundation metadata-only fixtures still display and have an empty file field.

To publish a past paper, supply `exam_board_id`, `subject_id`, `level_id`, `year`, `session`, `paper_code`, `paper_media_id`, and `paper_label`. Optional fields include `marks` and `curriculum_id`. An optional mark scheme uses a separate `mark_scheme_media_id` and `mark_scheme_label`. Select the attachment with `?kind=question` or `?kind=mark_scheme`. A missing attachment returns `404`. Public file metadata exposes descriptive labels and API download paths.

Guests can download published public PDFs through the library. Draft and nonpublic previews require a verified library manager authorized for the file under C04. Protected links are bound to that manager’s account. Every signed link is tied to the item, file slot, and current revision, so edits and publication changes invalidate old links. The library uses private C04 storage for all PDFs and C05 prevents deletion or archiving of linked files.

## Q01 announcements API

| Method | Path under `/api/v1` | Behavior |
| --- | --- | --- |
| GET, POST | `/admin/announcements` | List manageable announcements or create a draft with status `201` |
| GET, PATCH, DELETE | `/admin/announcements/{id}` | Read a manageable announcement, edit a draft, or delete a draft with status `204` |
| POST | `/admin/announcements/{id}/publish` | Publish immediately, schedule publication, or cancel a schedule |
| GET, PUT | `/admin/courses/{courseId}/announcement-cohorts` | Read or replace the course's cohort audience with `{ "cohort_ids": [...] }`. An empty list clears it |
| GET | `/me/announcements` | List the verified learner's currently visible announcements with their own `read_at` |
| PATCH | `/me/announcements/{id}` | Set read status with `{ "read": true }` or clear it with `{ "read": false }`. An inaccessible ID returns `404` |
| POST | `/me/announcements/read-all` | Mark currently visible announcements as read and return `204` |

Drafts require `title`, `body`, `category`, and `audience_type`. Optional fields are `excerpt`, `is_important`, and `expires_at`. Category accepts `course_update`, `live_session`, `community`, or `platform`. Treat `body` and `excerpt` as plain text. A `course` audience takes one `course_id`. A `cohort` audience takes one to 100 distinct `cohort_ids`. Supply the complete audience again when retargeting a draft. PATCH also requires the current `version`, and a stale version returns `409`.

The publish action defaults to `publish`. Send `{"action":"schedule","publish_at":"2026-12-10T09:00:00+02:00"}` to schedule for a future time, or `{"action":"cancel"}` to return a scheduled announcement to draft. Publication accepts an optional `version`. `publish_at` and `expires_at` accept second-precision RFC 3339 timestamps with an offset. The worker publishes each eligible announcement once and returns scheduled announcements to draft if the scheduling actor loses permission, the audience disappears, or the announcement has expired. Laravel runs `announcements:publish-due` every minute when its scheduler is active. The command can also be run directly with `php artisan announcements:publish-due`.

Owners and admins manage both audience types and the course-to-cohort links. Instructors manage only course announcements for their assigned courses. Course announcements reach current members of linked cohorts. Direct cohort announcements reach current members of their selected cohorts. Only active cohorts inside their date window count. Changes to membership or course links apply to the feed immediately, including previously published announcements. The links govern announcement visibility and grant no course entitlement.

Lists accept `page` and `per_page` and return `data` and `meta`. The learner feed also accepts `category` and orders newest first. Expired announcements disappear at `expires_at`. Read receipts are per learner, and repeating a mark-read request preserves the first read time.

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
