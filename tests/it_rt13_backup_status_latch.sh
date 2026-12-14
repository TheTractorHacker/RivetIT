#!/usr/bin/env bash
# IT-RT13: a refused/unchecked dump no longer latches the one-report guard: ONE final report carries ok=0, the dump-check error AND the file / size / sha256 /
# off-site result of the run; a run whose check passed still reports ok=1; a later real failure (exit hook) is still reported. as_app_user is a stub: no database.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
W="$(mktemp -d /tmp/rt13s.XXXXXX)"; trap 'rm -rf "$W"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$W/app" "$W/lib"; : > "$W/app/config.php"; : > "$W/lib/backup_status.php"
printf 'x' > "$W/backup-x.tar.gz.enc"; printf '%s  backup-x.tar.gz.enc\n' "$(printf '%064d' 7)" > "$W/backup-x.tar.gz.enc.sha256"
run(){ # DUMP_ERR(optional) MODE(final|exit) -> prints the recorded argument lines
  ( set +e; SCRIPT_DIR="$ROOT/deploy"; . "$ROOT/deploy/lib/backup_extras.sh"
    APP_DIR="$W/app"; BACKUP_STARTED_TS=1; RETENTION_DAYS=7; BACKUP_PG_INCLUDED=0; BACKUP_OFFSITE_RESULT="ok: copied"
    BACKUP_RESULT_FILE="$W/backup-x.tar.gz.enc"
    as_app_user(){ shift; shift; printf '%s\n' "$*" >> "$W/calls"; }
    BACKUP_DUMP_CHECK_ERROR="$1"
    if [[ "$2" == final ]]; then backup_report_status 1; else BACKUP_RESULT_FILE=""; backup_report_status 0 "disk full"; fi )
}
: > "$W/calls"; run "the backup was written, but its database dump would be refused by the restore tools: line 9: X" final
n="$(wc -l < "$W/calls")"; c="$(cat "$W/calls")"
[[ "$n" == 1 && "$c" == *"--ok=0"* && "$c" == *"would be refused by the restore tools"* && "$c" == *"--file=backup-x.tar.gz.enc"* && "$c" == *"--size=1"* && "$c" == *"--sha256="* && "$c" == *"--offsite=ok: copied"* ]] \
  && ok "refused dump: ONE report, ok=0 with the error, file, size, sha256 and off-site result" || bad "refused dump: n=$n $c"
: > "$W/calls"; run "" final
c="$(cat "$W/calls")"; [[ "$(wc -l < "$W/calls")" == 1 && "$c" == *"--ok=1"* && "$c" == *"--file=backup-x.tar.gz.enc"* && "$c" != *"--error"* ]] && ok "clean dump: ok=1 with the file" || bad "clean: $c"
: > "$W/calls"; run "the restore check of the database dump did not complete (exit 255)" final
c="$(cat "$W/calls")"; [[ "$c" == *"--ok=0"* && "$c" == *"did not complete"* && "$c" == *"--file="* ]] && ok "checker that could not run: failed run with its file" || bad "incomplete: $c"
: > "$W/calls"; run "the backup was written, but ... refused ..." exit
c="$(cat "$W/calls")"; [[ "$(wc -l < "$W/calls")" == 1 && "$c" == *"--ok=0"* && "$c" == *"disk full"* ]] && ok "a real failure reported by the exit path is still sent (nothing latched earlier)" || bad "exit path: $c"
exit "$fail"
