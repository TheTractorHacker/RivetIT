#!/usr/bin/env bash
# IT-RT-IT-DELTA-10: the restore tooling checks a dump BEFORE anything in the target is dropped: a client command ("\!") or a database-switching
# line is refused with the target untouched, and the dump is test-imported (sandboxed) into a throwaway schema. Real mariadb client against a
# PRIVATE scratch server: needs DSC_SOCK (socket) and a scratch DB user: DSC_USER/DSC_PASS.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${DSC_SOCK:?DSC_SOCK required}"; : "${DSC_USER:?}"; DB="itrt_scratch_d10"
T="$(mktemp -d)"; trap 'rm -rf "$T"; mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$DB\`" 2>/dev/null' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\`; USE \`$DB\`; CREATE TABLE keep (a int); INSERT INTO keep VALUES (1); GRANT ALL ON \`${DB}%\`.* TO '$DSC_USER'@'localhost';" || { echo "setup failed"; exit 2; }
printf '[client]\nsocket=%s\nuser=%s\npassword=%s\n' "$DSC_SOCK" "$DSC_USER" "${DSC_PASS:-}" > "$T/d.cnf"
source "$ROOT/deploy/lib/common.sh"
mysql_require_sandbox
run(){ ( sql_dump_preflight "$T/d.cnf" "$1" "$DB" ) >"$T/out" 2>&1; echo $?; }
printf 'CREATE TABLE t (a int);\nINSERT INTO t VALUES (1);\n' > "$T/good.sql"
[[ "$(run "$T/good.sql")" == 0 ]] && ok "a plain dump passes the preflight" || { bad "a plain dump passes"; cat "$T/out"; }
[[ -z "$(mariadb -S "$DSC_SOCK" -uroot -N -e "SHOW DATABASES LIKE '${DB}_rcheck_%'")" ]] && ok "the throwaway schema is dropped again" || bad "throwaway schema left behind"
printf 'CREATE TABLE t (a int);\n\\! touch %s/PWNED\nINSERT INTO t VALUES (1);\n' "$T" > "$T/evil.sql"
rc="$(run "$T/evil.sql")"; [[ "$rc" != 0 && ! -e "$T/PWNED" ]] && ok "a \\! line is refused and no command ran" || bad "evil dump: rc=$rc pwned=$([[ -e $T/PWNED ]] && echo yes)"
[[ "$(mariadb -S "$DSC_SOCK" -uroot -N -e "SELECT COUNT(*) FROM \`$DB\`.keep")" == 1 ]] && ok "the target database is untouched" || bad "target changed"
printf 'USE mysql;\nDROP TABLE x;\n' > "$T/use.sql"
[[ "$(run "$T/use.sql")" != 0 ]] && ok "a USE line is refused" || bad "USE not refused"
printf 'CREATE TABLE t (a int;\n' > "$T/syntax.sql"
rc="$(run "$T/syntax.sql")"; [[ "$rc" != 0 ]] && grep -q "nothing in" "$T/out" && ok "a dump that does not import is refused before the target is touched" || bad "syntax error dump (rc=$rc)"
grep -q 'sql_dump_preflight' "$ROOT/deploy/restore_admin_zip.sh" && grep -q 'sql_dump_preflight' "$ROOT/deploy/restore.sh" && ok "both restore scripts call it" || bad "scripts do not call the preflight"
awk '/sql_dump_preflight "/{p=NR} /drop_sql="\$\(mysql/{d=NR} END{exit !(p && d && p<d)}' "$ROOT/deploy/restore_admin_zip.sh" && ok "restore_admin_zip.sh: preflight runs before the DROP step" || bad "preflight not before drop"
exit $fail
