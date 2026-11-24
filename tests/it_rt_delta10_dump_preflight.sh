#!/usr/bin/env bash
# IT-RT-IT-DELTA-10 / IT-RT2 (MEDIUM 4): the restore tooling checks a dump BEFORE anything in the target is dropped, with a real tokenizer
# (deploy/lib/sql_dump_filter.php), and the sandboxed client cannot follow LOAD DATA LOCAL, "connect", "source", "\!" even when the filter is
# bypassed. Real MariaDB client against a PRIVATE scratch server: needs DSC_SOCK (socket) and DSC_ROOT_USER (default root, no password) plus a
# scratch DB user DSC_USER/DSC_PASS. Not exercised: the MySQL client (its --commands=OFF flag set follows its documentation).
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${DSC_SOCK:?DSC_SOCK required}"; : "${DSC_USER:?}"; DB="itrt_scratch_d10"
[[ "$DSC_SOCK" == /tmp/* ]] || { echo "Refusing: DSC_SOCK must be a private socket under /tmp"; exit 2; }
T="$(mktemp -d)"; S2PID=""
cleanup(){ [[ -n "$S2PID" ]] && kill "$S2PID" 2>/dev/null; rm -rf "$T"; mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$DB\`" 2>/dev/null; }
trap cleanup EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\`; USE \`$DB\`; CREATE TABLE keep (a int); INSERT INTO keep VALUES (1); GRANT ALL ON \`${DB}%\`.* TO '$DSC_USER'@'localhost';" || { echo "setup failed"; exit 2; }
printf '[client]\nsocket=%s\nuser=%s\npassword=%s\n' "$DSC_SOCK" "$DSC_USER" "${DSC_PASS:-}" > "$T/d.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
mysql_require_sandbox
[[ " ${MYSQL_SANDBOX_ARGS[*]} " == *" --local-infile=0 "* && " ${MYSQL_SANDBOX_ARGS[*]} " == *" --binary-mode "* && " ${MYSQL_SANDBOX_ARGS[*]} " == *" --sandbox "* ]] && ok "client args: ${MYSQL_SANDBOX_ARGS[*]}" || bad "sandbox args: ${MYSQL_SANDBOX_ARGS[*]}"
run(){ ( sql_dump_preflight "$T/d.cnf" "$1" "$DB" ) >"$T/out" 2>&1; echo $?; }
SECRET="$T/rootonly.txt"; echo topsecret > "$SECRET"

printf 'CREATE TABLE t (a int);\nINSERT INTO t VALUES (1);\n' > "$T/good.sql"
[[ "$(run "$T/good.sql")" == 0 ]] && ok "a plain dump passes the preflight" || { bad "a plain dump passes"; cat "$T/out"; }
php "$ROOT/deploy/lib/sql_dump_filter.php" "$ROOT/db.sql" && ok "the repository's own db.sql passes" || bad "db.sql refused"
# a dump the real tools produce, whose DATA contains every hostile word
mariadb -S "$DSC_SOCK" -uroot "$DB" -e "CREATE TABLE d (v text); INSERT INTO d VALUES ('LOAD DATA LOCAL INFILE \"/etc/passwd\" INTO TABLE t;
\\\\! id
connect other
-- source x
/*! system id */ it''s \"q\" \`b\`;');
CREATE VIEW dv AS SELECT v FROM d;
DELIMITER //
CREATE PROCEDURE dp() BEGIN SELECT 1; SELECT 2; END//
CREATE TRIGGER dt BEFORE INSERT ON d FOR EACH ROW BEGIN SET NEW.v = 'x'; END//
DELIMITER ;"
mariadb-dump -S "$DSC_SOCK" -uroot --routines --triggers "$DB" d > "$T/real1.sql"
mariadb-dump -S "$DSC_SOCK" -uroot --routines --triggers --skip-extended-insert --single-transaction --skip-opt --add-drop-table --create-options "$DB" d > "$T/real2.sql"
for f in real1 real2; do [[ "$(run "$T/$f.sql")" == 0 ]] && ok "real mariadb-dump output ($f, hostile words only inside data) passes" || { bad "real dump $f refused"; cat "$T/out"; }; done
# a dump larger than the read chunk, hostile word only as data near chunk edges
php -r '$f=fopen($argv[1],"w"); fwrite($f,"CREATE TABLE big (v text);\n"); for($i=0;$i<40000;$i++){ fwrite($f,"INSERT INTO big VALUES (\x27".str_repeat("a\\\\\x27\x27 LOAD DATA; -- ",($i%7)+1)."row$i\x27);\n"); } fclose($f);' "$T/big.sql"
[[ "$(run "$T/big.sql")" == 0 ]] && ok "a 1MB+ dump with quotes/escapes at chunk edges passes" || { bad "big dump"; cat "$T/out"; }
cat "$T/big.sql" > "$T/big_evil.sql"; printf 'INSERT INTO big VALUES (1);\n-- a comment\nconnect other;\n' >> "$T/big_evil.sql"
[[ "$(run "$T/big_evil.sql")" != 0 ]] && ok "a hostile statement after 1MB of valid SQL is still refused" || bad "late hostile statement"

# hostile dumps: each must be refused with the target untouched and nothing executed
n=0
refuse(){ n=$((n+1)); local label="$1"; printf '%b' "$2" > "$T/h$n.sql"; local rc; rc="$(run "$T/h$n.sql")"
  if [[ "$rc" != 0 && ! -e "$T/PWNED" ]]; then ok "refused: $label"; else bad "NOT refused: $label (rc=$rc)"; fi; rm -f "$T/PWNED"; }
refuse 'backslash-bang line'            "CREATE TABLE t (a int);\n\\\\! touch $T/PWNED\nINSERT INTO t VALUES (1);\n"
refuse 'backslash-bang after comment'   "-- hello\n/* c */ \\\\! touch $T/PWNED\n"
refuse 'backslash-bang mid-line'        "SELECT 1 \\\\! touch $T/PWNED;\n"
refuse 'LOAD DATA LOCAL'                "CREATE TABLE t (a text);\nLOAD DATA LOCAL INFILE '$SECRET' INTO TABLE t;\n"
refuse 'load data lower case, split'    "load\ndata\n  local infile '$SECRET'\ninto table t;\n"
refuse 'LOAD DATA in exec comment'      "/*!40000 LOAD DATA LOCAL INFILE '$SECRET' INTO TABLE t */;\n"
refuse 'LOAD DATA in M! comment'        "/*M!100100 LOAD DATA LOCAL INFILE '$SECRET' INTO TABLE t */;\n"
refuse 'LOAD DATA after comment on line' "/* x */ LOAD DATA LOCAL INFILE '$SECRET' INTO TABLE t;\n"
refuse 'LOAD DATA after another stmt'   "SET NAMES utf8mb4; LOAD DATA LOCAL INFILE '$SECRET' INTO TABLE t;\n"
refuse 'connect'                        "connect other_db\n"
refuse 'connect after line comment'     "-- x\nconnect other_db 127.0.0.1\n"
refuse 'connect after block comment'    "/* x\n y */ connect other_db\n"
refuse 'connect in exec comment'        "/*!50000 connect other_db */;\n"
refuse 'CONNECT upper'                  "CONNECT other_db;\n"
refuse 'source'                         "source /etc/passwd\n"
refuse 'system'                         "system touch $T/PWNED\n"
refuse '\\. (source)'                   "\\\\. /etc/passwd\n"
refuse 'USE'                            "USE mysql;\nDROP TABLE x;\n"
refuse 'use lower after comment'        "# c\nuse mysql;\n"
refuse 'CREATE DATABASE'                "CREATE DATABASE evil;\n"
refuse 'create schema'                  "create schema evil;\n"
refuse 'DROP DATABASE'                  "DROP DATABASE prod;\n"
refuse 'DROP SCHEMA'                    "drop schema prod;\n"
refuse 'ALTER DATABASE'                 "ALTER DATABASE prod CHARACTER SET utf8mb4;\n"
refuse 'GRANT'                          "GRANT ALL ON *.* TO 'x'@'%';\n"
refuse 'CREATE USER'                    "CREATE USER x IDENTIFIED BY 'y';\n"
refuse 'SELECT INTO OUTFILE'            "SELECT 1 INTO OUTFILE '/tmp/x';\n"
refuse 'INSERT ... LOAD_FILE'           "INSERT INTO t SELECT LOAD_FILE('/etc/passwd');\n"
refuse 'schema-qualified INSERT'        "INSERT INTO prod.users VALUES (1);\n"
refuse 'schema-qualified DROP'          "DROP TABLE IF EXISTS \`prod\`.\`users\`;\n"
refuse 'schema-qualified CREATE TABLE'  "CREATE TABLE prod.x (a int);\n"
refuse 'trigger on another schema'      "CREATE TRIGGER t BEFORE INSERT ON prod.users FOR EACH ROW SET NEW.a=1;\n"
refuse 'sql_mode NO_BACKSLASH_ESCAPES'  "SET sql_mode='NO_BACKSLASH_ESCAPES';\nINSERT INTO t VALUES ('\\\\');\n"
refuse 'sql_mode ANSI'                  "SET sql_mode='ANSI';\n"
refuse 'sql_mode via user variable'     "SET @a='NO_BACKSLASH_ESCAPES'; SET sql_mode=@a;\n"
refuse 'sql_mode via :='                "INSERT INTO t VALUES (@a:='ANSI_QUOTES');\n"
refuse 'sql_mode via concat'            "SET sql_mode=CONCAT('NO_BACKSLASH','_ESCAPES');\n"
refuse 'global variable'                "SET GLOBAL local_infile=1;\n"
refuse '@@global variable'              "SET @@global.local_infile=1;\n"
refuse 'multi-byte charset'             "SET NAMES gbk;\n"
refuse 'odd DELIMITER'                  "DELIMITER \\\\\nSELECT 1\\\\\n"
refuse 'delimiter trick then connect'   "DELIMITER //\nSELECT 1//\nconnect other//\n"
refuse 'unterminated string'            "INSERT INTO t VALUES ('abc;\nconnect x;\n"
refuse 'non-allowlisted: CALL'          "CALL evil();\n"
refuse 'non-allowlisted: DO SLEEP'      "DO SLEEP(1000);\n"
refuse 'non-allowlisted: TRUNCATE'      "TRUNCATE TABLE keep;\n"
# the target is untouched by all of them
[[ "$(mariadb -S "$DSC_SOCK" -uroot -N -e "SELECT COUNT(*) FROM \`$DB\`.keep")" == 1 ]] && ok "the target database is untouched" || bad "target changed"
[[ ! -e "$T/PWNED" ]] && ok "no shell command ran" || bad "a shell command ran"

# data that merely LOOKS hostile is fine (inside strings/comments/names)
printf "INSERT INTO t VALUES ('connect x; \\\\\\\\! id -- LOAD DATA LOCAL INFILE');\n/* connect x */ -- source y\n# use mysql\nINSERT INTO \`use\` VALUES (1);\n" > "$T/benign.sql"
[[ "$(run "$T/benign.sql")" == 0 ]] && ok "hostile words inside strings, comments and names are accepted" || { bad "benign refused"; cat "$T/out"; }

# defence in depth: even a dump that bypassed the filter cannot read a file or switch server through the sandboxed client
mariadb -S "$DSC_SOCK" -uroot -e "CREATE TABLE \`$DB\`.lt (a text); GRANT ALL ON \`$DB\`.* TO '$DSC_USER'@'localhost'" 
cli(){ mysql --defaults-extra-file="$T/d.cnf" "${MYSQL_SANDBOX_ARGS[@]}" "$DB" 2>&1; }
printf "LOAD DATA LOCAL INFILE '%s' INTO TABLE lt;\n" "$SECRET" | cli >/dev/null
[[ "$(mariadb -S "$DSC_SOCK" -uroot -N -e "SELECT COUNT(*) FROM \`$DB\`.lt")" == 0 ]] && ok "client: LOAD DATA LOCAL INFILE reads nothing (--local-infile=0)" || bad "client followed LOAD DATA LOCAL"
printf "connect mysql\nselect database();\n" | cli | grep -q "^database()$" && bad "client followed connect" || ok "client: 'connect' is not interpreted (--binary-mode)"
printf "\\\\! touch %s/PWNED\n" "$T" | cli >/dev/null; [[ ! -e "$T/PWNED" ]] && ok "client: \\! does not run" || bad "client ran \\!"
printf "source %s\n" "$SECRET" | cli >/dev/null; printf "system touch %s/PWNED\n" "$T" | cli >/dev/null; [[ ! -e "$T/PWNED" ]] && ok "client: source/system not interpreted" || bad "client ran system"
# control: the OLD sandbox-only flags DID follow LOAD DATA LOCAL and connect (what the red team reported)
printf "LOAD DATA LOCAL INFILE '%s' INTO TABLE lt;\n" "$SECRET" | mysql --defaults-extra-file="$T/d.cnf" --sandbox "$DB" >/dev/null 2>&1
[[ "$(mariadb -S "$DSC_SOCK" -uroot -N -e "SELECT COUNT(*) FROM \`$DB\`.lt")" == 1 ]] && ok "control: the old --sandbox-only client did read the file (the reported hole)" || echo "note: control did not reproduce"

# the scratch-instance test import: a second private server
if command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null; then
  D2="$T/s2"; mkdir -p "$D2/data"; mariadb-install-db --no-defaults --datadir="$D2/data" --auth-root-authentication-method=normal >/dev/null 2>&1
  mariadbd --no-defaults --datadir="$D2/data" --socket="$D2/s.sock" --skip-networking --pid-file="$D2/p.pid" --user="$(id -un)" >"$D2/log" 2>&1 & S2PID=$!
  for _ in $(seq 1 40); do mariadb -S "$D2/s.sock" -uroot -e 'select 1' >/dev/null 2>&1 && break; sleep 0.5; done
  printf '[client]\nsocket=%s\nuser=root\n' "$D2/s.sock" > "$T/scratch.cnf"
  RIVETIT_RESTORE_SCRATCH_DEFAULTS="$T/scratch.cnf"; export RIVETIT_RESTORE_SCRATCH_DEFAULTS
  [[ "$(run "$T/good.sql")" == 0 ]] && grep -q "scratch instance passed" "$T/out" && ok "test import on an isolated scratch instance passes" || { bad "scratch import"; cat "$T/out"; }
  [[ -z "$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck_%'")" ]] && ok "the throwaway schema is dropped again" || bad "throwaway schema left behind"
  printf 'CREATE TABLE t (a int;\n' > "$T/syntax.sql"
  rc="$(run "$T/syntax.sql")"; [[ "$rc" != 0 ]] && grep -q "nothing in" "$T/out" && ok "a dump that does not import is refused before the target is touched" || bad "syntax error dump (rc=$rc)"
  [[ -z "$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck_%'")" ]] && ok "... and the throwaway schema is gone after the failure" || bad "schema left after failure"
  # interrupt: SIGTERM while the test import runs still drops the schema (the import is made slow with many autocommitted inserts)
  php -r '$f=fopen($argv[1],"w"); fwrite($f,"CREATE TABLE s (a int, b text) ENGINE=InnoDB;\n"); for($i=0;$i<300000;$i++){ fwrite($f,"INSERT INTO s VALUES ($i, \x27".str_repeat("x",200)."\x27);\n"); } fclose($f);' "$T/slow.sql"
  # (a fresh bash, like the restore scripts: the EXIT trap that runs the cleanup hooks is not inherited by a ( ) subshell)
  bash -c 'source "$1/deploy/lib/common.sh"; mysql_require_sandbox; sql_dump_preflight "$2" "$3" "$4"' _ "$ROOT" "$T/d.cnf" "$T/slow.sql" "$DB" >/dev/null 2>&1 & p=$!
  seen=""; for _ in $(seq 1 60); do seen="$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck_%'")"; [[ -n "$seen" ]] && break; sleep 0.25; done
  [[ -n "$seen" ]] && ok "the throwaway schema exists while the import runs" || bad "never saw the throwaway schema"
  kill -TERM $p 2>/dev/null; wait $p 2>/dev/null; sleep 1
  [[ -z "$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck_%'")" ]] && ok "after SIGTERM no throwaway schema remains" || bad "schema left after SIGTERM"
  # a scratch file pointing at the target's own server is refused
  RIVETIT_RESTORE_SCRATCH_DEFAULTS="$T/d.cnf"; rc="$(run "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "same server" "$T/out" && ok "a scratch file that points at the target's server is refused" || bad "same-server scratch accepted"
  unset RIVETIT_RESTORE_SCRATCH_DEFAULTS
else echo "SKIP scratch-instance tests: mariadbd / mariadb-install-db not available"; fi
grep -q 'sql_dump_preflight' "$ROOT/deploy/restore_admin_zip.sh" && grep -q 'sql_dump_preflight' "$ROOT/deploy/restore.sh" && ok "both restore scripts call it" || bad "scripts do not call the preflight"
awk '/sql_dump_preflight "/{p=NR} /drop_sql="\$\(mysql/{d=NR} END{exit !(p && d && p<d)}' "$ROOT/deploy/restore_admin_zip.sh" && ok "restore_admin_zip.sh: preflight runs before the DROP step" || bad "preflight not before drop"
exit $fail
