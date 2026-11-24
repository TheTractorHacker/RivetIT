#!/usr/bin/env bash
# install.sh --restore-from pass-through of --allow-unsigned / --settings-key-file / --allow-unauthenticated: the REAL parse_args,
# validate_restore_args and argument builders, with the restore scripts stubbed (they record their argv). full-restore-deploy.sh forwards the flags.
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis (this test runs php)
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cp -r "$ROOT/deploy" "$T/deploy"; rm -rf "$T/deploy/stress"; D="$T/deploy"; chmod -R go-w "$T"
sed '$d' "$ROOT/deploy/install.sh" > "$D/install_fn.sh"
: > "$T/a.zip"; : > "$T/a.tar.gz.enc"; : > "$T/pp"; : > "$T/skey"
for n in restore restore_admin_zip; do printf '#!/bin/bash\nprintf "%%s\\n" "$@" > "%s/%s.argv"\n' "$T" "$n" > "$D/$n.sh"; chmod +x "$D/$n.sh"; done
# run <args...>: parse + validate + build + call the stub like run_app_restore does; prints the stub argv or the refusal
run(){ bash -c '
  source "'"$D"'/install_fn.sh"; set +e +x
  die(){ echo "DIE: $*"; exit 9; }
  APP_DIR=/app; SCRIPT_DIR="'"$D"'"; NEED_CERTBOT=0
  parse_args "$@"; validate_restore_args
  if [[ "${RESTORE_FROM}" == *.zip ]]; then build_zip_restore_args a; "${SCRIPT_DIR}/restore_admin_zip.sh" "${a[@]}"; cat "'"$T"'/restore_admin_zip.argv"
  else build_tar_restore_args a; "${SCRIPT_DIR}/restore.sh" "${a[@]}"; cat "'"$T"'/restore.argv"; fi' _ "$@" 2>&1; }
BASE=(--domain=x.example.com --non-interactive --email=a@b.c)
out="$(run "${BASE[@]}" --restore-from="$T/a.zip" --restore-passphrase-file="$T/pp" --allow-unsigned --settings-key-file="$T/skey")"
[[ "$out" == *--allow-unsigned* && "$out" == *"--settings-key-file=$T/skey"* && "$out" == *"--passphrase-file=$T/pp"* && "$out" == *--confirm-restore* ]] && ok "zip: --allow-unsigned and --settings-key-file reach restore_admin_zip.sh" || bad "zip args: $out"
out="$(run "${BASE[@]}" --restore-from="$T/a.zip")"
[[ "$out" != *--allow-unsigned* && "$out" != *--settings-key-file* ]] && ok "zip: nothing extra without the flags (never the default)" || bad "zip default: $out"
out="$(run "${BASE[@]}" --restore-from="$T/a.tar.gz.enc" --restore-passphrase-file="$T/pp" --allow-unauthenticated --settings-key-file="$T/skey")"
[[ "$out" == *--allow-unauthenticated* && "$out" == *"--settings-key-file=$T/skey"* && "$out" == *"--passphrase-file=$T/pp"* ]] && ok "archive: --allow-unauthenticated and --settings-key-file reach restore.sh" || bad "tar args: $out"
out="$(run "${BASE[@]}" --restore-from="$T/a.tar.gz.enc" --restore-passphrase-file="$T/pp")"
[[ "$out" != *--allow-unauthenticated* && "$out" != *--allow-unsigned* ]] && ok "archive: nothing extra without the flags" || bad "tar default: $out"
out="$(run "${BASE[@]}" --restore-from="$T/a.tar.gz.enc" --restore-passphrase-file="$T/pp" --allow-unsigned)"
[[ "$out" == DIE*allow-unsigned* ]] && ok "--allow-unsigned with an archive is refused" || bad "mismatch1: $out"
out="$(run "${BASE[@]}" --restore-from="$T/a.zip" --allow-unauthenticated)"
[[ "$out" == DIE*allow-unauthenticated* ]] && ok "--allow-unauthenticated with a zip is refused" || bad "mismatch2: $out"
out="$(run "${BASE[@]}" --allow-unsigned)"
[[ "$out" == DIE*restore-from* ]] && ok "pass-through flag without --restore-from is refused" || bad "no restore-from: $out"
out="$(run "${BASE[@]}" --restore-from="$T/a.zip" --settings-key-file="$T/nope")"
[[ "$out" == DIE*settings-key-file* ]] && ok "missing settings key file is refused" || bad "missing key: $out"
# IT-RT4: --keyfile is validated at argument time, and its pieces fit together
out="$(run "${BASE[@]}" --keyfile=relative/keys.json)"; [[ "$out" == DIE*absolute* ]] && ok "--keyfile with a relative path is refused up front" || bad "relative keyfile: $out"
out="$(run "${BASE[@]}" --restore-from="$T/a.zip" --keyfile=/etc/rivetit/x.json)"; [[ "$out" == DIE*restore-from* ]] && ok "--keyfile together with --restore-from is refused" || bad "keyfile+restore: $out"
out="$(run "${BASE[@]}" --use-existing-keyfile)"; [[ "$out" == DIE*"--keyfile"* ]] && ok "--use-existing-keyfile without --keyfile is refused" || bad "use-existing alone: $out"
h="$(bash -c 'source "'"$D"'/install_fn.sh"; print_help' 2>&1)"
[[ "$h" == *--use-existing-keyfile* && "$h" == *"creates it as root"* ]] && ok "usage documents --use-existing-keyfile and who creates the file" || bad "keyfile usage"
# the function that makes the file: an existing one needs --use-existing-keyfile; the PHP it runs really produces a key ring
kf="$T/own/keys.json"; mkdir -p "$T/own"; : > "$kf"
out="$(bash -c 'source "'"$D"'/install_fn.sh"; set +e +x; die(){ echo "DIE: $*"; exit 9; }; APP_DIR=/app; KEYFILE_ARG="'"$kf"'"; USE_EXISTING_KEYFILE_ARG=0; create_instance_keyfile' 2>&1)"
[[ "$out" == DIE*use-existing-keyfile* ]] && ok "an existing key file is refused without --use-existing-keyfile (with a message that names the flag)" || bad "existing keyfile: $out"
out="$(bash -c 'source "'"$D"'/install_fn.sh"; set +e +x; die(){ echo "DIE: $*"; exit 9; }; APP_DIR=/app; KEYFILE_ARG="'"$kf"'"; USE_EXISTING_KEYFILE_ARG=1; create_instance_keyfile' 2>&1)"
[[ "$out" == *"Using the existing key file"* ]] && ok "... and used when --use-existing-keyfile is given" || bad "use existing: $out"
out="$(bash -c 'source "'"$D"'/install_fn.sh"; set +e +x; die(){ echo "DIE: $*"; exit 9; }; APP_DIR=/var/www/x; KEYFILE_ARG=/var/www/x/keys.json; USE_EXISTING_KEYFILE_ARG=0; create_instance_keyfile' 2>&1)"
[[ "$out" == DIE*"inside the application folder"* ]] && ok "a key file path inside the app folder is refused by the installer too" || bad "inside app: $out"
snip="$(sed -n "s/.*php -r '\(require [^']*\)'.*/\1/p" "$ROOT/deploy/install.sh" | head -1)"
VEND="$(php -r 'require $argv[1] . "/tests/support/test_db_guard.php"; echo rivetitTestUsableVendor($argv[1]);' "$ROOT" 2>/dev/null)"
if [[ -n "$snip" && -n "$VEND" ]]; then
  mkdir -p "$T/fakeapp"; ln -sfn "$VEND" "$T/fakeapp/vendor"
  php -r "$snip" "$T/fakeapp" "$T/gen-keys.json" >/dev/null 2>&1; [[ -s "$T/gen-keys.json" ]] && ok "the PHP the installer runs as www-data creates a key ring file at an explicit path (no config.php needed)" || bad "generate snippet"
else echo "SKIP key generation snippet (no usable vendor/: set RIVETIT_TEST_VENDOR)"; fi
# usage text + full-restore-deploy.sh forwarding
h="$(bash -c 'source "'"$D"'/install_fn.sh"; print_help' 2>&1)"
[[ "$h" == *--allow-unsigned* && "$h" == *--allow-unauthenticated* && "$h" == *--settings-key-file* ]] && ok "install.sh usage documents the three flags" || bad "usage"
grep -q 'case "${arg}" in' "$ROOT/deploy/full-restore-deploy.sh" && ! sed -n '/^for arg in/,/^done/p' "$ROOT/deploy/full-restore-deploy.sh" | grep -q 'allow-unsigned\|allow-unauthenticated\|settings-key-file' && ok "full-restore-deploy.sh does not swallow them (falls into PASSTHROUGH_ARGS)" || bad "full-restore swallows"
sed -n '/^print_help/,/^EOF/p' "$ROOT/deploy/full-restore-deploy.sh" | grep -q -- '--allow-unsigned' && ok "full-restore-deploy.sh help documents them" || bad "full-restore help"
exit $fail
