#!/usr/bin/env bash
# IT-RT20 lane B: unit templates never take over the shared /var/lib/rivetit; `install-trusted-tooling.sh --units-only` (run by update.sh) is idempotent,
# repairs IT-RT18/19-rendered units, renders the off-site drop-in with "-" from the backup.sh parser (local dir, rclone config), and installer chmods use runuser + cd /.
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh" 2>/dev/null
set -uo pipefail
umask 022   # the off-site parser refuses a group-writable conf, so the result must not depend on the caller's umask
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
for u in backup restore-drill; do t="$ROOT/deploy/templates/itflow-$u.service"
  grep -q '^StateDirectory=rivetit$' "$t" && bad "$u template takes over /var/lib/rivetit" || ok "$u template does not own /var/lib/rivetit"
  grep -q '^StateDirectory=rivetit/stage$' "$t" && grep -q '^StateDirectoryMode=0711' "$t" && ok "$u: rivetit/stage 0711" || bad "$u: stage dir mode"; done
grep -q 'var/lib/rivetit/keys.json' "$ROOT/includes/setup_keyfile_guard.php" && bad "keyfile guard still suggests /var/lib/rivetit/keys.json" || ok "keyfile example path fixed"
mkdir -p "$T/units" "$T/dest/deploy"
# an IT-RT19-rendered backup unit (bare StateDirectory=rivetit) and a drill unit, plus an offsite.conf with two lines, comment, spaces
sed "s|\${APP_DIR}|/var/www/x|g" "$ROOT/deploy/templates/itflow-backup.service" | sed 's#^StateDirectory=rivetit/stage#StateDirectory=rivetit#;s#^StateDirectoryMode=0711#StateDirectoryMode=0700#' > "$T/units/rivetit-backup-x.service"
sed "s|\${APP_DIR}|/var/www/x|g" "$ROOT/deploy/templates/itflow-restore-drill.service" > "$T/units/rivetit-restore-drill-x.service"
printf 'OFFSITE_METHOD = rclone # c\nOFFSITE_RCLONE_REMOTE=b2:bkt\nOFFSITE_RCLONE_CONFIG = "/etc/itflow/rclone.conf"\n' > "$T/offsite.conf"; chmod 600 "$T/offsite.conf"
run(){ RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_UNIT_DIR="$T/units" OFFSITE_CONF="$T/offsite.conf" bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest" --units-only 2>&1; }
out="$(run)"
d="$T/units/rivetit-backup-x.service.d"
grep -qx 'StateDirectory=' "$d/10-rt19-stage.conf" && grep -qx 'StateDirectory=rivetit/stage' "$d/10-rt19-stage.conf" && grep -qx 'StateDirectoryMode=0711' "$d/10-rt19-stage.conf" && ok "backup drop-in resets StateDirectory to rivetit/stage 0711" || bad "backup drop-in wrong: $(cat "$d/10-rt19-stage.conf" 2>&1)"
grep -q 'StateDirectory=rivetit/stage' "$T/units/rivetit-restore-drill-x.service.d/10-rt19-stage.conf" 2>/dev/null && ok "drill unit gets a drop-in too" || bad "drill drop-in missing"
grep -qx 'ReadWritePaths=-/etc/itflow' "$d/10-offsite.conf" 2>/dev/null && ok "rclone config DIRECTORY writable (token refresh renames a temp file), with '-', quotes/spaces parsed like backup.sh" || bad "offsite drop-in: $(cat "$d/10-offsite.conf" 2>&1) :: $out"
before="$(find "$T/units" -type f -exec stat -c '%n %Y' {} + | sort)"; sleep 1.1; run >/dev/null
[[ "$before" == "$(find "$T/units" -type f -exec stat -c '%n %Y' {} + | sort)" ]] && ok "second run changes nothing (idempotent)" || bad "not idempotent"
printf 'OFFSITE_METHOD=local\nOFFSITE_LOCAL_DIR=/mnt/nas/rivetit/x\n' > "$T/offsite.conf"; run >/dev/null
grep -qx 'ReadWritePaths=-/mnt/nas/rivetit/x' "$d/10-offsite.conf" && ok "local dir gets the '-' prefix" || bad "local: $(cat "$d/10-offsite.conf")"
rm "$T/offsite.conf"; run >/dev/null; [[ ! -e "$d/10-offsite.conf" ]] && ok "no offsite.conf removes the drop-in" || bad "stale offsite drop-in"
grep -q 'units-only' "$ROOT/deploy/update.sh" && ok "update.sh runs the repair every update" || bad "update.sh does not run --units-only"
# installer: root never chmods by name; runuser from /
grep -nE '^\s*(find|chmod) ' "$ROOT/deploy/install.sh" | sed -n '/set_file_permissions/q;p' >/dev/null
sec="$(sed -n '/^set_file_permissions()/,/^}/p' "$ROOT/deploy/install.sh")"
grep -E '^\s*(find|chmod) ' <<<"$sec" | grep -q . && bad "set_file_permissions still runs find/chmod as root" || ok "set_file_permissions: every chmod/find via runuser"
# by behaviour: run the two functions with a stand-in runuser that notes its working folder and whether it holds a handle on a tool lock
mkdir -p "$T/app/uploads/kb" "$T/app/backups" "$T/app/scripts" "$T/app/deploy" "$T/app/cron" "$T/app/vendor/rivet/rivet-core/scripts"
: >"$T/app/scripts/setup_cli.php"; : >"$T/app/scripts/update_cli.php"; : >"$T/app/config.php"; : >"$T/tools.lock"; : >"$T/seen"
( eval "$(sed -n '/^rivetit_unlocked() {/,/^}/p; /^rivetit_close_locks() {/,/^}/p' "$ROOT/deploy/lib/common.sh")"
  eval "$(sed -n '/^set_file_permissions() {/,/^}/p; /^install_fix_config_perms() {/,/^}/p' "$ROOT/deploy/install.sh")"
  info() { :; }; success() { :; }; warn() { :; }; die() { echo "die $*" >>"$T/seen"; exit 1; }; chown() { :; }; install() { :; }
  runuser() { local n=0 f; for f in /proc/"$BASHPID"/fd/*; do [[ "$(readlink -- "$f")" != */tools.lock ]] || n=1; done; echo "$PWD $n" >>"$T/seen"; }
  APP_DIR="$T/app"; UPLOAD_SUBDIRS=(kb); exec {L}<"$T/tools.lock"; cd "$T/app"; set_file_permissions; install_fix_config_perms ) >/dev/null 2>&1
n="$(wc -l <"$T/seen")"
[[ "$n" -eq 11 ]] && ok "all eleven commands as the web user were seen" || bad "saw $n: $(cat "$T/seen")"
[[ -z "$(grep -vx '/ 0' "$T/seen")" ]] && ok "each starts from / and holds no tool lock" || bad "cwd/lock: $(cat "$T/seen")"
# restore_drill shred: no false warning without a key dir
grep -q 'WORK_KEY_ARG' "$ROOT/deploy/restore_drill.sh" && ok "drill shred path list conditional" || bad "drill shred unchanged"

# IT-RT21 regression: a false trailing [[ ]] && printf made --units-only abort rc=1 before daemon-reload (bare rclone = the shipped example, relative local dir)
rc_of(){ RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_UNIT_DIR="$T/units" OFFSITE_CONF="$T/offsite.conf" bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest" --units-only >/dev/null 2>&1; echo $?; }
rm -rf "$T/units"/*.d
printf 'OFFSITE_METHOD=rclone\nOFFSITE_RCLONE_REMOTE=b2:bkt\n' > "$T/offsite.conf"
[[ "$(rc_of)" == "0" ]] && ok "bare rclone (no OFFSITE_RCLONE_CONFIG) exits 0" || bad "bare rclone: --units-only failed"
[[ -f "$T/units/rivetit-restore-drill-x.service.d/10-rt19-stage.conf" ]] && ok "the drill unit is still repaired after a bare rclone backup unit" || bad "drill unit skipped after the offsite error"
[[ ! -e "$d/10-offsite.conf" ]] && ok "bare rclone writes no off-site drop-in" || bad "unexpected drop-in for bare rclone"
printf 'OFFSITE_METHOD=local\nOFFSITE_LOCAL_DIR=relative/dir\n' > "$T/offsite.conf"
[[ "$(rc_of)" == "0" ]] && ok "relative local dir exits 0" || bad "relative local dir: --units-only failed"
printf 'OFFSITE_METHOD=local\nOFFSITE_LOCAL_DIR=/mnt/with space/x\n' > "$T/offsite.conf"
out2="$(RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_UNIT_DIR="$T/units" OFFSITE_CONF="$T/offsite.conf" bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest" --units-only 2>&1)"; rc2=$?
[[ "$rc2" == "0" && "$out2" == *"contains a space or %"* && ! -e "$d/10-offsite.conf" ]] && ok "a path with a space exits 0 and says so" || bad "space path: rc=$rc2 $out2"
grep -q 'refresh_trusted_copy' "$ROOT/deploy/update.sh" && sed -n '/^refresh_trusted_copy()/,/^}/p' "$ROOT/deploy/update.sh" | grep -q -- '--units-only' && ok "update.sh repairs the units with the NEW installer in the same run" || bad "update.sh does not repair in the same run"

# IT-RT21 (round 21 review): a config path that would open the whole filesystem or /etc is refused with a warning, rc 0, no drop-in
for cfg in /rc.conf /etc/rclone.conf /usr/local/x.conf '/opt/../etc/rc.conf' "/srv/it's/rc.conf"; do
  rm -rf "$T/units"/*.d; printf 'OFFSITE_METHOD=rclone\nOFFSITE_RCLONE_REMOTE=b2:bkt\nOFFSITE_RCLONE_CONFIG=%s\n' "$cfg" > "$T/offsite.conf"; chmod 600 "$T/offsite.conf"
  o="$(RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_UNIT_DIR="$T/units" OFFSITE_CONF="$T/offsite.conf" bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest" --units-only 2>&1)"; r=$?
  if [[ "$r" == "0" && ! -e "$d/10-offsite.conf" && ( "$o" == *"too broad"* || "$o" == *"not accepted"* ) ]]; then ok "config path '$cfg' gets no drop-in"; else bad "config path '$cfg': rc=$r drop-in=$(cat "$d/10-offsite.conf" 2>/dev/null) :: $o"; fi
done
rm -rf "$T/units"/*.d; printf 'OFFSITE_METHOD=rclone\nOFFSITE_RCLONE_REMOTE=b2:bkt\nOFFSITE_RCLONE_CONFIG=/etc/itflow/rclone.conf\n' > "$T/offsite.conf"; chmod 600 "$T/offsite.conf"; run >/dev/null
grep -qx 'ReadWritePaths=-/etc/itflow' "$d/10-offsite.conf" 2>/dev/null && ok "/etc/itflow/rclone.conf still allowed (directory /etc/itflow)" || bad "legit rclone dir lost"
# rt-it-1: other spellings of the whole filesystem or a system folder are refused too; a real NAS folder with a trailing slash still works
for dir in '//' '/./' '/var/' '/etc/.' '/etc/systemd' '/home/'; do
  rm -rf "$T/units"/*.d; printf 'OFFSITE_METHOD=local\nOFFSITE_LOCAL_DIR=%s\n' "$dir" > "$T/offsite.conf"; chmod 600 "$T/offsite.conf"
  o="$(RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_UNIT_DIR="$T/units" OFFSITE_CONF="$T/offsite.conf" bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest" --units-only 2>&1)"; r=$?
  if [[ "$r" == "0" && ! -e "$d/10-offsite.conf" && ( "$o" == *"too broad"* || "$o" == *"not accepted"* ) ]]; then ok "local dir '$dir' gets no drop-in"; else bad "local dir '$dir': rc=$r drop-in=$(cat "$d/10-offsite.conf" 2>/dev/null) :: $o"; fi
done
rm -rf "$T/units"/*.d; printf 'OFFSITE_METHOD=local\nOFFSITE_LOCAL_DIR=/mnt/nas/rivetit/\n' > "$T/offsite.conf"; chmod 600 "$T/offsite.conf"; run >/dev/null
grep -qx 'ReadWritePaths=-/mnt/nas/rivetit/' "$d/10-offsite.conf" 2>/dev/null && ok "a NAS folder with a trailing slash is still allowed" || bad "trailing slash NAS folder lost"
exit $fail
