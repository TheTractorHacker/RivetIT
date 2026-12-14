#!/usr/bin/env bash
# IT-RT17: a tests/*.php|sh file that declares the gate's helper marker (spelled out in the stub below) is not a test: the gate refuses a selection made only of helpers (exit 2) and never counts one as a PASS;
# the shipped stub tests/it_rt16_stub_contact.php declares itself.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
G="$ROOT/tests/support/launch_gate.sh"
H="$ROOT/tests/it_rt17_zz_helper_tmp.php"; trap 'rm -f "$H"' EXIT; trap 'exit 143' INT TERM HUP
M='RT-GATE-''HELPER'   # spelled in two pieces: this file must not carry the marker itself (the gate would treat THIS test as a helper and never run it)
printf '<?php\n// %s\nexit(0);\n' "$M" > "$H"
out="$(RT_GATE_ALLOW_NO_DB=1 bash "$G" tests/it_rt17_zz_helper_tmp.php 2>&1)"; rc=$?
[[ "$rc" == 2 && "$out" != *PASS* ]] && ok "a declared helper alone is refused (exit 2), no PASS line" || bad "helper rc=$rc ${out:0:150}"
out="$(RT_GATE_ALLOW_NO_DB=1 bash "$G" tests/it_rt16_stub_contact.php 2>&1)"; rc=$?
[[ "$rc" == 2 && "$out" != *PASS* ]] && ok "the shipped it_rt16_stub_contact.php helper is refused (exit 2)" || bad "stub rc=$rc ${out:0:150}"
printf '<?php\n// not a helper\nexit(0);\n' > "$H"
out="$(RT_GATE_ALLOW_NO_DB=1 bash "$G" tests/it_rt17_zz_helper_tmp.php 2>&1)"; rc=$?
[[ "$rc" == 0 && "$out" == *PASS* ]] && ok "the same file without the marker is a test and passes" || bad "plain rc=$rc ${out:0:150}"
exit "$fail"
