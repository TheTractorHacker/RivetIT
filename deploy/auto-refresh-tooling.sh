#!/usr/bin/env bash
# Keeps the root-owned copy of deploy/ in step with the app, so an update in the browser needs no command on the server.
#
# This runs as root from a timer, so it takes NOTHING that decides what runs from the web folder or the database. The GitHub address and the
# channel are in a root-owned file written by the one-time step. The only thing read from the app is which commit it is on, asked by a
# process running as the web user, and that is a hint: it is installed only if it is on the channel's own history at GitHub (first parent, so
# not a commit of a merged side branch) AND newer than what is installed. History that was rewritten, or a missing record, stops it.
#
#   sudo /usr/local/lib/rivetit/deploy/auto-refresh-tooling.sh --enable --app-dir=DIR --channel=production|beta    (once per server)
#   ... --status | --disable            (no arguments: one refresh, what the timer does)
set -euo pipefail
umask 022
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

DEST="/usr/local/lib/rivetit"
UNIT_DIR="/etc/systemd/system"
UPSTREAM="https://github.com/TheTractorHacker/RivetIT"
TEST=0
if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then
    TEST=1; DEST="${RIVETIT_TRUSTED_DIR:?}"; UNIT_DIR="${RIVETIT_UNIT_DIR:-${DEST}/units}"
fi
[[ "${EUID}" -eq 0 || "${TEST}" -eq 1 ]] || { echo "Run as root." >&2; exit 1; }
CONF="${DEST}/refresh.conf"; STATE="${DEST}/refresh.state"; STATUS="${DEST}/refresh.status"; OFF="${DEST}/refresh.off"; MIRROR="${DEST}/refresh-repo"
UNIT="rivetit-tooling-refresh"

MODE=run; APP_ARG=""; CHANNEL_ARG=""
for a in "$@"; do case "$a" in
    --enable) MODE=enable ;; --disable) MODE=disable ;; --status) MODE=status ;;
    --app-dir=*) APP_ARG="${a#*=}" ;; --channel=*) CHANNEL_ARG="${a#*=}" ;;
    -h|--help) sed -n 2,12p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;;
esac; done

if [[ "${MODE}" == "status" ]]; then
    if [[ -f "${OFF}" || ! -f "${CONF}" ]]; then echo "Automatic refresh is off."; else cat "${CONF}"; fi
    [[ ! -f "${STATE}" ]] || echo "installed=$(cat "${STATE}")"
    [[ ! -f "${STATUS}" ]] || cat "${STATUS}"
    exit 0
fi

# write_status ok|ahead|failed|off DETAIL: what Admin > Update and Backup show. "since" is kept while the same state lasts.
write_status() {
    local state="$1" detail="$2" since now
    now="$(date +%s)"; since="${now}"
    if [[ -f "${STATUS}" && "$(sed -n 's/^state=//p' "${STATUS}")" == "${state}" ]]; then since="$(sed -n 's/^since=//p' "${STATUS}")"; fi
    printf 'state=%s\nsince=%s\nchecked=%s\ndetail=%s\n' "${state}" "${since:-${now}}" "${now}" "${detail//$'\n'/ }" > "${STATUS}.new"
    chmod 0644 "${STATUS}.new"; mv -f "${STATUS}.new" "${STATUS}"
}
refuse() { write_status failed "$1"; echo "Not refreshed: $1" >&2; exit 1; }

if [[ "${MODE}" == "disable" ]]; then
    install -d -m 0755 "${DEST}"
    : > "${OFF}"
    [[ "${TEST}" -eq 1 ]] || systemctl disable --now "${UNIT}.timer" 2>/dev/null || true
    write_status off "switched off on the server"
    echo "Automatic refresh of the root-owned tools is off. --enable switches it on again."
    exit 0
fi

if [[ "${MODE}" == "enable" ]]; then
    [[ "${APP_ARG}" == /* && -d "${APP_ARG}/.git" && "${APP_ARG}" != *$'\n'* ]] || { echo "--enable needs --app-dir=<the app folder, a git checkout>" >&2; exit 2; }
    [[ "${CHANNEL_ARG}" == "production" || "${CHANNEL_ARG}" == "beta" ]] || { echo "--enable needs --channel=production or --channel=beta" >&2; exit 2; }
    install -d -m 0755 "${DEST}"
    printf 'app_dir=%s\nchannel=%s\nupstream=%s\n' "${APP_ARG}" "${CHANNEL_ARG}" "${UPSTREAM}" > "${CONF}"
    chmod 0644 "${CONF}"
    # --enable starts over: no record of an installed version, no old status.
    : > "${STATE}"; : > "${STATUS}"
    if [[ -f "${OFF}" ]]; then mv -f "${OFF}" "${OFF}.was"; fi
fi

[[ -f "${CONF}" && ! -f "${OFF}" ]] || { echo "Automatic refresh is off."; exit 0; }
[[ "${TEST}" -eq 1 ]] || rivetit_path_trusted "${CONF}" >/dev/null || { echo "${CONF} is not protected by root; refusing." >&2; exit 1; }
APP="$(sed -n 's/^app_dir=//p' "${CONF}")"; CHANNEL="$(sed -n 's/^channel=//p' "${CONF}")"; URL="$(sed -n 's/^upstream=//p' "${CONF}")"
[[ "${CHANNEL}" == "production" || "${CHANNEL}" == "beta" ]] || refuse "the channel in ${CONF} is not production or beta"
[[ "${URL}" == "${UPSTREAM}" ]] || refuse "the address in ${CONF} is not ${UPSTREAM}"
INSTALLED=""; [[ ! -f "${STATE}" ]] || INSTALLED="$(cat "${STATE}")"
[[ "${MODE}" == "enable" || "${INSTALLED}" =~ ^[0-9a-f]{40}$ ]] || refuse "the record of the installed version is missing; run --enable again"

# Never while a backup or restore is using the tools.
: >> "${DEST}/tools.lock"; chmod 0644 "${DEST}/tools.lock"
exec {LOCK}<"${DEST}/tools.lock"
flock -x -n "${LOCK}" || { echo "A backup, restore or update is running; next time."; exit 0; }

# The hint. Asked as the web user: its git configuration can run commands, which therefore run as that user and never as root.
HINT="$(as_app_user "${APP}" env GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null git -c core.fsmonitor=false -c core.hooksPath=/dev/null -c safe.directory="${APP}" -C "${APP}" rev-parse HEAD 2>/dev/null | head -c 80 || true)"
[[ "${HINT}" =~ ^[0-9a-f]{40}$ ]] || refuse "could not read which version the app is on"
if [[ "${HINT}" == "${INSTALLED}" ]]; then write_status ok "up to date at ${HINT}"; exit 0; fi

WORK="$(mktemp -d "${DEST}/refresh.XXXXXX")"; chmod 700 "${WORK}"
trap 'rm -rf "${WORK:?}"' EXIT
G=(env -i "PATH=${PATH}" "HOME=${WORK}" GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0 LC_ALL=C
   git -c core.hooksPath=/dev/null -c protocol.allow=never -c protocol.https.allow=always -c transfer.fsckObjects=true -c fetch.fsckObjects=true)
# Test hook only (never as root): the fixed address is served from a local folder.
if [[ "${TEST}" -eq 1 && -n "${RIVETIT_REFRESH_TEST_REPO:-}" ]]; then
    G+=(-c protocol.file.allow=always -c "url.${RIVETIT_REFRESH_TEST_REPO}.insteadOf=${UPSTREAM}")
fi
[[ -d "${MIRROR}" ]] || "${G[@]}" init -q --bare --template= "${MIRROR}" >/dev/null 2>&1 || refuse "could not create ${MIRROR}"
"${G[@]}" --git-dir="${MIRROR}" fetch -q --no-tags --no-recurse-submodules --force "${UPSTREAM}" "refs/heads/${CHANNEL}:refs/heads/${CHANNEL}" >"${WORK}/fetch.log" 2>&1 \
    || refuse "GitHub could not be reached: $(tail -n 1 "${WORK}/fetch.log" | cut -c1-200)"

# The channel's own line of commits, newest first.
"${G[@]}" --git-dir="${MIRROR}" rev-list --first-parent "refs/heads/${CHANNEL}" > "${WORK}/line"
grep -qx -- "${HINT}" "${WORK}/line" || refuse "the app is on a version (${HINT}) that is not on the official ${CHANNEL} channel"
if [[ -n "${INSTALLED}" ]]; then
    grep -qx -- "${INSTALLED}" "${WORK}/line" || refuse "the official history was rewritten: the installed version ${INSTALLED} is not on ${CHANNEL} any more"
    if ! "${G[@]}" --git-dir="${MIRROR}" merge-base --is-ancestor "${INSTALLED}" "${HINT}" 2>/dev/null; then
        # the app was rolled back: newer tools stay, and that is no fault
        write_status ahead "the tools are newer than the app (installed ${INSTALLED})"; exit 0
    fi
fi

"${G[@]}" --git-dir="${MIRROR}" archive --format=tar -o "${WORK}/tree.tar" "${HINT}" deploy 2>/dev/null || refuse "that version has no deploy/ folder"
tar -tvf "${WORK}/tree.tar" > "${WORK}/listing"; tar -tf "${WORK}/tree.tar" > "${WORK}/names"
if grep -Eq '(^/|(^|/)\.\.(/|$))' "${WORK}/names" || grep -Eq '^[lhcbps]' "${WORK}/listing"; then refuse "that version's deploy/ holds a link or an unsafe path"; fi
mkdir "${WORK}/x" && tar -xf "${WORK}/tree.tar" --no-same-owner --no-same-permissions -C "${WORK}/x"
[[ -f "${WORK}/x/deploy/install-trusted-tooling.sh" && -f "${WORK}/x/deploy/lib/common.sh" ]] || refuse "that version's deploy/ is incomplete"
while IFS= read -r -d '' f; do
    bash -n "$f" 2>/dev/null || refuse "a script in that version does not parse: ${f#"${WORK}/x/"}"
done < <(find "${WORK}/x/deploy" -type f -name '*.sh' -print0)
if command -v php >/dev/null 2>&1; then
    while IFS= read -r -d '' f; do
        php -l "$f" >/dev/null 2>&1 || refuse "a PHP file in that version does not parse: ${f#"${WORK}/x/"}"
    done < <(find "${WORK}/x/deploy" -type f -name '*.php' -print0)
fi

# Keep the copy being replaced, then install with the new version's own installer (it swaps deploy/ with a rename).
if [[ -d "${DEST}/deploy" ]]; then
    rm -rf "${DEST:?}/deploy.previous"
    cp -a "${DEST}/deploy" "${DEST}/deploy.previous"
fi
bash "${WORK}/x/deploy/install-trusted-tooling.sh" --src="${WORK}/x/deploy" --dest="${DEST}" --app-dir="${APP}" >"${WORK}/install.log" 2>&1 \
    || refuse "installing failed: $(tail -n 1 "${WORK}/install.log" | cut -c1-200)"
printf '%s\n' "${HINT}" > "${STATE}.new"; chmod 0644 "${STATE}.new"; mv -f "${STATE}.new" "${STATE}"

# The PostgreSQL scripts: the RivetCore commit comes from composer.lock of the SAME verified commit.
core_ref="$("${G[@]}" --git-dir="${MIRROR}" show "${HINT}:composer.lock" 2>/dev/null | python3 -I -c 'import json,sys
for p in json.load(sys.stdin)["packages"]:
    if p["name"] == "rivet/rivet-core": print(p["source"]["reference"])' 2>/dev/null || true)"
note=""
if [[ "${TEST}" -eq 0 && "${core_ref}" =~ ^[0-9a-f]{40}$ ]]; then
    bash "${DEST}/deploy/install-trusted-tooling.sh" --dest="${DEST}" --app-dir="${APP}" --rmm-from-ref="${core_ref}" --yes >"${WORK}/rmm.log" 2>&1 \
        || note="; the PostgreSQL scripts could not be fetched: $(tail -n 1 "${WORK}/rmm.log" | cut -c1-160)"
fi
[[ "${TEST}" -eq 1 ]] || bash "${DEST}/deploy/install-trusted-tooling.sh" --dest="${DEST}" --units-only >/dev/null 2>&1 || true

if [[ "${MODE}" == "enable" ]]; then
    install -d -m 0755 "${UNIT_DIR}"
    printf '[Unit]\nDescription=RivetIT: keep the root-owned tools in step with the app\nWants=network-online.target\nAfter=network-online.target\n\n[Service]\nType=oneshot\nExecStart=/usr/bin/env bash %s/deploy/auto-refresh-tooling.sh\n' "${DEST}" > "${UNIT_DIR}/${UNIT}.service"
    printf '[Unit]\nDescription=RivetIT: keep the root-owned tools in step with the app\n\n[Timer]\nOnBootSec=5min\nOnUnitActiveSec=15min\nRandomizedDelaySec=2min\n\n[Install]\nWantedBy=timers.target\n' > "${UNIT_DIR}/${UNIT}.timer"
    chmod 0644 "${UNIT_DIR}/${UNIT}.service" "${UNIT_DIR}/${UNIT}.timer"
    if [[ "${TEST}" -eq 0 ]]; then systemctl daemon-reload; systemctl enable --now "${UNIT}.timer"; fi
    echo "Automatic refresh is on for the ${CHANNEL} channel."
fi
if [[ -n "${note}" ]]; then write_status failed "tools refreshed to ${HINT}${note}"; else write_status ok "up to date at ${HINT}"; fi
command -v logger >/dev/null 2>&1 && logger -t rivetit-deploy -- "root-owned tools refreshed to ${HINT} (${CHANNEL})${note}" || true
echo "Refreshed the root-owned tools to ${HINT}."
