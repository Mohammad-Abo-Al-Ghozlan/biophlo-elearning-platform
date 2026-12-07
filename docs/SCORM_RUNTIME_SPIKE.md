# R01 — SCORM runtime feasibility spike

## Provider ADR: shortlist, not a production approval

Choose **SCORM Cloud for the first sandbox**, using its SCORM 2004 4th-edition managed player. Keep Rustici Engine managed hosting as a fallback if Cloud cannot meet the residency, isolation, or integration gates. Reject building a SCORM engine for this project: the browser shim is a prototype, with no secure enrollment, standards conformance, cross-device state, or trusted reporting.

| Criterion | SCORM Cloud candidate | Rustici Engine managed-hosting fallback |
|---|---|---|
| Formats | Rustici documents SCORM 2004 (including 4th edition), xAPI and cmi5 support. Only SCORM 2004 is in the first launch scope. | Rustici documents managed standards playback; get a sandbox and test the same packages before choosing. |
| Launch and state | Create one registration per learner/package version in Laravel later. Create a fresh, short-lived iframe launch link on each authorized visit to the same registration. Cloud's player, not the React shim, must prove resume and rollup. | Confirm launch token lifetime, origin, termination and reporting with the vendor for the quoted environment. |
| Progress and callbacks | Registration postbacks can use HTTP Basic over TLS and report the same shape as GetRegistrationProgress. Use a dedicated postback secret, verify the known registration, enqueue, and reconcile from the API. Do not treat callback order as a source of truth or assume a signed payload. | Confirm equivalent postback authentication/schema, retries and export. |
| Residency | Rustici documents primary US-East-1 and US-West-2 recovery for its Cloud service. CDN locations are not data residency. Clarify account-specific regions, backups, subprocessors, retention/deletion and export before any real learner data. Connected packages also use Articulate hosting. | Available region, data handling, retention and contract require a written quote; no EU or MENA hosting claim. |
| Cost model | Vendor list: free trial (3 courses, 10 active registrations); Little listed at USD 99/30 days with 75 new registrations included + USD 3 per excess; Medium USD 360/30 days with 375 included. Verify current figures and tax before relying on them. 50 learners × 3 newly registered courses is 150 registrations, about USD 324 on Little before tax under those rates, not 50 registrations. Launch/resume of the same registration does not create another. Versions and pilots may increase counts. | Initial and annual fee; managed hosting cost/region are quote-based. Check total cost and exit/export terms rather than assuming it's cheaper. |

Production preference is **standard SCORM 2004 4th-edition ZIPs** to pin versions for existing attempts and roll back. Connected exports are a separate decision: an author must publish updates in Rise; the LMS version does not automatically change and structural changes can break resume or require an approved reset. A new Rise course does not become a new BIOPHLO catalog entry. Do not enable xAPI/cmi5 merely because the vendor lists them; test the actual export, launch, state, completion, and score semantics and approve data flows first.

## Evidence collected

The original sample ZIPs stay out of this commit. Read-only inventory:

| Rise sample | Actual ZIP evidence | What the automated browser-shim trace covers |
|---|---|---|
| Cobots: Robots as Teammates | SHA-256 `99b46c531eb7d9c2ac6a50d2cca1d4a1259edc6c77bbb214aef2ea01fb92d2df`; SCORM 2004 4th Edition; one SCO, `indexAPI.html`; reference to `packages.articulateusercontent.com`. | Single-lesson bookmark and suspend restore; completion retained; unreported score stays absent. |
| Digital Citizenship for Schools | SHA-256 `919cbd619352c58077943d607bb2d7493333ac0b11bf78cfb715d98116236ebc`; same standard, launcher, and connected host; one SCO. | Cross-lesson bookmark, isolated course keys, and synthetic completion/pass/scaled score retained on reopen. A single SCO manifest does not describe Rise lesson count. |

The traces exercise Biophlo's existing shim, not a managed provider or SCORM conformance. They exposed a real bug: persisted `cmi.entry` overwrote the new launch's `resume` value. The demo now recomputes it after restoring stored fields. Scores retained by the shim and scores emitted by a real course are separate claims; the commercial acceptance gate is **not closed**.

```bash
npm run verify:runtime
python3 -B scripts/scorm/inspect_package.py /path/to/cobots.zip /path/to/digital-citizenship.zip
node scripts/scorm/redact_progress.mjs /path/outside-repo/sandbox-registration-progress.json
```

The inventory doesn't extract, execute, fetch remote content, or validate archives for ingestion. Do not reuse it as R02 production upload security. The redactor accepts a sandbox GetRegistrationProgress response; it emits four allowlisted metrics and excludes identities, IDs, URLs, timestamps, interactions, and raw state. Capture callback delivery/ordering separately. Documented Cloud `score.scaled` is a percent in the example payload; the shim's `cmi.score.scaled` test is SCORM-native, e.g. `0.85`. Preserve missing values as null; never set a substitute score for completion-only tracking.

## Remaining sandbox acceptance

**Blocked on an authorized sandbox and Ola's approval to use these exports with the selected provider.** No provider account, spend, registration, or upload was created. The [local release runbook](LOCAL_RELEASE_PREPARATION.md#r01r08--approved-scorm-sandbox) provides the guarded verification command and distinguishes the automated version-pin and webhook tests from actual browser playback. Keep real learners, reusable launch links, secrets, raw payloads and package files out of Git and test logs.

1. In an approved separate sandbox, use synthetic learner IDs. Import both connected examples and request matching *standard* exports; create one registration per version. Record export tracking mode, version and date. For a score check, use a quiz-tracked variant if the supplied package only tracks completion; record an expected null score for any intentionally completion-only package.
2. Launch Cobots, stop within its lesson, exit cleanly, and reopen using a newly issued launch link for the same registration in a fresh browser profile. Finish and compare completion, success and nullable score against the package's tracking configuration.
3. For Digital Citizenship, stop on lesson 2 or later, repeat resume from a fresh profile, finish and compare rollup. Test a known passing score and an intentional failure in the graded variant. Capture iframe, mobile and fullscreen behavior, including third-party-cookie blocking and provider-origin redirects. Check short-lived links and what happens to an already-open provider launch after access is revoked. Reject broad iframe/CSP exemptions.
4. Use the vendor's sandbox postbacks over HTTPS. Check valid Basic-auth result delivery, rejection of invalid credentials, duplicate/delayed delivery with divergence corrected from GetRegistrationProgress, and no promotion of an unreported score. Acknowledge only after a durable inbox write in the later implementation; don't award via browser events.
5. Compare a standard version upgrade/rollback with a connected content-only update and a structural change. Verify the previous registration still resumes or record the approved reset policy. Attach only sanitized results to this doc, with pass/fail and date.
6. Mohammad and Somaya review results. Ola signs off on content mode, data handling and cost. **Go** only if both examples pass launch/resume/completion, graded evidence passes with the proper export, the browser/integration constraints are acceptable, and region/cost are approved. Otherwise investigate managed Engine or narrow launch scope with Ola.

Vendor sources: [supported standards and player choices](https://rusticisoftware.com/solutions/play-elearning-content/), [4th-edition support](https://rusticisoftware.com/blog/scorm-authoring-tool-scorm-player/), [launch API](https://cloud.scorm.com/docs/v2/tutorials/course_registration_launch/create_registration/), [results](https://cloud.scorm.com/docs/v2/tutorials/course_registration_launch/registration_results/), [postbacks](https://cloud.scorm.com/docs/v2/guides/postback/), [Cloud pricing](https://rusticisoftware.com/products/scorm-cloud/pricing/), [Cloud infrastructure](https://rusticisoftware.com/products/scorm-cloud/infrastructure/), [Engine](https://rusticisoftware.com/products/rustici-engine/), [Rise connected package updates](https://www.articulatesupport.com/article/Rise-360-Deploying-Content-with-Connected-Packages).
