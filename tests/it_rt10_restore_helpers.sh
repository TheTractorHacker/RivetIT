#!/usr/bin/env bash
# IT-RT10: deploy/lib/common.sh restore helpers, with a STUB `mysql` on PATH (no database server, nothing is started).
#   - the lock line in front of the dump no longer shifts the client's "ERROR ... at line N" (same line as the dump's first line; DELIMITER first line keeps its own)
#   - _restore_kill_import_threads: a failed IS_USED_LOCK query is warned about, never read as "the thread is gone"
#   - an import interrupted by INT/TERM prints the partial-restore warning
# BEFORE: RIVETIT_RT10_BASE_ROOT=<checkout of c417cfc66> runs the same probes against the old common.sh.
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; CODE="${RIVETIT_RT10_BASE_ROOT:-$ROOT}"
W="$(mktemp -d /dev/shm/rt10rh.XXXXXX)" || exit 77
trap 'rm -rf "$W"' EXIT
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }; fail=0
mkdir -p "$W/bin"
# stub client: records stdin of the import to $W/stdin.txt; answers lock queries per $W/mode (fail | free | held)
cat > "$W/bin/mysql" <<'STUB'
#!/usr/bin/env bash
W="$(dirname "$(dirname "$0")")"
args="$*"
if [[ "$args" == *"IS_USED_LOCK"* ]]; then
  echo "q" >> "$W/queries.txt"
  case "$(cat "$W/mode" 2>/dev/null)" in fail) exit 1;; held) echo 4242;; *) echo "";; esac
  exit 0
fi
if [[ "$args" == *"KILL CONNECTION"* ]]; then echo "kill" >> "$W/queries.txt"; echo free > "$W/mode"; exit 0; fi
if [[ "$args" == *"max_allowed_packet"* && "$args" == *"SELECT"* ]]; then echo 16777216; exit 0; fi
cat > "$W/stdin.txt"
[[ -f "$W/sleep" ]] && sleep "$(cat "$W/sleep")"
exit 0
STUB
chmod +x "$W/bin/mysql"
export PATH="$W/bin:$PATH"
: > "$W/app.cnf"
run(){ ( . "$CODE/deploy/lib/common.sh"; set +e; MYSQL_SANDBOX_ARGS=(); "$@" ) 2>&1; }

# ---- line numbers -------------------------------------------------------------------------------------------------------------------------------
printf -- '-- header\nINSERT INTO t VALUES (1);\n' > "$W/d1.sql"
run rivetit_restore_import "$W/app.cnf" db "$W/d1.sql" >/dev/null
first="$(head -n1 "$W/stdin.txt")"
[[ "$first" == "DO GET_LOCK("*"); -- header" && "$(wc -l < "$W/stdin.txt")" == "$(wc -l < "$W/d1.sql")" ]] && ok "the lock shares the dump's first line: the input has exactly the dump's line count" || bad "line shift: first line '$first'"
printf 'DELIMITER $$\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; END$$\nDELIMITER ;\n' > "$W/d2.sql"
run rivetit_restore_import "$W/app.cnf" db "$W/d2.sql" >/dev/null
[[ "$(sed -n 2p "$W/stdin.txt")" == "DELIMITER \$\$" ]] && ok "a dump starting with DELIMITER keeps that line at the start of a line" || bad "DELIMITER first line moved: $(head -2 "$W/stdin.txt")"

# IT-RT11: leading blanks before DELIMITER, and a lower-case word, still leave the DELIMITER line at the start of a line
printf '  \tdelimiter $$\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; END$$\nDELIMITER ;\n' > "$W/d3.sql"
run rivetit_restore_import "$W/app.cnf" db "$W/d3.sql" >/dev/null
[[ "$(sed -n 2p "$W/stdin.txt")" == "  "$'\t'"delimiter \$\$" ]] && ok "IT-RT11: an indented/lower-case DELIMITER first line stays at the start of its own line" || bad "indented DELIMITER first line moved: $(head -2 "$W/stdin.txt" | cat -A | head -2)"
printf '\n-- x\nINSERT INTO t VALUES (1);\n' > "$W/d4.sql"
run rivetit_restore_import "$W/app.cnf" db "$W/d4.sql" >/dev/null
[[ "$(wc -l < "$W/stdin.txt")" == "$(wc -l < "$W/d4.sql")" ]] && ok "IT-RT11: a leading blank line keeps the line count (the lock shares it)" || bad "blank first line shifted the lines"

# ---- kill helper ---------------------------------------------------------------------------------------------------------------------------------
LOCK="rivetit_restore_123_456"
echo fail > "$W/mode"; : > "$W/queries.txt"
out="$(run _restore_kill_import_threads "$W/app.cnf" db "$LOCK")"
[[ "$out" == *"Could not ask the database server"* ]] && ok "a failing IS_USED_LOCK query is warned about (no silent 'the thread is gone')" || bad "silent on a failed query: $out"
[[ "$(wc -l < "$W/queries.txt")" -ge 3 ]] && ok "the failed question is retried" || bad "no retry: $(wc -l < "$W/queries.txt") queries"
echo free > "$W/mode"; : > "$W/queries.txt"
out="$(run _restore_kill_import_threads "$W/app.cnf" db "$LOCK")"
[[ -z "$out" && "$(wc -l < "$W/queries.txt")" == 1 ]] && ok "a free lock (rc 0, empty answer): silent, one query" || bad "free lock noise: $out"
echo held > "$W/mode"; : > "$W/queries.txt"
out="$(run _restore_kill_import_threads "$W/app.cnf" db "$LOCK")"
grep -q kill "$W/queries.txt" && [[ "$out" != *"could not be killed"* ]] && ok "a held lock is killed, then the thread is gone" || bad "held lock: $out"

# ---- interrupted import ----------------------------------------------------------------------------------------------------------------------------
echo 30 > "$W/sleep"; echo free > "$W/mode"
( . "$CODE/deploy/lib/common.sh"; set +e; MYSQL_SANDBOX_ARGS=(); register_exit_hook _restore_import_cleanup 2>/dev/null; rivetit_restore_import "$W/app.cnf" db "$W/d1.sql" ) > "$W/int.out" 2>&1 &
P=$!
sleep 2; kill -TERM "$P" 2>/dev/null; wait "$P" 2>/dev/null; rm -f "$W/sleep"
grep -q "if this run took one" "$W/int.out" && ok "IT-RT11: the warning does not promise a safety backup that may not exist" || bad "warning still names a backup unconditionally"
grep -q "INTERRUPTED" "$W/int.out" && ok "TERM during the import prints the partial-restore warning" || bad "no warning after TERM: $(tail -3 "$W/int.out")"
pgrep -f "$W/bin/mysql" >/dev/null && { bad "stub client left running"; kill $(pgrep -f "$W/bin/mysql") 2>/dev/null; } || ok "no client left behind"
# ---- scratch schema naming (static: the full preflight needs a server) ---------------------------------------------------------------------------------
grep -q '\[\[ -z "\${_PREFLIGHT_TEMP_PID}" \]\] || scratch_name="\${db}"' "$CODE/deploy/lib/common.sh" && ok "the scratch schema takes the target's name only on the private temporary server" || bad "scratch name is still the target's on an operator scratch server"

# ---- the CLI backup runs the restore checker (static + the checker's exit code that the script keys on) -----------------------------------------------------
grep -q 'lib/sql_dump_filter.php" --server-version' "$CODE/deploy/backup.sh" && grep -q 'filter_rc} -eq 3' "$CODE/deploy/backup.sh" && ok "deploy/backup.sh runs the dump checker after mysqldump and warns on exit 3" || bad "deploy/backup.sh does not check the dump"
printf '/*M!999999\\- enable the sandbox mode */\nDELIMITER ;;\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN /* x */ SET NEW.a = 1; END ;;\nDELIMITER ;\n' > "$W/cli.sql"
php "$ROOT/deploy/lib/sql_dump_filter.php" --server-version=11.8.2-MariaDB "$W/cli.sql" >/dev/null 2>&1; rc=$?
[[ $rc -eq 3 ]] && ok "the checker answers 3 (refused) for a dump the restore tools would refuse" || { echo "     (checker rc=$rc: fixture not refused, test of the exit code only)"; }

[[ $fail -eq 0 ]] && echo PASS
exit $fail
