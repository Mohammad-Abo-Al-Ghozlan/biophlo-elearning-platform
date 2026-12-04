# BIOPHLO Admin Owner Handbook

This is Ola’s operating guide for managing the learning platform. Use the frontend preview to learn where the controls are. Use the approved staging workspace and test accounts to practise workflows that must save, publish, or change learner access. The [T07 user acceptance log](T07_UAT_LOG.md) contains the exercises and records the results.

## Choose the workspace

| Workspace | Use it for |
| --- | --- |
| Frontend preview | Rehearse navigation with sample data. Some changes stay in the same browser. Buttons that show a success message may only simulate an action. [Frontend preview](https://biophlo.vercel.app/) |
| Staging | Run the exercises with an owner account, a learner in the target audience, and a second learner outside it. Get the staging URL and accounts from the technical lead after staging is ready. |

Use synthetic content, files, and learner identities for training. Before approving an operation, reopen the result in a fresh session or check it as the intended learner. A change that survives a refresh in the same browser may still be local to the preview.

## Publish website content

1. Open **Website content**, then **Home page content** (`/admin/content/home`) or **Static pages** (`/admin/content/pages`). Choose the page and check its audience and language.
2. Edit the title, body, and links. Save a draft and use **Preview** to check the page and its links before publishing.
3. In staging, publish the approved revision. Open the corresponding public or signed-in page in a fresh session and confirm the intended audience sees the approved copy.

The preview keeps edits to the title and body locally. Its publishing and scheduling controls are demonstrations. [Website content screen audit](frontend/F04_ADMIN.md)

## Add a learning resource

1. Open **Media library** (`/admin/media`) and choose an approved test file. In staging, wait for validation and confirm it is ready before attaching it.
2. Open **Free resources** (`/admin/resources`) and choose **Add resource**. Enter the title, summary, and taxonomy. Attach the verified file and choose the intended visibility.
3. Save and publish the resource. Check the download as a learner in the intended audience and verify access is denied to a learner outside the audience for a restricted file.

The preview shows file and resource controls. Verified uploads, file attachment, and permission-checked downloads depend on the storage and resource services. [Media and resource screen audit](frontend/F04_ADMIN.md)

## Build and publish a course

1. Open **Courses** (`/admin/courses`) and choose **Create course**. Enter the title, slug, summary, language, instructor, and applicable taxonomy.
2. Add modules and lessons, set lesson types and durations, then check their order. The first lesson in the first module is the eligible preview slot. Choose **Save draft**.
3. In staging, reopen the draft from the course list in a fresh session. Check the metadata and outline. Review the learner preview before publishing the approved version with the intended visibility.
4. Check the catalog or direct course link as appropriate for that visibility. Verify the approved preview opens and a full lesson requires the expected learner access.

Draft metadata and transactional outline editing exist in the local backend. The frontend editor uses browser storage and opens a fixed example for its learner preview. Publication, catalog visibility, and launch need their live integrations. [Course metadata and outline APIs](BACKEND_COURSES_L01.md), [L02 outline behavior](BACKEND_COURSE_OUTLINE_L02.md)

## Group learners and grant access

1. If the release uses cohorts, open **Cohorts and learner groups** (`/admin/cohorts`), choose the cohort, and check the intended learners. Cohort membership records the roster.
2. In staging, open **Enrollments and access** (`/admin/enrollments`). Select the intended learner and course, enter the approved access dates and reason, and record the resulting grant reference.
3. Sign in as that learner and verify the course can launch during the grant window. Check that the other learner cannot launch the protected lesson. Revoke the test grant, record the reason, and verify a fresh launch is blocked while the enrollment history remains visible.

Use the window approved for the test and confirm its time zone. Manual grants belong to L07. The preview's enrollment form creates a demo row. [Cohort API](BACKEND_COHORTS_L06.md), [Access policy and enrollment contract](BACKEND_FOUNDATION_DESIGN.md), [Enrollment screen audit](frontend/F04_ADMIN.md)

## Configure badges and rewards

1. Open **Achievements and badges** (`/admin/achievements`) and choose **Create badge**. Select the intended course and verified artwork. Choose manual criteria or course completion with the approved threshold and optional final score.
2. Review the draft before enabling it. If testing a manual award, use **Student badge records** (`/admin/student-badges`) with the approved learner and reason. Verify the badge appears in the learner's wallet after staging has processed the award.
3. Use **Badges & rewards** (`/admin/badge-rewards`) to configure an approved bonus resource. Record the badge threshold and target resource. When retiring a definition, confirm existing awards remain visible.

Badge configuration exists in the backend. Live artwork verification and manual awards depend on their media and award services. The preview's badge counts and reward outcomes are sample values. [Badge configuration API](BACKEND_ACHIEVEMENTS_A01.md), [Badge and award screen audit](frontend/F04_ADMIN.md)

## Handle a support request

1. Open **Support requests** (`/admin/support`) and select the ticket created by the test learner. Confirm its owner, status, and history before assigning it.
2. Send a short reply and verify the learner sees it on the same ticket. Resolve the ticket, then reopen it if a follow-up is needed. Check that the history stays attached to the ticket.
3. Confirm a different learner cannot open the conversation. Use approved attachments only when the storage service is available.

The preview can display and select sample tickets. Assignment, replies, and status changes require the live ticket service. [Support screen audit](frontend/F04_ADMIN.md)

## Export a report

1. Open **Report export center** (`/admin/analytics/exports`). In staging, choose an approved report, such as enrollments, and narrow it to the test date range and cohort where supported.
2. Request the CSV. Wait for the export to finish, then download it with the authorized account before the link expires.
3. Compare the file headers and rows with the test report. Verify a staff account without export permission cannot retrieve the file. Keep acceptance evidence limited to synthetic data.

The export center preview uses sample report data and simulated controls. Queued exports and permission-checked downloads require the reporting and export services. [Report export screen audit](frontend/F04_ADMIN.md)
