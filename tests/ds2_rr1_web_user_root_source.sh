#!/usr/bin/env bash
# IT-DS-twin-RR1: as root, the web user comes from a root-controlled record, never from config.php; no web user means die (never run
# application code as root). Runs the REAL common.sh functions (rivetit_web_user, as_app_user, rivetit_path_trusted) in temp dirs with a
# real fake app tree; only runuser is stubbed (cannot run unprivileged). COMMON=<path> tests another copy of common.sh (to prove it fails before the fix).
set -uo pipefail
umask 022
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; COMMON="${COMMON:-$ROOT/deploy/lib/common.sh}"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 700 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
ME="$(id -un)"
mkdir -p "$T/bin" "$T/www/app/cron" "$T/state"; chmod 777 "$T/www"   # the app parent is web-writable: the owner-of-APP_DIR fallback must NOT apply
cat > "$T/bin/runuser" <<'SH'
#!/bin/bash
# stub: records the account it was asked to drop to, then runs the command as the caller
echo "$2" >> "$RUNUSER_LOG"; shift 3; exec "$@"
SH
chmod +x "$T/bin/runuser"
export RUNUSER_LOG="$T/runuser.log"
echo '<?php' > "$T/www/app/config.php"
printf '#!/bin/sh\ntouch "%s/ran"\n' "$T" > "$T/www/app/cron/payload.sh"; chmod +x "$T/www/app/cron/payload.sh"
run() {   # run as_app_user (the real function) with the root branch on
    rm -f "$T/ran" "$RUNUSER_LOG"
    ( export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" PATH="$T/bin:$PATH"
      source "$COMMON"; as_app_user "$T/www/app" "$T/www/app/cron/payload.sh" ) 2>&1
}
mkdir -p "$T/sd/sudoers.d"; : > "$T/sd/sudoers"   # fake, empty sudoers + an unprivileged group set: this runner account itself is sudo-capable
export RIVETIT_SUDOERS_FILE="$T/sd/sudoers" RIVETIT_SUDOERS_DIR="$T/sd/sudoers.d" RIVETIT_USER_GROUPS="$ME"
rec="$T/state/web-user"; printf '%s\n' "$ME" > "$rec"; chmod 644 "$rec"; export RIVETIT_WEB_USER_FILE="$rec"
# 1. normal: drops privileges to the recorded account
o="$(run)"; [[ -f "$T/ran" && "$(cat "$RUNUSER_LOG" 2>/dev/null)" == "$ME" ]] && ok "recorded web user used through runuser" || bad "no drop with a record: $o"
# 2. config.php renamed away by the web user: still dropped
mv "$T/www/app/config.php" "$T/www/app/config.php.x"
o="$(run)"; [[ -f "$T/ran" && "$(cat "$RUNUSER_LOG" 2>/dev/null)" == "$ME" ]] && ok "config.php missing: still runs through runuser" || bad "config.php missing skipped the drop: $o"
# 3. no root-controlled record and an untrusted app parent: die, payload never runs
rm -f "$rec"
o="$(run)"; [[ ! -f "$T/ran" && ! -s "$RUNUSER_LOG" ]] && grep -q "Refusing to run application code as root" <<<"$o" && ok "no root-controlled web user: dies, nothing runs" || bad "ran / no refusal without a web user: $o"
# 4. a record that says root
echo root > "$rec"; chmod 644 "$rec"; o="$(run)"; [[ ! -f "$T/ran" ]] && grep -qi "root" <<<"$o" && ok "record naming root: refused" || bad "root record accepted: $o"
# 5. a symlinked record is ignored (not followed)
echo "$ME" > "$T/elsewhere"; rm -f "$rec"; ln -s "$T/elsewhere" "$rec"
o="$(run)"; [[ ! -f "$T/ran" ]] && ok "symlinked record ignored" || bad "symlinked record followed"
rm -f "$rec"
# 6. a record in a group/other-writable directory is ignored
mkdir -p "$T/weak"; chmod 777 "$T/weak"; echo "$ME" > "$T/weak/web-user"
o="$(RIVETIT_WEB_USER_FILE="$T/weak/web-user" run)"; [[ ! -f "$T/ran" ]] && ok "record in a web-writable directory ignored" || bad "weak record accepted"
# 6b. a record that is itself group-writable is ignored
echo "$ME" > "$rec"; chmod 664 "$rec"; o="$(run)"; [[ ! -f "$T/ran" ]] && ok "group-writable record ignored" || bad "group-writable record accepted"
# 6c. NO fallback to the owner of APP_DIR, even under a root-protected parent (on mw-itflow APP_DIR is a sudo-capable operator's)
rm -f "$rec"; chmod 755 "$T/www"; export RIVETIT_REFUSAL_LOG="$T/refusal.log"; : > "$RIVETIT_REFUSAL_LOG"
o="$(run)"; [[ ! -f "$T/ran" ]] && grep -q "install-trusted-tooling.sh --web-user=NAME" <<<"$o" && ok "no record: APP_DIR owner is NOT used; message names install-trusted-tooling.sh --web-user=NAME" || bad "APP_DIR owner fallback still active: $o"
grep -q "REFUSED" "$RIVETIT_REFUSAL_LOG" && ok "the refusal is reported loudly (log line)" || bad "refusal not logged"
chmod 777 "$T/www"; printf '%s\n' "$ME" > "$rec"; chmod 644 "$rec"
# 6d. sudo-capable web users are refused: real fake sudoers files, real function
chk() { ( source "$COMMON"; RIVETIT_USER_GROUPS="${2:-}" rivetit_user_sudo_capable "$1" ) 2>&1; }
declare -F >/dev/null; if ( source "$COMMON"; declare -F rivetit_user_sudo_capable >/dev/null ); then
  chk wd "wd" >/dev/null && bad "plain user flagged" || ok "plain unprivileged user is not sudo-capable"
  chk wd "wd sudo" >/dev/null && ok "member of sudo refused" || bad "sudo group accepted"
  chk wd "wd wheel" >/dev/null && ok "member of wheel refused" || bad "wheel accepted"
  echo 'wd ALL=(ALL) NOPASSWD: ALL' > "$T/sd/sudoers.d/x"; chk wd "wd" >/dev/null && ok "sudoers.d NOPASSWD: ALL refused" || bad "NOPASSWD ALL accepted"
  echo 'wd ALL=(ALL:ALL) ALL' > "$T/sd/sudoers.d/x"; chk wd "wd" >/dev/null && ok "sudoers.d ALL refused" || bad "ALL accepted"
  echo '%ops ALL=(ALL) NOPASSWD: ALL' > "$T/sd/sudoers.d/x"; chk wd "wd ops" >/dev/null && ok "ALL through a group refused" || bad "group ALL accepted"
  echo 'wd ALL=(root) NOPASSWD: /usr/local/bin/web-update.sh' > "$T/sd/sudoers.d/x"; chk wd "wd" >/dev/null && bad "narrow one-script rule flagged" || ok "a narrow NOPASSWD rule for one script is not sudo-capable"
  printf 'Defaults:wd !requiretty\n# wd ALL=(ALL) ALL\n' > "$T/sd/sudoers.d/x"; chk wd "wd" >/dev/null && bad "Defaults/comment flagged" || ok "Defaults and commented lines ignored"
  echo 'wd ALL=(ALL) NOPASSWD: ALL' > "$T/sd/sudoers.d/x"
  o="$( export RIVETIT_SUDOERS_FILE="$T/sd/sudoers" RIVETIT_SUDOERS_DIR="$T/sd/sudoers.d"; ME=$ME; echo "$ME ALL=(ALL) NOPASSWD: ALL" > "$T/sd/sudoers.d/x"; run )"
  [[ ! -f "$T/ran" ]] && grep -q "sudo-capable" <<<"$o" && ok "as_app_user refuses a sudo-capable recorded web user" || bad "sudo-capable web user was used: $o"
  rm -f "$T/sd/sudoers.d/x"
else bad "rivetit_user_sudo_capable missing"; fi
# 7. install-trusted-tooling.sh records the web user in the root-owned destination (real script, temp dirs)
mkdir -p "$T/inst/app/deploy"; cp -r "$ROOT/deploy/." "$T/inst/app/deploy/"; chmod -R u+w "$T/inst"
( cd "$T/inst/app/deploy" && RIVETIT_TRUST_TEST_NONROOT=1 bash ./install-trusted-tooling.sh --dest="$T/inst/dest" --web-user="$ME" >/dev/null 2>&1 )
[[ "$(cat "$T/inst/dest/web-user" 2>/dev/null)" == "$ME" ]] && ok "install-trusted-tooling.sh records the web user" || bad "no web-user record installed"
# 7b. install-trusted-tooling.sh refuses to record a sudo-capable account (real script, fake sudoers) and never infers the user
echo "$ME ALL=(ALL) NOPASSWD: ALL" > "$T/sd/sudoers.d/x"; rm -f "$T/inst/dest/web-user"
o="$(cd "$T/inst/app/deploy" && RIVETIT_SUDOERS_FILE="$T/sd/sudoers" RIVETIT_SUDOERS_DIR="$T/sd/sudoers.d" RIVETIT_TRUST_TEST_NONROOT=1 bash ./install-trusted-tooling.sh --dest="$T/inst/dest" --web-user="$ME" 2>&1)"; rc=$?
[[ $rc -ne 0 && ! -f "$T/inst/dest/web-user" ]] && grep -q "sudo" <<<"$o" && ok "installer refuses to record a sudo-capable web user" || bad "installer recorded a sudo-capable user (rc=$rc)"
rm -f "$T/sd/sudoers.d/x"; ( cd "$T/inst/app/deploy" && RIVETIT_TRUST_TEST_NONROOT=1 bash ./install-trusted-tooling.sh --dest="$T/inst/dest" >/dev/null 2>&1 ); [[ ! -f "$T/inst/dest/web-user" ]] && ok "no --web-user: nothing is inferred or recorded" || bad "web user inferred from the app owner"
# 7c. systemd units carry TimeoutStartSec (a stuck read cannot hang a unit forever)
for u in itflow-backup itflow-restore-drill; do grep -q '^TimeoutStartSec=' "$ROOT/deploy/templates/$u.service" && ok "$u.service has TimeoutStartSec" || bad "$u.service lacks TimeoutStartSec"; done
# 8. no run-as-root fallthrough left
grep -nE 'owner="\$\(stat -c .%U. "\$\{app\}/config.php"' "$ROOT/deploy/lib/common.sh" | grep -q . && bad "as_app_user still derives from config.php" || ok "no config.php-derived owner in common.sh"
exit $fail
