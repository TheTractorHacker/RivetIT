#!/usr/bin/env bash
# Refreshing the root-owned tools from a commit id when the repository belongs to the web user (a standard install).
# Runs as root in a DISPOSABLE container only (the drill): RIVETIT_DISPOSABLE=1 bash tests/deploy_refresh_other_owner.sh
set -uo pipefail
[[ "${RIVETIT_DISPOSABLE:-}" == 1 && "${EUID}" -eq 0 ]] || { echo "SKIP: needs root on a disposable machine"; exit 77; }
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cp -r "$ROOT/deploy" "$T/app.deploy"; mkdir "$T/app"; mv "$T/app.deploy" "$T/app/deploy"
( cd "$T/app" && git init -q -b production && git -c user.email=t@example.test -c user.name=t add -A && git -c user.email=t@example.test -c user.name=t commit -qm release )
sha="$(git -C "$T/app" rev-parse HEAD)"
chown -R www-data:www-data "$T/app"
extract() { bash -c 'source "$1/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$2" "$3" "$4"' _ "$ROOT" "$T/app" "$sha" "$1" 2>&1; }
out="$(extract "$T/out")"; rc=$?
[[ $rc -eq 0 && -f "$T/out/deploy/lib/common.sh" ]] && ok "root reads the commit from a repository another account owns" || bad "extract: $out"
exit $fail
