#!/usr/bin/env bash
# IT-RT15: (1) backup.sh exit 5 = refused dump, 6 = dump check did not complete; (2) restore.sh / restore_admin_zip.sh do NOT abort on 3-6 (warn, keep the archive and,
# in --admin-user mode, the auto-generated passphrase), unless --strict-safety-backup; a hard failure still aborts; (3) update.sh stops on 5 and on 6 with distinct messages;
# (4) CLI retention keeps the newest restorable archive when the newer ones are marked unrestorable. BEFORE: RIVETIT_RT15_BEFORE=1 uses the 7a4c2fd03 scripts. No database.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
W="$(mktemp -d /tmp/rt15s.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP; mkdir -p "$W/tmp"; export TMPDIR="$W/tmp"   # IT-RT17: mktemp files of the tools under test land in $W and go with it
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
BEF="${RIVETIT_RT15_BEFORE:-0}"; src(){ if [[ "$BEF" == 1 ]]; then git -C "$ROOT" show "7a4c2fd03:$1"; else cat "$ROOT/$1"; fi; }
[[ "$BEF" == 1 ]] && echo "(BEFORE: 7a4c2fd03 scripts)"
mkdir -p "$W/app/backups"
# --- (1) exit codes of backup_post_steps
EXTRAS="$W/extras.sh"; src deploy/lib/backup_extras.sh > "$EXTRAS"; printf x > "$W/backup-x.tar.gz.enc"; : > "$W/app/config.php"
post(){ # KIND -> status
  ( set +e; SCRIPT_DIR="$ROOT/deploy"; . "$EXTRAS"; APP_DIR="$W/app"; DEST="$W"; BACKUP_STARTED_TS=1; RETENTION_DAYS=7; BACKUP_PG_INCLUDED=0; OFFSITE_ENABLED=0; OFFSITE_CONFIG=/nonexistent; BACKUP_SNAPSHOT_MISSING=0
    BACKUP_RESULT_FILE="$W/backup-x.tar.gz.enc"; backup_write_checksum(){ :; }; backup_cleanup_checksums(){ :; }; success(){ :; }; warn(){ :; }; error(){ :; }; info(){ :; }; as_app_user(){ :; }
    BACKUP_DUMP_CHECK_ERROR="x"; BACKUP_DUMP_CHECK_KIND="$1"; backup_post_steps; echo $? ) | tail -1; }
[[ "$(post refused)" == 5 ]] && ok "refused dump: 5" || bad "refused: $(post refused)"
[[ "$(post incomplete)" == 6 ]] && ok "check did not complete: 6" || bad "incomplete: $(post incomplete)"
# --- (2) restore tools
mkdir -p "$W/bin"; cat > "$W/trust.sh" <<'S'
announce(){ :; }; success(){ echo "SUCCESS"; }; warn(){ echo "WARN: $*" | cut -c1-70; }; info(){ :; }
die(){ echo "DIE: $*" | cut -c1-70; exit 9; }; register_tmpfile(){ :; }; gen_secret(){ echo generated-secret; }
S
src deploy/lib/common.sh | awk '/^rivetit_safety_backup_verdict\(\) \{/,/^}/' > "$W/verdict.sh"
rbody(){ src "$1" | awk '/^run_pre_restore_backup\(\) \{/,/^}/'; }
mkbackup(){ # EXIT [writes archive]
  printf '#!/bin/bash\nfor a in "$@"; do case "$a" in --result-file=*) RF="${a#*=}";; esac; done\nmkdir -p "$APP/backups"; [ "%s" = nowrite ] || { : > "$APP/backups/backup-db-1.tar.gz.enc"; [ -n "${RF:-}" ] && printf "%%s\\n" "$APP/backups/backup-db-1.tar.gz.enc" > "$RF"; }\nexit %s\n' "${2:-write}" "$1" > "$W/backup.sh"; chmod 755 "$W/backup.sh"; }
runres(){ # SCRIPT EXIT STRICT [admin]
  local body; body="$(rbody "$1")"
  ( set +e; export APP="$W/app"; SCRIPT_DIR="$W"; APP_DIR="$W/app"; PASSPHRASE_FILE="${4:-}"; NO_PRE_RESTORE_BACKUP_CONFIRMED=0; STRICT_SAFETY_BACKUP="$3"
    mkdir -p "$W/stage"; export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"; [[ "$BEF" == 1 ]] || . "$ROOT/deploy/lib/common.sh" 2>/dev/null
    . "$W/trust.sh"; [[ -s "$W/verdict.sh" ]] && . "$W/verdict.sh"; rivetit_path_trusted(){ return 0; }; chown(){ :; }
    rm -f "$W/app/backups/"*; mkbackup "$2"
    eval "$body"; run_pre_restore_backup; echo "ENDED rc=$?"; ls "$W/app/backups" | tr '\n' ' ' ) 2>&1; }
for script in deploy/restore.sh deploy/restore_admin_zip.sh; do
  n="${script#deploy/}"; pp=""; [[ "$n" == restore.sh ]] && { printf pw > "$W/pp"; pp="$W/pp"; }
  out="$(runres "$script" 5 0 "$pp")"; [[ "$out" == *"ENDED rc=0"* ]] && ok "$n: backup.sh exit 5 does not abort the restore" || bad "$n exit 5: $out"
  out="$(runres "$script" 6 0 "$pp")"; [[ "$out" == *"ENDED rc=0"* ]] && ok "$n: exit 6 does not abort" || bad "$n exit 6: $out"
  out="$(runres "$script" 5 1 "$pp")"; [[ "$out" == DIE:* || "$out" == *"DIE:"* ]] && ok "$n: --strict-safety-backup stops on 5" || bad "$n strict 5: $out"
  out="$(runres "$script" 1 0 "$pp")"; [[ "$out" == *"DIE:"* ]] && ok "$n: a hard failure (exit 1) still aborts" || bad "$n exit 1: $out"
done
out="$(runres deploy/restore_admin_zip.sh 5 0 "")"
[[ "$out" == *"ENDED rc=0"* && "$out" == *"backup-db-1.tar.gz.enc.passphrase"* ]] && ok "admin-zip --admin-user mode: exit 5 keeps the generated passphrase next to the archive" || bad "passphrase kept: $out"
out="$(runres deploy/restore_admin_zip.sh 5 1 "")"
[[ "$out" == *"DIE:"* ]] && ok "admin-zip strict + exit 5: stops" || bad "strict: $out"
# --- (3) update.sh
UPD="$W/upd.sh"; src deploy/update.sh | awk '/^run_pre_update_backup\(\) \{/,/^}/' > "$UPD"
# exit 7 = archive without uploads/: update.sh goes on with a warning, a restore's safety backup does not count it
out="$( ( set +e; SCRIPT_DIR="$W"; RIVETIT_TRUSTED_DIR=/nonexistent; APP_DIR=/app; PASSPHRASE_FILE=/pp; ACCEPT_UNVERIFIED_BACKUP=0; announce(){ :; }; success(){ echo SUCCESS; }; warn(){ echo "WARN $*"; }; die(){ echo "DIE: $*"; exit 9; }; printf '#!/bin/sh\nexit 7\n' > "$W/backup.sh"; chmod 755 "$W/backup.sh"; . "$UPD"; run_pre_update_backup; echo "CONT" ) 2>&1 | tr '\n' ' ')"
[[ "$out" == *"NOT uploads/"*CONT* && "$out" != *DIE* && "$out" != *SUCCESS* ]] && ok "update.sh: exit 7 goes on with a warning" || bad "update.sh exit 7: $out"
[[ "$(bash -c 'source "$1/deploy/lib/common.sh"; rivetit_safety_backup_verdict 7 0' _ "$ROOT")" == fail ]] && ok "a restore does not take exit 7 as a safety backup" || bad "safety verdict 7"
# backup.sh ends with 7 only when the missing files are the one problem
post() { bash -c 'SCRIPT_DIR="$1/deploy"; source "$1/deploy/lib/common.sh"; source "$1/deploy/lib/backup_extras.sh"; set +e
    BACKUP_RESULT_FILE="$2/a.enc"; : > "$2/a.enc"; DEST="$2"; OFFSITE_ENABLED=0; OFFSITE_CONFIG=none; BACKUP_SNAPSHOT_MISSING=$4; BACKUP_DUMP_CHECK_ERROR="$5"; BACKUP_DUMP_CHECK_KIND=refused
    BACKUP_UPLOADS_ERROR="$3"; backup_report_status() { :; }; backup_post_steps >/dev/null 2>&1; echo $?' _ "$ROOT" "$W" "$@"; }
got="$(post "" 0 "") $(post "no uploads" 0 "") $(post "no uploads" 1 "") $(post "no uploads" 0 "refused")"
[[ "$got" == "0 7 4 5" ]] && ok "backup.sh: exit 7 for missing uploads, another verdict comes first" || bad "codes: $got"
# an archive without uploads/ is never the one retention keeps in place of a complete one
CL2="$W/cl2.sh"; src deploy/backup.sh | awk '/^cleanup_old_backups\(\) \{/,/^}/' > "$CL2"
mkdir "$W/keep"; : > "$W/keep/backup-db-20260101T000000Z.tar.gz.enc"; : > "$W/keep/backup-db-20260102T000000Z.tar.gz.enc"; : > "$W/keep/backup-db-20260102T000000Z.tar.gz.enc.nouploads"
touch -d '40 days ago' "$W/keep/backup-db-20260101T000000Z.tar.gz.enc"; touch -d '30 days ago' "$W/keep/backup-db-20260102T000000Z.tar.gz.enc"
bash -c 'set -euo pipefail; DEST="$1" RETENTION_DAYS=14; info(){ :; }; warn(){ :; }; rivetit_stage_root(){ echo "$DEST/none"; }; . "$2"; cleanup_old_backups' _ "$W/keep" "$CL2"
[[ -f "$W/keep/backup-db-20260101T000000Z.tar.gz.enc" && ! -e "$W/keep/backup-db-20260102T000000Z.tar.gz.enc" ]] && ok "retention keeps the newest complete backup, not a newer one without uploads/" || bad "retention: $(ls "$W/keep")"
for code in 5 6 1 0; do
  out="$( ( set +e; SCRIPT_DIR="$W"; RIVETIT_TRUSTED_DIR=/nonexistent; APP_DIR=/app; PASSPHRASE_FILE=/pp; ACCEPT_UNVERIFIED_BACKUP=0; announce(){ :; }; success(){ echo SUCCESS; }; warn(){ :; }; die(){ echo "DIE: $*"; exit 9; }
     printf '#!/bin/sh\nexit %s\n' "$code" > "$W/backup.sh"; chmod 755 "$W/backup.sh"; . "$UPD"; run_pre_update_backup ) 2>&1)"
  case "$code" in
    5) [[ "$out" == DIE:*REFUSED* ]] && ok "update.sh: 5 stops (REFUSED)" || bad "upd 5: $out";;
    6) [[ "$out" == DIE:*did\ not\ complete* ]] && ok "update.sh: 6 stops with its own message" || bad "upd 6: ${out:0:100}";;
    1) [[ "$out" == DIE:*exited\ 1* ]] && ok "update.sh: 1 stops generic" || bad "upd 1: $out";;
    0) [[ "$out" == SUCCESS ]] && ok "update.sh: 0 goes on" || bad "upd 0: $out";;
  esac
done
# --- (4) CLI retention
CL="$W/cl.sh"; src deploy/backup.sh | awk '/^cleanup_old_backups\(\) \{/,/^}/' > "$CL"
D="$W/dest"; mkdir -p "$D"
mk(){ : > "$D/$1"; touch -d "$2 days ago" "$D/$1"; }
mk backup-db-A.tar.gz.enc 40; mk backup-db-B.tar.gz.enc 30; mk backup-db-C.tar.gz.enc 20; : > "$D/backup-db-C.tar.gz.enc.unrestorable"; mk backup-db-D.tar.gz.enc 1; : > "$D/backup-db-D.tar.gz.enc.unrestorable"
( set +e; DEST="$D"; RETENTION_DAYS=14; info(){ :; }; rivetit_stage_root(){ echo "$W/stage"; }; mkdir -p "$W/stage"; . "$CL"; cleanup_old_backups ) >/dev/null 2>&1
left="$(ls "$D" | tr '\n' ' ')"
if [[ "$BEF" == 1 ]]; then [[ "$left" != *backup-db-B.tar.gz.enc* ]] && echo "(before: nothing restorable survives: $left)"; else
[[ "$left" == *backup-db-B.tar.gz.enc* && "$left" != *backup-db-A.tar.gz.enc* && "$left" != *backup-db-C.tar.gz.enc* && "$left" == *backup-db-D.tar.gz.enc.unrestorable* ]] && ok "retention keeps the newest restorable archive (B), ages out the rest ($left)" || bad "retention: $left"; fi
exit "$fail"
