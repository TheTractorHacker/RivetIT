#!/usr/bin/env bash
# IT-DS-28 residual b: rivetit_publish publishes only the inode root created (O_EXCL + held fd + link(2) + inode/size/sha256 verify).
# REAL common.sh helper, temp dirs, nothing privileged. The "web user" is simulated by a hook that swaps the working name.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; umask 022
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 755 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$T/backups" "$T/victim"; chmod 777 "$T/backups"
export RIVETIT_TRUST_TEST_NONROOT=1
head -c 300000 /dev/urandom > "$T/art"; echo SECRET > "$T/victim/target"
pub(){ ( source "$ROOT/deploy/lib/common.sh"; rivetit_publish "$@" ) 2>&1; }
# 1. normal publish: identical content, one link, no leftovers
o="$(pub "$T/art" "$T/backups/a.enc")"; cmp -s "$T/art" "$T/backups/a.enc" && [[ "$(stat -c %h "$T/backups/a.enc")" == 1 && -z "$(ls -A "$T/backups" | grep part)" ]] && ok "normal publish: same bytes, 1 link, no working file left" || bad "normal publish: $o"
# 2. a regular file (web user's content) swapped onto the working name: it must NOT be published
swap_reg(){ rm -f "$1"; echo "WEB-USER-CONTENT" > "$1"; }
export -f swap_reg; export RIVETIT_PUBLISH_TEST_HOOK=swap_reg
o="$(pub "$T/art" "$T/backups/b.enc")"; cmp -s "$T/art" "$T/backups/b.enc" && ! grep -q WEB-USER "$T/backups/b.enc" && ok "regular file swapped onto the working name: root's own inode published, theirs is not" || bad "regular-file swap published attacker content: $o"
[[ -z "$(ls -A "$T/backups" | grep 'b.enc.part')" ]] && ok "...and the swapped file under the working name is cleaned up" || bad "swapped working file left behind"
# 3. a symlink swapped onto the working name
swap_link(){ rm -f "$1"; ln -s "$T/victim/target" "$1"; }; export -f swap_link; export T; export RIVETIT_PUBLISH_TEST_HOOK=swap_link
o="$(pub "$T/art" "$T/backups/c.enc")"; [[ "$(cat "$T/victim/target")" == SECRET ]] && cmp -s "$T/art" "$T/backups/c.enc" && [[ ! -L "$T/backups/c.enc" ]] && ok "symlink swapped onto the working name: victim untouched, real file published" || bad "symlink swap: $o"
# 4. something appears at DEST between the unlink and the link: publish FAILS, theirs is not claimed as ours
plant(){ :; }; unset RIVETIT_PUBLISH_TEST_HOOK
o="$( source "$ROOT/deploy/lib/common.sh"; rm(){ command rm "$@"; local r=$?; if [[ "$*" == *"d.enc" && "$*" != *part* ]]; then echo PLANTED > "$T/backups/d.enc"; fi; return $r; }; rivetit_publish "$T/art" "$T/backups/d.enc" 2>&1 )"; rc=$?
if grep -q "Nothing was published" <<<"$o" && [[ "$(cat "$T/backups/d.enc")" == PLANTED ]]; then ok "file raced in at the final name: publish refuses (rc $rc) instead of replacing it"; else bad "race at DEST: rc=$rc $o"; fi
# 5. a symlink planted at the final name beforehand is replaced, never written through
ln -s "$T/victim/target" "$T/backups/e.enc"; o="$(pub "$T/art" "$T/backups/e.enc")"
[[ "$(cat "$T/victim/target")" == SECRET && ! -L "$T/backups/e.enc" ]] && cmp -s "$T/art" "$T/backups/e.enc" && ok "pre-planted symlink at the final name replaced, not followed" || bad "planted symlink: $o"
# 6. non-file source refused
o="$(pub "$T/victim" "$T/backups/f.enc")"; [[ "$o" == *"not a plain file"* && ! -e "$T/backups/f.enc" ]] && ok "directory source refused" || bad "dir source: $o"
bash -n "$ROOT/deploy/lib/common.sh" || bad "bash -n"
exit $fail
