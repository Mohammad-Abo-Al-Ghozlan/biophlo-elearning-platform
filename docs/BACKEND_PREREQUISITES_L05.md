# L05 — Course prerequisites

Mohammad owns L05; Somaya is the peer reviewer. This backend slice builds the prerequisite graph and an auditable learner exception. It does not publish courses, create entitlements, or treat prototype SCORM progress as completion.

## Design

| Decision | Implementation |
| --- | --- |
| Completion | All directly listed prerequisite courses must have a trusted server-recorded completion for the learner. A prerequisite's own historical entry requirements are not rechecked if the learner already completed it. Scores, including SCORM scores, are not completion. |
| Edges and version | Directed links `course_id → prerequisite_course_id`, with a composite key, self-edge check and restrictive course FKs. Configuration is changed only on a draft; each effective change increments that course's version. An unchanged replacement does not increment it. |
| Concurrency | One transaction-scoped PostgreSQL advisory lock serializes graph writers. A recursive query checks reachability under that lock before replacement. Snapshot readers share the lock. Take this lock before course row locks in any caller that also locks the course (including future L03 publication). |
| Exceptions | A separately authorized operator can grant or revoke an exception for one learner and course. The latest grant applies only to its prerequisite version. A later grant or revoke supersedes it. A reason and authenticated actor are recorded in an append-only event; the runtime cannot update or delete existing audit events. |
| Launch boundary | The future launch flow must pass a **server-loaded release snapshot** to `CoursePrerequisiteAccess::assertSatisfied` after checking identity, visibility, and entitlement, before reserving a launch. Include the snapshot in L03's immutable release record. R06 must supply the trusted completion reader. Until then the default reader grants no completion credit. An exception waives only prerequisites. |

## API

All endpoints below require an active, verified session. They deny by default until I05 supplies scoped permissions. The current `/admin/prerequisites` frontend is a prototype and is not wired to these endpoints.

| Endpoint | Contract |
| --- | --- |
| `GET /api/v1/admin/courses/{id}/prerequisites` | `data: {course_id, version, prerequisite_course_ids}`; an unconfigured course starts at version 0. |
| `PUT /api/v1/admin/courses/{id}/prerequisites` | Replace a draft's complete set using `expected_version` and `prerequisite_course_ids` (up to 50). Use an empty list to clear. Invalid IDs, self-links, duplicates, and cycles are 422; stale versions or a non-draft course return 409. |
| `GET /api/v1/admin/courses/{id}/prerequisite-overrides/{learnerId}` | Paginated audit history, newest decision first. Requires separate override permission. |
| `POST /api/v1/admin/courses/{id}/prerequisite-overrides/{learnerId}` | `decision` (`grant` or `revoke`), `expected_version`, and a 10–500 character `reason`. Returns 201 with the immutable event. Duplicate grants and redundant revocations return 409. Do not enter private student details in the reason. |

L03 publication, I05 authorization and the real learner launch route are not shipped by L05. Review these integration boundaries before enabling the course APIs for production traffic.

For L03, capture the prerequisite snapshot in the publication transaction before locking the course row. For launch, run the guard and reserve the launch in one local transaction, then call the provider after commit. Do not call a completion provider over the network while holding the graph lock.
