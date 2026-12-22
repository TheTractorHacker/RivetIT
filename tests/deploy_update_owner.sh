#!/usr/bin/env bash
# deploy/update.sh require_owner_code_protected: a privileged update account never loads files someone else can change. Stand-ins, no root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
app="$T/app"; mkdir -p "$app/.git/objects/ab" "$app/.git/refs/heads" "$app/agent" "$app/scripts" "$app/includes" "$app/src/Deep" "$app/admin" "$app/deploy/lib" "$app/config" "$app/uploads" "$app/vendor/composer" "$app/vendor/acme/lib/src/a/b" "$app/vendor/bin" "$app/plugins"
: >"$app/config.php"; : >"$app/functions.php"; : >"$app/scripts/update_cli.php"; : >"$app/vendor/autoload.php"; : >"$app/includes/x.php"; : >"$app/vendor/acme/lib/src/a/b/deep.php"; : >"$app/config/audit_chain_head.json"
chmod -R go-w "$app"; chmod 777 "$app/uploads"; chmod 666 "$app/config/audit_chain_head.json"
ln -s ../acme/lib/src/a/b/deep.php "$app/vendor/bin/tool"
me="$(id -un)"; privileged=0
die() { echo "DIE $*"; exit 1; }
rivetit_user_sudo_capable() { [[ $privileged -eq 1 ]] && echo "sudo group"; }
eval "$(sed -n '/^require_owner_code_protected() {/,/^}/p' "$ROOT/deploy/update.sh")"
check() { out="$( (require_owner_code_protected "$app" "$me") 2>&1 )"; rc=$?; }
check; [[ $rc -eq 0 ]] && ok "an ordinary owner is not affected" || bad "$out"
chmod g+w "$app/config.php"; check; [[ $rc -eq 0 ]] && ok "not even with a shared config.php" || bad "$out"
privileged=1; check; [[ $rc -ne 0 && "$out" == *config.php* ]] && ok "a privileged owner with a group-writable config.php: refused" || bad "not refused: $out"
chmod g-w "$app/config.php"; check; [[ $rc -eq 0 ]] && ok "protected files: allowed" || bad "$out"
chmod o+w "$app/includes"; check; [[ $rc -ne 0 ]] && ok "a world-writable includes folder: refused" || bad "not refused"; chmod o-w "$app/includes"
rm "$app/config.php"; ln -s "$T/elsewhere" "$app/config.php"; check; [[ $rc -ne 0 ]] && ok "a linked config.php: refused" || bad "link accepted"
rm "$app/config.php"; : >"$app/config.php"; chmod go-w "$app/config.php"
chmod g+w "$app/vendor/acme/lib/src/a/b/deep.php"; check; [[ $rc -ne 0 && "$out" == *"a/b/deep.php"* ]] && ok "one writable file deep in vendor: refused and named" || bad "deep vendor: $out"; chmod g-w "$app/vendor/acme/lib/src/a/b/deep.php"
chmod o+w "$app/includes/x.php"; check; [[ $rc -ne 0 && "$out" == *"includes/x.php"* ]] && ok "one writable file in includes: refused and named" || bad "includes file: $out"; chmod o-w "$app/includes/x.php"
ln -s /tmp "$app/src/Deep/link"; check; [[ $rc -ne 0 && "$out" == *"src/Deep/link"* ]] && ok "a link among the code: refused" || bad "link: $out"; rm "$app/src/Deep/link"
check; [[ $rc -eq 0 ]] && ok "writable uploads and audit anchor, and composer's vendor/bin link, do not block" || bad "false refusal: $out"
: >"$app/deploy/lib/restore_guard.php"; chmod go-w "$app/deploy" "$app/deploy/lib"; chmod g+w "$app/deploy/lib/restore_guard.php"; check; [[ $rc -ne 0 && "$out" == *"deploy/lib/restore_guard.php"* ]] && ok "a writable file in deploy/ (the updater loads it): refused and named" || bad "deploy: $out"; chmod g-w "$app/deploy/lib/restore_guard.php"
chmod g+w "$app/deploy"; check; [[ $rc -ne 0 ]] && ok "a writable deploy folder: refused" || bad "deploy folder accepted"; chmod g-w "$app/deploy"
: >"$app/.git/objects/ab/cd"; chmod go-w "$app/.git/objects/ab/cd"; check; [[ $rc -eq 0 ]] || bad "clean before the git cases: $out"
chmod g+w "$app/.git/objects/ab"; check; [[ $rc -ne 0 && "$out" == *".git/objects/ab"* ]] && ok "a writable folder in .git/objects: refused" || bad "objects: $out"; chmod g-w "$app/.git/objects/ab"
chmod g+w "$app/.git/refs/heads"; check; [[ $rc -ne 0 && "$out" == *".git/refs/heads"* && "$out" == *"chmod -R go-w"* ]] && ok "a writable ref folder: refused, and the message says how to fix it" || bad "refs: $out"; chmod g-w "$app/.git/refs/heads"
chmod g+w "$T"; check; [[ $rc -ne 0 && "$out" == *"could be swapped"* ]] && ok "a parent folder others can write: refused" || bad "parent: $out"; chmod g-w "$T"
exit $fail
