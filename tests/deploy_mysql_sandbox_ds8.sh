#!/usr/bin/env bash
# IT-DS-8: restore imports must run the mysql client sandboxed and fail closed. Stub client only, temp dir.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mk(){ printf '#!/bin/sh\nprintf "%%b\\n" "%s"\n' "$1" > "$T/mysql"; chmod +x "$T/mysql"; }
run(){ PATH="$T:$PATH" bash -c "source '$ROOT/deploy/lib/common.sh'; mysql_require_sandbox; echo \"ARGS=\${MYSQL_SANDBOX_ARGS[*]}\"" 2>&1; }
mk "  --sandbox   Disallow commands\n  --binary-mode x"; [[ "$(run)" == *"ARGS=--sandbox --binary-mode --local-infile=0"* ]] && ok "mariadb client -> --sandbox" || bad "mariadb client"
mk "  --commands  enable\n  --binary-mode x"; [[ "$(run)" == *"ARGS=--commands=OFF --binary-mode --local-infile=0"* ]] && ok "mysql client -> --commands=OFF" || bad "mysql client"
mk "  --sandbox x"; out="$(run)"; [[ "$out" == *"no --binary-mode"* && "$out" != *ARGS=* ]] && ok "a client without --binary-mode fails closed" || bad "no binary-mode fails closed"
mk "  --nothing"; out="$(run)"; [[ "$out" == *"cannot safely import"* && "$out" != *ARGS=* ]] && ok "old client fails closed" || bad "old client fails closed"
for f in restore.sh restore_admin_zip.sh; do
  n=$(grep -c 'mysql --defaults-extra-file=.*< "' "$ROOT/deploy/$f"); s=$(grep -c 'MYSQL_SANDBOX_ARGS\[@\]}" "${DB_NAME}" <' "$ROOT/deploy/$f")
  [[ "$n" == "$s" && "$n" -ge 1 ]] && ok "$f: every file import is sandboxed ($n)" || bad "$f imports not all sandboxed ($n vs $s)"
done
exit $fail
