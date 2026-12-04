# BIOPHLO Admin User Acceptance Log

**Owner tester:** Ola. **Technical reviewer:** Mohammad Abo Al Ghozlan. **Owner result:** Pending.

The primary exercise is to build and publish a course, grant access to a learner, verify the learner can launch it, then revoke the grant and confirm access is blocked. Ola runs it independently using the [admin owner handbook](ADMIN_OWNER_HANDBOOK_T07.md). The remaining cases cover everyday administration.

## Set up the staging session

- Record the staging URL, deployed build or revision, and test date with time zone. Use the environment approved for acceptance.
- Confirm T04 has connected the required screens to live records, including permissions and error states. Confirm T05 has verified the staging deployment and rollback. The current project evidence covers a frontend preview and local backend checks, so owner acceptance is waiting for an integrated staging candidate. [T04, T05, and T07 task definitions](Biophlo_Backend_Engineering_Handbook.pdf#page=32), [Deployment runbook](BACKEND_DEVELOPMENT.md)
- Prepare an owner account, two synthetic learners, a staff account without export permission, an approved test PDF and badge image, and a synthetic support ticket. Use distinct browser sessions for the owner and each learner.
- Use unique names such as `T07 Course`, `T07 Resource`, and `T07 Badge` with a run suffix. Record record IDs or expiring links only in the appropriate secure evidence location. Use synthetic data in screenshots.

## Owner exercises

Use the handbook during the run. If a step needs developer intervention, record the blocker and repeat that case after it is fixed. Check the primary workflow with the keyboard as well as the usual controls. Focus should be visible, primary actions should work without a mouse, and errors should identify the missing field or permission.

| Case | Ola’s exercise | Pass evidence | Owner result |
| --- | --- | --- | --- |
| UAT-01 Content | Change a test page, preview it, and publish it to its intended audience. | A fresh session shows the approved revision, and the link and audience match the draft. | Pending staging |
| UAT-02 Resource | Upload the test PDF, attach it to a restricted resource, and publish it. | An authorized learner downloads the correct file, and the other learner is denied. | Pending staging |
| UAT-03 Course | Create a draft, add two modules, reorder lessons, and save. Reopen the draft in a fresh session, then publish it with the chosen visibility. | Identical metadata and order persist. Catalog or direct-link visibility matches the release, and the approved preview opens. | Pending staging |
| UAT-04 Access | Grant one learner access to the course from UAT-03, verify launch, and revoke the grant. | The learner launches within the grant window, the other learner is denied, and a new launch is blocked after revocation. The original enrollment remains in history. | Pending staging |
| UAT-05 Badges | Configure a badge with the test image and criteria. Issue an approved test award and retire the definition. | The wallet shows the award, and the award stays visible after retirement. Bonus-resource rules show the intended target and threshold where enabled for staging. | Pending staging |
| UAT-06 Support | Assign the test ticket, reply, resolve it, then reopen it. | The learner sees the reply and complete history. Another learner cannot open the ticket. | Pending staging |
| UAT-07 Exports | Request an enrollments export for the test scope and download the generated CSV. | Headers, rows, and date range match the report. Staff without export permission are denied. | Pending staging |

For each execution record the case, build, date and time, tester, actual result, and evidence link or synthetic record ID. Record **Pass**, **Fail**, or **Blocked**, whether anyone assisted, and the reason for any failure. For defects include reproduction steps and the next owner once assigned.

| Case and date | Build and tester | Actual result and outcome | Evidence | Assistance or follow-up |
| --- | --- | --- | --- | --- |
|  |  |  |  |  |

## Verification before owner testing

| Date | Check | Result |
| --- | --- | --- |
| 4 December 2026 | Frontend route inventory and production build | 136 routes verified, including 72 admin routes. TypeScript and the frontend build passed locally. |
| 4 December 2026 | Local admin preview in Edge | All 12 admin screens linked by path in the handbook rendered their expected headings. A synthetic course draft survived refresh in the same browser and was absent from the course list. This confirms the preview's browser-local behavior. |
| 4 December 2026 | Laravel tests and disposable PostgreSQL migrations and tests | 66 non-PostgreSQL and 36 PostgreSQL tests passed. The migrations applied to an empty database and a second run found no pending migrations. |

## Feedback and acceptance

Ola records which task was hardest to complete, where a label or instruction caused hesitation, and the change needed before handover. Capture feedback against the relevant case with enough detail to test the change again.

| Sign-off item | Current record |
| --- | --- |
| Ola’s feedback | Pending owner session |
| Independent course and access exercise | Pending UAT-03 and UAT-04 |
| Mohammad’s technical review | Pending |
| Owner decision and date | Pending |
