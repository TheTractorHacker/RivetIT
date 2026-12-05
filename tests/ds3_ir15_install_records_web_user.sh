#!/usr/bin/env bash
# Review IR15: install.sh (real record_web_user / detect_web_user / backup-timer step) writes the root-owned web-user record through the REAL
# install-trusted-tooling.sh, and the record is then found by rivetit_web_user from the tooling dir AND from an install clone, using the real
# candidate list. Only the system bits that cannot run unprivileged (apt, systemd, chown) are not exercised.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
WU=nobody; id -u "$WU" >/dev/null 2>&1 || { echo "skip: no 'nobody'"; exit 77; }
mkdir -p "$T/etc" "$T/sd" "$T/trusted"; : > "$T/etc/sudoers"
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_TRUSTED_DIR="$T/trusted"
export RIVETIT_SUDOERS_FILE="$T/etc/sudoers" RIVETIT_SUDOERS_DIR="$T/sd" RIVETIT_USER_GROUPS=""
# a clone of deploy/ to run install.sh's functions from (main is the last line)
mkdir -p "$T/clone"; cp -r "$ROOT/deploy" "$T/clone/deploy"; rm -rf "$T/clone/deploy/stress"; chmod -R go-w "$T/clone"
sed '$d' "$T/clone/deploy/install.sh" > "$T/clone/deploy/install_fn.sh"
printf '[www]\nuser = %s\ngroup = %s\n' "$WU" "$WU" > "$T/pool.conf"
out="$(RIVETIT_PHP_POOL_FILE="$T/pool.conf" bash -c "cd '$T/clone/deploy'; source '$T/clone/deploy/install_fn.sh'; SCRIPT_DIR='$T/clone/deploy'; detect_web_user" 2>/dev/null)"
[[ "$out" == "$WU" ]] && ok "detect_web_user reads the PHP-FPM pool user" || bad "detect_web_user: '$out'"
out="$(RIVETIT_PHP_POOL_FILE="$T/none.conf" bash -c "source '$T/clone/deploy/install_fn.sh'; detect_web_user" 2>/dev/null)"
[[ "$out" == "www-data" ]] && ok "default web user is www-data (no pool file)" || bad "default: '$out'"
# record_web_user: the real step, real installer
out="$(RIVETIT_PHP_POOL_FILE="$T/pool.conf" bash -c "source '$T/clone/deploy/install_fn.sh'; SCRIPT_DIR='$T/clone/deploy'; record_web_user" 2>&1)"; rc=$?
[[ $rc -eq 0 && "$(cat "$T/trusted/web-user" 2>/dev/null)" == "$WU" ]] && ok "install.sh record_web_user wrote <tooling dir>/web-user" || bad "record_web_user rc=$rc: $out"
[[ "$(stat -c %a "$T/trusted/web-user")" == 644 ]] && ok "record is 0644" || bad "record mode"
chmod 755 "$T/trusted"
# found from the tooling dir copy, and from the install clone (the restore.sh-from-clone case)
mkdir -p "$T/trusted/deploy/lib"; cp "$ROOT/deploy/lib/common.sh" "$T/trusted/deploy/lib/"; chmod 755 "$T/trusted/deploy" "$T/trusted/deploy/lib"
for where in "$T/trusted/deploy/lib" "$T/clone/deploy/lib"; do
    got="$(bash -c "source '$where/common.sh'; rivetit_web_user '$T/app'" 2>&1)"
    [[ "$got" == "$WU" ]] && ok "rivetit_web_user finds the record from ${where#$T/}" || bad "lookup from $where: $got"
done
# a sudo-capable account is refused (and nothing is written)
rm -f "$T/trusted/web-user"; printf '%s ALL=(ALL) NOPASSWD: ALL\n' "$WU" > "$T/etc/sudoers"
out="$(RIVETIT_PHP_POOL_FILE="$T/pool.conf" bash -c "source '$T/clone/deploy/install_fn.sh'; SCRIPT_DIR='$T/clone/deploy'; record_web_user" 2>&1)"; rc=$?
[[ $rc -ne 0 && ! -f "$T/trusted/web-user" ]] && ok "sudo-capable web user is not recorded" || bad "recorded a sudo-capable account"
# the backup-timer step passes --web-user (source check: it cannot run systemctl here)
grep -q 'install-trusted-tooling.sh" --web-user="$(detect_web_user)"' "$ROOT/deploy/install.sh" && ok "install_backup_timers passes --web-user" || bad "timer step has no --web-user"
grep -q '^    record_web_user$' "$ROOT/deploy/install.sh" && ok "main() records the web user before the restore/setup steps" || bad "record_web_user not called in main"
exit $fail
