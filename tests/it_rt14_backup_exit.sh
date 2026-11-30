#!/usr/bin/env bash
# IT-RT14: deploy/backup.sh's final step exits 5 when the dump check refused the dump (archive written and reported), 0 when it passed; update.sh's pre-update
# backup gate stops on 5 with its own message. BEFORE: RIVETIT_RT14_BEFORE=1 sources the 02be8df52 backup_extras.sh (exit 0 on a refused dump). No database; stubs only.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
W="$(mktemp -d /tmp/rt14e.XXXXXX)"; trap 'rm -rf "$W"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$W/app" "$W/lib"; : > "$W/app/config.php"; : > "$W/lib/backup_status.php"
printf 'x' > "$W/backup-x.tar.gz.enc"
EXTRAS="$ROOT/deploy/lib/backup_extras.sh"
[[ "${RIVETIT_RT14_BEFORE:-0}" == 1 ]] && { git -C "$ROOT" show 02be8df52:deploy/lib/backup_extras.sh > "$W/extras_old.sh"; EXTRAS="$W/extras_old.sh"; echo "(BEFORE)"; }
run(){ # DUMP_ERR OFFSITE_ENABLED -> exit status of backup_post_steps
  ( set +e; SCRIPT_DIR="$ROOT/deploy"; . "$EXTRAS"
    APP_DIR="$W/app"; DEST="$W"; BACKUP_STARTED_TS=1; RETENTION_DAYS=7; BACKUP_PG_INCLUDED=0; OFFSITE_ENABLED=0; OFFSITE_CONFIG=/nonexistent; BACKUP_SNAPSHOT_MISSING=0
    BACKUP_RESULT_FILE="$W/backup-x.tar.gz.enc"
    backup_write_checksum(){ :; }; backup_cleanup_checksums(){ :; }; success(){ :; }; warn(){ :; }; error(){ :; }; info(){ :; }
    as_app_user(){ shift; shift; printf '%s\n' "$*" >> "$W/calls"; }
    BACKUP_DUMP_CHECK_ERROR="$1"
    backup_post_steps; echo $? )
}
: > "$W/calls"
rc="$(run "the backup was written, but its database dump would be refused by the restore tools: line 9: X" | tail -1)"
[[ "$rc" == 5 ]] && ok "refused dump: backup_post_steps returns 5" || bad "refused dump: rc=$rc"
grep -q -- '--ok=0' "$W/calls" && ok "and the run was reported ok=0" || bad "report: $(cat "$W/calls")"
rc="$(run "" | tail -1)"; [[ "$rc" == 0 ]] && ok "clean dump: 0" || bad "clean: rc=$rc"
# an off-site failure keeps its own code (3), it is not hidden by the 5
rc="$( ( set +e; SCRIPT_DIR="$ROOT/deploy"; . "$EXTRAS"; APP_DIR="$W/app"; DEST="$W"; BACKUP_STARTED_TS=1; RETENTION_DAYS=7; BACKUP_PG_INCLUDED=0; OFFSITE_ENABLED=1; OFFSITE_CONFIG=/nonexistent; BACKUP_SNAPSHOT_MISSING=0
  BACKUP_RESULT_FILE="$W/backup-x.tar.gz.enc"; backup_write_checksum(){ :; }; backup_cleanup_checksums(){ :; }; success(){ :; }; warn(){ :; }; error(){ :; }; info(){ :; }; as_app_user(){ :; }
  offsite_load_config(){ return 1; }; BACKUP_DUMP_CHECK_ERROR="refused"; backup_post_steps; echo $? ) | tail -1)"
# IT-RT17: the dump verdict wins (5): update.sh --accept-unverified-backup must not let a refused dump through because the off-site copy failed too
if [[ "${RIVETIT_RT14_BEFORE:-0}" == 1 ]]; then [[ "$rc" == 3 ]] && ok "off-site failure + refused dump: 3 (old behaviour)" || bad "offsite+refused: rc=$rc"
else [[ "$rc" == 5 ]] && ok "off-site failure + refused dump: 5 (the dump verdict wins, both are reported)" || bad "offsite+refused: rc=$rc"; fi
# update.sh: the gate stops on 5 with its own message (function extracted, backup.sh stubbed)
UPD="$ROOT/deploy/update.sh"; [[ "${RIVETIT_RT14_BEFORE:-0}" == 1 ]] && { git -C "$ROOT" show 02be8df52:deploy/update.sh > "$W/update_old.sh"; UPD="$W/update_old.sh"; }
body="$(awk '/^run_pre_update_backup\(\) \{/,/^}/' "$UPD")"
for code in 0 5 1; do
  out="$( ( set +e; SCRIPT_DIR="$W"; RIVETIT_TRUSTED_DIR=/nonexistent; APP_DIR=/app; PASSPHRASE_FILE=/pp; ACCEPT_UNVERIFIED_BACKUP=0; announce(){ :; }; success(){ echo "SUCCESS"; }; warn(){ :; }
     die(){ echo "DIE: $*"; exit 9; }
     printf '#!/bin/sh\nexit %s\n' "$code" > "$W/backup.sh"; chmod 755 "$W/backup.sh"
     eval "$body"; run_pre_update_backup ) 2>&1)"
  case "$code" in
    0) [[ "$out" == SUCCESS ]] && ok "backup.sh exit 0: the update goes on" || bad "exit 0: $out";;
    5) [[ "$out" == DIE:*REFUSED* ]] && ok "backup.sh exit 5: the update stops ('${out:0:60}...')" || bad "exit 5: $out";;
    1) [[ "$out" == DIE:*exited\ 1* ]] && ok "backup.sh exit 1: the update stops with the generic message" || bad "exit 1: $out";;
  esac
done
exit "$fail"
