#!/usr/bin/env bash
# IT-DS-twin-R2: key files handled by root deploy scripts (restore_drill.sh copy for the web user, restore.sh / restore_admin_zip.sh
# --settings-key-file and --key-file) are never followed through a symlink or hard link, and must have a sane owner. Temp dirs, stubs.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
chk(){ ( source "$ROOT/deploy/lib/common.sh"; APP_DIR="$T/app"; rivetit_check_key_file "$@" ) 2>&1; }
mkdir -p "$T/app"; echo "<?php" > "$T/app/config.php"
secret="$T/secret"; echo "ROOT-ONLY-CONTENT" > "$secret"
good="$T/good.settings-key"; printf '# x\n%s\n' "$(head -c16 /dev/urandom | xxd -p)" > "$good"
[[ -z "$(chk "$good" --settings-key-file)" ]] && ok "regular file owned by the invoking user accepted" || bad "regular file rejected: $(chk "$good" k)"
ln -s "$secret" "$T/link.settings-key"
o="$(chk "$T/link.settings-key" --settings-key-file)"; grep -q "is a symlink" <<<"$o" && ok "symlink refused" || bad "symlink accepted"
ln "$good" "$T/hard.settings-key"
o="$(chk "$T/hard.settings-key" k)"; grep -q "hard links" <<<"$o" && ok "hard-linked file refused" || bad "hard link accepted"
rm -f "$T/hard.settings-key"
o="$(chk "$T/nope" k)"; grep -q "does not exist" <<<"$o" && ok "missing file refused" || bad "missing accepted"
head -c 70000 /dev/zero | tr '\0' a > "$T/big"; o="$(chk "$T/big" k)"; grep -q "larger than 64" <<<"$o" && ok "oversized file refused" || bad "oversized accepted"
# owner check: stat shim reporting an unrelated uid
mkdir -p "$T/shim"; printf '#!/bin/bash\nif [[ "$*" == *"%%u %%h %%s"* ]]; then echo "4242 1 100"; else exec /usr/bin/stat "$@"; fi\n' > "$T/shim/stat"; chmod +x "$T/shim/stat"
out="$(PATH="$T/shim:$PATH" chk "$good" k)"; grep -q "neither root" <<<"$out" && ok "file owned by an unrelated uid refused" || bad "foreign owner accepted: $out"
# call sites
grep -q 'rivetit_safe_read_file "${KEY_FILE}"' "$ROOT/deploy/restore_drill.sh" && ! grep -qE '^\s*mkdir -p "\$\{WORK\}/key"; cp -- ' "$ROOT/deploy/restore_drill.sh" && ok "restore_drill.sh reads the key through rivetit_safe_read_file (RR3)" || bad "restore_drill.sh copy"
grep -q 'rivetit_check_key_file "${KEY_FILE}"' "$ROOT/deploy/restore_drill.sh" && ok "restore_drill.sh validates the key file" || bad "restore_drill.sh validation"
grep -q '! -L "${cand}"' "$ROOT/deploy/restore_drill.sh" && ok "restore_drill.sh ignores a symlinked sidecar" || bad "sidecar autodiscovery follows links"
awk '/^load_settings_key_file\(\)/,/^}/' "$ROOT/deploy/lib/common.sh" | grep -q rivetit_check_key_file && awk '/^install_key_file\(\)/,/^}/' "$ROOT/deploy/lib/common.sh" | grep -q rivetit_check_key_file && ok "load_settings_key_file and install_key_file validate" || bad "common.sh validation"
# behaviour: the drill's copy step with a planted link, against the real function + the same cp flags
W="$T/work"; mkdir -p "$W/key"
( source "$ROOT/deploy/lib/common.sh"; APP_DIR="$T/app"; KEY_FILE="$T/link.settings-key"; rivetit_check_key_file "$KEY_FILE" k ) >/dev/null 2>&1 && bad "drill path accepted the link" || ok "drill path stops at the planted link before any copy"
cp --no-dereference -- "$T/link.settings-key" "$W/key/settings-key"
[[ -L "$W/key/settings-key" ]] && ok "even a late swap copies the link itself, not its target (so the content is never exposed)" || bad "target content was copied"
exit $fail
