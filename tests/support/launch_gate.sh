#!/usr/bin/env bash
# IT-RT13: the launch gate. Runs the red-team regression tests (every tests/it_rt<N>_* file, or the test files given as arguments) through run_tests.sh --fail-on-skip: a skipped test
# is a test that did not run, so it fails the gate. Needs the scratch environment the tests need (DSC_SOCK / DSC_DB of a PRIVATE MariaDB with db.sql loaded, a scratch config.php;
# RIVETIT_REDIS_PORT of a private redis or an unreachable port; RIVETIT_TEST_MYSQL_ROOT for the migration tests), so run it where those exist (CI job or the release box), not on the live host.
set -u
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$here/../.." || exit 2
# IT-RT15: the gate always runs strict, so --fail-on-skip is accepted as a no-op; any other argument starting with '-' is refused (it used to be run as a "test file": the gate printed
# "passed 0" and exited 0), and so is anything that is not an existing file. No test selected, or no test that actually ran, fails the gate (exit 2) instead of passing it.
args=(); given=0
repo="$(pwd -P)"
for a in "$@"; do
  if [[ "$a" == "--fail-on-skip" ]]; then continue; fi
  if [[ "$a" == -* ]]; then echo "launch_gate.sh: unknown option '$a' (the gate takes test files only; it always runs with --fail-on-skip)" >&2; exit 2; fi
  given=1
  # IT-RT16: only a real test: a file directly under <repo>/tests/ named *.php or *.sh (never tests/support/*, an empty stub or a path spelled around the check), resolved with realpath
  rp="$(realpath -e -- "$a" 2>/dev/null)" || { echo "launch_gate.sh: '$a' is not a test file" >&2; exit 2; }
  if [[ ! -f "$rp" || "$(dirname -- "$rp")" != "${repo}/tests" || ! "$(basename -- "$rp")" =~ ^[A-Za-z0-9_.-]+\.(php|sh)$ ]]; then echo "launch_gate.sh: '$a' is not a test file (only tests/<name>.php|sh)" >&2; exit 2; fi
  [[ -s "$rp" ]] || { echo "launch_gate.sh: '$a' is empty" >&2; exit 2; }
  args+=("tests/$(basename -- "$rp")")
done
if [[ "$given" -eq 1 && ${#args[@]} -eq 0 ]]; then echo "launch_gate.sh: arguments were given but no test file among them (use no arguments for the default set)" >&2; exit 2; fi
if [[ ${#args[@]} -gt 0 ]]; then files=("${args[@]}"); else shopt -s nullglob; files=(tests/it_rt[0-9]*_*.php tests/it_rt[0-9]*_*.sh); shopt -u nullglob; fi
# the tests need a PRIVATE scratch DB: without it every one of them would skip, so say so up front (RT_GATE_ALLOW_NO_DB=1 is for the gate's own self-test)
if [[ "${RT_GATE_ALLOW_NO_DB:-0}" != "1" && ( -z "${DSC_DB:-}" || -z "${DSC_SOCK:-}" ) ]]; then
  echo "launch_gate.sh: DSC_DB / DSC_SOCK are not set (a private scratch MariaDB is required, see the header)" >&2; exit 2
fi
# IT-RT17: the gate runs database tests, so it needs an explicit scratch key file too (the key store falls back to the host's LIVE /etc/rivetit/keys.json). The tests refuse on their own (test_bootstrap.php); this says so up front.
if [[ "${RT_GATE_ALLOW_NO_DB:-0}" != "1" ]]; then
  _kf="${RIVETIT_KEYFILE:-}"
  if [[ -z "$_kf" ]]; then echo "launch_gate.sh: RIVETIT_KEYFILE is not set: export the path of a SCRATCH key file (never /etc/rivetit/keys.json)" >&2; exit 2; fi
  case "$(realpath -m -- "$_kf" 2>/dev/null || echo "$_kf")" in /etc/rivetit|/etc/rivetit/*) echo "launch_gate.sh: RIVETIT_KEYFILE=$_kf is inside /etc/rivetit (the host's live key location)" >&2; exit 2;; esac
fi
# IT-RT14: helpers that only do something when another test calls them (they exit 0 when run alone) are not tests: they must not count as a PASS
# IT-RT17: a file whose first 8 lines contain "gate:helper" is a helper too (a new stub needs no edit here); a globbed default file that is empty or a symlink (a leftover of a killed test) refuses the gate, as an explicit one does.
helpers=" tests/it_rt13_convert_tz_views.php "
kept=()
for f in "${files[@]}"; do
  [[ "$helpers" == *" $f "* ]] && continue
  if [[ "$given" -eq 0 ]]; then
    if [[ -L "$f" || ! -f "$f" || ! -s "$f" ]]; then echo "launch_gate.sh: '$f' is empty, a symlink or not a regular file (a leftover of a killed test?): remove it" >&2; exit 2; fi
  fi
  # IT-RT17: a helper declares itself with "RT-GATE-HELPER" (first 15 lines, any comment style) or "gate:helper" (first 8 lines); it is never counted as a test
  if head -n 15 -- "$f" 2>/dev/null | grep -q 'RT-GATE-HELPER'; then continue; fi
  if head -n 8 -- "$f" 2>/dev/null | grep -q 'gate:helper'; then continue; fi
  kept+=("$f")
done
files=("${kept[@]}")
if [[ ${#files[@]} -eq 0 ]]; then echo "launch_gate.sh: no test selected (helpers are not tests)" >&2; exit 2; fi
# IT-RT14: a record of what the gate ran: commit, Redis reachable or not, counts. Always printed; also written to $RT_GATE_SUMMARY (a file path) when that is set, so it can be attached to the release record.
sha="$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
redis=down
if (exec 3<>"/dev/tcp/${RIVETIT_REDIS_HOST:-127.0.0.1}/${RIVETIT_REDIS_PORT:-1}") 2>/dev/null; then redis=up; fi
out="$(mktemp "${TMPDIR:-/tmp}/rt-gate.XXXXXX")" || exit 2
trap 'rm -f "$out"' EXIT
bash tests/support/run_tests.sh --fail-on-skip "${files[@]}" 2>&1 | tee "$out"
rc=${PIPESTATUS[0]}
counts="$(grep -E '^passed [0-9]+, failed [0-9]+, skipped [0-9]+' "$out" | tail -1)"
# a run that executed fewer tests than were selected (or none) is not a pass
ran=0; for n in $(printf '%s\n' "$counts" | grep -oE '[0-9]+' ); do ran=$((ran + n)); done
if [[ "$rc" -eq 0 && "$ran" -lt "${#files[@]}" ]]; then echo "launch_gate.sh: only $ran of ${#files[@]} selected tests ran" >&2; rc=2; fi
summary="launch gate: commit $sha, redis $redis, ${counts:-no result line}, exit $rc"
echo "$summary"
if [[ -n "${RT_GATE_SUMMARY:-}" ]]; then printf '%s\n' "$summary" > "$RT_GATE_SUMMARY" 2>/dev/null || echo "could not write $RT_GATE_SUMMARY" >&2; fi
exit "$rc"
