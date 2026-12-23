#!/usr/bin/env bash
# Keeps the root-owned copy of deploy/ in step with the app, so an update in the browser needs no command on the server.
#
# This runs as root from a timer, so it takes NOTHING that decides what runs from the web folder or the database. The GitHub address and the
# channel are in a root-owned file written by the one-time step. The only thing read from the app is which commit it is on, asked by a
# process running as the web user, and that is a hint: it is installed only if it is on the channel's own line of commits at GitHub (first
# parent, so not a commit of a merged side branch) AND it contains what is installed. A rewritten history or a missing record stops it.
#
#   sudo /usr/local/lib/rivetit/deploy/auto-refresh-tooling.sh --enable --app-dir=DIR --channel=production|beta    (once per server)
#   ... --status | --disable            (no arguments: one refresh, what the timer does)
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
UPSTREAM="https://github.com/TheTractorHacker/RivetIT"
TEST=0
if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then
    TEST=1; DEST="${RIVETIT_TRUSTED_DIR:?}"; UNIT_DIR="${RIVETIT_UNIT_DIR:-${DEST}/units}"
fi
[[ "${EUID}" -eq 0 || "${TEST}" -eq 1 ]] || { echo "Run as root." >&2; exit 1; }
CONF="${DEST}/refresh.conf"; STATE="${DEST}/refresh.state"; STATUS="${DEST}/refresh.status"; OFF="${DEST}/refresh.off"
SWAP_WAIT=60; ENABLE_WAIT=900; [[ "${TEST}" -eq 0 ]] || { SWAP_WAIT=1; ENABLE_WAIT=2; }
CORE="${DEST}/refresh.core"; DONE="${DEST}/refresh.done"; MIRROR="${DEST}/refresh-repo"; FILES="${DEST}/refresh.files"
UNIT="rivetit-tooling-refresh"

MODE=run; APP_ARG=""; CHANNEL_ARG=""; ACCEPT_APP=0
for a in "$@"; do case "$a" in
    --enable) MODE=enable ;; --disable) MODE=disable ;; --status) MODE=status ;;
    --app-dir=*) APP_ARG="${a#*=}" ;; --channel=*) CHANNEL_ARG="${a#*=}" ;;
    --accept-app-version) ACCEPT_APP=1 ;;   # for install.sh, on the copy root has just downloaded
    -h|--help) sed -n 2,12p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;;
esac; done

# incomplete <commit>: is a file missing that this version brings along? The list is written from the commit at install time; a list made
# for another version or by a refresher that knew other sources does not count. Older refreshers wrote none and could leave files out.
incomplete() {
    local f
    [[ -f "${FILES}" && "$(head -n 1 "${FILES}")" == "$1 ${RIVETIT_TOOL_SOURCES[*]}" ]] || return 0
    while IFS= read -r f; do [[ -f "${DEST}/${f}" ]] || return 0; done < <(tail -n +2 "${FILES}")
    return 1
}

if [[ "${MODE}" == "status" ]]; then
    if [[ -f "${OFF}" || ! -f "${CONF}" ]]; then echo "Automatic refresh is off."; else cat "${CONF}"; fi
    [[ ! -f "${STATE}" ]] || echo "installed=$(cat "${STATE}")"
    if [[ -f "${STATE}" && -f "${CONF}" && ! -f "${OFF}" ]] && incomplete "$(cat "${STATE}")"; then
        echo "state=incomplete"; [[ ! -f "${STATUS}" ]] || grep -v '^state=' "${STATUS}"
    else
        [[ ! -f "${STATUS}" ]] || cat "${STATUS}"
    fi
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
record() { printf '%s\n' "$2" > "$1.new"; chmod 0644 "$1.new"; mv -f "$1.new" "$1"; }
# "ok" only when what keeps it that way is really there.
ok_status() {
    if [[ -f "${DEST}/deploy/auto-refresh-tooling.sh" && -f "${UNIT_DIR}/${UNIT}.timer" ]]; then write_status ok "up to date at ${INSTALLED}"
    else write_status failed "the refresher or its timer is missing; run --enable again"; fi
}
# Runs a command as the web user with a time limit held by root (its git or PHP configuration can make it hang), without the lock handles.
# Output goes to a file, so nothing left running can keep this script waiting.
web_run() {
    local out="$1" owner; shift
    if _rivetit_is_root; then
        owner="$(rivetit_web_user "${APP}")" || return 1
        rivetit_unlocked timeout -k 5 30 runuser -u "${owner}" -- "${RIVETIT_UMASK[@]}" "$@" >"${out}" 2>/dev/null </dev/null
    else
        rivetit_unlocked timeout -k 5 30 "$@" >"${out}" 2>/dev/null </dev/null
    fi
}
# A failed --enable leaves whatever was working before exactly as it was, status included.
refuse() {
    [[ "${MODE}" == "enable" ]] || write_status failed "$1"
    echo "Not refreshed: $1" >&2
    exit 1
}

install -d -m 0755 "${DEST}"
# Both lock files are root-only: flock works on a read-only handle, so anyone who can open one could hold it and stop every backup.
lock_file() { [[ -e "$1" ]] || (umask 077; : > "$1"); chmod 0600 "$1"; }
lock_file "${DEST}/refresh.lock"; lock_file "${DEST}/tools.lock"

# One refresher at a time. tools.lock, which backups and restores wait for, is taken only around the swap, never while downloading.
exec {OWN}<"${DEST}/refresh.lock"
if [[ "${MODE}" == "run" ]]; then
    flock -x -n "${OWN}" || { echo "Another refresh is running."; exit 0; }
else
    flock -x -w 900 "${OWN}" || { echo "Another refresh did not finish in time; try again." >&2; exit 1; }
fi

if [[ "${MODE}" == "disable" ]]; then
    : > "${OFF}"
    [[ "${TEST}" -eq 1 ]] || systemctl disable --now "${UNIT}.timer" 2>/dev/null || true
    write_status off "switched off on the server"
    echo "Automatic refresh of the root-owned tools is off. --enable switches it on again."
    exit 0
fi

if [[ "${MODE}" == "enable" ]]; then
    [[ "${APP_ARG}" == /* && -d "${APP_ARG}/.git" && "${APP_ARG}" != *$'\n'* ]] || { echo "--enable needs --app-dir=<the app folder, a git checkout>" >&2; exit 2; }
    [[ "${CHANNEL_ARG}" == "production" || "${CHANNEL_ARG}" == "beta" ]] || { echo "--enable needs --channel=production or --channel=beta" >&2; exit 2; }
    APP="${APP_ARG}"; CHANNEL="${CHANNEL_ARG}"
    # A record of what is installed stays and binds --enable like the timer: the tools never go back.
    INSTALLED=""; [[ ! -f "${STATE}" ]] || INSTALLED="$(cat "${STATE}")"
    [[ "${INSTALLED}" =~ ^[0-9a-f]{40}$ ]] || INSTALLED=""
else
    [[ -f "${CONF}" && ! -f "${OFF}" ]] || { echo "Automatic refresh is off."; exit 0; }
    [[ "${TEST}" -eq 1 ]] || rivetit_path_trusted "${CONF}" >/dev/null || { echo "${CONF} is not protected by root; refusing." >&2; exit 1; }
    APP="$(sed -n 's/^app_dir=//p' "${CONF}")"; CHANNEL="$(sed -n 's/^channel=//p' "${CONF}")"
    [[ "$(sed -n 's/^upstream=//p' "${CONF}")" == "${UPSTREAM}" ]] || refuse "the address in ${CONF} is not ${UPSTREAM}"
    [[ "${CHANNEL}" == "production" || "${CHANNEL}" == "beta" ]] || refuse "the channel in ${CONF} is not production or beta"
    INSTALLED=""; [[ ! -f "${STATE}" ]] || INSTALLED="$(cat "${STATE}")"
    [[ "${INSTALLED}" =~ ^[0-9a-f]{40}$ ]] || refuse "the record of the installed version is missing; run --enable again"
fi

WORK="$(mktemp -d "${DEST}/refresh.XXXXXX")"; chmod 700 "${WORK}"
DIRTY=0; COMMITTED=0; had_copy=0; had_timer=0; HELD=0
# A failed --enable leaves tools, records, settings and units exactly as they were.
saved=("${STATE}" "${CORE}" "${DONE}" "${FILES}" "${CONF}" "${STATUS}" "${OFF}" "${UNIT_DIR}/${UNIT}.service" "${UNIT_DIR}/${UNIT}.timer")
rollback() {
    local i f r
    # Never replace deploy/ while a backup or restore may be running it.
    if [[ "${HELD}" -eq 0 ]]; then
        exec {r}<"${DEST}/tools.lock"
        if ! flock -x -w "${SWAP_WAIT}" "${r}"; then
            echo "A backup or restore is running, so the newly installed tools stay. Run --enable again when it has finished." >&2
            return 0
        fi
    fi
    if [[ "${had_copy}" -eq 1 ]]; then rm -rf "${DEST:?}/deploy"; cp -a "${DEST}/deploy.previous" "${DEST}/deploy"; else rm -rf "${DEST:?}/deploy"; fi
    rm -rf "${DEST:?}/rmm" "${DEST:?}/src"
    [[ ! -d "${WORK}/before/rmm" ]] || cp -a "${WORK}/before/rmm" "${DEST}/rmm"
    [[ ! -d "${WORK}/before/src" ]] || cp -a "${WORK}/before/src" "${DEST}/src"
    for i in "${!saved[@]}"; do
        f="${saved[$i]}"
        if [[ -f "${WORK}/before/${i}" ]]; then cp -a "${WORK}/before/${i}" "${f}"; else rm -f -- "${f:?}"; fi
    done
    if [[ "${TEST}" -eq 0 ]]; then
        [[ "${had_timer}" -eq 1 ]] || systemctl disable --now "${UNIT}.timer" >/dev/null 2>&1 || true
        systemctl daemon-reload || true
    fi
    echo "Nothing was changed: the previous tools and settings are back." >&2
}
finish() {
    local rc=$?
    if [[ "${MODE}" == "enable" && "${DIRTY}" -eq 1 && "${COMMITTED}" -eq 0 ]]; then rollback || true; fi
    rm -rf "${WORK:?}"
    exit "${rc}"
}
trap finish EXIT

# The hint. Asked as the web user: its git configuration can run commands, which therefore run as that user and never as root.
web_run "${WORK}/hint" env GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null git -c core.fsmonitor=false -c core.hooksPath=/dev/null -c safe.directory="${APP}" -C "${APP}" rev-parse HEAD || true
HINT="$(head -c 80 "${WORK}/hint" 2>/dev/null | head -n 1)"
[[ "${HINT}" =~ ^[0-9a-f]{40}$ ]] || refuse "could not read which version the app is on"

G=(env -i "PATH=${PATH}" "HOME=${WORK}" GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0 LC_ALL=C
   git -c core.hooksPath=/dev/null -c protocol.allow=never -c protocol.https.allow=always -c transfer.fsckObjects=true -c fetch.fsckObjects=true
   -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=60
   -c gc.autoDetach=false -c maintenance.autoDetach=false)   # git's housekeeping must not live on with the refresh lock
# Test hook only (never as root): the fixed address is served from a local folder.
if [[ "${TEST}" -eq 1 && -n "${RIVETIT_REFRESH_TEST_REPO:-}" ]]; then
    G+=(-c protocol.file.allow=always -c "url.${RIVETIT_REFRESH_TEST_REPO}.insteadOf=${UPSTREAM}")
fi

# (a copy installed by an older refresher has no src/Ops yet: fetch once more)
if [[ "${MODE}" == "enable" || "${HINT}" != "${INSTALLED}" ]] || incomplete "${INSTALLED}"; then
    [[ -d "${MIRROR}" ]] || "${G[@]}" init -q --bare --template= "${MIRROR}" >/dev/null 2>&1 || refuse "could not create ${MIRROR}"
    timeout 900 "${G[@]}" --git-dir="${MIRROR}" fetch -q --no-tags --no-recurse-submodules --force "${UPSTREAM}" "refs/heads/${CHANNEL}:refs/heads/${CHANNEL}" >"${WORK}/fetch.log" 2>&1 \
        || refuse "GitHub could not be reached: $(tail -n 1 "${WORK}/fetch.log" | cut -c1-200)"

    # The app's commit must be on the channel's own line. What is installed only has to be part of the channel: a head that was once the
    # channel's can end up off that line when the channel is merged the other way round.
    "${G[@]}" --git-dir="${MIRROR}" rev-list --first-parent "refs/heads/${CHANNEL}" > "${WORK}/line"
    grep -qx -- "${HINT}" "${WORK}/line" || refuse "the app is on a version (${HINT}) that is not on the official ${CHANNEL} channel"
    contains() { "${G[@]}" --git-dir="${MIRROR}" merge-base --is-ancestor "$1" "$2" 2>/dev/null; }
    if [[ -n "${INSTALLED}" ]]; then
        contains "${INSTALLED}" "refs/heads/${CHANNEL}" || refuse "the official history was rewritten: the installed version ${INSTALLED} is not part of ${CHANNEL} any more (to start over, delete ${STATE} and run --enable)"
        if ! contains "${INSTALLED}" "${HINT}"; then
            [[ "${MODE}" != "enable" ]] || refuse "the app is on an older version (${HINT}) than the tools installed (${INSTALLED}); update the app first"
            # the app was rolled back: newer tools stay, and that is no fault
            if ! incomplete "${INSTALLED}"; then write_status ahead "the tools are newer than the app (installed ${INSTALLED})"; exit 0; fi
            HINT="${INSTALLED}"   # complete the newer tools; they never go back
        fi
    fi

    extra=(); for x in "${RIVETIT_TOOL_SOURCES[@]}"; do ! "${G[@]}" --git-dir="${MIRROR}" cat-file -e "${HINT}:${x}" 2>/dev/null || extra+=("${x}"); done
    "${G[@]}" --git-dir="${MIRROR}" archive --format=tar -o "${WORK}/tree.tar" "${HINT}" deploy ${extra[@]+"${extra[@]}"} 2>/dev/null || refuse "that version has no deploy/ folder"
    tar -tvf "${WORK}/tree.tar" > "${WORK}/listing"; tar -tf "${WORK}/tree.tar" > "${WORK}/names"
    if grep -Eq '(^/|(^|/)\.\.(/|$))' "${WORK}/names" || grep -Eq '^[lhcbps]' "${WORK}/listing"; then refuse "that version's deploy/ holds a link or an unsafe path"; fi
    mkdir "${WORK}/x" && tar -xf "${WORK}/tree.tar" --no-same-owner --no-same-permissions -C "${WORK}/x"
    [[ -f "${WORK}/x/deploy/install-trusted-tooling.sh" && -f "${WORK}/x/deploy/lib/common.sh" ]] || refuse "that version's deploy/ is incomplete"
    [[ -f "${WORK}/x/deploy/auto-refresh-tooling.sh" ]] || refuse "that version is from before the automatic refresh; it is never installed by it"
    while IFS= read -r -d '' f; do
        bash -n "$f" 2>/dev/null || refuse "a script in that version does not parse: ${f#"${WORK}/x/"}"
    done < <(find "${WORK}/x/deploy" -type f -name '*.sh' -print0)
    if command -v php >/dev/null 2>&1; then
        while IFS= read -r -d '' f; do
            php -l "$f" >/dev/null 2>&1 || refuse "a PHP file in that version does not parse: ${f#"${WORK}/x/"}"
        done < <(find "${WORK}/x/deploy" -type f -name '*.php' -print0)
    fi
    if [[ "${MODE}" == "enable" ]]; then
        behind="$("${G[@]}" --git-dir="${MIRROR}" rev-list --first-parent --count "${HINT}..refs/heads/${CHANNEL}")"
        echo "The app is on: $("${G[@]}" --git-dir="${MIRROR}" log -1 --format='%H, %cd, %s' --date=short "${HINT}")"
        echo "It is ${behind} version(s) behind the newest on ${CHANNEL}."
        # With no record yet, the web user's word decides which version root gets first: an old one is for a person to accept.
        if [[ -z "${INSTALLED}" && "${behind}" != "0" && "${ACCEPT_APP}" -eq 0 ]]; then
            [[ -t 0 ]] || refuse "the app is not on the newest version of ${CHANNEL}; update the app first, or run this in a terminal to confirm"
            read -r -p "Install the tools of this older version? [y/N] " answer
            [[ "${answer}" == [yY]* ]] || refuse "not confirmed"
        fi
    fi

    # The swap, and only the swap, keeps backups and restores out.
    exec {TOOLS}<"${DEST}/tools.lock"
    if [[ "${MODE}" == "run" ]]; then
        flock -x -w "${SWAP_WAIT}" "${TOOLS}" || { echo "A backup, restore or update is running; next time."; exit 0; }
    else
        flock -x -w "${ENABLE_WAIT}" "${TOOLS}" || refuse "a backup or restore kept running; try again later"
    fi
    HELD=1
    mkdir "${WORK}/before"
    for i in "${!saved[@]}"; do [[ ! -f "${saved[$i]}" ]] || cp -a "${saved[$i]}" "${WORK}/before/${i}"; done
    [[ ! -d "${DEST}/rmm" ]] || cp -a "${DEST}/rmm" "${WORK}/before/rmm"
    [[ ! -d "${DEST}/src" ]] || cp -a "${DEST}/src" "${WORK}/before/src"
    [[ "${TEST}" -eq 1 ]] || ! systemctl is-enabled "${UNIT}.timer" >/dev/null 2>&1 || had_timer=1
    # Keep the copy being replaced, then install with the new version's own installer (it swaps deploy/ with a rename).
    if [[ -d "${DEST}/deploy" ]]; then
        had_copy=1
        rm -rf "${DEST:?}/deploy.previous"
        cp -a "${DEST}/deploy" "${DEST}/deploy.previous"
    fi
    DIRTY=1
    if ! bash "${WORK}/x/deploy/install-trusted-tooling.sh" --src="${WORK}/x/deploy" --dest="${DEST}" --app-dir="${APP}" >"${WORK}/install.log" 2>&1; then
        if [[ "${had_copy}" -eq 1 ]]; then
            rm -rf "${DEST:?}/deploy"
            cp -a "${DEST}/deploy.previous" "${DEST}/deploy"
        fi
        [[ -z "${INSTALLED}" ]] || record "${STATE}" "${INSTALLED}"
        refuse "installing failed, the previous tools are back: $(tail -n 1 "${WORK}/install.log" | cut -c1-200)"
    fi
    # Which RivetCore the PostgreSQL scripts come from: composer.lock of the SAME verified commit.
    core_ref="$("${G[@]}" --git-dir="${MIRROR}" show "${HINT}:composer.lock" 2>/dev/null | python3 -I -c 'import json,sys
for p in json.load(sys.stdin)["packages"]:
    if p["name"] == "rivet/rivet-core": print(p["source"]["reference"])' 2>/dev/null || true)"
    record "${CORE}" "${core_ref}"
    { printf '%s %s\n' "${HINT}" "${RIVETIT_TOOL_SOURCES[*]}"
      (cd "${WORK}/x" && find deploy -type f ! -path 'deploy/stress/*' ! -name '*.md')
      printf '%s\n' ${extra[@]+"${extra[@]}"} | sed '/^$/d'; } > "${WORK}/files"
    record "${FILES}" "$(cat "${WORK}/files")"
    record "${STATE}" "${HINT}"
    record "${DONE}" ""
    INSTALLED="${HINT}"
    if incomplete "${INSTALLED}"; then
        [[ "${MODE}" == "enable" ]] || write_status incomplete "files of ${INSTALLED} are missing from ${DEST}"
        echo "Not finished: files of ${INSTALLED} are missing from ${DEST}." >&2; exit 1
    fi
    flock -u "${TOOLS}"; HELD=0

    if [[ "${MODE}" == "enable" ]]; then
        printf 'app_dir=%s\nchannel=%s\nupstream=%s\n' "${APP}" "${CHANNEL}" "${UPSTREAM}" > "${CONF}"
        chmod 0644 "${CONF}"
        if [[ -f "${OFF}" ]]; then mv -f "${OFF}" "${OFF}.was"; fi
        install -d -m 0755 "${UNIT_DIR}"
        printf '[Unit]\nDescription=RivetIT: keep the root-owned tools in step with the app\nWants=network-online.target\nAfter=network-online.target\n\n[Service]\nType=oneshot\nTimeoutStartSec=1800\nExecStart=/usr/bin/env bash %s/deploy/auto-refresh-tooling.sh\n' "${DEST}" > "${UNIT_DIR}/${UNIT}.service"
        printf '[Unit]\nDescription=RivetIT: keep the root-owned tools in step with the app\n\n[Timer]\nOnBootSec=5min\nOnUnitActiveSec=15min\nRandomizedDelaySec=2min\n\n[Install]\nWantedBy=timers.target\n' > "${UNIT_DIR}/${UNIT}.timer"
        chmod 0644 "${UNIT_DIR}/${UNIT}.service" "${UNIT_DIR}/${UNIT}.timer"
        if [[ "${TEST}" -eq 0 ]]; then systemctl daemon-reload; systemctl enable --now "${UNIT}.timer"; fi
    fi
    command -v logger >/dev/null 2>&1 && logger -t rivetit-deploy -- "root-owned tools refreshed to ${HINT} (${CHANNEL})" || true
    echo "Refreshed the root-owned tools to ${HINT}."
fi

# What follows the swap (backup unit settings, PostgreSQL scripts) is recorded on its own and tried again until it works.
if [[ -f "${DONE}" && "$(cat "${DONE}")" == "${INSTALLED}" ]]; then ok_status; COMMITTED=1; exit 0; fi
exec {TOOLS2}<"${DEST}/tools.lock"
# The timer can come back to these steps; --enable cannot exit as done without them.
if [[ "${MODE}" == "enable" ]]; then
    flock -x -w "${ENABLE_WAIT}" "${TOOLS2}" || refuse "a backup or restore kept running; try again later"
else
    flock -x -w "${SWAP_WAIT}" "${TOOLS2}" || { echo "A backup, restore or update is running; the remaining steps come next time."; exit 0; }
fi
HELD=1
problem=""
core_ref="$(cat "${CORE}" 2>/dev/null || true)"
if [[ "${TEST}" -eq 1 ]]; then
    "${RIVETIT_REFRESH_TEST_POST:-true}" || problem="the PostgreSQL scripts could not be fetched"
else
    bash "${DEST}/deploy/install-trusted-tooling.sh" --dest="${DEST}" --units-only >"${WORK}/units.log" 2>&1 \
        || problem="the backup timer settings could not be written: $(tail -n 1 "${WORK}/units.log" | cut -c1-160)"
    # PostgreSQL scripts only where they are used (or were installed before): elsewhere a failed download would be a warning about nothing.
    needs_rmm=1
    if [[ ! -d "${DEST}/rmm" ]] && web_run "${WORK}/pg" php "${DEST}/deploy/lib/pg_dump_env.php" "${APP}" && [[ ! -s "${WORK}/pg" ]]; then needs_rmm=0; fi
    : >"${WORK}/pg"   # it can hold the database password
    if [[ "${needs_rmm}" -eq 1 && "${core_ref}" =~ ^[0-9a-f]{40}$ ]]; then
        GIT_HTTP_LOW_SPEED_LIMIT=1000 GIT_HTTP_LOW_SPEED_TIME=60 timeout 300 bash "${DEST}/deploy/install-trusted-tooling.sh" --dest="${DEST}" --app-dir="${APP}" --rmm-from-ref="${core_ref}" --yes >"${WORK}/rmm.log" 2>&1 \
            || problem="the PostgreSQL scripts could not be fetched: $(tail -n 1 "${WORK}/rmm.log" | cut -c1-160)"
    fi
fi
if [[ -n "${problem}" ]]; then
    [[ "${MODE}" == "enable" ]] || write_status failed "tools refreshed to ${INSTALLED}, but ${problem}"
    echo "Not finished: ${problem}" >&2
    exit 1
fi
record "${DONE}" "${INSTALLED}"
ok_status
COMMITTED=1
[[ "${MODE}" != "enable" ]] || echo "Automatic refresh is on for the ${CHANNEL} channel."
