#!/usr/bin/env bash
# Source from an explicitly local test or restore drill. Never points at an existing cluster.

biophlo_lab_start() {
  local port="$1" cmd
  [[ "$port" =~ ^[1-9][0-9]{3,4}$ ]] && (( port <= 65535 )) || { echo "Invalid lab port." >&2; return 2; }
  for cmd in initdb pg_ctl createdb psql php; do
    command -v "$cmd" >/dev/null || { echo "Missing $cmd; see docs/LOCAL_RELEASE_PREPARATION.md." >&2; return 2; }
  done
  if (( EUID == 0 )); then echo "Run the disposable PostgreSQL lab as a non-root user." >&2; return 2; fi

  umask 077
  biophlo_lab="$(mktemp -d "${TMPDIR:-/tmp}/biophlo-local.XXXXXX")"
  biophlo_lab_started=0
  trap biophlo_lab_stop EXIT
  unset PGHOSTADDR PGDATABASE PGOPTIONS PGSERVICE PGSERVICEFILE PGSSLCERT PGSSLKEY PGSSLROOTCERT PGREQUIREAUTH PGTARGETSESSIONATTRS
  export PGHOST=127.0.0.1 PGPORT="$port" PGUSER=postgres PGSSLMODE=disable PGCONNECT_TIMEOUT=3
  PGPASSWORD="$(php -r 'echo bin2hex(random_bytes(24));')"
  export PGPASSWORD PGPASSFILE="$biophlo_lab/no-pgpass"
  local -a share=()
  if [[ -n "${BIOPHLO_PG_SHARE_DIR:-}" ]]; then share=(-L "$BIOPHLO_PG_SHARE_DIR"); fi
  initdb "${share[@]}" -D "$biophlo_lab/cluster" -U postgres --locale=C.UTF-8 -A scram-sha-256 \
    --pwfile=<(printf '%s\n' "$PGPASSWORD") > "$biophlo_lab/init.log"
  pg_ctl -D "$biophlo_lab/cluster" -l "$biophlo_lab/postgres.log" -o "-h 127.0.0.1 -p $port -c unix_socket_directories=''" -w start
  biophlo_lab_started=1

  createdb -- biophlo_dev
  psql -X -w -v ON_ERROR_STOP=1 -d biophlo_dev -f database/bootstrap/roles.sql > "$biophlo_lab/bootstrap.log"
  DB_PASSWORD="$(php -r 'echo bin2hex(random_bytes(24));')"
  DB_MIGRATION_PASSWORD="$(php -r 'echo bin2hex(random_bytes(24));')"
  APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32));')"
  export DB_PASSWORD DB_MIGRATION_PASSWORD APP_KEY
  printf '%s\n%s\n' "$DB_PASSWORD" "$DB_PASSWORD" | psql -X -w -v ON_ERROR_STOP=1 -d biophlo_dev -c '\password biophlo_runtime' >/dev/null
  printf '%s\n%s\n' "$DB_MIGRATION_PASSWORD" "$DB_MIGRATION_PASSWORD" | psql -X -w -v ON_ERROR_STOP=1 -d biophlo_dev -c '\password biophlo_migrator' >/dev/null
  export APP_ENV=local APP_DEBUG=false APP_URL=http://127.0.0.1:4173
  export DB_HOST=127.0.0.1 DB_PORT="$port" DB_DATABASE=biophlo_dev DB_SSLMODE=disable
  export DB_USERNAME=biophlo_runtime DB_MIGRATION_USERNAME=biophlo_migrator
  export BIOPHLO_RUNTIME_ENABLED=false BIOPHLO_MAIL_ENABLED=false BIOPHLO_MEDIA_DRIVER=local MAIL_MAILER=array CACHE_STORE=database
  # Avoid reading a user's stale runtime config or route cache during a disposable rehearsal.
  export APP_CONFIG_CACHE="$biophlo_lab/config.php" APP_ROUTES_CACHE="$biophlo_lab/routes.php"
  php artisan migrate --database=pgsql_migrations --force --no-interaction
}

biophlo_lab_stop() {
  local result=$?
  if [[ "${biophlo_lab_started:-0}" == 1 ]]; then
    pg_ctl -D "$biophlo_lab/cluster" -m fast -w stop || return "$result"
  fi
  if [[ "${biophlo_lab:-}" =~ /biophlo-local\.[a-zA-Z0-9]{6}$ && -d "$biophlo_lab" && ! -L "$biophlo_lab" ]]; then
    if [[ "${BIOPHLO_LAB_KEEP:-0}" == 1 ]]; then
      printf 'Disposable lab files: %s\n' "$biophlo_lab"
    else
      rm -r -- "$biophlo_lab"
    fi
  fi
  return "$result"
}
