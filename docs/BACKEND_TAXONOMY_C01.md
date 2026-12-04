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
- Archive affects taxonomy discovery, not relation integrity: it leaves the UUID in place for courses/resources already using it. Downstream writers (including L01 and C06) must use a real FK to `biophlo.taxonomies(id)` **ON DELETE RESTRICT**, index the FK and validate the expected type and active status before assigning new relations. Do not use `CASCADE` or `SET NULL` for the taxonomy FK. C01 verifies the delete-conflict behavior with a real restrictive FK in integration tests; there are no course/resource consumer migrations yet.
- Public reads do not require sign-in. Admin requests resolve the user on Laravel's server-side guard and require the `manage-taxonomies` ability. Unauthenticated requests return 401; authenticated callers without permission return 403. The branch deliberately defines no grants: I01/I05 must connect the approved authenticated session/CSRF and policy before any admin is enabled. Do not assign this ability to a frontend role flag or a user-supplied header.
- Run the migration via the existing migrator login before serving the new routes. Runtime access is limited to row operations and updates of the permitted columns. Rolling back the migration drops the taxonomy table and its data; the rollback test runs only on a disposable database. No taxonomy seeds, Supabase Auth, frontend wiring, or deployment are included.

See [backend setup and PostgreSQL verification](BACKEND_DEVELOPMENT.md) and the [progress log](BACKEND_PROGRESS.md).
