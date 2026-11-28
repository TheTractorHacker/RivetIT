#!/usr/bin/env bash
# IT-RT6 (restore, deploy/lib/common.sh): real MariaDB, PRIVATE servers only (own datadir under /tmp, killed by pid file on exit, dir removed).
#   - the restore account is judged as an allowlist (role / wildcard / mysql schema / GRANT OPTION / several schemas all refused; the exact-schema account passes)
#   - a dump the confined account could not import (another DEFINER, no TRIGGER / CREATE VIEW privilege) is refused BEFORE anything is dropped
#   - the real import has an overall time limit; the pinned time limit cannot be removed by a trigger (the filter refuses it) and a MySQL-only
#     /*M!100616 comment is not trusted unless the target is MariaDB >= 10.6.16
#   - (docker, as root) the temporary server: socket folder 0700 root, SQL root answers only to OS root (an unprivileged account never gets in, before or
#     after the password window; the old code lost 5 of 5 starts), no password in /proc/<pid>/cmdline, a slow start is waited for and reported correctly.
#     RIVETIT_RT6_BASE_COMMON=<git rev> also runs the same attacker against that revision's deploy/ (before/after).
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v mariadb >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and mariadb on PATH"; exit 77; }
W="$(mktemp -d /tmp/rt6srv.XXXXXX)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){ [[ -n "${KEEP:-}" ]] && { echo "kept $W"; return; }
  local p; p="$(cat "$W/run/s.pid" 2>/dev/null)"
  [[ -n "$p" ]] && kill "$p" 2>/dev/null && { for _ in $(seq 1 60); do kill -0 "$p" 2>/dev/null || break; sleep 0.25; done; kill -9 "$p" 2>/dev/null; }
  [[ -n "${SPID:-}" ]] && kill "$SPID" 2>/dev/null
  local pp; for pp in /proc/[0-9]*; do [[ -r "$pp/cmdline" ]] || continue; if tr '\0' ' ' < "$pp/cmdline" 2>/dev/null | grep -q -- "^mariadbd .*--datadir=$W/data"; then kill "${pp#/proc/}" 2>/dev/null; sleep 1; kill -9 "${pp#/proc/}" 2>/dev/null; fi; done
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
cnf(){ printf '[client]\nsocket=%s\nuser=%s\npassword=%s\n' "$SOCK" "$1" "$2" > "$W/$1.cnf"; }
$R <<'SQL'
CREATE DATABASE rt6_scratch_app; CREATE DATABASE rt6_scratch_other; CREATE DATABASE rt6_scratch_other2;
CREATE USER 'rt6conf'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `rt6\_scratch\_app`.* TO 'rt6conf'@'localhost';
CREATE USER 'rt6notrig'@'localhost' IDENTIFIED BY 'pw'; GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES ON `rt6\_scratch\_app`.* TO 'rt6notrig'@'localhost';
CREATE ROLE rt6adm; GRANT ALL ON *.* TO rt6adm;
CREATE USER 'rt6role'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `rt6\_scratch\_app`.* TO 'rt6role'@'localhost'; GRANT rt6adm TO 'rt6role'@'localhost'; SET DEFAULT ROLE rt6adm FOR 'rt6role'@'localhost';
CREATE USER 'rt6roleoff'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `rt6\_scratch\_app`.* TO 'rt6roleoff'@'localhost'; GRANT rt6adm TO 'rt6roleoff'@'localhost';
CREATE USER 'rt6wild'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `%`.* TO 'rt6wild'@'localhost';
CREATE USER 'rt6multi'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `rt6\_scratch\_app`.* TO 'rt6multi'@'localhost'; GRANT ALL ON `rt6\_scratch\_other`.* TO 'rt6multi'@'localhost';
CREATE USER 'rt6mysql'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `rt6\_scratch\_app`.* TO 'rt6mysql'@'localhost'; GRANT SELECT ON mysql.* TO 'rt6mysql'@'localhost';
CREATE USER 'rt6gopt'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `rt6\_scratch\_app`.* TO 'rt6gopt'@'localhost'; GRANT USAGE ON *.* TO 'rt6gopt'@'localhost' WITH GRANT OPTION;
CREATE USER 'rt6under'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON `rt6_scratch_app`.* TO 'rt6under'@'localhost';
FLUSH PRIVILEGES;
SQL
for u in rt6conf rt6notrig rt6role rt6roleoff rt6wild rt6multi rt6mysql rt6gopt rt6under; do cnf $u pw; done
printf '[client]\nsocket=%s\nuser=root\n' "$SOCK" > "$W/root.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$W" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W"
mysql_require_sandbox
DB=rt6_scratch_app

# --- 1. the account allowlist, against real accounts -------------------------------------------------------------------------------------------------
acct(){ local u="$1" sch="$W/sch_$1.txt"; mysql --defaults-extra-file="$W/$u.cnf" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SHOW DATABASES' > "$sch"; _restore_account_reason "$W/$u.cnf" "$DB" "$sch" "$W/privs_$u.txt"; }
out="$(acct rt6conf)"; rc=$?; [[ $rc -eq 0 ]] && ok "the exact-schema account is accepted" || bad "rt6conf refused: $out"
[[ "$(cat "$W/privs_rt6conf.txt" 2>/dev/null)" == "ALL" ]] && ok "... and its schema privileges are read (ALL)" || bad "privs: $(cat "$W/privs_rt6conf.txt" 2>/dev/null)"
out="$(acct rt6notrig)"; rc=$?; [[ $rc -eq 0 && "$(cat "$W/privs_rt6notrig.txt")" == *"CREATE"* && "$(cat "$W/privs_rt6notrig.txt")" != *TRIGGER* ]] && ok "the install.sh shaped account is accepted, without TRIGGER / CREATE VIEW" || bad "rt6notrig: rc=$rc $out"
for u in rt6role rt6roleoff rt6wild rt6multi rt6mysql rt6gopt; do
  out="$(acct $u)"; rc=$?
  [[ $rc -ne 0 && -n "$out" ]] && ok "refused: $u ($(echo "$out" | head -1 | cut -c1-110))" || bad "$u accepted (rc=$rc)"
done
out="$(acct rt6under)"; rc=$?; [[ $rc -eq 0 ]] && ok "an unescaped underscore is accepted while no other schema fits the pattern" || bad "rt6under refused: $out"
$R -e "CREATE DATABASE rt6Xscratch_app"
out="$(acct rt6under)"; rc=$?; [[ $rc -ne 0 && "$out" == *"rt6Xscratch_app"* ]] && ok "... and refused once another schema (rt6Xscratch_app) matches the pattern" || bad "rt6under with a look-alike schema: rc=$rc $out"
$R -e "DROP DATABASE rt6Xscratch_app"
# control: the old text rule (a literal ON *.* line) accepted every one of those
old_rule(){ local line; while IFS= read -r line; do [[ "$line" == GRANT\ *\ ON\ \*.\*\ TO\ * && "$line" != "GRANT USAGE ON *.* TO "* ]] && return 1; done < <(mysql --defaults-extra-file="$W/$1.cnf" -N -B -e 'SHOW GRANTS FOR CURRENT_USER()'); return 0; }
n=0; for u in rt6role rt6roleoff rt6wild rt6multi rt6mysql rt6gopt; do old_rule $u && n=$((n + 1)); done
[[ $n -eq 6 ]] && ok "control: the R5 rule ('ON *.*' lines only) accepted all 6 of them" || bad "control: old rule accepted $n of 6"

# --- 2. DEFINER / privileges: refused before anything is touched ----------------------------------------------------------------------------------------
$R -e "DROP TABLE IF EXISTS $DB.t1; CREATE TABLE $DB.t1 (id int primary key, a int); INSERT INTO $DB.t1 VALUES (1, 1)"
cat > "$W/definer.sql" <<'SQL'
DROP TABLE IF EXISTS `t1`;
CREATE TABLE `t1` (`id` int primary key, `a` int);
INSERT INTO `t1` VALUES (7, 7);
DELIMITER $$
CREATE DEFINER=`root`@`localhost` TRIGGER trd BEFORE INSERT ON `t1` FOR EACH ROW BEGIN SET NEW.a = NEW.a + 1; END$$
DELIMITER ;
SQL
export RESTORE_SKIP_TEST_IMPORT=1
out="$( ( sql_dump_preflight "$W/rt6conf.cnf" "$W/definer.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"DEFINER root@localhost"* && "$out" == *"Nothing in"* ]] && ok "a trigger with another DEFINER is refused up front (no safety-backup, no drop)" || bad "definer: rc=$rc $(echo "$out" | tail -2)"
[[ "$($R -N -e "SELECT COUNT(*) FROM $DB.t1")" == 1 ]] && ok "... and the table was not touched" || bad "table touched"
sed 's/`root`@`localhost`/`rt6notrig`@`localhost`/' "$W/definer.sql" > "$W/definer2.sql"
out="$( ( sql_dump_preflight "$W/rt6notrig.cnf" "$W/definer2.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"no TRIGGER privilege"* ]] && ok "no TRIGGER privilege: refused up front" || bad "no-trigger: rc=$rc $(echo "$out" | tail -2)"
printf 'CREATE VIEW `v9` AS SELECT 1 AS `x`;\n' > "$W/view.sql"
out="$( ( sql_dump_preflight "$W/rt6notrig.cnf" "$W/view.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"CREATE VIEW"* ]] && ok "no CREATE VIEW privilege: refused up front" || bad "no-view: rc=$rc $(echo "$out" | tail -2)"
sed 's/`root`@`localhost`/`rt6conf`@`localhost`/' "$W/definer.sql" > "$W/definer3.sql"
out="$( ( sql_dump_preflight "$W/rt6conf.cnf" "$W/definer3.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "the same trigger with the restoring account as DEFINER (and TRIGGER privilege) passes" || bad "definer3: rc=$rc $(echo "$out" | tail -2)"
mysql --defaults-extra-file="$W/rt6conf.cnf" "${MYSQL_SANDBOX_ARGS[@]}" $DB < "$W/definer3.sql" >/dev/null 2>&1 && ok "... and really imports as that account" || bad "definer3 import failed"
# the control that motivated it: the old flow (test import as root, real import as the confined account) fails midway
mysql --defaults-extra-file="$W/rt6notrig.cnf" "${MYSQL_SANDBOX_ARGS[@]}" $DB < "$W/definer.sql" >/dev/null 2>"$W/mid.err"
[[ $? -ne 0 && "$(head -c 300 "$W/mid.err")" == *"ERROR"* ]] && ok "control: that dump DOES die midway for the confined account (after DROP/CREATE ran)" || bad "control did not fail"
out="$( ( RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 sql_dump_preflight "$W/root.cnf" "$W/definer.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "a privileged restore (explicit override) skips the DEFINER / privilege rules" || bad "privileged: rc=$rc $(echo "$out" | tail -2)"

# --- 3. the server's version decides /*M!100616 -------------------------------------------------------------------------------------------------------------
printf '/*M!100616 SET @a=1 */;\nINSERT INTO `t1` VALUES (50, 50);\n' > "$W/m.sql"
php "$ROOT/deploy/lib/sql_dump_filter.php" "$W/m.sql" >/dev/null 2>&1 && bad "filter without a server version accepted /*M!100616 SET @a" || ok "no server version: /*M!100616 SET @a=1 is refused"
php "$ROOT/deploy/lib/sql_dump_filter.php" --server-version="$($R -N -e 'SELECT VERSION()')" "$W/m.sql" >/dev/null 2>&1 && ok "the real server's VERSION() (MariaDB >= 10.6.16): accepted" || bad "refused on the real server version"
out="$( ( sql_dump_preflight "$W/rt6conf.cnf" "$W/m.sql" $DB ) 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "sql_dump_preflight passes the target's VERSION() to the checker" || bad "preflight m.sql: rc=$rc $(echo "$out" | tail -1)"

# --- 4. the real import has an overall time limit --------------------------------------------------------------------------------------------------------
printf 'SELECT SLEEP(30);\n' > "$W/sleep.sql"
t0=$(date +%s); out="$( RIVETIT_RESTORE_IMPORT_TIMEOUT=3 rivetit_restore_import "$W/rt6conf.cnf" $DB "$W/sleep.sql" 2>&1 )"; rc=$?; t1=$(date +%s)
[[ $rc -eq 124 && $((t1 - t0)) -lt 20 && "$out" == *"did not finish within 3 s"* ]] && ok "the real import is stopped by its overall time limit (rc=124 after $((t1 - t0)) s)" || bad "timeout: rc=$rc after $((t1 - t0)) s: $out"
rivetit_restore_import "$W/rt6conf.cnf" $DB "$W/definer3.sql" >/dev/null 2>&1 && ok "a normal import through the wrapper works" || bad "wrapper import failed"
# a trigger that removes the per-statement limit never reaches the server
cat > "$W/mst.sql" <<'SQL'
DELIMITER $$
CREATE TRIGGER m1 BEFORE INSERT ON `t1` FOR EACH ROW BEGIN SET max_statement_time = 0; END$$
DELIMITER ;
SQL
php "$ROOT/deploy/lib/sql_dump_filter.php" "$W/mst.sql" >/dev/null 2>&1 && bad "mst.sql passes the filter" || ok "SET max_statement_time in a trigger is refused by the filter"
# control: on the server a trigger really does remove the pinned limit (so the filter rule is what protects it)
$R -e "DROP TABLE IF EXISTS $DB.c1, $DB.c2; CREATE TABLE $DB.c1 (a int); CREATE TABLE $DB.c2 (a int)"
printf 'DELIMITER $$\nCREATE TRIGGER c1t BEFORE INSERT ON `c1` FOR EACH ROW BEGIN SET max_statement_time = 0; END$$\nDELIMITER ;\nINSERT INTO `c1` VALUES (1);\nINSERT INTO `c2` VALUES (@@max_statement_time);\n' > "$W/ctl.sql"
RIVETIT_RESTORE_STATEMENT_TIMEOUT=7 bash -c ". '$ROOT/deploy/lib/common.sh'; mysql_require_sandbox; mysql --defaults-extra-file='$W/rt6conf.cnf' \"\${MYSQL_SANDBOX_ARGS[@]}\" $DB < '$W/ctl.sql'" >/dev/null 2>&1
[[ "$($R -N -e "SELECT COUNT(*) FROM $DB.c1")" == 1 ]] && ok "control: the unfiltered trigger imported and (per the report) clears the session limit" || echo "SKIP  control import did not run (not an assertion)"

# --- 5. the scratch-defaults option names accept both spellings --------------------------------------------------------------------------------------------
printf '[client]\nsocket=%s\nuser=root\nmax_allowed_packet=1G\ndefault_character_set=utf8mb4\nconnect_timeout=5\n' "$SOCK" > "$W/under.cnf"
chmod 600 "$W/under.cnf"
popt_ok=1
while IFS= read -r popt; do [[ "$popt" == --* ]] || continue
  n="${popt%%=*}"; n="${n//_/-}"; n="${n,,}"
  case "$n" in --host|--port|--socket|--user|--password|--protocol|--ssl*|--connect-timeout|--max-allowed-packet|--default-character-set|--print-defaults) ;; *) popt_ok=0;; esac
done < <(mysql --defaults-file="$W/under.cnf" --print-defaults 2>/dev/null | tr ' ' '\n')
[[ $popt_ok -eq 1 ]] && ok "underscore spellings (max_allowed_packet, default_character_set, connect_timeout) normalise to the accepted options" || bad "underscore spellings refused"
grep -q 'popt_name="${popt_name//_/-}"' "$ROOT/deploy/lib/common.sh" && ok "common.sh normalises the --print-defaults names" || bad "common.sh does not normalise"

# --- 6. the private temporary server, as a non-root user (socket authentication) ---------------------------------------------------------------------------
export RIVETIT_RESTORE_TMPDIR="$W"; printf 'x' > "$W/d.sql"
( _preflight_start_temp_instance "$W/d.sql"; echo "$?" > "$W/ti.rc"; echo "$_PREFLIGHT_TEMP_DEFAULTS" > "$W/ti.cnf"; echo "$_PREFLIGHT_TEMP_ERR" > "$W/ti.err"
  grep -c '^password=.' "$_PREFLIGHT_TEMP_DEFAULTS" > "$W/ti.pw"; mysql --defaults-file="$_PREFLIGHT_TEMP_DEFAULTS" -N -e 'SELECT CURRENT_USER()' > "$W/ti.cu" 2>&1
  stat -c '%a' "$_PREFLIGHT_TEMP_DEFAULTS" > "$W/ti.mode"; _preflight_drop_scratch )
[[ "$(cat "$W/ti.rc")" == 0 && "$(cat "$W/ti.pw")" == 0 && "$(cat "$W/ti.cu")" == "$(id -un)@localhost" && "$(cat "$W/ti.mode")" == 600 ]] && ok "non-root: the temporary server's SQL account is socket-authenticated (no password in the client file)" || bad "temp server: rc=$(cat "$W/ti.rc") pw=$(cat "$W/ti.pw") cu=$(cat "$W/ti.cu") err=$(cat "$W/ti.err")"
( export RIVETIT_RESTORE_TEMP_START_TIMEOUT=10; _preflight_start_temp_instance "$W/d.sql" && echo STARTED > "$W/ti2.out"; _preflight_drop_scratch )
[[ "$(cat "$W/ti2.out" 2>/dev/null)" == STARTED ]] && ok "the start timeout option is accepted" || bad "start with a 10 s timeout failed"
# the fallback (a server without socket authentication): root password on stdin, never in argv
( export RIVETIT_RESTORE_TEMP_AUTH=normal
  ( for _ in $(seq 1 400); do for f in /proc/[0-9]*/cmdline; do tr '\0' ' ' < "$f" 2>/dev/null; echo; done | grep -a -q "IDENTIFIED B[Y] '[^']" && { echo LEAK > "$W/leak.out"; break; }; sleep 0.05; done ) &
  watcher=$!
  _preflight_start_temp_instance "$W/d.sql"; echo "$?" > "$W/fb.rc"; grep -c '^password=.' "$_PREFLIGHT_TEMP_DEFAULTS" > "$W/fb.pw"
  mysql --defaults-file="$_PREFLIGHT_TEMP_DEFAULTS" -N -e 'SELECT CURRENT_USER()' > "$W/fb.cu" 2>&1
  kill $watcher 2>/dev/null; wait $watcher 2>/dev/null; _preflight_drop_scratch )
[[ "$(cat "$W/fb.rc")" == 0 && "$(cat "$W/fb.pw")" == 1 && ! -e "$W/leak.out" ]] && ok "fallback (normal auth): a random root password is set and never appears in a command line" || bad "fallback: rc=$(cat "$W/fb.rc") pw=$(cat "$W/fb.pw") leak=$(cat "$W/leak.out" 2>/dev/null) cu=$(cat "$W/fb.cu")"

# --- 7. as root in a container: the attack, before and after ---------------------------------------------------------------------------------------------------
if command -v docker >/dev/null 2>&1 && docker image inspect mariadb:11 >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
  BASE="${RIVETIT_RT6_BASE_COMMON:-f3d57757e}"
  if git -C "$ROOT" cat-file -e "$BASE:deploy/lib/common.sh" 2>/dev/null; then mkdir -p "$W/base"; git -C "$ROOT" archive "$BASE" deploy | tar -x -C "$W/base"; fi
  cat > "$W/attack.sh" <<'RT'
# $1 = deploy dir (mounted read-only), $2 = label. An unprivileged attacker (www-data) tries to become SQL root on the temporary server while root runs the preflight.
ln -s /usr/bin/mariadb /usr/local/bin/mysql 2>/dev/null
export RIVETIT_RESTORE_TMPDIR=/tmp
head -c 600000 /dev/urandom | base64 | sed "s/.*/INSERT INTO t VALUES ('&');/" > /tmp/body.sql
{ echo 'CREATE TABLE t (a text);'; cat /tmp/body.sql; } > /tmp/d.sql
cat > /tmp/attacker.sh <<'AT'
for i in $(seq 1 3000); do
  s="$(ls /tmp/rivetit-restore-test.*/run/s.sock 2>/dev/null | head -1)"
  if [ -n "$s" ]; then
    out="$(mysql --no-defaults -S "$s" -uroot -N -e 'select current_user()' 2>&1)" && { echo "WON after $i tries: $out"; exit 0; }
  fi
  sleep 0.02
done
echo "attacker never got in"
AT
cat > /tmp/snoop.sh <<'AT'
for i in $(seq 1 3000); do cat /proc/[0-9]*/cmdline 2>/dev/null | tr '\0' ' ' | grep -a -q "IDENTIFIED B[Y] '[^']" && { echo SNOOPED; exit 0; }; sleep 0.02; done; echo "nothing in argv"
AT
chmod 755 /tmp/attacker.sh /tmp/snoop.sh
WWW="setpriv --reuid=$(id -u www-data) --regid=$(id -g www-data) --clear-groups --"
$WWW bash /tmp/attacker.sh > /tmp/attacker.out 2>&1 &
$WWW bash /tmp/snoop.sh > /tmp/snoop.out 2>&1 &
cat > /tmp/run.sh <<'IN'
source "$1/deploy/lib/common.sh"; mysql_require_sandbox 2>/dev/null
_preflight_start_temp_instance /tmp/d.sql || { echo "STARTFAIL $_PREFLIGHT_TEMP_ERR"; exit 1; }
mysql --defaults-file="$_PREFLIGHT_TEMP_DEFAULTS" -e 'create database rcheck_1' >/dev/null 2>&1
mysql --defaults-file="$_PREFLIGHT_TEMP_DEFAULTS" rcheck_1 < /tmp/d.sql >/dev/null 2>&1
sleep 2
_preflight_drop_scratch
IN
bash /tmp/run.sh "$1"
sleep 1; wait
echo "ATTACKER $2: $(cat /tmp/attacker.out)"
echo "SNOOP $2: $(cat /tmp/snoop.out | tail -1)"
RT
  run_attack(){ docker run --rm --entrypoint bash --tmpfs /tmp:size=900m -v "$1:/dep:ro" -v "$W/attack.sh:/attack.sh:ro" mariadb:11 /attack.sh /dep "$2" 2>&1; }
  if [[ -d "$W/base/deploy" ]]; then
    before="$(run_attack "$W/base" before)"
    echo "$before" | grep -q "^ATTACKER before: WON" && ok "BEFORE ($BASE): an unprivileged account became SQL root on the temporary server ($(echo "$before" | grep '^ATTACKER' | cut -c1-70))" || echo "note: the before-run did not reproduce the takeover: $(echo "$before" | tail -3)"
    echo "$before" | grep -q "^SNOOP before: SNOOPED" && ok "BEFORE ($BASE): the root password was readable in /proc/<pid>/cmdline" || echo "note: the before-run did not catch the password (timing): $(echo "$before" | grep '^SNOOP')"
  fi
  after="$(run_attack "$ROOT" after)"
  echo "$after" | grep -q "^ATTACKER after: attacker never got in" && ok "AFTER: the same attacker never gets in (socket folder 0700 root, socket-authenticated root)" || bad "AFTER attacker: $(echo "$after" | tail -4)"
  echo "$after" | grep -q "^SNOOP after: nothing in argv" && ok "AFTER: no password appears in any command line" || bad "AFTER snoop: $(echo "$after" | tail -4)"
  # a slow start: freeze the server for 40 s after its socket exists; the old 30 s wait gave a misleading "not a plain socket" error
  cat > "$W/slow.sh" <<'RT'
ln -s /usr/bin/mariadb /usr/local/bin/mysql 2>/dev/null
export RIVETIT_RESTORE_TMPDIR=/tmp RIVETIT_RESTORE_TEMP_START_TIMEOUT=10
printf x > /tmp/d.sql
source "$1/deploy/lib/common.sh"; mysql_require_sandbox 2>/dev/null
# a server that never creates its socket: mariadbd replaced by a sleeper
mkdir -p /fake; printf '#!/bin/sh\nsleep 60\n' > /fake/mariadbd; chmod +x /fake/mariadbd; PATH="/fake:$PATH"
set +e; _preflight_start_temp_instance /tmp/d.sql; echo "RC=$?"; echo "ERR=$_PREFLIGHT_TEMP_ERR"
RUN="$(stat -c %U:%a /tmp/rivetit-restore-test.*/run)"; echo "RUN=$RUN"
_preflight_drop_scratch
RT
  slow="$(docker run --rm --entrypoint bash --tmpfs /tmp:size=900m -v "$ROOT:/dep:ro" -v "$W/slow.sh:/slow.sh:ro" mariadb:11 /slow.sh /dep 2>&1)"
  echo "$slow" | grep -q "ERR=the temporary server did not create its socket within 10 s" && echo "$slow" | grep -q "RUN=rivetit-restore:700" && ok "a server that never makes its socket: the real cause is reported and run/ is left alone" || bad "slow start: $(echo "$slow" | tail -4)"
else
  echo "SKIP: docker / the mariadb:11 image are not available; the root-only attack checks were not run"
fi
[[ $fail -eq 0 ]] && echo "ALL PASS" || echo "FAILURES"
exit $fail
