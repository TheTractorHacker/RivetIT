#!/usr/bin/env bash
# RT-GATE-HELPER (not a test run by the suite: .github/workflows/restore-drill.yml runs it as root on a throwaway runner)
# End-to-end disaster recovery for both backup formats (deploy/backup.sh + restore.sh, and the in-app Admin > Backup zip + restore_admin_zip.sh):
# install, add data, back up, destroy the server's state, install a fresh server with a different database password and address, try a wrong and a
# missing passphrase (nothing may change), restore, then prove the data, files, stored secrets and sign-in came back.
# DESTRUCTIVE: drops databases and /etc/rivetit. It refuses to run anywhere but a GitHub runner.
set -euo pipefail
[ "${GITHUB_ACTIONS:-}" = "true" ] && [ "$(id -u)" -eq 0 ] || { echo "Refusing: GitHub runner, as root, only." >&2; exit 2; }
[ ! -e /etc/rivetit ] || { echo "Refusing: /etc/rivetit already exists." >&2; exit 2; }
src="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
app=/var/www/rt; off=/root/offline; mkdir -p "$off"; chmod 700 "$off"
tools=/usr/local/lib/rivetit/deploy   # the root-owned copy of the deploy tooling, where a real install runs backup and restore from
pw='Drill-Admin-pass-1234'; dbpass="drill-$(openssl rand -hex 12)"; secret="smtp-secret-$(openssl rand -hex 8)"
step() { printf '\n===== %s\n' "$*"; }
M() { mariadb -uroot "$@"; }

install_app() {  # install_app <host:port> : a fresh instance at $app with its own new database, database password and key ring
  url="$1"; dbpass="drill-$(openssl rand -hex 12)"
  rm -rf "$app"; mkdir -p "$app"; cp -a "$src/." "$app/"; rm -rf "$app/.git" "$app/config.php"; chown -R root:root "$app"   # setup refuses files owned by someone else
  M -e "DROP DATABASE IF EXISTS drill; CREATE DATABASE drill CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; CREATE OR REPLACE USER 'drill'@'localhost' IDENTIFIED BY '$dbpass'; GRANT ALL ON drill.* TO 'drill'@'localhost'"
  ( cd "$app/scripts" && php setup_cli.php --host=localhost --username=drill --password="$dbpass" --database=drill --base-url="$url" --locale=en_US --timezone=UTC \
      --currency=USD --company-name=Drill --country="United States" --user-name="Drill Admin" --user-email=admin@example.test --user-password="$pw" --non-interactive </dev/null ) >/tmp/setup.log 2>&1 || { tail -30 /tmp/setup.log; exit 1; }
  grep -q 'config_https_only *= *FALSE' "$app/config.php" || echo '$config_https_only = FALSE;' >> "$app/config.php"
  for _ in $(seq 1 600); do out="$(cd "$app/scripts" && php update_cli.php --update_db </dev/null 2>&1)" || { echo "$out" | tail; exit 1; }; grep -q 'already at the latest' <<<"$out" && break; done
  chown -R www-data:www-data "$app/uploads"
  # as install.sh leaves it: the web user reads config.php and the key file, and the tooling runs from its root-owned copy
  chgrp www-data "$app/config.php"; chmod 640 "$app/config.php"; chgrp -R www-data /etc/rivetit; chmod 750 /etc/rivetit; chmod 640 /etc/rivetit/keys.json
  "$app/deploy/install-trusted-tooling.sh" --web-user=www-data >/tmp/tooling.log 2>&1 || { tail -20 /tmp/tooling.log; exit 1; }
}

snapshot() {  # $1 output prefix: per-table checksums, upload file hashes, the decrypted secret
  M -N drill -e "SELECT table_name FROM information_schema.tables WHERE table_schema='drill' AND table_type='BASE TABLE' ORDER BY 1" |
    while read -r t; do M -N drill -e "CHECKSUM TABLE \`$t\`" | awk '{sub(/^drill\./,"",$1); print $1, $2}'; done > "$1.tables"
  M -N drill -e "SELECT table_name, table_type FROM information_schema.tables WHERE table_schema='drill' ORDER BY 1; SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema='drill' ORDER BY 1; SELECT routine_name FROM information_schema.routines WHERE routine_schema='drill' ORDER BY 1" > "$1.objects"
  ( cd "$app/uploads" && find . -type f -print0 | sort -z | xargs -0 -r sha256sum ) > "$1.files"
  ( cd "$app/scripts" && DRILL_PW="$pw" php -r 'require "../config.php"; require "../functions.php";
    $r = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_smtp_password FROM settings WHERE company_id = 1")); echo "setting=", decryptSetting((string) $r[0]), "\n";
    $u = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_specific_encryption_ciphertext FROM users WHERE user_email = \"admin@example.test\""));
    $c = mysqli_fetch_row(mysqli_query($mysqli, "SELECT credential_password FROM credentials WHERE credential_name = \"Drill credential\""));
    $key = decryptUserSpecificKey((string) $u[0], getenv("DRILL_PW")); echo "credential=", $c ? decryptCredentialEntryWithKey((string) $c[0], $key) : "(none)", "\n";' ) > "$1.secret"
}


rc=0
fail() { echo "FAIL  $*"; rc=1; }
runlog='^(logs|app_logs|audit_events|audit_log|audit_chain_head|backup_runs|history) '

compare() {  # compare <before prefix> <after prefix> <label>
  for part in objects files secret; do
    if diff "$1.$part" "$2.$part" >/dev/null; then echo "OK    $3: $part identical ($(wc -l < "$1.$part") lines)"; else fail "$3: $part differ"; diff "$1.$part" "$2.$part" | head -20; fi
  done
  if diff <(grep -vE "$runlog" "$1.tables") <(grep -vE "$runlog" "$2.tables") >"$off/tables.diff"; then echo "OK    $3: all $(wc -l < "$1.tables") tables match (run logs excepted)"
  else fail "$3: tables differ"; head -30 "$off/tables.diff"; fi
}

refuses() {  # refuses <label> <command...> : the restore must fail, say why, and leave the target exactly as it was
  local label="$1"; shift
  snapshot "$off/untouched.before"; cfg="$(sha256sum "$app/config.php")"
  if "$@" >"$off/refuse.log" 2>&1; then fail "$label: the restore SUCCEEDED"; else echo "OK    $label: refused -> $(grep -iE 'passphrase|decrypt|error' "$off/refuse.log" | head -n1 | cut -c1-200)"; fi
  grep -qiE 'passphrase|decrypt' "$off/refuse.log" || { fail "$label: the message does not mention the passphrase"; tail -15 "$off/refuse.log"; }
  snapshot "$off/untouched.after"; compare "$off/untouched.before" "$off/untouched.after" "$label left the target untouched"
  [ "$(sha256sum "$app/config.php")" = "$cfg" ] && echo "OK    $label: config.php unchanged" || fail "$label: config.php changed"
}

signin() {  # signin <host:port> <label>
  ( cd "$app" && exec php -S "$1" >/tmp/php.log 2>&1 ) & local sp=$!; sleep 2
  local j tok where; j=$(mktemp); tok="$(curl -s -c "$j" -b "$j" "http://$1/login.php" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')"
  where="$(curl -s -c "$j" -b "$j" -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode email=admin@example.test --data-urlencode "password=$pw" --data-urlencode "csrf_token=$tok" --data login= "http://$1/login.php")"
  kill $sp; wait $sp 2>/dev/null || true
  case "$where" in "302 "*agent*) echo "OK    $2: sign-in with the original password";; *) fail "$2: sign-in: $where";; esac
}

lose_server() { M -e "DROP DATABASE drill; DROP USER 'drill'@'localhost'"; rm -rf "$app" /etc/rivetit /usr/local/lib/rivetit; }

step "Install the original server"
install_app 127.0.0.1:8765
step "Add data, an upload, an encrypted setting and a backup passphrase"
M drill --init-command="SET SESSION sql_mode=''" -e "INSERT INTO clients SET client_id = 4242, client_name = 'Drill Client é☃', client_created_at = NOW();
  INSERT INTO contacts SET contact_name = 'Drill Contact', contact_email = 'c@example.test', contact_client_id = 4242, contact_created_at = NOW();
  INSERT INTO tickets SET ticket_prefix = 'T', ticket_number = 7001, ticket_subject = 'Quote \\' \\\\ ; -- drill', ticket_details = 'line one\nline two;\n/*!drill*/', ticket_status = 1, ticket_client_id = 4242, ticket_created_by = 1, ticket_created_at = NOW()"
mkdir -p "$app/uploads/tickets/drill"; head -c 200000 /dev/urandom > "$app/uploads/tickets/drill/blob.bin"; echo 'hello drill' > "$app/uploads/tickets/drill/note.txt"; chown -R www-data:www-data "$app/uploads"
openssl rand -hex 24 > "$off/passphrase"; openssl rand -hex 24 > "$off/zip-passphrase"; openssl rand -hex 24 > "$off/wrong-passphrase"; chmod 600 "$off"/*passphrase
( cd "$app/scripts" && DRILL_SECRET="$secret" DRILL_ZIP="$(cat "$off/zip-passphrase")" php -r 'require "../config.php"; require "../functions.php";
  foreach (["config_smtp_password" => getenv("DRILL_SECRET"), "config_backup_passphrase" => getenv("DRILL_ZIP")] as $col => $v) { $e = mysqli_real_escape_string($mysqli, encryptSetting($v)); mysqli_query($mysqli, "UPDATE settings SET $col = \"$e\" WHERE company_id = 1"); }
  $p = mysqli_real_escape_string($mysqli, encryptCredentialEntryWithKey("vault-" . getenv("DRILL_SECRET"), getCanonicalVaultKey($mysqli)));
  mysqli_query($mysqli, "SET SESSION sql_mode = \"\""); if (!mysqli_query($mysqli, "INSERT INTO credentials SET credential_name = \"Drill credential\", credential_password = \"$p\", credential_client_id = 4242, credential_created_at = NOW()")) { fwrite(STDERR, mysqli_error($mysqli)); exit(1); }' )
snapshot "$off/before"
[ "$(cat "$off/before.secret")" = "$(printf 'setting=%s\ncredential=vault-%s' "$secret" "$secret")" ] || { echo "seeded secrets did not round-trip"; cat "$off/before.secret"; exit 1; }

step "Back up: deploy/backup.sh"
"$tools/backup.sh" --app-dir="$app" --passphrase-file="$off/passphrase" --no-offsite
cp -a "$app"/backups/backup-*.tar.gz.enc* "$off/"; cp -a "$app"/backups/*.settings-key "$off/" 2>/dev/null || true
step "Back up: in-app zip (the code behind Admin > Backup)"
mkdir -p "$app/backups"
( cd "$app/cron" && php -r 'require "../config.php"; require "../includes/inc_set_timezone.php"; require "../functions.php"; require "../includes/backup_cron_settings.php";
  rivetit_load_backup_cron_settings(mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM companies, settings WHERE companies.company_id = settings.company_id AND companies.company_id = 1")));
  define("FROM_POST_HANDLER", true); require "../admin/post/backup.php"; build_backup($mysqli, "manual", dirname(__DIR__) . "/backups");' )
cp -a "$app"/backups/itflow_*.zip "$off/"
cp -a /etc/rivetit/keys.json "$off/keys.json"
ls -l "$off"
archive="$(ls "$off"/backup-*.tar.gz.enc | head -n1)"; zip="$(ls "$off"/itflow_*.zip | head -n1)"

step "A. deploy/backup.sh archive onto a new server"
lose_server; install_app 127.0.0.1:8876
a=("$tools/restore.sh" --app-dir="$app" --backup="$archive" --key-file="$off/keys.json" --confirm-restore --no-pre-restore-backup-confirmed)
refuses "A wrong passphrase" "${a[@]}" --passphrase-file="$off/wrong-passphrase"
refuses "A lost passphrase (none given)" "${a[@]}"
if "${a[@]}" --passphrase-file="$off/passphrase"; then snapshot "$off/after-a"; compare "$off/before" "$off/after-a" "A"; signin 127.0.0.1:8876 A; else fail "A: restore.sh failed"; fi

step "B. in-app zip onto a new server"
lose_server; install_app 127.0.0.1:8987
b=("$tools/restore_admin_zip.sh" --app-dir="$app" --backup="$zip" --confirm-restore --no-pre-restore-backup-confirmed)
refuses "B wrong passphrase" "${b[@]}" --key-file="$off/keys.json" --passphrase-file="$off/wrong-passphrase"
refuses "B lost passphrase (none given)" "${b[@]}" --key-file="$off/keys.json"
if "${b[@]}" --key-file="$off/keys.json" --passphrase-file="$off/zip-passphrase"; then snapshot "$off/after-b"; compare "$off/before" "$off/after-b" "B"; signin 127.0.0.1:8987 B; else fail "B: restore_admin_zip.sh failed"; fi

step "C. in-app zip and passphrase only (no copy of the key file): what comes back"
lose_server; install_app 127.0.0.1:8998
if "$tools/restore_admin_zip.sh" --app-dir="$app" --backup="$zip" --passphrase-file="$off/zip-passphrase" --confirm-restore --no-pre-restore-backup-confirmed >"$off/c.log" 2>&1; then
  if snapshot "$off/after-c" 2>/dev/null && diff -q "$off/before.secret" "$off/after-c.secret" >/dev/null; then echo "NOTE  C: restored, and stored secrets are readable without a key file copy"
  else echo "NOTE  C: data restored, but stored secrets are NOT readable without the key file copy"; grep -iE 'key' "$off/c.log" | head -5; fi
  signin 127.0.0.1:8998 C
else echo "NOTE  C: restore refused without a key file: $(grep -iE 'error|key' "$off/c.log" | head -n1)"; fi

[ $rc -eq 0 ] && echo "FULL RESTORE: WORKS" || echo "FULL RESTORE: PROBLEMS"
exit $rc
