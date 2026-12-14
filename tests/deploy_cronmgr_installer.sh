#!/usr/bin/env bash
# IT-DS-cronmgr: deploy/install-cron-manager.sh (narrow Cron Manager step) and the shared lib/cron_manager.sh.
# Temp dirs only; non-root test hook (RIVETIT_TRUST_TEST_NONROOT) redirects the three destinations. Nothing live is touched.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
ME="$(id -u)"
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$ME" RIVETIT_TRUST_STOP="$T" RIVETIT_REFUSAL_LOG="$T/refusal.log"
export RIVETIT_CRONMGR_SBIN="$T/sbin" RIVETIT_CRONMGR_ETC="$T/etc" RIVETIT_CRONMGR_SUDOERS="$T/sudoers.d"
mkdir -p "$T/sbin" "$T/etc" "$T/sudoers.d" "$T/app"
cp -r "$ROOT/deploy" "$T/tool"; rm -rf "$T/tool/__pycache__"; chmod -R go-w "$T/tool"
S="$T/tool/install-cron-manager.sh"
[[ -x "$ROOT/deploy/install-cron-manager.sh" ]] && ok "script is executable" || bad "not executable"
[[ "$(git -C "$ROOT" ls-files -s deploy/install-cron-manager.sh | cut -c1-6)" == 100755 ]] && ok "executable bit committed" || echo "note: exec bit not yet committed"

bash "$S" >/dev/null 2>&1; [[ $? -ne 0 ]] && ok "refused without options" || bad "ran without options"
bash "$S" --domain=a.example.com >/dev/null 2>&1; [[ $? -ne 0 ]] && ok "refused without --app-dir" || bad "ran without app-dir"
bash "$S" --app-dir="$T/app" >/dev/null 2>&1; [[ $? -ne 0 ]] && ok "refused without --domain" || bad "ran without domain"
bash "$S" --domain=a.example.com --app-dir="$T/app" --bogus >/dev/null 2>&1; [[ $? -ne 0 ]] && ok "unknown option refused" || bad "unknown option"
bash "$S" --domain=a.example.com --app-dir="$T/nonexistent" >/dev/null 2>&1; [[ $? -ne 0 && ! -e "$T/sbin/rivetit-cron-schedule" ]] && ok "missing app dir refused, nothing written" || bad "missing app dir"
[[ -z "$(find "$T/sbin" "$T/etc" "$T/sudoers.d" -type f)" ]] && ok "refusals wrote nothing" || bad "files written by refusals"

# web-writable tooling tree
cp -r "$T/tool" "$T/open"; chmod 777 "$T/open/lib"
bash "$T/open/install-cron-manager.sh" --domain=a.example.com --app-dir="$T/app" >/dev/null 2>&1; rc=$?
[[ $rc -ne 0 && -z "$(ls "$T/sbin")" ]] && ok "refuses a web-writable tree, nothing installed" || bad "writable tree rc=$rc"

# success
out="$(bash "$S" --domain=a.example.com --app-dir="$T/app" 2>&1)"; rc=$?
[[ $rc -eq 0 ]] && ok "install succeeds" || bad "install rc=$rc: $out"
cmp -s "$ROOT/deploy/cron_schedule.py" "$T/sbin/rivetit-cron-schedule" && [[ "$(stat -c %a "$T/sbin/rivetit-cron-schedule")" == 755 ]] && ok "helper installed 0755" || bad "helper"
python3 - "$T/etc/cron-manager-a-example-com.json" "$(readlink -f "$T/app")" <<'PY' && ok "registration has app_root and instance" || bad "registration"
import json, sys
d = json.load(open(sys.argv[1])); assert d == {'app_root': sys.argv[2], 'instance': 'a-example-com'}, d
PY
sf="$T/sudoers.d/rivetit-cron-a-example-com"
[[ "$(stat -c %a "$sf")" == 440 ]] && ok "sudoers 0440" || bad "sudoers mode"
[[ "$(grep -v '^#' "$sf")" == $'Defaults!/usr/local/sbin/rivetit-cron-schedule env_reset, !setenv\nwww-data ALL=(root) NOPASSWD: /usr/local/sbin/rivetit-cron-schedule' ]] && ! grep -q '\*' "$sf" && ok "single argument-free rule" || bad "sudoers text"
# idempotent, and replaces an old wildcard rule of the same name
rm -f "$sf"; echo 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/rivetit-cron-schedule --set a-example-com *' > "$sf"; chmod 600 "$sf"
sum1="$(cat "$T/etc/"*.json "$T/sbin/"* | sha256sum)"
bash "$S" --domain=a.example.com --app-dir="$T/app" >/dev/null 2>&1; rc=$?
! grep -q '\*' "$sf" && [[ "$(stat -c %a "$sf")" == 440 && $rc -eq 0 && "$sum1" == "$(cat "$T/etc/"*.json "$T/sbin/"* | sha256sum)" ]] && ok "re-run is idempotent and replaces the old wildcard rule" || bad "rerun rc=$rc"

# invalid sudoers (stub visudo failing) must not install
mkdir -p "$T/stub"; printf '#!/bin/sh\nexit 1\n' > "$T/stub/visudo"; chmod +x "$T/stub/visudo"
rm -f "$sf"; PATH="$T/stub:$PATH" bash "$S" --domain=a.example.com --app-dir="$T/app" >/dev/null 2>&1; rc=$?
[[ $rc -ne 0 && ! -e "$sf" ]] && ok "failed visudo -cf installs no rule" || bad "visudo failure rc=$rc"

# shared implementation, copied by install-trusted-tooling.sh
grep -q 'rivetit_install_cron_manager' "$ROOT/deploy/install.sh" && ! grep -q 'NOPASSWD' "$ROOT/deploy/install.sh" && ok "install.sh uses the shared function (no duplicate rule)" || bad "install.sh duplicates"
mkdir -p "$T/dest"
RIVETIT_TRUST_TEST_NONROOT=1 bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest" >/dev/null 2>&1
[[ -x "$T/dest/deploy/install-cron-manager.sh" && -f "$T/dest/deploy/lib/cron_manager.sh" && -f "$T/dest/deploy/cron_schedule.py" ]] && ok "install-trusted-tooling copies script, lib and helper" || bad "trusted tooling copy"
[[ $fail -eq 0 ]] && echo PASS || echo FAILED
exit $fail
