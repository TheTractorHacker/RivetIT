#!/usr/bin/env bash
# RivetIT: set up (or remove) the instant "Run now" service, docs/INSTANT_RUN.md. It installs ONE systemd service that runs as the web server's account
# (never root) and records which application folder it belongs to. It changes nothing in nginx: apply the web route afterwards with apply-web-routes.sh.
# The switch in the app (off by default) is separate. Run the root-owned copy:
#   sudo /usr/local/lib/rivetit/deploy/install-instant-delivery.sh --app-dir=<app folder>
#   ... --status | --remove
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
umask 022
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

DEST="/usr/local/lib/rivetit"
UNIT_DIR="/etc/systemd/system"
NGINX_CONF="/etc/nginx/nginx.conf"
TEST=0
SYSTEMCTL=systemctl
# Test hook only (never as root): private folders, and systemd is not called (or a stand-in is).
if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then
    TEST=1; DEST="${RIVETIT_TRUSTED_DIR:?}"; UNIT_DIR="${RIVETIT_UNIT_DIR:?}"; NGINX_CONF="${RIVETIT_NGINX_CONF:?}"; SYSTEMCTL="${RIVETIT_SYSTEMCTL:-true}"
fi
UNIT="rivetit-instant.service"
RECORD="${DEST}/instant.conf"

MODE=install; APP_ARG=""
for a in "$@"; do case "$a" in
    --app-dir=*) APP_ARG="${a#*=}" ;;
    --remove) MODE=remove ;;
    --status) MODE=status ;;
    -h|--help) sed -n 2,7p "$0"; exit 0 ;;
    *) die "unknown option: $a" ;; esac; done

if [[ "${TEST}" -eq 1 ]]; then require_trusted_tooling "${BASH_SOURCE[0]}" "$@"; else require_root "$@"; fi

recorded() { [[ -f "${RECORD}" ]] && sed -n 's/^app_dir=//p' "${RECORD}" | head -n 1 || true; }

if [[ "${MODE}" == "status" ]]; then
    app="$(recorded)"
    if [[ -z "${app}" || ! -f "${UNIT_DIR}/${UNIT}" ]]; then echo "Instant Run now is not set up on this server."; exit 0; fi
    echo "Set up for ${app}."
    "${SYSTEMCTL}" is-active "${UNIT}" || true
    exit 0
fi

if [[ "${MODE}" == "remove" ]]; then
    "${SYSTEMCTL}" disable --now "${UNIT}" >/dev/null 2>&1 || true
    rm -f -- "${UNIT_DIR:?}/${UNIT:?}" "${RECORD:?}"
    "${SYSTEMCTL}" daemon-reload
    success "The instant Run now service was removed. Agents use their check-ins. The web route stays and answers 502 to anything that asks."
    exit 0
fi

[[ -n "${APP_ARG}" ]] || die "Say which installation: --app-dir=<app folder>"
# The path is written into a systemd unit: plain characters only.
[[ "${APP_ARG}" =~ ^/[A-Za-z0-9._/-]+$ && "${APP_ARG}" != *..* ]] || die "--app-dir must be an absolute path of letters, digits, '.', '_', '-' and '/'."
APP="$(readlink -f -- "${APP_ARG}")" || die "No such folder: ${APP_ARG}"
[[ "${APP}" =~ ^/[A-Za-z0-9._/-]+$ ]] || die "The folder behind --app-dir has a character a service file cannot hold: ${APP}"
HUB="${APP}/vendor/rivet/rivet-core/scripts/rmm-instant-hub.php"
[[ -f "${HUB}" ]] || die "${HUB} is missing: update the application first (composer install)."
other="$(recorded)"
[[ -z "${other}" || "${other}" == "${APP}" ]] || die "The service already belongs to ${other}; one installation per server can use it. Run --remove first to move it."

WEB_USER="$(rivetit_web_user "${APP}")"
WEB_GROUP="$(id -gn -- "${WEB_USER}")"
[[ "${WEB_GROUP}" != "root" ]] || die "The web user's group is root; refusing."
[[ -f "${NGINX_CONF}" ]] || die "nginx was not found (${NGINX_CONF}). Instant Run now needs nginx; Apache is not supported (docs/INSTANT_RUN.md)."
NGINX_USER="$(sed -n 's/^[[:space:]]*user[[:space:]]\{1,\}\([a-z_][a-z0-9_-]*\).*;.*/\1/p' "${NGINX_CONF}" | head -n 1)"
[[ -n "${NGINX_USER}" ]] || die "No 'user' line in ${NGINX_CONF}, so it is not known which account nginx runs as."
# nginx must be able to enter the service's directory (mode 0750, ${WEB_USER}:${WEB_GROUP}).
[[ "${NGINX_USER}" == "${WEB_USER}" ]] || id -nG -- "${NGINX_USER}" 2>/dev/null | tr ' ' '\n' | grep -qxF -- "${WEB_GROUP}" \
    || die "nginx runs as ${NGINX_USER}, which cannot enter the service's directory. Add it to the group and restart nginx, then run this again:  gpasswd -a ${NGINX_USER} ${WEB_GROUP} && systemctl restart nginx"
PHP_BIN="$(command -v php || true)"
[[ "${PHP_BIN}" =~ ^/[A-Za-z0-9._/-]+$ ]] || die "The php command line was not found."
"${PHP_BIN}" -r 'exit(function_exists("pcntl_fork") ? 0 : 1);' || warn "PHP has no pcntl extension: the service serves at most 900 agents."

template="${SCRIPT_DIR}/templates/${UNIT}"
[[ -f "${template}" ]] || die "Missing ${template}; refresh the root-owned tools first."
unit="$(<"${template}")"
unit="${unit//@USER@/${WEB_USER}}"; unit="${unit//@GROUP@/${WEB_GROUP}}"; unit="${unit//@PHP@/${PHP_BIN}}"; unit="${unit//@APP_DIR@/${APP}}"
install -d -m 0755 "${DEST}" "${UNIT_DIR}"
# All or nothing from here: a run that does not finish leaves no unit (enabled or running) and no record, so --status is right and running it again starts clean.
undo_unfinished() {
    [[ "${DONE}" -eq 0 ]] || return 0
    "${SYSTEMCTL}" disable --now "${UNIT}" >/dev/null 2>&1 || true
    rm -f -- "${UNIT_DIR:?}/${UNIT:?}" "${UNIT_DIR:?}/${UNIT:?}.new" "${RECORD:?}" "${RECORD:?}.new"
    "${SYSTEMCTL}" daemon-reload || true
    warn "The instant Run now service was not set up; nothing of it is left. Fix what is reported above and run this again."
}
DONE=0
register_exit_hook undo_unfinished   # common.sh has the one EXIT trap
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP
printf '%s\n' "${unit}" > "${UNIT_DIR}/${UNIT}.new"; chmod 0644 "${UNIT_DIR}/${UNIT}.new"; mv -f "${UNIT_DIR}/${UNIT}.new" "${UNIT_DIR}/${UNIT}"
"${SYSTEMCTL}" daemon-reload
"${SYSTEMCTL}" enable "${UNIT}" >/dev/null 2>&1 || die "Could not enable ${UNIT}."
"${SYSTEMCTL}" restart "${UNIT}" || die "Could not start ${UNIT}. See: journalctl -u rivetit-instant"
[[ "${TEST}" -eq 1 ]] || sleep 2
"${SYSTEMCTL}" is-active --quiet "${UNIT}" || die "${UNIT} did not stay up. See: journalctl -u rivetit-instant"
# The application reads this to know the service is its own.
printf 'app_dir=%s\n' "${APP}" > "${RECORD}.new"; chmod 0644 "${RECORD}.new"; mv -f "${RECORD}.new" "${RECORD}"
DONE=1
success "The instant Run now service is running as ${WEB_USER} for ${APP}."
info "Next, as root (nginx was not changed): ${DEST}/deploy/apply-web-routes.sh --domain <your domain> --dry-run   then again with the --yes-diff-sha it prints."
info "Then switch it on in the app: Administration > Endpoint agent, Instant Run now."
