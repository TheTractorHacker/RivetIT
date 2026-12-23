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
          source "$COMMON"; as_app_user() { shift; "$@"; }; "$@" ) 2>&1; }   # this runner stands in for the web account too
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
[[ -f "$T/victim/important" && ! -e "$T/victim/a.txt" ]] && grep -q "symlink or non-directory\|is a symbolic link\|uploads is a link" <<<"$o" && ok "symlinked uploads refused; victim intact and unwritten" || bad "symlink followed or no refusal: $o"
# 3. uploads replaced during the restore: tests/deploy_uploads_swap.sh
# 3b. a symlink planted AFTER the rsync step (shim rsync plants it once the real one finished): root must not chown/chmod through it
mk; mkdir "$T/app/uploads"; echo secret > "$T/victim/target"; chmod 600 "$T/victim/target"; before="$(stat -c '%a %U %G' "$T/victim/target")"; sum="$(sha256sum < "$T/victim/target")"
plant_run() { ( export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_WEB_USER_FILE="$T/web-user"
    source "$COMMON"; as_app_user() { shift; "$@"; }
    rsync() { command rsync "$@"; local r=$?; ln -s "$T/victim/target" "$T/app/uploads/a.txt.planted"; ln -sf "$T/victim/target" "$T/app/uploads/a.txt"; return $r; }
    rivetit_sync_uploads "$T/src" "$T/app" ) 2>&1; }
o="$(plant_run)"; rc=$?
[[ "$(stat -c '%a %U %G' "$T/victim/target")" == "$before" && "$(sha256sum < "$T/victim/target")" == "$sum" ]] && ok "link planted after rsync: target owner/mode/content unchanged" || bad "target modified through a planted link: $o"
[[ $rc -ne 0 ]] && grep -q "symlink exists" <<<"$o" && ok "...and the restore refuses loudly" || bad "no refusal for a planted link (rc=$rc): $o"
# 3c. a copy that fails in the middle (the old content is already gone): guard files in place, and the message says what is left and what to do
mk; mkdir -p "$T/app/uploads/clients"; echo old > "$T/app/uploads/clients/old.txt"
o="$( ( export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_WEB_USER_FILE="$T/web-user"
    source "$COMMON"; as_app_user() { shift; "$@"; }
    rsync() { echo half > "$T/app/uploads/a.txt"; return 23; }
    rivetit_sync_uploads "$T/src" "$T/app" ) 2>&1 )"; rc=$?
[[ $rc -ne 0 && -f "$T/app/uploads/index.php" && -f "$T/app/uploads/.htaccess" ]] && grep -q "only part of the backup's files.*run this restore again" <<<"$o" \
    && ok "a failed copy leaves the guard files and says what is left and how to finish" || bad "failed copy (rc=$rc): $o"
# 3d. an immutable file is found before anything changes (lsattr stood in for: setting the mark needs root)
mk; mkdir -p "$T/app/uploads/clients/1"; echo old > "$T/app/uploads/clients/1/fixed.pdf"
o="$( ( export RIVETIT_TRUST_TEST_NONROOT=1; source "$COMMON"; as_app_user() { shift; "$@"; }
    lsattr() { printf '%s\n' "$T/app/uploads/clients:" "--------------e------- $T/app/uploads/clients/.." "----i---------e------- $T/app/uploads/clients/1/fixed.pdf"; }
    rivetit_prepare_upload_tool "$T/app"; echo WENT-ON ) 2>&1 )"
[[ "$o" == *"Nothing was changed"*"clients/1/fixed.pdf is marked immutable"* && "$o" != *WENT-ON* && -f "$T/app/uploads/clients/1/fixed.pdf" ]] \
    && ok "an immutable file stops the restore before anything changes" || bad "immutable: $o"
for f in restore.sh restore_admin_zip.sh; do
    k="$(grep -n '^    apply_settings_enc_key ' "$ROOT/deploy/$f" | head -1 | cut -d: -f1)"; u="$(grep -n '^    restore_uploads$' "$ROOT/deploy/$f" | head -1 | cut -d: -f1)"
    [[ -n "$k" && -n "$u" && $k -lt $u ]] && ok "$f applies the settings key before the uploads" || bad "$f order: key $k uploads $u"
done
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
