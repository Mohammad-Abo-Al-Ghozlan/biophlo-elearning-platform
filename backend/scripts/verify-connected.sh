#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
source scripts/local-cluster.sh
biophlo_lab_start "${BIOPHLO_BROWSER_PG_PORT:-55440}"

web_pid=
api_pid=
cleanup_connected() {
  if [[ -n "$web_pid" ]]; then kill "$web_pid" 2>/dev/null || true; wait "$web_pid" 2>/dev/null || true; fi
  if [[ -n "$api_pid" ]]; then kill "$api_pid" 2>/dev/null || true; wait "$api_pid" 2>/dev/null || true; fi
  biophlo_lab_stop
}
trap cleanup_connected EXIT

php artisan fixtures:seed-foundation
php artisan ops:preflight --migration
php artisan ops:preflight
export BIOPHLO_DISPOSABLE_BROWSER_DB=1
BIOPHLO_BROWSER_FIXTURE_PASSWORD="$(php -r 'echo bin2hex(random_bytes(24));')"
export BIOPHLO_BROWSER_FIXTURE_PASSWORD
php scripts/prepare-browser-fixtures.php
php artisan ops:heartbeat

api_root="$PWD"
(cd public && exec php -d display_errors=0 -S 127.0.0.1:8000 -t . "$api_root/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php") > "$biophlo_lab/laravel.log" 2>&1 &
api_pid=$!
(cd .. && export VITE_BIOPHLO_API_MODE=true && exec node node_modules/vite/bin/vite.js --host 127.0.0.1 --port 4173) > "$biophlo_lab/vite.log" 2>&1 &
web_pid=$!

for attempt in {1..20}; do
  if ! kill -0 "$web_pid" 2>/dev/null || ! kill -0 "$api_pid" 2>/dev/null; then
    echo "The disposable Laravel or Vite process exited before it was ready. Check that ports 8000 and 4173 are free." >&2
    exit 1
  fi
  if curl --silent --fail --max-time 2 http://127.0.0.1:4173/api/v1/health/ready >/dev/null; then break; fi
  if (( attempt == 20 )); then echo "Laravel or Vite did not become ready." >&2; exit 1; fi
  sleep .5
done
bash ../ops/smoke.sh http://127.0.0.1:4173 local
node ../scripts/connected/smoke.mjs
