#!/usr/bin/env bash
# No instruction may start something from the app folder as root: that folder belongs to the web server account. Allowed forms: the
# root-owned copy (/usr/local/lib/rivetit/deploy), a fresh download by root ("$d"), and install.sh / full-restore-deploy.sh from a clone.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1
fail=0
# sudo [env] [bash|php] <a path into deploy/ or scripts/ that is relative, the app folder, or a variable or placeholder for it>
bad='sudo[[:space:]]+(-[A-Za-z]+[[:space:]]+)*((bash|sh|php[0-9.]*)[[:space:]]+)?(\./)?((deploy|scripts)/|/var/www/[^[:space:]]*/(deploy|scripts)/|/path/to/[^[:space:]]*/(deploy|scripts)/|<[^>]*>/(deploy|scripts)/|\$?\{?(APP|APP_DIR|app|appRoot)\}?/(deploy|scripts)/|<\?(php|=)[^>]*>/(deploy|scripts)/|'"'"' *\.[^/]*/(deploy|scripts)/)'
hits="$(git grep -nE "${bad}" -- admin agent includes src deploy docs README.md ':!docs/superpowers' ':!vendor' | grep -vE 'sudo (bash )?(\./)?deploy/(install|full-restore-deploy)\.sh' | grep -vE 'sudo[[:space:]]+-u' | grep -v 'scripts/keys_cli\.php')"   # keys_cli: replaced by its own tool in a later change
if [[ -z "${hits}" ]]; then echo "PASS  nothing tells anyone to run the app folder's files as root"; else echo "FAIL  run as root from the app folder:"; echo "${hits}"; fail=1; fi
# every script checks where it runs from, with the same text, before it sources anything
ref="$(sed -n '/^# root-location-check/,/^fi$/p' deploy/backup.sh)"
for f in deploy/*.sh; do
    g="$(grep -n '^# root-location-check' "$f" | head -n1 | cut -d: -f1)"; s="$(grep -nE '^[[:space:]]*(source|\.) ' "$f" | head -n1 | cut -d: -f1)"
    if [[ -n "$g" && ( -z "$s" || "$g" -lt "$s" ) && "$(sed -n '/^# root-location-check/,/^fi$/p' "$f")" == "$ref" ]]; then :; else echo "FAIL  $f: no identical folder check before it sources anything"; fail=1; fi
done
[[ $fail -ne 0 ]] || echo "PASS  every script checks its folder first"
# the routes tool has one root-owned copy, the one the tool installer makes; the old second way of making one is gone
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
out="$(bash deploy/apply-web-routes.sh --root-copy-dir "$T/r" --install-root-copy 2>&1)"; rc=$?
out2="$(bash deploy/apply-web-routes.sh --install-root-copy --yes 2>&1)"; rc2=$?
if [[ $rc -ne 0 && $rc2 -ne 0 && ! -e "$T/r" && "$out2" == *"was removed; nothing was changed"*"Running the server tools as root"* ]]; then echo "PASS  --install-root-copy changes nothing and points to the docs"; else echo "FAIL  --install-root-copy: rc=$rc/$rc2 $out2"; fail=1; fi
# a copy the old option made is replaced by the tool installer, file for file
files=(deploy/apply-web-routes.sh deploy/lib/web_routes_tool.php deploy/templates/rivetit-locations.conf src/Ops/NginxConf.php src/Ops/WebRoutes.php src/Ops/WebRoutesConverter.php)
for f in "${files[@]}"; do mkdir -p "$T/d/$(dirname "$f")"; echo OLD > "$T/d/$f"; done
RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUSTED_DIR="$T/d" bash deploy/install-trusted-tooling.sh --src="$PWD/deploy" --dest="$T/d" >"$T/log" 2>&1
same=1; for f in "${files[@]}"; do cmp -s "$f" "$T/d/$f" || { same=0; echo "  still old: $f"; }; done
if [[ $same -eq 1 ]]; then echo "PASS  the installer replaces every file of an old copy"; else echo "FAIL  an old copy survives the installer"; tail -n 5 "$T/log"; fail=1; fi
exit $fail
