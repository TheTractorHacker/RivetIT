#!/usr/bin/env bash
# IT-RT13: the launch gate. Runs the red-team regression tests (it_rt10_* .. it_rt13_*, or the test files given as arguments) through run_tests.sh --fail-on-skip: a skipped test
# is a test that did not run, so it fails the gate. Needs the scratch environment the tests need (DSC_SOCK / DSC_DB of a PRIVATE MariaDB with db.sql loaded, a scratch config.php;
# RIVETIT_REDIS_PORT of a private redis or an unreachable port; RIVETIT_TEST_MYSQL_ROOT for the migration tests), so run it where those exist (CI job or the release box), not on the live host.
set -u
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$here/../.." || exit 2
if [[ $# -gt 0 ]]; then files=("$@"); else files=(tests/it_rt1[0-3]_*.php tests/it_rt1[0-3]_*.sh); fi
exec bash tests/support/run_tests.sh --fail-on-skip "${files[@]}"
