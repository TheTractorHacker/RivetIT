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
# whether this machine's group is private must not decide the cases: a stand-in says (the real one is tested in deploy_group_write.sh)
shared=1
rivetit_group_write_shared() { local p; [[ $shared -eq 1 ]] && IFS= read -r -d '' p && printf '%s' "$p"; cat >/dev/null; return 0; }
eval "$(sed -n '/^RIVETIT_GIT_CODE_PARTS=/p' "$ROOT/deploy/lib/common.sh")"
eval "$(sed -n '/^require_owner_code_protected() {/,/^}/p' "$ROOT/deploy/update.sh")"
check() { out="$( (require_owner_code_protected "$app" "$me") 2>&1 )"; rc=$?; }
check; [[ $rc -eq 0 ]] && ok "an ordinary owner is not affected" || bad "$out"
chmod g+w "$app/config.php"; check; [[ $rc -eq 0 ]] && ok "not even with a shared config.php" || bad "$out"
privileged=1; check; [[ $rc -ne 0 && "$out" == *config.php* ]] && ok "a privileged owner with a group-writable config.php: refused" || bad "not refused: $out"
shared=0; check; [[ $rc -eq 0 ]] && ok "group write that only the owner has: allowed" || bad "private group: $out"
chmod g+w "$app/.git/objects/ab" "$app/includes"; check; [[ $rc -eq 0 ]] && ok "the same in .git/objects and the code folders: allowed" || bad "private group: $out"
chmod o+w "$app/includes"; check; [[ $rc -ne 0 ]] && ok "world-writable is refused all the same" || bad "world-writable accepted"
chmod o-w "$app/includes"; chmod g-w "$app/.git/objects/ab" "$app/includes"; shared=1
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
chmod g+w "$app/.git/refs/heads"; check; [[ $rc -ne 0 && "$out" == *".git/refs/heads"* && "$out" == *"docs/DEPLOYMENT.md"* && "$out" != *chown* && "$out" != *"chmod "* && "$out" != *"git status"* ]] && ok "a writable ref folder: refused, no command, points to the documentation" || bad "refs: $out"; chmod g-w "$app/.git/refs/heads"
chmod g+w "$T"; check; [[ $rc -ne 0 && "$out" == *"could be swapped"* ]] && ok "a parent folder others can write: refused" || bad "parent: $out"; chmod g-w "$T"
# --- the printed repair, run as written against names an attacker could choose
mkdir -p "$app/custom" "$app/.git" "$T/outside"; : >"$app/.git/HEAD"; chmod go-w "$app/.git/HEAD"; : >"$T/outside/victim"; chmod 664 "$T/outside/victim"
: >"$app/custom/custom_action_handler.php"; : >"$app/includes/--reference=x.php"; : >"$app/--reference=x.php"; : >"$app/includes/with space
and line.php"
chmod -R g+w "$app/custom" "$app/includes" "$app/--reference=x.php" "$app/config.php"
check; [[ $rc -ne 0 && "$out" == *"this puts them right: "* && "${out#*this puts them right: }" != *.git* ]] && ok "writable custom/, hostile names: refused with a repair" || bad "hostile: $out"
repair="${out#*this puts them right: }"
( sudo() { "$@"; }; export -f sudo; cd "$T/outside" && bash -c "$repair" ) >"$T/repair.log" 2>&1; rr=$?
check; [[ $rr -eq 0 && $rc -eq 0 ]] && ok "the printed repair runs and is enough" || bad "repair rc=$rr then $rc: $(cat "$T/repair.log") $out"
[[ "$(stat -c %a "$app/config.php")" != 4777 && "$(stat -c %a "$app/config.php")" == 644 && "$(stat -c %a "$T/outside/victim")" == 664 && "$(stat -c %a "$app/uploads")" == 777 ]] && ok "nothing else was changed: no option injection, nothing outside, uploads untouched" || bad "modes: $(stat -c '%a %n' "$app/config.php" "$T/outside/victim" "$app/uploads")"
no_command() { check; [[ $rc -ne 0 && "$out" != *"sudo find"* && "$out" != *chmod* && "$out" == *"docs/DEPLOYMENT.md"* ]] && ok "$1: refused, no command" || bad "$1: $out"; }
ln -s "$T/outside" "$app/includes/linked-dir"; no_command "a linked folder"; rm "$app/includes/linked-dir"
ln -s "$T/outside/victim" "$app/custom/linked.php"; chmod g+w "$app/includes"; no_command "a linked file beside a permission problem"; rm "$app/custom/linked.php"; chmod g-w "$app/includes"
rm -r "$app/config"; ln -s "$T/outside" "$app/config"; no_command "a linked config folder"; rm "$app/config"; mkdir "$app/config"
ln -sf "$T/outside/victim" "$app/.git/HEAD"; no_command "a linked .git/HEAD"
exit $fail
