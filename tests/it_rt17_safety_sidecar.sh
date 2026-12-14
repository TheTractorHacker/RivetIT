#!/usr/bin/env bash
# IT-RT17 (lane B): restore_admin_zip.sh: (1) a safety backup whose auto-generated passphrase could not be saved is NOT reported as completed successfully, and
# --strict-safety-backup stops the restore; (2) a trusted staging directory that cannot be created is a hard stop (mktemp must not fall back to /tmp).
# BEFORE: RIVETIT_RT17_BEFORE=1 uses the 4ec67ecea scripts. No database, no root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"   # RR4-9: the isolation env (tests/redis_isolation_scan.php enforces it for every test that runs php)
W="$(mktemp -d /tmp/rt17s.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP; mkdir -p "$W/tmp"; export TMPDIR="$W/tmp"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
command -v php >/dev/null || { echo "SKIP: needs php"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
BEF="${RIVETIT_RT17_BEFORE:-0}"; src(){ if [[ "$BEF" == 1 ]]; then git -C "$ROOT" show "4ec67ecea:$1"; else cat "$ROOT/$1"; fi; }
[[ "$BEF" == 1 ]] && echo "(BEFORE: 4ec67ecea scripts)"
mkdir -p "$W/tree" "$W/app/uploads" "$W/app/backups" "$W/stage"
cp -a "$ROOT/deploy" "$W/tree/deploy"
for f in deploy/restore_admin_zip.sh deploy/lib/common.sh; do src "$f" > "$W/tree/$f"; done
cat > "$W/trust.sh" <<'S'
announce(){ :; }; success(){ echo SUCCESS; }; warn(){ echo "WARN: $*" | cut -c1-110; }; info(){ :; }
die(){ echo "DIE: $*" | cut -c1-110; exit 9; }; register_tmpfile(){ :; }; gen_secret(){ echo generated-secret; }
S
printf '#!/bin/bash\nfor a in "$@"; do case "$a" in --result-file=*) RF="${a#*=}";; esac; done\nA="$APP/backups/backup-db-20260101T000000Z.tar.gz.enc"\n: > "$A"\n[ -n "${RF:-}" ] && printf "%%s\\n" "$A" > "$RF"\nexit 0\n' > "$W/backup.sh"; chmod 755 "$W/backup.sh"
body="$(awk '/^run_pre_restore_backup\(\) \{/,/^}/' "$W/tree/deploy/restore_admin_zip.sh")"
run(){ # <strict 0|1>
  ( set +e; export APP="$W/app" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"; SCRIPT_DIR="$W"; APP_DIR="$W/app"; PASSPHRASE_FILE=""; NO_PRE_RESTORE_BACKUP_CONFIRMED=0; STRICT_SAFETY_BACKUP="$1"
    . "$W/tree/deploy/lib/common.sh" 2>/dev/null; . "$W/trust.sh"; rivetit_path_trusted(){ return 0; }; chown(){ :; }
    eval "$body"; run_pre_restore_backup; echo "ENDED rc=$?" ) 2>&1; }
# the sidecar name is taken by a DIRECTORY (the web user planted it): the passphrase cannot be saved
rm -rf "$W/app/backups/"*; mkdir "$W/app/backups/backup-db-20260101T000000Z.tar.gz.enc.passphrase"
o="$(run 0)"
[[ "$o" != *SUCCESS* && "$o" == *"NOT usable"* && "$o" == *"ENDED rc=0"* ]] && ok "passphrase not saved: no 'completed successfully', loud warning, restore may go on" || bad "non-strict: $o"
rm -rf "$W/app/backups/"*; mkdir "$W/app/backups/backup-db-20260101T000000Z.tar.gz.enc.passphrase"
o="$(run 1)"
[[ "$o" == *"DIE:"*"passphrase could not be saved"* ]] && ok "--strict-safety-backup: an unsaved passphrase stops the restore" || bad "strict: $o"
# the normal path still reports success
rm -rf "$W/app/backups/"*
o="$(run 0)"; [[ "$o" == *SUCCESS* && -f "$W/app/backups/backup-db-20260101T000000Z.tar.gz.enc.passphrase" ]] && ok "normal path: sidecar saved and success reported" || bad "normal: $o"
# stage root refused: hard stop
rm -rf "$W/app/backups/"*
o="$( ( set +e; export APP="$W/app" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"; SCRIPT_DIR="$W"; APP_DIR="$W/app"; PASSPHRASE_FILE=""; NO_PRE_RESTORE_BACKUP_CONFIRMED=0; STRICT_SAFETY_BACKUP=0
    . "$W/tree/deploy/lib/common.sh" 2>/dev/null; . "$W/trust.sh"; rivetit_stage_root(){ echo "refused: untrusted" >&2; exit 1; }; chown(){ :; }
    eval "$body"; run_pre_restore_backup; echo "ENDED rc=$?" ) 2>&1 )"
[[ "$o" == *DIE:* && "$o" != *"ENDED"* ]] && ok "no trusted stage root: the run stops (no fallback to /tmp)" || bad "stage root: $o"
exit $fail
