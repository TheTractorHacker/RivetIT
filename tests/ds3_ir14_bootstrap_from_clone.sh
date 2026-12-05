#!/usr/bin/env bash
# Review IR14: install.sh / full-restore-deploy.sh / harden.sh must work from a clone owned by the operator (documented fresh-install and
# disaster-recovery path), but only after (a) printing what they trust, (b) refusing a clone others can write, and (c) copying deploy/ to the
# root-owned tooling dir FIRST and re-running from that copy. Real helpers (rivetit_bootstrap_root, rivetit_bootstrap_clone_reason, the real
# install-trusted-tooling.sh) with a probe script that uses them exactly as the three bootstrap scripts do. Non-root test hooks only:
# the clone is owned by the current user, which plays "the account that ran sudo"; uid 99999 plays root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 700 "$T"; trap 'chmod -R u+w "$T" 2>/dev/null; rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
ME="$(id -u)"
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID=99999 RIVETIT_BOOTSTRAP_ROOT_UID=99999 RIVETIT_BOOTSTRAP_REEXEC_TRUST_UID="$ME"
export SUDO_UID="$ME" SUDO_USER=operator RIVETIT_TRUST_STOP="$T" RIVETIT_TRUSTED_DIR="$T/trusted" RIVETIT_REFUSAL_LOG="$T/refusal.log"
export RIVETIT_SUDOERS_FILE="$T/sudoers" RIVETIT_SUDOERS_DIR="$T/sd" RIVETIT_USER_GROUPS=""; : > "$T/sudoers"; mkdir -p "$T/sd"
mkdir -p "$T/bin"; printf '#!/bin/bash\nexit 0\n' > "$T/bin/logger"; chmod +x "$T/bin/logger"; export PATH="$T/bin:$PATH"
mk_clone() { rm -rf "$T/clone" "$T/trusted"; mkdir -p "$T/clone"; cp -r "$ROOT/deploy" "$T/clone/deploy"; rm -rf "$T/clone/deploy/stress"
    cat > "$T/clone/deploy/probe.sh" <<'P'
#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "${SCRIPT_DIR}/lib/common.sh"
rivetit_bootstrap_root "${BASH_SOURCE[0]}" "${PROBE_WEB:-}" "${PROBE_DRY:-0}" "$@"
echo "RUNNING-FROM ${SCRIPT_DIR} args=$* clone=${RIVETIT_BOOTSTRAP_CLONE:-none}"
P
    chmod -R go-w "$T/clone"; chmod 755 "$T/clone/deploy/probe.sh"; }
run() { bash "$T/clone/deploy/probe.sh" "$@" 2>&1; }

# 1. the documented path: operator-owned clone
mk_clone; out="$(run --domain=x.example.com --flag "two words")"; rc=$?
[[ $rc -eq 0 ]] && ok "operator-owned clone is accepted" || bad "refused: $out"
[[ "$out" == *"deploy/ fingerprint"* && "$out" == *"$T/clone/deploy"* && "$out" == *"not root-owned tooling"* ]] && ok "prints what it trusts (path, owner rule, fingerprint)" || bad "no trust notice: $out"
[[ -f "$T/trusted/deploy/lib/common.sh" && -f "$T/trusted/deploy/probe.sh" ]] && ok "deploy/ copied to the tooling dir first" || bad "no copy"
[[ "$out" == *"RUNNING-FROM $T/trusted/deploy args=--domain=x.example.com --flag two words clone=$T/clone"* ]] && ok "re-executed from the copy with the original arguments, clone passed along" || bad "not re-executed: $out"
# 2. the copy now runs on its own (already trusted: no second bootstrap)
out="$(RIVETIT_TRUST_UID="$ME" bash "$T/trusted/deploy/probe.sh" a 2>&1)"; [[ "$out" == *"RUNNING-FROM $T/trusted/deploy args=a clone=none"* && "$out" != *"fingerprint"* ]] && ok "the root-owned copy runs directly, without bootstrapping" || bad "copy direct run: $out"
# 3. refusals
mk_clone; chmod g+w "$T/clone/deploy/lib/common.sh"; out="$(run)"; rc=$?
[[ $rc -ne 0 && "$out" == *"writable by group or others"* && ! -d "$T/trusted/deploy" ]] && ok "clone with a group-writable file refused, nothing copied" || bad "group-writable accepted rc=$rc: $out"
mk_clone; chmod o+w "$T/clone/deploy"; out="$(run)"; rc=$?
[[ $rc -ne 0 && "$out" == *"writable"* && ! -d "$T/trusted/deploy" ]] && ok "world-writable deploy/ refused" || bad "o+w accepted: $out"
mk_clone; chmod 777 "$T/clone"; out="$(run)"; rc=$?
[[ $rc -ne 0 && "$out" == *"writable"* && ! -d "$T/trusted/deploy" ]] && ok "writable parent directory refused" || bad "parent accepted: $out"
mk_clone; out="$(SUDO_UID=12345 run)"; rc=$?
[[ $rc -ne 0 && "$out" == *"neither root nor the account that ran sudo"* ]] && ok "owner that is neither root nor the sudo user refused" || bad "foreign owner accepted: $out"
mk_clone; out="$(env -u SUDO_UID bash "$T/clone/deploy/probe.sh" 2>&1)"; rc=$?
[[ $rc -ne 0 && "$out" == *"neither root nor"* ]] && ok "no sudo user and not root-owned: refused" || bad "no SUDO_UID accepted: $out"
mk_clone; out="$(PROBE_WEB="$(id -un)" run)"; rc=$?
[[ $rc -ne 0 && "$out" == *"owned by the web user"* && ! -d "$T/trusted/deploy" ]] && ok "clone owned by the web user refused" || bad "web-owned accepted: $out"
mk_clone; ln -s /etc/passwd "$T/clone/deploy/evil-link"; out="$(run)"; rc=$?
[[ $rc -ne 0 && "$out" == *"symlink"* ]] && ok "symlink inside deploy/ refused" || bad "symlink accepted: $out"
grep -q "Refusing to run as root from" "$T/refusal.log" && ok "refusal is logged (never silent)" || bad "refusal not logged"
# 4. loop guard: a re-exec'd script that is still not root-protected stops
mk_clone; out="$(RIVETIT_BOOTSTRAPPED=1 run)"; rc=$?
[[ $rc -ne 0 && "$out" == *"refusing to loop"* ]] && ok "no re-exec loop when the copy is not root-protected" || bad "loop guard: $out"
# 5. dry run: validates and prints, copies nothing, runs in place
mk_clone; out="$(PROBE_DRY=1 run --dry-run)"; rc=$?
[[ $rc -eq 0 && ! -d "$T/trusted/deploy" && "$out" == *"RUNNING-FROM $T/clone/deploy"* && "$out" == *"Dry run"* ]] && ok "dry run copies nothing" || bad "dry run: $out"
# 6. the web-user record is written at bootstrap when the account exists
if id -u nobody >/dev/null 2>&1; then mk_clone; out="$(PROBE_WEB=nobody run)"; [[ "$(cat "$T/trusted/web-user" 2>/dev/null)" == nobody ]] && ok "bootstrap records the web user it was given" || bad "no record: $out"; fi
# 7. the three real scripts use it
for s in install.sh full-restore-deploy.sh harden.sh; do grep -q 'rivetit_bootstrap_root' "$ROOT/deploy/$s" && ok "$s bootstraps through rivetit_bootstrap_root" || bad "$s does not"; done
grep -q 'REPO_ROOT="${RIVETIT_BOOTSTRAP_CLONE}"' "$ROOT/deploy/install.sh" && ok "install.sh still copies the operator's clone (not GitHub) after the re-exec" || bad "REPO_ROOT not carried over"
exit $fail
