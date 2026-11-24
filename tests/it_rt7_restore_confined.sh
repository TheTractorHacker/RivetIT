#!/usr/bin/env bash
# IT-RT7 (deploy/lib/common.sh): real MariaDB, PRIVATE servers only (own datadir under /tmp, killed by pid file on exit/INT/TERM, dir removed).
#   - the test import on the private temporary server runs as an account holding the restore account's privileges (not as the server's root), so a
#     privilege error the real import would hit (a trigger that UPDATEs another table, with no UPDATE privilege) is found BEFORE anything is dropped; as root it passed
#   - a privileged restore lists DEFINER accounts that do not exist on the target
#   - the dump's DEFINER list is collected and compared; a confined account's other-DEFINER dump is still refused up front
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v mariadb >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and mariadb on PATH"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user (the private server uses socket authentication for this OS user)"; exit 77; }
W="$(mktemp -d /tmp/rt7conf.XXXXXX)"; fail=0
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
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M --innodb-log-file-size=32M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 || { echo "private server did not start"; exit 2; }
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"
$R <<'SQL'
CREATE DATABASE rt7_scratch_app;
CREATE USER 'rt7noupd'@'localhost' IDENTIFIED BY 'pw';
GRANT SELECT, CREATE, INSERT, DROP, ALTER, INDEX, TRIGGER, LOCK TABLES ON `rt7\_scratch\_app`.* TO 'rt7noupd'@'localhost';
CREATE USER 'rt7full'@'localhost' IDENTIFIED BY 'pw';
GRANT ALL ON `rt7\_scratch\_app`.* TO 'rt7full'@'localhost';
FLUSH PRIVILEGES;
SQL
cnf(){ printf '[client]\nsocket=%s\nuser=%s\npassword=pw\n' "$SOCK" "$1" > "$W/$1.cnf"; }
cnf rt7noupd; cnf rt7full
printf '[client]\nsocket=%s\nuser=root\n' "$SOCK" > "$W/root.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$W" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W"
mysql_require_sandbox
DB=rt7_scratch_app
unset RESTORE_SKIP_TEST_IMPORT RIVETIT_RESTORE_SKIP_TEST_IMPORT

# a dump the filter's privilege model passes (the account has CREATE, INSERT, TRIGGER ...) but whose trigger UPDATEs another table when the INSERT fires it:
# the definer (the restoring account) has no UPDATE, so the real import dies at the INSERT, after the drop. As the server's root the test import passed.
cat > "$W/view.sql" <<'SQL'
DROP TABLE IF EXISTS `t1`;
DROP TABLE IF EXISTS `t2`;
CREATE TABLE `t1` (`id` int primary key, `a` int);
CREATE TABLE `t2` (`n` int);
INSERT INTO `t2` VALUES (0);
DELIMITER $$
CREATE TRIGGER `tr1` AFTER INSERT ON `t1` FOR EACH ROW BEGIN UPDATE `t2` SET `n` = `n` + 1; END$$
DELIMITER ;
INSERT INTO `t1` VALUES (1, 1);
SQL
out="$( ( sql_dump_preflight "$W/rt7noupd.cnf" "$W/view.sql" $DB ) 2>&1 )"; rc=$?
if [[ $rc -ne 0 && "$out" == *"Test import"*"failed"* && "$out" == *"denied"* && "$out" == *"nothing in"*"was changed"* ]]; then
  ok "the test import runs as the confined account: a trigger that needs UPDATE is found before anything is dropped ($(echo "$out" | grep -o 'ERROR [0-9]*[^.]*' | head -1 | cut -c1-90))"
else bad "confined test import: rc=$rc $(echo "$out" | tail -3)"; fi
echo "$out" | grep -q "runs as an account with the restore account's privileges" && ok "... and says so" || bad "no 'runs as an account' info line"
# control: as the server's root the same import passes (the R6 behaviour)
out="$( ( RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 sql_dump_preflight "$W/root.cnf" "$W/view.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "control: the same dump passes the test import as the server's root (what hid the problem before)" || bad "control failed: rc=$rc $(echo "$out" | tail -2)"
# the full account passes
out="$( ( sql_dump_preflight "$W/rt7full.cnf" "$W/view.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && echo "$out" | grep -q "Test import on the isolated scratch instance passed" && ok "an account with the privileges passes the confined test import" || bad "full account: rc=$rc $(echo "$out" | tail -3)"
# a trigger whose DEFINER is the restoring account itself fires on the temporary server too (the definer account is created there, locked)
cat > "$W/own.sql" <<'SQL'
DROP TABLE IF EXISTS `o1`;
CREATE TABLE `o1` (`id` int primary key, `a` int);
DELIMITER $$
CREATE DEFINER=`rt7full`@`localhost` TRIGGER `otr` BEFORE INSERT ON `o1` FOR EACH ROW BEGIN SET NEW.a = NEW.a + 1; END$$
DELIMITER ;
INSERT INTO `o1` VALUES (1, 1);
SQL
out="$( ( sql_dump_preflight "$W/rt7full.cnf" "$W/own.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 && "$out" == *"Test import on the isolated scratch instance passed"* ]] && ok "a trigger with the restoring account as DEFINER passes the confined test import" || bad "own definer: rc=$rc $(echo "$out" | tail -3)"
# the helper leaves nothing behind: no rcheck account in the live (private target) server, and the temp server is gone
[[ "$($R -N -e "SELECT COUNT(*) FROM mysql.user WHERE user LIKE 'rcheck%'")" == 0 ]] && ok "no rcheck account was created on the target server" || bad "rcheck account on the target"
ls "$W"/rivetit-restore-test.* "$W"/rivetit-restore-ctl.* >/dev/null 2>&1 && bad "temporary server folders were left behind" || ok "the temporary server and its folders are removed"

# --- privilege per statement (the whole dump, not only triggers/views/routines) is refused up front -------------------------------------------------------
printf 'DROP TABLE IF EXISTS `t1`;\nCREATE TABLE `t1` (`id` int);\nINSERT INTO `t1` VALUES (1);\nSET SQL_LOG_BIN=0;\n' > "$W/logbin.sql"
out="$( ( sql_dump_preflight "$W/rt7full.cnf" "$W/logbin.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *SQL_LOG_BIN* ]] && ok "SET SQL_LOG_BIN is refused for the confined account (needs SUPER / BINLOG ADMIN)" || bad "logbin: rc=$rc $(echo "$out" | tail -2)"

# --- DEFINER accounts of a privileged restore are compared with the target's -----------------------------------------------------------------------------
cat > "$W/ghost.sql" <<'SQL'
CREATE TABLE `g1` (`id` int);
CREATE DEFINER=`ghost`@`localhost` VIEW `gv` AS select `g1`.`id` AS `id` from `g1`;
SQL
export RESTORE_SKIP_TEST_IMPORT=1
out="$( ( RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 sql_dump_preflight "$W/root.cnf" "$W/ghost.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 && "$out" == *"DEFINER account(s) that do not exist"*"ghost@localhost"* ]] && ok "a privileged restore warns about a DEFINER account that does not exist on the target" || bad "ghost: rc=$rc $(echo "$out" | tail -3)"
$R -e "CREATE USER 'ghost'@'localhost'"
out="$( ( RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 sql_dump_preflight "$W/root.cnf" "$W/ghost.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 && "$out" != *"do not exist"* ]] && ok "... and says nothing once the account exists" || bad "ghost exists: rc=$rc $(echo "$out" | tail -3)"
out="$( ( sql_dump_preflight "$W/rt7full.cnf" "$W/ghost.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"DEFINER ghost@localhost"* ]] && ok "a confined account still refuses another DEFINER up front" || bad "confined ghost: rc=$rc $(echo "$out" | tail -2)"
echo
[[ $fail -eq 0 ]] && echo "ALL PASS" || echo "FAILURES"
exit $fail
