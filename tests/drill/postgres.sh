#!/usr/bin/env bash
# RT-GATE-HELPER. The device history in a real PostgreSQL server: the old server backs it up, a new, empty server gets it back, by every
# restore path. $1 = old | archive | zip | wizard, $2 = the kept-off-server folder.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pkill -x outbound-proxy 2>/dev/null || true
# The backups this script makes (and the one it makes fail on purpose) write alerts and notifications after the picture of the old server is taken.
runlog="${runlog%) }|notifications|recovery_alerts) "
how="${1:?old|archive|zip|wizard}"; off="${2:?folder}"; mkdir -p "$off"; chmod 700 "$off"
pgpass='rmm-drill-pass'; pgtables="$off/pg.counts"
P() { PGPASSWORD="$pgpass" psql -h 127.0.0.1 -U rmm -d rmmdrill -At -v ON_ERROR_STOP=1 "$@"; }

pg_server() {   # what an administrator prepares: a server, a role, an empty database, the PHP driver
  apt-get update -qq >/dev/null; apt-get install -y -qq postgresql postgresql-client php8.5-pgsql >/dev/null
  systemctl start postgresql; systemctl restart php8.5-fpm
  sudo -u postgres psql -qc "CREATE ROLE rmm LOGIN PASSWORD '$pgpass'"; sudo -u postgres createdb -O rmm rmmdrill
}
history_picture() {   # <file>: rows per table, and one device's history
  { P -c "SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY 1" | while read -r t; do echo "$t $(P -c "SELECT COUNT(*) FROM \"$t\"")"; done
    echo '--- device 77'; P -c "SELECT check_key, status, detail, reported_at FROM endpoint_agent_check_history WHERE device_id = 77 ORDER BY reported_at, check_key"; } > "$1"
}
rmm_ref() { python3 -I -c 'import json,sys
for p in json.load(open(sys.argv[1]))["packages"]:
    if p["name"] == "rivet/rivet-core": print(p["source"]["reference"])' "$src/composer.lock"; }
install_rmm_scripts() { "$tools/install-trusted-tooling.sh" --app-dir="$app" --rmm-from-ref="$(rmm_ref)" --yes >/dev/null; }

if [ "$how" = old ]; then
  step "install.sh, then the device history moved to PostgreSQL"
  install_server old.example.test
  pg_server
  ( cd "$app/scripts" && sudo -u www-data env PGP="$pgpass" php8.5 -r 'require "../config.php"; require "../functions.php"; require "../vendor/autoload.php"; require "../includes/event_bus.php"; require "../includes/rmm_bootstrap.php";
    $errors = rivetRmmModule($mysqli)->dataStoreSwitch()->saveConnection(["host" => "127.0.0.1", "port" => 5432, "database" => "rmmdrill", "user" => "rmm", "password" => getenv("PGP"), "sslmode" => "prefer", "schema" => "public"]);
    if ($errors) { fwrite(STDERR, implode("; ", $errors)); exit(1); }
    $r = rivetRmmModule($mysqli)->dataStoreSwitch()->switchTo("postgres", ["acknowledge_no_data_move" => true, "actor" => "drill"]);
    if (empty($r["ok"])) { fwrite(STDERR, json_encode($r)); exit(1); }' )
  P -c "INSERT INTO endpoint_agent_check_history (hist_id, device_id, check_key, status, detail, reported_at)
        SELECT g, CASE WHEN g % 3 = 0 THEN 77 ELSE 78 END, 'disk-' || (g % 5), CASE WHEN g % 7 = 0 THEN 'fail' ELSE 'ok' END, 'drill row ' || g, now() - (g || ' minutes')::interval FROM generate_series(1, 3000) g"
  P -c "INSERT INTO rmm_metric_latest (asset_id, metric_key, instance, value, sampled_at) SELECT g, 'cpu', '', g, now() FROM generate_series(1, 200) g"
  openssl rand -hex 24 > "$off/passphrase"; openssl rand -hex 24 > "$off/zip-passphrase"; chmod 600 "$off"/*passphrase
  ( cd "$app/scripts" && DRILL_ZIP="$(cat "$off/zip-passphrase")" php -r 'require "../config.php"; require "../functions.php";
    $e = mysqli_real_escape_string($mysqli, encryptSetting(getenv("DRILL_ZIP"))); mysqli_query($mysqli, "UPDATE settings SET config_backup_passphrase = \"$e\" WHERE company_id = 1");' )

  if [ -n "${DRILL_SRC:-}" ]; then   # a released or beta server: its administrator has installed the scripts
    install_rmm_scripts
  else
  step "Without its root-owned scripts a backup must fail, and say so where an administrator looks"
  if "$tools/backup.sh" --app-dir="$app" --passphrase-file="$off/passphrase" --no-offsite >/tmp/nobackup.log 2>&1; then fail "a backup was made without the PostgreSQL script"; else ok "the backup failed"; fi
  run="$(M -N "$(dbname)" -e 'SELECT run_ok, run_error FROM backup_runs ORDER BY run_id DESC LIMIT 1')"; echo "NOTE  recorded run: $(echo "$run" | cut -c1-260)"
  case "$run" in 0*PostgreSQL*) ok "the failed run is recorded with the reason";; *) fail "no clear failed run: $(tail -5 /tmp/nobackup.log)";; esac
  M -N "$(dbname)" -e "SELECT CONCAT('NOTE  notification: ', LEFT(notification, 200)) FROM notifications ORDER BY notification_id DESC LIMIT 3" || true

  step "update.sh --refresh-tooling brings the PostgreSQL scripts"
  "$tools/update.sh" --app-dir="$app" --refresh-tooling --trust-commit="$(sudo -u www-data git -C "$app" rev-parse HEAD)"
  ls /usr/local/lib/rivetit/rmm/rmm-postgres-backup.sh /usr/local/lib/rivetit/rmm/rmm-postgres-restore.sh >/dev/null && ok "both scripts are installed" || fail "scripts missing after the refresh"
  fi
  echo "NOTE  the old server runs $(sudo -u www-data git -C "$app" log -1 --oneline 2>/dev/null | cut -c1-80)"
  signin old.example.test "original server"
  snapshot "$off/before"; history_picture "$pgtables"
  step "Both kinds of backup"
  if "$tools/backup.sh" --app-dir="$app" --passphrase-file="$off/passphrase" --no-offsite; then
    cp -a "$app"/backups/backup-*.tar.gz.enc* "$off/"; cp -a "$app"/backups/*.settings-key "$off/" 2>/dev/null || true
  elif [ -n "${DRILL_SRC:-}" ]; then
    echo "NOTE  deploy/backup.sh of the $DRILL_CODE code made NO backup on this PostgreSQL server (see above); only the in-app zip is carried on"
  else fail "deploy/backup.sh failed"; fi
  # released code (before the fix) starts the script directly; this code and beta run it with bash and need no file mode
  for s in "$app"/vendor/rivet/rivet-core/scripts/rmm-postgres-{backup,restore}.sh; do
    [ "${DRILL_CODE:-}" != released ] || [ -x "$s" ] || { echo "NOTE  FOUND: ${s##*/} is not executable on a fresh install (mode $(stat -c %a "$s" 2>/dev/null || echo missing)): the in-app backup of a PostgreSQL store cannot start. Set executable here to go on."; chmod 750 "$s"; }
  done
  ( cd "$app/cron" && sudo -u www-data php8.5 -r 'require "../config.php"; require "../includes/inc_set_timezone.php"; require "../functions.php"; require "../includes/backup_cron_settings.php";
    rivetit_load_backup_cron_settings(mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM companies, settings WHERE companies.company_id = settings.company_id AND companies.company_id = 1")));
    define("FROM_POST_HANDLER", true); require "../admin/post/backup.php"; build_backup($mysqli, "manual", dirname(__DIR__) . "/backups");' )
  cp -a "$app"/backups/itflow_*.zip "$off/"
  cat "$pgtables" | head -12
  stamp_backups "$off"
  [ $rc -eq 0 ]; exit
fi

chmod 600 "$off"/*passphrase
check_backups "$off"
archive="$(ls "$off"/backup-*.tar.gz.enc 2>/dev/null | head -n1 || true)"; zip="$(ls "$off"/itflow_*.zip | head -n1)"
step "A new server with an empty PostgreSQL database"
install_server new.example.test
pg_server
compare_history() {
  history_picture /tmp/pg.after
  if diff "$pgtables" /tmp/pg.after >/tmp/pg.diff; then ok "$1: every PostgreSQL table has the same rows, and device 77's history is identical ($(grep -c . /tmp/pg.after) lines)"; else fail "$1: the history differs: $(head -5 /tmp/pg.diff | tr '\n' ' ')"; fi
}
refused_before_change() {   # <label> <command...>: without the restore script nothing at all may change
  local label="$1"; shift
  snapshot /tmp/untouched.before
  if "$@" >/tmp/refuse.log 2>&1; then fail "$label: the restore SUCCEEDED without the script"; else ok "$label: refused -> $(grep -m1 -i 'postgresql' /tmp/refuse.log | cut -c1-220)"; fi
  snapshot /tmp/untouched.after; compare /tmp/untouched.before /tmp/untouched.after "$label left the server untouched"
}
if [ "$how" = wizard ]; then
  step "The setup wizard does not leave the history out silently"
  db="$(dbname)"; dbuser="$(cd "$app" && php8.5 -r 'require "config.php"; echo $dbusername;')"; dbpass="$(cd "$app" && php8.5 -r 'require "config.php"; echo $dbpassword;')"
  M -e "DROP DATABASE \`$db\`; CREATE DATABASE \`$db\`"; rm -f "$app/config.php"
  jar="$(mktemp)"; web=(curl -sk --resolve new.example.test:443:127.0.0.1 -b "$jar" -c "$jar" -m 600)
  token() { "${web[@]}" "https://new.example.test/setup/index.php?$1" | grep -o 'name="setup_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//; s/"$//'; }
  t="$(token database)"; "${web[@]}" -o /tmp/wizard.html --data-urlencode "setup_csrf=$t" -d add_database=1 -d use_existing_keyfile=1 -d host=localhost -d "database=$db" -d "username=$dbuser" --data-urlencode "password=$dbpass" https://new.example.test/setup/index.php
  t="$(token restore)"; "${web[@]}" -o /tmp/wizard.html -F "setup_csrf=$t" -F restore=1 -F "backup_zip=@$zip;type=application/zip" --form-string "backup_passphrase=$(cat "$off/zip-passphrase")" https://new.example.test/setup/index.php
  if grep -q 'device history in PostgreSQL' /tmp/wizard.html && [ "$(M -N "$db" -e 'SELECT COUNT(*) FROM users')" = 0 ]; then ok "refused before anything changed, and says why"; else fail "wizard: $(sed 's/<[^>]*>/ /g' /tmp/wizard.html | tr -s ' \n' ' ' | cut -c1-300)"; fi
else
  if [ "$how" = archive ]; then r=("$tools/restore.sh" --app-dir="$app" --backup="$archive" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/passphrase")
  else r=("$tools/restore_admin_zip.sh" --app-dir="$app" --backup="$zip" --confirm-restore --no-pre-restore-backup-confirmed --passphrase-file="$off/zip-passphrase"); fi
  step "Without the root-owned restore script"
  refused_before_change "$how" "${r[@]}"
  step "With it"
  install_rmm_scripts
  if timed "restore" "${r[@]}"; then after_restore new.example.test; snapshot /tmp/after; compare "$off/before" /tmp/after "$how"; compare_history "$how"; signin new.example.test "$how"
  else fail "$how: the restore failed"; tail -20 /var/log/itflow-restore*.log | cut -c1-200; fi
fi
[ $rc -eq 0 ] && echo "RESTORE (postgres, $how): WORKS" || echo "RESTORE (postgres, $how): PROBLEMS"
exit $rc
