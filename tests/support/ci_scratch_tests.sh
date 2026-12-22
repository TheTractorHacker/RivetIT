#!/usr/bin/env bash
# CI only: run the scratch-database tests against a throwaway MariaDB (private socket) and a throwaway redis-server.
#   tests/support/ci_scratch_tests.sh discover            run every test file and report (never fails the job)
#   tests/support/ci_scratch_tests.sh <list file>         run the listed tests; exit 1 if any fails or is skipped
# List format: one test path per line, "#" comments allowed.
# It refuses to run outside CI and on any machine with a live key ring: it creates databases and writes config.php.
set -u
[ "${GITHUB_ACTIONS:-}" = "true" ] || { echo "Refusing: CI only (GITHUB_ACTIONS=true)." >&2; exit 2; }
[ ! -e /etc/rivetit ] || { echo "Refusing: /etc/rivetit exists, this is a real RivetIT host." >&2; exit 2; }
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"; cd "$root" || exit 2
[ ! -e config.php ] || { echo "Refusing: config.php already exists." >&2; exit 2; }
mode="${1:?usage: discover | <list file>}"
# under /tmp: several tests insist on a socket there. SHARD="i/n" runs every n-th test (parallel CI jobs).
work="/tmp/rt-ci"; mkdir -p "$work/logs"
db=grp_scratch_ci; user=ci; pass="ci-$(openssl rand -hex 12)"

mariadb-install-db --no-defaults --datadir="$work/data" --auth-root-authentication-method=normal --skip-test-db >"$work/mariadb-install.log" 2>&1 || { cat "$work/mariadb-install.log"; exit 2; }
sock="$work/db.sock"
mariadbd --no-defaults --datadir="$work/data" --socket="$sock" --skip-networking --pid-file="$work/db.pid" \
  --innodb-flush-log-at-trx-commit=0 --innodb-doublewrite=0 >"$work/mariadbd.log" 2>&1 &
redis-server --port 6390 --bind 127.0.0.1 --daemonize yes --save '' >/dev/null
for _ in $(seq 1 60); do mariadb --no-defaults -S "$sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 1; done
M() { mariadb --no-defaults -S "$sock" -uroot "$@"; }
M -e "CREATE USER '$user'@'localhost' IDENTIFIED BY '$pass'; GRANT ALL ON *.* TO '$user'@'localhost' WITH GRANT OPTION; CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" || exit 2

# a second account limited to the one schema, for the tests that check what such an account can do (it_rt11_setup_public_grants)
M -e "CREATE USER '${user}_one'@'localhost' IDENTIFIED BY '$pass'; GRANT ALL ON $db.* TO '${user}_one'@'localhost'" || exit 2

# every PHP process (children and php -S too) must use the private server, whatever host name it gives
mkdir -p "$work/ini"; echo "mysqli.default_socket=\"$sock\"" > "$work/ini/zz.ini"
export PHP_INI_SCAN_DIR="$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;'):$work/ini"
export RIVETIT_KEYFILE="$work/keys.json" RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=6390 RIVETIT_REDIS_ENV_FILE=/nonexistent
export DSC_SOCK="$sock" DSC_DB="$db" DSC_USER="$user" DSC_PASS="$pass"
# one executable, not a command line: some tests escapeshellarg() it
printf '#!/bin/sh\nexec mariadb --no-defaults -S "%s" -uroot "$@"\n' "$sock" > "$work/mysqlroot.sh" && chmod +x "$work/mysqlroot.sh" || exit 2
export RIVETIT_TEST_MYSQL_ROOT="$work/mysqlroot.sh"
export RIVETIT_TEST_VENDOR="$root/vendor" RIVETIT_TEST_VENDOR_DIR="$root/vendor"
export RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_SOCK="$sock" RIVETIT_TEST_DB_NAME="$db" RIVETIT_TEST_DB_USER="$user" RIVETIT_TEST_DB_PASS="$pass"

# one real install, then a dump of it: each test starts from a fresh copy
( cd scripts && php setup_cli.php --host=localhost --username=$user --password="$pass" --database=$db --base-url=localhost --locale=en_US --timezone=UTC \
    --currency=USD --company-name=CI --country="United States" --user-name="CI Admin" --user-email=admin@example.test --user-password="Ci-$(openssl rand -hex 10)" \
    --keyfile="$RIVETIT_KEYFILE" --non-interactive </dev/null ) >"$work/setup.log" 2>&1 || { tail -30 "$work/setup.log"; exit 2; }
grep -q "config_https_only *= *FALSE" config.php || echo '$config_https_only = FALSE;' >> config.php
echo "define('EA_ALLOW_INSECURE_HTTP', true);" >> config.php        # and some require this (plain-http loopback servers)
for _ in $(seq 1 600); do out="$(cd scripts && php update_cli.php --update_db </dev/null 2>&1)" || { echo "$out" | tail -20; exit 2; }; grep -q 'already at the latest' <<<"$out" && break; done
mariadb-dump --no-defaults -S "$sock" -uroot --routines --triggers "$db" > "$work/template.sql" || exit 2
cp config.php "$work/config.php"; rm config.php

if [ "$mode" = discover ]; then
  shopt -s nullglob; files=(tests/*.php tests/*.sh tests/*.js tests/*.mjs); shopt -u nullglob
else
  mapfile -t files < <(sed -e 's/#.*//' -e 's/[[:space:]]*$//' "$mode" | grep -v '^$')
fi
if [ -n "${SHARD:-}" ]; then
  i="${SHARD%/*}"; n="${SHARD#*/}"; pick=()
  for k in "${!files[@]}"; do [ $((k % n + 1)) -eq "$i" ] && pick+=("${files[$k]}"); done
  files=("${pick[@]}")
fi

run_one() {  # $1 test, $2 log, $3 with|without config.php
  M -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" || return 2
  # a test marked CI-EMPTY-DB (first 10 lines) creates its own tables and gets an empty database
  head -n 10 "$1" | grep -q 'CI-EMPTY-DB' || M "$db" < "$work/template.sql" || return 2
  redis-cli -p 6390 flushall >/dev/null 2>&1   # sign-in throttle counters must not carry from one test to the next
  rm -f config.php; [ "$3" = with ] && cp "$work/config.php" config.php
  rm -rf backups/rmm-state                     # the RMM module's state file: one test's on/off switch must not carry into the next
  case "$1" in *it_rt_delta11_setup_gate.php) [ -f config.php ] && sed -i '/config_enable_setup/d' config.php ;; esac   # this one needs the line absent
  # per-test settings
  local -a e=()
  rm -f /tmp/mysql.sock
  case "$1" in
    *it_rt11_setup_public_grants.php) e=(env "DSC_USER=${user}_one") ;;
    *ds2R2_round2.php)                # runs a migration step on a second copy of the schema
      M -e "DROP DATABASE IF EXISTS ${db}_old; CREATE DATABASE ${db}_old CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" && M "${db}_old" < "$work/template.sql" || return 2
      e=(env "RIVETIT_TEST_DB_OLD=${db}_old") ;;
    *it_rt4_test_db_guard.php)        touch /tmp/mysql.sock ;;   # stands in for a host database socket (the runner has none): the test probes the guard against it, nothing connects
    *console_connect_live.php)        # the plain-http switch is per process here: off in the "production-like" server this test starts (it says so itself), on for the rest
      e=(env SCRATCH_INSECURE=1)
      [ -f config.php ] && sed -i "s/^define('EA_ALLOW_INSECURE_HTTP', true);/define('EA_ALLOW_INSECURE_HTTP', getenv('SCRATCH_INSECURE') === '1'); define('RMM_STATE_DIR', '');/" config.php ;;
  esac
  local limit; limit="$(head -n 10 "$1" | sed -n 's/.*CI-TIMEOUT: \([0-9][0-9]*\).*/\1/p' | head -n 1)"   # a slow test says so itself
  case "$1" in *.php) c=(php "$1");; *.js|*.mjs) c=(node "$1");; *) c=(bash "$1");; esac
  timeout -k 10 "${limit:-${RT_TIMEOUT:-120}}" "${e[@]}" "${c[@]}" </dev/null >"$2" 2>&1
}

pass_n=0; fail_n=0; skip_n=0; : > "$work/results.tsv"
for t in "${files[@]}"; do
  [ -f "$t" ] || { echo "FAIL    $t (no such file)"; fail_n=$((fail_n+1)); continue; }
  head -n 15 "$t" | grep -q 'RT-GATE-HELPER' && continue
  head -n 8 "$t" | grep -q 'gate:helper' && continue
  log="$work/logs/$(basename "$t").log"; cfg=with
  run_one "$t" "$log" with; rc=$?
  if [ $rc -ne 0 ]; then run_one "$t" "$log.noconfig" without; rc2=$?; if [ $rc2 -eq 0 ]; then rc=0; cfg=without; log="$log.noconfig"; fi; fi
  rm -f config.php; git checkout -q -- . 2>/dev/null
  if [ $rc -eq 0 ] && ! grep -qE '^[[:space:]]*SKIP' "$log"; then res=PASS; pass_n=$((pass_n+1))
  elif [ $rc -eq 0 ] || [ $rc -eq 77 ]; then res=SKIP; skip_n=$((skip_n+1))
  else res=FAIL; fail_n=$((fail_n+1)); fi
  why=""
  for pat in '^[[:space:]]*FAIL' 'fatal error' '^Refusing' '^[[:space:]]*SKIP' 'refusing' 'error'; do
    why="$(grep -m1 -iE "$pat" "$log" | tr '\t' ' ' | cut -c1-200)"; [ -n "$why" ] && break
  done
  [ $rc -eq 124 ] && why="timed out"
  printf '%s\t%s\t%s\t%s\t%s\n' "$res" "$t" "$rc" "$cfg" "$([ $res = PASS ] || echo "$why")" >> "$work/results.tsv"
  echo "$res    $t${why:+$([ $res = PASS ] || echo "  [rc=$rc] $why")}"
  [ "$res" != PASS ] && [ "$mode" != discover ] && tail -n 20 "$log" | sed 's/^/        | /'
done
echo "passed $pass_n, failed $fail_n, skipped $skip_n"
kill "$(cat "$work/db.pid")" 2>/dev/null
[ "$mode" = discover ] || { [ $fail_n -eq 0 ] && [ $skip_n -eq 0 ] && [ $pass_n -gt 0 ] || exit 1; }
