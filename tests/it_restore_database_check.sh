#!/usr/bin/env bash
# Which database a restore or setup may overwrite: empty, or marked as this installation's own; otherwise the operator names it. All paths:
# restore.sh and restore_admin_zip.sh (their real main), the setup wizard over HTTP, setup_cli.php.
# PRIVATE MariaDB only (own datadir under /tmp, removed on exit). Run: bash tests/it_restore_database_check.sh
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v rsync >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and rsync on PATH"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user"; exit 77; }
W="$(mktemp -d /tmp/itown.XXXXXX)"; chmod 700 "$W"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){ [[ -n "${WPID:-}" ]] && kill "$WPID" 2>/dev/null; [[ -n "${SPID:-}" ]] && { kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; }; rm -rf "$W"; }
trap cleanup EXIT
trap 'exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp" "$W/bin" "$W/app" "$W/web"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; exit 2; }
SOCK="$W/run/s.sock"
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$SOCK" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M >/dev/null 2>&1 &
SPID=$!
R="mariadb --no-defaults -S $SOCK -uroot -N -r"
for _ in $(seq 1 120); do $R -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
$R -e 'SELECT 1' >/dev/null || { echo "private server did not start"; exit 2; }
cat > "$W/bin/mysql" <<SH
#!/bin/sh
case "\$1" in
  --defaults-extra-file=*) f="\$1"; shift; exec mariadb "\$f" --socket="$SOCK" "\$@" ;;
  --help) exec mariadb --help ;;
  *) exec mariadb --no-defaults --socket="$SOCK" -uroot "\$@" ;;
esac
SH
chmod 755 "$W/bin/mysql"
$R -e "CREATE DATABASE own_scratch; CREATE USER own@localhost IDENTIFIED BY 'pw'; GRANT ALL ON own_scratch.* TO own@localhost;"
ID=abcdefghijklmnop
mark() { $R -e "SELECT schema_comment FROM information_schema.schemata WHERE schema_name='own_scratch'"; }
state() { $R -e "SELECT CONCAT_WS(' ', (SELECT GROUP_CONCAT(table_name ORDER BY table_name) FROM information_schema.tables WHERE table_schema='own_scratch'), (SELECT v FROM own_scratch.keep))"; }
fresh() { $R -e "DROP DATABASE own_scratch; CREATE DATABASE own_scratch"; }
foreign() { fresh; $R -e "CREATE TABLE own_scratch.keep (v int); INSERT INTO own_scratch.keep VALUES (7)"; }

printf '[client]\nhost=localhost\nuser=own\npassword=pw\n' > "$W/cli.cnf"; chmod 600 "$W/cli.cnf"
gate() {   # gate DB ID CONFIRMED UNATTENDED
    PATH="$W/bin:$PATH" bash -c 'source "$1/deploy/lib/common.sh"; source "$1/deploy/lib/restore_guard.sh"; restore_require_own_database "$2" "$3" "$4" "$5" "$6"; echo ALLOWED' \
        _ "$ROOT" "$W/cli.cnf" "$@" 2>&1 </dev/null
}
fresh; out="$(gate own_scratch $ID '' 0)"; [[ "$out" == *ALLOWED* ]] && ok "an empty database needs no question" || bad "empty: $out"
foreign; out="$(gate own_scratch $ID '' 1)"; [[ "$out" != *ALLOWED* && "$out" == *"Nothing was changed"* && "$out" == *"--confirm-database=own_scratch"* ]] && ok "other data: refused, the option is named" || bad "other: $out"
out="$(gate own_scratch $ID own_scratcH 1)"; [[ "$out" != *ALLOWED* ]] && ok "a wrong name is refused" || bad "wrong name: $out"
out="$(gate own_scratch $ID own_scratch 1)"; [[ "$out" == *ALLOWED* ]] && ok "the right name is accepted" || bad "named: $out"
PATH="$W/bin:$PATH" bash -c 'source "$1/deploy/lib/common.sh"; source "$1/deploy/lib/restore_guard.sh"; restore_mark_database "$2" own_scratch "$3"' _ "$ROOT" "$W/cli.cnf" $ID
out="$(gate own_scratch $ID '' 1)"; [[ "$out" == *ALLOWED* ]] && ok "own mark: no question" || bad "own: $out"
out="$(gate own_scratch zzzzzzzzzzzzzzzz '' 1)"; [[ "$out" != *ALLOWED* ]] && ok "another installation's mark is refused" || bad "other mark: $out"
for d in mysql MySQL sys information_schema performance_schema; do
    out="$(gate "$d" $ID "$d" 0)"; [[ "$out" != *ALLOWED* ]] || bad "$d allowed"
done
[[ $fail -eq 0 ]] && ok "the server's own databases are never a target, also by name"

# the real scripts, main to the refusal: nothing is unpacked or changed
printf '<?php\n$dbhost="localhost"; $dbusername="own"; $dbpassword="pw"; $database="own_scratch"; $installation_id="%s";\n' "$ID" > "$W/app/config.php"
echo 'a passphrase for this test only' > "$W/pass"; chmod 600 "$W/pass"; : > "$W/b.tar.gz.enc"; : > "$W/b.zip"
script() {   # script restore.sh|restore_admin_zip.sh <backup> [options]
    local s="$1" b="$2"; shift 2; : > "$b"
    PATH="$W/bin:$PATH" TMPDIR="$W/tmp" bash -c 'source "$1"; shift
        require_root() { :; }; setup_logging() { :; }; as_app_user() { shift; "$@"; }
        main "$@"' _ "$W/copy/deploy/$s" --app-dir="$W/app" --backup="$b" --passphrase-file="$W/pass" --confirm-restore --no-pre-restore-backup-confirmed --unattended "$@" 2>&1 </dev/null
}
# a copy of deploy/ whose scripts can be sourced (the last "main" line of restore_admin_zip.sh removed; restore.sh guards its own)
mkdir -p "$W/copy"; cp -r "$ROOT/deploy" "$W/copy/deploy"; sed -i '/^main "\$@"$/d' "$W/copy/deploy/restore_admin_zip.sh"
for pair in "restore.sh $W/b.tar.gz.enc Decrypt" "restore_admin_zip.sh $W/b.zip Extracting"; do
    read -r s b next <<< "$pair"
    foreign; before="$(state)"; out="$(script "$s" "$b")"; rc=$?
    [[ $rc -ne 0 && "$out" == *"is not marked as this installation's own"* && "$out" != *"$next"* && "$(state)" == "$before" ]] && ok "$s: a database with other data stops it before anything" || bad "$s foreign: $(echo "$out" | tail -4)"
    out="$(script "$s" "$b" --confirm-database=own_scratch)"; [[ "$out" != *"is not marked"* && "$out" == *"$next"* ]] && ok "$s: --confirm-database goes on" || bad "$s named: $(echo "$out" | tail -4)"
    fresh; out="$(script "$s" "$b")"; [[ "$out" != *"is not marked"* && "$out" == *"$next"* ]] && ok "$s: an empty database goes on" || bad "$s empty: $(echo "$out" | tail -4)"
done

# PHP: same mark as bash, adoption only of an unmarked database
foreign
out="$(php -d mysqli.default_socket="$SOCK" -r '
    require $argv[1]; $db = new mysqli("localhost", "own", "pw", "own_scratch");
    echo (int) rivetDatabaseIsOwnOrEmpty($db, $argv[2]); rivetDatabaseAdopt($db, $argv[2]); echo (int) rivetDatabaseIsOwnOrEmpty($db, $argv[2]);
    rivetDatabaseAdopt($db, "zzzzzzzzzzzzzzzz"); echo (int) rivetDatabaseIsOwnOrEmpty($db, $argv[2]), (int) rivetDatabaseIsOwnOrEmpty($db, "zzzzzzzzzzzzzzzz");
' -- "$ROOT/deploy/lib/restore_guard.php" $ID 2>&1)"
[[ "$out" == 0110 ]] && ok "PHP: an unmarked database is adopted once, another mark is never taken over" || bad "php: $out"
out="$(gate own_scratch $ID '' 1)"; [[ "$out" == *ALLOWED* ]] && ok "the PHP and shell marks are the same" || bad "parity: $(mark) $out"
grep -q 'rivetDatabaseAdopt(' "$ROOT/scripts/update_cli.php" && ok "the update marks the existing database" || bad "update_cli does not mark"

# setup_cli.php and the wizard, from a copy of the tree without config.php
( cd "$ROOT" && tar -cf - --exclude=./vendor --exclude=./plugins --exclude=./.git --exclude=./uploads --exclude=./config.php --exclude=./backups . ) | tar -xf - -C "$W/web"
# vendor/composer is copied so the autoloader resolves to the copy; the packages are linked
mkdir "$W/web/vendor"; for e in "$ROOT"/vendor/*; do ln -s "$e" "$W/web/vendor/"; done; rm "$W/web/vendor/composer" "$W/web/vendor/autoload.php"; cp -r "$ROOT/vendor/composer" "$ROOT/vendor/autoload.php" "$W/web/vendor/"
ln -s "$ROOT/plugins" "$W/web/plugins"; mkdir -p "$W/web/uploads"
export RIVETIT_KEYFILE="$W/keys.json"
foreign; before="$(state)"
out="$( cd "$W/web/scripts" && php -d mysqli.default_socket="$SOCK" setup_cli.php --non-interactive --host=localhost --username=own --password=pw --database=own_scratch --base-url=x.test \
    --locale=en_US --timezone=UTC --currency=USD --company-name=C --country=US --user-name=N --user-email=n@x.test --user-password='a long test passphrase 1' 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"will not write into it"* && ! -e "$W/web/config.php" && "$(state)" == "$before" ]] && ok "setup_cli.php does not write into a database with other data" || bad "setup_cli: rc=$rc $(echo "$out" | grep -m3 -i "error\|warn" )"

PORT=$(( 20000 + RANDOM % 20000 ))
( cd "$W/web" && exec php -d mysqli.default_socket="$SOCK" -S 127.0.0.1:$PORT -t "$W/web" >"$W/php.log" 2>&1 ) & WPID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/setup/index.php" && break; sleep 0.2; done
C=(curl -s -m 60 -b "$W/jar" -c "$W/jar")
token() { "${C[@]}" "http://127.0.0.1:$PORT/setup/index.php?$1" | grep -o 'name="setup_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
T="$(token database)"
page="$("${C[@]}" --data-urlencode setup_csrf="$T" -d add_database=1 -d host=localhost -d database=own_scratch -d username=own -d password=pw "http://127.0.0.1:$PORT/setup/index.php")"
[[ "$page" == *"will not write into it"* && ! -e "$W/web/config.php" && "$(state)" == "$before" ]] && ok "the wizard's database step does not write into a database with other data" || bad "add_database: $(echo "$page" | head -c 300)"
# the wizard's restore, on an installation whose config.php names a database with other data
cp "$W/app/config.php" "$W/web/config.php"; printf '$mysqli = mysqli_connect($dbhost, $dbusername, $dbpassword, $database); $config_https_only = FALSE; $config_base_url = "x.test"; $repo_branch = "beta";\n' >> "$W/web/config.php"
mkdir -p "$W/z"; echo 'CREATE TABLE `keep` (`v` int);' > "$W/z/db.sql"
php -r '$z = new ZipArchive(); $z->open($argv[1], ZipArchive::CREATE); $z->addFromString("a.txt", "x"); $z->close(); $z = new ZipArchive(); $z->open($argv[2], ZipArchive::CREATE); $z->addFile($argv[3], "db.sql"); $z->addFile($argv[1], "uploads.zip"); $z->close();' -- "$W/z/uploads.zip" "$W/z/b.zip" "$W/z/db.sql"
rm -f "$W/jar"; T="$(token restore)"
wiz() { "${C[@]}" -F setup_csrf="$T" -F restore=1 -F backup_zip=@"$W/z/b.zip" "$@" "http://127.0.0.1:$PORT/setup/index.php"; }
page="$(wiz)"; [[ "$page" == *"is not marked as this installation"* && "$(state)" == "$before" ]] && ok "the wizard restore stops before anything is dropped" || bad "wizard: $(echo "$page" | head -c 300)"
page="$(wiz -F confirm_database=own_scratch)"; [[ "$page" != *"is not marked as this installation"* && -n "$page$T" ]] && ok "the wizard restore goes on when the name is typed" || bad "wizard named: $(echo "$page" | head -c 300)"
exit $fail
