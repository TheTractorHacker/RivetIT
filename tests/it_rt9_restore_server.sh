#!/usr/bin/env bash
# IT-RT9: real MariaDB, PRIVATE server only (own datadir under /tmp, killed by pid file on exit/INT/TERM, dir removed).
#   - the real import is killed on the SERVER by its named lock (TIME-independent), after a timeout, a TERM and a HUP; a loop of short statements too
#   - the test import's throwaway schema has the TARGET's name and default collation (a body cannot tell where it runs)
#   - the setup wizard: SHOW GRANTS FOR PUBLIC under mysqli exception mode, the binary-log gate, and the importer that splits with the checker's own scan
#     (BEFORE: the "-- x;" PoC of the old importer reset max_statement_time and ran what the checker never saw)
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v mariadb >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and mariadb on PATH"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user (the private server uses socket authentication for this OS user)"; exit 77; }
W="$(mktemp -d /tmp/rt9srv.XXXXXX)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){
  local p; p="$(cat "$W/run/s.pid" 2>/dev/null)"
  [[ -n "$p" ]] && kill "$p" 2>/dev/null && { for _ in $(seq 1 60); do kill -0 "$p" 2>/dev/null || break; sleep 0.25; done; kill -9 "$p" 2>/dev/null; }
  [[ -n "${SPID:-}" ]] && { kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; }
  local pp; for pp in /proc/[0-9]*; do [[ -r "$pp/cmdline" ]] || continue; if tr '\0' ' ' < "$pp/cmdline" 2>/dev/null | grep -q -- "^mariadbd .*--datadir=$W/"; then kill "${pp#/proc/}" 2>/dev/null; sleep 1; kill -9 "${pp#/proc/}" 2>/dev/null; fi; done
  rm -rf "$W"
}
trap cleanup EXIT
trap 'exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp"; chmod 700 "$W"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; tail -3 "$W/install.log"; exit 2; }
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-bin="$W/data/binlog" --log-bin-trust-function-creators=0 --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M --innodb-log-file-size=32M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 || { echo "private server did not start"; exit 2; }
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"; DB=rt9_scratch_app
$R <<SQL
CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'rt9app'@'localhost' IDENTIFIED BY 'pw';
GRANT ALL ON \`rt9\\_scratch\\_app\`.* TO 'rt9app'@'localhost';
FLUSH PRIVILEGES;
SQL
printf '[client]\nsocket=%s\nuser=rt9app\npassword=pw\n' "$SOCK" > "$W/app.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$W" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W"
mysql_require_sandbox
nthreads(){ $R -N -B -e "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='rt9app' AND COMMAND='Query'"; }
nclient(){ pgrep -u "$(id -u)" -f -- "(mariadb|mysql) .*--defaults(-extra)?-file=$W/app.cnf" | wc -l; }

# ---- the import's server thread is killed by its lock, whatever its TIME ------------------------------------------------------------------------------------
cat > "$W/loop.sql" <<'SQL'
CREATE TABLE IF NOT EXISTS `m1` (`a` int);
DELIMITER $$
DROP PROCEDURE IF EXISTS `spin`$$
CREATE PROCEDURE `spin`() BEGIN DECLARE i INT DEFAULT 0; WHILE i < 100000 DO DO SLEEP(0.05); SET i = i + 1; END WHILE; END$$
DELIMITER ;
CALL `spin`();
CREATE TABLE IF NOT EXISTS `m2` (`a` int);
SQL
out="$( ( . "$ROOT/deploy/lib/common.sh"; set +e; mysql_require_sandbox; RIVETIT_RESTORE_IMPORT_TIMEOUT=3 rivetit_restore_import "$W/app.cnf" "$DB" "$W/loop.sql"; echo "RC=$?" ) 2>&1 )"
echo "$out" | grep -q 'RC=124' && ok "a looping routine: the import is stopped by the time limit (rc 124)" || bad "no timeout: $(echo "$out" | tail -2)"
sleep 1
[[ "$(nthreads)" == 0 ]] && ok "the server thread of the loop is killed (it ran only a few seconds, far under any TIME threshold)" || bad "$(nthreads) thread(s) still running after the timeout"
$R -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='m2'" | grep -q '^0$' && ok "nothing after the loop ran" || bad "the import ran on"
$R -e "DROP PROCEDURE IF EXISTS $DB.spin"
# BEFORE (round-8 helper): only threads that had run >= 30 s were killed, so this loop's thread would have been left running; shown by the old filter itself
n_old="$($R -N -B -e "SELECT 1 WHERE 5 >= 30")"; [[ -z "$n_old" ]] && ok "(before: a TIME >= 30 filter does not match a thread that ran 3-5 s)"

for sig in TERM HUP; do
  $R -e "DROP PROCEDURE IF EXISTS $DB.spin; DROP TABLE IF EXISTS $DB.m1, $DB.m2" >/dev/null 2>&1
  bash -c '. "$1/deploy/lib/common.sh"; set +e; mysql_require_sandbox; rivetit_restore_import "$2/app.cnf" "$3" "$2/loop.sql"; echo "RC=$?" > "$2/rc.$4"' _ "$ROOT" "$W" "$DB" "$sig" >/dev/null 2>&1 &
  LP=$!
  for _ in $(seq 1 120); do [[ "$(nthreads)" -ge 1 ]] && break; sleep 0.25; done
  sleep 1
  kill -"$sig" "$LP" 2>/dev/null          # to the script ONLY (not its group): the trap has to stop the client and kill the server thread itself
  for _ in $(seq 1 60); do kill -0 "$LP" 2>/dev/null || break; sleep 0.25; done
  kill -0 "$LP" 2>/dev/null && { bad "SIG$sig did not end the restore script"; kill -9 "$LP" 2>/dev/null; } || ok "SIG$sig to the script ends it"
  sleep 1
  [[ "$(nclient)" == 0 ]] && ok "no client left running after SIG$sig" || bad "orphaned client after SIG$sig"
  [[ "$(nthreads)" == 0 ]] && ok "no server thread left running after SIG$sig (the restore account has no query running)" || bad "$(nthreads) server thread(s) running after SIG$sig"
  $R -e "DROP PROCEDURE IF EXISTS $DB.spin" >/dev/null 2>&1
done
# the skip-test-import path: no preflight ran, so no trap was installed by it; the import installs its own
$R -e "DROP PROCEDURE IF EXISTS $DB.spin" >/dev/null 2>&1
bash -c '. "$1/deploy/lib/common.sh"; set +e; mysql_require_sandbox; RESTORE_SKIP_TEST_IMPORT=1 rivetit_restore_import "$2/app.cnf" "$3" "$2/loop.sql"' _ "$ROOT" "$W" "$DB" >/dev/null 2>&1 &
LP=$!; for _ in $(seq 1 120); do [[ "$(nthreads)" -ge 1 ]] && break; sleep 0.25; done; sleep 1
kill -TERM "$LP" 2>/dev/null; for _ in $(seq 1 60); do kill -0 "$LP" 2>/dev/null || break; sleep 0.25; done; sleep 1
[[ "$(nthreads)" == 0 && "$(nclient)" == 0 ]] && ok "the skip-test-import path stops cleanly on TERM too" || bad "skip path: threads=$(nthreads) clients=$(nclient)"
$R -e "DROP PROCEDURE IF EXISTS $DB.spin" >/dev/null 2>&1

# ---- the throwaway schema has the target's name and collation ---------------------------------------------------------------------------------------------
unset RESTORE_SKIP_TEST_IMPORT RIVETIT_RESTORE_SKIP_TEST_IMPORT
eval "$(declare -f _preflight_drop_scratch | sed '1s/.*/_orig_drop_scratch()/')"
_preflight_drop_scratch() {
    if [[ -n "${_PREFLIGHT_SCRATCH_DB}" && -n "${_PREFLIGHT_TEMP_PID}" ]]; then
        printf '%s %s\n' "${_PREFLIGHT_SCRATCH_DB}" "$(mysql --defaults-file="${_PREFLIGHT_TEMP_DEFAULTS}" -N -B -e "SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${_PREFLIGHT_SCRATCH_DB}'" 2>/dev/null)" >> "$W/scratch.names"
    fi
    _orig_drop_scratch "$@"
}
printf 'DROP TABLE IF EXISTS `ft`;\nCREATE TABLE `ft` (`a` int);\nINSERT INTO `ft` VALUES (1);\n' > "$W/ok.sql"
: > "$W/scratch.names"
out="$( ( sql_dump_preflight "$W/app.cnf" "$W/ok.sql" "$DB" ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "control: the confined preflight passes" || bad "preflight rc=$rc $(echo "$out" | tail -2)"
head -n1 "$W/scratch.names" | grep -q "^$DB utf8mb4_general_ci$" && ok "the test import ran in a schema named '$DB' with the target's collation (utf8mb4_general_ci; the server default is $($R -N -B -e 'SELECT @@collation_server'))" || bad "scratch schema: $(cat "$W/scratch.names")"
[[ -z "$($R -N -B -e "SHOW DATABASES LIKE 'rcheck%'")" ]] && ok "nothing named rcheck_* is left on the target server" || bad "rcheck leftover"
# the refusals that make the remaining tells unreachable
cat > "$W/diag.sql" <<'SQL'
CREATE TABLE `t1` (`a` int);
DELIMITER $$
CREATE DEFINER=`rt9app`@`localhost` TRIGGER `tg` BEFORE INSERT ON `t1` FOR EACH ROW BEGIN DECLARE m TEXT; DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN GET DIAGNOSTICS CONDITION 1 m = MESSAGE_TEXT; END; INSERT INTO `nonexistent`.`x` VALUES (1); IF m NOT LIKE '%rcheck%' THEN SIGNAL SQLSTATE '45000'; END IF; END$$
DELIMITER ;
SQL
out="$( ( sql_dump_preflight "$W/app.cnf" "$W/diag.sql" "$DB" ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"GET DIAGNOSTICS"* && "$out" == *"Nothing in"*"was changed"* ]] && ok "the GET DIAGNOSTICS trigger (the round-8 PoC) is refused before anything is dropped" || bad "diag.sql: rc=$rc $(echo "$out" | tail -2 | cut -c1-200)"

# ---- the setup wizard on a real server -----------------------------------------------------------------------------------------------------------------------
cat > "$W/wiz.php" <<'PHP'
<?php
// argv: socket, db, sql file, mode (check|import|trigger), setup_functions.php
require_once $argv[5];
$m = new mysqli('localhost', 'rt9app', 'pw', $argv[2], 0, $argv[1]);   // default reporting: mysqli THROWS
$mode = $argv[4];
try {
    $ctx = setupCheckRestoreSql($m, $argv[3]);
    echo "CHECK-OK binlog=" . ($ctx['binlog'] ? '1' : '0') . "\n";
    if ($mode === 'import') {
        try { importSqlFile($m, $argv[3], $ctx); echo "IMPORTED\n"; } catch (Throwable $e) { echo "IMPORT-ERR " . substr($e->getMessage(), 0, 80) . "\n"; }
        $r = $m->query('SELECT @@max_statement_time')->fetch_row(); echo "max_statement_time=" . $r[0] . "\n";
        $r = $m->query('SELECT @@session.sql_mode')->fetch_row(); echo "sql_mode=" . $r[0] . "\n";
    }
} catch (Throwable $e) { echo "REFUSED " . get_class($e) . ': ' . substr($e->getMessage(), 0, 120) . "\n"; }
PHP
printf 'DROP TABLE IF EXISTS `w1`;\nCREATE TABLE `w1` (`a` int);\nINSERT INTO `w1` VALUES (1);\n' > "$W/w_ok.sql"
out="$(php "$W/wiz.php" "$SOCK" "$DB" "$W/w_ok.sql" import "$ROOT/setup/setup_functions.php" 2>&1)"
echo "$out" | grep -q "CHECK-OK" && echo "$out" | grep -q "IMPORTED" && ok "wizard: check + import of a plain dump on a real server (mysqli exception mode, PUBLIC statement works or throws: both fine)" || bad "wizard plain: $out"
echo "$out" | grep -q "binlog=1" && ok "wizard: the binary-log state of the server is read (log_bin=1, trust=0)" || bad "binlog not seen: $out"
printf 'DROP TABLE IF EXISTS `w1`;\nCREATE TABLE `w1` (`a` int);\nDELIMITER $$\nCREATE TRIGGER `w1t` BEFORE INSERT ON `w1` FOR EACH ROW BEGIN SET NEW.a = 1; END$$\nDELIMITER ;\n' > "$W/w_trg.sql"
out="$(php "$W/wiz.php" "$SOCK" "$DB" "$W/w_trg.sql" check "$ROOT/setup/setup_functions.php" 2>&1)"
echo "$out" | grep -q "REFUSED.*binary log" && ok "wizard: a trigger dump on log_bin=1 + trust=0 is refused before the drop (the CLI gate)" || bad "wizard binlog: $out"
# the PoC: a '-- x;' line pair
printf 'DROP TABLE IF EXISTS `zz1` -- x;\nSET max_statement_time=0;\nCREATE TABLE `zz2` (`a` int);\n' > "$W/poc.sql"
out="$(php "$W/wiz.php" "$SOCK" "$DB" "$W/poc.sql" import "$ROOT/setup/setup_functions.php" 2>&1)"
{ { echo "$out" | grep -q "IMPORT-ERR" && echo "$out" | grep -q "max_statement_time=900"; } || echo "$out" | grep -q "REFUSED.*DROP <kind> \[IF EXISTS\] name is only accepted as exactly that statement"; } && ok "AFTER: the PoC is ONE statement (refused by the checker or rejected by the server); the pinned max_statement_time (900) is untouched (when the server ran it); a checker refusal runs nothing" || bad "PoC after: $out"
# BEFORE: the previous importer (git show of the base commit), same file, same connection pins
if git -C "$ROOT" show 0e13a1fbe:setup/setup_functions.php > "$W/old_sf.php" 2>/dev/null; then
  cat > "$W/old.php" <<'PHP'
<?php
require_once $argv[3];
$m = new mysqli('localhost', 'rt9app', 'pw', $argv[2], 0, $argv[1]);
$m->query('SET SESSION max_statement_time = 900');
try { importSqlFile($m, $argv[4]); } catch (Throwable $e) { echo "ERR " . substr($e->getMessage(), 0, 60) . "\n"; }
$r = $m->query('SELECT @@max_statement_time')->fetch_row(); echo "max_statement_time=" . $r[0] . "\n";
PHP
  $R -e "DROP TABLE IF EXISTS $DB.zz1, $DB.zz2" >/dev/null 2>&1
  out="$(php "$W/old.php" "$SOCK" "$DB" "$W/old_sf.php" "$W/poc.sql" 2>&1)"
  echo "$out" | grep -q "max_statement_time=0" && ok "BEFORE (0e13a1fbe): the old importer ran the hidden SET and the pinned limit became 0 ($(echo "$out" | tr '\n' ' '))" || echo "note: old importer result: $(echo "$out" | tr '\n' ' ')"
else echo "SKIP  base commit 0e13a1fbe is not in this clone; BEFORE leg skipped"; fi

# ---- RestoreDrill: a timed-out import's server thread is killed ---------------------------------------------------------------------------------------------------
$R -e "CREATE USER 'rt9drill'@'localhost' IDENTIFIED BY 'dpw'; GRANT ALL ON \`drill\\_%\`.* TO 'rt9drill'@'localhost'; GRANT SET USER ON *.* TO 'rt9drill'@'localhost'" >/dev/null 2>&1
$R -e "SET GLOBAL log_bin_trust_function_creators=1; DROP DATABASE IF EXISTS drill_20990101; CREATE DATABASE drill_20990101"
cat > "$W/drill.php" <<'PHP'
<?php
require_once $argv[2] . '/src/Recovery/RestoreDrill.php';
$work = $argv[3]; $sock = $argv[1];
$live = new mysqli('localhost', 'rt9app', 'pw', null, 0, $sock);
$d = new mysqli('localhost', 'rt9drill', 'dpw', null, 0, $sock); $d->select_db('drill_20990101');
$drill = new ITFlow\Recovery\RestoreDrill($live, $argv[2], ['host' => 'localhost', 'user' => 'rt9drill', 'pass' => 'dpw', 'socket' => $sock, 'mysql_bin' => '/usr/bin/mariadb', 'import_timeout' => 3]);
$ref = new ReflectionClass($drill);
foreach (['d' => $d, 'scratch' => 'drill_20990101', 'work' => $work] as $k => $v) { $p = $ref->getProperty($k); $p->setAccessible(true); $p->setValue($drill, $v); }
file_put_contents("$work/db.sql", "CREATE TABLE `t` (`a` int);\nDELIMITER \$\$\nCREATE TRIGGER `tl` BEFORE INSERT ON `t` FOR EACH ROW BEGIN DECLARE i BIGINT DEFAULT 0; WHILE i < 900000000000 DO SET i = i + 1; END WHILE; END\$\$\nDELIMITER ;\nINSERT INTO `t` VALUES (1);\n");
$m = $ref->getMethod('import'); $m->setAccessible(true);
try { $m->invoke($drill, "$work/db.sql"); echo "NO-ERROR\n"; } catch (Throwable $e) { echo "ERR " . $e->getMessage() . "\n"; }
PHP
mkdir -p "$W/drillwork"
out="$(timeout 60 php "$W/drill.php" "$SOCK" "$ROOT" "$W/drillwork" 2>&1)"
echo "$out" | grep -q "did not finish within the time limit" && ok "RestoreDrill: the looping-trigger import is stopped by its time limit" || bad "drill: $out"
sleep 1
n="$($R -N -B -e "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='rt9drill' AND COMMAND='Query' AND ID <> CONNECTION_ID()")"
[[ "$n" == 0 ]] && ok "RestoreDrill: its server thread is killed with the client (no thread of the drill account is running)" || bad "drill: $n thread(s) still running"
$R -e "DROP DATABASE IF EXISTS drill_20990101" >/dev/null 2>&1

[[ $fail -eq 0 ]] && echo "ALL PASS" || echo "SOME FAILED"
exit $fail
