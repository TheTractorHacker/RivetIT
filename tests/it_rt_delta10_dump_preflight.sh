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
T="$(mktemp -d)"; S2PID=""; export TMPDIR="$T"   # IT-RT5: mktemp files of the preflight (schema lists, import stderr) land in $T, which is removed on exit
cleanup(){
  [[ -n "$S2PID" ]] && kill "$S2PID" 2>/dev/null && { for _ in $(seq 1 40); do kill -0 "$S2PID" 2>/dev/null || break; sleep 0.25; done; kill -9 "$S2PID" 2>/dev/null; }
  [[ -f "$T/s2/p.pid" ]] && kill "$(cat "$T/s2/p.pid" 2>/dev/null)" 2>/dev/null   # by pid file, never pkill -f
  sleep 1; rm -rf "$T"; mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$DB\`" 2>/dev/null
}
trap cleanup EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\`; USE \`$DB\`; CREATE TABLE keep (a int); INSERT INTO keep VALUES (1); GRANT ALL ON \`${DB}%\`.* TO '$DSC_USER'@'localhost';" || { echo "setup failed"; exit 2; }
printf '[client]\nsocket=%s\nuser=%s\npassword=%s\n' "$DSC_SOCK" "$DSC_USER" "${DSC_PASS:-}" > "$T/d.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup   # IT-RT4: common.sh replaced the EXIT trap above, so this test cleanup must ride its hook list
mysql_require_sandbox
# the filter-focused runs below skip the test import (the default is a temporary server per run); the section further down turns it back on
export RESTORE_SKIP_TEST_IMPORT=1 RIVETIT_RESTORE_TMPDIR="$T"
# IT-RT6: this test's scratch account has wildcard grants (and SELECT on victimdb), which the restore account allowlist refuses; the filter, the sandboxed
# client and the test import are what is under test here, so the account check is accepted knowingly (it_rt5_dump_import.sh / it_rt6_restore_server.sh cover it)
export RIVETIT_RESTORE_ALLOW_PRIVILEGED=1
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T"   # the scratch defaults file must be "root-owned": this test stands in for root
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

# IT-RT3: the strict allowlist still restores what the real tools write. Round trip: dump a scratch schema that has a view, trigger, procedure, function,
# a generated column, a foreign key, JSON and awkward data, import it into a SECOND scratch schema with the sandboxed client, compare checksums.
RT="${DB}_rt"; RTSRC="${DB}_src"
mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$RTSRC\`; DROP DATABASE IF EXISTS \`$RT\`; CREATE DATABASE \`$RTSRC\`; CREATE DATABASE \`$RT\`; GRANT ALL ON \`${DB}%\`.* TO '$DSC_USER'@'localhost';
USE \`$RTSRC\`;
CREATE TABLE a (id int auto_increment primary key, v varchar(20) not null default 'x', n decimal(5,2), j json, g int as (id*2) virtual, bl blob, key(v)) engine=InnoDB comment='a.b';
CREATE TABLE b (id int primary key, a_id int, constraint fk foreign key (a_id) references a(id)) engine=InnoDB;
INSERT INTO a (v,n,j,bl) VALUES ('a\\'b;--x /*!99999 */',1.5,'{\"k\":[1,2]}',0x00FF5C27),('é\\\\',-2.25,NULL,NULL);
INSERT INTO b VALUES (1,1);
CREATE VIEW vv AS SELECT t.id, t.v FROM a t JOIN b ON b.a_id=t.id;
DELIMITER //
CREATE TRIGGER tr BEFORE INSERT ON a FOR EACH ROW BEGIN SET NEW.v = UPPER(NEW.v); END//
CREATE PROCEDURE pr(IN x int) BEGIN SELECT x; SELECT 2; END//
CREATE FUNCTION fn(x int) RETURNS int DETERMINISTIC BEGIN RETURN x*2; END//
DELIMITER ;" || bad "roundtrip setup"
printf 'victimdb_none\n' > "$T/deny.txt"
for flags in "--routines --triggers --single-transaction --quick" "--routines --triggers --skip-extended-insert --add-drop-table --create-options --complete-insert" "--routines --triggers --hex-blob --skip-comments --no-autocommit"; do
  mariadb-dump -S "$DSC_SOCK" -uroot $flags "$RTSRC" > "$T/rt.sql"
  php "$ROOT/deploy/lib/sql_dump_filter.php" --deny-schemas-file="$T/deny.txt" "$T/rt.sql" 2>"$T/rt.err"; frc=$?
  mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE \`$RT\`; CREATE DATABASE \`$RT\`"
  mariadb -S "$DSC_SOCK" -uroot "${MYSQL_SANDBOX_ARGS[@]}" "$RT" < "$T/rt.sql" 2>"$T/rt.imp"; irc=$?; [[ $irc == 0 ]] || cp "$T/rt.sql" /tmp/rtB/last_rt.sql
  c1="$(mariadb -S "$DSC_SOCK" -uroot -N -e "CHECKSUM TABLE \`$RTSRC\`.a, \`$RTSRC\`.b" | awk '{print $2}' | tr '\n' ' ')"; c2="$(mariadb -S "$DSC_SOCK" -uroot -N -e "CHECKSUM TABLE \`$RT\`.a, \`$RT\`.b" | awk '{print $2}' | tr '\n' ' ')"
  o1="$(mariadb -S "$DSC_SOCK" -uroot -N -e "SELECT (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$RT'), (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='$RT'), (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='$RT')" | tr '\t' ' ')"
  if [[ $frc == 0 && $irc == 0 && -n "$c1" && "$c1" == "$c2" && "$o1" == "1 2 1" ]]; then ok "real dump round trip ($flags): filter passes, import restores identical tables + 1 trigger, 2 routines, 1 view"; else bad "round trip ($flags): filter rc=$frc import rc=$irc checksums '$c1' vs '$c2' objects '$o1' $(cat "$T/rt.err" "$T/rt.imp" 2>/dev/null | head -3)"; fi
done
mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS \`$RTSRC\`; DROP DATABASE IF EXISTS \`$RT\`"
# the in-app backup writer's own format (admin/post/backup.php): SHOW CREATE output, DELIMITER $$, one INSERT per row
printf 'DROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (\n  `a` int(11) DEFAULT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;\n\nINSERT INTO `t` (`a`) VALUES (\x271\x27);\n\nDROP VIEW IF EXISTS `vt`;\nCREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `vt` AS select `t`.`a` AS `a` from `t`;\n\nDROP PROCEDURE IF EXISTS `p`;\nDELIMITER $$\nCREATE DEFINER=`root`@`localhost` PROCEDURE `p`() BEGIN SELECT 1; SELECT 2; END$$\nDELIMITER ;\n' > "$T/inapp.sql"
[[ "$(run "$T/inapp.sql")" == 0 ]] && ok "the in-app backup writer's format passes the preflight" || { bad "in-app format refused"; cat "$T/out"; }
# the red team's hostile dumps, when the report folder is present
HD=/home/sysadmin/pentest_reports/redteam/2026-11-21/it-fix-review-r2/r2-restore/hostile
mariadb -S "$DSC_SOCK" -uroot -e "CREATE DATABASE IF NOT EXISTS victimdb; GRANT SELECT ON victimdb.* TO '$DSC_USER'@'localhost'"   # h9's trigger names it: refused because the schema is visible on the server
if [[ -d "$HD" ]]; then for f in "$HD"/h*.sql; do rc="$(run "$f")"; [[ "$rc" != 0 ]] && ok "refused: red-team $(basename "$f")" || bad "NOT refused: red-team $(basename "$f")"; done; fi
mariadb -S "$DSC_SOCK" -uroot -e "DROP DATABASE IF EXISTS victimdb"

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
refuse 'plain block comment'            "INSERT INTO t VALUES (1) /* x */;\n"
refuse '# comment'                      "# c\nINSERT INTO t VALUES (1);\n"
refuse 'unlisted executable comment'    "INSERT INTO t VALUES ('a') /*!99999 ' */ ; USE mysql; /* ' */;\n"
refuse 'DELIMITER mid-line'             "INSERT INTO t VALUES ('a'); DELIMITER //\nUSE mysql//\n"
refuse 'sql_mode via hex variable'      "SET @m = 0x4E4F5F4241434B534C4153485F45534341504553;\nSET SQL_MODE = @m;\n"
refuse 'CREATE TABLE AS SELECT'         "CREATE TABLE s AS SELECT * FROM keep;\n"
refuse 'ALTER TABLE RENAME'             "ALTER TABLE keep RENAME other;\n"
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
printf "INSERT INTO t VALUES ('connect x; \\\\\\\\! id -- LOAD DATA LOCAL INFILE');\n-- connect x\n-- source y -- use mysql\nINSERT INTO \`use\` VALUES (1);\n" > "$T/benign.sql"
[[ "$(run "$T/benign.sql")" == 0 ]] && ok "hostile words inside strings, line comments and names are accepted" || { bad "benign refused"; cat "$T/out"; }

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
  D2="$T/s2"; mkdir -p "$D2/data"; mariadb-install-db --no-defaults --skip-test-db --datadir="$D2/data" --auth-root-authentication-method=normal >/dev/null 2>&1
  mariadbd --no-defaults --datadir="$D2/data" --socket="$D2/s.sock" --skip-networking --pid-file="$D2/p.pid" --user="$(id -un)" >"$D2/log" 2>&1 & S2PID=$!
  for _ in $(seq 1 40); do mariadb -S "$D2/s.sock" -uroot -e 'select 1' >/dev/null 2>&1 && break; sleep 0.5; done
  printf '[client]\nsocket=%s\nuser=root\n' "$D2/s.sock" > "$T/scratch.cnf"; chmod 600 "$T/scratch.cnf"
  RIVETIT_RESTORE_SCRATCH_DEFAULTS="$T/scratch.cnf"; export RIVETIT_RESTORE_SCRATCH_DEFAULTS
  [[ "$(run "$T/good.sql")" == 0 ]] && grep -q "scratch instance passed" "$T/out" && ok "test import on an isolated scratch instance passes" || { bad "scratch import"; cat "$T/out"; }
  [[ -z "$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck\\_%'")" ]] && ok "the throwaway schema is dropped again" || bad "throwaway schema left behind"
  # IT-RT15: schemas left by a run killed hard on an operator's scratch server are swept: a dead pid (empty or old tables) goes, a live pid and a fresh table stay
  mariadb -S "$D2/s.sock" -uroot -e "CREATE DATABASE rcheck_999999_1; CREATE TABLE rcheck_999999_1.old (a int); CREATE DATABASE rcheck_$$_2; CREATE DATABASE rcheck_999998_3; CREATE TABLE rcheck_999998_3.fresh (a int); CREATE DATABASE rcheck_999997_4; CREATE DATABASE rcheck_1_5; CREATE TABLE rcheck_1_5.old (a int); CREATE DATABASE rcheck_999995_7; CREATE VIEW rcheck_999995_7.v AS SELECT 1 AS a"
  # (RIVETIT_RCHECK_STALE_DAYS=0 only for the dead-pid schema's table to count as old: a table cannot be back-dated)
  RIVETIT_RCHECK_STALE_DAYS=0 run "$T/good.sql" >/dev/null
  left="$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck\\_%'" | tr '\n' ' ')"
  [[ "$left" != *rcheck_999999_1* ]] && ok "IT-RT15: a stale rcheck_ schema of a dead pid is dropped" || bad "stale rcheck_ schema left: $left"
  [[ "$left" == *rcheck_$$_2* && "$left" == *rcheck_999997_4* ]] && ok "IT-RT15/16: a schema with a live pid and a still-EMPTY schema of another host (no table yet) are kept" || bad "live/empty schema dropped: $left"
  # IT-RT17: pid 1 is alive but belongs to another user (kill -0 answers EPERM): not dead; a schema with only a VIEW (views have no table timestamp) is not "old"
  [[ "$left" == *rcheck_1_5* ]] && ok "IT-RT17: a schema whose pid is alive under another user (EPERM) is kept" || bad "EPERM pid schema dropped: $left"
  [[ "$left" == *rcheck_999995_7* ]] && ok "IT-RT17: a views-only schema is kept" || bad "views-only schema dropped: $left"
  mariadb -S "$D2/s.sock" -uroot -e "DROP DATABASE IF EXISTS rcheck_1_5; DROP DATABASE IF EXISTS rcheck_999995_7"
  mariadb -S "$D2/s.sock" -uroot -e "DROP DATABASE IF EXISTS rcheck_999997_4; CREATE DATABASE IF NOT EXISTS rcheck_999998_3; CREATE TABLE IF NOT EXISTS rcheck_999998_3.fresh (a int)"
  run "$T/good.sql" >/dev/null
  left="$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck\\_%'" | tr '\n' ' ')"
  [[ "$left" == *rcheck_999998_3* ]] && ok "IT-RT15: a schema with a fresh table is kept (default one-day window)" || bad "fresh-table schema dropped: $left"
  mariadb -S "$D2/s.sock" -uroot -e "DROP DATABASE IF EXISTS rcheck_$$_2; DROP DATABASE IF EXISTS rcheck_999998_3"
  printf 'CREATE TABLE t (a int;\n' > "$T/syntax.sql"
  rc="$(run "$T/syntax.sql")"; [[ "$rc" != 0 ]] && grep -q "nothing in" "$T/out" && ok "a dump that does not import is refused before the target is touched" || bad "syntax error dump (rc=$rc)"
  [[ -z "$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck\\_%'")" ]] && ok "... and the throwaway schema is gone after the failure" || bad "schema left after failure"
  # interrupt: SIGTERM while the test import runs still drops the schema (the import is made slow with many autocommitted inserts)
  php -r '$f=fopen($argv[1],"w"); fwrite($f,"CREATE TABLE s (a int, b text) ENGINE=InnoDB;\n"); for($i=0;$i<300000;$i++){ fwrite($f,"INSERT INTO s VALUES ($i, \x27".str_repeat("x",200)."\x27);\n"); } fclose($f);' "$T/slow.sql"
  # (a fresh bash, like the restore scripts: the EXIT trap that runs the cleanup hooks is not inherited by a ( ) subshell)
  bash -c 'source "$1/deploy/lib/common.sh"; mysql_require_sandbox; sql_dump_preflight "$2" "$3" "$4"' _ "$ROOT" "$T/d.cnf" "$T/slow.sql" "$DB" >/dev/null 2>&1 & p=$!
  seen=""; for _ in $(seq 1 720); do kill -0 "$p" 2>/dev/null || break; seen="$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck\\_%'")"; [[ -n "$seen" ]] && break; sleep 0.25; done
  [[ -n "$seen" ]] && ok "the throwaway schema exists while the import runs" || bad "never saw the throwaway schema"
  kill -TERM $p 2>/dev/null; wait $p 2>/dev/null; sleep 1
  [[ -z "$(mariadb -S "$D2/s.sock" -uroot -N -e "SHOW DATABASES LIKE 'rcheck\\_%'")" ]] && ok "after SIGTERM no throwaway schema remains" || bad "schema left after SIGTERM"
  # a scratch file pointing at the target's own server is refused
  chmod 600 "$T/d.cnf"; RIVETIT_RESTORE_SCRATCH_DEFAULTS="$T/d.cnf"; rc="$(run "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "same server" "$T/out" && ok "a scratch file that points at the target's server is refused" || bad "same-server scratch accepted"
  # IT-RT3: scratch defaults file must be trusted; plugin / init-command lines refused; a scratch server that holds schemas is refused
  RIVETIT_RESTORE_SCRATCH_DEFAULTS="$T/scratch.cnf"; chmod 666 "$T/scratch.cnf"; rc="$(run "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "not trusted" "$T/out" && ok "a group/other-writable scratch defaults file is refused" || bad "writable scratch defaults accepted (rc=$rc)"
  chmod 600 "$T/scratch.cnf"; printf 'plugin-dir=/tmp/evil\n' >> "$T/scratch.cnf"; rc="$(run "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "plugin" "$T/out" && ok "a scratch defaults file with plugin-dir is refused" || bad "plugin-dir accepted (rc=$rc)"
  printf '[client]\nsocket=%s\nuser=root\n' "$D2/s.sock" > "$T/scratch.cnf"; chmod 600 "$T/scratch.cnf"
  mariadb -S "$D2/s.sock" -uroot -e "CREATE DATABASE userdata_x"; rc="$(run "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "holds schemas of its own" "$T/out" && ok "a scratch server that holds a schema of its own is refused" || bad "scratch with user schemas accepted (rc=$rc)"
  mariadb -S "$D2/s.sock" -uroot -e "DROP DATABASE userdata_x"
  unset RIVETIT_RESTORE_SCRATCH_DEFAULTS
  # IT-RT3 (#86): with nothing configured the default is a private temporary server, not "skipped"
  unset RESTORE_SKIP_TEST_IMPORT
  runb(){ bash -c 'source "$1/deploy/lib/common.sh"; mysql_require_sandbox; sql_dump_preflight "$2" "$3" "$4"' _ "$ROOT" "$T/d.cnf" "$1" "$DB" >"$T/out" 2>&1; echo $?; }
  leftover(){ ls -d "$T"/rivetit-restore-test.* "$T"/rivetit-restore-ctl.* 2>/dev/null | head -1; }
  [[ "$(runb "$T/good.sql")" == 0 ]] && grep -q "private temporary database server" "$T/out" && grep -q "scratch instance passed" "$T/out" && ok "default: the dump is test-imported on a private temporary server" || { bad "default test import"; cat "$T/out"; }
  [[ -z "$(leftover)" ]] && ok "... which is gone again (no directory left behind)" || bad "temporary server directory left: $(leftover)"
  printf 'CREATE TABLE t (a int);\nINSERT INTO t VALUES (1);\nINSERT INTO t VALUES (2,3,4);\n' > "$T/trunc.sql"
  rc="$(runb "$T/trunc.sql")"; [[ "$rc" != 0 ]] && grep -q "nothing in" "$T/out" && ok "default: a dump that passes the filter but fails in the server is refused before the target is touched (the #86 case)" || { bad "failing dump accepted (rc=$rc)"; cat "$T/out"; }
  [[ -z "$(leftover)" ]] && ok "... and the temporary server is cleaned after the failure" || bad "left: $(leftover)"
  rc="$(RESTORE_SKIP_TEST_IMPORT=1 runb "$T/trunc.sql")"; [[ "$rc" == 0 ]] && grep -q "skipped on request" "$T/out" && ok "--skip-test-import skips it on purpose, with a warning" || bad "skip flag (rc=$rc)"
  # SIGTERM while the temporary server is up removes it
  bash -c 'source "$1/deploy/lib/common.sh"; mysql_require_sandbox; sql_dump_preflight "$2" "$3" "$4"' _ "$ROOT" "$T/d.cnf" "$T/slow.sql" "$DB" >/dev/null 2>&1 & p=$!
  for _ in $(seq 1 720); do kill -0 "$p" 2>/dev/null || break; [[ -n "$(leftover)" ]] && break; sleep 0.25; done
  [[ -n "$(leftover)" ]] && ok "the temporary server directory exists while the run is going" || bad "never saw the temporary directory"
  sleep 4; kill -TERM $p 2>/dev/null; wait $p 2>/dev/null; sleep 2
  [[ -z "$(leftover)" ]] && ok "after SIGTERM the temporary server and its files are gone" || bad "left after SIGTERM: $(leftover)"
  pgrep -f "$T/rivetit-restore-" >/dev/null && bad "a temporary mariadbd is still running" || ok "no temporary mariadbd process is left"
  # IT-RT4: root's ~/.my.cnf (a [client] user/password/socket) must not reach the temporary server's client (it used --defaults-extra-file, which is read BEFORE ~/.my.cnf)
  mkdir -p "$T/home"; printf '[client]\nuser=root\npassword=notthepassword\nsocket=/nonexistent/x.sock\nhost=127.0.0.1\n' > "$T/home/.my.cnf"; chmod 600 "$T/home/.my.cnf"
  out="$(HOME="$T/home" bash -c 'source "$1/deploy/lib/common.sh"; mysql_require_sandbox; _preflight_start_temp_instance "$2" || { echo "start failed: $_PREFLIGHT_TEMP_ERR"; exit 1; }
    mysql --defaults-file="$_PREFLIGHT_TEMP_DEFAULTS" -N -e "select 41+1" && echo "extra-file result: $(mysql --defaults-extra-file="$_PREFLIGHT_TEMP_DEFAULTS" -N -e "select 1" 2>&1 | head -1)"' _ "$ROOT" "$T/good.sql" 2>&1)"
  [[ "$out" == 42* ]] && ok "a poisoned ~/.my.cnf does not break or redirect the temporary server's client (--defaults-file is exclusive)" || { bad "~/.my.cnf poisoned the temporary server's client: $out"; }
  [[ "$out" == *"extra-file result: ERROR"* || "$out" == *"extra-file result: 1"* ]] && echo "note: control: --defaults-extra-file with that ~/.my.cnf gives: ${out##*result: }"
  [[ -z "$(leftover)" ]] && ok "... and that run left nothing behind" || bad "left: $(leftover)"
  # the reason a test import fails is shown (it used to be thrown away)
  rc="$(runb "$T/trunc.sql")"; grep -qiE "column count|ERROR [0-9]+" "$T/out" && ok "a failed test import shows the client's own error" || { bad "no reason shown (rc=$rc)"; tail -3 "$T/out"; }
  # a 20 MB row (a pasted image) imports: the temporary server is started with a large max_allowed_packet
  php -r '$f=fopen($argv[1],"w"); fwrite($f,"CREATE TABLE big (v longtext);\nINSERT INTO big VALUES (\x27".str_repeat("a",20*1024*1024)."\x27);\n"); fclose($f);' "$T/bigrow.sql"
  # IT-RT9: the test import has the TARGET's max_allowed_packet (IT-RT8), so what a 20 MB row does depends on the target: set it here, both ways, and put it back
  pkt0="$(mariadb -S "$DSC_SOCK" -uroot -N -e 'SELECT @@global.max_allowed_packet')"
  mariadb -S "$DSC_SOCK" -uroot -e 'SET GLOBAL max_allowed_packet=16777216'
  rc="$(runb "$T/bigrow.sql")"; [[ "$rc" != 0 ]] && ok "a 20 MB row is refused before any drop when the target accepts only 16 MB (the real import would fail the same way)" || bad "20 MB row passed a 16 MB target"
  mariadb -S "$DSC_SOCK" -uroot -e 'SET GLOBAL max_allowed_packet=67108864'
  rc="$(runb "$T/bigrow.sql")"; [[ "$rc" == 0 ]] && ok "a 20 MB row passes the test import when the target accepts 64 MB" || { bad "20 MB row refused at 64 MB (rc=$rc)"; tail -3 "$T/out"; }
  mariadb -S "$DSC_SOCK" -uroot -e "SET GLOBAL max_allowed_packet=${pkt0:-16777216}"
  rm -f "$T/bigrow.sql"
  # the temporary folder is not owned by the server's account and the client file is in a root-only (here: owner-only) folder
  # (as non-root the server runs as this user; the root case needs a root run and is not exercised here)
  # a target with NO_BACKSLASH_ESCAPES / ANSI_QUOTES is refused (the filter reads backslashes as escapes)
  mariadb -S "$DSC_SOCK" -uroot -e "SET GLOBAL sql_mode=CONCAT(@@GLOBAL.sql_mode, ',NO_BACKSLASH_ESCAPES')"
  rc="$(runb "$T/good.sql")"; mariadb -S "$DSC_SOCK" -uroot -e "SET GLOBAL sql_mode=REPLACE(REPLACE(@@GLOBAL.sql_mode, ',NO_BACKSLASH_ESCAPES', ''), 'NO_BACKSLASH_ESCAPES,', '')"
  # IT-RT5: no longer refused: every connection of the restore is pinned (utf8mb4, plain sql_mode), so the target's setting cannot change how the dump is read
  [[ "$rc" == 0 ]] && grep -q "pinned sql_mode" "$T/out" && ok "a target whose sql_mode has NO_BACKSLASH_ESCAPES is handled by the pinned session (not merely refused)" || { bad "NO_BACKSLASH_ESCAPES target: rc=$rc"; tail -3 "$T/out"; }
  rc="$(runb "$T/good.sql")"; [[ "$rc" == 0 ]] && ok "... and accepted again once the mode is removed" || { bad "good dump refused after reverting sql_mode"; tail -3 "$T/out"; }
  # the scratch-defaults option check: loose- prefixed forms and !include
  RIVETIT_RESTORE_SCRATCH_DEFAULTS="$T/scratch.cnf"; export RIVETIT_RESTORE_SCRATCH_DEFAULTS
  printf '[client]\nsocket=%s\nuser=root\nloose-plugin-dir=/tmp/evil\n' "$D2/s.sock" > "$T/scratch.cnf"; chmod 600 "$T/scratch.cnf"
  rc="$(runb "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "not accepted" "$T/out" && ok "loose-plugin-dir in the scratch defaults is refused" || bad "loose-plugin-dir accepted (rc=$rc)"
  printf '[client]\nsocket=%s\nuser=root\nloose-default-auth=evil\n' "$D2/s.sock" > "$T/scratch.cnf"
  rc="$(runb "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "not accepted" "$T/out" && ok "loose-default-auth in the scratch defaults is refused" || bad "loose-default-auth accepted (rc=$rc)"
  printf 'init-command=select 1\n' > "$T/inc.cnf"; chmod 600 "$T/inc.cnf"; printf '[client]\nsocket=%s\nuser=root\n!include %s\n' "$D2/s.sock" "$T/inc.cnf" > "$T/scratch.cnf"
  rc="$(runb "$T/good.sql")"; [[ "$rc" != 0 ]] && grep -q "include" "$T/out" && ok "!include in the scratch defaults is refused" || bad "!include accepted (rc=$rc)"
  unset RIVETIT_RESTORE_SCRATCH_DEFAULTS
  # no server binary on PATH (a client-only host, the Docker image): the message says what to do
  rc="$(PATH="$(dirname "$(command -v mysql)"):$(dirname "$(command -v php)"):/usr/bin:/bin" PATH_NOSRV=1 bash -c 'for b in mariadbd mysqld; do command -v $b >/dev/null && exit 99; done; exit 0' ; echo $?)"
  if [[ "$rc" == 0 ]]; then
    rc="$(PATH="$(dirname "$(command -v mysql)"):$(dirname "$(command -v php)"):/usr/bin:/bin" runb "$T/good.sql")"
    [[ "$rc" != 0 ]] && grep -q "skip-test-import" "$T/out" && ok "no server binary: refused with the way out (--skip-test-import / RIVETIT_RESTORE_SCRATCH_DEFAULTS)" || { bad "no-server message (rc=$rc)"; tail -3 "$T/out"; }
  else echo "note: a server binary is on the minimal PATH here; client-only message not exercised"; fi
  export RESTORE_SKIP_TEST_IMPORT=1
else echo "SKIP scratch-instance tests: mariadbd / mariadb-install-db not available"; fi
grep -q 'sql_dump_preflight' "$ROOT/deploy/restore_admin_zip.sh" && grep -q 'sql_dump_preflight' "$ROOT/deploy/restore.sh" && ok "both restore scripts call it" || bad "scripts do not call the preflight"
awk '/sql_dump_preflight "/{p=NR} /drop_sql="\$\(mysql/{d=NR} END{exit !(p && d && p<d)}' "$ROOT/deploy/restore_admin_zip.sh" && ok "restore_admin_zip.sh: preflight runs before the DROP step" || bad "preflight not before drop"
exit $fail
