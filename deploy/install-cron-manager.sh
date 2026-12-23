#!/usr/bin/env bash
# RivetIT: install ONLY the Cron Manager privileged helper (no nginx, TLS, firewall or database work).
# For existing hosts after updating to the hardened helper (IT-DS-cronmgr). Run the root-owned copy:
#   sudo /usr/local/lib/rivetit/deploy/install-cron-manager.sh --domain=<site> --app-dir=<path>
# Both options are required; nothing is derived implicitly. Idempotent. Refuses to run from a tree the web user can write.
set -euo pipefail
# root-location-check (the same text in every script here; tests/deploy_no_root_from_app.sh)
if [ "$(id -u)" -eq 0 ]; then
    for _p in "$(dirname -- "${BASH_SOURCE[0]}")" "${BASH_SOURCE[0]}" "$(dirname -- "${BASH_SOURCE[0]}")/lib" "$(dirname -- "${BASH_SOURCE[0]}")/lib/common.sh"; do
        [ -e "${_p}" ] || continue
        read -r _u _g _m < <(stat -L -c '%u %g %a' -- "${_p}"); _ok=1
        [ "${_u}" = 0 ] || [ "${_u}" = "${SUDO_UID:-0}" ] || _ok=0
        (( (8#${_m} & 2) == 0 )) || _ok=0
        if (( (8#${_m} & 16) != 0 )) && [ "${_g}" != 0 ]; then   # group write counts when someone else is in the group, or with an ACL
            _n="$(getent passwd "${_u}" | cut -d: -f1 || true)"
            _o="$( { getent group "${_g}" | cut -d: -f4 | tr ',' '\n'; getent passwd | awk -F: -v g="${_g}" '$4==g{print $1}'; } | grep -vxF -e "" -e root -e "${_n}" || true)"
            [ -z "${_o}" ] && [ "$(ls -ld -- "${_p}" | cut -c11)" != "+" ] || _ok=0
        fi
        if [ "${_ok}" = 0 ]; then
            logger -p auth.err -t rivetit-deploy -- "refused to run as root from ${_p}" 2>/dev/null || true
            echo "Refusing to run as root from ${_p}: another account can change it. Use the root-owned copy (/usr/local/lib/rivetit/deploy) or a fresh download: docs/DEPLOYMENT.md, \"Running the server tools as root\"." >&2
            exit 1
        fi
    done
    unset _p _u _g _m _ok _n _o
fi
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"
# shellcheck source=./lib/cron_manager.sh
source "${SCRIPT_DIR}/lib/cron_manager.sh"
DOMAIN=""; APP_DIR=""
for a in "$@"; do case "$a" in
    --domain=*) DOMAIN="${a#*=}" ;;
    --app-dir=*) APP_DIR="${a#*=}" ;;
    -h|--help) sed -n 2,6p "$0"; exit 0 ;;
    *) die "unknown option: $a" ;; esac; done
[[ -n "${DOMAIN}" && -n "${APP_DIR}" ]] || die "Both --domain=<site> and --app-dir=<path> are required."
if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then
    require_trusted_tooling "${BASH_SOURCE[0]}" "$@"
else
    require_root "$@"
fi
rivetit_install_cron_manager "${DOMAIN}" "${APP_DIR}" "${SCRIPT_DIR}"
