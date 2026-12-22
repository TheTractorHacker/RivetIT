#!/usr/bin/env bash
# IT-RT19: the nightly backup unit's ProtectSystem=strict sandbox must leave every path backup.sh writes to writable. IT-RT18 shipped the sandbox
# without the root staging directory (/usr/local/lib/rivetit/stage), so every timer-run backup died at mktemp. This runs the real do_backup under
# the unit's sandbox mounts, with ReadWritePaths taken from the REAL unit templates (paths remapped into a scratch tree, because an unprivileged
# user cannot write /usr/local or /var/lib): BEFORE = the IT-RT18 path list (must fail at the stage dir), AFTER = the template's list (must publish
# archive + checksum + run retention). Skips (77) when no bwrap sandbox can be built. Never root, never sudo, never the live key file.
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh" 2>/dev/null
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
# NOT /tmp (private in the unit) and NOT /dev/shm (ProtectSystem=strict leaves /dev writable): a directory under the user runtime dir
base="${XDG_RUNTIME_DIR:-}"; [[ -d "$base" && -w "$base" ]] || { echo "skip: no XDG_RUNTIME_DIR"; exit 77; }
T="$(mktemp -d -p "$base" rt19.XXXXXX)" || exit 77
trap 'chmod -R u+rwX "$T" 2>/dev/null; rm -rf "$T"' EXIT
# systemd-run --user does NOT apply ProtectSystem/ReadWritePaths here (no mount namespace rights), so the sandbox is rebuilt with bwrap: whole tree
# read-only (/dev /proc fresh), each EXISTING ReadWritePaths entry bound writable ("-" entries skipped when missing), private /tmp.
command -v bwrap >/dev/null || { echo "skip: no bwrap"; exit 77; }
mkdir -p "$T/rw" "$T/ro"
bw_run(){ # $1 = ReadWritePaths (space separated, "-" prefix = optional), rest = command
  local rwp="$1"; shift; local -a a=(--ro-bind / / --dev /dev --proc /proc --tmpfs /tmp) p
  for p in $rwp; do [[ "$p" == -* ]] && p="${p#-}"; [[ -e "$p" ]] && a+=(--bind "$p" "$p"); done
  bwrap "${a[@]}" "$@" 2>&1
}
probe="$(bw_run "$T/rw" bash -c "touch '$T/ro/x' 2>/dev/null && echo LEAK; touch '$T/rw/p' && echo WROTE")"
[[ "$probe" == *WROTE* && "$probe" != *LEAK* ]] || { echo "skip: bwrap sandbox unavailable here ($probe)"; exit 77; }

svc="$ROOT/deploy/templates/itflow-backup.service"
tmpl_rwp="$(sed -n 's/^ReadWritePaths=//p' "$svc")"
drill_rwp="$(sed -n 's/^ReadWritePaths=//p' "$ROOT/deploy/templates/itflow-restore-drill.service")"
grep -q '^StateDirectory=rivetit/stage$' "$svc" && ! grep -q '^StateDirectory=rivetit$' "$svc" && grep -q '^StateDirectoryMode=0711' "$svc" && ok "backup unit owns only /var/lib/rivetit/stage (IT-RT20)" || bad "backup unit StateDirectory must be rivetit/stage 0711"
grep -q '^StateDirectory=rivetit/stage$' "$ROOT/deploy/templates/itflow-restore-drill.service" && ! grep -q '^StateDirectory=rivetit$' "$ROOT/deploy/templates/itflow-restore-drill.service" && ok "drill unit owns only the stage dir" || bad "drill unit StateDirectory must be rivetit/stage"
[[ " $tmpl_rwp " == *" -/usr/local/lib/rivetit/stage "* || " $tmpl_rwp " == *" /usr/local/lib/rivetit/stage "* ]] && ok "backup unit lists the root staging directory" || bad "stage dir missing from ReadWritePaths: $tmpl_rwp"
for p in ${tmpl_rwp}; do [[ "$p" == *'${APP_DIR}'* && "$p" != -* ]] && bad "optional app path without '-': $p"; done

mkdir -p "$T/bin" "$T/app/uploads" "$T/app/backups" "$T/stub/lib" "$T/tool/stage" "$T/var/log" "$T/var/lib/rivetit"
chmod 755 "$T" "$T/tool"; chmod 711 "$T/tool/stage"
echo hi > "$T/app/uploads/a.txt"; echo "<?php" > "$T/app/config.php"
printf '#!/bin/bash\necho "-- stub dump"\necho "INSERT INTO t VALUES (1);"\n' > "$T/bin/mysqldump"; chmod +x "$T/bin/mysqldump"
printf '#!/bin/bash\nexit 0\n' > "$T/bin/chown"; chmod +x "$T/bin/chown"
echo pass > "$T/pp"; chmod 600 "$T/pp"
echo "<?php" > "$T/stub/lib/pg_dump_env.php"; cp "$ROOT/deploy/lib/backup_ae.php" "$ROOT/deploy/lib/sql_restore.php" "$T/stub/lib/"
cp -r "$ROOT/deploy" "$T/deploy"   # the sandbox has its own /dev: the worktree may live in /dev/shm
printf '<?php file_put_contents($argv[2], "{\\"tables\\":{\\"a\\":1}}");\n' > "$T/stub/lib/table_snapshot.php"
touch -d '40 days ago' "$T/app/backups/backup-db-20200101T000000Z.tar.gz.enc"   # retention must be able to delete this
cat > "$T/inner.sh" <<IN
#!/bin/bash
export PATH="$T/bin:\$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_STAGE_ROOT="$T/tool/stage"
source "$T/deploy/backup.sh"
SCRIPT_DIR="$T/stub"; APP_DIR="$T/app"; DEST="$T/app/backups"; PASSPHRASE_FILE="$T/pp"; RETENTION_DAYS=14
DB_NAME=db; DB_HOST=h; DB_USER=u; DB_PASS=p; INSTALLATION_ID=iid; SETTINGS_ENC_KEY="\$(head -c16 /dev/urandom | xxd -p)"
LOG_FILE=$T/var/log/itflow-backup.log; OFFSITE_ENABLED=0
set -e
do_backup
backup_post_steps
echo "RESULT=\${BACKUP_RESULT_FILE}"
IN
chmod +x "$T/inner.sh"
map(){ local o=() p; for p in $1; do p="${p//\$\{APP_DIR\}/$T/app}"; p="${p/\/usr\/local\/lib\/rivetit\/stage/$T/tool/stage}"; p="${p/\/var\/lib\/rivetit/$T/var/lib/rivetit}"; p="${p/\/var\/log/$T/var/log}"; o+=("$p"); done; echo "${o[*]}"; }
sandbox(){ bw_run "$1" bash "$T/inner.sh"; }   # $1 = ReadWritePaths
# BEFORE: the IT-RT18 list (no staging directory): must die at the stage dir
old='${APP_DIR}/backups /var/log /var/lib/rivetit -/root/.config/rclone -/root/.cache'
out="$(sandbox "$(map "$old")")"
if grep -q '^RESULT=' <<<"$out"; then bad "IT-RT18 path list unexpectedly worked (the control no longer shows the bug): $out"
else grep -qE "mktemp: .*(Read-only file system|Permission denied).*stage" <<<"$out" && ok "BEFORE (IT-RT18 list): the run dies at the staging directory" || bad "BEFORE failed for another reason: $out"; fi
# AFTER: the template's list
out="$(sandbox "$(map "$tmpl_rwp")")"
res="$(sed -n 's/^RESULT=//p' <<<"$out" | tail -1)"
[[ -n "$res" && -f "$res" ]] && ok "AFTER (template list): archive written under the sandbox" || bad "AFTER: no archive: $out"
[[ -f "$res.sha256" ]] && ok "AFTER: checksum written" || bad "AFTER: no checksum ($(ls "$T/app/backups"))"
[[ ! -e "$T/app/backups/backup-db-20200101T000000Z.tar.gz.enc" ]] && ok "AFTER: retention removed the expired archive" || bad "AFTER: retention did not run"
ls -A "$T/tool/stage" | grep -q . && bad "AFTER: staging directory left behind" || ok "AFTER: staging directory cleaned"
[[ -n "$drill_rwp" && " $drill_rwp " == *" /var/log "* ]] && ok "drill unit keeps /var/log writable" || bad "drill unit lost /var/log"
exit $fail
