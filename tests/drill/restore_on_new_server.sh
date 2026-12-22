#!/usr/bin/env bash
# RT-GATE-HELPER. A new, empty server and only what was kept off the old one ($1). $2 says how it is restored:
#   script-archive | script-zip : install.sh, then deploy/restore.sh | restore_admin_zip.sh with the key file (docs/KEY_MANAGEMENT.md), after
#                                 trying a wrong and a missing passphrase, which must change nothing;
#   one-command                 : install.sh --restore-from=<zip> --restore-passphrase-file=..., which takes no key file.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
off="${1:?kept-off-server folder}"; how="${2:?script-archive|script-zip|one-command}"
chmod 600 "$off"/*passphrase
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

if [ "$how" = newer-backup ]; then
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
