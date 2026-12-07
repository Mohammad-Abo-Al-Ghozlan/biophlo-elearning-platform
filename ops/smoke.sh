#!/usr/bin/env bash
set -euo pipefail
base="${1:-}"
mode="${2:-hosted}"
if [[ "$mode" == local ]]; then
  [[ "$base" =~ ^http://127\.0\.0\.1:[0-9]{1,5}$ ]] || { echo "Supply a local loopback origin." >&2; exit 2; }
elif [[ "$mode" != hosted || ! "$base" =~ ^https://[A-Za-z0-9][A-Za-z0-9.-]*(:[0-9]{1,5})?$ ]]; then
  echo "Supply the exact HTTPS site origin for a read-only smoke check." >&2
  exit 2
fi
for route in /up /api/v1/health/ready /api/v1/health/scheduler; do
  response="$(curl --silent --show-error --fail --max-time 10 --header 'Accept: application/json' "$base$route")"
  if [[ "$route" != /up ]]; then
    node --input-type=module -e 'let json=JSON.parse(process.argv[1]);if(json.status!=="ok")process.exit(1)' "$response"
  fi
  printf 'PASS %s\n' "$route"
done
curl --silent --show-error --fail --max-time 10 --output /dev/null "$base/auth/login"
printf 'PASS /auth/login\n'
status="$(curl --silent --show-error --max-time 10 --header 'Accept: application/json' --output /dev/null --write-out '%{http_code}' "$base/api/v1/me")"
[[ "$status" == 401 ]] || { echo "Expected anonymous identity request to return 401; got $status." >&2; exit 1; }
echo 'PASS anonymous identity denied'
