#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

if [[ "${BIOPHLO_DISPOSABLE_DB:-}" != 1 || "${DB_HOST:-}" != 127.0.0.1 || "${DB_DATABASE:-}" != biophlo_ci ]]; then
  echo 'Use a fresh, disposable local PostgreSQL cluster with DB_HOST=127.0.0.1 DB_DATABASE=biophlo_ci BIOPHLO_DISPOSABLE_DB=1.' >&2
  exit 2
fi

: "${DB_PORT:?Set the fresh cluster port}"
: "${PGUSER:?Set a disposable cluster admin}"
: "${PGPASSWORD:?Set the disposable cluster admin password}"

export APP_ENV=testing APP_DEBUG=false PGCONNECT_TIMEOUT=3
export DB_SSLMODE="${DB_SSLMODE:-disable}"
export PGSSLMODE="$DB_SSLMODE"
if [[ -n "${DB_SSLROOTCERT:-}" ]]; then
  export PGSSLROOTCERT="$DB_SSLROOTCERT"
fi
export DB_USERNAME=biophlo_runtime DB_MIGRATION_USERNAME=biophlo_migrator
DB_PASSWORD="$(php -r 'echo bin2hex(random_bytes(24));')"
DB_MIGRATION_PASSWORD="$(php -r 'echo bin2hex(random_bytes(24));')"
export DB_PASSWORD DB_MIGRATION_PASSWORD

psql_base=(psql -X -w -h "$DB_HOST" -p "$DB_PORT" -d "$DB_DATABASE" -v ON_ERROR_STOP=1)
"${psql_base[@]}" -f database/bootstrap/roles.sql
printf '%s\n%s\n' "$DB_PASSWORD" "$DB_PASSWORD" | "${psql_base[@]}" -c '\password biophlo_runtime'
printf '%s\n%s\n' "$DB_MIGRATION_PASSWORD" "$DB_MIGRATION_PASSWORD" | "${psql_base[@]}" -c '\password biophlo_migrator'
unset PGPASSWORD PGUSER

php artisan migrate --database=pgsql_migrations --force --no-interaction
php artisan migrate --database=pgsql_migrations --force --no-interaction
composer test:postgres
