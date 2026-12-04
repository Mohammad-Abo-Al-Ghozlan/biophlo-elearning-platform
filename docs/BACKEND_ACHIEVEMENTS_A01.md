# A01 badge definitions and artwork

| Methods | Path under `/api/v1` | Permission |
| --- | --- | --- |
| GET, POST | `/admin/achievements` | `manage-badge-definitions` |
| GET, PATCH, DELETE | `/admin/achievements/{id}` | `manage-badge-definitions` |
| GET, POST | `/admin/badge-rewards` | `manage-badge-rewards` |
| GET, PATCH, DELETE | `/admin/badge-rewards/{id}` | `manage-badge-rewards` |
| POST | `/admin/badge-awards` | `award-badges` |

`/admin/badges` and `/admin/reward-rules` are aliases for the corresponding configuration routes. Lists return `data` and pagination `meta` with `page`, `per_page`, and `total`. POST creates configurations with status 201. PATCH preserves omitted fields. DELETE retires a configuration with status 204, sets `active` to false, and preserves the record for history. Retired configurations are readable and further edits return 409.

## Badge definitions

Creation requires `name`, `course_id`, `image_media_id`, and `criteria`. `description` is optional. `active` defaults to false. The course UUID must reference an existing L01 course. The course remains referenced when the badge is retired.

`criteria` accepts a complete configuration. `manual` takes no thresholds. `course_completion` requires an integer `min_completion_percent` from 1 to 100 and accepts an optional integer `min_final_score_percent` from 0 to 100. PATCH replaces the entire criterion when `criteria` is supplied.

```json
{
  "name": "Course Explorer",
  "course_id": "a1d739d8-ce37-47d3-81fe-292d64bea720",
  "image_media_id": "a1d739d8-ce37-47d3-81fe-292d64bea721",
  "criteria": {
    "type": "course_completion",
    "min_completion_percent": 100,
    "min_final_score_percent": 80
  }
}
```

C04 supplies `BadgeArtworkResolver` to authorize the actor's attachment and return verified media metadata. A01 accepts ready PNG, JPEG, and WebP images from 1 byte through 2 MiB. Unavailable artwork validation returns 503 when creating, changing artwork, or enabling a badge. Invalid assets return a 422 error on `image_media_id`. C04 owns upload, signature verification, and media delivery.

## Reward rules and manual awards

Create a reward rule with `name`, positive `required_badges`, `reward_kind: "bonus_resource"`, and the resource UUID as `target_id`. `description` is optional. `active` and `repeatable` default to false. The `assign-badge-reward-resource` gate must authorize the actor to use the resource as a reward. Monetary rewards, free-course unlocks, and custom rewards are outside the accepted kinds. A02 owns eligibility, fulfillment, and earned or redemption counts.

Manual award requests accept `badge_id`, `learner_id`, `reason`, and a UUID `client_request_id`. The endpoint passes the authenticated actor and request fields to A02's `ManualBadgeAwarder` service. A02 validates the definition and learner, records the audit reason, and handles retries by request ID. An unconfigured service returns 503.

I05 provides the administrative permission grants. The configuration endpoints return 401 for missing identity and 403 for missing permission.
