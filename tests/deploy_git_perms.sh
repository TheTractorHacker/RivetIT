#!/usr/bin/env bash
# install-trusted-tooling.sh --fix-git-perms: modes only, only from the root-owned copy, and only when nothing else is wrong. No root needed.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
[[ "${EUID}" -ne 0 ]] || { echo "SKIP: run as an ordinary user"; exit 77; }
T="$(mktemp -d /tmp/rt-gp.XXXXXX)" || exit 2
trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 RIVETIT_TRUST_TEST_NONROOT=1
mkdir -p "$T/app/scripts" "$T/dest"; echo '<?php' >"$T/app/scripts/update_cli.php"; git init -q "$T/app"; cp -r "$ROOT/deploy" "$T/dest/deploy"
mine() { out="$(bash "$T/dest/deploy/install-trusted-tooling.sh" --src="$T/dest/deploy" --dest="$T/dest" --app-dir="$T/app" "$@" 2>&1)"; }
mode() { stat -c %a "$T/app/.git/config"; }
chmod -R g+w "$T/app/.git"
mine; [[ "$out" == *"--fix-git-perms"* && "$out" != *chown* && "$(mode)" == 664 ]] && ok "without the flag: names the command, changes nothing" || bad "report: $out"
ln -s /etc/hostname "$T/app/.git/linked"
mine --fix-git-perms; [[ "$out" == *"fresh installation"* && "$(mode)" == 664 ]] && ok "a link in .git: nothing changed, says to set up fresh" || bad "link: $out"
rm "$T/app/.git/linked"
mine --fix-git-perms; [[ "$(mode)" == 644 && "$out" == *"git status"* ]] && ok "only permissions: modes put right, and the reminder to check for edits" || bad "safe: $out"
[[ -z "$(find "$T/app/.git" -perm /022 ! -type l)" ]] && ok "nothing left writable by others" || bad "left writable"
for f in "$ROOT/deploy/update.sh" "$ROOT/includes/release_channel.php" "$ROOT/deploy/README.md" "$ROOT/docs/DEPLOYMENT.md"; do
    ! grep -nE '(chown|chmod)[^#]*\.git' "$f" | grep -vE ':[[:space:]]*#' | grep -q . || { bad "$f still says how to change .git by hand"; }
done
[[ ! -e "$ROOT/deploy/repair-git.sh" ]] && ok "no message or document suggests changing .git by hand" || bad "repair script present"
exit $fail
