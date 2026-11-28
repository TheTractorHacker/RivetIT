#!/usr/bin/env bash
# IT-RT16: tests/support/launch_gate.sh accepts only real test files (realpath under <repo>/tests/, *.php|*.sh, non-empty), never a support helper or a flag, and
# '--fail-on-skip' alone selects the default set instead of exiting 2 (checked by reading the selection, not by running the whole set).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
G="$ROOT/tests/support/launch_gate.sh"
T="$ROOT/tests/it_rt16_zz_gate_tmp.sh"; ln -sf "$ROOT/tests/support/test_env.sh" "$T"; : > "$ROOT/tests/it_rt16_zz_empty.sh"
trap 'rm -f "$T" "$ROOT/tests/it_rt16_zz_empty.sh"' EXIT; trap 'exit 143' INT TERM HUP
g(){ RT_GATE_ALLOW_NO_DB=1 bash "$G" "$@" 2>&1; }
for a in --help -v tests/support/test_env.sh tests/support/launch_gate.sh tests/it_rt16_zz_gate_tmp.sh tests/it_rt16_zz_empty.sh ./nonexistent.php /etc/passwd; do
  out="$(g "$a")"; rc=$?
  [[ "$rc" == 2 && "$out" != *PASS* ]] && ok "'$a' refused (exit 2)" || bad "'$a' rc=$rc: ${out:0:120}"
done
out="$(g --fail-on-skip tests/it_rt16_dump_filter.php)"; rc=$?
[[ "$rc" == 0 && "$out" == *"PASS"*it_rt16_dump_filter* && "$out" == *"passed 1"* ]] && ok "a real test file runs and passes" || bad "real file rc=$rc ${out:0:200}"
# '--fail-on-skip' alone: not the "arguments given but no test file" refusal (the default set is selected). Checked with a stub run_tests.sh that records its arguments.
STUB="$(mktemp -d /tmp/rt16g.XXXXXX)"; trap 'rm -rf "$STUB"; rm -f "$T" "$ROOT/tests/it_rt16_zz_empty.sh"' EXIT
mkdir -p "$STUB/tests/support"; cp "$G" "$STUB/tests/support/launch_gate.sh"
printf '#!/usr/bin/env bash\nshift\nprintf "%%s\\n" "$@" > "%s/args"\necho "passed $#, failed 0, skipped 0"\n' "$STUB" > "$STUB/tests/support/run_tests.sh"
printf '<?php\n' > "$STUB/tests/it_rt10_a.php"; printf '<?php\n' > "$STUB/tests/it_rt16_b.php"
( cd "$STUB" && git init -q . 2>/dev/null; RT_GATE_ALLOW_NO_DB=1 bash tests/support/launch_gate.sh --fail-on-skip >/dev/null 2>&1; echo "rc=$?" > "$STUB/rc" )
[[ "$(cat "$STUB/rc")" == rc=0 && "$(cat "$STUB/args" 2>/dev/null | tr '\n' ' ')" == *it_rt10_a.php*it_rt16_b.php* ]] && ok "--fail-on-skip alone runs the default set (it_rt10..it_rt16)" || bad "flag alone: $(cat "$STUB/rc") $(cat "$STUB/args" 2>/dev/null | tr '\n' ' ')"
exit "$fail"
