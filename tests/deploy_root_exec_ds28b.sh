#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# IT-DS-28 residual: root no longer executes app-tree code (safe_zip_extract, admin_auth_check, restore_drill.php, vendor RMM scripts,
# restore.sh/restore_admin_zip.sh helpers). Stubs only, temp dirs; nothing runs as root and no live path is touched.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
D="$ROOT/deploy"

# 1. safe_zip_extract.php has no require/include of anything and takes no app dir
! grep -Eq '^\s*(require|include)(_once)?\b' "$D/lib/safe_zip_extract.php" && ok "safe_zip_extract.php: no require/include" || bad "safe_zip_extract requires code"
! grep -q 'setup_functions' <(grep -v '^ \*\|^/\*\|^//' "$D/lib/safe_zip_extract.php") && ok "safe_zip_extract.php: does not load setup_functions.php" || bad "setup_functions referenced"
mkdir -p "$T/in"; echo hello > "$T/in/a.txt"
php -r '$z=new ZipArchive; $z->open($argv[1], ZipArchive::CREATE); $z->addFromString("db.sql","select 1;"); $z->addFromString("sub/x.txt","x"); $z->close();' "$T/good.zip"
out="$(php "$D/lib/safe_zip_extract.php" "$T/good.zip" "$T/out1" 2>&1)"
[[ "$out" == OK && "$(cat "$T/out1/sub/x.txt")" == x ]] && ok "normal zip extracts" || bad "normal extract: $out"
python3 - "$T/evil.zip" <<'PY'
import sys, zipfile
z = zipfile.ZipFile(sys.argv[1], "w"); z.writestr("../escape.txt", "pwn"); z.close()
z = zipfile.ZipFile(sys.argv[1].replace("evil", "abs"), "w"); z.writestr("/tmp/ds28b_abs.txt", "pwn"); z.close()
PY
php "$D/lib/safe_zip_extract.php" "$T/evil.zip" "$T/out2/inner" >/dev/null 2>&1
[[ ! -e "$T/out2/escape.txt" && ! -e "$T/escape.txt" ]] && ok "../ entry cannot leave the destination" || bad "traversal wrote a file"
php "$D/lib/safe_zip_extract.php" "$T/abs.zip" "$T/out3" >/dev/null 2>&1; rc=$?
[[ $rc -eq 3 && ! -e /tmp/ds28b_abs.txt ]] && ok "absolute-path entry rejected (exit 3)" || bad "absolute path rc=$rc"
# a hostile app dir cannot influence it: nothing is read from one
mkdir -p "$T/app/setup"; echo '<?php file_put_contents(getenv("T")."/RAN","x");' > "$T/app/setup/setup_functions.php"
T="$T" php "$D/lib/safe_zip_extract.php" "$T/good.zip" "$T/out4" >/dev/null 2>&1
[[ ! -e "$T/RAN" ]] && ok "app setup_functions.php never executed" || bad "app code ran"

# 2. admin_auth_check.php reads the password from stdin ('-'): a missing config is exit 3, not 'password file missing' (2)
echo pw | php "$D/lib/admin_auth_check.php" verify "$T/nonexistent" a@b.c - >/dev/null 2>&1; rc=$?
[[ $rc -eq 3 ]] && ok "admin_auth_check.php accepts '-' (stdin) as the password source" || bad "stdin password rc=$rc"

# 3. static: every app-code step is run as the web user, nothing as bare root
chk(){ local desc="$1" file="$2" pat="$3"; if grep -nE "$pat" "$file" | grep -v 'as_app_user' | grep -vE '^\s*[0-9]+:\s*#' | grep -q .; then bad "$desc"; else ok "$desc"; fi; }
chk "restore_admin_zip.sh: admin_auth_check only via as_app_user" "$D/restore_admin_zip.sh" 'php "\$\{PHP_ADMIN_AUTH_SHIM\}"'
chk "restore_drill.sh: cron/restore_drill.php only via as_app_user" "$D/restore_drill.sh" '(PHP_BIN|php)[}"]* "\$\{APP_DIR\}/cron/restore_drill.php"'
chk "restore.sh: rmm-store-verify.php only via as_app_user" "$D/restore.sh" 'php "\$\{APP_DIR\}/vendor'
chk "restore.sh: pg_dump_env.php only via as_app_user" "$D/restore.sh" 'php "\$\{SCRIPT_DIR\}/lib/pg_dump_env.php"'
! grep -nE '"\$\{APP_DIR\}/vendor/rivet/rivet-core/scripts/rmm-postgres-(backup|restore)\.sh"' "$D"/*.sh "$D"/lib/*.sh | grep -v 'RIVETIT_ALLOW\|warn\|printf' | grep -q . && ok "no direct exec of the vendor rmm-postgres scripts" || bad "vendor rmm script exec remains"
grep -q 'as_app_user "${APP_DIR}" php -r .require \$argv\[1\] . "/vendor/autoload.php"' "$D/lib/common.sh" && ok "install_key_file: vendor autoload runs as the web user" || bad "install_key_file autoload as root"

# 4. rivetit_rmm_script: trusted copy only
mkdir -p "$T/lib/rmm" "$T/lib/deploy" "$T/app/vendor/rivet/rivet-core/scripts"
printf '#!/bin/bash\necho trusted\n' > "$T/lib/rmm/rmm-postgres-backup.sh"; chmod 755 "$T/lib/rmm/rmm-postgres-backup.sh"
printf '#!/bin/bash\ntouch "%s/EVIL"\n' "$T" > "$T/app/vendor/rivet/rivet-core/scripts/rmm-postgres-backup.sh"; chmod 755 "$T/app/vendor/rivet/rivet-core/scripts/rmm-postgres-backup.sh"
chmod 755 "$T/lib" "$T/lib/rmm"
for n in backup; do ( cd "$T/lib/rmm" && sha256sum rmm-postgres-$n.sh > MANIFEST.sha256 ); done; chmod 644 "$T/lib/rmm/MANIFEST.sha256"
envs=(RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_RMM_DIR="$T/lib/rmm")
run(){ env "${envs[@]}" bash -c 'source "'"$ROOT"'/deploy/lib/common.sh"; SCRIPT_DIR="'"$T"'/lib/deploy"; APP_DIR="'"$T"'/app"; p="$(rivetit_rmm_script '"$1"')" && echo "$p" && "$p"' 2>&1; }
out="$(run rmm-postgres-backup.sh)"
[[ "$out" == *"/lib/rmm/rmm-postgres-backup.sh"* && "$out" == *trusted* && ! -e "$T/EVIL" ]] && ok "trusted copy used, app vendor script never run" || bad "trusted copy: $out"
chmod 775 "$T/lib/rmm"; out="$(run rmm-postgres-backup.sh)"
[[ "$out" == *"Refusing to run rmm-postgres-backup.sh as root"* && "$out" == *install-trusted-tooling.sh* ]] && ok "group-writable copy dir refused loudly" || bad "writable dir: $out"
chmod 755 "$T/lib/rmm"; out="$(run rmm-evil.sh)"
[[ "$out" == *"not a trusted RMM script name"* ]] && ok "only the two allow-listed names" || bad "name: $out"

# 5. installer copies the vendor scripts to <dest>/rmm (0755, no group write), and says so when absent
mkdir -p "$T/src/deploy/lib" "$T/src/vendor/rivet/rivet-core/scripts"
echo '#!/bin/bash' > "$T/src/deploy/backup.sh"; echo '<?php' > "$T/src/deploy/lib/x.php"
for n in backup restore; do printf '#!/bin/bash\n# %s\n' "$n" > "$T/src/vendor/rivet/rivet-core/scripts/rmm-postgres-$n.sh"; done
RIVETIT_TRUST_TEST_NONROOT=1 bash "$D/install-trusted-tooling.sh" --src="$T/src/deploy" --dest="$T/dest" --rmm-sha256-backup="$(sha256sum < "$T/src/vendor/rivet/rivet-core/scripts/rmm-postgres-backup.sh" | cut -d' ' -f1)" --rmm-sha256-restore="$(sha256sum < "$T/src/vendor/rivet/rivet-core/scripts/rmm-postgres-restore.sh" | cut -d' ' -f1)" >/dev/null 2>&1
[[ -x "$T/dest/rmm/rmm-postgres-backup.sh" && -x "$T/dest/rmm/rmm-postgres-restore.sh" && "$(stat -c %a "$T/dest/rmm/rmm-postgres-backup.sh")" == 755 && -f "$T/dest/deploy/lib/x.php" ]] && ok "installer places deploy/ and rmm/ copies" || bad "installer rmm"
rm -rf "$T/src/vendor"; out="$(RIVETIT_TRUST_TEST_NONROOT=1 bash "$D/install-trusted-tooling.sh" --src="$T/src/deploy" --dest="$T/dest2" 2>&1)"
[[ "$out" == *"not installed"* ]] && ok "no vendor scripts: stated, not fatal" || bad "absent vendor: $out"
# update.sh refreshes the root-owned copy only from a verified git commit (review IR16), never from the web-writable tree
grep -q 'rivetit_extract_deploy_from_commit' "$D/update.sh" && ! grep -q -- '--src="${APP_DIR}/deploy"' "$D/update.sh" && ok "update.sh refreshes from a verified commit, not from the working tree" || bad "update.sh refresh"
# 6. a manifest-named PG member cannot be a path
grep -q 'unusable PostgreSQL dump member' "$D/restore.sh" && ok "restore.sh: manifest dump member must be a plain file name" || bad "member check missing"
for f in "$D"/*.sh "$D"/lib/*.sh; do bash -n "$f" || bad "bash -n $f"; done
for f in "$D"/lib/safe_zip_extract.php "$D"/lib/admin_auth_check.php "$D"/lib/backup_integrity_verify.php; do php -l "$f" >/dev/null || bad "php -l $f"; done
exit $fail
