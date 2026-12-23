#!/usr/bin/env bash
# A .git that another account could write is reported, never repaired: install-trusted-tooling.sh changes nothing. No root needed.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
[[ "${EUID}" -ne 0 ]] || { echo "SKIP: run as an ordinary user"; exit 77; }
T="$(mktemp -d /tmp/rt-gp.XXXXXX)" || exit 2
trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 RIVETIT_TRUST_TEST_NONROOT=1
mkdir -p "$T/app/scripts" "$T/dest"; echo '<?php' >"$T/app/scripts/update_cli.php"; git init -q "$T/app"; cp -r "$ROOT/deploy" "$T/dest/deploy"
mine() { out="$(bash "$T/dest/deploy/install-trusted-tooling.sh" --src="$T/dest/deploy" --dest="$T/dest" --app-dir="$T/app" "$@" 2>&1)"; rc=$?; }
mode() { stat -c %a "$T/app/.git/config"; }
chmod -R g+w "$T/app/.git"; chmod o+w "$T/app/.git/config"   # group write alone depends on who is in this machine's group
mine; [[ "$out" == *"fresh installation"* && "$out" != *chown* && "$out" != *chmod* && "$(mode)" == 666 ]] && ok "a writable .git: one answer, nothing changed" || bad "report: $out"
mine --fix-git-perms; [[ $rc -ne 0 && "$out" == *"no longer changes anything"* && "$(mode)" == 666 ]] && ok "the removed flag changes nothing" || bad "flag rc=$rc: $out"
# the removed flag stops before anything is sourced or copied, wherever it is run from
mkdir -p "$T/app/deploy/lib"; cp "$ROOT/deploy/install-trusted-tooling.sh" "$T/app/deploy/"; echo "touch $T/sourced" >"$T/app/deploy/lib/common.sh"
out="$(bash "$T/app/deploy/install-trusted-tooling.sh" --dest="$T/other" --app-dir="$T/app" --fix-git-perms 2>&1)"; rc=$?
[[ $rc -ne 0 && ! -e "$T/sourced" && ! -e "$T/other" ]] && ok "nothing is sourced or copied for it" || bad "app folder rc=$rc: $out"
chmod -R go-w "$T/app/.git"; mv "$T/app/.git" "$T/realgit"; ln -s "$T/realgit" "$T/app/.git"
mine; [[ "$out" == *"fresh installation"* ]] && ok "a linked .git gets the same answer" || bad "linked: $out"
exit $fail
