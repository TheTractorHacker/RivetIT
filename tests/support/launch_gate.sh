#!/usr/bin/env bash
# IT-RT13: the launch gate. Runs the red-team regression tests (it_rt10_* .. it_rt14_*, or the test files given as arguments) through run_tests.sh --fail-on-skip: a skipped test
# is a test that did not run, so it fails the gate. Needs the scratch environment the tests need (DSC_SOCK / DSC_DB of a PRIVATE MariaDB with db.sql loaded, a scratch config.php;
# RIVETIT_REDIS_PORT of a private redis or an unreachable port; RIVETIT_TEST_MYSQL_ROOT for the migration tests), so run it where those exist (CI job or the release box), not on the live host.
set -u
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$here/../.." || exit 2
if [[ $# -gt 0 ]]; then files=("$@"); else files=(tests/it_rt1[0-4]_*.php tests/it_rt1[0-4]_*.sh); fi
# IT-RT14: helpers that only do something when another test calls them (they exit 0 when run alone) are not tests: they must not count as a PASS
helpers=" tests/it_rt13_convert_tz_views.php "
kept=()
for f in "${files[@]}"; do [[ "$helpers" == *" $f "* ]] || kept+=("$f"); done
files=("${kept[@]}")
# IT-RT14: a record of what the gate ran: commit, Redis reachable or not, counts. Always printed; also written to $RT_GATE_SUMMARY (a file path) when that is set, so it can be attached to the release record.
sha="$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
redis=down
if (exec 3<>"/dev/tcp/${RIVETIT_REDIS_HOST:-127.0.0.1}/${RIVETIT_REDIS_PORT:-1}") 2>/dev/null; then redis=up; fi
out="$(mktemp "${TMPDIR:-/tmp}/rt-gate.XXXXXX")" || exit 2
trap 'rm -f "$out"' EXIT
bash tests/support/run_tests.sh --fail-on-skip "${files[@]}" 2>&1 | tee "$out"
rc=${PIPESTATUS[0]}
counts="$(grep -E '^passed [0-9]+, failed [0-9]+, skipped [0-9]+' "$out" | tail -1)"
summary="launch gate: commit $sha, redis $redis, ${counts:-no result line}, exit $rc"
echo "$summary"
if [[ -n "${RT_GATE_SUMMARY:-}" ]]; then printf '%s\n' "$summary" > "$RT_GATE_SUMMARY" 2>/dev/null || echo "could not write $RT_GATE_SUMMARY" >&2; fi
exit "$rc"
