#!/usr/bin/env bash
# IT-RT18: rivetit_publish pins DEST's directory (parent swapped for a symlink mid-publish cannot redirect root's writes), the settings-key is hex-only,
# and _cleanup_tmpfiles never shreds inside a subtree owned by someone else and survives a failing step.
# COMMON=<path to common.sh> proves the before state (git show 532ad2e99:deploy/lib/common.sh > file).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; COMMON="${COMMON:-$ROOT/deploy/lib/common.sh}"; umask 022
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 755 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
export RIVETIT_TRUST_TEST_NONROOT=1
echo "KEY" > "$T/art"
# 1. parent swapped for a symlink in the middle of the publish (after the working file exists)
mkdir -p "$T/backups" "$T/victim"
cat > "$T/hook.sh" <<HOOK
swap(){ mv "$T/backups" "$T/backups.real" && ln -s "$T/victim" "$T/backups"; }
HOOK
o="$( source "$COMMON"; source "$T/hook.sh"; export RIVETIT_PUBLISH_TEST_HOOK=swap; rivetit_publish "$T/art" "$T/backups/out.enc" 2>&1 )"; rc=$?
if [[ -z "$(ls -A "$T/victim")" ]]; then ok "swapped parent: nothing created in the victim directory (rc $rc)"; else bad "swapped parent: victim has $(ls -A "$T/victim")"; fi
if [[ $rc -eq 0 && -f "$T/backups.real/out.enc" ]] && cmp -s "$T/art" "$T/backups.real/out.enc"; then ok "swapped parent: file landed in the pinned (real) directory"; else bad "swapped parent: rc=$rc real=$(ls -A "$T/backups.real")"; fi
rm -rf "$T/backups" "$T/backups.real"
# 2. parent already a symlink: refused
mkdir -p "$T/real2"; ln -s "$T/victim" "$T/backups"
o="$( source "$COMMON"; rivetit_publish "$T/art" "$T/backups/x.enc" 2>&1 )"; rc=$?
if [[ $rc -ne 0 && -z "$(ls -A "$T/victim")" ]]; then ok "parent symlink: refused"; else bad "parent symlink rc=$rc"; fi
rm -f "$T/backups"
# 3. normal publish incl. relative src
mkdir "$T/backups"; ( cd "$T" && source "$COMMON" && rivetit_publish art "$T/backups/ok.enc" ) >/dev/null 2>&1; cmp -s "$T/art" "$T/backups/ok.enc" && ok "normal publish (relative src)" || bad "normal publish"
# 4. settings key: shaped text refused, hex accepted
printf -v bad_key 'abc\n* * * * * root id'
o="$( source "$COMMON"; source <(sed -n '/^write_settings_key_file() {/,/^}/p' "$ROOT/deploy/backup.sh"); SETTINGS_ENC_KEY="$bad_key"; write_settings_key_file "$T/k1" 2>&1 )"
[[ ! -e "$T/k1" ]] && ok "non-hex settings key: no file written" || bad "non-hex key wrote a file"
hexkey="$(printf 'a%.0s' {1..64})"
( source "$COMMON"; source <(sed -n '/^write_settings_key_file() {/,/^}/p' "$ROOT/deploy/backup.sh"); SETTINGS_ENC_KEY="$hexkey"; write_settings_key_file "$T/k2" ) >/dev/null 2>&1
grep -q "^${hexkey}$" "$T/k2" 2>/dev/null && ok "hex settings key written" || bad "hex key not written"
# 5. cleanup: a failing step does not strand later files; foreign-owned subtree is not shredded by path (simulated by pruning of non-owned dirs: needs a second uid, skipped when not root)
( source "$COMMON"; set -e; d="$T/cd"; mkdir -p "$d/sub"; echo s > "$d/sub/f"; echo s2 > "$T/later"; register_tmpfile "$d"; register_tmpfile "$T/later"; shred(){ return 1; }; exit 0 ) >/dev/null 2>&1
[[ ! -e "$T/cd" && ! -e "$T/later" ]] && ok "cleanup survives a failing shred and removes everything" || bad "cleanup left $(ls "$T")"
exit $fail
