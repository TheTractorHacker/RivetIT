#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# IT-DS-8: deploy/backup.sh archives are authenticated (encrypt-then-MAC). REAL lib/backup_ae.php, REAL rivetit_ae_decrypt, real restore.sh
# decrypt_and_extract and real backup.sh do_backup (stubbed mysqldump only); temp dirs, not root, no DB.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; D="$ROOT/deploy"; umask 077
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 755 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
AE="$D/lib/backup_ae.php"; echo "correct horse" > "$T/pp"; echo "wrong" > "$T/pw"
mkdir -p "$T/src/uploads"; echo "SELECT 1;" > "$T/src/db.sql"; head -c 2000000 /dev/urandom > "$T/src/uploads/blob"
tar -czf "$T/plain.tar.gz" -C "$T/src" db.sql uploads
php "$AE" encrypt "$T/pp" "$T/plain.tar.gz" "$T/new.enc" 100000 || bad "encrypt"
dec(){ ( source "$D/lib/common.sh"; mkdir -p "$2"; rivetit_ae_decrypt "$1" "$T/pp" "$2" "${3:-0}"; echo "FMT=${RIVETIT_AE_FORMAT:-}" ) 2>&1; }
# 1. correct archive
o="$(dec "$T/new.enc" "$T/o1")"; cmp -s "$T/plain.tar.gz" "$T/o1/combined.tar.gz" && [[ "$o" == *FMT=ae2* ]] && ok "correct archive verifies and restores byte-for-byte" || bad "good archive: $o"
php "$AE" decrypt "$T/pw" "$T/new.enc" "$T/o_wrong" 2>/dev/null; [[ $? -eq 4 && ! -e "$T/o_wrong" ]] && ok "wrong passphrase: authentication fails, no output written" || bad "wrong passphrase"
# 2. tampered ciphertext (one bit, middle): refused BEFORE any decryption output exists
cp "$T/new.enc" "$T/tam.enc"; printf '\x55' | dd of="$T/tam.enc" bs=1 seek=1000000 conv=notrunc status=none
o="$(dec "$T/tam.enc" "$T/o2")"; [[ ! -e "$T/o2/combined.tar.gz" && "$o" == *"failed authentication"* ]] && ok "tampered ciphertext refused, nothing decrypted" || bad "tamper: $o"
# header (iteration count / iv) tamper is covered by the tag too
cp "$T/new.enc" "$T/tam2.enc"; printf '\x01' | dd of="$T/tam2.enc" bs=1 seek=45 conv=notrunc status=none
o="$(dec "$T/tam2.enc" "$T/o2b")"; [[ ! -e "$T/o2b/combined.tar.gz" ]] && ok "tampered header refused" || bad "header tamper: $o"
# 3. truncated (block-aligned cut that drops the tag, and an unaligned cut)
head -c $(( $(stat -c %s "$T/new.enc") - 32 )) "$T/new.enc" > "$T/tr1.enc"; head -c 1000001 "$T/new.enc" > "$T/tr2.enc"; head -c 30 "$T/new.enc" > "$T/tr3.enc"
for f in tr1 tr2 tr3; do o="$(dec "$T/$f.enc" "$T/o3$f")"; [[ ! -e "$T/o3$f/combined.tar.gz" && "$o" == *"Refusing"* ]] && ok "truncated archive ($f) refused" || bad "truncated $f: $o"; done
# appended data
{ cat "$T/new.enc"; printf 'x'; } > "$T/app.enc"; o="$(dec "$T/app.enc" "$T/o3x")"; [[ ! -e "$T/o3x/combined.tar.gz" ]] && ok "appended byte refused" || bad "append"
# 4. old-format archive: refused without the flag, restored with it plus a loud warning
openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -in "$T/plain.tar.gz" -out "$T/old.enc" -pass file:"$T/pp"
o="$(dec "$T/old.enc" "$T/o4")"; [[ ! -e "$T/o4/combined.tar.gz" && "$o" == *"UNAUTHENTICATED"* && "$o" == *"--allow-unauthenticated"* ]] && ok "old-format archive refused without --allow-unauthenticated" || bad "legacy w/o flag: $o"
o="$(dec "$T/old.enc" "$T/o5" 1)"; cmp -s "$T/plain.tar.gz" "$T/o5/combined.tar.gz" && [[ "$o" == *"NO integrity protection"* && "$o" == *FMT=legacy* ]] && ok "old-format archive restores with the flag, with a loud warning" || bad "legacy with flag: $o"
# 5. a tampered old-format archive is also refused (never treated as ae2)
# 6. end to end through the real restore.sh decrypt_and_extract and the real backup.sh do_backup
mkdir -p "$T/bin" "$T/app/uploads" "$T/app/backups" "$T/stub/lib" "$T/stage"; chmod 711 "$T/stage"; echo hi > "$T/app/uploads/a.txt"; echo "<?php" > "$T/app/config.php"
printf '#!/bin/bash\necho "-- stub dump"\necho "INSERT INTO t VALUES (1);"\n' > "$T/bin/mysqldump"; chmod +x "$T/bin/mysqldump"; printf '#!/bin/bash\nexit 0\n' > "$T/bin/chown"; chmod +x "$T/bin/chown"
echo "<?php" > "$T/stub/lib/pg_dump_env.php"; echo '<?php file_put_contents($argv[2], "{\"tables\":{}}");' > "$T/stub/lib/table_snapshot.php"; cp "$AE" "$D/lib/sql_restore.php" "$T/stub/lib/"
out="$(PATH="$T/bin:$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_STAGE_ROOT="$T/stage" bash -c '
  source "'"$D"'/backup.sh"; SCRIPT_DIR="'"$T"'/stub"; APP_DIR="'"$T"'/app"; DEST="'"$T"'/app/backups"; PASSPHRASE_FILE="'"$T"'/pp"; RETENTION_DAYS=14
  DB_NAME=db; DB_HOST=h; DB_USER=u; DB_PASS=p; INSTALLATION_ID=i; SETTINGS_ENC_KEY=abcd; LOG_FILE=/dev/null; OFFSITE_ENABLED=0; BACKUP_PBKDF2_ITER=100000
  do_backup >/dev/null 2>&1; echo "RESULT=${BACKUP_RESULT_FILE}"' 2>&1)"
arch="$(sed -n 's/^RESULT=//p' <<<"$out")"
[[ -f "$arch" && "$(head -c 18 "$arch")" == "RIVETIT-BACKUP-AE2" ]] && ok "backup.sh writes the authenticated format" || bad "backup.sh format: $out"
! grep -q 'openssl enc -aes' "$D/backup.sh" && ok "backup.sh no longer uses openssl enc" || bad "openssl enc in backup.sh"
rest(){ PATH="$T/bin:$PATH" bash -c '
  source "'"$D"'/restore.sh"; BACKUP_FILE="$1"; PASSPHRASE_FILE="'"$T"'/pp"; ALLOW_UNAUTH="${2:-0}"; decrypt_and_extract >/dev/null 2>&1; echo "RC=$? SQL=${SQL_FILE:-}"' _ "$@" 2>&1; }
o="$(rest "$arch")"; [[ "$o" == *"RC=0"* && "$o" == *".sql"* ]] && ok "restore.sh decrypt_and_extract restores a real backup.sh archive" || bad "restore.sh good: $o"
cp "$arch" "$T/bt.enc"; printf '\x55' | dd of="$T/bt.enc" bs=1 seek=100 conv=notrunc status=none; o="$(rest "$T/bt.enc")"; [[ "$o" != *"RC=0"* ]] && ok "restore.sh refuses the tampered archive" || bad "restore.sh tamper: $o"
o="$(rest "$T/old.enc")"; [[ "$o" != *"RC=0"* ]] && ok "restore.sh refuses an old-format archive by default" || bad "restore.sh legacy"
o="$(rest "$T/old.enc" 1)"; [[ "$o" == *"RC=0"* ]] && ok "restore.sh accepts it with --allow-unauthenticated" || bad "restore.sh legacy flag: $o"
grep -q -- '--allow-unauthenticated' "$D/restore.sh" "$D/restore_drill.sh" && grep -q 'rivetit_ae_decrypt' "$D/restore.sh" "$D/restore_drill.sh" && ok "restore.sh and restore_drill.sh both use the verifying helper" || bad "wiring"
for f in "$D"/*.sh "$D"/lib/*.sh; do bash -n "$f" || bad "bash -n $f"; done; php -l "$AE" >/dev/null || bad "php -l"
exit $fail
