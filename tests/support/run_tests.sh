#!/usr/bin/env bash
# IT-RT9/11: a tiny runner that honours the SKIP convention: exit 77 = the whole test was skipped (a needed tool is missing), reported apart from PASS.
# usage: tests/support/run_tests.sh [--fail-on-skip] tests/it_rt9_restore_server.sh tests/it_rt9_dump_filter.php ...   (.php files run with php, anything else with bash)
# Exit status: 0 when nothing failed (skips are listed, not hidden), 1 when any test failed.
# IT-RT11: --fail-on-skip (or RT_STRICT=1) also fails when anything was skipped: use it for launch gates and CI, where a skipped test is a test that did not run.
# The output of every test is kept in a private temp folder (RT_LOG_DIR to choose it) instead of /dev/null: the last 20 lines are printed for a FAIL and the SKIP reason
# for a SKIPPED, and the folder is removed at exit unless RT_KEEP_LOGS=1.
# IT-RT13: the SKIP line may be indented. IT-RT12: a test that exits 0 but prints a line starting with SKIP is reported as PARTIAL and counts as skipped. --fail-on-skip is recognised anywhere on the command line; RT_TIMEOUT (seconds, default 600, 0 = none) kills a test that hangs (exit 124 = FAIL).
strict="${RT_STRICT:-0}"
tests=()
for a in "$@"; do
  # IT-RT15: only --fail-on-skip is a flag; any other argument starting with '-' is a mistake (it used to be run as a test file), and an empty list is a mistake too
  if [[ "$a" == "--fail-on-skip" ]]; then strict=1
  elif [[ "$a" == -* ]]; then echo "run_tests.sh: unknown option '$a' (only --fail-on-skip is accepted)" >&2; exit 2
  else tests+=("$a"); fi
done
if [[ ${#tests[@]} -eq 0 ]]; then echo "run_tests.sh: no test files given" >&2; exit 2; fi
tmo="${RT_TIMEOUT:-600}"
logdir="$(mktemp -d "${RT_LOG_DIR:-${TMPDIR:-/tmp}}/rt-run.XXXXXX")" || exit 2
cleanup() { [[ "${RT_KEEP_LOGS:-0}" == "1" ]] && echo "logs kept in $logdir" || rm -rf "$logdir"; }
trap cleanup EXIT
trap 'exit 130' INT TERM
pass=0; fail=0; skip=0; failed=(); skipped=(); n=0
for t in "${tests[@]}"; do
  n=$((n + 1)); out="$logdir/$n.log"
  case "$t" in *.php) cmd=(php "$t");; *) cmd=(bash "$t");; esac
  if [[ "$tmo" != "0" ]] && command -v timeout >/dev/null 2>&1; then cmd=(timeout --foreground -k 10 "$tmo" "${cmd[@]}"); fi
  "${cmd[@]}" >"$out" 2>&1; rc=$?
  case "$rc" in
    0)  # IT-RT12: a test that ran but printed a line starting with SKIP skipped a SECTION (a missing Redis, a second DB, ...): reported as PARTIAL, counted as skipped (strict mode fails it)
        if grep -q -E '^[[:space:]]*SKIP' "$out"; then skip=$((skip + 1)); skipped+=("$t"); echo "PARTIAL $t (passed, but sections were skipped)"; grep -m3 -E '^[[:space:]]*SKIP' "$out" | cut -c1-200 | sed 's/^/        reason: /'
        else pass=$((pass + 1)); echo "PASS    $t"; fi;;
    77) skip=$((skip + 1)); skipped+=("$t"); echo "SKIPPED $t"; grep -i -m1 'skip' "$out" | sed 's/^/        reason: /';;
    *)  fail=$((fail + 1)); failed+=("$t"); echo "FAIL    $t (exit $rc$([[ $rc -eq 124 ]] && echo ", timed out after ${tmo}s"))"; tail -n 20 "$out" | sed 's/^/        | /';;
  esac
done
echo "passed $pass, failed $fail, skipped $skip"
[[ ${#skipped[@]} -eq 0 ]] || echo "skipped: ${skipped[*]}"
[[ $fail -eq 0 ]] || exit 1
if [[ "$strict" == "1" && $skip -gt 0 ]]; then echo "strict mode: $skip test(s) skipped, failing"; exit 1; fi
exit 0
