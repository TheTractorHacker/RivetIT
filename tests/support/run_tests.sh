#!/usr/bin/env bash
# IT-RT9: a tiny runner that honours the SKIP convention: exit 77 = the whole test was skipped (a needed tool is missing), reported apart from PASS.
# usage: tests/support/run_tests.sh tests/it_rt9_restore_server.sh tests/it_rt9_dump_filter.php ...   (.php files run with php, anything else with bash)
# Exit status: 0 when nothing failed (skips are listed, not hidden), 1 when any test failed.
pass=0; fail=0; skip=0; failed=(); skipped=()
for t in "$@"; do
  case "$t" in *.php) cmd=(php "$t");; *) cmd=(bash "$t");; esac
  "${cmd[@]}" >/dev/null 2>&1; rc=$?
  case "$rc" in
    0)  pass=$((pass + 1)); echo "PASS    $t";;
    77) skip=$((skip + 1)); skipped+=("$t"); echo "SKIPPED $t";;
    *)  fail=$((fail + 1)); failed+=("$t"); echo "FAIL    $t (exit $rc)";;
  esac
done
echo "passed $pass, failed $fail, skipped $skip"
[[ ${#skipped[@]} -eq 0 ]] || echo "skipped: ${skipped[*]}"
[[ $fail -eq 0 ]]
