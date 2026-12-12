#!/usr/bin/env bash
# IT-RT17-publish-T: rivetit_publish must never create the file INSIDE a directory planted (or raced in as a symlink) at DEST.
# COMMON=<path to common.sh> overrides the helper (used to prove the before state against the previous commit).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; COMMON="${COMMON:-$ROOT/deploy/lib/common.sh}"; umask 022
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 755 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$T/backups" "$T/victim"; chmod 777 "$T/backups"
export RIVETIT_TRUST_TEST_NONROOT=1
echo "KEY" > "$T/art"
# 1. pre-planted directory at DEST: refused, nothing created inside it
mkdir "$T/backups/d1"
o="$( source "$COMMON"; rivetit_publish "$T/art" "$T/backups/d1" 2>&1 )"; rc=$?
if [[ $rc -ne 0 && -z "$(ls -A "$T/backups/d1")" ]]; then ok "planted directory at DEST: refused (rc $rc), nothing inside"; else bad "planted dir: rc=$rc inside=$(ls -A "$T/backups/d1")"; fi
# 2. pre-planted symlink-to-directory at DEST
ln -s "$T/victim" "$T/backups/d2"
o="$( source "$COMMON"; rivetit_publish "$T/art" "$T/backups/d2" 2>&1 )"; rc=$?
if [[ $rc -ne 0 && -z "$(ls -A "$T/victim")" ]]; then ok "symlink-to-directory at DEST: refused, victim directory untouched"; else bad "symlink dir: rc=$rc victim=$(ls -A "$T/victim")"; fi
# 3. symlink-to-directory raced in AFTER the up-front checks (right after DEST is unlinked)
o="$( source "$COMMON"; rm(){ command rm "$@"; local r=$?; if [[ "$*" == *"d3" && "$*" != *part* ]]; then ln -s "$T/victim" "$T/backups/d3"; fi; return $r; }; rivetit_publish "$T/art" "$T/backups/d3" 2>&1 )"; rc=$?
if [[ $rc -ne 0 && -z "$(ls -A "$T/victim")" ]]; then ok "symlink-to-directory raced in at DEST: publish fails, nothing created inside the victim directory"; else bad "raced symlink dir: rc=$rc victim=$(ls -A "$T/victim")"; fi
rm -f "$T/backups/d3"
# 4. normal publish still works
o="$( source "$COMMON"; rivetit_publish "$T/art" "$T/backups/ok.enc" 2>&1 )"; cmp -s "$T/art" "$T/backups/ok.enc" && ok "normal publish unaffected" || bad "normal publish: $o"
exit $fail
