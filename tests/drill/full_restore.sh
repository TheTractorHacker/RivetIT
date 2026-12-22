#!/usr/bin/env bash
# RT-GATE-HELPER (not a test run by the suite: .github/workflows/restore-drill.yml runs it as root on a throwaway runner)
# End-to-end disaster recovery: install, add data, deploy/backup.sh, destroy the server's state, install fresh, deploy/restore.sh with only the
# archive, its passphrase and the offline copy of the key file, then prove the data, files, stored secrets and sign-in came back.
# DESTRUCTIVE: drops databases and /etc/rivetit. It refuses to run anywhere but a GitHub runner.
set -euo pipefail
[ "${GITHUB_ACTIONS:-}" = "true" ] && [ "$(id -u)" -eq 0 ] || { echo "Refusing: GitHub runner, as root, only." >&2; exit 2; }
[ ! -e /etc/rivetit ] || { echo "Refusing: /etc/rivetit already exists." >&2; exit 2; }
src="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
app=/var/www/rt; off=/root/offline; mkdir -p "$off"; chmod 700 "$off"
pw='Drill-Admin-pass-1234'; dbpass="drill-$(openssl rand -hex 12)"; secret="smtp-secret-$(openssl rand -hex 8)"
step() { printf '\n===== %s\n' "$*"; }
M() { mariadb -uroot "$@"; }

install_app() {  # a fresh instance at $app with its own new database and key ring
  rm -rf "$app"; mkdir -p "$app"; cp -a "$src/." "$app/"; rm -rf "$app/.git" "$app/config.php"
  M -e "DROP DATABASE IF EXISTS drill; CREATE DATABASE drill CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; CREATE OR REPLACE USER 'drill'@'localhost' IDENTIFIED BY '$dbpass'; GRANT ALL ON drill.* TO 'drill'@'localhost'"
  ( cd "$app/scripts" && php setup_cli.php --host=localhost --username=drill --password="$dbpass" --database=drill --base-url=127.0.0.1:8765 --locale=en_US --timezone=UTC \
      --currency=USD --company-name=Drill --country="United States" --user-name="Drill Admin" --user-email=admin@example.test --user-password="$pw" --non-interactive </dev/null ) >/tmp/setup.log 2>&1 || { tail -30 /tmp/setup.log; exit 1; }
  grep -q 'config_https_only *= *FALSE' "$app/config.php" || echo '$config_https_only = FALSE;' >> "$app/config.php"
  for _ in $(seq 1 600); do out="$(cd "$app/scripts" && php update_cli.php --update_db </dev/null 2>&1)" || { echo "$out" | tail; exit 1; }; grep -q 'already at the latest' <<<"$out" && break; done
  chown -R www-data:www-data "$app/uploads"
}

snapshot() {  # $1 output prefix: per-table checksums, upload file hashes, the decrypted secret
  M -N drill -e "SELECT table_name FROM information_schema.tables WHERE table_schema='drill' AND table_type='BASE TABLE' ORDER BY 1" |
    while read -r t; do M -N drill -e "CHECKSUM TABLE \`$t\`" | awk '{sub(/^drill\./,"",$1); print $1, $2}'; done > "$1.tables"
  M -N drill -e "SELECT table_name, table_type FROM information_schema.tables WHERE table_schema='drill' ORDER BY 1; SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema='drill' ORDER BY 1; SELECT routine_name FROM information_schema.routines WHERE routine_schema='drill' ORDER BY 1" > "$1.objects"
  ( cd "$app/uploads" && find . -type f -print0 | sort -z | xargs -0 -r sha256sum ) > "$1.files"
  ( cd "$app/scripts" && php -r 'require "../config.php"; require "../functions.php"; $r = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_smtp_password FROM settings WHERE company_id = 1")); echo decryptSetting((string) $r[0]), "\n";' ) > "$1.secret"
}

step "Install the original server"
install_app
step "Add data, an upload and an encrypted setting"
M drill -e "INSERT INTO clients SET client_id = 4242, client_name = 'Drill Client \xc3\xa9\xe2\x98\x83', client_created_at = NOW();
  INSERT INTO contacts SET contact_name = 'Drill Contact', contact_email = 'c@example.test', contact_client_id = 4242, contact_created_at = NOW();
  INSERT INTO tickets SET ticket_prefix = 'T', ticket_number = 7001, ticket_subject = 'Quote \\' \\\\ ; -- drill', ticket_details = 'line one\nline two;\n/*!drill*/', ticket_status = 1, ticket_client_id = 4242, ticket_created_by = 1, ticket_created_at = NOW()"
mkdir -p "$app/uploads/tickets/drill"; head -c 200000 /dev/urandom > "$app/uploads/tickets/drill/blob.bin"; echo 'hello drill' > "$app/uploads/tickets/drill/note.txt"; chown -R www-data:www-data "$app/uploads"
( cd "$app/scripts" && DRILL_SECRET="$secret" php -r 'require "../config.php"; require "../functions.php"; $e = mysqli_real_escape_string($mysqli, encryptSetting(getenv("DRILL_SECRET"))); mysqli_query($mysqli, "UPDATE settings SET config_smtp_password = \"$e\" WHERE company_id = 1");' )
snapshot "$off/before"
[ "$(cat "$off/before.secret")" = "$secret" ] || { echo "seed secret did not round-trip"; exit 1; }

step "deploy/backup.sh"
openssl rand -hex 24 > "$off/passphrase"; chmod 600 "$off/passphrase"
"$app/deploy/backup.sh" --app-dir="$app" --passphrase-file="$off/passphrase" --no-offsite
cp -a "$app"/backups/backup-*.tar.gz.enc* "$off/"; cp -a "$app"/backups/*.settings-key "$off/" 2>/dev/null || true
cp -a /etc/rivetit/keys.json "$off/keys.json"
ls -l "$off"

step "Lose the server: database, key ring and app folder"
M -e "DROP DATABASE drill; DROP USER 'drill'@'localhost'"; rm -rf "$app" /etc/rivetit
dbpass="drill-$(openssl rand -hex 12)"

step "Install a fresh server"
install_app
step "deploy/restore.sh"
archive="$(ls "$off"/backup-*.tar.gz.enc | head -n1)"
"$app/deploy/restore.sh" --app-dir="$app" --backup="$archive" --passphrase-file="$off/passphrase" --key-file="$off/keys.json" --confirm-restore --no-pre-restore-backup-confirmed

step "Compare"
snapshot "$off/after"
rc=0
for part in objects files secret; do
  if diff "$off/before.$part" "$off/after.$part" >/dev/null; then echo "OK    $part identical ($(wc -l < "$off/before.$part") lines)"; else echo "FAIL  $part differ:"; diff "$off/before.$part" "$off/after.$part" | head -20; rc=1; fi
done
# tables a backup run or a fresh sign-in writes may differ; every other table must be byte-for-byte the same
if diff <(grep -vE '^(logs|app_logs|audit_events|audit_log|audit_chain_head|backup_runs|history) ' "$off/before.tables") <(grep -vE '^(logs|app_logs|audit_events|audit_log|audit_chain_head|backup_runs|history) ' "$off/after.tables") > "$off/tables.diff"; then
  echo "OK    all $(wc -l < "$off/before.tables") tables match (run logs excepted)"; else echo "FAIL  tables differ:"; head -30 "$off/tables.diff"; rc=1; fi

step "Sign in on the restored server"
( cd "$app" && exec php -S 127.0.0.1:8765 >/tmp/php.log 2>&1 ) & sp=$!; sleep 2
j=$(mktemp); c() { curl -s -c "$j" -b "$j" "$@"; }
tok="$(c http://127.0.0.1:8765/login.php | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//')"
where="$(c -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode email=admin@example.test --data-urlencode "password=$pw" --data-urlencode "csrf_token=$tok" --data login= http://127.0.0.1:8765/login.php)"
kill $sp
case "$where" in "302 "*agent*) echo "OK    sign-in with the original password: $where";; *) echo "FAIL  sign-in: $where"; rc=1;; esac
[ $rc -eq 0 ] && echo "FULL RESTORE: WORKS" || echo "FULL RESTORE: PROBLEMS"
exit $rc
