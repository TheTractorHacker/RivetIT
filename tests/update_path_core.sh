#!/usr/bin/env bash
# CI-EMPTY-DB. Real update of an installed server to the commit under test: the OLD release's own updater runs (scripts/update_cli.php --update,
# then --update_db), with real composer downloads and a private MariaDB. Afterwards the RivetCore ON DISK must be the one composer.lock names and
# the database must be at the newest version. Starting points: the released v26.10.91, beta before PR #197, and a server PR #197 left with the old
# Core. Then the failures: no network during the package step, and composer stopped (its three half states, and
# a stand-in composer for the new staged install); all are repaired from the web page or the command
# line. Needs the full git history and tags, composer, network. Run by the "update-path" CI job.
set -u
[ ! -e /etc/rivetit ] || { echo "Refusing: /etc/rivetit exists, this is a real RivetIT host."; exit 2; }
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
head_sha="$(git -C "$root" rev-parse HEAD)" || exit 2
work="$(mktemp -d /tmp/rt-up.XXXXXX)"; sock="$work/db.sock"
umask 022
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
composer_bin=/usr/local/bin/composer; [ -f "$composer_bin" ] || composer_bin=/usr/bin/composer
trap 'kill $(jobs -p) 2>/dev/null; [ -f "$work/db.pid" ] && kill "$(cat "$work/db.pid")" 2>/dev/null; sleep 2; rm -rf "$work"' EXIT

mariadb-install-db --no-defaults --datadir="$work/data" --auth-root-authentication-method=normal --skip-test-db >"$work/install-db.log" 2>&1 || { cat "$work/install-db.log"; exit 2; }
mariadbd --no-defaults --datadir="$work/data" --socket="$sock" --skip-networking --pid-file="$work/db.pid" --innodb-flush-log-at-trx-commit=0 >"$work/mariadbd.log" 2>&1 &
for _ in $(seq 1 60); do mariadb --no-defaults -S "$sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 1; done
M() { mariadb --no-defaults -S "$sock" -uroot "$@"; }
pass="up-$(openssl rand -hex 12)"; admin_pass="Up-$(openssl rand -hex 10)"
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

install_server() {   # $1 name, $2 starting commit: a working install of that commit, on the beta channel
  name="$1"; local start="$2"; db="up_$1"
  echo "== $name (from $start)"
  git clone -q "$work/origin.git" "$work/$name" || return 1
  cd "$work/$name" || return 1
  git checkout -q -B beta "$start" && git branch -q --set-upstream-to=origin/beta || return 1
  export RIVETIT_KEYFILE="$work/$name.keys.json"
  composer_install; ok $? "the starting release installs its packages"
  M -e "CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci" || return 1
  ( cd scripts && php setup_cli.php --host=localhost --username=up --password="$pass" --database="$db" --base-url=localhost --locale=en_US --timezone=UTC \
      --currency=USD --company-name=CI --country="United States" --user-name="CI Admin" --user-email=admin@example.test --user-password="$admin_pass" \
      --keyfile="$RIVETIT_KEYFILE" --non-interactive </dev/null ) >"$work/$name.setup.log" 2>&1 || { tail -30 "$work/$name.setup.log"; return 1; }
  db_update; ok $? "the starting database is complete"
  M "$db" -e "UPDATE settings SET config_release_channel = 'beta'" || return 1
  grep -q 'config_https_only *= *FALSE' config.php || echo '$config_https_only = FALSE;' >>config.php
}

scenario() {   # $1 name, $2 starting commit, $3 "half" = first apply what PR #197 did to such a server
  local before
  install_server "$1" "$2" || return 1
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

# ---- the package step fails or is stopped: the site says so, and one button (or the same command) finishes it --------------------------
problem() { php -r 'require "includes/composer_install.php"; echo rivetit_core_version_problem(getcwd()) . rivetit_packages_unfinished(getcwd());'; }
offline() { env -u no_proxy -u NO_PROXY HTTPS_PROXY=http://127.0.0.1:9 https_proxy=http://127.0.0.1:9 GIT_SSH_COMMAND=false "$@"; }
get() { curl -s -c "$work/$name.jar" -b "$work/$name.jar" -o "$work/$name.page" -w '%{http_code} %{redirect_url}' "$@"; }
web_start() { php -d mysqli.default_socket="$sock" -S "127.0.0.1:$1" -t . >>"$work/$name.web.log" 2>&1 & web=$!; base="http://127.0.0.1:$1"; sleep 1; }
sign_in() { local t; get "$base/login.php" >/dev/null; t="$(sed -nE 's/.*name="csrf_token" value="([^"]+)".*/\1/p' "$work/$name.page" | head -n 1)"
  get --data-urlencode "email=admin@example.test" --data-urlencode "password=$admin_pass" --data-urlencode "csrf_token=$t" -d login= "$base/login.php"; }
finish_in_the_browser() {   # signs in, expects the recovery page, presses its button
  local out href
  out="$(sign_in)"; [[ "$out" == 302* ]]; ok $? "signing in still works ($out)"
  if [ -n "$(php -r 'require "includes/composer_install.php"; echo rivetit_core_version_problem(getcwd());')" ]; then
    out="$(get "$base/agent/tickets.php")"; [[ "$out" == "302 $base/admin/update.php" ]]; ok $? "a page sends the administrator to Update instead of failing ($out)"
  fi
  out="$(get "$base/admin/update.php")"; [[ "$out" == 200* ]] && grep -q 'Finish the update' "$work/$name.page"; ok $? "the Update page offers Finish the update ($out)"
  href="$(sed -nE 's/.*href="(\/admin\/post\.php\?update[^"]+)".*/\1/p' "$work/$name.page" | head -n 1 | sed 's/&amp;/\&/g')"
  out="$(get -H "Referer: $base/admin/update.php" "$base$href")"; [[ "$out" == 302* ]]; ok $? "the button runs ($out)"
  [ -z "$(problem)" ]; ok $? "everything is installed afterwards: $(core_on_disk) $(problem)"
  get "$base/admin/update.php" >/dev/null; grep -q 'data-upd-what="database"' "$work/$name.page"; ok $? "the page now offers Update Database"
  db_update; ok $? "the database reaches the newest version"
  out="$(get "$base/agent/tickets.php")"; [[ "$out" == 200* ]] && ! grep -qiE 'fatal error|uncaught' "$work/$name.page"; ok $? "the app works again ($out)"
}

blocked() {   # $1 name, $2 "web" or "cli" = how it is repaired
  install_server "$1" v26.10.91 || return 1
  ( cd scripts && offline php update_cli.php --update </dev/null ) >"$work/$name.update.log" 2>&1; local rc=$?
  [ $rc -ne 0 ]; ok $? "without a network the update reports a failure"
  [ -n "$(problem)" ]; ok $? "it is seen as unfinished: $(problem)"
  ( cd scripts && php update_cli.php --update_db </dev/null ) >"$work/$name.db.log" 2>&1; [ $? -ne 0 ]; ok $? "the database update is refused"
  if [ "$2" = web ]; then web_start 8491; finish_in_the_browser; kill "$web"
  else
    ( cd scripts && php update_cli.php --update </dev/null ) >"$work/$name.again.log" 2>&1; ok $? "the same command finishes it, with nothing new to pull"
    [ -z "$(problem)" ]; ok $? "everything is installed: $(core_on_disk) $(problem)"
    db_update; ok $? "the database reaches the newest version"
  fi
  cd "$work" || return 1
}

# The three states a stopped composer leaves, made by hand so that every run tests the same thing.
damage() {
  case "$1" in
    removed) rm -rf vendor/symfony/polyfill-uuid ;;                                  # a package taken away, the new one not there yet
    half)    : >vendor/symfony/polyfill-uuid/bootstrap.php; printf '<?php function (' >vendor/symfony/polyfill-uuid/bootstrap.php ;;   # half extracted
    noload)  rm -f vendor/composer/autoload_real.php ;;                              # stopped before the loader files were written
  esac
}

broken() {   # $1 name, $2 how: pages say "being updated" (no 500) and the command line repairs it
  install_server "$1" v26.10.91 || return 1
  git checkout -q -- vendor/composer vendor/autoload.php && git pull -q --ff-only && composer_install || return 1
  local port="$3" out path
  damage "$2"
  web_start "$port"
  for path in login.php agent/tickets.php admin/update.php; do
    out="$(get "$base/$path")"; [[ "$out" == 503* ]] && grep -q 'update_cli.php --update' "$work/$name.page" && ! grep -qiE 'fatal|uncaught|/tmp/' "$work/$name.page"; ok $? "$path says an update is unfinished ($out)"
  done
  ( cd scripts && php update_cli.php --update_db </dev/null ) >"$work/$name.db.log" 2>&1; [ $? -ne 0 ]; ok $? "the database update is refused"
  ( cd scripts && php update_cli.php --update </dev/null ) >"$work/$name.again.log" 2>&1; ok $? "update_cli.php --update repairs it"
  [ -z "$(problem)" ] && php -r 'require "vendor/autoload.php";'; ok $? "the autoloader works again $(problem)"
  out="$(get "$base/login.php")"; [[ "$out" == 200* ]]; ok $? "the sign-in page is back ($out)"
  if [ "$fails" -ne 0 ]; then tail -15 "$work/$name.again.log"; fi
  kill "$web"; cd "$work" || return 1
}

fresh() {   # a plain clone on which composer has not run: the wizard says so itself; after composer install it opens
  name=fresh; echo "== fresh clone, no composer yet"
  git clone -q "$work/origin.git" "$work/fresh" && cd "$work/fresh" && git checkout -q -B beta "$head_sha" || return 1
  web_start 8496
  local out; out="$(get "$base/setup/index.php")"
  [[ "$out" == 503* ]] && grep -q 'composer install --no-dev' "$work/fresh.page" && ! grep -qiE 'being updated|update_cli|fatal' "$work/fresh.page"; ok $? "without the packages the wizard asks for composer install ($out)"
  composer_install; ok $? "composer install on a new clone"
  out="$(get "$base/setup/index.php")"; [[ "$out" == 200* ]] && ! grep -qiE 'fatal error|uncaught|being updated' "$work/fresh.page"; ok $? "the wizard opens ($out)"
  kill "$web"; cd "$work" || return 1
}

staged() {   # the NEW updater, with a stand-in composer that stops at a fixed point: vendor/ must not change at all
  install_server staged "$head_sha" || return 1
  local point out before
  snapshot() { find vendor -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum; }
  before="$(snapshot)"
  cat >"$work/fake-composer.php" <<'PHP'
<?php
$v = getenv('COMPOSER_VENDOR_DIR');
$point = getenv('FAKE_STOP');
if ($point === 'removed') { exec('rm -rf ' . escapeshellarg("$v/symfony/polyfill-uuid")); }
if ($point === 'half') { file_put_contents("$v/symfony/polyfill-uuid/bootstrap.php", '<?php function ('); }
if ($point === 'noload') { unlink("$v/composer/autoload_real.php"); }
if ($point === 'fails') { echo "network unreachable\n"; exit(1); }
posix_kill(getmypid(), 9);
PHP
  for point in removed half noload fails; do
    out="$(FAKE_STOP=$point php -r 'require "includes/composer_install.php"; var_export(rivetit_composer_install(getcwd(), $argv[1])["ok"]);' -- "$work/fake-composer.php")"
    [ "$out" = false ] && [ "$(snapshot)" = "$before" ] && [ ! -e vendor-next ]; ok $? "stopped at '$point': reported, vendor/ unchanged"
  done
  printf 'x' >vendor/.marker
  out="$(php -r 'require "includes/composer_install.php"; var_export(rivetit_composer_install(getcwd())["ok"]);')"
  [ "$out" = true ] && [ -f vendor/.marker ] && [ ! -e vendor-next ] && [ ! -e vendor-old ] && php -r 'require "vendor/autoload.php";'; ok $? "a good run swaps the folder in and leaves nothing behind"
  [ -z "$(git status --porcelain --untracked-files=all | grep -v -e '^ M vendor/' -e ' config.php$')" ]; ok $? "the checkout has no new files"
  cd "$work" || return 1
}

scenario release "v26.10.91" || { echo "  FAIL release scenario did not run"; fails=$((fails+1)); }
scenario before197 "fbf1350df" || { echo "  FAIL before197 scenario did not run"; fails=$((fails+1)); }
scenario half197 "v26.10.91" half || { echo "  FAIL half197 scenario did not run"; fails=$((fails+1)); }
echo "== no network, repaired in the browser";      blocked webfix web || { echo "  FAIL webfix did not run"; fails=$((fails+1)); }
echo "== no network, repaired on the command line"; blocked clifix cli || { echo "  FAIL clifix did not run"; fails=$((fails+1)); }
port=8492
for how in removed half noload; do
  echo "== composer stopped: $how"; broken "stop_$how" "$how" "$port" || { echo "  FAIL $how did not run"; fails=$((fails+1)); }; port=$((port+1))
done
fresh || { echo "  FAIL fresh did not run"; fails=$((fails+1)); }
echo "== the new updater installs beside vendor/"; staged || { echo "  FAIL staged did not run"; fails=$((fails+1)); }
echo "failed: $fails"
[ "$fails" -eq 0 ]
