# L01 course metadata API

The admin course API implements the draft metadata CRUD described on page 19 of the [engineering handbook](Biophlo_Backend_Engineering_Handbook.pdf#page=19).

| Method | Path under `/api/v1` | Result |
| --- | --- | --- |
| GET | `/admin/courses` | Courses ordered by most recent update, with an ID tie-breaker |
| POST | `/admin/courses` | Creates a draft and returns 201 |
| GET | `/admin/courses/{id}` | Returns course metadata |
| PATCH | `/admin/courses/{id}` | Updates draft metadata |
| DELETE | `/admin/courses/{id}` | Removes a draft and its taxonomy links, then returns 204 |

List responses contain `data` and `meta` with `page`, `per_page` and `total`. Set `per_page` between 1 and 100. The default is 50. Single-course responses wrap the course in `data`.

## Draft fields

- Create requires `title`, `slug` and `locale`. Slugs use lowercase ASCII letters, digits and single hyphen separators and are unique across all courses. Drafts default to private visibility.
- Optional metadata includes `subtitle`, `short_description`, `description`, `objectives`, `requirements`, `estimated_study_minutes` and `assessment_strategy`. Objectives and requirements are lists of strings and default to empty lists.
- `subject_id`, `category_id`, `curriculum_id`, `exam_board_id`, `grade_id` and `level_id` each hold one C01 taxonomy UUID. Assignments require an active taxonomy in the corresponding list. Archived values already assigned remain readable and can be cleared. A linked taxonomy cannot be deleted.
- Access metadata includes `visibility` (`private`, `unlisted` or `public`), `enrollment_opens_at`, `enrollment_closes_at` and `seat_limit`. Dates accept second-precision RFC 3339 timestamps with an explicit offset and are returned in UTC. If both are set, closing must follow opening. Enrollment and entitlement enforcement belongs to L07.
- SEO fields are `meta_title`, `meta_description` and `canonical_url`. PATCH preserves omitted fields. Send `null` to clear a nullable field and `[]` to clear an objectives or requirements list.

The API uses 422 field errors for invalid inputs and duplicate slugs, 404 for unknown course IDs, and 409 for edits or deletes of courses outside draft status. L03 owns publication and status changes. The metadata routes reject publication fields and the runtime database role cannot write course status through this migration.

## I05 integration

Every route requires an authenticated principal with the server-side `manage-courses` ability. This is a course-wide administration grant because the list includes all courses. Missing identity returns 401 and missing permission returns 403. The application currently defines no grants for this ability.

New non-null `instructor_id` values require the `assign-course-instructor` ability invoked with the authenticated principal, the proposed UUID and the target course. I05 must resolve the UUID against its identity records and verify both instructor eligibility and assignment authority. On create, the target is an unsaved course. An unconfigured or rejecting resolver yields a 422 field error. The nullable instructor UUID has no identity foreign key until I05 provides the authoritative schema.
