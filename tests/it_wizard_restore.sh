#!/usr/bin/env bash
# The setup wizard end to end, over HTTP: an install is backed up with the app's own backup, then a new, empty database goes through the
# database step and the upload of that zip. PRIVATE MariaDB only (own datadir under /tmp). Run: bash tests/it_wizard_restore.sh
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null || { echo "SKIP: needs mariadbd and mariadb-install-db on PATH"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user"; exit 77; }
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
W="$(mktemp -d /tmp/itwz.XXXXXX)"; chmod 700 "$W"
trap '[[ -n "${WPID:-}" ]] && kill $WPID; [[ -n "${SPID:-}" ]] && { kill $SPID; wait $SPID; }; rm -rf "$W"' EXIT
mkdir -p "$W/data" "$W/run" "$W/tmp" "$W/web" "$W/bk"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/i.log" 2>&1 || exit 2
S="$W/run/s.sock"; mariadbd --no-defaults --datadir="$W/data" --socket="$S" --skip-networking --log-error="$W/run/e.log" >/dev/null 2>&1 & SPID=$!
R="mariadb --no-defaults -S $S -uroot -N -r"; for _ in $(seq 120); do $R -e 'select 1' >/dev/null 2>&1 && break; sleep 0.5; done
$R -e "CREATE DATABASE wz_scratch; CREATE USER wz@localhost IDENTIFIED BY 'pw'; GRANT ALL ON wz_scratch.* TO wz@localhost"
( cd "$ROOT" && tar -cf - --exclude=./vendor --exclude=./plugins --exclude=./.git --exclude=./uploads --exclude=./config.php --exclude=./backups . ) | tar -xf - -C "$W/web"
# vendor/composer is copied so the autoloader resolves to the copy; the packages are linked
mkdir "$W/web/vendor" "$W/web/uploads" "$W/web/uploads/clients"; for e in "$ROOT"/vendor/*; do ln -s "$e" "$W/web/vendor/"; done
rm "$W/web/vendor/composer" "$W/web/vendor/autoload.php"; cp -r "$ROOT/vendor/composer" "$ROOT/vendor/autoload.php" "$W/web/vendor/"; ln -s "$ROOT/plugins" "$W/web/plugins"
export RIVETIT_KEYFILE="$W/keys.json" RIVETIT_REDIS_PORT=1
P=(php -d mysqli.default_socket="$S")
( cd "$W/web/scripts" && "${P[@]}" setup_cli.php --non-interactive --host=localhost --username=wz --password=pw --database=wz_scratch --base-url=x.test --locale=en_US --timezone=UTC --currency=USD --company-name=C --country=US --user-name=N --user-email=n@x.test --user-password='a long test passphrase 1' >"$W/setup.log" 2>&1 ) || { tail -5 "$W/setup.log"; exit 1; }
echo 'attached file' > "$W/web/uploads/clients/note.txt"; echo 'echo hi' > "$W/web/uploads/clients/run.ps1"
# files of a type the restore does not put back without being told to
echo 'echo no' > "$W/web/uploads/clients/run.sh"; echo '<p>page</p>' > "$W/web/uploads/clients/page.html"; mkdir -p "$W/web/uploads/kb/1"; echo 'article file' > "$W/web/uploads/kb/1/a.txt"; $R wz_scratch -e "UPDATE companies SET company_name='Wizard Drill Co'"
( cd "$W/web/admin" && "${P[@]}" -r 'define("FROM_POST_HANDLER", true); $_SERVER["DOCUMENT_ROOT"]=dirname(__DIR__); require "../config.php"; require "../functions.php"; require "../vendor/autoload.php"; require "post/backup.php"; $GLOBALS["config_backup_passphrase"]="wizard drill passphrase 1";
  $r = build_backup($mysqli, "manual", $argv[1]); echo json_encode($r), "\n";' -- "$W/bk" ) 2>&1 | tail -3
zip="$(ls "$W"/bk/*.zip | head -1)"; [[ -f "$zip" ]] || { echo "FAIL no backup zip"; exit 1; }
key="$(grep 'config_settings_enc_key' "$W/web/config.php" | tail -1)"
want="$($R -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='wz_scratch'")"
$R -e "DROP DATABASE wz_scratch; CREATE DATABASE wz_scratch"; rm "$W/web/uploads/clients/note.txt" "$W/web/config.php"; rm -f "$W/keys.json"
PORT=$((20000 + RANDOM % 20000)); ( cd "$W/web" && exec "${P[@]}" -d upload_max_filesize=64M -d post_max_size=64M -S 127.0.0.1:$PORT -t "$W/web" >"$W/php.log" 2>&1 ) & WPID=$!
for _ in $(seq 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/setup/index.php" && break; sleep 0.3; done
C=(curl -s -m 300 -b "$W/jar" -c "$W/jar")
T="$("${C[@]}" "http://127.0.0.1:$PORT/setup/index.php?database" | grep -o 'name="setup_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')"
echo "add_database HTTP $("${C[@]}" -o "$W/page0" -m 600 -w '%{http_code}' --data-urlencode setup_csrf="$T" -d add_database=1 -d host=localhost -d database=wz_scratch -d username=wz -d password=pw "http://127.0.0.1:$PORT/setup/index.php")"
echo "mark: $($R -e "SELECT schema_comment FROM information_schema.schemata WHERE schema_name='wz_scratch'")"; echo '$config_https_only = FALSE;' >> "$W/web/config.php"
T="$("${C[@]}" "http://127.0.0.1:$PORT/setup/index.php?restore" | grep -o 'name="setup_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')"
# the server's own guard files, one of them as a git checkout has it
mkdir -p "$W/web/uploads/clients" "$W/web/uploads/users"; printf '# own rules\n' > "$W/web/uploads/.htaccess"; printf '\n' > "$W/web/uploads/users/index.php"
send() { "${C[@]}" -o "$W/page" -D "$W/head" -w '%{http_code}' -F setup_csrf="$T" -F restore=1 -F backup_passphrase="wizard drill passphrase 1" -F backup_zip=@"$zip" "$@" "http://127.0.0.1:$PORT/setup/index.php"; }
said() { sed 's/<li>/ | /g; s/<[^>]*>/ /g' "$W/page" | tr -s ' \n' ' ' | head -c 3000; }
rows() { $R wz_scratch -e 'SELECT COUNT(*) FROM companies'; }
send >/dev/null
[[ "$(said)" == *"Nothing was restored"*"clients/page.html"* && "$(said)" == *"clients/run.sh"* && "$(said)" != *"clients/run.ps1"* && "$(rows)" == 0 && ! -e "$W/web/uploads/clients/note.txt" ]] \
    && ok "files of a type that is not restored are named and nothing changes" || bad "first send: $(said)"
chmod 555 "$W/web/uploads/clients"; send -F skip_blocked_files=1 >/dev/null; chmod 755 "$W/web/uploads/clients"
[[ "$(said)" == *"Nothing was restored"*"cannot write"* && "$(rows)" == 0 ]] && ok "an uploads folder that cannot be written is refused before anything changes" || bad "unwritable: $(said)"
code="$(send -F skip_blocked_files=1)"
[[ "$code" == 200 && "$(said)" == *"Backup restored"*"Not put back into uploads"*"clients/run.sh"*"Continue to sign in"* ]] \
    && ok "restored, and the files left out are listed on a page of their own" || bad "HTTP $code $(said)"
[[ -f "$W/web/uploads/clients/run.ps1" && ! -e "$W/web/uploads/clients/run.sh" && ! -e "$W/web/uploads/clients/page.html" ]] && ok "what the app accepts is back, the rest is not" || bad "files: $(ls "$W/web/uploads/clients")"
[[ "$(cat "$W/web/uploads/.htaccess")" == '# own rules' && "$(wc -c < "$W/web/uploads/users/index.php")" == 1 ]] && ok "the server's own guard files are as they were" || bad "guards changed"
got="$($R -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='wz_scratch'")"
[[ "$got" == "$want" && "$($R wz_scratch -e 'SELECT company_name FROM companies')" == "Wizard Drill Co" ]] && ok "tables and data are back ($got)" || bad "tables $want -> $got"
[[ "$(cat "$W/web/uploads/clients/note.txt" 2>/dev/null)" == "attached file" ]] && ok "uploads are back" || bad "uploads missing"

# a copy that fails after the database is in: the copy of the wizard under test cannot write clients/note.txt
sed -i "s/=> @copy(\$from, \$to);/=> basename(\$to) !== 'note.txt' \&\& @copy(\$from, \$to);/" "$W/web/setup/setup_functions.php"
mark="$($R -e "SELECT schema_comment FROM information_schema.schemata WHERE schema_name='wz_scratch'")"
$R -e "DROP DATABASE wz_scratch; CREATE DATABASE wz_scratch COMMENT '$mark'"; $R wz_scratch < "$W/web/db.sql"
sed -i '/config_enable_setup/d; /config_settings_enc_key/d' "$W/web/config.php"; echo "\$config_settings_enc_key = '$(printf '0%.0s' {1..64})';" >> "$W/web/config.php"
rm -rf "$W/web/uploads/kb" "$W/web/uploads/clients/note.txt" "$W/jar"
T="$("${C[@]}" "http://127.0.0.1:$PORT/setup/index.php?restore" | grep -o 'name="setup_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')"
code="$(send -F skip_blocked_files=1)"
[[ "$code" == 200 && "$(said)" == *"The database was restored, these files were not"*"uploads/clients/note.txt"*"rm /root/backup.pass"* && "$(said)" != *"$W/web/deploy"* ]] \
    && ok "a failed copy: the page names the file and how to finish" || bad "failed copy: HTTP $code $(said)"
[[ "$($R wz_scratch -e 'SELECT company_name FROM companies')" == "Wizard Drill Co" && "$(grep config_settings_enc_key "$W/web/config.php" | tail -1)" == "$key" ]] \
    && grep -q 'config_enable_setup = 0' "$W/web/config.php" && ok "the database, the settings key and the setup flag are in place" || bad "state after failed copy"
grep -q 'Require all denied' "$W/web/uploads/kb/.htaccess" && grep -q 'Require all denied' "$W/web/uploads/kb/1/.htaccess" && ok "the knowledge base folder denies direct access" || bad "kb guard"
[[ "$("${C[@]}" -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/login.php")" == 200 ]] && ok "the sign-in page answers" || bad "sign-in page"

# the command the page gives: deploy/restore_admin_zip.sh from the same zip (only its root-only steps are stood in for)
cp -a "$W/web/deploy" "$W/tool"; sed -i '$d' "$W/tool/restore_admin_zip.sh"; mkdir "$W/bin"
printf '#!/bin/bash\ncase "$1" in\n  --defaults-file=*) if grep -q "^socket" "${1#*=}"; then exec mariadb "$@"; fi ;&\n  --defaults-extra-file=*) f="$1"; shift; exec mariadb "$f" --socket="%s" "$@" ;;\n  --help) exec mariadb --help ;;\n  *) exec mariadb --no-defaults --socket="%s" -uroot "$@" ;;\nesac\n' "$S" "$S" > "$W/bin/mysql"; chmod 755 "$W/bin/mysql"
printf 'wizard drill passphrase 1' > "$W/pass"; chmod 600 "$W/pass"
mkdir "$W/ini"; printf 'mysqli.default_socket=%s\n' "$S" > "$W/ini/zz.ini"
o="$(PATH="$W/bin:$PATH" PHP_INI_SCAN_DIR=":$W/ini" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W" bash -c 'source "$1/tool/restore_admin_zip.sh"; require_root() { :; }; setup_logging() { :; }; as_app_user() { shift; "$@"; }; LOG_FILE="$1/finish.log"
    main --app-dir="$1/web" --backup="$2" --passphrase-file="$1/pass" --confirm-restore --no-pre-restore-backup-confirmed' _ "$W" "$zip" 2>&1)"; rc=$?
[[ $rc -eq 0 && "$(cat "$W/web/uploads/clients/note.txt" 2>/dev/null)" == "attached file" && -f "$W/web/uploads/kb/1/a.txt" ]] \
    && grep -q 'Require all denied' "$W/web/uploads/kb/.htaccess" && ok "restore_admin_zip.sh puts the files back from the same zip" || bad "finish: rc=$rc $(tail -8 <<< "$o")"
kept="$(ls "$W"/finish-kept/*/uploads.htaccess 2>/dev/null | head -1)"
[[ -n "$kept" && "$(cat "$kept")" == '# own rules' && "$(stat -c %a "$kept")" == 600 && "$o" == *"customised"*"$kept"* ]] \
    && ok "a replaced uploads/.htaccess is kept outside the web folder and named at the end" || bad "kept htaccess: $kept $(tail -6 <<< "$o")"
exit $fail
