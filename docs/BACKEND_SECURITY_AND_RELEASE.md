# BIOPHLO identity, publication and storage

This slice implements I02–I05, C04, L03 and T01 behind the Laravel backend. It does not switch the Vercel prototype over to live data, provision a hosted environment, or enable payments, course launch, or enrollment.

| Boundary | Decision |
| --- | --- |
| I05 permissions | Read permissions from PostgreSQL. Public signup cannot assign a staff role. Owner/admin manage courses and media; instructors work only on assigned courses and their own uploads. No HTTP endpoint mutates roles in this slice. A database guard protects the final active, verified owner. |
| I02 recovery | Account-bound, short-lived verification and reset secrets are stored as digests and consumed transactionally. Reset replaces the password, invalidates every session, and records a security notice. URLs use the configured origin, never a request-provided redirect. |
| I03 MFA | TOTP is mandatory for staff and optional for learners. Password-only authentication creates a short-lived pending session with no API access. TOTP enrollment must be confirmed; recovery codes are shown once, stored as digests, and consumed on use. |
| I04 sessions | Serialize successful sign-in and reset on the identity row. Once authentication is complete, rotate the session and replace its active pointer. Check the pointer on each browser request that has an authenticated identity. Never log cookie values or persist device IP addresses in session history. |
| L03 publication | Course releases are immutable snapshots of metadata, outline and prerequisite version. Scheduled publication runs the same validation and checks the original actor's current authority. Repeated scheduler runs cannot create another release. |
| C04 storage | The backend accepts authenticated, expiring, single-use upload intents. Uploads pass signature and size validation before distribution. Documents remain unavailable while quarantined. Signed private downloads are bound to the requesting account and recheck authorization. |
| T01 HTTP | Laravel and the consuming browser use one approved HTTPS origin. Forwarded information is honored only from configured proxies. Cookie, CSRF, origin, rate, header and error-log controls complement role policies, without changing the prototype's SCORM embed rules. |

## Browser identity

Initialize CSRF at `GET /sanctum/csrf-cookie` and send the decoded `XSRF-TOKEN` as `X-XSRF-TOKEN` on mutations. Use same-origin credentials. Refresh client-side CSRF values after login, MFA completion, and sign-out. Laravel keeps the session cookie `HttpOnly`, host-only and `SameSite=Lax`, with `Secure` enforced outside local tests.

| Request | Contract |
| --- | --- |
| `POST /forgot-password` | `email`; always returns the same 202 message for a syntactically valid email. If eligible, the account receives a 30-minute reset link. The frontend must extract the URL fragment for the reset form. |
| `POST /reset-password` | `email`, `token`, `password`, `password_confirmation`; consumes a valid token once. Returns 204 and revokes old sessions. |
| `GET /email/verify/{id}/{hash}` | Requires the signed, account-bound nonce mailed to the user and the matching signed-in browser. Links expire, are replaced on resend, and cannot be replayed. |
| `POST /login` | Returns 200 for a completed password-only learner sign-in or 202 with `two_factor` and `enrollment_required` when MFA must finish. The pending session is valid for five minutes and is not authenticated. |
| `POST /mfa/setup`, `POST /mfa/confirm` | Setup returns a secret and local QR payload. For a signed-in learner, supply `current_password` to start setup. Confirm with `code` and store the returned recovery codes offline. First-time staff completes both routes in its pending sign-in. |
| `POST /mfa/challenge` | Supply `code`: either a fresh six-digit TOTP or an unused recovery code. Completes sign-in and replaces the previous session. |
| `POST /mfa/recovery-codes`, `DELETE /mfa` | Require a completed session, `current_password` and fresh TOTP. Rotation invalidates old recovery codes; staff may not disable MFA. |

Deployment of I04 requires users to authenticate again; preexisting cookies without a current active-session pointer are rejected. A request that was already authorized before a replacement is not retroactively canceled. A suspended identity's pointer, sessions and outstanding links are removed in the same database transaction as the suspension.

## Roles and provisioning

Owners and administrators manage the existing administrative modules, including publication and scoped course exceptions. Instructors can read and edit assigned courses and manage their own private media, but cannot change course assignments or publish. Learners have no admin permissions. This branch does not expose role changes, invitations or staff account administration (I06).

To provision the **first** owner in an isolated environment, create and verify a learner account first. Run `php artisan identity:bootstrap-owner <verified-user-uuid> --confirm` using the restricted migration credentials in a one-off operator shell. The command refuses an existing owner, revokes the previous learner session, and requires the new owner to complete MFA at the next sign-in. Do not give the web runtime migration credentials. Reconcile existing unmatched instructor or cohort UUIDs in staging before validating the added identity FKs; the migration preserves existing data and constrains new references.

## Publication

`POST /api/v1/admin/courses/{id}/publish` accepts `action` (default `publish`): `review`, `draft`, `schedule`, `publish`, or `archive`. For scheduling, supply `publish_at` as an ISO-8601 timestamp with explicit offset and seconds. The validation requires a summary, a lesson in every module, active taxonomy values, eligible instructor if assigned, and already published prerequisite courses. `GET /api/v1/admin/courses/{id}/versions` exposes release history to publishing operators.

Run Laravel's scheduler in the release environment. `php artisan courses:publish-due` can be used directly in a verified environment. A due course whose operator lost permission, or whose content is no longer valid, returns to review. Do not manually set course status; normal runtime DML cannot write those columns. A published release is retained on archive and when returning a course to draft. Public catalog and live learner launch remain separate work.

## Storage

Use a dedicated set of three distinct buckets for the server-side S3 adapter; keep anonymous bucket access disabled. Provision private, public-assets and quarantine buckets before enabling remote storage. The API exposes only ready public raster assets through its public image route. Use narrow provider credentials where supported; Supabase project S3 keys are server-only and broader than a single bucket. Keep keys out of frontend builds, logs, and Git. See the [Supabase S3 authentication guide](https://supabase.com/docs/guides/storage/s3/authentication).

1. `POST /api/v1/admin/media/uploads` with `purpose`, `mime_type`, and exact `size_bytes`. Accepted purposes: `badge_artwork` or `public_image` (PNG, JPEG or WebP, up to 2 MiB), and `private_document` (PDF, up to 10 MiB).
2. Submit a multipart `file` to the returned `upload_url` within 10 minutes. Upload IDs are single-use and tied to the initiating actor. PHP and ingress upload limits must accommodate the largest permitted file plus multipart overhead.
3. Configure a maintained ClamAV scanner with `BIOPHLO_CLAMSCAN_PATH`. Without a clean scanner verdict, production uploads remain unavailable in quarantine. Local/test raster validation can be used for development without a scanner; PDFs still remain quarantined. An operator can retry safely with `php artisan media:rescan <media-uuid>`, which revalidates the stored digest and signature before releasing a clean file.
4. `GET /api/v1/media/{id}/download` issues a five-minute same-origin URL only for authorized ready assets. The URL is account-bound and authorization is checked again when redeemed. Learner entitlement to course resources is not granted by C04.

## Production boundary

- Set `APP_URL` to the actual HTTPS origin and route the web frontend and Laravel through that origin. Keep the prototype separate until T04. Enable `APP_DEBUG=false`.
- Set `TRUSTED_PROXY_IPS` to the actual ingress addresses or narrow CIDRs. Keep Laravel inaccessible directly if relying on a proxy. Forward the scheme, port and client IP only from that ingress. Do not log query strings for verification, download or access URLs.
- Store the app key, SMTP credentials, object credentials and database passwords in the deployment secret store. For staging sign-off, test same-origin logins, mail delivery, TLS/proxy handling, a real scan and a real private object round trip. None of these hosted services were configured by this code change.
