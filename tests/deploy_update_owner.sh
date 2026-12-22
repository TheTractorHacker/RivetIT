#!/usr/bin/env bash
# deploy/update.sh require_owner_code_protected: a privileged update account never loads files someone else can change. Stand-ins, no root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
app="$T/app"; mkdir -p "$app/scripts" "$app/includes" "$app/vendor/composer"; : >"$app/config.php"; : >"$app/functions.php"; : >"$app/scripts/update_cli.php"; : >"$app/vendor/autoload.php"
chmod -R go-w "$app"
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
exit $fail
