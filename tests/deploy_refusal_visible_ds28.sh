#!/usr/bin/env bash
# IT-DS-28 follow-up: a refused privileged run is never silent, and update.sh warns/repoints units that still use the app tree.
# Stub logger / php / runuser, temp dirs, non-root test hooks. No root, no host changes.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$T/bin" "$T/open/deploy/lib"
cat > "$T/bin/logger" <<S
#!/bin/bash
echo "\$*" >> "$T/logger.out"
S
chmod +x "$T/bin/logger"
cp "$ROOT/deploy/lib/common.sh" "$T/open/deploy/lib/"; echo '#!/bin/bash' > "$T/open/deploy/backup.sh"
chmod 775 "$T/open" "$T/open/deploy" "$T/open/deploy/lib"; chmod 664 "$T/open/deploy/lib/common.sh"
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_REFUSAL_LOG="$T/refusal.log"
# 1. refusal: non-zero, syslog line, log line
PATH="$T/bin:$PATH" bash -c "source '$T/open/deploy/lib/common.sh'; require_trusted_tooling '$T/open/deploy/backup.sh' --app-dir=$T/app" >"$T/out" 2>&1; rc=$?
[[ $rc -ne 0 ]] && ok "refusal exits non-zero ($rc)" || bad "refusal exit code was 0"
grep -q "rivetit-deploy -p auth.err" "$T/logger.out" && ok "logger line written (tag rivetit-deploy, auth.err)" || bad "no logger line"
grep -q "\[REFUSED\] backup:" "$T/refusal.log" && ok "[REFUSED] line appended to the script log" || bad "no log line"
grep -q "install-trusted-tooling.sh" "$T/out" && ok "message tells the operator the fix" || bad "message"
# 2. bootstrap mode (update.sh) warns, reports, continues
rm -f "$T/logger.out" "$T/refusal.log"
PATH="$T/bin:$PATH" RIVETIT_TOOLING_BOOTSTRAP=1 bash -c "source '$T/open/deploy/lib/common.sh'; require_trusted_tooling '$T/open/deploy/backup.sh'; echo CONTINUED" >"$T/out" 2>&1
grep -q CONTINUED "$T/out" && grep -q "WARNING" "$T/refusal.log" && ok "bootstrap mode warns, logs and continues" || bad "bootstrap mode"
# 3. update.sh: warning + installer run when a unit still points into the app tree
mkdir -p "$T/units" "$T/dep"; cp -r "$ROOT/deploy/lib" "$ROOT/deploy/install-trusted-tooling.sh" "$ROOT/deploy/templates" "$T/dep/"; sed '$d' "$ROOT/deploy/update.sh" > "$T/dep/update_fn.sh"
cat > "$T/units/rivetit-backup-x.service" <<S
[Service]
ExecStart=/usr/bin/env bash /var/www/app/deploy/backup.sh --app-dir=/var/www/app
S
out="$(PATH="$T/bin:$PATH" RIVETIT_UNIT_DIR="$T/units" RIVETIT_TRUSTED_DIR="$T/trusted" bash -c "source '$T/dep/update_fn.sh'; ensure_trusted_tooling" 2>&1)"
[[ "$out" == *"HOST STEP REQUIRED"* && "$out" == *"rivetit-backup-x.service"* ]] && ok "update.sh prints the loud host-step warning naming the unit" || bad "no warning: $out"
grep -q "ExecStart=/usr/bin/env bash $T/trusted/deploy/backup.sh" "$T/units/rivetit-backup-x.service" && ok "unit repointed to the root-owned copy" || bad "unit not repointed: $(cat "$T/units/rivetit-backup-x.service")"
[[ -f "$T/trusted/deploy/lib/common.sh" ]] && ok "installer ran (trusted copy exists)" || bad "installer did not run"
out2="$(PATH="$T/bin:$PATH" RIVETIT_UNIT_DIR="$T/units" RIVETIT_TRUSTED_DIR="$T/trusted" bash -c "source '$T/dep/update_fn.sh'; ensure_trusted_tooling" 2>&1)"
[[ "$out2" != *"HOST STEP REQUIRED"* ]] && ok "no warning once the units are repointed" || bad "warning repeated"
grep -q "REQUIRED host step" "$ROOT/deploy/README.md" && grep -q "install-trusted-tooling.sh --repoint-units" "$ROOT/docs/DEPLOYMENT.md" && ok "docs state the required host step with the commands" || bad "docs"
exit $fail
