#!/usr/bin/env bash
# IT-DS-twin-RR3: root never opens a web-writable path before checking its type. Real FIFOs (mkfifo), real symlinks to FIFOs and to /dev
# nodes, real hard links; the REAL common.sh functions (rivetit_check_key_file, load_settings_key_file, rivetit_safe_read_file). Every
# call runs under `timeout 5`, so a hang is a failure (rc 124). COMMON=<path> tests another common.sh (fails on the pre-fix copy).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; COMMON="${COMMON:-$ROOT/deploy/lib/common.sh}"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 700 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$T/app"; echo "<?php" > "$T/app/config.php"
key="$(head -c16 /dev/urandom | xxd -p)"; printf '# k\n%s\n' "$key" > "$T/good.settings-key"
mkfifo "$T/fifo.settings-key"; ln -s "$T/fifo.settings-key" "$T/linkfifo.settings-key"; ln -s /dev/zero "$T/dev.settings-key"
sh_(){ timeout 5 bash -c 'source "$1"; APP_DIR="$2"; shift 2; "$@"' _ "$COMMON" "$T/app" "$@" 2>&1; }
for f in fifo linkfifo dev; do
    o="$(sh_ rivetit_check_key_file "$T/$f.settings-key" k)"; rc=$?
    [[ $rc -ne 124 && $rc -ne 0 ]] && ok "rivetit_check_key_file refuses $f without hanging (rc $rc)" || bad "rivetit_check_key_file on $f: rc=$rc $o"
    o="$(sh_ load_settings_key_file "$T/$f.settings-key")"; rc=$?
    [[ $rc -ne 124 && $rc -ne 0 ]] && ok "load_settings_key_file refuses $f without hanging (rc $rc)" || bad "load_settings_key_file on $f: rc=$rc $o"
done
# the safe reader itself
if declare -F >/dev/null && grep -q '^rivetit_safe_read_file()' "$COMMON"; then
    o="$(sh_ rivetit_safe_read_file "$T/good.settings-key" 65536)"; grep -q "$key" <<<"$o" && ok "safe reader returns a regular file's content" || bad "safe reader lost the content: $o"
    o="$(sh_ rivetit_safe_read_file "$T/fifo.settings-key")"; rc=$?; [[ $rc -ne 0 && $rc -ne 124 ]] && ok "safe reader refuses a FIFO (no open)" || bad "safe reader on FIFO rc=$rc"
    ln "$T/good.settings-key" "$T/hard"; o="$(sh_ rivetit_safe_read_file "$T/hard")"; rc=$?; [[ $rc -ne 0 ]] && ok "safe reader refuses a hard-linked file" || bad "hard link read"; rm -f "$T/hard"
    head -c 70000 /dev/zero | tr '\0' a > "$T/big"; o="$(sh_ rivetit_safe_read_file "$T/big")"; rc=$?; [[ $rc -ne 0 ]] && ok "safe reader enforces the size cap" || bad "big file read"
    # the swap race: a FIFO swapped in AFTER the lstat check must not hang root (O_NONBLOCK + timeout) and must not be returned as content
    printf '#!/bin/bash\n# stat shim: after the first lstat of the target, replace it with a FIFO\n/usr/bin/stat "$@"; r=$?; if [[ "$*" == *"%%F"* && "$*" == *swap.key* && ! -p "'"$T"'/swap.key" ]]; then rm -f "'"$T"'/swap.key"; mkfifo "'"$T"'/swap.key"; fi; exit $r\n' > "$T/stat"; mkdir -p "$T/shim"; mv "$T/stat" "$T/shim/stat"; chmod +x "$T/shim/stat"
    echo "$key" > "$T/swap.key"
    o="$(PATH="$T/shim:$PATH" sh_ rivetit_safe_read_file "$T/swap.key")"; rc=$?
    [[ $rc -ne 0 && $rc -ne 124 ]] && ok "a FIFO swapped in after the check neither hangs nor is read (rc $rc)" || bad "swap race: rc=$rc"
else
    bad "rivetit_safe_read_file does not exist"
fi
# the drill's sidecar copy and the .sha256 read go through the safe reader
grep -q 'rivetit_safe_read_file "${KEY_FILE}"' "$ROOT/deploy/restore_drill.sh" && ok "restore_drill.sh reads the sidecar key via the safe reader" || bad "restore_drill key read"
grep -q 'rivetit_safe_read_file "${BACKUP_FILE}.sha256"' "$ROOT/deploy/restore_drill.sh" && ok "restore_drill.sh reads .sha256 via the safe reader" || bad "restore_drill sha read"
# restore_drill.sh end to end with a FIFO sidecar: never hangs (the real script needs root; here only the guard is exercised)
exit $fail
