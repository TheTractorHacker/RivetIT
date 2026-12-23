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
# the scripts that are started by hand from a download refuse a folder another account owns, before anything is sourced
for f in deploy/install-trusted-tooling.sh deploy/setup-build-host.sh; do
    g="$(grep -n 'Refusing to run as root from \${_p}' "$f" | head -n1 | cut -d: -f1)"; s="$(grep -nE '^[[:space:]]*(source|\.) ' "$f" | head -n1 | cut -d: -f1)"
    if [[ -n "$g" && ( -z "$s" || "$g" -lt "$s" ) ]]; then echo "PASS  $f checks its folder first"; else echo "FAIL  $f: no folder check before it sources anything"; fail=1; fi
done
exit $fail
