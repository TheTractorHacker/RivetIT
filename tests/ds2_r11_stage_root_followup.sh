#!/usr/bin/env bash
# IT-DS-twin-R11 follow-up: root stages backups in a root-owned, web-unwritable directory (rivetit_stage_root) and publishes the final artifact into the
# web-writable backups/ with rivetit_publish (O_EXCL temp + dd oflag=nofollow + mv -f -T). REAL common.sh / backup_extras.sh functions, real symlinks, temp dirs;
# links are planted DURING the run (shims after mktemp / inside the app's snapshot step) and no write or read may follow them.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; umask 022
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 755 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
ME="$(id -un)"; mkdir -p "$T/sd/sudoers.d" "$T/stage" "$T/backups" "$T/victim"; : > "$T/sd/sudoers"; chmod 711 "$T/stage"; chmod 777 "$T/backups"
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_STAGE_ROOT="$T/stage" RIVETIT_SUDOERS_FILE="$T/sd/sudoers" RIVETIT_SUDOERS_DIR="$T/sd/sudoers.d" RIVETIT_USER_GROUPS="$ME"
src(){ source "$ROOT/deploy/lib/common.sh"; }
# 1. stage root: trusted ok, web-writable refused, symlink refused
o="$( src; rivetit_stage_root )"; [[ "$o" == "$T/stage" ]] && ok "stage root accepted when root-owned and not writable by others" || bad "stage root: $o"
chmod 777 "$T/stage"; o="$( src; rivetit_stage_root 2>&1 )"; grep -q "Refusing to stage" <<<"$o" && ok "a web-writable stage root is refused" || bad "writable stage root accepted: $o"; chmod 711 "$T/stage"
mv "$T/stage" "$T/stage.real"; ln -s "$T/stage.real" "$T/stage"; o="$( src; rivetit_stage_root 2>&1 )"; grep -q "not a plain directory" <<<"$o" && ok "a symlinked stage root is refused" || bad "symlinked stage root accepted"; rm "$T/stage"; mv "$T/stage.real" "$T/stage"
# 2. publish over a planted symlink at the final name
echo "SECRET-VICTIM" > "$T/victim/target"; echo ARCHIVE > "$T/art"; ln -s "$T/victim/target" "$T/backups/final.enc"
( src; rivetit_publish "$T/art" "$T/backups/final.enc" ) >/dev/null 2>&1
[[ "$(cat "$T/victim/target")" == "SECRET-VICTIM" && ! -L "$T/backups/final.enc" && "$(cat "$T/backups/final.enc")" == "ARCHIVE" ]] && ok "planted symlink at the final name is replaced, not written through" || bad "publish followed the link"
# 3. the working name is swapped for a symlink right after it is written (full coverage: tests/deploy_publish_excl_ds28.sh)
rm -f "$T/backups/final.enc"
swap_link(){ rm -f "$1"; ln -s "$T/victim/target" "$1"; }
o="$( src; export RIVETIT_PUBLISH_TEST_HOOK=swap_link; rivetit_publish "$T/art" "$T/backups/final.enc" 2>&1 )"
[[ "$(cat "$T/victim/target")" == "SECRET-VICTIM" && "$(cat "$T/backups/final.enc")" == "ARCHIVE" && ! -L "$T/backups/final.enc" ]] && ok "working name swapped for a symlink: victim untouched, only our inode published" || bad "temp swap race: $o"
rm -f "$T"/backups/final.enc.part.* 2>/dev/null
# 4. snapshot: the app (web user) swaps its snapshot file for a symlink to a secret while root waits
mkdir -p "$T/fake/lib" "$T/app"; echo ROOT-ONLY-SECRET > "$T/victim/secret"
cat > "$T/fake/lib/table_snapshot.php" <<PHP
<?php
\$out = \$argv[2]; @unlink(\$out); symlink('$T/victim/secret', \$out);
PHP
o="$( src; SCRIPT_DIR="$ROOT/deploy"; source "$ROOT/deploy/lib/backup_extras.sh"; SCRIPT_DIR="$T/fake"; APP_DIR="$T/app"; backup_make_snapshot "$T/snap.out" 2>&1 )"; rc=$?
grep -q ROOT-ONLY-SECRET "$T/snap.out" && bad "snapshot read followed a planted symlink: the secret was copied" || ok "snapshot swapped for a symlink: root did not read through it"
[[ $rc -ne 0 ]] && ok "...and the missing snapshot is reported (rc $rc)" || bad "no failure reported"
cat > "$T/fake/lib/table_snapshot.php" <<'PHP'
<?php file_put_contents($argv[2], json_encode(['tables' => ['a' => 1]]));
PHP
( src; SCRIPT_DIR="$ROOT/deploy"; source "$ROOT/deploy/lib/backup_extras.sh"; SCRIPT_DIR="$T/fake"; APP_DIR="$T/app"; backup_make_snapshot "$T/snap2.out" ) >/dev/null 2>&1
grep -q '"tables"' "$T/snap2.out" && ok "a normal snapshot is captured" || bad "normal snapshot lost"
[[ -z "$(ls -A "$T/stage")" ]] && ok "snapshot directory removed from the stage root" || bad "stage root left dirty: $(ls -A "$T/stage")"
# 5. static: backup.sh no longer stages inside DEST
! grep -qE 'mktemp -d -p "\$\{DEST\}"' "$ROOT/deploy/backup.sh" && grep -q 'mktemp -d -p "${STAGE_ROOT}"' "$ROOT/deploy/backup.sh" && ok "backup.sh stages in the root-owned stage root" || bad "backup.sh still stages in DEST"
! grep -nE 'mv -f -T -- "\$\{staged' "$ROOT/deploy/backup.sh" | grep -q . && grep -c 'rivetit_publish' "$ROOT/deploy/backup.sh" | grep -q '^[2-9]' && ok "final artifacts go through rivetit_publish" || bad "publish not used"
exit $fail
