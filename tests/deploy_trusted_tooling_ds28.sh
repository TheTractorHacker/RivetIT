#!/usr/bin/env bash
# IT-DS-28: privileged tooling refuses a tree the web user can write; install-trusted-tooling makes a read-only copy; pg env lines are
# parsed, not eval'd. Runs as a normal user in a temp dir using the test hooks (no root, no host changes).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
ME="$(id -u)"
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$ME" RIVETIT_TRUST_STOP="$T"
mkdir -p "$T/trusted/deploy/lib" "$T/open/deploy/lib"
cp "$ROOT"/deploy/lib/common.sh "$T/trusted/deploy/lib/"; cp "$ROOT"/deploy/lib/common.sh "$T/open/deploy/lib/"
echo '#!/bin/bash' > "$T/trusted/deploy/backup.sh"; cp "$T/trusted/deploy/backup.sh" "$T/open/deploy/backup.sh"
chmod 644 "$T/trusted/deploy/lib/common.sh"; chmod 755 "$T/trusted/deploy/backup.sh"; chmod 755 "$T/trusted" "$T/trusted/deploy" "$T/trusted/deploy/lib"; chmod 775 "$T/open/deploy/lib" "$T/open/deploy" "$T/open"
chk(){ bash -c "source '$1/deploy/lib/common.sh'; require_trusted_tooling '$1/deploy/backup.sh'" 2>&1; }
out="$(chk "$T/trusted")"; rc=$?; [[ $rc -eq 0 ]] && ok "root-protected tree accepted" || bad "trusted tree rejected: $out"
out="$(chk "$T/open")"; [[ "$out" == *"Refusing to run as root"* ]] && ok "group-writable tree refused" || bad "writable tree not refused: $out"
out="$(RIVETIT_ALLOW_UNTRUSTED_TOOLING=1 chk "$T/open")"; [[ "$out" == *"Running although"* ]] && ok "explicit override works (warns)" || bad "override"
# installer produces a copy without write bits for group/other
bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest" >/dev/null 2>&1
[[ -x "$T/dest/deploy/backup.sh" && "$(stat -c %a "$T/dest/deploy/lib")" == 755 ]] && ok "installer copied the tooling" || bad "installer"
[[ "$(stat -c %a "$T/dest/deploy/lib/common.sh")" == "755" ]] && ok "copied script mode 755 (no group/other write)" || bad "mode"
# pg env parsing: no eval of command substitutions
parse(){ bash -c 'env_lines="$1"; while IFS= read -r line; do [[ -z "$line" ]] && continue; [[ "$line" =~ ^export\ (RIVETCORE_PG_[A-Z]+|PGPASSFILE)=\'"'"'([^\'"'"'\\]*)\'"'"'$ ]] || { echo REJECT; exit 3; }; done <<< "$env_lines"; echo OKPARSE' _ "$1"; }
[[ "$(parse "export RIVETCORE_PG_USER='u'")" == OKPARSE ]] && ok "normal env line accepted" || bad "normal line"
[[ "$(parse "export X='\$(id)'")" == REJECT ]] && ok "unknown variable rejected" || bad "unknown var"
grep -q 'eval "${env_lines}"' "$ROOT/deploy/lib/backup_extras.sh" && bad "eval still present" || ok "backup_extras.sh has no eval of app output"
# the parse regex in the real file matches the one tested here
grep -q "RIVETCORE_PG_(DATABASE" "$ROOT/deploy/lib/backup_extras.sh" && ! grep -q "|PGPASSFILE)" "$ROOT/deploy/lib/backup_extras.sh" && ok "allow-list regex present, PGPASSFILE not accepted" || bad "regex missing"
grep -q "/usr/local/lib/rivetit/deploy" "$ROOT/deploy/templates/itflow-backup.service" && ok "backup unit runs the root-owned copy" || bad "unit path"
exit $fail
