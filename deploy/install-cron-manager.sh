#!/usr/bin/env bash
# RivetIT: install ONLY the Cron Manager privileged helper (no nginx, TLS, firewall or database work).
# For existing hosts after updating to the hardened helper (IT-DS-cronmgr). Run the root-owned copy:
#   sudo /usr/local/lib/rivetit/deploy/install-cron-manager.sh --domain=<site> --app-dir=<path>
# Both options are required; nothing is derived implicitly. Idempotent. Refuses to run from a tree the web user can write.
set -euo pipefail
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
