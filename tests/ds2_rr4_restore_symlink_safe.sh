#!/usr/bin/env bash
# IT-DS-twin-RR4: root restore never follows web-user symlinks in APP_DIR. REAL common.sh functions (rivetit_sync_uploads,
# apply_settings_enc_key) and REAL rsync/chown/find in temp dirs with real symlinks; only the root identity is simulated through the
# RIVETIT_TEST_AS_ROOT hook (chown runs against the caller's own account). COMMON=<path> runs another common.sh (fails on the pre-fix copy).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; COMMON="${COMMON:-$ROOT/deploy/lib/common.sh}"
umask 022
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 755 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
ME="$(id -un)"; mkdir -p "$T/sd/sudoers.d"; : > "$T/sd/sudoers"; export RIVETIT_SUDOERS_FILE="$T/sd/sudoers" RIVETIT_SUDOERS_DIR="$T/sd/sudoers.d" RIVETIT_USER_GROUPS="$ME"   # this runner is itself sudo-capable
printf '%s\n' "$ME" > "$T/web-user"
run() { ( export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_WEB_USER_FILE="$T/web-user"
          source "$COMMON"; "$@" ) 2>&1; }
mk() { rm -rf "$T/app" "$T/victim" "$T/src"; mkdir -p "$T/app" "$T/victim" "$T/src/sub"; echo important > "$T/victim/important"; echo new > "$T/src/a.txt"; echo n2 > "$T/src/sub/b.txt"
       printf "<?php\n\$config_settings_enc_key = 'aa';\n" > "$T/app/config.php"; }
HEX="$(printf 'ab%.0s' {1..16})"
# 1. normal restore into a real uploads dir (with a stale file that --delete must remove)
mk; mkdir "$T/app/uploads"; echo stale > "$T/app/uploads/stale.txt"
o="$(run rivetit_sync_uploads "$T/src" "$T/app")"
[[ -f "$T/app/uploads/a.txt" && -f "$T/app/uploads/sub/b.txt" && ! -e "$T/app/uploads/stale.txt" ]] && ok "real uploads dir: restored, stale file removed" || bad "normal restore broken: $o"
[[ "$(stat -c %a "$T/app/uploads/a.txt")" =~ ^6 ]] && ok "permissions applied" || bad "permissions: $(stat -c %a "$T/app/uploads/a.txt")"
# 1b. control: the pre-fix command (rsync -a --delete src/ APP/uploads/) really does write and delete through a planted symlink
mk; ln -s "$T/victim" "$T/app/uploads"; rsync -a --delete "$T/src/" "$T/app/uploads/"
[[ ! -e "$T/victim/important" && -f "$T/victim/a.txt" ]] && ok "control: plain rsync --delete follows the symlink (victim wiped)" || bad "control did not reproduce"
# 2. uploads is a symlink to a victim directory: refused, victim untouched
mk; ln -s "$T/victim" "$T/app/uploads"
o="$(run rivetit_sync_uploads "$T/src" "$T/app")"
[[ -f "$T/victim/important" && ! -e "$T/victim/a.txt" ]] && grep -q "symlink or non-directory\|is a symbolic link\|link that cannot be used" <<<"$o" && ok "symlinked uploads refused; victim intact and unwritten" || bad "symlink followed or no refusal: $o"
# 2b. a link the administrator made (this account stands in for root) to a folder of the web user: both the check and the restore accept it
mk; mkdir "$T/data"; echo stale > "$T/data/stale.txt"; ln -s "$T/data" "$T/app/uploads"
o="$(RIVETIT_TRUST_LINK_UID="$(id -u)" run rivetit_sync_uploads "$T/src" "$T/app")"
[[ -L "$T/app/uploads" && -f "$T/data/a.txt" && ! -e "$T/data/stale.txt" ]] && ok "a usable linked uploads folder is restored into" || bad "usable link: $o"
# 2c. the same link to a folder that holds the app is refused
mk; ln -s "$T" "$T/app/uploads"; o="$(RIVETIT_TRUST_LINK_UID="$(id -u)" run rivetit_sync_uploads "$T/src" "$T/app")"
[[ -f "$T/victim/important" && ! -e "$T/a.txt" ]] && grep -q "link that cannot be used" <<<"$o" && ok "a link to a folder holding the app is refused" || bad "app folder: $o"
rm -rf "$T/data"
# 3. uploads swapped for a symlink AFTER the check (race): the restore still goes to the directory that was checked and opened
mk; mkdir "$T/app/uploads"
swap_run() { ( export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_WEB_USER_FILE="$T/web-user"
    source "$COMMON"
    # rsync shim: right before it runs, the web user replaces uploads/ with a symlink to the victim
    rsync() { mv "$T/app/uploads" "$T/app/uploads.real"; ln -s "$T/victim" "$T/app/uploads"; command rsync "$@"; }
    rivetit_sync_uploads "$T/src" "$T/app" ) 2>&1; }
o="$(swap_run)"
[[ -f "$T/victim/important" && ! -e "$T/victim/a.txt" ]] && ok "uploads swapped for a symlink during the restore: victim untouched (work went through the opened inode)" || bad "race: victim modified: $o"
# 3b. a symlink planted AFTER the rsync step (shim rsync plants it once the real one finished): root must not chown/chmod through it
mk; mkdir "$T/app/uploads"; echo secret > "$T/victim/target"; chmod 600 "$T/victim/target"; before="$(stat -c '%a %U %G' "$T/victim/target")"; sum="$(sha256sum < "$T/victim/target")"
plant_run() { ( export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_WEB_USER_FILE="$T/web-user"
    source "$COMMON"
    rsync() { command rsync "$@"; local r=$?; ln -s "$T/victim/target" "$T/app/uploads/a.txt.planted"; ln -sf "$T/victim/target" "$T/app/uploads/a.txt"; return $r; }
    rivetit_sync_uploads "$T/src" "$T/app" ) 2>&1; }
o="$(plant_run)"; rc=$?
[[ "$(stat -c '%a %U %G' "$T/victim/target")" == "$before" && "$(sha256sum < "$T/victim/target")" == "$sum" ]] && ok "link planted after rsync: target owner/mode/content unchanged" || bad "target modified through a planted link: $o"
[[ $rc -ne 0 ]] && grep -q "symlink exists" <<<"$o" && ok "...and the restore refuses loudly" || bad "no refusal for a planted link (rc=$rc): $o"
# 4. a symlink INSIDE the backup pointing outside is not copied
mk; mkdir "$T/app/uploads"; ln -s /etc "$T/src/escape"
run rivetit_sync_uploads "$T/src" "$T/app" >/dev/null
[[ ! -e "$T/app/uploads/escape" ]] && ok "an escaping symlink in the backup is dropped (--safe-links)" || bad "escaping link copied"
# 5. a planted symlink inside uploads/ pointing at the victim is not chowned/chmodded through
mk; mkdir "$T/app/uploads"; ln -s "$T/victim/important" "$T/app/uploads/link"; chmod 600 "$T/victim/important"
run rivetit_sync_uploads "$T/src" "$T/app" >/dev/null
[[ "$(stat -c %a "$T/victim/important")" == "600" ]] && ok "symlink inside uploads/ is not chmodded through" || bad "chmod followed an inner link"
# 6. config.php replaced by a symlink: apply_settings_enc_key refuses and leaves the target alone
mk; mv "$T/app/config.php" "$T/victim/cfg"; ln -s "$T/victim/cfg" "$T/app/config.php"; cp "$T/victim/cfg" "$T/cfg.orig"
o="$(run apply_settings_enc_key "$T/app/config.php" "$HEX")"
cmp -s "$T/victim/cfg" "$T/cfg.orig" && grep -q "symlink" <<<"$o" && ok "symlinked config.php refused, target unchanged" || bad "config.php symlink followed/not refused: $o"
# 7. a normal config.php still gets the key
mk; o="$(run apply_settings_enc_key "$T/app/config.php" "$HEX")"; grep -q "$HEX" "$T/app/config.php" && ok "regular config.php still rewritten" || bad "regular config.php not rewritten: $o"
# 8. static: both restore scripts use the helper, tar keeps no foreign owners, no bare rsync/chown into APP_DIR/uploads
for f in restore.sh restore_admin_zip.sh; do grep -q 'rivetit_sync_uploads' "$ROOT/deploy/$f" && ! grep -qE 'rsync -a --delete|chown -R www-data:www-data "\$\{APP_DIR\}/uploads"' "$ROOT/deploy/$f" && ok "$f restores uploads through rivetit_sync_uploads" || bad "$f still has a bare rsync/chown"; done
! awk '/^rivetit_sync_uploads\(\)/,/^}/' "$ROOT/deploy/lib/common.sh" | grep -qE '^\s*(chown|chmod)\b' && ok "no separate chown/chmod walk under uploads (rsync --chown/--chmod only)" || bad "separate chown/chmod walk remains"
grep -q -- '--no-same-owner' <(grep 'tar -xzf "${combined}"' "$ROOT/deploy/restore.sh") && ok "restore.sh extracts with --no-same-owner" || bad "restore.sh tar keeps owners"
exit $fail
