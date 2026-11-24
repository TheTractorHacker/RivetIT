#!/usr/bin/env bash
# IT-RT8 (deploy/lib/common.sh): real MariaDB, PRIVATE server only (own datadir under /tmp, killed by pid file on exit/INT/TERM, dir removed).
#   - rivetit_restore_import runs under `timeout --foreground`: a SIGINT / SIGHUP sent to the script's process group reaches the client (it used to be orphaned)
#   - a timed-out import also has its server thread killed
#   - the restore account's confinement check sees the grants made TO PUBLIC
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v mariadb >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and mariadb on PATH"; exit 0; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user (the private server uses socket authentication for this OS user)"; exit 0; }
command -v setsid >/dev/null || { echo "SKIP: needs setsid"; exit 0; }
W="$(mktemp -d /tmp/rt8srv.XXXXXX)"; fail=0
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
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-bin="$W/data/binlog" --log-bin-trust-function-creators=1 --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M --innodb-log-file-size=32M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 || { echo "private server did not start"; exit 2; }
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"
$R <<'SQL'
CREATE DATABASE rt8_scratch_app;
CREATE USER 'rt8app'@'localhost' IDENTIFIED BY 'pw';
GRANT ALL ON `rt8\_scratch\_app`.* TO 'rt8app'@'localhost';
FLUSH PRIVILEGES;
SQL
printf '[client]\nsocket=%s\nuser=rt8app\npassword=pw\n' "$SOCK" > "$W/app.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$W" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W"
mysql_require_sandbox
DB=rt8_scratch_app
nproc_mysql(){ pgrep -u "$(id -u)" -f -- "(mariadb|mysql) .*--defaults-extra-file=$W/app.cnf" | wc -l; }
cat > "$W/slow.sql" <<'SQL'
CREATE TABLE IF NOT EXISTS `m1` (`a` int);
INSERT INTO `m1` VALUES (1);
DO SLEEP(20);
CREATE TABLE IF NOT EXISTS `m2` (`a` int);
SQL

# --- Ctrl-C / hang-up reach the client -------------------------------------------------------------------------------------------------------------------
for sig in INT HUP; do
  $R -e "DROP TABLE IF EXISTS $DB.m1, $DB.m2" >/dev/null 2>&1
  # job control on: the background job gets its own process group (LP = its group id) and, unlike a plain `&` in a script, does NOT start with SIGINT ignored
  # (an ignored signal cannot be trapped, which made the INT leg flaky). The signal is sent only once the client is really running, not after a fixed sleep.
  set -m
  bash -c '. "$1/deploy/lib/common.sh"; set +e; mysql_require_sandbox; rivetit_restore_import "$2/app.cnf" "$3" "$2/slow.sql"; echo "RC=$?" > "$2/rc.$4"' _ "$ROOT" "$W" "$DB" "$sig" >/dev/null 2>&1 &
  LP=$!
  set +m
  for _ in $(seq 1 120); do [[ "$(nproc_mysql)" -ge 1 ]] && break; sleep 0.25; done
  sleep 1
  t0=$(date +%s)
  kill -"$sig" -- "-$LP" 2>/dev/null
  for _ in $(seq 1 40); do kill -0 "$LP" 2>/dev/null || break; sleep 0.25; done
  dt=$(( $(date +%s) - t0 ))
  if ! kill -0 "$LP" 2>/dev/null && [[ $dt -lt 8 ]]; then ok "SIG$sig to the process group ends the import in ${dt}s (rc $(cat "$W/rc.$sig" 2>/dev/null | head -1))"; else bad "SIG$sig did not end the import ($dt s)"; kill -9 -- "-$LP" 2>/dev/null; fi
  sleep 1
  [[ "$(nproc_mysql)" == 0 ]] && ok "no client left running after SIG$sig" || bad "orphaned client after SIG$sig"
  m2="$($R -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='m2'")"
  [[ "$m2" == 0 ]] && ok "the statements after the interrupt did not run" || bad "import ran on to the end after SIG$sig"
done

# --- a timed-out import leaves no server thread -----------------------------------------------------------------------------------------------------------
# 2 s overall limit; the thread is killed only when it has run 30 s, so shorten the threshold for the test through a wrapper on the helper's query
sed 's/TIME >= 30/TIME >= 1/' "$ROOT/deploy/lib/common.sh" > "$W/common_fast.sh"
out="$( ( . "$W/common_fast.sh"; set +e; mysql_require_sandbox; RIVETIT_RESTORE_IMPORT_TIMEOUT=2 rivetit_restore_import "$W/app.cnf" "$DB" "$W/slow.sql"; echo "RC=$?" ) 2>&1 )"
echo "$out" | grep -q 'RC=124' && ok "the import is stopped by the time limit (rc 124)" || bad "no timeout rc: $(echo "$out" | tail -2)"
sleep 1
n="$($R -N -B -e "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='rt8app' AND INFO LIKE '%SLEEP%'")"
[[ "$n" == 0 ]] && ok "the server thread that ran SLEEP is killed too" || bad "$n server thread(s) still running after the timeout"

# --- PUBLIC grants ---------------------------------------------------------------------------------------------------------------------------------------
sup="$($R -N -B -e 'SELECT VERSION()' | head -1)"
$R -N -B -e "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA" > "$W/allschemas.txt"
$R -N -B -e "SHOW DATABASES" > /dev/null
mysql --defaults-extra-file="$W/app.cnf" -N -B -e 'SHOW DATABASES' > "$W/schemas.txt"
why="$(_restore_account_reason "$W/app.cnf" "$DB" "$W/schemas.txt" 2>&1)"; rc=$?
[[ $rc -eq 0 ]] && ok "control: the account is confined before any PUBLIC grant" || bad "control refused: $why"
if $R -e 'GRANT FILE ON *.* TO PUBLIC' 2>/dev/null; then
  mysql --defaults-extra-file="$W/app.cnf" -N -B -e 'SHOW DATABASES' > "$W/schemas.txt"
  why="$(_restore_account_reason "$W/app.cnf" "$DB" "$W/schemas.txt" 2>&1)"; rc=$?
  [[ $rc -ne 0 && "$why" == *"server-wide"* ]] && ok "FILE granted TO PUBLIC makes the account unconfined ($(echo "$why" | cut -c1-80))" || bad "PUBLIC grant not seen: rc=$rc $why"
  $R -e 'REVOKE FILE ON *.* FROM PUBLIC'
else
  echo "SKIP: this server ($sup) has no PUBLIC role (needs MariaDB >= 10.11)"
fi
# --- the test import is as faithful as the real one for routine privileges and locked definers ------------------------------------------------------------
$R <<'SQL'
CREATE USER 'rt8noexec'@'localhost' IDENTIFIED BY 'pw';
GRANT SELECT, CREATE, INSERT, DROP, ALTER, INDEX, TRIGGER, CREATE VIEW, SHOW VIEW, CREATE ROUTINE, ALTER ROUTINE, LOCK TABLES ON `rt8\_scratch\_app`.* TO 'rt8noexec'@'localhost';
FLUSH PRIVILEGES;
SQL
printf '[client]\nsocket=%s\nuser=rt8noexec\npassword=pw\n' "$SOCK" > "$W/noexec.cnf"
cat > "$W/fn.sql" <<'SQL'
DROP TABLE IF EXISTS `ft`;
DROP VIEW IF EXISTS `fv`;
DROP FUNCTION IF EXISTS `f_double`;
CREATE TABLE `ft` (`a` int);
DELIMITER $$
CREATE DEFINER=`rt8noexec`@`localhost` FUNCTION `f_double`(x int) RETURNS int DETERMINISTIC RETURN x * 2$$
DELIMITER ;
CREATE DEFINER=`rt8noexec`@`localhost` VIEW `fv` AS select `f_double`(`ft`.`a`) AS `b` from `ft`;
SQL
unset RESTORE_SKIP_TEST_IMPORT RIVETIT_RESTORE_SKIP_TEST_IMPORT
out="$( ( sql_dump_preflight "$W/noexec.cnf" "$W/fn.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 && "$out" == *"Test import on the isolated scratch instance passed"* ]] && ok "a view that calls the dump's own routine passes the confined test import (definer gets EXECUTE like the real creator)" || bad "fn.sql: rc=$rc $(echo "$out" | tail -3)"
out="$( ( rivetit_restore_import "$W/noexec.cnf" "$DB" "$W/fn.sql" ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "control: the real import of the same dump works for that account" || bad "real import: rc=$rc $(echo "$out" | tail -2)"

# --- the test import has the target's max_allowed_packet ---------------------------------------------------------------------------------------------------
pk="$($R -N -B -e 'SELECT @@global.max_allowed_packet')"
{ printf 'DROP TABLE IF EXISTS `big`;\nCREATE TABLE `big` (`a` longtext);\nINSERT INTO `big` VALUES ('"'"; head -c $(( pk + 3000000 )) /dev/zero | tr '\0' 'a'; printf "');\n"; } > "$W/big.sql"
out="$( ( sql_dump_preflight "$W/app.cnf" "$W/big.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"Test import"*"failed"*"nothing in"*"was changed"* ]] && ok "a statement bigger than the target's max_allowed_packet ($pk) is refused by the preflight, before any drop" || bad "big row: rc=$rc $(echo "$out" | tail -2 | cut -c1-200)"
rm -f "$W/big.sql"

# --- binary log on + trust_function_creators=0: a trigger / function is refused up front for the confined account ---------------------------------------------
cat > "$W/trg.sql" <<'SQL'
DROP TABLE IF EXISTS `bt`;
CREATE TABLE `bt` (`a` int);
DELIMITER $$
CREATE DEFINER=`rt8app`@`localhost` TRIGGER `btr` BEFORE INSERT ON `bt` FOR EACH ROW BEGIN SET NEW.a = NEW.a + 1; END$$
DELIMITER ;
INSERT INTO `bt` VALUES (1);
SQL
out="$( ( sql_dump_preflight "$W/app.cnf" "$W/trg.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "control: with trust_function_creators=1 the trigger dump passes the preflight (rc 0)" || bad "control trigger: rc=$rc $(echo "$out" | tail -2 | cut -c1-200)"
$R -e 'SET GLOBAL log_bin_trust_function_creators=0'
out="$( ( sql_dump_preflight "$W/app.cnf" "$W/trg.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"binary log on"*"nothing was changed"* ]] && ok "log_bin=1 + trust=0: the trigger dump is refused by the preflight, before any drop" || bad "binlog trigger: rc=$rc $(echo "$out" | tail -2 | cut -c1-200)"
out="$( ( mariadb --defaults-extra-file="$W/app.cnf" "$DB" < "$W/trg.sql" ) 2>&1 )"
echo "$out" | grep -q "ERROR 1419" && ok "(and the real import really does die with ERROR 1419 there)" || bad "expected ERROR 1419 from the real import: $out"
$R -e 'SET GLOBAL log_bin_trust_function_creators=1'

# --- temporary-server initialisation: no second install for an unrelated failure, and the real error is shown ---------------------------------------------
mkdir -p "$W/fakebin"
cat > "$W/fakebin/mariadb-install-db" <<EOF2
#!/bin/sh
echo run >> "$W/fake.calls"
echo "2026-11-24 [ERROR] mariadbd: Can't lock aria control file '/x/aria_log_control' for exclusive use, error: 11" >&2
echo "InnoDB: Unable to lock ./ibdata1 error: 13" >&2
echo "Please check all of the above before submitting a bug report at https://mariadb.org/jira" >&2
exit 1
EOF2
chmod +x "$W/fakebin/mariadb-install-db"; : > "$W/fake.calls"
err="$( ( PATH="$W/fakebin:$PATH"; _preflight_start_temp_instance "$W/trg.sql" "$W/app.cnf" >/dev/null 2>&1; echo "$_PREFLIGHT_TEMP_ERR" ) 2>&1 )"
calls="$(wc -l < "$W/fake.calls")"
[[ "$calls" == 1 ]] && ok "an unrelated install failure is not retried with the password fallback (1 install attempt)" || bad "install attempts: $calls"
[[ "$err" == *"Can't lock aria control file"* && "$err" != *"submitting a bug report"* ]] && ok "the message carries the real [ERROR] lines, not the closing help text" || bad "temp error: $err"
# an unknown-option failure still falls back (the old server case)
cat > "$W/fakebin/mariadb-install-db" <<EOF2
#!/bin/sh
echo run >> "$W/fake.calls"
case "\$*" in *auth-root-socket-user*|*force-the-fallback*) echo "mariadb-install-db: unknown option '--auth-root-socket-user'" >&2; exit 1;; esac
echo "[ERROR] second attempt reached" >&2; exit 1
EOF2
: > "$W/fake.calls"
err="$( ( PATH="$W/fakebin:$PATH"; _preflight_start_temp_instance "$W/trg.sql" "$W/app.cnf" >/dev/null 2>&1; echo "$_PREFLIGHT_TEMP_ERR" ) 2>&1 )"
[[ "$(wc -l < "$W/fake.calls")" == 2 && "$err" == *"second attempt reached"* ]] && ok "an unknown-option failure still falls back to the normal-auth install" || bad "fallback: calls=$(wc -l < "$W/fake.calls") err=$err"

[[ $fail -eq 0 ]] && echo "ALL PASS" || echo "SOME FAILED"
exit $fail
