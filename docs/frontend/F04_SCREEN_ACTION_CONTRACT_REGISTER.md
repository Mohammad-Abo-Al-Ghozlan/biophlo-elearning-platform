# F04 Foundation frontend API audit

This screen-action contract register covers the 136 routes defined in the React prototype at source revision `005bbff`. It records what each screen does and gives the backend team proposed request and response fields, endpoints and owners for F05 and later implementation. F04 is assigned to Somaya with Mohammad as technical reviewer. [Engineering handbook, pp. 7–8 and 12](../Biophlo_Backend_Engineering_Handbook.pdf)

| Register | Routes | Source |
|---|---:|---|
| [Public screens](F04_PUBLIC.md) | 37 | [PublicPage](../../src/pages/public/PublicPage.tsx), [HomePage](../../src/pages/public/HomePage.tsx), [PublicShell](../../src/components/public/PublicShell.tsx) |
| [Student screens](F04_STUDENT.md) | 27 | [StudentPage](../../src/pages/student/StudentPage.tsx), [StudentLayout](../../src/pages/student/StudentLayout.tsx), [SCORM demo runtime](../../src/lib/scorm2004Runtime.ts) |
| [Admin screens](F04_ADMIN.md) | 72 | [AdminPage](../../src/pages/admin/AdminPage.tsx), [AdminDashboard](../../src/pages/admin/AdminDashboard.tsx), [AdminShell](../../src/pages/admin/AdminShell.tsx) |
| [Admin editor fields](F04_ADMIN_FIELDS.md) | See admin screens | [CourseEditor](../../src/pages/admin/CourseEditor.tsx), [AdminPage](../../src/pages/admin/AdminPage.tsx) |

## Route and action coverage

- Route paths are the exact URLs matched by the current SPA. `App.tsx` selects the page by pathname and renders the area shell without an authentication guard. Detail URLs with example slugs need dynamic routing and authorized record lookup during integration. Unknown paths render the public 404 screen. [Application router](../../src/App.tsx) · [Route definitions](../../src/data/pageInventory.ts)
- An **in-scope** action has a proposed contract. A **conditional** action depends on an open product or architecture decision. **UI-only** covers navigation, presentation and error surfaces where no feature endpoint is needed. **Deferred** covers commerce. Mixed screens retain their nonfinancial actions in scope.
- Cart, checkout, billing, payments, invoices, subscriptions, discounts, refunds and revenue or sales reporting are deferred, including those actions embedded in mixed screens. The backend access workflow uses manual grants, with reward-related entitlement changes gated separately.
- Coverage is based on source inspection. The screens have prototype fixtures, browser storage, transient interaction state and toast-only confirmations. The route count does not measure browser coverage or backend integration.

## Shared contract conventions

| Area | Proposed contract for F05 review |
|---|---|
| API and DTOs | Business routes use `/api/v1`. Paths in the register are relative to that root. Identity operations depend on the approved provider. DTO names and fields are proposed. Use opaque server IDs (UUID proposal), UTC timestamps, explicit enums and nullable fields for unknown values. Supply slugs for published URLs and stable IDs for relationships. |
| Reads | Return explicit fields in `data` and include `request_id`. Lists accept allowlisted filters and sort keys and return pagination metadata such as `page`, `per_page` and `total`. Empty, unavailable and unknown progress states need explicit UI handling. |
| Writes | Return the authoritative record, deletion outcome or job state. Validate references, transition rules and cross-field constraints server-side. Protect retried launch, callback, grant, bulk and reward operations with the appropriate idempotency or version control. Show success only after acknowledgement. |
| Failures | Propose stable error codes and field errors for 422, with `request_id` for support. Handle 401 for unauthenticated or revoked sessions, 419 where the session framework uses it, 403/404 for access boundaries, 409 for conflicting state, and 429/503 for retryable limits or dependencies. |
| Authority | Laravel owns business authorization. Derive the actor from authenticated context and apply learner ownership, staff permission and instructor assignment checks. Store protected files behind authorized download or launch contracts. Source runtime telemetry and browser progress are provisional. |
| Storage | Use server storage for business records. Browser-local UI preferences may remain where approved. Existing demo keys and seeded records provide UI evidence and fixture inputs. Sensitive values, local mock roles and client-generated records should not be imported into production. |

Two DTOs recur across public and student flows. `SavedItem` has `id, kind, target_id, saved_at` plus visible card fields `title, topic?, format?, open_ref` for list rendering. `FileAccess` has `url, expires_at?, file_name, mime_type`. Protected links require an expiry and an authorization check at issuance.

## Decisions and review gates

| Decision | Owner and gate |
|---|---|
| Identity authority and session contract | Mohammad, F01 and I01–I05. The existing integration notes propose Supabase Auth. The handbook recommends Laravel-owned identity for Argon2id, TOTP recovery and strict session control. Settle the identity authority before approving auth endpoints. |
| Staff and instructor visibility | Mohammad, F01 and I05. Approve the restricted instructor workspace and permission matrix before assigning routes or privileged actions to instructors. |
| Entitlement dates and public preview | Mohammad, F01 and L07–L08. Confirm the proposed six calendar months from manual grant activation, timezone and boundary behavior, and first-lesson preview eligibility. The editor currently defaults to lifetime access. |
| Runtime provider and standards | Mohammad, F01 and R01. Confirm supported SCORM, xAPI and cmi5 requirements, provider isolation, data region, licensing and version/update behavior before package or learner-launch integration. |
| Achievements and certificates | Mohammad, F01 and A02/A04, with Somaya on wallet and badge definitions. Decide formal certificate scope before issuing certificates or enabling verification. Approve free-course reward grants and bonus-resource access rules before fulfillment. Monetary rewards stay deferred. |
| Unspecified controls and DTOs | Named domain owner in each register, reviewed under F05 and subsequent work. Confirm product intent where a fixture or generic form does not capture domain fields. Approve schema and OpenAPI before integration. |

See the [frontend route inventory](ROUTE_INVENTORY.md) for the original screen list and the [backend integration plan](BACKEND_INTEGRATION.md) for the earlier domain-level proposal.
