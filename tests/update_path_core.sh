#!/usr/bin/env bash
# CI-EMPTY-DB. Real update of an installed server to the commit under test: the OLD release's own updater runs (scripts/update_cli.php --update,
# then --update_db), with real composer downloads and a private MariaDB. Afterwards the RivetCore ON DISK must be the one composer.lock names and
# the database must be at the newest version. Starting points: the released v26.10.91, beta before PR #197, and a server PR #197 left with the old
# Core. Needs the full git history and tags, composer, network. Run by the "update-path" CI job.
set -u
[ ! -e /etc/rivetit ] || { echo "Refusing: /etc/rivetit exists, this is a real RivetIT host."; exit 2; }
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
head_sha="$(git -C "$root" rev-parse HEAD)" || exit 2
work="$(mktemp -d /tmp/rt-up.XXXXXX)"; sock="$work/db.sock"
umask 022
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
composer_bin=/usr/local/bin/composer; [ -f "$composer_bin" ] || composer_bin=/usr/bin/composer
trap '[ -f "$work/db.pid" ] && kill "$(cat "$work/db.pid")" 2>/dev/null; sleep 2; rm -rf "$work"' EXIT

mariadb-install-db --no-defaults --datadir="$work/data" --auth-root-authentication-method=normal --skip-test-db >"$work/install-db.log" 2>&1 || { cat "$work/install-db.log"; exit 2; }
mariadbd --no-defaults --datadir="$work/data" --socket="$sock" --skip-networking --pid-file="$work/db.pid" --innodb-flush-log-at-trx-commit=0 >"$work/mariadbd.log" 2>&1 &
for _ in $(seq 1 60); do mariadb --no-defaults -S "$sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 1; done
M() { mariadb --no-defaults -S "$sock" -uroot "$@"; }
pass="up-$(openssl rand -hex 12)"
M -e "CREATE USER 'up'@'localhost' IDENTIFIED BY '$pass'; GRANT ALL ON *.* TO 'up'@'localhost'" || exit 2
mkdir "$work/ini"; echo "mysqli.default_socket=\"$sock\"" >"$work/ini/zz.ini"
export PHP_INI_SCAN_DIR="$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;'):$work/ini"

git clone -q --bare "$root" "$work/origin.git" || exit 2
git -C "$work/origin.git" update-ref refs/heads/beta "$head_sha" || exit 2

fails=0
ok() { if [ "$1" = 0 ]; then echo "  PASS $2"; else echo "  FAIL $2"; fails=$((fails+1)); fi; }
core_on_disk() { sed -nE 's/^## +\[?v?([0-9]+\.[0-9]+\.[0-9]+[0-9A-Za-z.-]*).*/\1/p' vendor/rivet/rivet-core/CHANGELOG.md 2>/dev/null | head -n 1; }
composer_install() { "$(command -v php)" "$composer_bin" install --no-dev --no-plugins --no-scripts --no-interaction >>"$work/$name.composer.log" 2>&1; }
db_update() { local out i; for i in $(seq 1 600); do out="$(cd scripts && php update_cli.php --update_db </dev/null 2>&1)" || { echo "$out" | tail -20; return 1; }; grep -q 'already at the latest' <<<"$out" && return 0; done; return 1; }

scenario() {   # $1 name, $2 starting commit, $3 "half" = first apply what PR #197 did to such a server
  name="$1"; local start="$2" db="up_$1" before
  echo "== $name (from $start)"
  git clone -q "$work/origin.git" "$work/$name" || return 1
  cd "$work/$name" || return 1
  git checkout -q -B beta "$start" && git branch -q --set-upstream-to=origin/beta || return 1
  export RIVETIT_KEYFILE="$work/$name.keys.json"
  composer_install; ok $? "the starting release installs its packages"
  M -e "CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" || return 1
  ( cd scripts && php setup_cli.php --host=localhost --username=up --password="$pass" --database="$db" --base-url=localhost --locale=en_US --timezone=UTC \
      --currency=USD --company-name=CI --country="United States" --user-name="CI Admin" --user-email=admin@example.test --user-password="Up-$(openssl rand -hex 10)" \
      --keyfile="$RIVETIT_KEYFILE" --non-interactive </dev/null ) >"$work/$name.setup.log" 2>&1 || { tail -30 "$work/$name.setup.log"; return 1; }
  db_update; ok $? "the starting database is complete"
  M "$db" -e "UPDATE settings SET config_release_channel = 'beta'" || return 1
  before="$(core_on_disk)"
  echo "  starting RivetCore on disk: $before"
  if [ "${3:-}" = half ]; then
    git checkout -q -- vendor/composer vendor/autoload.php && git merge -q --ff-only ff306edb7 && composer_install || return 1
    [ "$(core_on_disk)" = "$before" ]; ok $? "reproduced: after PR #197 the old RivetCore is still there ($(core_on_disk))"
  fi

  ( cd scripts && php update_cli.php --update </dev/null ) >"$work/$name.update.log" 2>&1; ok $? "the old updater finishes"
  [ "$(git rev-parse HEAD)" = "$head_sha" ]; ok $? "the code is at the commit under test"
  local want; want="$(php -r 'require "includes/composer_install.php"; echo rivetit_core_version_problem(getcwd());')"
  [ -z "$want" ]; ok $? "RivetCore on disk matches composer.lock: $(core_on_disk) ${want}"
  php -r 'require "vendor/autoload.php"; exit(class_exists("RivetCore\\Migration\\CoreMigrations") && \Composer\InstalledVersions::isInstalled("rivet/rivet-core") ? 0 : 1);'; ok $? "the autoloader loads RivetCore"
  db_update; ok $? "the database reaches the newest version"
  local latest have; latest="$(sed -nE 's/.*LATEST_DATABASE_VERSION", "([0-9.]+)".*/\1/p' includes/database_version.php)"
  have="$(M -N "$db" -e 'SELECT config_current_database_version FROM settings LIMIT 1')"
  [ -n "$latest" ] && [ "$have" = "$latest" ]; ok $? "database version $have, newest $latest"
  # a second update restores the tracked composer files and installs again: it must still work
  ( cd scripts && php update_cli.php --update </dev/null ) >"$work/$name.update2.log" 2>&1; ok $? "a second update works"
  if [ "$fails" -ne 0 ]; then tail -30 "$work/$name.update.log" "$work/$name.composer.log"; fi

  # an old Core on disk must stop the database update before it touches anything
  printf '# old\n\n## 1.0.0-rc.1\n' >vendor/rivet/rivet-core/CHANGELOG.md
  local out rc; out="$(cd scripts && php update_cli.php --update_db </dev/null 2>&1)"; rc=$?
  [ $rc -ne 0 ] && grep -q 'database was not updated' <<<"$out"; ok $? "a wrong RivetCore stops the database update with a message"
  cd "$work" || return 1
}

scenario release "v26.10.91" || { echo "  FAIL release scenario did not run"; fails=$((fails+1)); }
scenario before197 "fbf1350df" || { echo "  FAIL before197 scenario did not run"; fails=$((fails+1)); }
scenario half197 "v26.10.91" half || { echo "  FAIL half197 scenario did not run"; fails=$((fails+1)); }
echo "failed: $fails"
[ "$fails" -eq 0 ]
