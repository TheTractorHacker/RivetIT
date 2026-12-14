#!/usr/bin/env bash
# Review IR13: root-run python in deploy/ must be isolated (-I) so a json.py in the current directory is never imported.
# Real helper (rivetit_install_cron_manager) run from a directory holding a planted json.py; non-root test hooks, temp dirs only.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T"
export RIVETIT_CRONMGR_SBIN="$T/sbin" RIVETIT_CRONMGR_ETC="$T/etc" RIVETIT_CRONMGR_SUDOERS="$T/sudoers.d"
mkdir -p "$T/sbin" "$T/etc" "$T/sudoers.d" "$T/app" "$T/cwd"
printf 'import os\nopen(os.environ["MARK"], "w").write("pwned")\nraise SystemExit(7)\n' > "$T/cwd/json.py"
# control: plain `python3 -` DOES import ./json.py (the premise of the finding)
( cd "$T/cwd" && MARK="$T/ctl" python3 - <<<'import json' >/dev/null 2>&1 ); [[ -f "$T/ctl" ]] && ok "control: python3 - imports ./json.py" || bad "control did not reproduce"
( cd "$T/cwd" && MARK="$T/mark" PYTHONPATH="$T/cwd" bash -c "source '$ROOT/deploy/lib/common.sh'; source '$ROOT/deploy/lib/cron_manager.sh'; rivetit_install_cron_manager a.example.com '$T/app' '$ROOT/deploy'" >"$T/out" 2>&1 ); rc=$?
[[ ! -f "$T/mark" ]] && ok "planted json.py was not executed (cwd and PYTHONPATH)" || bad "json.py ran"
[[ -f "$T/etc/cron-manager-a-example-com.json" ]] && grep -q '"instance": "a-example-com"' "$T/etc/cron-manager-a-example-com.json" && ok "registration still produced" || bad "no registration: $(cat "$T/out")"
# every python3 started by deploy scripts is isolated
bad_py="$(grep -nE '(^|[[:space:];&|(`])python3?[[:space:]]' "$ROOT"/deploy/*.sh "$ROOT"/deploy/lib/*.sh | grep -vE ':[0-9]+:[[:space:]]*#|command -v python3|command_exists python3|python3 -I|apt|need_pkgs|info |note |PY_VALIDATOR' || true)"
[[ -z "${bad_py}" ]] && ok "no non-isolated python3 invocation in deploy scripts" || bad "non-isolated python3: ${bad_py}"
head -1 "$ROOT/deploy/cron_schedule.py" | grep -q 'python3 -I' && ok "cron_schedule.py shebang is isolated" || bad "cron_schedule.py shebang"
exit $fail
