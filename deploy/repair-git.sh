#!/usr/bin/env bash
# Replaces an app's .git with a clean copy from the official repository, when Update App or update.sh refuses it.
#
# A .git that another account could write is never adopted as it is: changing its owner would make anything planted in it (hooks, settings,
# commits) look trusted. Instead the official repository is fetched into a root-only folder, the installed version is checked to be part of
# the channel there, and a new .git is made from that alone. Nothing of the old settings or hooks is taken over. The old folder is kept, outside
# the web folder, and what was different in it is listed. The app's files are not touched. If anything fails, nothing is changed.
#
#   sudo deploy/repair-git.sh --app-dir=DIR [--channel=production|beta] [--keep-dir=DIR]
set -euo pipefail
umask 022
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"

UPSTREAM="https://github.com/TheTractorHacker/RivetIT"
KEEP="/var/backups/rivetit"
TEST=0
if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then TEST=1; fi
[[ "${EUID}" -eq 0 || "${TEST}" -eq 1 ]] || { echo "Run as root." >&2; exit 1; }

APP=""; CHANNEL=""
for a in "$@"; do case "$a" in
    --app-dir=*) APP="${a#*=}" ;; --channel=*) CHANNEL="${a#*=}" ;; --keep-dir=*) KEEP="${a#*=}" ;;
    -h|--help) sed -n 2,10p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;;
esac; done
APP="${APP%/}"
stop() { echo "Nothing was changed: $1" >&2; exit 1; }
[[ "${APP}" == /* && -d "${APP}" && ! -L "${APP}" && -f "${APP}/scripts/update_cli.php" ]] || stop "--app-dir must be the RivetIT app folder."
[[ -e "${APP}/.git" || -L "${APP}/.git" ]] || stop "${APP} has no .git."

# The account the app's files belong to afterwards: the recorded web user, never the owner of a file in the web folder.
if [[ "${TEST}" -eq 1 ]]; then OWNER="$(id -un)"; else OWNER="$(rivetit_web_user "${APP}")" || stop "no web user is recorded."; fi

# The work folder is beside the app: on the same disk, so the swap is two renames, and in a folder only root (or in a test, this user) can
# change, so nobody can put something else where the new .git is taken from.
PARENT="$(dirname -- "${APP}")"
me=0; [[ "${TEST}" -eq 0 ]] || me="${EUID}"
[[ "$(stat -c '%u' -- "${PARENT}")" == "${me}" ]] && (( (8#$(stat -c '%a' -- "${PARENT}") & 022) == 0 )) \
    || stop "the folder ${PARENT} must belong to root and not be writable by group or others."
WORK="$(mktemp -d "${PARENT}/.rivetit-repair.XXXXXX")"; chmod 700 "${WORK}"
# Stopped between the two renames, the old .git goes back. The work folder is removed only when the old one is not in it any more.
swapping=0
finish() {
    if [[ "${swapping}" -eq 1 && ! -e "${APP}/.git" && -d "${WORK}/old-git" ]]; then mv -T -- "${WORK}/old-git" "${APP}/.git" || true; fi
    if [[ -e "${WORK}/old-git" ]]; then echo "The old .git is still in ${WORK}/old-git." >&2; else rm -rf "${WORK:?}"; fi
}
trap finish EXIT
trap 'exit 1' INT TERM HUP
G=(env -i "PATH=${PATH}" "HOME=${WORK}" GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0 LC_ALL=C
   git -c core.hooksPath=/dev/null -c core.fsmonitor=false -c protocol.allow=never -c protocol.https.allow=always
   -c transfer.fsckObjects=true -c fetch.fsckObjects=true -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=60)
# Test hook only (never as root): the fixed address is served from a local folder.
if [[ "${TEST}" -eq 1 && -n "${RIVETIT_REPAIR_TEST_REPO:-}" ]]; then
    G+=(-c protocol.file.allow=always -c "url.${RIVETIT_REPAIR_TEST_REPO}.insteadOf=${UPSTREAM}")
fi

# The old .git is only read, as data: no git command runs inside it.
plain() { [[ -f "$1" && ! -L "$1" ]] && head -c "${2:-4096}" -- "$1" 2>/dev/null || true; }
head_line="$(plain "${APP}/.git/HEAD" 200 | head -n 1)"
ref=""; installed=""
if [[ "${head_line}" =~ ^ref:\ (refs/heads/[A-Za-z0-9._/-]+)$ && "${head_line}" != *..* ]]; then
    ref="${BASH_REMATCH[1]}"
    installed="$(plain "${APP}/.git/${ref}" 100 | head -n 1)"
    [[ -n "${installed}" ]] || installed="$(plain "${APP}/.git/packed-refs" 1000000 | awk -v r="${ref}" '$2==r{print $1; exit}')"
else
    installed="${head_line}"
fi
[[ "${installed}" =~ ^[0-9a-f]{40}$ ]] || stop "the installed version cannot be read from ${APP}/.git."
if [[ -z "${CHANNEL}" ]]; then
    case "${ref}" in refs/heads/beta) CHANNEL=beta ;; refs/heads/production) CHANNEL=production ;; *) stop "say which channel this server follows: --channel=production or --channel=beta." ;; esac
fi
[[ "${CHANNEL}" == "production" || "${CHANNEL}" == "beta" ]] || stop "--channel must be production or beta."

"${G[@]}" clone -q --no-checkout --template= --branch "${CHANNEL}" "${UPSTREAM}" "${WORK}/new" >"${WORK}/fetch.log" 2>&1 \
    || stop "the official repository could not be fetched: $(tail -n 1 "${WORK}/fetch.log" | cut -c1-200)"
new() { "${G[@]}" --git-dir="${WORK}/new/.git" "$@"; }
official() { new merge-base --is-ancestor "$1" "refs/remotes/origin/${CHANNEL}" 2>/dev/null; }
official "${installed}" || stop "the installed version ${installed} is not part of the official ${CHANNEL} channel. Put the code back from a clean download."

new update-ref "refs/heads/${CHANNEL}" "${installed}"
new symbolic-ref HEAD "refs/heads/${CHANNEL}"
new read-tree "${installed}"   # the index from the commit alone: the app's files are not read

# What the old one had that the new one does not: for the administrator, names quoted.
report="${WORK}/differences"; : >"${report}"
cfg="${APP}/.git/config"
if [[ -f "${cfg}" && ! -L "${cfg}" ]]; then
    env -i "PATH=${PATH}" "HOME=${WORK}" GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null git config --no-includes --file "${cfg}" --name-only --list 2>/dev/null \
        | grep -vE '^(core\.(repositoryformatversion|filemode|bare|logallrefupdates|ignorecase|precomposeunicode|sharedrepository)|remote\.origin\.(url|fetch)|branch\.(production|beta)\.(remote|merge))$' \
        | sort -u | while IFS= read -r k; do printf 'setting: %q\n' "$k"; done >>"${report}" || true
fi
if [[ -d "${APP}/.git/hooks" && ! -L "${APP}/.git/hooks" ]]; then
    find "${APP}/.git/hooks" -mindepth 1 -maxdepth 1 ! -name '*.sample' -printf '%f\0' 2>/dev/null | while IFS= read -r -d '' h; do printf 'hook: %q\n' "$h"; done >>"${report}" || true
fi
{
    if [[ -d "${APP}/.git/refs/heads" && ! -L "${APP}/.git/refs/heads" ]]; then
        find "${APP}/.git/refs/heads" -type f -printf '%P\0' 2>/dev/null | while IFS= read -r -d '' b; do printf '%s %q\n' "$(plain "${APP}/.git/refs/heads/$b" 100 | head -n 1)" "$b"; done
    fi
    plain "${APP}/.git/packed-refs" 1000000 | awk '$2 ~ /^refs\/heads\// { sub("refs/heads/","",$2); print $1, $2 }'
} | sort -u -k2 | while read -r sha name; do
    [[ "${sha}" =~ ^[0-9a-f]{40}$ ]] || continue
    official "${sha}" || printf 'local branch with commits that are not in the official repository: %q (%s)\n' "${name}" "${sha}"
done >>"${report}" || true

# The new folder gets its owner while only root can reach it, then takes the old one's place.
"${G[@]}" --git-dir="${WORK}/new/.git" config core.logallrefupdates true
chmod -R go-w "${WORK}/new/.git"
[[ "${TEST}" -eq 1 ]] || chown -R -h "${OWNER}:${OWNER}" "${WORK}/new/.git"
swapping=1
mv -T -- "${APP}/.git" "${WORK}/old-git"
[[ "${TEST}" -eq 0 || -z "${RIVETIT_REPAIR_TEST_ABORT:-}" ]] || kill -TERM $$   # test hook: stopped between the renames
mv -T -- "${WORK}/new/.git" "${APP}/.git" || stop "the new .git could not be put in place."
swapping=0
echo "${APP}/.git is a clean copy of the official ${CHANNEL} channel at ${installed}, owned by ${OWNER}."
if [[ -s "${report}" ]]; then
    echo "The old one had these, which were NOT taken over:"; sed 's/^/  /' "${report}"
fi

# The old one is kept outside the web folder; the five newest are.
old="${KEEP}/git-before-repair-$(date +%Y%m%d-%H%M%S)-$$"
if install -d -m 0700 "${KEEP}" && cp -a -- "${WORK}/old-git" "${old}"; then
    rm -rf "${WORK:?}/old-git"
    echo "The old one is kept in ${old} (do not run git inside it)."
    find "${KEEP}" -maxdepth 1 -type d -name 'git-before-repair-*' -printf '%f\n' | sort -r | tail -n +6 | while IFS= read -r name; do
        rm -rf "${KEEP:?}/${name:?}"
        echo "Removed the oldest kept copy, ${name}."
    done
else
    [[ -e "${old}" ]] && rm -rf "${old:?}"
    echo "WARNING: the old one could not be copied to ${KEEP} (is the disk full?); it stays in ${WORK}/old-git." >&2
fi
