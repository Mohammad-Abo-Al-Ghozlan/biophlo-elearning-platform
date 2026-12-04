# I01 — Learner identity and browser sessions

Laravel owns identity. Supabase provides PostgreSQL, not Auth. Fortify supplies account flows and Sanctum supports first-party cookies on the API. The prototype frontend does not use these routes yet. For the current reset, MFA, session and permission behavior, see [the I02–I05 runbook](BACKEND_SECURITY_AND_RELEASE.md#browser-identity).

## Browser contract

Follow the [local backend runbook](BACKEND_DEVELOPMENT.md#local-setup-f02f03). Generate a local `APP_KEY`, apply the migrations, and set `APP_URL` to the public-facing origin. The app assumes one browser origin; serve or proxy the frontend and API under that origin before wiring the UI. The separate Vercel demo is not an allowed credentialed origin.

| Request | Result |
| --- | --- |
| `GET /sanctum/csrf-cookie` | Sets the session and CSRF cookies. Send the URL-decoded `XSRF-TOKEN` as `X-XSRF-TOKEN` for mutations. |
| `POST /register` | Accepts name, email, password and password confirmation. Creates a learner, starts an unverified session, and sends a verification notification. Returns 201. |
| `POST /login` | Accepts email and password. Unknown accounts, wrong passwords, and suspended accounts share the same credential failure. A successful login rotates the session. |
| `GET /email/verify/{id}/{hash}` | Uses the signed URL in the notification. It expires after 60 minutes and only verifies the signed-in account it was issued for. |
| `POST /email/verification-notification` | Sends another link for the signed-in unverified account. Already-verified accounts receive 204. |
| `GET /api/v1/me` | Lists the signed-in identity and role keys only when the account is active and verified. Returns 401 for guests or 403 for unverified or suspended accounts. |
| `POST /logout` | Invalidates the current session and regenerates the CSRF token. Returns 204. |

Use `Accept: application/json` and same-origin browser credentials. The `/api/v1` session middleware must see the configured host via the browser's `Referer` or `Origin`; include one in manual HTTP tests. See the [OpenAPI baseline](API_BASELINE.openapi.json) for exact response shapes.

For local email verification, set `MAIL_MAILER=smtp` and point it at an isolated SMTP inbox (for example, Mailpit on port 1025). The default local array transport does not deliver email, and signed links should never be logged. If SMTP fails after registration, the account may already exist: sign in and request a fresh link after fixing mail transport.

## Enforcement

- Argon2id hashes; canonical ASCII emails; learner-only signup enforced by application validation and a PostgreSQL row policy. Nonlocal sessions use Secure, HttpOnly, host-only, SameSite=Lax cookies. PostgreSQL stores encrypted session payloads without IP addresses or user agents.
- Login has per-IP and per-email/IP limits. Registration has a per-IP limit, and verification/resend share a per-account limit. The default database cache shares the counters across processes.
- No persistent “remember me” sessions or browser bearer tokens. The identity and notification APIs require an active, verified account. Role labels in the identity response do not authorize actions. Existing admin endpoints remain denied unless a trusted capability is explicitly granted; I05 supplies the actual policy map.
- I02–I05 extend this baseline with one-use recovery, enforced staff MFA, one active session and role permissions. Hosted validation and frontend wiring remain pending.
