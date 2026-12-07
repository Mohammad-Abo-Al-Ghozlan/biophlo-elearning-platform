#!/usr/bin/env bash
set -euo pipefail
umask 077
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
out="${1:-}"
ref="${2:-HEAD}"
if [[ "$out" != /* || -e "$out" || -L "$out" || -z "$out" ]]; then
  echo "Usage: bash ops/build-release.sh /absolute/new-output-directory [git-ref]" >&2
  exit 2
fi
revision="$(git rev-parse --verify --end-of-options "${ref}^{commit}")"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]]
mkdir -- "$out"
work="$(mktemp -d "${TMPDIR:-/tmp}/biophlo-build.XXXXXX")"
cleanup() {
  if [[ "$work" =~ /biophlo-build\.[a-zA-Z0-9]{6}$ && -d "$work" && ! -L "$work" ]]; then rm -r -- "$work"; fi
}
trap cleanup EXIT
mkdir -- "$work/source" "$work/release" "$work/release/frontend" "$work/release/backend"
git archive "$revision" | tar -x --exclude='public/scorm' --exclude='.env*' -C "$work/source"
(
  cd "$work/source"
  npm ci --include=dev --no-audit --no-fund
  VITE_BIOPHLO_API_MODE=true npm run build
  # Do not publish the mock SCORM packages in the connected release.
  tar -C dist --exclude='./scorm' -cf - . | tar -x -C "$work/release/frontend"
  (
    cd backend
    composer validate --strict
    composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-progress --optimize-autoloader
  )
  tar -C backend --exclude='./.env*' --exclude='./tests' --exclude='./database/fixtures' --exclude='./scripts' -cf - . | tar -x -C "$work/release/backend"
)
cp -a -- "$work/source/ops" "$work/release/ops"
printf '%s\n' "$revision" > "$work/release/REVISION"
archive="biophlo-${revision:0:12}.tar.gz"
tar -C "$work/release" -czf "$work/$archive" .
(cd "$work" && sha256sum "$archive" > SHA256SUMS)
mv -- "$work/$archive" "$work/SHA256SUMS" "$out/"
printf 'Connected release built: %s\n' "$out/$archive"
