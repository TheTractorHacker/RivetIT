#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# IT-DS-twin-R11 (+ the MSP-DS-19 pattern): backup.sh stages everything in a root-only directory, the table snapshot is produced through
# a file the application's owner can write, a missing snapshot is loud, and symlinks planted in the (web-writable) backup directory at
# predictable names are never followed. Runs do_backup with stub mysqldump/php-as-app; temp dirs only, no DB, never as root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'chmod -R u+rwX "$T" 2>/dev/null; rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$T/bin" "$T/app/uploads" "$T/app/backups" "$T/stub/lib"
echo hi > "$T/app/uploads/a.txt"; echo "<?php" > "$T/app/config.php"
printf '#!/bin/bash\necho "-- stub dump"\necho "INSERT INTO t VALUES (1);"\n' > "$T/bin/mysqldump"; chmod +x "$T/bin/mysqldump"
printf '#!/bin/bash\nexit 0\n' > "$T/bin/chown"; chmod +x "$T/bin/chown"   # not root: the script's chown root:root has nothing to do
echo "pass" > "$T/pp"; chmod 600 "$T/pp"
mkdir -p "$T/stub/lib"; echo "<?php" > "$T/stub/lib/pg_dump_env.php"; cp "$ROOT/deploy/lib/backup_ae.php" "$ROOT/deploy/lib/sql_restore.php" "$T/stub/lib/"
cat > "$T/stub/lib/table_snapshot.php" <<'P'
<?php file_put_contents($argv[2], '{"tables":{"a":1}}');
P
mkdir -p "$T/stage"; chmod 711 "$T/stage"; chmod 755 "$T"
victim="$T/victim"; echo "ORIGINAL" > "$victim"; chmod 644 "$victim"
run(){ # $1 = snapshot stub dir
  PATH="$T/bin:$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_STAGE_ROOT="$T/stage" bash -c '
    source "'"$ROOT"'/deploy/backup.sh"
    SCRIPT_DIR="'"$1"'"; APP_DIR="'"$T"'/app"; DEST="'"$T"'/app/backups"; PASSPHRASE_FILE="'"$T"'/pp"; RETENTION_DAYS=14
    DB_NAME=db; DB_HOST=h; DB_USER=u; DB_PASS=p; INSTALLATION_ID=iid; SETTINGS_ENC_KEY="$(head -c16 /dev/urandom | xxd -p)"
    LOG_FILE=/dev/null; OFFSITE_ENABLED=0
    ts="$(date -u +%Y%m%dT%H%M%SZ)"
    # plant symlinks at every predictable name for the next 8 seconds, as the web user could
    for i in 0 1 2 3 4 5 6 7 8; do
      t="$(date -u -d "+$i sec" +%Y%m%dT%H%M%SZ)"
      for suf in .sql .tar.gz .tar.gz.enc .settings-key .tar.gz.enc.sha256; do ln -sf "'"$victim"'" "'"$T"'/app/backups/backup-db-$t$suf"; done
    done
    ln -sf "'"$victim"'" "'"$T"'/app/backups/backup-manifest.json"; ln -sf "'"$victim"'" "'"$T"'/app/backups/table-snapshot.json"
    do_backup
    backup_post_steps && echo "POST_RC=0" || echo "POST_RC=$?"
    echo "RESULT=${BACKUP_RESULT_FILE} SNAPMISS=${BACKUP_SNAPSHOT_MISSING}"
  ' 2>&1
}
out="$(run "$T/stub")"
[[ "$(cat "$victim")" == ORIGINAL && "$(stat -c %a "$victim")" == 644 ]] && ok "planted symlinks were not followed (victim content and mode intact)" || bad "victim modified: $(cat "$victim") $(stat -c %a "$victim")"
res="$(sed -n 's/^RESULT=\(.*\) SNAPMISS=.*/\1/p' <<<"$out")"
[[ -n "$res" && -f "$res" && ! -L "$res" && "$(stat -c %a "$res")" == 600 ]] && ok "archive published as a regular 0600 file over the planted link" || bad "archive: $res / $out"
key="${res%.tar.gz.enc}.settings-key"
[[ -f "$key" && ! -L "$key" ]] && ok "settings-key sidecar is a regular file" || bad "settings-key sidecar"
[[ -f "$res.sha256" && ! -L "$res.sha256" ]] && ok "checksum sidecar is a regular file" || bad "sha256 sidecar"
ls -A "$T/app/backups" "$T/stage" | grep -q '^\.\(stage\|snap\)\.' && bad "staging directory left behind" || ok "staging directory removed after the run"
grep -q 'SNAPMISS=0' <<<"$out" && ok "snapshot produced when the app side can write it" || bad "snapshot flagged missing: $out"
# the snapshot really is in the archive
tmpd="$T/x"; mkdir "$tmpd"; php "$ROOT/deploy/lib/backup_ae.php" decrypt "$T/pp" "$res" "$T/x.tgz" 2>/dev/null && tar -xzf "$T/x.tgz" -C "$tmpd" 2>/dev/null
[[ -s "$tmpd/table-snapshot.json" ]] && ok "table-snapshot.json is inside the archive" || bad "no table-snapshot.json in the archive ($(ls "$tmpd"))"
# missing snapshot: loud
rm -f "$T"/app/backups/backup-db-*
mkdir -p "$T/stub2/lib"; echo "<?php" > "$T/stub2/lib/pg_dump_env.php"; printf '<?php\nfwrite(STDERR, "boom\\n");\n' > "$T/stub2/lib/table_snapshot.php"; cp "$ROOT/deploy/lib/backup_ae.php" "$ROOT/deploy/lib/sql_restore.php" "$T/stub2/lib/"
out="$(run "$T/stub2")"
grep -q 'TABLE SNAPSHOT MISSING' <<<"$out" && ok "missing snapshot warns loudly" || bad "no warning: $out"
grep -q 'POST_RC=4' <<<"$out" && ok "missing snapshot makes the run exit non-zero (4)" || bad "post rc: $(grep POST_RC <<<"$out")"
exit $fail
