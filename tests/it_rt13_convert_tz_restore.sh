#!/usr/bin/env bash
# IT-RT13 (HIGH): the app's own reporting views (CONVERT_TZ(col,'<zone>','UTC')) must survive backup -> filter -> restore on a REAL private MariaDB.
#   BEFORE: RIVETIT_RT13_BASE_FILTER=<R12 sql_dump_filter.php> shows the refusal (rc 3) for both dump flavours; AFTER: filter passes, the full
#   sql_dump_preflight (account check + test import on a throwaway server) passes, the real import restores the views and they work.
# PRIVATE server only: own datadir under /tmp, killed by pid file on exit, dir removed. Time zone tables loaded on that private server only.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
for c in mariadbd mariadb-install-db mariadb mariadb-dump mariadb-tzinfo-to-sql php; do command -v "$c" >/dev/null || { echo "SKIP: needs $c on PATH"; exit 77; }; done
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user"; exit 77; }
[[ -d /usr/share/zoneinfo/America ]] || { echo "SKIP: no /usr/share/zoneinfo"; exit 77; }
W="$(mktemp -d /tmp/rt13c.XXXXXX)"; fail=0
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
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; tail -3 "$W/install.log"; exit 2; }
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M --innodb-log-file-size=32M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 || { echo "private server did not start"; exit 2; }
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"; DB=rt13_scratch_app
mariadb-tzinfo-to-sql /usr/share/zoneinfo 2>/dev/null | $R mysql >/dev/null 2>&1
$R <<SQL
CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'rt13app'@'localhost' IDENTIFIED BY 'pw';
GRANT ALL ON \`rt13\\_scratch\\_app\`.* TO 'rt13app'@'localhost';
FLUSH PRIVILEGES;
SQL
printf '[client]\nsocket=%s\nuser=rt13app\npassword=pw\n' "$SOCK" > "$W/app.cnf"
[[ "$($R -N -B -e "SELECT CONVERT_TZ('2026-07-01 08:00:00','America/Chicago','UTC')")" == "2026-07-01 13:00:00" ]] && ok "private server has the time zone tables" || { bad "tz tables not loaded"; exit 1; }
out="$(php "$ROOT/tests/it_rt13_convert_tz_views.php" build "$SOCK" $DB rt13app pw 2>&1)" && ok "db.sql loaded and the rpt_ views created with CONVERT_TZ ($out)" || { bad "build: $out"; exit 1; }

# ---- the two dump flavours -------------------------------------------------------------------------------------------------------------------------------
php "$ROOT/tests/it_rt13_convert_tz_views.php" dump "$SOCK" $DB rt13app pw "$W/inapp.sql" || bad "in-app dump failed"
mariadb-dump --defaults-extra-file="$W/app.cnf" --single-transaction --quick --routines --triggers $DB > "$W/cli.sql" 2>/dev/null || bad "mariadb-dump failed"
for f in inapp cli; do grep -qi 'convert_tz(' "$W/$f.sql" && ok "$f dump carries convert_tz(" || bad "$f dump has no convert_tz"; done
FILT="$ROOT/deploy/lib/sql_dump_filter.php"; VER="$($R -N -B -e 'SELECT VERSION()')"
if [[ -n "${RIVETIT_RT13_BASE_FILTER:-}" ]]; then
  for f in inapp cli; do
    out="$(php -d memory_limit=512M "$RIVETIT_RT13_BASE_FILTER" --server-version="$VER" "$W/$f.sql" 2>&1)"; rc=$?
    [[ $rc -eq 3 && "$out" == *CONVERT_TZ* ]] && ok "BEFORE ($f): R12 filter refuses the dump (rc 3: ${out:0:90})" || bad "BEFORE $f: rc=$rc ${out:0:120}"
  done
fi
for f in inapp cli; do
  out="$(php -d memory_limit=512M "$FILT" --server-version="$VER" "$W/$f.sql" 2>&1)"; rc=$?
  [[ $rc -eq 0 ]] && ok "AFTER ($f): the filter accepts the dump with the shipped views" || bad "AFTER $f: rc=$rc ${out:0:200}"
done

# ---- the real restore pipeline: confined-account preflight (+ throwaway test import), drop-all, real import -----------------------------------------------
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$W" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W"
mysql_require_sandbox
for f in inapp cli; do
  before="$(php "$ROOT/tests/it_rt13_convert_tz_views.php" count "$SOCK" $DB rt13app pw)"
  out="$( ( sql_dump_preflight "$W/app.cnf" "$W/$f.sql" "$DB" ) 2>&1 )"; rc=$?
  [[ $rc -eq 0 ]] && ok "$f: sql_dump_preflight (filter + account check + test import) passes" || { bad "$f: preflight rc=$rc $(echo "$out" | tail -3 | cut -c1-250)"; continue; }
  $R -e "DROP DATABASE $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci"
  rivetit_restore_import "$W/app.cnf" "$DB" "$W/$f.sql"; rc=$?
  after="$(php "$ROOT/tests/it_rt13_convert_tz_views.php" count "$SOCK" $DB rt13app pw)"
  [[ $rc -eq 0 && "$before" == "$after" && "$after" == views=6* ]] && ok "$f: real import restored all six views and they evaluate: $after" || bad "$f: restore rc=$rc before='$before' after='$after'"
done
echo "$fail" | grep -q '^0$' && echo "ALL OK" || echo "FAILED"
exit "$fail"
