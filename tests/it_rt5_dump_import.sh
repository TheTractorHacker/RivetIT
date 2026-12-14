#!/usr/bin/env bash
# IT-RT5: the restore import is non-bypassable BY CONSTRUCTION, not by guessing where the server splits statements. Real MariaDB client against a PRIVATE
# server (own datadir under /tmp, killed by pid file on exit):
#   - the PINNED session (mysql_require_sandbox: utf8mb4, plain sql_mode, per-statement time limit) beats a target whose global sql_mode has
#     NO_BACKSLASH_ESCAPES / ANSI_QUOTES and a client defaults file with a multi-byte character set (control: the unpinned client IS fooled);
#   - a looping trigger ends with an error instead of hanging the restore;
#   - what mariadb-dump and the in-app backup writer produce (views, triggers incl. nested blocks and handlers, routines, a trigger ending in a "--"
#     comment, a view that calls a function) passes the filter, imports as a confined user and gives the same objects; the setup wizard's importer reads it too;
#   - the restore account must not be server-wide; the scratch-defaults file is an allowlist; (docker, as root) the temporary server runs as the
#     unprivileged account without --user and without touching the live server's PAM helper folder, and install.sh's key file copy never follows a link.
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v mariadb >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and mariadb on PATH"; exit 77; }
W="$(mktemp -d /tmp/rt5dump.XXXXXX)"; fail=0; SPID=""
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){ [[ -n "${KEEP:-}" ]] && { echo "kept $W"; return; }
  local p; p="$(cat "$W/run/s.pid" 2>/dev/null)"
  [[ -n "$p" ]] && kill "$p" 2>/dev/null && { for _ in $(seq 1 60); do kill -0 "$p" 2>/dev/null || break; sleep 0.25; done; kill -9 "$p" 2>/dev/null; }
  [[ -n "${SPID:-}" ]] && kill "$SPID" 2>/dev/null
  local pp; for pp in /proc/[0-9]*; do [[ -r "$pp/cmdline" ]] || continue; if tr '\0' ' ' < "$pp/cmdline" 2>/dev/null | grep -q -- "^mariadbd .*--datadir=$W/data"; then kill "${pp#/proc/}" 2>/dev/null; sleep 1; kill -9 "${pp#/proc/}" 2>/dev/null; fi; done
  rm -rf "$W"
}
trap 'cleanup; exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp"; chmod 700 "$W"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; tail -3 "$W/install.log"; rm -rf "$W"; exit 2; }
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$W/run/s.sock" --pid-file="$W/run/s.pid" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M --innodb-log-file-size=32M >/dev/null 2>&1 &
SPID=$!
for _ in $(seq 1 120); do mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
mariadb -S "$W/run/s.sock" -uroot -e 'SELECT 1' >/dev/null 2>&1 || { echo "private server did not start"; cleanup; exit 2; }
SOCK="$W/run/s.sock"; R="mariadb -S $SOCK -uroot"
$R -e "CREATE USER 'rt5app'@'localhost' IDENTIFIED BY 'pw5'; GRANT ALL ON \`rt5\\_scratch%\`.* TO 'rt5app'@'localhost'; CREATE DATABASE rt5_scratch_cmd;"
printf '[client]\nsocket=%s\nuser=rt5app\npassword=pw5\n' "$SOCK" > "$W/app.cnf"
printf '[client]\nsocket=%s\nuser=root\n' "$SOCK" > "$W/root.cnf"
source "$ROOT/deploy/lib/common.sh"; set +e
register_exit_hook cleanup
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$W" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W"
export RIVETIT_RESTORE_STATEMENT_TIMEOUT=3
mysql_require_sandbox
A=" ${MYSQL_SANDBOX_ARGS[*]} "
[[ "$A" == *" --default-character-set=utf8mb4 "* && "$A" == *"--init-command=SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION', time_zone='+00:00', div_precision_increment=4, lc_time_names='en_US', default_week_format=0, group_concat_max_len=1048576, collation_connection='utf8mb4_general_ci' /*M!110200 , character_set_collations='utf8mb4=utf8mb4_general_ci' */ /*M!100108 , max_statement_time=3 */"* ]] && ok "the client arguments pin utf8mb4, sql_mode and a statement time limit" || bad "pinned args: ${MYSQL_SANDBOX_ARGS[*]}"
CORP="$ROOT/tests/fixtures/dump_corpus"
D(){ $R -N -e "SHOW DATABASES LIKE '$1'"; }

# --- 1. pinned session vs a hostile target configuration ------------------------------------------------------------------------------------------
printf '[client]\nsocket=%s\nuser=root\ndefault-character-set=gbk\ninit-command=SET SESSION sql_mode=%s\n' "$SOCK" "'NO_BACKSLASH_ESCAPES'" > "$W/hostile.cnf"
$R -e "SET GLOBAL sql_mode='NO_BACKSLASH_ESCAPES,ANSI_QUOTES'; DROP DATABASE IF EXISTS pwned_nbe; CREATE TABLE rt5_scratch_cmd.t (a varchar(50), b varchar(50));"
P9="$CORP/r3_r3-restore_payloads_p9_nbe.sql"
php "$ROOT/deploy/lib/sql_dump_filter.php" "$P9" >/dev/null 2>&1 && bad "p9 passes the filter" || ok "(IT-RT6) the filter now refuses the NBE payload too (two values with no comma between them); the server-mode defence below stays"
mariadb --defaults-extra-file="$W/hostile.cnf" --sandbox --binary-mode --local-infile=0 rt5_scratch_cmd < "$P9" >/dev/null 2>&1
[[ -n "$(D pwned_nbe)" ]] && ok "control: an UNPINNED client on that target is fooled (pwned_nbe was created)" || bad "control did not reproduce"
$R -e "DROP DATABASE IF EXISTS pwned_nbe"
mariadb --defaults-extra-file="$W/hostile.cnf" "${MYSQL_SANDBOX_ARGS[@]}" rt5_scratch_cmd < "$P9" >/dev/null 2>&1
[[ -z "$(D pwned_nbe)" ]] && ok "the PINNED client does not create it (the dump is read the way it was checked)" || bad "pinned client was fooled"
$R -e "SET GLOBAL sql_mode=DEFAULT"

# --- 2. a looping trigger ends -------------------------------------------------------------------------------------------------------------------
$R -e "DROP DATABASE IF EXISTS rt5_scratch_loop; CREATE DATABASE rt5_scratch_loop"
t0=$(date +%s)
timeout 60 mariadb --defaults-extra-file="$W/app.cnf" "${MYSQL_SANDBOX_ARGS[@]}" rt5_scratch_loop < "$CORP/r4_r4-dumpfilter_payloads_a8_loop.sql" >/dev/null 2>"$W/loop.err"; rc=$?
t1=$(date +%s)
[[ $rc -ne 0 && $rc -ne 124 && $((t1 - t0)) -lt 30 ]] && grep -qi "interrupted\|max_statement_time\|timeout" "$W/loop.err" && ok "a looping trigger is stopped by the statement time limit (rc=$rc after $((t1 - t0)) s)" || { bad "loop not stopped: rc=$rc after $((t1 - t0)) s"; cat "$W/loop.err" | head -3; }

# --- 3. legit dumps round trip ---------------------------------------------------------------------------------------------------------------------
SRC=rt5_scratch_src
APP="mariadb --defaults-extra-file=$W/app.cnf"
$R -e "DROP DATABASE IF EXISTS $SRC; CREATE DATABASE $SRC"
cat > "$W/mk.sql" <<'SQL'
create table t (id int primary key auto_increment, a varchar(50), b int default 0, ts timestamp default current_timestamp, bl blob, d decimal(10,2), j text, bits bit(5)) engine=InnoDB;
create table u (id int primary key, v varchar(20));
insert into t (a,b,bl,d,j,bits) values ('x\'y"z\\w',1,0xDEADBEEF,1.50,'café \n nl;--',b'10101'),(null,-3,null,-0.25,'--;',b'1');
insert into u values (1,'a;b');
delimiter $$
create trigger tr1 before insert on t for each row set new.b = coalesce(new.b,0)$$
create trigger tr2 before update on t for each row begin set new.b = new.b + 1; if new.b > 100 then set new.b = 100; end if; end$$
create trigger tr3 after delete on t for each row begin declare continue handler for 1062 begin set @q = 1; end; declare exit handler for sqlstate '23000' begin set @q = 2; end; delete from u where id=old.id; end$$
create procedure p1(in x int) begin select x; end$$
create procedure p2(in x int) lbl: begin declare y int default 0; while y < x do set y = y + 1; end while; case when y > 2 then select 1; else select 2; end case; end lbl$$
create function f1(x int) returns int deterministic begin return x * 2; end$$
create procedure p3() begin select 1 as end; select 'begin;' as s; end$$
delimiter ;
create view v1 as select id, a, case when b > 1 then 'hi' else 'lo' end as c from t;
create view v2 as select id, f1(b) as dbl from t;
SQL
$APP "${MYSQL_SANDBOX_ARGS[@]}" $SRC < "$W/mk.sql" 2>"$W/mk.err" || { bad "could not build the source schema"; cat "$W/mk.err" | head -3; }
objsum(){ $R -N -e "SELECT MD5(CONCAT_WS('|',
  (SELECT GROUP_CONCAT(CONCAT(TRIGGER_NAME,'=',MD5(REGEXP_REPLACE(ACTION_STATEMENT,'[[:space:]]+|--.*$',''))) ORDER BY TRIGGER_NAME) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='$1'),
  (SELECT GROUP_CONCAT(CONCAT(ROUTINE_NAME,'=',MD5(ROUTINE_DEFINITION)) ORDER BY ROUTINE_NAME) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='$1'),
  (SELECT GROUP_CONCAT(CONCAT(TABLE_NAME,'=',MD5(REPLACE(VIEW_DEFINITION,CONCAT('\`','$1','\`.'),''))) ORDER BY TABLE_NAME) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='$1')))"; }
rows(){ $R -N -e "SELECT MD5(CONCAT((SELECT GROUP_CONCAT(CONCAT_WS('~',id,a,b,HEX(bl),d,j,bits+0) ORDER BY id) FROM \`$1\`.t),(SELECT GROUP_CONCAT(CONCAT_WS('~',id,v) ORDER BY id) FROM \`$1\`.u)))"; }
mariadb-dump --defaults-extra-file="$W/app.cnf" --routines --triggers --single-transaction "$SRC" > "$W/dump_md.sql" 2>"$W/md.err" || { bad "mariadb-dump failed"; head -3 "$W/md.err"; }
want_md="$(objsum $SRC)"
# a trigger whose stored text ends in a "--" comment (the in-app writer used to glue "$$" onto it; mariadb-dump itself cannot restore such a trigger,
# it writes "-- note */" inside its executable comment)
php -r 'mysqli_report(MYSQLI_REPORT_OFF); $m=new mysqli("localhost","rt5app","pw5",$argv[2],0,$argv[1]); $m->query("CREATE TRIGGER trc BEFORE INSERT ON u FOR EACH ROW BEGIN SET NEW.v = 1; SET NEW.v = 2; END -- trailing note"); echo $m->error;' "$SOCK" "$SRC"
php "$ROOT/tests/it_rt5_inapp_dump.php" "$SOCK" rt5app pw5 "$SRC" "$W/dump_app.sql" >/dev/null 2>"$W/app_dump.err" || { bad "in-app dump failed"; head -3 "$W/app_dump.err"; }
want_obj="$(objsum $SRC)"; want_rows="$(rows $SRC)"
n=0
for kind in md app; do
  n=$((n + 1)); DST="rt5_scratch_dst$n"
  deny="$W/deny$n.txt"; $R -N -e "SHOW DATABASES" > "$deny"
  if php "$ROOT/deploy/lib/sql_dump_filter.php" --deny-schemas-file="$deny" "$W/dump_$kind.sql" 2>"$W/f.err"; then ok "$kind: the real dump passes the filter"; else bad "$kind: dump refused: $(cat "$W/f.err")"; continue; fi
  $R -e "DROP DATABASE IF EXISTS $DST; CREATE DATABASE $DST"
  if $APP "${MYSQL_SANDBOX_ARGS[@]}" "$DST" < "$W/dump_$kind.sql" >/dev/null 2>"$W/imp.err"; then ok "$kind: imports with the pinned, sandboxed client as the confined account"; else bad "$kind: import failed: $(head -c 300 "$W/imp.err")"; continue; fi
  want="$want_obj"; [[ "$kind" == md ]] && want="$want_md"
  [[ "$(objsum $DST)" == "$want" ]] && ok "$kind: views, triggers (incl. the '-- note' one) and routines are the same" || bad "$kind: object definitions differ"
  [[ "$(rows $DST)" == "$want_rows" ]] && ok "$kind: rows are the same (hex, BIT, quotes, ';' and '--' inside strings)" || bad "$kind: rows differ"
done
# the setup wizard's importer reads the in-app dump (it used to leave a stray "$" after "$$")
$R -e "DROP DATABASE IF EXISTS rt5_scratch_wiz; CREATE DATABASE rt5_scratch_wiz"
php -r 'mysqli_report(MYSQLI_REPORT_OFF);
  require_once $argv[3]."/setup/setup_functions.php";
  $m=new mysqli("localhost","rt5app","pw5","rt5_scratch_wiz",0,$argv[1]); try { importSqlFile($m,$argv[2]); echo "imported\n"; } catch (Throwable $e) { echo "ERR ".$e->getMessage()."\n"; }' "$SOCK" "$W/dump_app.sql" "$ROOT" > "$W/wiz.out" 2>&1
grep -q imported "$W/wiz.out" && [[ "$(objsum rt5_scratch_wiz)" == "$want_obj" ]] && ok "the setup wizard importer restores the in-app dump (triggers included)" || { bad "wizard importer: $(head -c 300 "$W/wiz.out")"; }

# --- 4. the restore account must not be server-wide; the scratch defaults file is an allowlist ----------------------------------------------------------
export RESTORE_SKIP_TEST_IMPORT=1
# IT-RT6: a confined account is exactly the target schema (a wildcard grant such as rt5\_scratch% is refused now); narrow rt5app to the one schema
$R -e "REVOKE ALL PRIVILEGES ON \`rt5\\_scratch%\`.* FROM 'rt5app'@'localhost'; GRANT ALL ON \`rt5\\_scratch\\_cmd\`.* TO 'rt5app'@'localhost'; FLUSH PRIVILEGES"
out="$( ( sql_dump_preflight "$W/root.cnf" "$W/dump_md.sql" rt5_scratch_cmd ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && "$out" == *"server-wide"* ]] && ok "a server-wide restore account is refused" || bad "root account accepted (rc=$rc): $(echo "$out" | tail -2)"
out="$( RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 sql_dump_preflight "$W/root.cnf" "$W/dump_md.sql" rt5_scratch_cmd 2>&1 )"; rc=$?
[[ $rc -eq 0 && "$out" == *"RIVETIT_RESTORE_ALLOW_PRIVILEGED"* ]] && ok "... unless it is accepted on purpose (with a warning)" || bad "override (rc=$rc): $(echo "$out" | tail -2)"
out="$( sql_dump_preflight "$W/app.cnf" "$W/dump_md.sql" rt5_scratch_cmd 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "the confined application account passes" || bad "app account refused (rc=$rc): $(echo "$out" | tail -2)"
chk(){ printf '%b' "$1" > "$W/sd.cnf"; _preflight_scratch_defaults_reason "$W/sd.cnf" >/dev/null 2>&1; echo $?; }
[[ "$(chk '[client]\nsocket=/x\nuser=root\n')" == 0 ]] && ok "scratch defaults: plain connection options are accepted" || bad "scratch defaults: plain refused"
for c in '[client]\nloose-plugin-dir=/e\n' '[client]\nenable-plugin-dir=/e\n' '[client]\nplugin_dir=/e\n' '[client]\nplugin-d=/e\n' '[client]\ninit-connect=x\n' '!include /e/x.cnf\n[client]\nuser=root\n' '!includedir /e\n' '[client]\nlocal-infile=1\n' '[mysqld]\nplugin-load=x\n' 'user=root\n' '[client]\nloose-default-auth=x\n' '[client]\nmaximum-pager=x\n' '[client]\npager=x\n'; do
  [[ "$(chk "$c")" == 1 ]] && ok "scratch defaults refused: $(printf '%b' "$c" | tr '\n' ' ' | cut -c1-48)" || bad "scratch defaults accepted: $(printf '%b' "$c" | tr '\n' ' ')"
done

# --- 5. as root in a container: the temporary server, the PAM helper folder, the key file copy -------------------------------------------------------
if command -v docker >/dev/null 2>&1 && docker image inspect mariadb:11 >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
  cat > "$W/roottest.sh" <<'RT'
ln -s /usr/bin/mariadb /usr/local/bin/mysql 2>/dev/null
export RIVETIT_RESTORE_TMPDIR=/tmp
source /w/deploy/lib/common.sh; mysql_require_sandbox 2>/dev/null; printf x > /tmp/d.sql
pam_before="$(stat -c '%U %a' /usr/lib/mysql/plugin/auth_pam_tool_dir /usr/lib/mysql/plugin/auth_pam_tool_dir/auth_pam_tool 2>/dev/null | tr '\n' ',')"
_preflight_start_temp_instance /tmp/d.sql || { echo "STARTFAIL $_PREFLIGHT_TEMP_ERR"; exit 1; }
echo "SVC $_PREFLIGHT_SVC_USER"
echo "PROCUSER $(ps -o user= -C mariadbd | head -1) UID0=$(ps -o uid= -C mariadbd | head -1 | tr -d ' ')"
echo "RUNDIR $(stat -c '%U:%a' /tmp/rivetit-restore-test.*/run)"
echo "PAM before=$pam_before after=$(stat -c '%U %a' /usr/lib/mysql/plugin/auth_pam_tool_dir /usr/lib/mysql/plugin/auth_pam_tool_dir/auth_pam_tool 2>/dev/null | tr '\n' ',')"
echo "CLIENTCNF $(stat -c '%U:%a' "$_PREFLIGHT_TEMP_DEFAULTS") PW=$(grep -c '^password=.' "$_PREFLIGHT_TEMP_DEFAULTS")"
SOCKP="$(ls /tmp/rivetit-restore-test.*/run/s.sock)"
# IT-RT6: nobody but root reaches the socket (run/ is 0700 root) and the SQL account answers only to OS uid 0 (socket authentication): no passwordless root
EMPTYPW=closed
for u in www-data rivetit-restore; do setpriv --reuid="$(id -u $u)" --regid="$(id -g $u)" --clear-groups -- mysql --no-defaults -S "$SOCKP" -uroot -e 'select 1' >/dev/null 2>&1 && EMPTYPW="open($u)"; done
echo "EMPTYPW $EMPTYPW"
chmod 711 "$(dirname "$SOCKP")"
setpriv --reuid="$(id -u www-data)" --regid="$(id -g www-data)" --clear-groups -- mysql --no-defaults -S "$SOCKP" -uroot -e 'select 1' >/dev/null 2>&1 && echo "SOCKAUTH open" || echo "SOCKAUTH closed"
chmod 700 "$(dirname "$SOCKP")"
MYSQL_PWD=wrong mysql --defaults-file="$_PREFLIGHT_TEMP_DEFAULTS" -N -e 'select 1' 2>&1 | head -1
useradd -r -M -s /bin/bash loginuser 2>/dev/null
RIVETIT_RESTORE_TEMP_USER=root _preflight_pick_svc_user && echo "ROOT accepted" || echo "ROOT refused: $_PREFLIGHT_TEMP_ERR"
RIVETIT_RESTORE_TEMP_USER=mysql _preflight_pick_svc_user /var/lib/mysql && echo "MYSQL accepted" || echo "MYSQL refused: $_PREFLIGHT_TEMP_ERR"
RIVETIT_RESTORE_TEMP_USER=loginuser _preflight_pick_svc_user && echo "LOGIN accepted" || echo "LOGIN refused: $_PREFLIGHT_TEMP_ERR"
RIVETIT_RESTORE_TEMP_USER=www-data _preflight_pick_svc_user && echo "WWW accepted" || echo "WWW refused: $_PREFLIGHT_TEMP_ERR"
_preflight_drop_scratch; ls /tmp | grep -c rivetit-restore
RT
  out="$(docker run --rm --entrypoint bash --tmpfs /tmp:size=900m -v "$ROOT:/w:ro" -v "$W/roottest.sh:/rt.sh:ro" mariadb:11 /rt.sh 2>&1)"
  echo "$out" | grep -q '^SVC rivetit-restore' && ok "root: the temporary server's account is the dedicated rivetit-restore (created on demand)" || bad "root: account: $(echo "$out" | head -3)"
  echo "$out" | grep -qE '^PROCUSER rivetit' && ! echo "$out" | grep -q 'UID0=0$' && ok "root: mariadbd runs as that account, not root, started without --user (setpriv)" || bad "root: process: $(echo "$out" | grep PROCUSER)"
  echo "$out" | grep -q '^RUNDIR root:700' && ok "root: the server's run folder is taken back by root (0700: nobody else can reach the socket) after startup (no socket swap)" || bad "root: rundir $(echo "$out" | grep RUNDIR)"
  echo "$out" | grep -E '^PAM ' | awk '{split($2,a,"=");} /before=(.*)after=/ {print}' | grep -q . && b="$(echo "$out" | grep '^PAM ' | sed 's/^PAM before=\(.*\),* after=.*/\1/')" && a="$(echo "$out" | grep '^PAM ' | sed 's/.* after=//')" && [[ "${b%,}" == "${a%,}" ]] && ok "root: the live server's PAM helper folder keeps its owner and mode ($a)" || bad "root: PAM folder changed: $(echo "$out" | grep '^PAM ')"
  echo "$out" | grep -q '^CLIENTCNF root:600 PW=0' && echo "$out" | grep -q 'EMPTYPW closed' && echo "$out" | grep -q 'SOCKAUTH closed' && ok "root: the temporary server's root is socket-authenticated (only OS uid 0; no password anywhere) and its socket folder is closed to every other account" || bad "root: password: $(echo "$out" | grep -E 'CLIENTCNF|EMPTYPW')"
  echo "$out" | grep -q "ROOT refused" && echo "$out" | grep -q "MYSQL refused" && echo "$out" | grep -q "LOGIN refused" && echo "$out" | grep -q "WWW refused" && ok "root: root, the live server's account, a login-shell account and the web user are refused as the server's account" || bad "root: accounts: $(echo "$out" | grep -E 'accepted|refused')"
  [[ "$(echo "$out" | tail -1)" == 0 ]] && ok "root: nothing is left behind" || bad "root: leftovers: $(echo "$out" | tail -1)"
  # install.sh create_instance_keyfile
  sed -n '/^_KEYFILE_TMP=""/,/^run_app_setup() {/p' "$ROOT/deploy/install.sh" | sed '$d' > "$W/kf_fn.sh"
  cat > "$W/kftest.sh" <<'KF'
source /w/deploy/lib/common.sh; set +e; source /kf_fn.sh
sudo(){ shift 2; setpriv --reuid="$(id -u www-data)" --regid="$(id -g www-data)" --clear-groups -- "$@"; }
mkdir -p /bin2; cat > /bin2/php <<'P'
#!/bin/bash
p="${@: -1}"
case "${KFMODE:-ok}" in ok) echo '{"keys":[]}' > "$p";; link) ln -s /etc/shadow "$p";; hard) ln /etc/passwd "$p" 2>/dev/null || ln -s /etc/shadow "$p";; esac
echo "Key file made"
P
chmod +x /bin2/php; export PATH="/bin2:$PATH"
mkdir -p /app/vendor; : > /app/vendor/autoload.php; chown -R root:root /app; APP_DIR=/app; USE_EXISTING_KEYFILE_ARG=0
run(){ ( trap _cleanup_tmpfiles EXIT; export KEYFILE_ARG="$1" KFMODE="$2"; create_instance_keyfile ) 2>&1; echo "rc=$?"; }
r="$(run /etc/rt/keys.json ok)"; [[ "$r" == *rc=0 && -f /etc/rt/keys.json && "$(stat -c '%U:%G:%a' /etc/rt/keys.json)" == root:www-data:640 ]] && echo "KF ok-installed" || echo "KF FAIL ok: $r"
r="$(run /etc/rt/k2.json link)"; [[ "$r" != *rc=0 && ! -e /etc/rt/k2.json ]] && echo "KF symlink-refused" || { echo "KF FAIL link: $r"; head -c 40 /etc/rt/k2.json; }
r="$(run /etc/rt/k3.json hard)"; [[ "$r" != *rc=0 && ! -e /etc/rt/k3.json ]] && echo "KF hardlink-refused" || echo "KF FAIL hard: $r"
ln -s /app /srv-applink; r="$(run /srv-applink/sub/keys.json ok)"; [[ "$r" != *rc=0 && ! -e /app/sub && "$r" == *"application folder"* ]] && echo "KF applink-refused" || echo "KF FAIL applink: $r"
ls /tmp | grep -c '^tmp\.' | sed 's/^/KF leftovers /'
KF
  out="$(docker run --rm --entrypoint bash --tmpfs /tmp:size=100m -v "$ROOT:/w:ro" -v "$W/kf_fn.sh:/kf_fn.sh:ro" -v "$W/kftest.sh:/kf.sh:ro" mariadb:11 /kf.sh 2>&1)"
  echo "$out" | grep -q "KF ok-installed" && ok "install.sh keyfile: a plain ring is installed root:www-data 0640" || bad "keyfile install: $(echo "$out" | tail -4)"
  echo "$out" | grep -q "KF symlink-refused" && ok "install.sh keyfile: a planted symlink to a root-only file is refused (nothing copied)" || bad "keyfile symlink: $(echo "$out" | tail -4)"
  echo "$out" | grep -q "KF hardlink-refused" && ok "install.sh keyfile: a hard link is refused" || bad "keyfile hardlink: $(echo "$out" | tail -4)"
  echo "$out" | grep -q "KF applink-refused" && ok "install.sh keyfile: a --keyfile path through a symlink into the app folder is refused before anything is created" || bad "keyfile applink: $(echo "$out" | tail -4)"
  echo "$out" | grep -q "KF leftovers 0" && ok "install.sh keyfile: no temp folder is left" || bad "keyfile leftovers: $(echo "$out" | tail -1)"
else
  echo "SKIP: docker / the mariadb:11 image are not available; the root-only checks (setpriv, run folder, PAM helper, key file copy) were not run"
fi
[[ $fail -eq 0 ]] && echo "ALL PASS" || echo "FAILURES"
exit $fail
