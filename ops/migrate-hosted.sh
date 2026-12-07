#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../backend"
if [[ "${BIOPHLO_ALLOW_HOSTED_MIGRATION:-}" != 1 || ! "${APP_ENV:-}" =~ ^(staging|production)$ || "${DB_SSLMODE:-}" != verify-full ||
      ! "${DB_MIGRATION_USERNAME:-}" =~ ^biophlo_migrator(\.[a-z0-9]+)?$ || -z "${DB_MIGRATION_PASSWORD:-}" ||
      -z "${DB_HOST:-}" || -z "${DB_DATABASE:-}" || -z "${DB_SSLROOTCERT:-}" || ! -r "${DB_SSLROOTCERT:-}" ||
      -e .env || -e ".env.${APP_ENV:-}" || -e "${APP_CONFIG_CACHE:-bootstrap/cache/config.php}" ]]; then
  echo "Refusing migration: use the explicit hosted release job, verify-full TLS/CA, an injected migrator secret, and no config cache." >&2
  exit 2
fi
if [[ -n "${DB_PASSWORD:-}" ]]; then
  echo "Refusing migration: do not give the one-off migration process the runtime password." >&2
  exit 2
fi
php artisan ops:preflight --migration
php artisan migrate --database=pgsql_migrations --force --no-interaction
