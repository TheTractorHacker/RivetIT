#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# Review IR37 + IR15: the web-user record that install-trusted-tooling.sh writes in the root-owned tooling directory is found from every
# place the tooling runs from, using the REAL candidate list (no RIVETIT_WEB_USER_FILE override):
#   - a refused backup.sh in the app tree still records the FAILED run in the app (as the web user),
#   - restore.sh run from an install clone finds it.
# Real helpers; only runuser/php/logger are stubbed (cannot run unprivileged). Non-root test hooks, temp dirs only.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
WU=nobody; id -u "$WU" >/dev/null 2>&1 || { echo "skip: no 'nobody' account"; exit 77; }
mkdir -p "$T/bin" "$T/app" "$T/etc" "$T/sd"; : > "$T/etc/sudoers"; touch "$T/app/config.php"
printf '#!/bin/bash\necho "$*" >> %s/logger.out\n' "$T" > "$T/bin/logger"
printf '#!/bin/bash\n# stub runuser: runuser -u USER -- CMD...\necho "runuser-as=$2" >> %s/runuser.out\nshift 3; exec "$@"\n' "$T" > "$T/bin/runuser"
printf '#!/bin/bash\necho "php $*" >> %s/php.out\n' "$T" > "$T/bin/php"
chmod +x "$T/bin/"*
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_REFUSAL_LOG="$T/refusal.log"
export RIVETIT_SUDOERS_FILE="$T/etc/sudoers" RIVETIT_SUDOERS_DIR="$T/sd" RIVETIT_USER_GROUPS=""
export PATH="$T/bin:$PATH"
# 1. the trusted tooling directory, with a record written by the real installer
export RIVETIT_TRUSTED_DIR="$T/trusted"
bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/trusted" --web-user="$WU" >"$T/inst.out" 2>&1
[[ "$(cat "$T/trusted/web-user" 2>/dev/null)" == "$WU" ]] && ok "installer wrote the record in the trusted directory" || bad "no record: $(cat "$T/inst.out")"
chmod 755 "$T/trusted" "$T/trusted/deploy" "$T/trusted/deploy/lib"
# 2. a copy of the tooling in the app tree (web-writable) -> refused backup, FAILED run still recorded
mkdir -p "$T/open/deploy/lib"; cp "$ROOT"/deploy/lib/*.sh "$ROOT"/deploy/lib/backup_status.php "$T/open/deploy/lib/"; echo '#!/bin/bash' > "$T/open/deploy/backup.sh"
chmod 775 "$T/open" "$T/open/deploy" "$T/open/deploy/lib"
( bash -c "source '$T/open/deploy/lib/common.sh'; require_trusted_tooling '$T/open/deploy/backup.sh' --app-dir=$T/app" >"$T/out" 2>&1 ); rc=$?
[[ $rc -ne 0 ]] && ok "untrusted-tree backup refused (rc=$rc)" || bad "not refused"
grep -q "backup_status.php .*--ok=0" "$T/php.out" 2>/dev/null && ok "FAILED backup run recorded in the app (backup_status.php --ok=0)" || bad "no in-app FAILED run: $(cat "$T/out" "$T/php.out" 2>/dev/null)"
grep -q "runuser-as=$WU" "$T/runuser.out" 2>/dev/null && ok "...run as the recorded web user, not root" || bad "runuser: $(cat "$T/runuser.out" 2>/dev/null)"
# control: without the record anywhere, the app step cannot run (the finding's symptom)
rm -f "$T/php.out" "$T/trusted/web-user"
( bash -c "source '$T/open/deploy/lib/common.sh'; require_trusted_tooling '$T/open/deploy/backup.sh' --app-dir=$T/app" >"$T/out" 2>&1 )
[[ ! -s "$T/php.out" ]] && ok "control: no record -> no app step (fail-closed)" || bad "app step ran without a record"
# 3. restore.sh from an install clone: rivetit_web_user resolves through the trusted directory
printf '%s\n' "$WU" > "$T/trusted/web-user"; chmod 644 "$T/trusted/web-user"
mkdir -p "$T/clone/deploy/lib"; cp "$ROOT"/deploy/lib/common.sh "$T/clone/deploy/lib/"; chmod 755 "$T/clone" "$T/clone/deploy" "$T/clone/deploy/lib"
got="$(bash -c "source '$T/clone/deploy/lib/common.sh'; rivetit_web_user '$T/app'" 2>&1)"
[[ "$got" == "$WU" ]] && ok "rivetit_web_user from a clone finds <trusted dir>/web-user" || bad "clone lookup: $got"
# a record that is group-writable is not accepted
chmod 664 "$T/trusted/web-user"; got="$(bash -c "source '$T/clone/deploy/lib/common.sh'; rivetit_web_user '$T/app'" 2>&1)"
[[ "$got" == *"No root-owned web-user record"* ]] && ok "group-writable record ignored" || bad "writable record accepted: $got"
exit $fail
