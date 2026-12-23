#!/usr/bin/env bash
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
# Changes to the encryption key file (/etc/rivetit/keys.json), made by root-owned code only. docs/KEY_MANAGEMENT.md.
#
#   sudo /usr/local/lib/rivetit/deploy/keys.sh --app-dir=<app> <command>
#     status                     the keys by id, with fingerprints and dates (no key is ever printed)
#     generate [--fresh]         create the key file; the key in config.php becomes kid k1 unless --fresh
#     add-key [--no-activate]    add a new random key and make it the active one
#     set-active <kid>           choose the key new values are sealed with
#     retire <kid> [--force]     remove a key that is not active and that no stored value uses
#     restore-key <kid> --from=<older copy> [--fingerprint=<16 hex>]
#                                put a removed key back; it has to open a value sealed with that id first (with no such value: give the
#                                fingerprint). A second run says there is nothing to do.
#     secure-folder              make the key file's folder root's alone, when the web server can write it
#   --keyfile=<path>             another key file than /etc/rivetit/keys.json
#
# The app is only asked, as the web user, which stored secrets it can open. Before each change the old file is copied to
# /var/backups/rivetit/keys/<one folder per key file> (root only; the newest 5, and the newest one holding each removed key). If the app cannot open a secret afterwards that it could
# open before, the old file is put back.
# shellcheck source=./lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib/common.sh"

for a in "$@"; do case "${a}" in -h|--help) sed -n '/^# Changes to/,/^# shellcheck/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 0 ;; esac; done
APP="" REST=()
for a in "$@"; do case "${a}" in --app-dir=*) APP="${a#*=}" ;; *) REST+=("${a}") ;; esac; done
[[ "${EUID}" -eq 0 || "${RIVETIT_KEYS_TEST:-}" == "1" ]] || die "Run as root: sudo /usr/local/lib/rivetit/deploy/keys.sh $*"
[[ "${APP}" == /* && -f "${APP}/config.php" ]] || die "Pass --app-dir=<the app folder>."
web=""
if [[ "${EUID}" -eq 0 ]]; then
    web="$(rivetit_web_user "${APP}")" || die "No web user is recorded for this server (docs/DEPLOYMENT.md, \"Running the server tools as root\")."
fi
rivetit_tools_lock   # the tools are not swapped while this runs; the tool hands the lock to nothing it starts
python3 -I "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib/keys_tool.py" --app-dir="${APP}" --web-user="${web}" ${REST[@]+"${REST[@]}"}
