# Biophlo platform backend: local delivery and rollout gates

This delivery extends the Laravel API on top of the PHP/PostgreSQL foundation and the course, CMS, identity and storage work already on `main`. It does not switch the Vercel prototype to the API, provision Supabase, start a hosted worker, or enroll real students.

## Task register

| Tasks | Repository implementation |
| --- | --- |
| I06–I09 | Password and authenticator step-up, email-bound staff invitations, role/status/session operations, self-only profile/preferences, scoped directory, append-only audit. |
| C03, C07–C10 | Allowlisted branding, contact and SEO settings, controlled YouTube IDs and captions/transcripts, FAQs, moderated testimonials, consented inquiries, saved items, approved Arabic metadata/title translations with English fallback. |
| L07–L09 | Manual or reward-derived access grants, date windows, capacity/prerequisites, revocation, separate scanned PDF previews, protected launch, learner course history and module reads. |
| R02–R08 | Private, validated SCORM ingestion; immutable package identity; release links and pinned attempts; provider launch and authenticated wakeup callbacks; normalized rollups; learner/instructor reports; durable retries and diagnostics. **Live vendor acceptance is pending.** |
| A02–A03 | Course-bound badge artwork and award records, automatic and manual award paths, wallet, threshold-based bonus PDF or free-course redemption, revocation audit. |
| A04 | **Deferred.** Biophlo uses badges. No certificate issuing, PDF, or backend verification service was enabled. |
| Q02–Q05, Q07 | Enrolled course Q&A, learner-to-assigned-instructor messaging, reasoned moderation, assigned support queues and scanned PDFs, transactional email outbox and signed delivery events. **Live sender acceptance is pending.** |
| D01–D07 | Consent-gated acquisition, server-side learning events, indexed scoped reports, private CSV jobs/history, enrollment import dry-runs and partial results, owner-approved inquiry retention and holds, allowlisted general settings. |
| T02–T03 | PostgreSQL API regressions and synthetic provider tests covering permissions, publication, access windows, replay, progress, file boundaries, and immutability. |

## API map

All paths below are under `/api/v1`. Browser mutations use the existing same-site session and CSRF boundary. Pagination is `page` and `per_page` (max 100); no client role header grants any capability.

| Area | Routes and behavior |
| --- | --- |
| Identity | `GET/PATCH /me/profile` and `/me/preferences`; `GET /admin/users`, `/admin/students`, `/admin/instructors` (optional UUID detail); `GET /admin/security/audit`. Privileged writes first call `POST /admin/security/reauthenticate` using current password and a fresh TOTP. `PATCH /admin/users/{id}/{status,roles,revoke-sessions}`, owner-only `POST /admin/invitations`, and `POST /me/staff-invitation` after the invitee verifies that email. Role changes and suspension revoke active sessions; app staff cannot remove the final owner. |
| CMS | `GET/PATCH /admin/settings/site`; `GET/PUT /admin/content-translations`; `GET /site?locale=ar` and `/pages/{slug}?locale=ar`. Public `/videos`, `/faqs`, `/testimonials` list published entries only. Admin writes draft entries and uses the `publish` transition. `POST /contact-inquiries` requires explicit consent and is rate-limited. `GET /me/saved`, `PUT/DELETE /me/saved/{kind}/{id}` use current public visibility. Translated titles/metadata fall back independently; this is not automatic translation of every content block. |
| Learning | `GET/POST /admin/enrollments`, `POST /admin/enrollments/{id}/revoke`; learner `GET /me/courses`, `/{id}`, and `/{id}/modules`. Staff choose a separate approved PDF via `PUT /admin/courses/{id}/preview`. `GET /courses/{slug}/preview` returns a five-minute signed attachment URL; it never returns or registers a full package. `POST /learning/launches` accepts course UUID, request UUID, optional `restart`, and returns an exact-origin player URL. |
| Runtime | `GET/POST /admin/packages`, `POST /admin/packages/{id}/publish`, `/retry`, `GET /admin/runtime/diagnostics`, `POST /admin/runtime/attempts/{id}/reconcile`. SCORM Cloud calls `POST /integrations/runtime/events` using independently configured Basic auth. The POST is a signal, not trusted metrics. The worker fetches the result directly and checks registration, pseudonym, package, version and provider timestamp. Reads: `/me/{dashboard,progress,attempts,activity}`, `/admin/{student-progress,attempts}`. Unknown scores, success and duration stay null. |
| Achievements | Existing badge configuration endpoints plus `GET /me/badges`, `GET /me/rewards`, `POST /me/rewards/{id}/redeem`, `GET /me/reward-redemptions`; `GET /admin/student-badges` and `POST /admin/student-badges/{id}/revoke`. Award a specific course's badge via its definition. `free_course` targets a published course; `bonus_resource` targets a published resource PDF. One active distinct badge definition counts once toward thresholds. Revoking a badge blocks future eligibility but does not silently revoke a separately recorded redeemed entitlement. |
| Communications | `/questions` and `/questions/{id}/answers`; `/conversations` and `/conversations/{id}/messages`; `POST /conversations/{id}/read`; `/me/tickets` and `/admin/tickets`. Students cannot select arbitrary DM recipients, send direct attachments, or include contact links. Staff review a thread only through reasoned, audited moderation. Tickets may reference a scanned, private `support_document` PDF uploaded by the author. |
| Reporting and operations | `POST /events` accepts only consented acquisition. `GET /admin/reports/{type}` or `/admin/analytics/{type}` accepts an inclusive UTC range up to 90 days. `GET/POST /admin/exports` uses private storage, allowlisted columns, formula-safe cells, signed owner-bound downloads, and one-day object expiry. `POST /admin/imports/enrollments` supports up to 100 rows with dry-run and per-row results. Only app owners can set the closed-inquiry retention policy, place/remove holds and explicitly queue a deletion batch. |

### Reporting definitions

- **Acquisition:** at most one consented visit signal per authenticated account per UTC day, deduped with a keyed pseudonym; not a count of anonymous site visitors.
- **Enrollment:** first creation of a learner/course enrollment; renewing access does not count twice.
- **Completion:** first provider-confirmed course completion, independent of pass/fail. No historical rows are invented from demo progress.
- **Engagement:** at most one trusted learning activity event per enrollment and UTC day. Course performance reports count distinct engaged enrollments in the selected range.
- Cohort filters use current enrollment-to-cohort membership; instructor queries always restrict results to assigned courses. Event totals do not imply a conversion rate or revenue.

## Runtime and email rollout

1. Keep `BIOPHLO_RUNTIME_ENABLED=false` and `BIOPHLO_MAIL_ENABLED=false` until the corresponding sandbox is approved. Configure blank values from `backend/.env.example` only in the backend environment. Keep the scanner, quarantine, private objects and web origin separate from the provider. Use a web server/PHP upload limit appropriate to the 100 MiB package cap.
2. Install the existing scheduler and observe `learning:work`, `communication:notify`, `mail:deliver-outbox` and `data:work`. Use the runtime diagnostics endpoint for stuck jobs. Only an approved scanner verdict uploads a package. Partial imports use stable provider course keys; callbacks and reconciliation do not persist raw learner/vendor payloads.
3. Configure the in-dashboard iframe only for the documented player origin, with an explicit fullscreen permission and a user-controlled return to Biophlo. Never send Biophlo auth tokens or credentials to the frame or accept progress via `postMessage`. Do not navigate the frame back onto the app origin. The current Rise demo player and its browser state are not authoritative.
4. Use a separate immutable package ID for each standard export. Switch the active release link for new launches and keep the old package for pinned attempts. Connected Rise updates require the author to publish an update in Rise; they are not Biophlo package version history or automatic catalog import. Validate pause/resume on a second browser, course ordering, a scored export, callback replay and outage recovery using the [sandbox test matrix](SCORM_RUNTIME_SPIKE.md). If connected exports fail the matrix, use new standard exports instead.
5. Verify the transactional sender on the provider and configure the signed `/api/v1/integrations/mail/events` endpoint. The database outbox sends with a stable idempotency key, removes secret-bearing plaintext equivalents after delivery, and suppresses known bounced/complained recipients. Test a real staged delivery and bounce with synthetic accounts.

No hosted migration, production package upload, paid provider action or frontend cutover is implied by this delivery. See the [local release preparation](LOCAL_RELEASE_PREPARATION.md) for the connected frontend, restore rehearsal and provider test commands. Hosted staging acceptance and go-live approval remain separate gates.
