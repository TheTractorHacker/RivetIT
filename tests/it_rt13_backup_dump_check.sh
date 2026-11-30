#!/usr/bin/env bash
# IT-RT13: deploy/backup.sh's dump check runs with the RESTORE's context (rivetit_backup_dump_check): a dump with another DEFINER, or a trigger the confined account has
# no privilege for, passes the bare filter but is refused here, as the restore would. PRIVATE MariaDB under /tmp (killed by pid file, removed on exit).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"   # RR4-9: never reach the live Redis from a child (the isolation scan requires it)
for c in mariadbd mariadb-install-db mariadb php; do command -v "$c" >/dev/null || { echo "SKIP: needs $c"; exit 77; }; done
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
W="$(mktemp -d /tmp/rt13d.XXXXXX)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){ local p; p="$(cat "$W/run/s.pid" 2>/dev/null)"; [[ -n "$p" ]] && kill "$p" 2>/dev/null && { for _ in $(seq 1 60); do kill -0 "$p" 2>/dev/null || break; sleep 0.25; done; kill -9 "$p" 2>/dev/null; }; [[ -n "${SPID:-}" ]] && { kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; }; rm -rf "$W"; }
trap cleanup EXIT; trap 'exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp"; chmod 700 "$W"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; exit 2; }
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=32M --innodb-log-file-size=16M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"; DB=rt13_scratch_chk
$R <<SQL || { echo "server not up"; exit 2; }
CREATE DATABASE $DB;
CREATE USER 'rt13app'@'localhost' IDENTIFIED BY 'pw';
GRANT ALL ON \`rt13\\_scratch\\_chk\`.* TO 'rt13app'@'localhost';
SQL
printf '[client]\nsocket=%s\nuser=rt13app\npassword=pw\n' "$SOCK" > "$W/app.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup   # common.sh installs its own EXIT trap: hook ours into it
cat > "$W/other_definer.sql" <<'SQL'
CREATE TABLE `t` (`a` int);
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`someone_else`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `v` AS select `t`.`a` AS `a` from `t` */;
SQL
cat > "$W/good.sql" <<'SQL'
CREATE TABLE `t` (`a` int);
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`rt13app`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `v` AS select `t`.`a` AS `a` from `t` */;
SQL
VER="$($R -N -B -e 'SELECT VERSION()')"
php "$ROOT/deploy/lib/sql_dump_filter.php" --server-version="$VER" "$W/other_definer.sql" >/dev/null 2>&1; rc=$?
[[ $rc -eq 0 ]] && ok "BEFORE: the bare filter (what backup.sh ran) passes a dump whose view has another DEFINER (rc 0)" || bad "bare filter rc=$rc"
out="$(rivetit_backup_dump_check "$W/app.cnf" "$W/other_definer.sql" "$DB")"; rc=$?
[[ $rc -eq 3 && "$out" == *DEFINER* ]] && ok "AFTER: the restore-context check refuses it (rc 3: ${out:0:110})" || bad "context check rc=$rc out=${out:0:200}"
out="$(rivetit_backup_dump_check "$W/app.cnf" "$W/good.sql" "$DB")"; rc=$?
[[ $rc -eq 0 ]] && ok "a dump whose DEFINER is the account itself passes" || bad "good dump rc=$rc ${out:0:200}"
# the helper never takes the caller down: an unreachable server is exit 72 (the caller falls back to the bare run), the caller's shell is untouched
printf '[client]\nsocket=%s/nope.sock\nuser=x\n' "$W" > "$W/bad.cnf"
out="$(rivetit_backup_dump_check "$W/bad.cnf" "$W/good.sql" "$DB")"; rc=$?
[[ $rc -eq 72 || $rc -eq 71 ]] && ok "an unreachable server: exit $rc (fallback), the shell lives on" || bad "unreachable rc=$rc"
exit "$fail"
