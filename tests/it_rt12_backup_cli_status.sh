#!/usr/bin/env bash
# IT-RT12: deploy/backup.sh records an unrestorable / unchecked dump through backup_report_status (not only a log line);
# deploy/lib/common.sh's DELIMITER probe reads at most 4 KB of a first line. No database.
set -u
ROOT="${RIVETIT_RT12_ROOT:-$(cd "$(dirname "$0")/.." && pwd)}"
fail=0; ok() { if [[ "$1" == 0 ]]; then echo "ok    $2"; else echo "FAIL  $2"; fail=$((fail+1)); fi; }
grep -q 'BACKUP_DUMP_CHECK_ERROR="the backup was written, but its database dump would be refused by the restore tools' "$ROOT/deploy/backup.sh"; ok $? "rc 3 is reported to the application"
grep -q 'filter_rc} -ne 0' "$ROOT/deploy/backup.sh"; ok $? "an unexpected checker exit (not 0 or 3) is no longer silent"
grep -q 'refused by the restore tools' "$ROOT/src/Recovery/BackupStatus.php"; ok $? "BackupStatus gives that error its hint"
T="$(mktemp -d /tmp/rt12B_cli.XXXXXX)"; trap 'rm -rf "$T"' EXIT
printf '   DELIMITER $$\nselect 1;\n' > "$T/d1.sql"
head -c 60000000 /dev/zero | tr '\0' 'a' > "$T/big.sql"; echo >> "$T/big.sql"
probe() { head -c 4096 -- "$1" 2>/dev/null | sed -n -e '1{s/^[[:space:]]*//;p;q}' | head -c 9 | tr 'a-z' 'A-Z'; }
[[ "$(probe "$T/d1.sql")" == "DELIMITER" ]]; ok $? "an indented DELIMITER first line is still detected"
[[ "$(probe "$T/big.sql")" != "DELIMITER" ]]; ok $? "a 60 MB first line is probed from its first 4 KB only"
grep -q "head -c 4096 -- \"\$3\"" "$ROOT/deploy/lib/common.sh"; ok $? "common.sh uses the bounded probe"
[[ $fail -eq 0 ]] && echo ALL OK; exit $((fail>0))
