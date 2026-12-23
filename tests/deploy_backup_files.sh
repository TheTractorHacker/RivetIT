#!/usr/bin/env bash
# File handling of the backup and restore tools: which file root reads, where it creates and removes, guard files during a restore, and how a
# backup without uploads/ is reported. Real functions of deploy/, temporary folders, stubs; no root, no database.
# Run: bash tests/deploy_backup_files.sh
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
command -v php >/dev/null && command -v rsync >/dev/null || { echo "SKIP: needs php and rsync"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
umask 022
T="$(mktemp -d)"; trap 'chmod -R u+rwX "$T" 2>/dev/null; rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$T/stage"; chmod 711 "$T/stage"; chmod 755 "$T"
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_STAGE_ROOT="$T/stage"
# run CODE: in a shell with the real common.sh; this account stands in for the web account
run() { ( source "$ROOT/deploy/lib/common.sh"; set +e; as_app_user() { shift; "$@"; }; T="$T" ROOT="$ROOT"; eval "$1" ) 2>&1; }
extras() { run "SCRIPT_DIR=\"$ROOT/deploy\"; source \"$ROOT/deploy/lib/backup_extras.sh\"; $1"; }

echo "-- folders of the backups"
mkdir -p "$T/app" "$T/other"
run 'rivetit_in_dir "$T/app" "$T/app/backups" true' >/dev/null && [[ -d "$T/app/backups" ]] && ok "a missing backups folder is made" || bad "mkdir"
rmdir "$T/app/backups"; ln -s "$T/other" "$T/app/backups"
o="$(run 'rivetit_in_dir "$T/app" "$T/app/backups" true || echo REFUSED; rivetit_in_dir "$T/app" "$T/app/backups/sub/" true || echo REFUSED2')"
[[ "$o" == *REFUSED*REFUSED2* && -z "$(ls -A "$T/other")" ]] && ok "a linked backups folder, or a folder below one, is refused and nothing is made" || bad "linked: $o / $(ls -A "$T/other")"
for f in backup-db-20200101T000000Z.tar.gz.enc backup-db-20200102T000000Z.tar.gz.enc backup-gone-20200101T000000Z.tar.gz.enc.sha256; do echo x > "$T/other/$f"; touch -d '90 days ago' "$T/other/$f"; done
before="$(ls "$T/other")"
ret() { extras "source <(sed -n '/^cleanup_old_backups() {/,/^}/p' \"$ROOT/deploy/backup.sh\"); APP_DIR=\"$T/app\"; DEST=\"$T/app/backups\"; RETENTION_DAYS=14; rivetit_in_dir \"$T/app\" \"\$DEST\" rivetit_by_name cleanup_old_backups || echo REFUSED; backup_cleanup_checksums || echo REFUSED"; }
ret >/dev/null
[[ "$(ls "$T/other")" == "$before" ]] && ok "retention removes nothing through a linked backups folder" || bad "retention went through the link: $(ls "$T/other")"
rm "$T/app/backups"; mv "$T/other" "$T/app/backups"; mkdir "$T/other"
o="$(ret)"; left="$(ls "$T/app/backups" | tr '\n' ' ')"
[[ "$left" == "backup-db-20200102T000000Z.tar.gz.enc " ]] && ok "retention still works in a real folder (the newest archive is kept)" || bad "retention: $left / $o"
grep -q 'rivetit_in_dir "${APP_DIR}" "${DEST}" true' "$ROOT/deploy/backup.sh" && ! grep -qE '^\s*mkdir -p "\$\{DEST\}"' "$ROOT/deploy/backup.sh" && ok "backup.sh makes its folder that way" || bad "backup.sh mkdir"

echo "-- installer upload folders"
mkdir -p "$T/i/app"; ln -s "$T/other" "$T/i/app/uploads"
o="$(run "eval \"\$(sed -n '/^setup_upload_dirs() {/,/^}/p' \"$ROOT/deploy/install.sh\")\"; APP_DIR=\"$T/i/app\"; UPLOAD_SUBDIRS=(kb tickets); setup_upload_dirs; echo WENT-ON")"
[[ "$o" != *WENT-ON* && -z "$(ls -A "$T/other")" ]] && ok "a linked uploads folder: nothing is made behind it" || bad "install link: $o"
rm "$T/i/app/uploads"
run "eval \"\$(sed -n '/^setup_upload_dirs() {/,/^}/p' \"$ROOT/deploy/install.sh\")\"; APP_DIR=\"$T/i/app\"; UPLOAD_SUBDIRS=(kb tickets); setup_upload_dirs" >/dev/null
[[ -d "$T/i/app/uploads/kb" && -d "$T/i/app/uploads/tickets" && -d "$T/i/app/backups" ]] && ok "a normal tree gets its folders" || bad "install folders"

echo "-- checksum and off-site copy come from root's own file"
mkdir -p "$T/own" "$T/pub" "$T/off"; printf 'ARCHIVE' > "$T/own/backup-db-20260101T000000Z.tar.gz.enc"; printf 'SOMETHING ELSE' > "$T/secret"
ln -sf "$T/secret" "$T/pub/backup-db-20260101T000000Z.tar.gz.enc"   # the published name now points elsewhere
printf 'OFFSITE_METHOD=local\nOFFSITE_LOCAL_DIR=%s\n' "$T/off" > "$T/off.conf"; chmod 600 "$T/off.conf"
post() {   # $1: BACKUP_UPLOADS_ERROR
    extras "n=backup-db-20260101T000000Z.tar.gz.enc; APP_DIR=\"$T/app\"; DEST=\"$T/pub\"; BACKUP_RESULT_FILE=\"$T/pub/\$n\"; BACKUP_OWN_FILE=\"$T/own/\$n\"
        OFFSITE_ENABLED=1; OFFSITE_CONFIG=\"$T/off.conf\"; OFFSITE_RETENTION_OVERRIDE=''; RETENTION_DAYS=14; BACKUP_UPLOADS_ERROR='$1'
        backup_report_status() { :; }; backup_post_steps; echo RC=\$? \"RESULT=\$BACKUP_OFFSITE_RESULT\""
}
o="$(post '')"; n=backup-db-20260101T000000Z.tar.gz.enc; want="$(printf 'ARCHIVE' | sha256sum | cut -d' ' -f1)"
[[ "$(cat "$T/off/$n" 2>/dev/null)" == ARCHIVE && "$o" == *"RC=0 RESULT=ok:"* ]] && ok "the off-site copy is root's archive, not whatever the published name points at" || bad "off-site: $o"
[[ "$(cut -d' ' -f1 "$T/pub/$n.sha256")" == "$want" && "$(cut -d' ' -f1 "$T/off/$n.sha256")" == "$want" ]] && ok "the checksum is of root's archive, here and off-site" || bad "sha: $o"

echo "-- a backup without uploads/"
o="$(post 'the files are not in it')"
[[ "$o" == *"RC=7 RESULT=failed: uploads/ is not in this backup"* ]] && ok "the off-site result is a failure and the exit status stays 7" || bad "no-uploads offsite: $o"
o="$(php -r '
require $argv[1] . "/src/Recovery/OffsiteStatus.php"; require $argv[1] . "/src/Recovery/DrillVerifier.php"; require $argv[1] . "/src/Recovery/RestoreDrill.php"; require $argv[1] . "/src/Recovery/TableSnapshot.php";
use ITFlow\Recovery\{OffsiteStatus, RestoreDrill};
echo OffsiteStatus::storedReason("failed: uploads/ is not in this backup; only the database was copied off-site"), "\n";
$c = new ReflectionClass(RestoreDrill::class); $d = $c->newInstanceWithoutConstructor();
$c->getProperty("appRoot")->setValue($d, $argv[2]);
$m = $c->getMethod("readDir");
foreach ([false, true] as $with) {
    if ($with) { mkdir($argv[2] . "/x/uploads"); }
    $r = []; $f = $m->invokeArgs($d, [$argv[2] . "/x", &$r]); echo $f["uploads_check"]["status"], "\n";
}' "$ROOT" "$(mkdir -p "$T/dr/x"; echo 'select 1;' > "$T/dr/x/backup-a.sql"; echo "$T/dr")" 2>&1)"
[[ "$o" == $'the off-site copy does not hold the files in uploads/\nfail\npass' ]] && ok "the drill fails an archive without uploads/, and off-site status has its own reason" || bad "drill/status: $o"

echo "-- the drill's copy"
echo data > "$T/plain"; ln -s "$T/plain" "$T/l"; mkfifo "$T/fifo"; echo h > "$T/h1"; ln "$T/h1" "$T/h2"
for f in l fifo h1 missing; do
    run "rivetit_safe_copy \"$T/$f\" \"$T/copy.$f\"" >/dev/null && bad "safe copy took $f" || { [[ ! -e "$T/copy.$f" ]] && ok "safe copy refuses: $f" || bad "left a copy of $f"; }
done
run 'rivetit_safe_copy "$T/plain" "$T/copy"' >/dev/null && [[ "$(cat "$T/copy")" == data && "$(stat -c %a "$T/copy")" == 600 ]] && ok "safe copy of a plain file, private" || bad "safe copy"
truncate -s 1T "$T/sparse" || bad "cannot make the sparse file"   # larger than any free space, within the file size limit of ext4
o="$(run 'rivetit_safe_copy "$T/sparse" "$T/copy.sparse" || echo REFUSED')"
[[ "$o" == *"not enough free space"*"TMPDIR"*REFUSED* && ! -e "$T/copy.sparse" ]] && ok "safe copy: a file larger than the free space is not copied" || bad "sparse: $o"
o="$(run 'df() { printf "h\nx 1 1 6 1%% /\n"; }; rivetit_safe_copy "$T/plain" "$T/copy.full" || echo REFUSED')"
[[ "$o" == *"not enough free space"*"6 are free"*REFUSED* ]] && ok "safe copy: a short temporary folder is named as the reason" || bad "space: $o"
o="$(run 'timeout() { echo "dd: error writing: No space left on device" >&2; return 1; }; rivetit_safe_copy "$T/plain" "$T/copy.err" || echo REFUSED')"
[[ "$o" == *"No space left on device"*REFUSED* ]] && ok "safe copy: a failed write gives the system's reason" || bad "dd reason: $o"
grep -q 'was not copied for the drill: ${copyerr' "$ROOT/deploy/restore_drill.sh" && ok "the drill records that reason" || bad "drill reason"
sed -n '/^# 2\. root/,$p' "$ROOT/deploy/restore_drill.sh" | grep -E '(sha256sum|rivetit_ae_decrypt)' | grep -q 'BACKUP_FILE}"' && bad "the drill still reads the archive by its published name" || ok "the drill checks and decrypts its own copy"

echo "-- settings key"
HEX="$(printf 'ab%.0s' {1..16})"; mkdir -p "$T/k"; printf "<?php\n\$config_settings_enc_key = 'aa';\n" > "$T/k/config.php"; chmod 640 "$T/k/config.php"
o="$(run "as_app_user() { shift; printf '%s\n' \"\$*\" >> \"$T/calls\"; \"\$@\"; }; apply_settings_enc_key \"$T/k/config.php\" $HEX")"
grep -q "'$HEX';" "$T/k/config.php" && grep -q '^bash -c' "$T/calls" && ! grep -q "$HEX" "$T/calls" && [[ "$(stat -c %a "$T/k/config.php")" == 640 ]] \
    && ok "rewritten as the web account, mode kept, key not on a command line" || bad "key: $o / $(cat "$T/calls")"

echo "-- safety backup verdict"
o="$(run 'for a in "7 0 1" "7 1 1" "7 0 0" "7 0" "1 0 1"; do rivetit_safety_backup_verdict $a; echo -n " "; done')"
[[ "$o" == "warn fail fail fail fail " ]] && ok "exit 7 is accepted only when the restore leaves uploads/ alone, without --strict" || bad "verdict: $o"
grep -q '"${brc}" "${STRICT_SAFETY_BACKUP}" "${untouched}"' "$ROOT/deploy/restore.sh" && ok "restore.sh says so for a database-only restore" || bad "restore.sh verdict wiring"

echo "-- what the web account cannot read"
mkdir -p "$T/r/uploads/clients/1"; echo x > "$T/r/uploads/clients/1/a.pdf"
o="$(run 'rivetit_uploads_owner_problem "$T/r"')"; [[ -z "$o" ]] && ok "a readable tree passes" || bad "readable: $o"
chmod 000 "$T/r/uploads/clients/1/a.pdf"; o="$(run 'rivetit_uploads_owner_problem "$T/r"')"
[[ "$o" == *"clients/1/a.pdf cannot be read"* ]] && ok "an unreadable file is named" || bad "file: $o"
chmod 644 "$T/r/uploads/clients/1/a.pdf"; chmod 000 "$T/r/uploads/clients/1"; o="$(run 'rivetit_uploads_owner_problem "$T/r"')"
[[ "$o" == *"clients/1 cannot be read"* ]] && ok "an unreadable folder is named" || bad "folder: $o"
chmod 755 "$T/r/uploads/clients/1"
odd="$T/r/uploads/clients/$(printf 'a\033]0;t\007\nb')"; echo x > "$odd"; chmod 000 "$odd"; o="$(run 'rivetit_uploads_owner_problem "$T/r"')"
[[ "$o" == *'\E]0;t\a\nb'* && "$o" != *$'\033'* && "$o" != *$'\007'* && "$(wc -l <<< "$o")" == 1 ]] && ok "control characters in a name are shown escaped" || bad "escape: $(cat -v <<< "$o")"
rm -f "$odd"

echo "-- guard files during a restore"
mkdir -p "$T/g/app/uploads/kb/7" "$T/g/app/uploads/clients" "$T/g/src/clients" "$T/g/src/kb/8"
printf '# own\n' > "$T/g/app/uploads/.htaccess"; printf 'Require all denied\n' > "$T/g/app/uploads/kb/.htaccess"; printf '# planted\n' > "$T/g/app/uploads/clients/.htaccess"
echo old > "$T/g/app/uploads/kb/7/old.pdf"; echo new > "$T/g/src/kb/8/new.pdf"; ln -s /etc/hostname "$T/g/app/uploads/kb/7/.htaccess"
o="$(run "LOG_FILE=\"$T/g/restore.log\"
    as_app_user() { shift; \"\$@\"; local r=\$?; [[ -f \"$T/g/app/uploads/.htaccess\" && -f \"$T/g/app/uploads/kb/.htaccess\" ]] || echo \"MISSING after \$1 \$2\"; return \$r; }
    rivetit_sync_uploads \"$T/g/src\" \"$T/g/app\"; rivetit_write_upload_guards \"$T/g/app\" \"$T/g\"")"
u="$T/g/app/uploads"
[[ "$o" != *MISSING* && "$o" == *"uploads/ restored"* ]] && ok "uploads/ and private folder guards are there after every step" || bad "guards: $o"
[[ ! -e "$u/kb/7/old.pdf" && -f "$u/kb/8/new.pdf" && ! -L "$u/kb/7/.htaccess" && ! -e "$u/clients/.htaccess" ]] && ok "old files, links and other .htaccess files are still removed" || bad "cleanup: $(find "$u" | sort)"
cmp -s "$u/.htaccess" "$ROOT/deploy/lib/uploads.htaccess" && grep -q 'Require all denied' "$u/kb/8/.htaccess" && [[ -z "$(find "$u" -name '.ht-new-*')" ]] && ok "the guards are written afresh, no temporary file left" || bad "guard content"

echo "-- a folder where the backup has a file"
w="$T/w/app/uploads"; mkdir -p "$w/kb/1/a.pdf" "$w/training/2/b.pdf/deeper" "$w/clients/c.pdf" "$T/w/src/kb/1" "$T/w/src/training/2" "$T/w/src/clients"
for d in "$w/kb/1/a.pdf" "$w/training/2/b.pdf/deeper" "$w/clients/c.pdf"; do echo 'Require all denied' > "$d/.htaccess"; done
for f in kb/1/a.pdf training/2/b.pdf clients/c.pdf; do echo new > "$T/w/src/$f"; done
o="$(run "LOG_FILE=\"$T/w/restore.log\"; rivetit_sync_uploads \"$T/w/src\" \"$T/w/app\"; rivetit_write_upload_guards \"$T/w/app\" \"$T/w\"")"
[[ -f "$w/kb/1/a.pdf" && -f "$w/training/2/b.pdf" && -f "$w/clients/c.pdf" ]] && ok "it does not stop the copy, in private folders either" || bad "collision: $o"
grep -q 'Require all denied' "$w/kb/.htaccess" && grep -q 'Require all denied' "$w/kb/1/.htaccess" && grep -q 'Require all denied' "$w/training/.htaccess" && [[ -f "$w/.htaccess" ]] \
    && ok "...and the guard files are in place afterwards" || bad "guards after collision"

echo "-- tool installer"
s="$(sed -n '/^if \[\[ -n "${rmm_src_dir}" \]\]; then/,/^elif rmm_verify_existing/p' "$ROOT/deploy/install-trusted-tooling.sh")"
[[ "$s" == *'install -d -m 0700 "${DEST}/rmm.new"'* && "$s" == *'install -m 0600 --'* ]] && ok "the unchecked script copy is private until it has been checked" || bad "rmm.new mode"
exit $fail
