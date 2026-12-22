#!/usr/bin/env bash
# RT-GATE-HELPER. The old server: install it with install.sh, add data, take both kinds of backup, and leave what a careful administrator
# keeps off the server (archives, passphrases, key file) plus a "before" picture in $1.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pkill -x outbound-proxy 2>/dev/null || true
off="${1:?output folder}"; mkdir -p "$off"; chmod 700 "$off"
secret="smtp-secret-$(openssl rand -hex 8)"

step "install.sh: the original server"
install_server old.example.test
echo "NOTE  views on this server: $(M -N "$(dbname)" -e 'SELECT COUNT(*) FROM information_schema.views WHERE table_schema=DATABASE()')"
step "Add data, an upload, an encrypted setting, a vault credential and a backup passphrase"
db="$(dbname)" || true
[ -n "$db" ] || { echo "could not read the database name from config.php"; command -v php php8.5; php -v; exit 1; }
echo "database: $db"
M "$db" --init-command="SET SESSION sql_mode=''" -e "INSERT INTO clients SET client_id = 4242, client_name = 'Drill Client é☃', client_created_at = NOW();
  INSERT INTO contacts SET contact_name = 'Drill Contact', contact_email = 'c@example.test', contact_client_id = 4242, contact_created_at = NOW();
  INSERT INTO tickets SET ticket_prefix = 'T', ticket_number = 7001, ticket_subject = 'Quote \\' \\\\ ; -- drill', ticket_details = 'line one\nline two;\n/*!drill*/', ticket_status = 1, ticket_client_id = 4242, ticket_created_by = 1, ticket_created_at = NOW()"
mkdir -p "$app/uploads/tickets/drill"; head -c 200000 /dev/urandom > "$app/uploads/tickets/drill/blob.bin"; echo 'hello drill' > "$app/uploads/tickets/drill/note.txt"; chown -R www-data:www-data "$app/uploads"
openssl rand -hex 24 > "$off/passphrase"; openssl rand -hex 24 > "$off/zip-passphrase"; openssl rand -hex 24 > "$off/wrong-passphrase"; chmod 600 "$off"/*passphrase
( cd "$app/scripts" && DRILL_SECRET="$secret" DRILL_ZIP="$(cat "$off/zip-passphrase")" php -r 'require "../config.php"; require "../functions.php";
  foreach (["config_smtp_password" => getenv("DRILL_SECRET"), "config_backup_passphrase" => getenv("DRILL_ZIP")] as $col => $v) { $e = mysqli_real_escape_string($mysqli, encryptSetting($v)); mysqli_query($mysqli, "UPDATE settings SET $col = \"$e\" WHERE company_id = 1"); }
  $p = mysqli_real_escape_string($mysqli, encryptCredentialEntryWithKey("vault-" . getenv("DRILL_SECRET"), getCanonicalVaultKey($mysqli)));
  mysqli_query($mysqli, "SET SESSION sql_mode = \"\""); if (!mysqli_query($mysqli, "INSERT INTO credentials SET credential_name = \"Drill credential\", credential_password = \"$p\", credential_client_id = 4242, credential_created_at = NOW()")) { fwrite(STDERR, mysqli_error($mysqli)); exit(1); }' )
# sign in first: signing in writes to the database, and the "before" picture must be what the backups hold
signin old.example.test "original server"
snapshot "$off/before"
[ "$(cat "$off/before.secret")" = "$(printf 'setting=%s\ncredential=vault-%s' "$secret" "$secret")" ] || { echo "seeded secrets did not round-trip"; cat "$off/before.secret"; exit 1; }
[ -s "$off/before.files" ] || { echo "no uploads in the before picture"; exit 1; }

step "deploy/backup.sh (from the trusted copy install.sh made)"
"$tools/backup.sh" --app-dir="$app" --passphrase-file="$off/passphrase" --no-offsite
cp -a "$app"/backups/backup-*.tar.gz.enc* "$off/"; cp -a "$app"/backups/*.settings-key "$off/" 2>/dev/null || true
step "In-app zip (the code behind Admin > Backup)"
( cd "$app/cron" && sudo -u www-data php8.5 -r 'require "../config.php"; require "../includes/inc_set_timezone.php"; require "../functions.php"; require "../includes/backup_cron_settings.php";
  rivetit_load_backup_cron_settings(mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM companies, settings WHERE companies.company_id = settings.company_id AND companies.company_id = 1")));
  define("FROM_POST_HANDLER", true); require "../admin/post/backup.php"; build_backup($mysqli, "manual", dirname(__DIR__) . "/backups");' )
cp -a "$app"/backups/itflow_*.zip "$off/"
# install.sh does not create a key file; an administrator may have (docs/KEY_MANAGEMENT.md). Keep a copy when there is one.
if [ -f /etc/rivetit/keys.json ]; then cp -a /etc/rivetit/keys.json "$off/keys.json"; echo "NOTE  a key file exists and was kept off the server"; else echo "NOTE  install.sh left no /etc/rivetit/keys.json: there is no key file to keep"; fi
stamp_backups "$off"
ls -l "$off"
[ $rc -eq 0 ]
