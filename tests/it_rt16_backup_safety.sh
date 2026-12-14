#!/usr/bin/env bash
# IT-RT16 (lane B): (1) restore_admin_zip.sh's safety-backup passphrase sidecar: the archive comes from backup.sh --result-file (root-only dir), never from a scan of the
# web-writable backups/ folder: a decoy archive + a symlink at <decoy>.passphrase must not make the tool write through the symlink; (2) backup.sh retention is best effort:
# a DIRECTORY planted at <old archive>.unrestorable must not end the run before the checksum. BEFORE: RIVETIT_RT16_BEFORE=1 uses the 0b52d29a0 scripts. No database, no root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
W="$(mktemp -d /tmp/rt16b.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP; mkdir -p "$W/tmp"; export TMPDIR="$W/tmp"   # IT-RT17: mktemp files of the tools under test land in $W and go with it
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
command -v php >/dev/null || { echo "SKIP: needs php"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
BEF="${RIVETIT_RT16_BEFORE:-0}"; src(){ if [[ "$BEF" == 1 ]]; then git -C "$ROOT" show "0b52d29a0:$1"; else cat "$ROOT/$1"; fi; }
[[ "$BEF" == 1 ]] && echo "(BEFORE: 0b52d29a0 scripts)"
mkdir -p "$W/tree" "$W/app/uploads" "$W/app/backups" "$W/bin" "$W/stage"
cp -a "$ROOT/deploy" "$W/tree/deploy"
for f in deploy/backup.sh deploy/restore_admin_zip.sh deploy/lib/common.sh; do src "$f" > "$W/tree/$f"; done
# ---- (1) sidecar
cat > "$W/trust.sh" <<'S'
announce(){ :; }; success(){ echo SUCCESS; }; warn(){ echo "WARN: $*" | cut -c1-90; }; info(){ :; }
die(){ echo "DIE: $*" | cut -c1-90; exit 9; }; register_tmpfile(){ :; }; gen_secret(){ echo generated-secret; }
S
printf '#!/bin/bash\nfor a in "$@"; do case "$a" in --result-file=*) RF="${a#*=}";; esac; done\nA="$APP/backups/backup-db-20260101T000000Z.tar.gz.enc"\n: > "$A"\n[ -n "${RF:-}" ] && printf "%%s\\n" "$A" > "$RF"\nexit 0\n' > "$W/backup.sh"; chmod 755 "$W/backup.sh"
printf 'ROOTFILE-ORIGINAL' > "$W/victim"
ln -s "$W/victim" "$W/app/backups/backup-zzzz-99999999T999999Z.tar.gz.enc.passphrase"
: > "$W/app/backups/backup-zzzz-99999999T999999Z.tar.gz.enc"; touch -d '2099-01-01' "$W/app/backups/backup-zzzz-99999999T999999Z.tar.gz.enc"
body="$(awk '/^run_pre_restore_backup\(\) \{/,/^}/' "$W/tree/deploy/restore_admin_zip.sh")"
out="$( ( set +e; export APP="$W/app" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"; SCRIPT_DIR="$W"; APP_DIR="$W/app"; PASSPHRASE_FILE=""; NO_PRE_RESTORE_BACKUP_CONFIRMED=0; STRICT_SAFETY_BACKUP=0
   . "$W/tree/deploy/lib/common.sh" 2>/dev/null; . "$W/trust.sh"; rivetit_path_trusted(){ return 0; }; chown(){ :; }
   eval "$body"; run_pre_restore_backup; echo "ENDED rc=$?" ) 2>&1 )"
[[ "$(cat "$W/victim")" == ROOTFILE-ORIGINAL ]] && ok "decoy + symlink at <decoy>.passphrase: the target file is untouched" || bad "victim overwritten: $(head -c 40 "$W/victim")"
real="$W/app/backups/backup-db-20260101T000000Z.tar.gz.enc.passphrase"
[[ "$out" == *"ENDED rc=0"* && -f "$real" && ! -L "$real" && "$(stat -c %a "$real")" == 600 ]] && ok "the real safety archive got its 600 plain-file passphrase sidecar" || bad "sidecar: $out"
[[ ! -e "$W/app/backups/backup-zzzz-99999999T999999Z.tar.gz.enc.passphrase" || -L "$W/app/backups/backup-zzzz-99999999T999999Z.tar.gz.enc.passphrase" ]] && ok "decoy symlink left alone" || bad "decoy sidecar replaced"
# ---- (2) retention with a planted directory
fakebin(){ printf -- '-- stub dump\nCREATE TABLE `t` (`a` int) ENGINE=InnoDB;\nINSERT INTO `t` VALUES (1);\n'; }
{ echo '#!/bin/sh'; echo "printf -- '-- stub dump\nCREATE TABLE \`t\` (\`a\` int) ENGINE=InnoDB;\nINSERT INTO \`t\` VALUES (1);\n'"; } > "$W/bin/mysqldump"; printf '#!/bin/sh\nexit 0\n' > "$W/bin/mysql"; chmod +x "$W/bin/"*
: > "$W/app/config.php"; printf 'secret-passphrase-for-test\n' > "$W/pp"; chmod 600 "$W/pp"
D="$W/dest"; mkdir -p "$D"; : > "$D/backup-old-1.tar.gz.enc"; touch -d '40 days ago' "$D/backup-old-1.tar.gz.enc"; mkdir "$D/backup-old-1.tar.gz.enc.unrestorable"
rm -f "$W/ckdone"
( export PATH="$W/bin:$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"
  cd "$W/tree/deploy" || exit 99; . ./backup.sh
  require_root(){ :; }; setup_logging(){ :; }; LOG_FILE=/dev/null
  read_app_config(){ DB_HOST=localhost; DB_USER=u; DB_PASS=p; DB_NAME=rt16db; SETTINGS_ENC_KEY=""; INSTALLATION_ID="x"; }
  rivetit_path_trusted(){ return 0; }; chown(){ :; }; backup_make_snapshot(){ return 1; }; backup_postgres_dump(){ return 1; }
  as_app_user(){ shift; "$@"; }; backup_write_checksum(){ : > "$W/ckdone"; }; backup_cleanup_checksums(){ :; }; backup_report_status(){ :; }
  OFFSITE_CONFIG="$W/nonexistent-offsite.conf"
  main --app-dir="$W/app" --passphrase-file="$W/pp" --dest="$D" --no-offsite >"$W/out.log" 2>&1; echo "RC=$?" >> "$W/out.log" )
rc="$(grep -o 'RC=[0-9]*' "$W/out.log" | tail -1 | cut -d= -f2)"
[[ "$rc" == 0 && -f "$W/ckdone" ]] && ok "planted <archive>.unrestorable directory: the run still ends 0 and reaches the checksum" || bad "retention aborted the run: rc=$rc checksum=$([[ -f "$W/ckdone" ]] && echo y || echo n) ($(grep -v '^$' "$W/out.log" | tail -2 | tr '\n' ' ' | cut -c1-200))"
# ---- (3) retention keeps the newest restorable archive PER INSTANCE and the settings-key of a kept archive
CL="$W/cl.sh"; src deploy/backup.sh | awk '/^cleanup_old_backups\(\) \{/,/^}/' > "$CL"
D3="$W/dest3"; mkdir -p "$D3"
mk(){ : > "$D3/$1"; touch -d "$2 days ago" "$D3/$1"; }
mk backup-dbA-20250101T000000Z.tar.gz.enc 40; mk backup-dbA-20250102T000000Z.tar.gz.enc 30; mk backup-dbB-20250101T000000Z.tar.gz.enc 40
mk backup-dbA-20250102T000000Z.settings-key 30; mk backup-dbA-20250101T000000Z.settings-key 40
( set +e; DEST="$D3"; RETENTION_DAYS=14; info(){ :; }; warn(){ :; }; rivetit_stage_root(){ echo "$W/stage"; }; . "$CL"; cleanup_old_backups ) >/dev/null 2>&1
left="$(ls "$D3" | tr '\n' ' ')"
if [[ "$BEF" == 1 ]]; then [[ "$left" != *dbB-2025* ]] && echo "(before: instance B's only archive aged out: $left)"; else
[[ "$left" == *backup-dbA-20250102T000000Z.tar.gz.enc* && "$left" == *backup-dbB-20250101T000000Z.tar.gz.enc* && "$left" != *backup-dbA-20250101T000000Z.tar.gz.enc* && "$left" == *backup-dbA-20250102T000000Z.settings-key* && "$left" != *backup-dbA-20250101T000000Z.settings-key* ]] && ok "newest restorable archive of EACH instance kept, with its settings-key ($left)" || bad "retention scope: $left"; fi
# ---- (4) update.sh --accept-unverified-backup
UPD="$W/upd.sh"; src deploy/update.sh | awk '/^run_pre_update_backup\(\) \{/,/^}/' > "$UPD"
for code in 6 4 3 5 1; do for acc in 0 1; do
  out="$( ( set +e; SCRIPT_DIR="$W"; RIVETIT_TRUSTED_DIR=/nonexistent; APP_DIR=/app; PASSPHRASE_FILE=/pp; ACCEPT_UNVERIFIED_BACKUP=$acc; announce(){ :; }; success(){ echo SUCCESS; }; warn(){ echo WARN; }; die(){ echo "DIE"; exit 9; }
     printf '#!/bin/sh\nexit %s\n' "$code" > "$W/backup.sh"; chmod 755 "$W/backup.sh"; . "$UPD"; run_pre_update_backup; echo "CONT" ) 2>&1 | tr '\n' ' ')"
  case "$code$acc" in
    60|40|30|50|10|51|11) [[ "$out" == DIE* ]] && ok "update.sh: exit $code, flag=$acc stops" || bad "upd $code/$acc: $out";;
    61|41|31) [[ "$out" == *CONT* ]] && ok "update.sh: exit $code with --accept-unverified-backup goes on" || bad "upd $code/$acc: $out";;
  esac
done; done
# ---- (5) a run that dies in validate_args (bad passphrase file mode) is still reported as failed
chmod 644 "$W/pp"; rm -f "$W/reported"
( export PATH="$W/bin:$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"
  cd "$W/tree/deploy" || exit 99; . ./backup.sh
  require_root(){ :; }; setup_logging(){ :; }; LOG_FILE=/dev/null; chown(){ :; }
  backup_report_status(){ echo "ok=$1" > "$W/reported"; }
  main --app-dir="$W/app" --passphrase-file="$W/pp" --dest="$W/dest" --no-offsite >/dev/null 2>&1 ) ; chmod 600 "$W/pp"
if [[ "$BEF" == 1 ]]; then [[ ! -f "$W/reported" ]] && echo "(before: the early failure left no report)"; else
[[ "$(cat "$W/reported" 2>/dev/null)" == "ok=0" ]] && ok "a failure in validate_args is reported to the app as a failed run" || bad "no failure report: $(cat "$W/reported" 2>/dev/null)"; fi
exit "$fail"
