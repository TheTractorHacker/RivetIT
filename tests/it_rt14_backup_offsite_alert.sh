#!/usr/bin/env bash
# IT-RT14: runs tests/it_rt14_backup_offsite_alert.php against a PRIVATE MariaDB (datadir under /tmp, killed by pid file, removed on exit). MySQL 8 is not available here:
# the MySQL EXTRA values are covered by the pure part of the PHP test.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"   # RR4-9: never reach the live Redis from a child (the isolation scan requires it)
for c in mariadbd mariadb-install-db mariadb php; do command -v "$c" >/dev/null || { echo "SKIP: needs $c"; exit 77; }; done
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
W="$(mktemp -d /tmp/rt14f.XXXXXX)"
cleanup(){ local p; p="$(cat "$W/run/s.pid" 2>/dev/null)"; [[ -n "$p" ]] && kill "$p" 2>/dev/null && { for _ in $(seq 1 60); do kill -0 "$p" 2>/dev/null || break; sleep 0.25; done; kill -9 "$p" 2>/dev/null; }; [[ -n "${SPID:-}" ]] && { kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; }; rm -rf "$W"; }
trap cleanup EXIT; trap 'exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp"; chmod 700 "$W"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; exit 2; }
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=32M --innodb-log-file-size=16M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e "CREATE DATABASE rt14_scratch_off; CREATE USER 'rt14f'@'localhost' IDENTIFIED BY 'pw'; GRANT ALL ON rt14_scratch_off.* TO 'rt14f'@'localhost'" || { echo "server not up"; exit 2; }
DSC_SOCK="$W/run/s.sock" DSC_DB=rt14_scratch_off DSC_USER=rt14f DSC_PASS=pw php "$ROOT/tests/it_rt14_backup_offsite_alert.php"
