#!/usr/bin/env bash
# deploy/harden.sh: the service check does not fail at random, and the rate limit file is judged before anything is changed.
# Run: bash tests/deploy_harden_checks.sh
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
# shellcheck source=../deploy/lib/nginx_login_limit.sh
source "$ROOT/deploy/lib/nginx_login_limit.sh"
H="$ROOT/deploy/harden.sh"
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
die(){ echo "DIE $*"; exit 1; }

# like the real command: the unit line, then more lines a moment later
printf '#!/usr/bin/env bash\necho "UNIT FILE STATE"; echo "nginx.service enabled"; sleep 0.2; echo; echo "1 unit files listed."\n' > "$T/systemctl"; chmod +x "$T/systemctl"
eval "$(sed -n '/^require_service_installed() {/,/^}/p' "$H")"
( PATH="$T:$PATH"; require_service_installed nginx x ) >/dev/null && ok "a listed unit is found although systemctl goes on writing" || bad "listed unit reported missing"
( PATH="$T:$PATH"; require_service_installed mariadb x ) >/dev/null && bad "an unlisted unit was accepted" || ok "a unit that is not listed stops the script"
grep -v '^[[:space:]]*#' "$H" | grep -E '(systemctl|ufw)[^|]*\|[[:space:]]*grep' >/dev/null && bad "a 'systemctl | grep' or 'ufw | grep' is left" || ok "no 'systemctl | grep' or 'ufw | grep' is left"

f="$T/zone.conf"
rivetit_login_limit_conf > "$f"; rivetit_login_limit_is_current "$f" && ok "the written file is current" || bad "written file"
{ echo "# a local note"; rivetit_login_limit_conf | grep -v '^#' | sed 's/;$/;   # note/'; echo; } > "$f"
rivetit_login_limit_is_current "$f" && ok "comments and spacing do not count" || bad "comment-only difference"
rivetit_login_limit_conf | sed 's#5r/m#50r/m#' > "$f"; rivetit_login_limit_is_current "$f" && bad "a different rate was accepted" || ok "a different rate is not current"
rivetit_login_limit_conf | sed 's/POST .*/POST    $server_name;/' > "$f"; rivetit_login_limit_is_current "$f" && bad "a different key was accepted" || ok "a different key is not current"

check_line="$(grep -n 'refusing to overwrite a hand-edited file' "$H" | head -n 1 | cut -d: -f1)"
first_change="$(grep -nE '^(run_or_log "Refreshing|[[:space:]]+deploy_file |[[:space:]]+ensure_pkg )' "$H" | head -n 1 | cut -d: -f1)"
[[ -n "$check_line" && -n "$first_change" && "$check_line" -lt "$first_change" ]] && ok "a different zone stops the script before the first change" || bad "zone check is not first ($check_line, $first_change)"
exit $fail
