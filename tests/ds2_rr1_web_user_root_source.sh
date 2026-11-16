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
# 6c. legacy install without a record: owner of APP_DIR is used only when its parent is root-protected
rm -f "$rec"; chmod 755 "$T/www"; o="$(run)"; [[ -f "$T/ran" && "$(cat "$RUNUSER_LOG")" == "$ME" ]] && ok "legacy fallback: owner of APP_DIR under a protected parent" || bad "legacy fallback failed: $o"
chmod 777 "$T/www"; printf '%s\n' "$ME" > "$rec"; chmod 644 "$rec"
# 7. install-trusted-tooling.sh records the web user in the root-owned destination (real script, temp dirs)
mkdir -p "$T/inst/app/deploy"; cp -r "$ROOT/deploy/." "$T/inst/app/deploy/"; chmod -R u+w "$T/inst"
( cd "$T/inst/app/deploy" && RIVETIT_TRUST_TEST_NONROOT=1 bash ./install-trusted-tooling.sh --dest="$T/inst/dest" >/dev/null 2>&1 )
[[ "$(cat "$T/inst/dest/web-user" 2>/dev/null)" == "$ME" ]] && ok "install-trusted-tooling.sh records the web user" || bad "no web-user record installed"
# 8. no run-as-root fallthrough left
grep -nE 'owner="\$\(stat -c .%U. "\$\{app\}/config.php"' "$ROOT/deploy/lib/common.sh" | grep -q . && bad "as_app_user still derives from config.php" || ok "no config.php-derived owner in common.sh"
exit $fail
