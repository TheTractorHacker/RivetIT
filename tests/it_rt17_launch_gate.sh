#!/usr/bin/env bash
# IT-RT17 lane C: launch_gate.sh (a) skips a file that carries the gate's second helper marker (a new stub needs no edit of the gate), (b) refuses a leftover empty/symlink file that the default glob picked up, (c) refuses to run
# database tests without an explicit scratch key file, (d) selects it_rt17_* tests by default. Uses a stub run_tests.sh in a throwaway copy of the gate, so it runs no real tests.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
STUB="$(mktemp -d /tmp/rt17g.XXXXXX)"; trap 'rm -rf "$STUB"' EXIT; trap 'exit 143' INT TERM HUP
mkdir -p "$STUB/tests/support"; cp "$ROOT/tests/support/launch_gate.sh" "$STUB/tests/support/launch_gate.sh"
printf '#!/usr/bin/env bash\nshift\nprintf "%%s\\n" "$@" > "%s/args"\necho "passed $#, failed 0, skipped 0"\n' "$STUB" > "$STUB/tests/support/run_tests.sh"
printf '<?php\n// real\n' > "$STUB/tests/it_rt17_real.php"
printf '<?php\n// gate:helper (not a test)\n' > "$STUB/tests/it_rt17_stub_x.php"
g(){ ( cd "$STUB" && git init -q . 2>/dev/null; env RT_GATE_ALLOW_NO_DB=1 bash tests/support/launch_gate.sh "$@" 2>&1; echo "rc=$?" ); }
out="$(g)"; args="$(tr '\n' ' ' < "$STUB/args" 2>/dev/null)"
[[ "$out" == *rc=0* && "$args" == *it_rt17_real.php* && "$args" != *it_rt17_stub_x* ]] && ok "an it_rt17_* test is in the default set; a gate:helper file is not" || bad "default set: $out / $args"
out="$(g tests/it_rt17_stub_x.php)"
[[ "$out" == *rc=2* && "$out" == *"helpers are not tests"* ]] && ok "a gate:helper file given by name is refused" || bad "helper by name: $out"
: > "$STUB/tests/it_rt17_zz_empty.sh"
out="$(g)"; [[ "$out" == *rc=2* && "$out" == *"empty, a symlink"* ]] && ok "an empty leftover picked up by the default glob refuses the gate" || bad "empty leftover: $out"
rm -f "$STUB/tests/it_rt17_zz_empty.sh"; ln -s "$STUB/tests/it_rt17_real.php" "$STUB/tests/it_rt17_zz_link.php"
out="$(g)"; [[ "$out" == *rc=2* && "$out" == *"empty, a symlink"* ]] && ok "a symlink leftover refuses the gate" || bad "symlink leftover: $out"
rm -f "$STUB/tests/it_rt17_zz_link.php"
# the key guard (database mode: DSC_* set, RT_GATE_ALLOW_NO_DB unset)
gk(){ ( cd "$STUB" && git init -q . 2>/dev/null; env -u RIVETIT_KEYFILE DSC_DB=x_scratch DSC_SOCK=/nonexistent/s "$@" bash tests/support/launch_gate.sh 2>&1; echo "rc=$?" ); }
out="$(gk)"; [[ "$out" == *rc=2* && "$out" == *RIVETIT_KEYFILE* ]] && ok "database mode without RIVETIT_KEYFILE: refused up front" || bad "no key: $out"
out="$(gk RIVETIT_KEYFILE=/etc/rivetit/keys.json)"; [[ "$out" == *rc=2* && "$out" == *"/etc/rivetit"* ]] && ok "database mode with the live key path: refused up front" || bad "live key: $out"
out="$(gk RIVETIT_KEYFILE=/tmp/rt17g-scratch-keys.json)"; [[ "$out" == *rc=0* ]] && ok "database mode with a scratch key: runs" || bad "scratch key: $out"
exit "$fail"
