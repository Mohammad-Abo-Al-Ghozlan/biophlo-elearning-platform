#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
# shellcheck source=local-cluster.sh
source scripts/local-cluster.sh

biophlo_lab_start "${BIOPHLO_DRILL_PORT:-55439}"
php artisan fixtures:seed-foundation
archive="$biophlo_lab/biophlo.dump"
start_time="$(date +%s)"

# Explicit loopback host, isolated port and fresh source/target names only.
pg_dump --host=127.0.0.1 --port="$PGPORT" --dbname=biophlo_dev --format=custom --schema=biophlo --file="$archive" --no-password
pg_restore --list "$archive" > "$biophlo_lab/archive-index.txt"
grep -q 'TABLE DATA biophlo course_versions' "$biophlo_lab/archive-index.txt"
createdb -- biophlo_restore_drill
pg_restore --host=127.0.0.1 --port="$PGPORT" --dbname=biophlo_restore_drill --exit-on-error --single-transaction --no-password "$archive"

inventory_sql="SELECT jsonb_build_object(
  'migrations', (SELECT count(*) FROM biophlo.migrations),
  'published_courses', (SELECT count(*) FROM biophlo.courses WHERE status = 'published'),
  'course_releases', (SELECT count(*) FROM biophlo.course_versions),
  'taxonomy', (SELECT count(*) FROM biophlo.taxonomies),
  'synthetic_users', (SELECT count(*) FROM biophlo.users),
  'snapshot_digest', (SELECT md5(coalesce(string_agg(id::text || snapshot::text, '' ORDER BY id), '')) FROM biophlo.course_versions)
);"
source_inventory="$(psql -X -w -v ON_ERROR_STOP=1 -At -d biophlo_dev -c "$inventory_sql")"
restore_inventory="$(psql -X -w -v ON_ERROR_STOP=1 -At -d biophlo_restore_drill -c "$inventory_sql")"
[[ -n "$source_inventory" && "$source_inventory" == "$restore_inventory" ]]

runtime_probe="$(PGUSER=biophlo_runtime PGPASSWORD="$DB_PASSWORD" psql -X -w -v ON_ERROR_STOP=1 -At -d biophlo_restore_drill \
  -c "SELECT current_user = 'biophlo_runtime'
    AND EXISTS (SELECT 1 FROM biophlo.foundation_markers WHERE name = 'api-foundation-v1')
    AND NOT has_schema_privilege(current_user, 'biophlo', 'CREATE')
    AND NOT has_table_privilege(current_user, 'biophlo.migrations', 'SELECT')
    AND NOT has_table_privilege(current_user, 'biophlo.security_audit', 'UPDATE');")"
[[ "$runtime_probe" == t ]]
echo "Restore verified: release snapshots, fixture counts, migrations, and runtime privileges match."
printf 'Disposable database backup and restore elapsed: %s seconds.\n' "$(( $(date +%s) - start_time ))"
printf '%s\n' "$restore_inventory"
