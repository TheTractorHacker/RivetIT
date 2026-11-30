#!/usr/bin/env bash
# IT-DS-28 follow-up: values from the web-user helper are never paths root acts on. Stubs only, temp dir.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
chmod 755 "$T"; APP="$T/app"; mkdir -p "$APP" "$T/rmm"; chmod 755 "$T/rmm"
cat > "$T/rmm/rmm-postgres-backup.sh" <<'S'
#!/bin/bash
echo "PGPASSFILE=$PGPASSFILE" > "$STUB_LOG"
echo "MODE=$(stat -c %a "$PGPASSFILE")" >> "$STUB_LOG"
echo "CONTENT=$(cat "$PGPASSFILE")" >> "$STUB_LOG"
echo dumpdata
S
chmod 755 "$T/rmm/rmm-postgres-backup.sh"
( cd "$T/rmm" && sha256sum rmm-postgres-backup.sh > MANIFEST.sha256 ); chmod 644 "$T/rmm/MANIFEST.sha256"
run(){ # $1 = helper output (printf-style)
  STUB_LOG="$T/log" HELPER="$1" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_RMM_DIR="$T/rmm" bash -c '
    source "'"$ROOT"'/deploy/lib/common.sh"
    SCRIPT_DIR="'"$ROOT"'/deploy"; APP_DIR="'"$APP"'"; DEST="'"$T"'"; RETENTION_DAYS=1; OFFSITE_ENABLED=0
    source "'"$ROOT"'/deploy/lib/backup_extras.sh"
    as_app_user() { shift; printf "%b" "$HELPER"; }
    backup_postgres_dump "'"$T"'/out.dump"' 2>&1
}
VICTIM="$T/victim"; echo keep > "$VICTIM"
PW="$(printf 'a:b\\c' | base64)"
base="export RIVETCORE_PG_DATABASE='rmm'\nexport RIVETCORE_PG_USER='u'\nexport RIVETCORE_PG_HOST='127.0.0.1'\nexport RIVETCORE_PG_PORT='5432'\n"
# 1. helper tries to point PGPASSFILE at another file
out="$(run "${base}export PGPASSFILE='$VICTIM'\n")"
[[ "$out" == *"unexpected line"* && "$(cat "$VICTIM")" == keep ]] && ok "PGPASSFILE from helper rejected, victim untouched" || bad "PGPASSFILE accepted: $out"
# 2. newline in password refused
NL="$(printf 'a\nb' | base64)"
out="$(run "${base}export RIVETCORE_PG_PASSWORD_B64='$NL'\n")"
[[ "$out" == *"control characters"* ]] && ok "newline password refused" || bad "newline password: $out"
# 3. good case: root-created 0600 file, escaped line, removed afterwards
out="$(run "${base}export RIVETCORE_PG_PASSWORD_B64='$PW'\n")"
p="$(sed -n 's/^PGPASSFILE=//p' "$T/log")"
[[ -n "$p" && "$p" != "$VICTIM" && "$(sed -n 's/^MODE=//p' "$T/log")" == 600 ]] && ok "passfile created by root script, mode 600" || bad "passfile: $out"
[[ "$(sed -n 's/^CONTENT=//p' "$T/log")" == '127.0.0.1:5432:rmm:u:a\:b\\c' ]] && ok "pgpass line escaped" || bad "content $(cat "$T/log")"
[[ ! -e "$p" && ! -d "$(dirname "$p")" ]] && ok "passfile and directory removed after use" || bad "leftover"
# 4. injection in a value
out="$(run "${base}export RIVETCORE_PG_USER='u;id'\n")"
[[ "$out" == *"invalid value"* ]] && ok "bad user value refused" || bad "bad user: $out"
exit $fail
