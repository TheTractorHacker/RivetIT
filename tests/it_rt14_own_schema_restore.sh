#!/usr/bin/env bash
# IT-RT14 (lane B): the target's own schema in the dump deny list, end to end on a PRIVATE MariaDB.
#   - the filtered deny list is no longer a predictable "<mktemp>.f" file in /tmp (the checker is given --own-schema instead)
#   - a CREATE VIEW may qualify with the own schema (exact case); trigger / routine bodies may not; a case variant is another schema
#   - the real pipeline (sql_dump_preflight with its test import, drop-all, real import) restores such a dump
#   - rivetit_backup_dump_check says on stderr when the backup account is not confined
# BEFORE: RIVETIT_RT14_BEFORE=1 sources common.sh + sql_dump_filter.php of 02be8df52 (git show) for the check cases (they then FAIL where the fix matters).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
for c in mariadbd mariadb-install-db mariadb php git; do command -v "$c" >/dev/null || { echo "SKIP: needs $c on PATH"; exit 77; }; done
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user"; exit 77; }
W="$(mktemp -d /tmp/rt14o.XXXXXX)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){
  local p; p="$(cat "$W/run/s.pid" 2>/dev/null)"
  [[ -n "$p" ]] && kill "$p" 2>/dev/null && { for _ in $(seq 1 60); do kill -0 "$p" 2>/dev/null || break; sleep 0.25; done; kill -9 "$p" 2>/dev/null; }
  [[ -n "${SPID:-}" ]] && { kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; }
  rm -rf "$W"
}
trap cleanup EXIT
trap 'exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp" "$W/lib"; chmod 700 "$W"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; tail -3 "$W/install.log"; exit 2; }
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M --innodb-log-file-size=32M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 || { echo "private server did not start"; exit 2; }
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"; DB=rt14_scratch_app; OTHER=rt14_other_scratch
$R <<SQL
CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE DATABASE $OTHER CHARACTER SET utf8mb4;
CREATE TABLE $OTHER.secret (a int);
CREATE USER 'rt14app'@'localhost' IDENTIFIED BY 'pw';
GRANT ALL ON \`rt14\\_scratch\\_app\`.* TO 'rt14app'@'localhost';
FLUSH PRIVILEGES;
SQL
printf '[client]\nsocket=%s\nuser=rt14app\npassword=pw\n' "$SOCK" > "$W/app.cnf"
printf '[client]\nsocket=%s\nuser=root\n' "$SOCK" > "$W/root.cnf"
LIB="$ROOT/deploy/lib"
if [[ "${RIVETIT_RT14_BEFORE:-0}" == "1" ]]; then
  git -C "$ROOT" show 02be8df52:deploy/lib/common.sh > "$W/lib/common.sh"; git -C "$ROOT" show 02be8df52:deploy/lib/sql_dump_filter.php > "$W/lib/sql_dump_filter.php"; LIB="$W/lib"; echo "(BEFORE: 02be8df52 common.sh + filter)"
fi
# a php wrapper that records the arguments the checker is started with
printf '#!/bin/sh\nprintf "%%s\\n" "$@" > "%s/php.args"\nexec php "$@"\n' "$W" > "$W/phpw"; chmod 755 "$W/phpw"

DUMPHEAD='/*M!999999\- enable the sandbox mode */
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET NAMES utf8mb4 */;
'
mkdump(){ printf '%s%s\n' "$DUMPHEAD" "$2" > "$W/$1.sql"; }
TBL='CREATE TABLE `t` (`a` int NOT NULL, PRIMARY KEY (`a`)) ENGINE=InnoDB;
INSERT INTO `t` VALUES (1),(2);'
mkdump ownview "$TBL
CREATE VIEW \`v\` AS select \`$DB\`.\`t\`.\`a\` AS \`a\` from \`$DB\`.\`t\`;"
mkdump otherview "$TBL
CREATE VIEW \`v\` AS select \`$OTHER\`.\`secret\`.\`a\` AS \`a\` from \`$OTHER\`.\`secret\`;"
mkdump casevariant "$TBL
CREATE VIEW \`v\` AS select \`${DB^^}\`.\`t\`.\`a\` AS \`a\` from \`${DB^^}\`.\`t\`;"
mkdump ownbody "$TBL
DELIMITER ;;
CREATE TRIGGER \`tr\` BEFORE INSERT ON \`t\` FOR EACH ROW BEGIN DECLARE n INT DEFAULT 0; DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END; SELECT COUNT(*) INTO n FROM \`$DB\`.\`zj\`; IF n >= 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='own-schema name resolves'; END IF; END ;;
DELIMITER ;"

check(){   # check LABEL DUMPNAME DEFAULTS EXPECTED_RC
  local out rc=0
  out="$( ( source "$LIB/common.sh"; set +e; rivetit_backup_dump_check "$3" "$W/$2.sql" "$DB" "$W/phpw" ) 2>"$W/stderr" )" || rc=$?
  [[ $rc -eq $4 ]] && ok "$1 (rc $rc)" || bad "$1: rc=$rc expected $4 (${out:0:160})"
}
check "view naming the own schema passes the backup-time check" ownview "$W/root.cnf" 0
check "view naming ANOTHER schema is refused" otherview "$W/root.cnf" 3
check "view naming a case variant of the own schema is refused" casevariant "$W/root.cnf" 3
check "trigger body naming the own schema is refused" ownbody "$W/root.cnf" 3
# IT-RT14: the backup-time checker is bounded: a php that never returns ends as exit 124 after RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT seconds
printf '#!/bin/sh\nsleep 60\n' > "$W/phpsleep"; chmod 755 "$W/phpsleep"
t0=$SECONDS; rc=0
( source "$LIB/common.sh"; set +e; RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT=2 rivetit_backup_dump_check "$W/root.cnf" "$W/ownview.sql" "$DB" "$W/phpsleep" ) >/dev/null 2>&1 || rc=$?
[[ $rc -eq 124 && $((SECONDS - t0)) -lt 30 ]] && ok "a stuck checker is cut off (rc 124 after $((SECONDS - t0)) s)" || bad "timeout: rc=$rc after $((SECONDS - t0)) s (BEFORE code has no timeout and waits 60 s)"
if grep -q -- '--deny-schemas-file=.*\.f$' "$W/php.args"; then bad "the checker still gets a predictable '<tmp>.f' deny list ($(grep deny-schemas "$W/php.args"))"; else ok "the deny list is the single mktemp file (no '.f' sibling): $(grep deny-schemas "$W/php.args" | sed 's|/tmp/[^ ]*/||' | cut -c1-60)"; fi
if [[ -z "$(find "$W/tmp" /tmp -maxdepth 1 -name 'tmp.*.f' -newer "$W/install.log" 2>/dev/null)" ]]; then ok "no 'tmp.*.f' file was left in /tmp"; else bad "a 'tmp.*.f' file exists"; fi
if grep -q "not confined" "$W/stderr" 2>/dev/null; then ok "the unconfined backup account is reported on stderr"; else bad "no note for the unconfined account ($(head -c 150 "$W/stderr"))"; fi

# the full restore pipeline as the confined account (test import on a throwaway server, drop-all, real import)
if [[ "${RIVETIT_RT14_BEFORE:-0}" != "1" ]]; then
  source "$ROOT/deploy/lib/common.sh"; set +e
  register_exit_hook cleanup
  export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$W" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W"
  mysql_require_sandbox
  out="$( ( sql_dump_preflight "$W/app.cnf" "$W/ownview.sql" "$DB" ) 2>&1 )"; rc=$?
  [[ $rc -eq 0 ]] && ok "ownview: sql_dump_preflight (filter + account check + test import) passes" || bad "ownview: preflight rc=$rc $(echo "$out" | tail -3 | cut -c1-250)"
  out="$( ( sql_dump_preflight "$W/app.cnf" "$W/casevariant.sql" "$DB" ) 2>&1 )"; rc=$?
  [[ $rc -ne 0 && "$out" == *schema* ]] && ok "casevariant: preflight refuses before anything is dropped" || bad "casevariant: rc=$rc $(echo "$out" | tail -2 | cut -c1-200)"
  out="$( ( sql_dump_preflight "$W/app.cnf" "$W/ownbody.sql" "$DB" ) 2>&1 )"; rc=$?
  [[ $rc -ne 0 && "$out" == *schema* ]] && ok "ownbody: preflight refuses the trigger that names the own schema" || bad "ownbody: rc=$rc $(echo "$out" | tail -2 | cut -c1-200)"
  rivetit_restore_import "$W/app.cnf" "$DB" "$W/ownview.sql"; rc=$?
  n="$($R -N -B -e "SELECT COUNT(*) FROM $DB.v")"
  [[ $rc -eq 0 && "$n" == 2 ]] && ok "real import restored the table and the own-schema view (2 rows through the view)" || bad "restore rc=$rc rows='$n'"
fi
echo "$fail" | grep -q '^0$' && echo "ALL OK" || echo "FAILED"
exit "$fail"
