# C01 — Taxonomy API

C01 was picked up by Mohammad Abo Al Ghozlan. This is the C01 contract for review, not approval of the full F05 data model or I05 permissions. It applies to six independent lists: `subjects`, `categories`, `curricula`, `exam-boards`, `grades`, and `levels`.

## API contract

Paths below are relative to `/api/v1`.

| Method and path | Behavior |
|---|---|
| `GET /taxonomies` | Public; active rows only. Optional `type`, `page` (default 1, max 10,000), and `per_page` (default 50, max 100). |
| `GET /admin/taxonomies/{type}` | Admin capability required. Includes active and archived rows for the requested type, with the same pagination. |
| `POST /admin/taxonomies/{type}` | Create. Requires `name` and `slug`; optional `sort_order` and `is_active`. Returns 201. |
| `GET /admin/taxonomies/{type}/{id}` | Read a single UUID in the requested type; includes archived rows. |
| `PATCH /admin/taxonomies/{type}/{id}` | Edit any mutable field. Set `is_active: false` to archive or `true` to restore. |
| `DELETE /admin/taxonomies/{type}/{id}` | Permanently remove an unreferenced value (204). If in use, archive it instead (409 `taxonomy_in_use`). |

All row responses use `data: {id, type, name, slug, sort_order, is_active}`. Lists use `data: [...]` and `meta: {page, per_page, total}`. Default order is type, ascending `sort_order`, then slug. An unsupported public filter or invalid/duplicate fields return 422 with `errors.<field>`; an unknown admin type, invalid ID format or ID from another type return 404 for an authorized manager. The default order is 0 and new values are active by default.

### Storage and dependency boundaries

- `biophlo.taxonomies` is private. Its UUID is generated server-side. `type` and `id` are immutable on update. Slugs are lowercase ASCII kebab-case, unique **per type**, including archived rows, and PostgreSQL enforces the rule for concurrent writes.
- Archiving hides a taxonomy from discovery and preserves existing references. Downstream schemas must index the taxonomy FK and use **ON DELETE RESTRICT**. New assignments require a value of the expected type that is still active. L01 uses a composite FK to `biophlo.taxonomies(id, type)` to enforce both the reference and the type. [L01 course metadata API](BACKEND_COURSES_L01.md)
- Public reads are anonymous. Laravel authorizes admin requests through `manage-taxonomies`, which I05 grants to active, verified owners and admins. Missing identity returns `401` and denied permission returns `403`. Browser mutations use the same-origin session and CSRF token.
- Run the migration through the migrator login. Runtime access is limited to the documented row operations and writable columns. Migration rollback drops the taxonomy table and requires a disposable database for testing.

## F07 CRUD reference

`TaxonomyResource` allowlists fields and wraps single results in `data`. `PaginatedResource` standardizes paging limits and returns `data` with `meta.page`, `meta.per_page`, and `meta.total`. Both an empty collection and a page beyond the last result return `200` with `data: []`. The total remains the count before pagination.

`TaxonomyIndexRequest` validates query parameters. `TaxonomyWriteRequest` requires `name` and `slug` on create, validates supplied fields on PATCH, and rejects server-owned fields. The controller persists only validated fields. The database's typed unique slug constraint also maps to `422` with `errors.slug` when requests collide.

A delete rejected by a restrictive taxonomy reference returns `409` with `code: "taxonomy_in_use"`. An ID outside the requested type returns `404`. Use the response status and any documented domain code in client branches. Failed API responses carry `X-Request-ID`. Unexpected exceptions use a generic JSON message and omit debug diagnostics, while field errors and protocol headers remain available.

The PostgreSQL CRUD suite uses real admin and taxonomy fixtures, including a course reference that exercises `taxonomy_in_use`. `Tests\TestCase` provides `assertApiPage`, `assertApiError`, and `assertApiRequestId` for other feature tests. `Tests\PostgresTestCase` provides `fixtureUser` and `fixtureTaxonomy` for disposable database tests.

[OpenAPI CRUD contract](API_BASELINE.openapi.json) · [Backend setup and PostgreSQL verification](BACKEND_DEVELOPMENT.md)
