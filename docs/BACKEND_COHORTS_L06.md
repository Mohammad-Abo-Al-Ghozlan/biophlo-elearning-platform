# L06 cohorts and membership API

| Methods | Path under `/api/v1` | Result |
| --- | --- | --- |
| GET, POST | `/admin/cohorts` | Lists cohorts or creates one with status 201 |
| GET, PATCH, DELETE | `/admin/cohorts/{id}` | Reads or updates cohort metadata, or deletes the cohort and its roster with status 204 |
| GET, POST | `/admin/cohorts/{id}/members` | Lists the roster or adds a batch of learners |
| DELETE | `/admin/cohorts/{id}/members/{learnerId}` | Removes a membership with status 204 |

Create requires `name`. Optional fields are `description`, `status`, `starts_at`, and `ends_at`. Status may be `draft`, `active`, or `archived` and defaults to `draft`. Dates accept second-precision RFC 3339 timestamps with an explicit offset and are returned in UTC. If both are set, the end must be later than the start. PATCH preserves omitted fields. Send `null` to clear a date or the description.

Lists return `data` and pagination `meta` with `page`, `per_page`, and `total`. Cohorts sort by name and ID. Memberships sort by learner ID and include the membership ID, cohort ID, learner ID, and join time.

## Add members

Send `learner_ids` as a JSON list containing 1–100 distinct learner UUIDs.

```json
{
  "learner_ids": ["a1d739d8-ce37-47d3-81fe-292d64bea720"]
}
```

The batch returns 200 with a `data` array of the requested membership rows. An eligible retry returns existing IDs and join times. A malformed, repeated, or ineligible ID returns a 422 field error and rolls back the batch. Draft and active rosters support writes. Archived rosters can be read, and attempts to add or remove members return 409. Deleting a cohort also removes its roster rows.

## Identity and course access

- `manage-cohorts` authorizes all cohort operations. It is required to list all cohorts and to create, update, or delete one.
- `view-cohort` authorizes reading one cohort and its roster. `manage-cohort-members` authorizes adding and removing members in one cohort. Each scoped gate receives the authenticated actor and the cohort UUID.
- `assign-cohort-learner` receives the authenticated actor, learner UUID, and cohort record. I05 resolves the UUID against authoritative learner identities and verifies eligibility and assignment scope. Missing identity returns 401, missing route permission returns 403, and a missing or rejecting learner gate produces a 422 field error.

The application currently ships with no cohort authorization grants. The learner UUID can receive a foreign key once I05 provides the authoritative identity table. L06 persists roster membership. L07 owns course entitlement decisions and any approved integration with cohort membership.
