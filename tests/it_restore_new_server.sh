#!/usr/bin/env bash
# Restore onto a new server (deploy/restore.sh's REAL prepare / preflight / import): a mariadb-dump made under one account with a view, restored under
# another one that an earlier install gave no view privileges; data containing "DEFINER=" stays byte for byte; a missing object is reported.
# PRIVATE MariaDB only (own datadir under /tmp, removed on exit). Run: bash tests/it_restore_new_server.sh
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v mariadbd >/dev/null && command -v mariadb-install-db >/dev/null && command -v mariadb-dump >/dev/null || { echo "SKIP: needs mariadbd, mariadb-install-db and mariadb-dump on PATH"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: run as an unprivileged user"; exit 77; }
W="$(mktemp -d /tmp/itnew.XXXXXX)"; chmod 700 "$W"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cleanup(){ [[ -n "${SPID:-}" ]] && { kill "$SPID" 2>/dev/null; wait "$SPID" 2>/dev/null; }; rm -rf "$W"; }
trap cleanup EXIT
trap 'exit 143' INT TERM HUP
mkdir -p "$W/data" "$W/run" "$W/tmp" "$W/bin"
mariadb-install-db --no-defaults --datadir="$W/data" --auth-root-authentication-method=normal --skip-test-db >"$W/install.log" 2>&1 || { echo "install-db failed"; exit 2; }
SOCK="$W/run/s.sock"
mariadbd --no-defaults --datadir="$W/data" --tmpdir="$W/tmp" --socket="$SOCK" --skip-networking --log-error="$W/run/err.log" --innodb-buffer-pool-size=64M >/dev/null 2>&1 &
SPID=$!
R="mariadb --no-defaults -S $SOCK -uroot -N -r"
for _ in $(seq 1 120); do $R -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 0.25; done
$R -e 'SELECT 1' >/dev/null || { echo "private server did not start"; exit 2; }
# the scripts' own `mysql` calls: the target's (--defaults-extra-file) and root's reach the private server; the preflight's own temporary server keeps its file
cat > "$W/bin/mysql" <<SH
#!/bin/bash
case "\$1" in
  --defaults-file=*) if grep -q '^socket' "\${1#*=}"; then exec mariadb "\$@"; fi ;&
  --defaults-extra-file=*) f="\$1"; shift; exec mariadb "\$f" --socket="$SOCK" "\$@" ;;
  --help) exec mariadb --help ;;
  *) exec mariadb --no-defaults --socket="$SOCK" -uroot "\$@" ;;
esac
SH
chmod 755 "$W/bin/mysql"

basic="SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES"
$R -e "CREATE DATABASE itn_src; CREATE USER itn_old@localhost IDENTIFIED BY 'pw'; GRANT ALL ON itn_src.* TO itn_old@localhost;
       CREATE DATABASE itn_scratch_dst; CREATE USER itn_new@localhost IDENTIFIED BY 'pw'; GRANT $basic ON itn_scratch_dst.* TO itn_new@localhost;"
mariadb --no-defaults -S "$SOCK" -uitn_old -ppw itn_src <<'SQL'
CREATE TABLE tickets (id int PRIMARY KEY, body text);
INSERT INTO tickets VALUES (1,'DEFINER=`x`@`y` SQL SECURITY DEFINER;\n/*!50017 DEFINER=`x`@`y`*/'),(2,'it''s -- not "a" comment');
CREATE VIEW v_open AS SELECT id, 'DEFINER=`x`@`y`' AS note FROM tickets;
SQL
mariadb-dump --no-defaults -S "$SOCK" -uroot --single-transaction --quick --routines --triggers itn_src > "$W/plain.sql"
rows="$($R itn_src -e 'SELECT id, HEX(body) FROM tickets ORDER BY id')"

run() {   # run <extra bash>
    rm -rf "$W/x"; mkdir "$W/x"; cp "$W/plain.sql" "$W/x/backup.sql"
    PATH="$W/bin:$PATH" TMPDIR="$W/tmp" RIVETIT_RESTORE_TMPDIR="$W" bash -c '
        source "$1/deploy/restore.sh"
        DB_HOST=localhost DB_USER=itn_new DB_PASS=pw DB_NAME=itn_scratch_dst EXTRACT_DIR="$2" BACKUP_FILE=backup APP_DIR=app NO_PRE_RESTORE_BACKUP_CONFIRMED=1
        mysql_require_sandbox
        rivetit_work_dir; rivetit_prepare_dump "$2/backup.sql" "$RIVETIT_WORK_DIR"; SQL_FILE="$RIVETIT_WORK_DIR/restore.prepared"
        restore_all() { preflight_database; rivetit_require_app_grants "$RESTORE_DEFAULTS_FILE" "$DB_NAME"; import_database; }
        eval "$3"
    ' _ "$ROOT" "$W/x" "$1" 2>&1
}
marker() { $R -e "SELECT CONCAT((SELECT GROUP_CONCAT(table_name) FROM information_schema.tables WHERE table_schema='itn_scratch_dst'), ' ', (SELECT v FROM itn_scratch_dst.keep))"; }
$R -e "CREATE TABLE itn_scratch_dst.keep (v int); INSERT INTO itn_scratch_dst.keep VALUES (7)"
before="$($R -e "SHOW GRANTS FOR itn_new@localhost")"
out="$(run 'restore_all')"; rc=$?
[[ $rc -ne 0 && "$out" == *"Nothing was changed"* && "$(marker)" == "keep 7" && "$($R -e "SHOW GRANTS FOR itn_new@localhost")" == "$before" ]] \
    && ok "missing privileges: nothing granted, nothing changed" || bad "grants: rc=$rc $(echo "$out" | tail -5)"
cmd="$(grep -o "sudo mysql -e '.*'" <<< "$out" | head -1)"; sql="${cmd#*\'}"; sql="${sql%\'}"
[[ "$sql" == "GRANT CREATE VIEW, SHOW VIEW ON "* ]] && ok "the printed command names only what is missing" || bad "command: $cmd"
$R -e "$sql"
out="$(run 'restore_all; [[ -z "$OBJECT_PROBLEMS" ]]')"; rc=$?
[[ $rc -eq 0 ]] && ok "restore under another account succeeds" || bad "restore: $(echo "$out" | tail -5)"
mkdir -p "$W/home"; printf '[client]\nuser=nobody_such\npassword=wrong\n' > "$W/home/.my.cnf"
out="$(HOME="$W/home" run 'restore_all; [[ -z "$OBJECT_PROBLEMS" ]]')"; rc=$?
[[ $rc -eq 0 ]] && ok "a ~/.my.cnf of the invoking user does not replace the target account" || bad "my.cnf: $(echo "$out" | tail -5)"
[[ "$($R -e "SELECT definer FROM information_schema.views WHERE table_schema='itn_scratch_dst'")" == itn_new@localhost ]] && ok "the view belongs to the new account" || bad "definer"
[[ "$($R itn_scratch_dst -e 'SELECT id, HEX(body) FROM tickets ORDER BY id')" == "$rows" ]] && ok "row data byte for byte" || bad "data"
out="$(run 'echo "{\"objects\":{\"view\":[\"v_lost\"]}}" > "$EXTRACT_DIR/table-snapshot.json"; restore_all; echo "PROBLEMS=$OBJECT_PROBLEMS"')"
[[ "$out" == *"PROBLEMS=missing view v_lost"* ]] && ok "an object the backup lists and the database lacks is reported" || bad "check: $(echo "$out" | tail -5)"
# only the files a backup holds are unpacked, and never into the folder the restore writes to
a="$W/a"; mkdir -p "$a/uploads/t"; echo x > "$a/uploads/t/a b.txt"; echo 'SELECT 1;' > "$a/backup-db-1.sql"; echo x > "$a/rmm-postgres-1.dump"
arch() { ( cd "$a" && tar -czf "$W/arch.tgz" "$@" ); bash -c 'source "$1/deploy/restore.sh"; rivetit_check_archive "$2"; echo ACCEPTED' _ "$ROOT" "$W/arch.tgz" 2>&1; }
out="$(arch backup-db-1.sql rmm-postgres-1.dump uploads)"; [[ "$out" == *ACCEPTED* ]] && ok "an honest archive is accepted" || bad "honest: $out"
n=0; refuse() { n=$((n + 1)); local o; o="$(arch "$@")"; [[ "$o" != *ACCEPTED* && "$o" == *"restore input checks"* ]] || bad "archive case $n: $o"; }
ln -s /etc/hostname "$a/restore.prepared"; refuse backup-db-1.sql restore.prepared; rm "$a/restore.prepared"
ln -s /etc/hostname "$a/uploads/l"; refuse backup-db-1.sql uploads; rm "$a/uploads/l"
ln "$a/uploads/t/a b.txt" "$a/uploads/second"; out="$(arch backup-db-1.sql uploads)"
rm -rf "$W/un"; mkdir "$W/un"; tar -xzf "$W/arch.tgz" -C "$W/un"; [[ "$out" == *ACCEPTED* && "$(cat "$W/un/uploads/second")" == x ]] && ok "a hard link inside uploads/ restores" || bad "hard link: $out"; rm "$a/uploads/second"
ln "$a/backup-db-1.sql" "$a/backup-manifest.json"; refuse backup-db-1.sql backup-manifest.json; rm "$a/backup-manifest.json"
# a hard link that names a file of the host never brings it in
python3 - "$W/evil.tgz" <<'PY'
import sys, tarfile
with tarfile.open(sys.argv[1], 'w:gz') as t:
    m = tarfile.TarInfo('uploads/h'); m.type = tarfile.LNKTYPE; m.linkname = '/etc/hostname'; t.addfile(m)
PY
rm -rf "$W/un"; mkdir "$W/un"; tar -xzf "$W/evil.tgz" -C "$W/un" 2>/dev/null; [[ $? -ne 0 && ! -e "$W/un/uploads/h" ]] && ok "a hard link to a host file unpacks nothing" || bad "host hard link"
mkfifo "$a/uploads/p"; refuse backup-db-1.sql uploads; rm "$a/uploads/p"
echo x > "$a/restore.prepared"; refuse backup-db-1.sql restore.prepared; rm "$a/restore.prepared"
[[ $fail -eq 0 ]] && ok "links, special files and unknown names are refused before unpacking"
for d in mysql MySQL sys information_schema performance_schema; do
    o="$(bash -c 'source "$1/deploy/restore.sh"; rivetit_refuse_system_database "$2"; echo ACCEPTED' _ "$ROOT" "$d" 2>&1)"; [[ "$o" != *ACCEPTED* ]] || bad "$d accepted"
done
[[ $fail -eq 0 ]] && ok "the server's own databases are never a target"
# the guard files: checked before anything is replaced, written from a copy the web user can read
mkdir -p "$W/app/uploads"
o="$(bash -c 'source "$1/deploy/restore.sh"; as_app_user() { shift; "$@"; }; rivetit_prepare_upload_tool "$2"; mkdir "$3"; rivetit_write_upload_guards "$2" "$3"; echo DONE' _ "$ROOT" "$W/app" "$W/w" 2>&1)"
[[ "$o" == *DONE* && -f "$W/app/uploads/index.php" && -f "$W/app/uploads/.htaccess" ]] && ok "guard files written from the readable copy" || bad "guards: $o"
o="$(bash -c 'source "$1/deploy/restore.sh"; as_app_user() { return 1; }; rivetit_prepare_upload_tool "$2"; echo DONE' _ "$ROOT" "$W/app" 2>&1)"
[[ "$o" != *DONE* && "$o" == *"Nothing was changed"* ]] && ok "stops before any change when they could not be written" || bad "preflight: $o"
exit $fail
