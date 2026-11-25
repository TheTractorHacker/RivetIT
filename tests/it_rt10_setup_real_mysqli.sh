#!/usr/bin/env bash
# IT-RT10: the setup wizard's account check against a REAL mysqli connection to a PRIVATE MariaDB started with --skip-show-database (SHOW DATABASES fails with
# ERROR 1227). Private datadir under /dev/shm, killed by pid file on exit, dir removed. Exit 77 = skipped (tools missing / run as root).
#   - the check no longer reads a failed SHOW DATABASES as "no schemas" (information_schema.SCHEMATA is the second source; neither = refusal)
#   - a probe that fails for a reason other than "this server has no such feature" is a refusal, not "no role"
#   - the post-restore connection is autocommit again (the dump's SET AUTOCOMMIT=0 used to roll back the 'Backup Restore' log row)
#   - the importer sends one statement per query() (no multi-statement packet)
# BEFORE: RIVETIT_RT10_BASE_ROOT=<a checkout of c417cfc66> runs the same probes against the old setup_functions.php.
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; CODE="${RIVETIT_RT10_BASE_ROOT:-$ROOT}"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v mariadb >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and mariadb on PATH"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user"; exit 77; }
W="$(mktemp -d /dev/shm/rt10srv.XXXXXX)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){
  local p; p="$(cat "$W/run/s.pid" 2>/dev/null)"
  [[ -n "$p" ]] && kill "$p" 2>/dev/null && { for _ in $(seq 1 60); do kill -0 "$p" 2>/dev/null || break; sleep 0.25; done; kill -9 "$p" 2>/dev/null; }
  [[ -n "${SPID:-}" ]] && { kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; }
  rm -rf "$W"
}
trap cleanup EXIT
trap 'exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp"; chmod 700 "$W"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "SKIP: the private server cannot be installed here (see $W/install.log)"; exit 77; }
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --skip-show-database --log-error="$W/run/err.log" --innodb-buffer-pool-size=32M --innodb-log-file-size=16M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 || { echo "SKIP: the private server did not start"; exit 77; }
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"
$R <<SQL
CREATE DATABASE rt10_scratch_app CHARACTER SET utf8mb4;
CREATE DATABASE rt10_scratch_other;
CREATE TABLE rt10_scratch_other.secret (s int);
CREATE USER 'rt10app'@'localhost' IDENTIFIED BY 'pw';
GRANT ALL ON \`rt10\\_scratch\\_app\`.* TO 'rt10app'@'localhost';
FLUSH PRIVILEGES;
SQL
cat > "$W/wiz.php" <<'PHP'
<?php
// argv: socket, sql file, setup_functions.php, scenario
require_once $argv[3];
$m = new mysqli('localhost', 'rt10app', 'pw', 'rt10_scratch_app', 0, $argv[1]);   // default reporting: mysqli THROWS
try {
    $ctx = setupCheckRestoreSql($m, $argv[2]);
    echo "CHECK-OK schemas=" . implode(',', $ctx['schemas']) . "\n";
    if ($argv[4] === 'import') {
        $m->query('SET AUTOCOMMIT = 0');
        importSqlFile($m, $argv[2], $ctx);
        $r = $m->query('SELECT @@autocommit')->fetch_row(); echo "autocommit-after-import=" . $r[0] . "\n";
        $r = $m->query('SELECT COUNT(*) FROM `w1`')->fetch_row(); echo "rows=" . $r[0] . "\n";
    }
} catch (Throwable $e) { echo "REFUSED " . get_class($e) . ': ' . substr($e->getMessage(), 0, 120) . "\n"; }
PHP
printf 'DROP TABLE IF EXISTS `w1`;\nCREATE TABLE `w1` (`a` int);\nSET AUTOCOMMIT = 0;\nINSERT INTO `w1` VALUES (1);\nCOMMIT;\n' > "$W/w_ok.sql"
out="$(php "$W/wiz.php" "$SOCK" "$W/w_ok.sql" "$CODE/setup/setup_functions.php" import 2>&1)"
echo "$out" | sed 's/^/     /'
# SHOW DATABASES fails on this server: the schemas come from information_schema.SCHEMATA (it lists what this account sees)
echo "$out" | grep -q 'CHECK-OK schemas=.*rt10_scratch_app' && ok "failed SHOW DATABASES: the schema list falls back to information_schema.SCHEMATA (not an empty list)" || bad "schema list is empty or the check refused: $out"
echo "$out" | grep -q 'rows=1' && ok "a plain dump imports through one query() per statement" || bad "import: $out"
echo "$out" | grep -q 'autocommit-after-import=1' && ok "the connection is autocommit again after the import" || bad "autocommit stays off after the import: $out"
# the account sees another schema: SHOW DATABASES is blocked, SCHEMATA still shows it -> refused (this is the cross-schema case of the review)
$R -e "GRANT SELECT ON rt10_scratch_other.* TO 'rt10app'@'localhost'"
out="$(php "$W/wiz.php" "$SOCK" "$W/w_ok.sql" "$CODE/setup/setup_functions.php" check 2>&1)"
echo "$out" | grep -q 'REFUSED' && ok "an account with SELECT on another schema is refused although SHOW DATABASES is blocked" || bad "cross-schema account passed: $out"
[[ $fail -eq 0 ]] && echo PASS
exit $fail
