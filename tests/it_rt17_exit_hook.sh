#!/usr/bin/env bash
# IT-RT17 (lane B): backup.sh exit hook + exit-code precedence. (1) an early failure reports THIS run's message, never the last [FAIL] line of the shared log that an older run wrote;
# an early failure also leaves a log line; (2) a refused (5) / unchecked (6) dump is never masked by 3 (off-site failed) or 4 (no snapshot).
# BEFORE: RIVETIT_RT17_BEFORE=1 uses the 4ec67ecea scripts. No database, no root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
W="$(mktemp -d /tmp/rt17e.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
BEF="${RIVETIT_RT17_BEFORE:-0}"; src(){ if [[ "$BEF" == 1 ]]; then git -C "$ROOT" show "4ec67ecea:$1"; else cat "$ROOT/$1"; fi; }
[[ "$BEF" == 1 ]] && echo "(BEFORE: 4ec67ecea scripts)"
mkdir -p "$W/deploy/lib"; cp -a "$ROOT/deploy/lib/." "$W/deploy/lib/"
for f in deploy/lib/common.sh deploy/lib/backup_extras.sh; do src "$f" > "$W/$f"; done
run(){ # run <scenario> in a clean shell; prints the captured report args
  ( set +e +u; SCRIPT_DIR="$W/deploy"; APP_DIR="$W/app"; DEST="$W/app/backups"; RETENTION_DAYS=30; OFFSITE_ENABLED=0; OFFSITE_CONFIG=/nonexistent; BACKUP_SNAPSHOT_MISSING=0
    LOG_FILE="$W/log"; printf '[FAIL] OLD RUN ERROR FROM LAST WEEK\n' > "$LOG_FILE"
    . "$W/deploy/lib/common.sh" 2>/dev/null; . "$W/deploy/lib/backup_extras.sh"
    backup_report_status(){ echo "REPORT ok=$1 err=${2:-}"; }
    "$@" ) 2>&1
}
s_early(){ backup_exit_hook 1; }
o="$(run s_early)"; [[ "$o" == *"OLD RUN ERROR"* ]] && bad "early failure reported the previous run's error: $o" || ok "early failure does not report an older run's [FAIL] line ($o)"
s_msg(){ error "Cannot read config.php" 2>/dev/null; backup_exit_hook 1; }
o="$(run s_msg)"; [[ "$o" == *"err=Cannot read config.php"* ]] && ok "the failure of THIS run is reported ($o)" || bad "own message not reported: $o"
s_nolog(){ EUID_SAVE=1; backup_exit_hook 1; tail -n1 "$LOG_FILE"; }
# precedence
post(){ ( set +e; SCRIPT_DIR="$W/deploy"; APP_DIR="$W/app"; DEST="$W/app/backups"; RETENTION_DAYS=30; OFFSITE_ENABLED=1; OFFSITE_CONFIG=/nonexistent; LOG_FILE="$W/log"
    . "$W/deploy/lib/common.sh" 2>/dev/null; . "$W/deploy/lib/backup_extras.sh"
    backup_write_checksum(){ :; }; backup_cleanup_checksums(){ :; }; backup_report_status(){ :; }; offsite_load_config(){ return 1; }
    : > "$W/arch"; BACKUP_RESULT_FILE="$W/arch"; BACKUP_SNAPSHOT_MISSING="$1"; BACKUP_DUMP_CHECK_ERROR="$2"; BACKUP_DUMP_CHECK_KIND="$3"
    backup_post_steps >/dev/null 2>&1; echo "rc=$?" ); }
[[ "$(post 1 "dump refused" refused)" == rc=5 ]] && ok "refused dump + off-site failure + no snapshot: exit 5" || bad "refused masked: $(post 1 'dump refused' refused)"
[[ "$(post 0 "check did not finish" incomplete)" == rc=6 ]] && ok "unchecked dump + off-site failure: exit 6" || bad "incomplete masked: $(post 0 'x' incomplete)"
[[ "$(post 1 "" "")" == rc=3 ]] && ok "no dump problem: off-site failure stays exit 3" || bad "exit 3 changed: $(post 1 '' '')"
# update.sh: exit 3 / 4 get their own message (the local archive is good) and --accept-unverified-backup never lets 5 through
body="$(awk '/^run_pre_update_backup\(\) \{/,/^}/' <(src deploy/update.sh))"
upd(){ ( set +e; SCRIPT_DIR="$W"; RIVETIT_TRUSTED_DIR=/nonexistent; APP_DIR=/app; PASSPHRASE_FILE=/pp; ACCEPT_UNVERIFIED_BACKUP="$2"; announce(){ :; }; success(){ echo SUCCESS; }; warn(){ :; }
   die(){ echo "DIE: $*"; exit 9; }; printf '#!/bin/sh\nexit %s\n' "$1" > "$W/backup.sh"; chmod 755 "$W/backup.sh"; eval "$body"; run_pre_update_backup ) 2>&1; }
[[ "$(upd 3 0)" == DIE:*"off-site copy failed"*accept-unverified* ]] && ok "exit 3: specific message naming the off-site copy and the opt-in" || bad "exit 3: $(upd 3 0 | cut -c1-120)"
[[ "$(upd 4 0)" == DIE:*"no table snapshot"* ]] && ok "exit 4: specific message" || bad "exit 4: $(upd 4 0 | cut -c1-120)"
[[ "$(upd 5 1)" == DIE:*REFUSED* ]] && ok "exit 5 stays fatal even with --accept-unverified-backup" || bad "exit 5 accepted: $(upd 5 1 | cut -c1-120)"
exit $fail
