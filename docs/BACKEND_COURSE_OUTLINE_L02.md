# L02 modules and lessons API

Course managers can read outlines and update draft modules and lessons. The API uses the same `manage-courses` permission as L01. A module ID supplied under a different course or a lesson ID supplied under a different module returns 404. Edits to courses outside draft status return 409.

| Methods | Path under `/api/v1` |
| --- | --- |
| GET, PUT | `/admin/courses/{courseId}/outline` |
| GET, POST | `/admin/courses/{courseId}/modules` |
| GET, PATCH, DELETE | `/admin/courses/{courseId}/modules/{moduleId}` |
| GET, POST | `/admin/modules/{moduleId}/lessons` |
| GET, PATCH, DELETE | `/admin/modules/{moduleId}/lessons/{lessonId}` |

Modules have a required `title` and an optional `description`. Lessons have a required `title` and `type` of `video`, `article`, `quiz` or `assignment`. They also accept a nullable nonnegative `duration_seconds` and a boolean `preview_enabled` that defaults to false. The first lesson of the first module can be marked for preview. L08 owns learner preview access and content delivery.

POST appends the item and returns 201. PATCH updates supplied metadata. DELETE returns 204 and closes the gap in sibling positions. Removing a module also removes its lessons. A course supports up to 50 modules, each with up to 50 lessons.

## Save and reorder the outline

GET returns `data` with `course_id`, `version`, and `modules` sorted by position, each with its ordered `lessons`. A new course starts at version 0. Every successful outline or module/lesson write advances the version.

PUT replaces the complete outline in one transaction. Send the current `version`, include the IDs of items to keep, and omit IDs for new items. Existing items omitted from the outline are removed. Positions within each list must run consecutively from 1. Use `[]` for an empty list. Include `preview_enabled: false` or omit the flag when moving a preview lesson away from the first slot. An invalid or reused child ID or invalid position returns 422. A stale version returns 409, so reload before retrying.

```json
{
  "version": 0,
  "modules": [
    {
      "title": "Introduction",
      "position": 1,
      "lessons": [
        {
          "title": "Course overview",
          "type": "video",
          "duration_seconds": 90,
          "preview_enabled": true,
          "position": 1
        }
      ]
    }
  ]
}
```
