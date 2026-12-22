#!/usr/bin/env bash
# RT-GATE-HELPER. A new, empty server and only what was kept off the old one ($1). $2 says how it is restored:
#   script-archive | script-zip : install.sh, then deploy/restore.sh | restore_admin_zip.sh with the key file (docs/KEY_MANAGEMENT.md), after
#                                 trying a wrong and a missing passphrase, which must change nothing;
#   one-command                 : install.sh --restore-from=<zip> --restore-passphrase-file=..., which takes no key file;
#   wizard-zip                  : install.sh, then the setup wizard: its database step on an empty database, then the upload of the zip.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pkill -x outbound-proxy 2>/dev/null || true   # a GitHub-runner process that can hold port 443 and stop nginx from binding it
off="${1:?kept-off-server folder}"; how="${2:?script-archive|script-zip|one-command|wizard-zip}"
chmod 600 "$off"/*passphrase
check_backups "$off"
archive="$(ls "$off"/backup-*.tar.gz.enc | head -n1)"; zip="$(ls "$off"/itflow_*.zip | head -n1)"

kf=(); if [ -f "$off/keys.json" ]; then kf=(--key-file="$off/keys.json"); fi

refuses() {  # refuses <label> <command...>: fails, says why, and leaves the target exactly as it was
  local label="$1"; shift
  snapshot /tmp/untouched.before; local cfg; cfg="$(sha256sum "$app/config.php")"
  if "$@" >/tmp/refuse.log 2>&1; then fail "$label: the restore SUCCEEDED"; else ok "$label: refused -> $(grep -iE 'passphrase|decrypt' /tmp/refuse.log | head -n1 | cut -c1-200)"; fi
  grep -qiE 'passphrase|decrypt' /tmp/refuse.log || { fail "$label: the message does not mention the passphrase"; tail -15 /tmp/refuse.log; }
  snapshot /tmp/untouched.after; compare /tmp/untouched.before /tmp/untouched.after "$label left the server untouched"
  [ "$(sha256sum "$app/config.php")" = "$cfg" ] && ok "$label: config.php unchanged" || fail "$label: config.php changed"
}

if [ "$how" = same-db-name ]; then
  # The workaround for today's released scripts: a new server whose database name and user equal the old server's.
  step "Where the old names can be read when the old server is gone"
  echo "NOTE  archive file name: $(basename "$archive")"
  echo "NOTE  in-app zip, first definer: $(unzip -p "$zip" db.sql 2>/dev/null | grep -m1 -o 'DEFINER=[^ ]*' || echo '(db.sql not readable without the passphrase)')"
  step "install.sh on the new server with the old database name"
  old=old_example_test
  install_server new.example.test --db-name="$old"
  step "Restore with deploy/restore.sh"
  if timed "restore.sh" "$tools/restore.sh" --app-dir="$app" --backup="$archive" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/passphrase"; then
    snapshot /tmp/after; compare "$off/before" /tmp/after "same db name, restore.sh"; signin new.example.test "same db name, restore.sh"
  else fail "same db name: restore.sh failed"; fi
  step "Restore the in-app zip with deploy/restore_admin_zip.sh"
  if timed "restore_admin_zip.sh" "$tools/restore_admin_zip.sh" --app-dir="$app" --backup="$zip" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/zip-passphrase"; then
    snapshot /tmp/after2; compare "$off/before" /tmp/after2 "same db name, zip"; signin new.example.test "same db name, zip"
  else fail "same db name: restore_admin_zip.sh failed"; fi
elif [ "$how" = zip-other-name ]; then
  # Does an in-app zip from the released code restore onto a server whose database has another name?
  step "install.sh on the new server, database named after its own domain"
  install_server new.example.test
  snapshot /tmp/untouched.before
  if timed "restore_admin_zip.sh" "$tools/restore_admin_zip.sh" --app-dir="$app" --backup="$zip" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/zip-passphrase" 2>&1 | tee /tmp/zip.log; [ "${PIPESTATUS[0]}" = 0 ]; then
    snapshot /tmp/after; compare "$off/before" /tmp/after "zip, other name"; signin new.example.test "zip, other name"
  elif [ "${DRILL_CODE:-}" = released ] && grep -q "REFUSED: .*DEFINER" /tmp/zip.log; then
    # a known limit of the released tools: record it, and require that nothing was changed
    echo "NOTE  FOUND: the released restore_admin_zip.sh does not restore onto a server whose database has another name. Use the same database name, or deploy/restore.sh of a later release."
    snapshot /tmp/untouched.after; compare /tmp/untouched.before /tmp/untouched.after "the refusal left the server untouched"
  else fail "zip, other name: restore_admin_zip.sh refused or failed"; fi
elif [ "$how" = different-db-user ]; then
  step "install.sh with the old database name, then the old database USER by hand"
  DRILL_DBUSER= install_server new.example.test --db-name=old_example_test
  use_db_user legacy_app
  M -e "GRANT CREATE VIEW, SHOW VIEW ON old_example_test.* TO 'legacy_app'@'localhost'"; echo "COMMAND: mariadb -e \"GRANT CREATE VIEW, SHOW VIEW ON old_example_test.* TO 'legacy_app'@'localhost'\""
  if timed "restore.sh" "$tools/restore.sh" --app-dir="$app" --backup="$archive" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/passphrase"; then
    snapshot /tmp/after; compare "$off/before" /tmp/after "different db user"; signin new.example.test "different db user"
  else fail "different db user: restore.sh refused or failed"; fi
elif [ "$how" = newer-backup ]; then
  # A backup from a NEWER release restored onto older code (beta backup, production install) must be refused before anything changes.
  step "install.sh: a new server whose code is older than the backup"
  install_server new.example.test
  sed -i 's/\("LATEST_DATABASE_VERSION", "\)[0-9.]*"/\12.6.100"/' "$app/includes/database_version.php"
  grep LATEST_DATABASE_VERSION "$app/includes/database_version.php"
  refuses_version() {  # <label> <command...>
    local label="$1"; shift; snapshot /tmp/untouched.before; local cfg; cfg="$(sha256sum "$app/config.php")"
    if "$@" >/tmp/refuse.log 2>&1; then fail "$label: a newer backup was RESTORED over older code"; else ok "$label: refused -> $(grep -iE 'newer|version' /tmp/refuse.log | head -n1 | cut -c1-200)"; fi
    grep -qiE 'newer' /tmp/refuse.log || fail "$label: the message does not say the backup is newer"
    snapshot /tmp/untouched.after; compare /tmp/untouched.before /tmp/untouched.after "$label left the server untouched"
    [ "$(sha256sum "$app/config.php")" = "$cfg" ] && ok "$label: config.php unchanged" || fail "$label: config.php changed"
  }
  refuses_version "restore_admin_zip.sh" "$tools/restore_admin_zip.sh" --app-dir="$app" --backup="$zip" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/zip-passphrase"
  refuses_version "restore.sh" "$tools/restore.sh" --app-dir="$app" --backup="$archive" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/passphrase"
elif [ "$how" = wizard-zip ]; then
  step "install.sh, then back to an empty database without config.php, as before the setup wizard"
  install_server new.example.test
  db="$(dbname)"
  dbuser="$(cd "$app" && php8.5 -r 'require "config.php"; echo $dbusername;')"; dbpass="$(cd "$app" && php8.5 -r 'require "config.php"; echo $dbpassword;')"
  M -e "DROP DATABASE \`$db\`; CREATE DATABASE \`$db\`"; rm -f "$app/config.php"; rm -rf "$app"/uploads/*
  if [ -f "$off/keys.json" ]; then install -o root -g www-data -m 0640 "$off/keys.json" /etc/rivetit/keys.json; fi
  jar="$(mktemp)"; web=(curl -sk --resolve new.example.test:443:127.0.0.1 -b "$jar" -c "$jar" -m 600)
  token() { "${web[@]}" "https://new.example.test/setup/index.php?$1" | grep -o 'name="setup_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
  step "The wizard's database step"
  t="$(token database)"
  "${web[@]}" -o /tmp/wizard.html -w 'NOTE  database step: HTTP %{http_code} %{redirect_url}\n' --data-urlencode "setup_csrf=$t" -d add_database=1 -d use_existing_keyfile=1 -d host=localhost -d "database=$db" -d "username=$dbuser" --data-urlencode "password=$dbpass" https://new.example.test/setup/index.php
  [ -f "$app/config.php" ] && ok "the wizard wrote config.php" || fail "the wizard's database step: $(sed 's/<[^>]*>/ /g' /tmp/wizard.html | tr -s ' \n' ' ' | cut -c1-300)"
  mark="$(M -N -e "SELECT schema_comment FROM information_schema.schemata WHERE schema_name='$db'")"
  case "$mark" in rivetit:*) ok "the database step marked the database";; *) fail "the database step left no mark ('$mark'): $(sed 's/<[^>]*>/ /g' /tmp/wizard.html | tr -s ' \n' ' ' | cut -c1-300)"; tail -5 /var/log/nginx/*error.log /var/log/php8.5-fpm.log 2>/dev/null | cut -c1-300;; esac
  step "Restore through the wizard"
  sleep 3   # the server's PHP may serve the files it had before config.php was written for up to 2 s (opcache.revalidate_freq)
  t="$(token restore)"
  where="$("${web[@]}" -o /tmp/wizard.html -w '%{http_code} %{redirect_url}' -F "setup_csrf=$t" -F restore=1 -F "backup_zip=@$zip;type=application/zip" --form-string "backup_passphrase=$(cat "$off/zip-passphrase")" https://new.example.test/setup/index.php || true)"
  case "$where" in 302*login*) after_restore new.example.test; snapshot /tmp/after; compare "$off/before" /tmp/after "wizard"; signin new.example.test "wizard";;
    *) fail "wizard: nothing restored ($where): $(sed 's/<[^>]*>/ /g' /tmp/wizard.html | tr -s ' \n' ' ' | cut -c1-300)";; esac
elif [ "$how" = one-command ]; then
  step "install.sh --restore-from (in-app zip)"
  if install_server new.example.test --restore-from="$zip" --restore-passphrase-file="$off/zip-passphrase"; then
    after_restore new.example.test; snapshot /tmp/after; compare "$off/before" /tmp/after "one command"; signin new.example.test "one command"
  else fail "one command: install.sh --restore-from failed"; fi
else
  step "install.sh: a new, empty server"
  install_server new.example.test
  if [ "$how" = script-archive ]; then
    r=("$tools/restore.sh" --app-dir="$app" --backup="$archive" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed); good="$off/passphrase"
  else
    r=("$tools/restore_admin_zip.sh" --app-dir="$app" --backup="$zip" "${kf[@]}" --confirm-restore --no-pre-restore-backup-confirmed); good="$off/zip-passphrase"
  fi
  step "A wrong and a missing passphrase"
  refuses "wrong passphrase" "${r[@]}" --passphrase-file="$off/wrong-passphrase"
  refuses "lost passphrase (none given)" "${r[@]}"
  step "Restore"
  if timed "restore" "${r[@]}" --passphrase-file="$good"; then after_restore new.example.test; snapshot /tmp/after; compare "$off/before" /tmp/after "$how"; signin new.example.test "$how"
  else fail "$how: the restore failed"; fi
fi
[ $rc -eq 0 ] && echo "RESTORE ($how): WORKS" || echo "RESTORE ($how): PROBLEMS"
exit $rc
