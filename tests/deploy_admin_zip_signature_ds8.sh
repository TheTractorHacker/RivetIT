#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# IT-DS-8: admin zips are authenticated (HMAC over every entry's SHA-256 + the entry list, key derived from the settings key) and
# restore_admin_zip.sh refuses unsigned/mismatching zips unless --allow-unsigned. No database, no root, temp dirs only.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
D="$ROOT/deploy"; V="$D/lib/backup_integrity_verify.php"
KEY="$(php -r 'echo bin2hex(random_bytes(32));')"; OTHER="$(php -r 'echo bin2hex(random_bytes(32));')"

# a signed zip built with the same class admin/post/backup.php uses
mkdir -p "$T/src"; printf 'CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n' > "$T/src/db.sql"
printf 'zipdata' > "$T/src/uploads.zip"; printf 'RivetIT Backup Metadata\n' > "$T/src/version.txt"; printf 'encmanifest' > "$T/src/backup-manifest.json.enc"
ROOT_SRC="$ROOT/src/Recovery/BackupIntegrity.php" KEY="$KEY" S="$T/src" Z="$T/signed.zip" php -r '
require getenv("ROOT_SRC");
$s=getenv("S"); $files=["db.sql"=>"$s/db.sql","uploads.zip"=>"$s/uploads.zip","version.txt"=>"$s/version.txt","backup-manifest.json.enc"=>"$s/backup-manifest.json.enc"];
$j=ITFlow\Recovery\BackupIntegrity::build($files, getenv("KEY"));
$z=new ZipArchive; $z->open(getenv("Z"), ZipArchive::CREATE);
foreach($files as $n=>$p){$z->addFile($p,$n);} $z->addFromString(ITFlow\Recovery\BackupIntegrity::ENTRY,$j); $z->close();'
extract(){ rm -rf "$2"; php "$D/lib/safe_zip_extract.php" "$1" "$2" >/dev/null; }
verify(){ RIVETIT_INTEGRITY_KEY="$2" php "$V" "$1" 2>/dev/null; }

extract "$T/signed.zip" "$T/ok"
[[ "$(verify "$T/ok" "$KEY")" == OK ]] && ok "correct signature accepted (zip -> safe extract -> verify)" || bad "good zip not accepted"
[[ "$(verify "$T/ok" "$OTHER")" == MISMATCH ]] && ok "wrong key: MISMATCH" || bad "wrong key accepted"
! grep -q "$KEY" "$T/ok/backup-integrity.json" && ok "the settings key is not in the signature file" || bad "key leaked into the signature file"
# the signing key is DERIVED: a plain HMAC with the raw settings key does not match
raw="$(RAWKEY="$KEY" F="$T/ok" php -r '$h=[];foreach(["db.sql","uploads.zip","version.txt","backup-manifest.json.enc"] as $n){$h[$n]=hash_file("sha256",getenv("F")."/$n");} ksort($h); $c="rivetit-backup-integrity-v1\n"; foreach($h as $n=>$x){$c.="$n\t$x\n";} echo hash_hmac("sha256",$c,getenv("RAWKEY"));')"
! grep -q "$raw" "$T/ok/backup-integrity.json" && ok "signature uses a derived key, not the raw settings key" || bad "raw key used"

# tampering
cp -r "$T/ok" "$T/t1"; printf '\\! id > /tmp/ds8_pwned\n' >> "$T/t1/db.sql"
[[ "$(verify "$T/t1" "$KEY")" == MISMATCH ]] && ok "tampered db.sql (with a \\! line) refused" || bad "tampered db.sql accepted"
cp -r "$T/ok" "$T/t2"; echo x >> "$T/t2/uploads.zip"
[[ "$(verify "$T/t2" "$KEY")" == MISMATCH ]] && ok "tampered uploads.zip refused" || bad "tampered uploads accepted"
cp -r "$T/ok" "$T/t3"; echo extra > "$T/t3/injected.txt"
[[ "$(verify "$T/t3" "$KEY")" == MISMATCH ]] && ok "an added file changes the signed file list: refused" || bad "added file accepted"
cp -r "$T/ok" "$T/t4"; rm "$T/t4/version.txt"
[[ "$(verify "$T/t4" "$KEY")" == MISMATCH ]] && ok "a removed file refused" || bad "removed file accepted"
cp -r "$T/ok" "$T/t5"; echo evil > "$T/t5/backup-manifest.json.enc"
[[ "$(verify "$T/t5" "$KEY")" == MISMATCH ]] && ok "swapped manifest refused" || bad "swapped manifest accepted"
cp -r "$T/ok" "$T/t6"; rm "$T/t6/backup-integrity.json"
[[ "$(verify "$T/t6" "$KEY")" == UNSIGNED ]] && ok "stripped signature entry: UNSIGNED" || bad "stripped signature not UNSIGNED"

# the shell gate (rivetit_verify_backup_integrity)
gate(){ # dir allow keys...
  bash -c 'source "'"$D"'/lib/common.sh"; LOG_FILE=/dev/null; rivetit_verify_backup_integrity "$@"; echo "RC=$?"' _ "$1" "$2" "$V" "${@:3}" 2>&1; }
out="$(gate "$T/ok" 0 "" "$KEY")";  [[ "$out" == *"integrity verified"* && "$out" == *RC=0* ]] && ok "gate accepts a correctly signed zip (2nd candidate key)" || bad "gate good: $out"
out="$(gate "$T/t1" 0 "$KEY")";     [[ "$out" == *"Refusing to restore"* && "$out" == *"does NOT match"* && "$out" != *RC=0* ]] && ok "gate refuses a tampered db.sql" || bad "gate tampered: $out"
out="$(gate "$T/t6" 0 "$KEY")";     [[ "$out" == *"UNSIGNED"* && "$out" == *"--allow-unsigned"* && "$out" != *RC=0* ]] && ok "gate refuses an unsigned zip and explains --allow-unsigned" || bad "gate unsigned: $out"
out="$(gate "$T/ok" 0)";            [[ "$out" == *"no settings-encryption key"* && "$out" != *RC=0* ]] && ok "gate refuses a signed zip when no key is available" || bad "gate nokey: $out"
out="$(gate "$T/t6" 1 "$KEY")";     [[ "$out" == *"UNVERIFIED RESTORE"* && "$out" == *RC=0* ]] && ok "--allow-unsigned lets an unsigned zip through, loudly" || bad "gate allow: $out"
out="$(gate "$T/t1" 1 "$KEY")";     [[ "$out" == *"UNVERIFIED RESTORE"* && "$out" == *RC=0* ]] && ok "--allow-unsigned also overrides a mismatch (operator verified the source)" || bad "gate allow mismatch: $out"

# wiring
grep -q '^ALLOW_UNSIGNED=0' "$D/restore_admin_zip.sh" && ok "--allow-unsigned is off by default" || bad "default not off"
a="$(grep -n 'rivetit_verify_backup_integrity' "$D/restore_admin_zip.sh" | head -1 | cut -d: -f1)"; b="$(grep -n '^    import_database$' "$D/restore_admin_zip.sh" | head -1 | cut -d: -f1)"
[[ -n "$a" && -n "$b" && "$a" -lt "$b" ]] && ok "verification runs before import_database" || bad "order $a/$b"
grep -q 'BackupIntegrity::build' "$ROOT/admin/post/backup.php" && ok "admin/post/backup.php signs every zip" || bad "backup.php does not sign"
[[ ! -e /tmp/ds8_pwned ]] && ok "no shell line ran" || bad "pwned file exists"
php -l "$ROOT/src/Recovery/BackupIntegrity.php" >/dev/null && php -l "$ROOT/admin/post/backup.php" >/dev/null && bash -n "$D/restore_admin_zip.sh" || bad "syntax"
exit $fail
