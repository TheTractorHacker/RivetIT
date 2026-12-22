# RT-GATE-HELPER (sourced by tests/drill/*.sh): the pieces both halves of the restore drill share. GitHub runner, as root, only.
[ "${GITHUB_ACTIONS:-}" = "true" ] && [ "$(id -u)" -eq 0 ] || { echo "Refusing: GitHub runner, as root, only." >&2; exit 2; }
# DRILL_SRC=<checkout>: the code installed on this server (the released one, or beta) instead of the code under test
src="${DRILL_SRC:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
app=/var/www/rt
tools=/usr/local/lib/rivetit/deploy           # where install.sh puts the root-owned copy of backup.sh and restore*.sh
pw='Drill-Admin-pass-1234'                    # a throwaway server's admin password; nothing here is a real secret
rc=0
runlog='^(logs|app_logs|audit_events|audit_log|audit_chain_head|backup_runs|history) '
step() { printf '\n===== %s\n' "$*"; }
ok() { echo "OK    $*"; }
fail() { echo "FAIL  $*"; rc=1; }
M() { mariadb -uroot "$@"; }
# The app runs on the PHP install.sh put in place (8.5), not whatever "php" a GitHub runner ships with.
php() { local bin; bin="$(command -v php8.5 || type -P php)"; "$bin" -d display_errors=stderr -d error_reporting=E_ERROR "$@"; }
set -E; trap 'echo "FAILED (exit $?) at ${BASH_SOURCE[0]##*/}:$LINENO: ${BASH_COMMAND%%$'"'"'\n'"'"'*}" >&2' ERR

install_server() {  # install_server <domain> [extra install.sh flags]: the real installer, unattended
  local domain="$1"; shift
  timed "install.sh" "$src/deploy/install.sh" --domain="$domain" --app-dir="$app" --skip-tls --skip-firewall --no-build-host --non-interactive \
    --admin-name="Drill Admin" --admin-email=admin@example.test --admin-password="$pw" --locale=en_US --timezone=UTC --currency=USD \
    --company-name=Drill --country="United States" "$@"
  # DRILL_DBUSER=<name>: a hand-made install, where the database user is not named like the database
  if [ -n "${DRILL_DBUSER:-}" ]; then use_db_user "$DRILL_DBUSER"; fi
  # DRILL_GRANT=1: the released installer does not grant the view privileges the schema needs; do what an administrator has to do today
  if [ "${DRILL_GRANT:-0}" = 1 ]; then
    local d u; d="$(dbname)"; u="${DRILL_DBUSER:-$d}"
    typed mariadb -e "GRANT CREATE VIEW, SHOW VIEW ON $d.* TO '$u'@'localhost'"; M -e "GRANT CREATE VIEW, SHOW VIEW ON \`$d\`.* TO '$u'@'localhost'"
    local i; for i in $(seq 1 100); do ( cd "$app/scripts" && sudo -u www-data "$(command -v php8.5)" update_cli.php --update_db </dev/null 2>&1 ) | grep -q 'already at the latest' && break; done
  fi
  assert_migrated "after install.sh"
  identity "this server"
}

# What is REALLY installed, read from the installed app and the root-owned tools, against what the job is named after. DRILL_CODE
# (this | released | beta) and DRILL_SHA (that code's commit, from the job's own checkout) must be set; anything else fails the job.
identity() {  # identity <label>
  local version sha srcsha tag f bad=0
  version="$(grep APP_VERSION "$app/includes/app_version.php" | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -n1)"
  sha="$(sudo -u www-data git -c safe.directory="$app" -C "$app" rev-parse HEAD 2>/dev/null || true)"
  srcsha="$(git -c safe.directory="$src" -C "$src" rev-parse HEAD 2>/dev/null || true)"
  echo "IDENT $1: job expects '${DRILL_CODE:?DRILL_CODE is not set}' at ${DRILL_SHA:?DRILL_SHA is not set}; installed app is version ${version:-?} commit ${sha:-?}"
  for f in backup.sh restore.sh restore_admin_zip.sh restore_drill.sh lib/common.sh; do
    echo "IDENT   $f $(sha256sum "$tools/$f" | cut -c1-16) in the root-owned tools"
    cmp -s "$tools/$f" "$src/deploy/$f" || { fail "$1: the root-owned $f is not the $DRILL_CODE one"; bad=1; }
  done
  [ "$sha" = "$DRILL_SHA" ] && [ "$srcsha" = "$DRILL_SHA" ] || { fail "$1: the installed commit is not the $DRILL_CODE one"; bad=1; }
  if [ "$DRILL_CODE" = released ]; then
    tag="$(git -c safe.directory="$src" -C "$src" describe --exact-match --tags HEAD 2>/dev/null || true)"
    echo "IDENT   release tag: ${tag:-none}"
    [ "$tag" = "v$version" ] || { fail "$1: the installed code is not a tagged release (tag '${tag:-none}', version $version)"; bad=1; }
  fi
  [ $bad -eq 0 ] && ok "$1: really runs '$DRILL_CODE' ($version, ${sha:0:9})"
}
stamp_backups() { echo "${DRILL_CODE:?} ${DRILL_SHA:?}" > "$1/made-by"; }   # which code made the backups carried to the next job
check_backups() {  # check_backups <folder>: DRILL_BACKUP_CODE / DRILL_BACKUP_SHA are what the restoring job is named after
  local got; got="$(cat "$1/made-by" 2>/dev/null || true)"
  echo "IDENT backups carried here were made by: ${got:-unknown}"
  [ "$got" = "${DRILL_BACKUP_CODE:?DRILL_BACKUP_CODE is not set} ${DRILL_BACKUP_SHA:?DRILL_BACKUP_SHA is not set}" ] && ok "the backups are the '$DRILL_BACKUP_CODE' ones" || fail "the backups are not the ones this job is named after"
}

# The installer can report success with the database update half done: ask the updater itself whether anything is left.
assert_migrated() {  # assert_migrated <label>
  local out; out="$(cd "$app/scripts" && sudo -u www-data "$(command -v php8.5 || command -v php8.4)" update_cli.php --update_db </dev/null 2>&1 || true)"
  if grep -q 'already at the latest version' <<<"$out"; then ok "$1: the database is fully migrated"; else fail "$1: the database was NOT fully migrated: $(echo "$out" | grep -iE 'denied|stopped|failed|updated' | head -n2 | tr '\n' ' ' | cut -c1-240)"; fi
}

use_db_user() {  # use_db_user <name>: create it with the installer's rights on this database and point config.php at it
  local d p; d="$(dbname)"; p="Drill-db-$(openssl rand -hex 8)"
  typed mariadb -e "CREATE USER '$1'@'localhost' IDENTIFIED BY '<password>'; GRANT <the same rights> ON $d.* TO '$1'@'localhost'"
  M -e "CREATE USER '$1'@'localhost' IDENTIFIED BY '$p'; GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES ON \`$d\`.* TO '$1'@'localhost'"
  echo "COMMAND: edit config.php: \$dbusername = '$1'; \$dbpassword = '<password>';"
  sed -i -E "s/^(\\\$dbusername[[:space:]]*=[[:space:]]*).*/\\1'$1';/; s/^(\\\$dbpassword[[:space:]]*=[[:space:]]*).*/\\1'$p';/" "$app/config.php"
}

dbname() { ( cd "$app/scripts" && php -r 'require "../config.php"; echo $database;' ); }

snapshot() {  # snapshot <prefix>: per-table checksums, objects, upload file hashes, and the secrets read the way the app reads them
  local db; db="$(dbname)"
  M -N "$db" -e "SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY 1" |
    while read -r t; do M -N "$db" -e "CHECKSUM TABLE \`$t\`" | awk '{sub(/^[^.]*\./,"",$1); print $1, $2}'; done > "$1.tables"
  M -N "$db" -e "SELECT table_name, table_type FROM information_schema.tables WHERE table_schema=DATABASE() ORDER BY 1; SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema=DATABASE() ORDER BY 1; SELECT routine_name FROM information_schema.routines WHERE routine_schema=DATABASE() ORDER BY 1" > "$1.objects"
  ( cd "$app/uploads" && find . -type f -print0 | sort -z | xargs -0 -r sha256sum ) > "$1.files"
  ( cd "$app/scripts" && DRILL_PW="$pw" php -r 'require "../config.php"; require "../functions.php";
    $r = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_smtp_password FROM settings WHERE company_id = 1")); echo "setting=", decryptSetting((string) $r[0]), "\n";
    $u = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_specific_encryption_ciphertext FROM users WHERE user_email = \"admin@example.test\""));
    $c = mysqli_fetch_row(mysqli_query($mysqli, "SELECT credential_password FROM credentials WHERE credential_name = \"Drill credential\""));
    echo "credential=", $c ? decryptCredentialEntryWithKey((string) $c[0], decryptUserSpecificKey((string) $u[0], getenv("DRILL_PW"))) : "(none)", "\n";' ) > "$1.secret" 2>&1 || true
}

compare() {  # compare <before prefix> <after prefix> <label>
  local part
  # The restore adds empty index.php guards to upload folders (scripts/guard_upload_folders.php). Those alone are not a difference; a missing or
  # changed original still is, and so is any other new file.
  # A restore adds its own guard files to upload folders (empty index.php, .htaccess). A NEW one of those is not a difference; a missing or
  # changed original still is, and so is any other new file.
  grep -vxF -f "$1.files" "$2.files" | grep -E '^e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855  .*/index\.php$|  .*/\.htaccess$' > /tmp/guards || true
  [ -s /tmp/guards ] && echo "NOTE  $3: guard files added by the restore: $(awk '{print $2}' /tmp/guards | tr '\n' ' ')"
  grep -vxF -f /tmp/guards "$2.files" > /tmp/cmp-after || true
  cp "$1.files" /tmp/cmp-before
  for part in objects files secret; do
    local x="$1.$part" y="$2.$part"; [ "$part" = files ] && { x=/tmp/cmp-before; y=/tmp/cmp-after; }
    if diff "$x" "$y" >/dev/null; then ok "$3: $part identical ($(wc -l < "$x") lines)"; else fail "$3: $part differ"; diff "$x" "$y" | head -20 || true; fi
  done
  if diff <(grep -vE "$runlog" "$1.tables") <(grep -vE "$runlog" "$2.tables") >/tmp/tables.diff; then ok "$3: all $(wc -l < "$1.tables") tables match (run logs excepted)"
  else fail "$3: tables differ"; head -30 /tmp/tables.diff || true; fi
}

typed() { printf 'COMMAND:'; printf ' %q' "$@"; printf '\n'; }   # the exact command, for the "server is gone" instructions

timed() {  # timed <label> <command...>: print the command and how long it took
  local label="$1" t0 r=0; shift; typed "$@"; t0=$SECONDS; "$@" || r=$?
  echo "TIME  $label: $((SECONDS - t0)) s (exit $r)"; return $r
}

after_restore() {  # after_restore <domain>: what is running the moment the restore says it is finished, and how long until a sign-in page answers
  local s t0=$SECONDS code=000
  for s in nginx php8.5-fpm mariadb redis-server rivetit-redis; do echo "STATE $s: $(systemctl is-active "$s" 2>/dev/null || true)"; done
  while [ $((SECONDS - t0)) -lt 120 ]; do
    code="$(curl -sk -m 5 --resolve "$1:443:127.0.0.1" -o /tmp/first.html -w '%{http_code}' "https://$1/login.php" || true)"
    [ "$code" = 200 ] && grep -qi 'password' /tmp/first.html && break
    sleep 1
  done
  echo "TIME  first sign-in page after the restore: $((SECONDS - t0)) s (HTTP $code)"
  local i bad=0; for i in $(seq 1 30); do code="$(curl -sk -m 5 --resolve "$1:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$1/login.php" || true)"; [ "$code" = 200 ] || bad=$((bad + 1)); sleep 3; done
  echo "STATE sign-in page over the next 90 s: $bad of 30 requests failed"
}

signin() {  # signin <domain> <label>: through nginx and php-fpm, as a browser would
  local j tok where; j=$(mktemp)
  local c=(curl -sk --resolve "$1:443:127.0.0.1" -c "$j" -b "$j")
  local code; code="$("${c[@]}" -o /tmp/login.html -w '%{http_code}' "https://$1/login.php" || true)"
  tok="$(grep -o 'name="csrf_token" value="[^"]*"' /tmp/login.html | head -1 | sed 's/.*value="//; s/"$//' || true)"   # absent on some login pages
  sleep 1
  where="$("${c[@]}" --retry 5 --retry-connrefused --retry-delay 3 -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode email=admin@example.test --data-urlencode "password=$pw" --data-urlencode "csrf_token=$tok" --data login= "https://$1/login.php" || true)"
  case "$where" in "302 "*agent*) ok "$2: sign-in with the original password";; *) fail "$2: sign-in: POST $where (login page HTTP $code)"; { head -c 600 /tmp/login.html 2>/dev/null || true; echo; }; journalctl -u nginx -u php8.5-fpm --since '-10 min' --no-pager 2>/dev/null | tail -20; ufw status 2>/dev/null | head -5; fail2ban-client status 2>/dev/null | head -5; systemctl is-active nginx php8.5-fpm mariadb | tr '\n' ' '; echo; ss -ltnp 2>/dev/null | grep -E ':(80|443) ' | head -3; tail -5 "/var/log/nginx/$1.error.log" 2>/dev/null || tail -5 /var/log/nginx/error.log || true;; esac
}
