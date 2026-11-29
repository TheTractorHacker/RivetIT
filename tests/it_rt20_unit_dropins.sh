#!/usr/bin/env bash
# IT-RT20 lane B: unit templates never take over the shared /var/lib/rivetit; `install-trusted-tooling.sh --units-only` (run by update.sh) is idempotent,
# repairs IT-RT18/19-rendered units, renders the off-site drop-in with "-" from the backup.sh parser (local dir, rclone config), and installer chmods use runuser + cd /.
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh" 2>/dev/null
set -uo pipefail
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
grep -qx 'ReadWritePaths=-/etc/itflow/rclone.conf' "$d/10-offsite.conf" 2>/dev/null && ok "rclone config file writable, with '-', quotes/spaces parsed like backup.sh" || bad "offsite drop-in: $(cat "$d/10-offsite.conf" 2>&1) :: $out"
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
grep -c 'cd / && runuser' <<<"$sec" | grep -qv '^0$' && ok "runuser calls start from /" || bad "no cd /"
# restore_drill shred: no false warning without a key dir
grep -q 'WORK_KEY_ARG' "$ROOT/deploy/restore_drill.sh" && ok "drill shred path list conditional" || bad "drill shred unchanged"
exit $fail
