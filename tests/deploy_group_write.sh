#!/usr/bin/env bash
# deploy/lib/common.sh rivetit_group_write_shared and RIVETIT_UMASK: group write counts only when someone besides the owner gets it. No root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
eval "$(sed -n '/^RIVETIT_UMASK=/p; /^rivetit_group_write_shared() {/,/^}/p' "$ROOT/deploy/lib/common.sh")"
: >"$T/f"; chmod 664 "$T/f"; me="$(id -un)"
first() { printf '%s\0' "$T/f" | rivetit_group_write_shared "$1"; }
[[ "$(first no-such-account)" == "$T/f" ]] && ok "a group that reaches another account counts" || bad "shared group not seen"
others="$(python3 -I -c 'import grp,os,pwd
g=os.getgid(); me=pwd.getpwuid(os.getuid()).pw_name
print(len((set(grp.getgrgid(g).gr_mem)|{u.pw_name for u in pwd.getpwall() if u.pw_gid==g})-{me,"root"}))')"
if [[ "$others" == 0 ]]; then
    [[ -z "$(first "$me")" ]] && ok "a private group does not count" || bad "private group counted"
    if command -v setfacl >/dev/null 2>&1 && setfacl -m u:nobody:rw "$T/f" 2>/dev/null; then
        [[ "$(first "$me")" == "$T/f" ]] && ok "an ACL entry counts, private group or not" || bad "ACL not seen"
    else echo "SKIP  ACL case: setfacl not usable here"; fi
else echo "SKIP  private group cases: this account's group has other members"; fi
[[ "$(printf '' | rivetit_group_write_shared "$me")" == "" ]] && ok "nothing to check: nothing reported" || bad "empty input"
m="$( umask 002; "${RIVETIT_UMASK[@]}" sh -c ': >"$1"; stat -c %a "$1"' sh "$T/new" )"
[[ "$m" == 644 ]] && ok "owner commands write without group write under umask 002" || bad "mode $m"
# every git, composer and update_cli run as the owner goes through it (read-only upload-pack apart)
miss="$(grep -hnE '(sudo|runuser) -u[ ="$]' "$ROOT/deploy/update.sh" "$ROOT/deploy/install.sh" "$ROOT/deploy/lib/common.sh" | grep -vE '^[0-9]+:\s*#' | grep -E '\b(git|composer|update_cli\.php|setup_cli\.php) ' | grep -vE 'RIVETIT_UMASK|upload-pack|die |warn |info ')"
[[ -z "$miss" ]] && ok "no owner git/composer/update_cli call without the umask" || bad "without umask: $miss"
exit $fail
