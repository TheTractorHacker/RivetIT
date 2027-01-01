#!/usr/bin/env bash
# RivetIT: install a root-owned copy of the privileged deploy tooling (IT-DS-28).
#
# backup.sh, restore*.sh, restore_drill.sh and update.sh run as root. Run from the application tree (owned by the web user) they
# execute code the web user can rewrite. This copies deploy/ to /usr/local/lib/rivetit/deploy as root:root, read-only for everyone
# else; run the tools (and point the systemd units) from there. Re-run after every update of deploy/ (update.sh does).
#
# It also installs, next to deploy/, the things root must run but that live in the application tree:
#   <dest>/rmm/rmm-postgres-backup.sh and rmm-postgres-restore.sh  (copied from vendor/rivet/rivet-core/scripts; root never runs the
#   vendor copy). The PHP helpers root runs (lib/safe_zip_extract.php, lib/backup_integrity_verify.php) ship inside deploy/ and have no
#   requires into the app tree; the ones that DO load app code (admin_auth_check.php, restore_drill's cron/restore_drill.php) are run
#   as the web user instead, never as root. The copy is taken at install time: install or re-run it only from a tree you trust.
#
# ("$d" = a fresh download made by root: docs/DEPLOYMENT.md, "Running the server tools as root")
#   bash "$d"/deploy/install-trusted-tooling.sh [--dest=/usr/local/lib/rivetit] [--web-user=NAME] [--app-dir=<app>] [--repoint-units]
#   bash "$d"/deploy/install-trusted-tooling.sh --web-user-only --web-user=NAME     (only write <dest>/web-user)
# The helper library this script sources is its own (next to it), never the one in the tree being copied. install.sh and
# full-restore-deploy.sh run it for you, from a reviewed clone, and then continue from the root-owned copy.
# The vendor RMM scripts are PINNED (IT-DS-28 residual a). The web user can rewrite vendor/, so a copy taken from it proves nothing. The
# installer therefore records the expected sha256 of each script in the root-owned <dest>/rmm/MANIFEST.sha256, taken from a source the web
# user cannot influence, and rivetit_rmm_script re-hashes the copy against that manifest before EVERY root execution (loud refusal on a mismatch).
# Choose ONE trusted source for the pins (without one, the RMM scripts are NOT installed and the PostgreSQL data store is not backed up):
#   --rmm-sha256-backup=HEX --rmm-sha256-restore=HEX  pins you computed yourself (e.g. sha256sum on a release you reviewed);
#                                                    the app tree's scripts are copied and must match, else nothing is installed.
#   --rmm-trusted-dir=DIR   a pristine scripts/ directory OUTSIDE the app tree (root-owned, not group/other-writable, e.g. a composer dist
#                           unpacked as root); the scripts are copied from there and hashed there.
#   --rmm-from-ref=<40-hex commit>  [--rmm-git-url=<https url>] [--yes]
#                           fetches exactly that commit with git (as root, into a root-owned scratch repo outside the web tree, fsck'd,
#                           `git archive`) and hashes the scripts from it. The URL and commit are NEVER taken from any file in the app tree
#                           (composer.lock is only shown as a hint): the commit is what you type, the URL must be exactly the built-in
#                           upstream https://github.com/TheTractorHacker/rivet-core or listed (one https URL per line) in the root-owned
#                           /etc/rivetit/rmm-git-urls. https only. The two values are printed back and, on a terminal, confirmed (--yes skips).
# Re-running with none of these keeps an already-installed, still-verifying rmm/ copy unchanged (update.sh does that); after a rivet-core
# upgrade re-run with --rmm-from-ref=<commit> (or new pins) to refresh it.
#
#   bash "$d"/deploy/install-trusted-tooling.sh [--dest=/usr/local/lib/rivetit] [--rmm-from-ref=<commit> | --rmm-trusted-dir=DIR | --rmm-sha256-backup=HEX --rmm-sha256-restore=HEX]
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
DEST="/usr/local/lib/rivetit"
REPOINT=0
UNITS_ONLY=0
SRC_ARG=""
WEB_USER_ARG=""
FIX_GIT=0
WEB_ONLY=0
APP_ARG=""
RMM_PIN_BACKUP=""; RMM_PIN_RESTORE=""; RMM_TRUSTED_DIR=""; RMM_FROM_REF=""; RMM_GIT_URL=""; ASSUME_YES=0
UNIT_DIR="${RIVETIT_UNIT_DIR:-/etc/systemd/system}"
for a in "$@"; do case "$a" in --dest=*) DEST="${a#*=}" ;; --repoint-units) REPOINT=1 ;; --units-only) UNITS_ONLY=1 ;; --src=*) SRC_ARG="${a#*=}" ;; --web-user=*) WEB_USER_ARG="${a#*=}" ;; --fix-git-perms) FIX_GIT=1 ;; --web-user-only) WEB_ONLY=1 ;; --app-dir=*) APP_ARG="${a#*=}" ;; --rmm-sha256-backup=*) RMM_PIN_BACKUP="${a#*=}" ;; --rmm-sha256-restore=*) RMM_PIN_RESTORE="${a#*=}" ;; --rmm-trusted-dir=*) RMM_TRUSTED_DIR="${a#*=}" ;; --rmm-from-ref=*) RMM_FROM_REF="${a#*=}" ;; --rmm-git-url=*) RMM_GIT_URL="${a#*=}" ;; --yes) ASSUME_YES=1 ;; -h|--help) sed -n 2,40p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;; esac; done
[[ "${EUID}" -eq 0 || "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" ]] || { echo "Run as root." >&2; exit 1; }
# Test hook only (non-root run with RIVETIT_TRUST_TEST_NONROOT=1): the default destination can be redirected.
[[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_TRUSTED_DIR:-}" && "${DEST}" == "/usr/local/lib/rivetit" ]] && DEST="${RIVETIT_TRUSTED_DIR}"
# --fix-git-perms was removed: a .git that another account could write is not repaired in place. Nothing is sourced or changed.
if [[ "${FIX_GIT}" -eq 1 ]]; then
    echo "--fix-git-perms no longer changes anything. See docs/DEPLOYMENT.md, \"When an update refuses the .git folder\"." >&2
    exit 1
fi
SRC="$(cd "${SRC_ARG:-$(dirname "${BASH_SOURCE[0]}")}" && pwd)"
[[ ! -L "${SRC}" ]] || { echo "refusing: source is a symlink" >&2; exit 1; }
# The helper library is this installer's OWN (the directory it was started from), never ${SRC}/lib: root must not source a library out
# of the tree being copied, which may be the web-writable application tree (review IR16).
# shellcheck source=./lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib/common.sh"
# offsite_dropin UNIT (IT-RT20): ReadWritePaths for the off-site targets the sandboxed backup unit writes, rendered from /etc/itflow/offsite.conf with
# the SAME parser backup.sh uses (offsite_load_config: last line wins, comments/quotes handled). Every path carries "-" so a missing directory
# (unmounted NAS) cannot stop the unit with 226/NAMESPACE before the local backup is taken. OFFSITE_RCLONE_CONFIG's file is writable too:
# rotating-token remotes (Box/OneDrive) rewrite it, and /etc is read-only under ProtectSystem=strict. S3 gets /root/.aws. Idempotent.
offsite_dropin() {
    local u="$1" conf="${OFFSITE_CONF:-/etc/itflow/offsite.conf}" paths="" want
    [[ "${u}" == *backup* && "${u}" != *drill* ]] || return 0
    if [[ -f "${conf}" ]]; then
        paths="$( source "$(dirname "${BASH_SOURCE[0]}")/lib/offsite.sh" 2>/dev/null; OFFSITE_METHOD=""; offsite_load_config "${conf}" >/dev/null 2>&1 || { printf '!'; exit 0; }
                  case "${OFFSITE_METHOD}" in
                      local) if [[ "${OFFSITE_LOCAL_DIR:-}" == /* ]]; then printf '%s' "-${OFFSITE_LOCAL_DIR}"; fi ;;
                      rclone) if [[ "${OFFSITE_RCLONE_CONFIG:-}" == /* ]]; then printf '%s' "-$(dirname -- "${OFFSITE_RCLONE_CONFIG}")"; fi ;;   # the DIRECTORY: rclone saves a refreshed token through a temp file + rename
                      s3) printf '%s' "-/root/.aws" ;;
                  esac; true )"   # IT-RT21: "; true": a false trailing [[ ]] && printf (bare rclone, relative local dir) made this substitution fail and set -e abort the whole repoint before daemon-reload
    fi
    if [[ "${paths}" == '!' ]]; then
        echo "WARNING: ${conf} was not accepted by the off-site parser (a value with a space, a % or a bad key): no sandbox drop-in was written for ${u}; an off-site copy outside its backups folder will fail under ProtectSystem=strict." >&2
        paths=""
    fi
    # IT-RT21: a path that would make the sandbox meaningless is refused like a space: the directory of the rclone config must be at least two components deep and not a
    # system directory (OFFSITE_RCLONE_CONFIG=/rc.conf would make ReadWritePaths=-/ the whole filesystem, /etc/rclone.conf all of /etc), no "..", no quotes or backslashes.
    if [[ -n "${paths}" && "${paths}" != '!' ]]; then
        local pp="${paths#-}" cand bad_path=0
        # Judge the path as written, tidied ('//', '/./', a trailing '/') and with links resolved, so another spelling of '/' or a system folder is refused too.
        for cand in "${pp}" "$(realpath -m -s -- "${pp}" 2>/dev/null || printf /)" "$(realpath -m -- "${pp}" 2>/dev/null || printf /)"; do
            case "${cand}" in
                /|/etc|/usr|/var|/root|/boot|/bin|/sbin|/lib|/lib64|/sys|/proc|/dev|/run|/home|/opt|/srv|/tmp|/mnt|/media|/etc/|/etc/systemd|/etc/systemd/*|/usr/*|/boot/*|/bin/*|/sbin/*|/lib/*|/lib64/*|/sys/*|/proc/*|/dev/*) bad_path=1 ;;
                *..*|*\"*|*\'*|*\\*) bad_path=1 ;;
                /*/*) ;;
                *) bad_path=1 ;;
            esac
        done
        if [[ "${bad_path:-0}" -eq 1 ]]; then
            echo "WARNING: the off-site path '${pp}' is too broad or has unsafe characters for the sandbox (/, a system directory, '..', a quote or a backslash); no sandbox drop-in was written for ${u}." >&2
            paths=""
        fi
    fi
    if [[ "${paths}" == *[[:space:]]* || "${paths}" == *%* ]]; then
        echo "WARNING: the off-site path '${paths#-}' contains a space or % and cannot be listed in ReadWritePaths; no sandbox drop-in was written for ${u} (an off-site copy to it will fail under ProtectSystem=strict)." >&2
        paths=""
    fi
    if [[ -z "${paths}" ]]; then
        [[ -e "${u}.d/10-offsite.conf" ]] && { rm -f "${u}.d/10-offsite.conf"; echo "Removed the off-site sandbox drop-in for ${u}"; changed=1; }
        return 0
    fi
    want="$(printf '[Service]\nReadWritePaths=%s\n' "${paths}")"
    if [[ "${want}" != "$(cat "${u}.d/10-offsite.conf" 2>/dev/null)" ]]; then
        if install -d -m 755 "${u}.d" && printf '%s\n' "${want}" > "${u}.d/10-offsite.conf"; then echo "Allowed ${paths#-} in the sandbox of ${u}"; changed=1; else echo "WARNING: could not write the off-site drop-in for ${u}" >&2; fi
    fi
}

# repoint_units: point the backup / restore-drill units at the root-owned copy (their ExecStart still names the app tree on installs made before
# IT-DS-28) and repair the sandbox of units rendered by IT-RT18/IT-RT19 (IT-RT20: idempotent, also run by update.sh via --units-only). Run
# `systemctl daemon-reload` afterwards (done here when systemctl is available and root).
repoint_units() {
    changed=0; local u d
    for u in "${UNIT_DIR}"/rivetit-backup-*.service "${UNIT_DIR}"/rivetit-restore-drill-*.service "${UNIT_DIR}"/itflow-backup*.service "${UNIT_DIR}"/itflow-restore-drill*.service; do
        [[ -f "${u}" ]] || continue
        # IT-RT20: sandboxed units (ProtectSystem=strict) get ONE drop-in that owns only /var/lib/rivetit/stage (StateDirectory=rivetit/stage, 0711):
        # IT-RT19's StateDirectory=rivetit took over the SHARED /var/lib/rivetit (reset it to 0700 and chowned it to root on every start, so www-data lost
        # the key file). The empty StateDirectory= first drops the one the base unit may still carry. Rewritten only when it differs (idempotent).
        if grep -q '^ProtectSystem=strict' "${u}"; then
            d="[Service]\nStateDirectory=\nStateDirectory=rivetit/stage\nStateDirectoryMode=0711\n"
            if [[ "${u}" == *backup* && "${u}" != *drill* ]]; then d="${d}ReadWritePaths=-${DEST}/stage\n"; fi
            if [[ "$(printf "${d}")" != "$(cat "${u}.d/10-rt19-stage.conf" 2>/dev/null)" ]]; then
                if install -d -m 755 "${u}.d" && printf "${d}" > "${u}.d/10-rt19-stage.conf"; then echo "Wrote the state/staging sandbox drop-in for ${u}"; changed=1; else echo "WARNING: could not write the stage drop-in for ${u}" >&2; fi
            fi
        fi
        offsite_dropin "${u}" || echo "WARNING: could not render the off-site sandbox drop-in for ${u}; continuing" >&2   # IT-RT21: one unit's failure never skips the rest or the daemon-reload
        if grep -Eq '^ExecStart=.*bash [^ ]*/deploy/(backup|restore_drill)\.sh' "${u}" && ! grep -Eq "^ExecStart=.*bash ${DEST}/deploy/" "${u}"; then
            sed -i -E "s#^(ExecStart=.*bash )[^ ]*/deploy/(backup|restore_drill)\.sh#\1${DEST}/deploy/\2.sh#" "${u}"
            echo "Repointed ${u}"; changed=1
        fi
    done
    if [[ "${changed}" -eq 1 && "${EUID}" -eq 0 ]] && command -v systemctl >/dev/null 2>&1; then systemctl daemon-reload; fi
}
if [[ "${UNITS_ONLY}" -eq 1 ]]; then repoint_units; exit 0; fi
if [[ "${WEB_ONLY}" -eq 1 ]]; then
    # Only the web-user record (install.sh writes it once the account exists, after the packages that create it are installed).
    [[ -n "${WEB_USER_ARG}" ]] || { echo "--web-user-only needs --web-user=NAME" >&2; exit 2; }
    install -d -m 0755 "${DEST}"
    rivetit_record_web_user "${WEB_USER_ARG}" "${DEST}" || exit 1
    exit 0
fi
# Copying the deploy/ directory over itself (install.sh already runs from the root-owned copy) is a no-op.
SELF_COPY=0
[[ -d "${DEST}/deploy" && "$(readlink -f -- "${SRC}")" == "$(readlink -f -- "${DEST}/deploy")" ]] && SELF_COPY=1
if [[ "${SELF_COPY}" -eq 0 ]]; then
install -d -m 0755 "${DEST}" "${DEST}/deploy"
rm -rf "${DEST}/deploy.new"
install -d -m 0755 "${DEST}/deploy.new"
( cd "${SRC}" && find . -type f ! -path './stress/*' ! -name '*.md' -print0 | while IFS= read -r -d '' f; do
    install -d -m 0755 "${DEST}/deploy.new/$(dirname "$f")"
    case "$f" in *.sh|*.py) m=0755 ;; *) m=0644 ;; esac
    install -m "$m" -- "$f" "${DEST}/deploy.new/$f"
  done )
if [[ "${EUID}" -eq 0 ]]; then chown -R root:root "${DEST}/deploy.new" "${DEST}"; fi
# The automatic refresh records which version this copy is. A copy that changes here is no longer that version: the record goes, so it
# cannot be trusted by mistake (the refresher and update.sh --refresh-tooling write the new one; after a run by hand, --enable asks again).
if [[ -f "${DEST}/refresh.state" ]] && ! diff -rq -- "${DEST}/deploy" "${DEST}/deploy.new" >/dev/null 2>&1; then
    rm -f -- "${DEST}/refresh.state" "${DEST}/refresh.done"
    echo "The record of the installed version was cleared. If the automatic refresh is on, run ${DEST}/deploy/auto-refresh-tooling.sh --enable again."
fi
rm -rf "${DEST}/deploy.old"; [[ -d "${DEST}/deploy" ]] && mv "${DEST}/deploy" "${DEST}/deploy.old"
mv "${DEST}/deploy.new" "${DEST}/deploy"; rm -rf "${DEST}/deploy.old"
fi_sources=0
for f in "${RIVETIT_TOOL_SOURCES[@]}"; do
    from="$(dirname "${SRC}")/${f}"
    if [[ -f "${from}" && ! -L "${from}" ]]; then install -d -m 0755 "${DEST}/src/Ops"; install -m 0644 -- "${from}" "${DEST}/${f}"; else rm -f -- "${DEST:?}/${f}"; fi_sources=1; fi
done
[[ "${fi_sources}" -eq 0 || "${SRC}" == "${DEST}/deploy" ]] || echo "NOTE: ${f%/*} is not next to this copy of deploy/: apply-web-routes.sh cannot run until the tools are refreshed."
fi
# Root-only staging area for backups (IT-DS-twin-R11 follow-up): the web user cannot write it. 0711: traversable, names are random.
install -d -m 0711 "${DEST}/stage"
if [[ "${EUID}" -eq 0 ]]; then chown root:root "${DEST}/stage"; fi
# The web user (IT-DS-twin-RR1): record the account application code runs as in the root-owned directory, so root-run tooling takes it from
# here and never from the owner of a file in the web-writable tree.
# --web-user=NAME is REQUIRED for the record (never inferred from the owner of the application directory: that may be a sudo-capable operator).
WEB_USER="${WEB_USER_ARG}"
if [[ -z "${WEB_USER}" ]]; then
    if [[ -f "${DEST}/web-user" ]]; then echo "Keeping the existing web-user record ${DEST}/web-user ($(head -c 64 "${DEST}/web-user" | head -n 1))."
    else echo "WARNING: no --web-user=NAME given; no web-user record written. Root tooling will refuse to run application code until you run: sudo $0 --web-user=www-data" >&2; fi
else
    rivetit_record_web_user "${WEB_USER}" "${DEST}" || exit 1
fi
# The update git guard (IT-DS-twin-RR2) refuses to run git when .git or its config is not owned by the update user or is group/other-writable.
# This only reports. What another account could write may hold planted settings, so there is no repair in place.
APP="${APP_ARG:-$(dirname "${SRC}")}"
if [[ -d "${APP}/.git" && -f "${APP}/scripts/update_cli.php" ]]; then
    GOWNER="$(stat -c '%U' -- "${APP}/scripts/update_cli.php")"
    # Serious: a link, another owner, world-writable, or .git or .git/config writable by someone else (those last make updates refuse).
    # Group write elsewhere matters only when the group or an ACL reaches another account (rivetit_group_write_shared).
    bad=""; why=""
    if [[ -L "${APP}/.git" ]]; then bad="${APP}/.git"; why="a link"
    elif [[ -L "${APP}/.git/config" ]]; then bad="${APP}/.git/config"; why="a link"; fi
    [[ -n "${bad}" ]] || { bad="$(find -P "${APP}/.git" ! -user "${GOWNER}" ! -type l -print -quit 2>/dev/null || true)"; why="not owned by '${GOWNER}'"; }
    [[ -n "${bad}" ]] || { bad="$(find -P "${APP}/.git" -perm -002 ! -type l -print -quit 2>/dev/null || true)"; why="writable by everyone"; }
    [[ -n "${bad}" ]] || { bad="$(find -P "${APP}/.git" "${APP}/.git/config" -maxdepth 0 -perm -020 -print0 2>/dev/null | rivetit_group_write_shared "${GOWNER}")"; why="writable by another account through its group or an ACL"; }
    # For an owner with administrator rights update.sh refuses these parts too.
    if [[ -z "${bad}" ]] && { [[ "$(id -u -- "${GOWNER}")" == 0 ]] || rivetit_user_sudo_capable "${GOWNER}" >/dev/null; }; then
        parts=(); for p in "${RIVETIT_GIT_CODE_PARTS[@]}"; do [[ ! -e "${APP}/${p}" ]] || parts+=("${APP}/${p}"); done
        [[ ${#parts[@]} -eq 0 ]] || bad="$( { find -P "${parts[@]}" -perm -020 ! -type l -print0 2>/dev/null || true; } | rivetit_group_write_shared "${GOWNER}")"
        why="writable by another account, while '${GOWNER}' has administrator rights"
    fi
    if [[ -n "${bad}" ]]; then
        echo "Git guard: found ${bad}, which is ${why} (Update App and update.sh will refuse)."
        echo "  Another account could have changed this code. Do not run git there. Make a backup, set up a fresh installation from the official"
        echo "  address and restore the backup there: docs/DEPLOYMENT.md, \"When an update refuses the .git folder\"."
    else
        shared="$( { find -P "${APP}/.git" -perm -020 ! -type l -print0 2>/dev/null || true; } | rivetit_group_write_shared "${GOWNER}")"
        if [[ -n "${shared}" ]]; then
            echo "Git guard: found ${shared}, which belongs to '${GOWNER}' and is writable by another account through its group or an ACL."
            echo "  A reinstall is not needed for this alone. Check who is in that group."
        else
            echo "Git guard: ${APP}/.git is owned by '${GOWNER}' and not writable by any other account."
        fi
    fi
fi
# The vendor RMM PostgreSQL scripts: a root-owned, hash-pinned copy outside the app tree (see the header). Never installed unpinned.
RMM_NAMES=(rmm-postgres-backup.sh rmm-postgres-restore.sh)
RMM_APP_SRC="${APP}/vendor/rivet/rivet-core/scripts"
rmm_hash() { sha256sum -- "$1" | cut -d' ' -f1; }
rmm_dir_trusted() { # a pin source must not be in the app tree and must be root-protected
    local d="$1" real; real="$(readlink -f -- "${d}")" || return 1
    case "${real}/" in "$(readlink -f -- "$(dirname "${SRC}")")"/*) echo "${d} is inside the application tree"; return 1 ;; esac
    if declare -F rivetit_path_trusted >/dev/null; then rivetit_path_trusted "${real}"; return; fi
    echo "cannot check ownership (lib/common.sh missing next to the installer)"; return 1
}
rmm_verify_existing() { # an installed rmm/ whose files still match its manifest
    local n h want
    [[ -f "${DEST}/rmm/MANIFEST.sha256" ]] || return 1
    for n in "${RMM_NAMES[@]}"; do
        [[ -f "${DEST}/rmm/${n}" && ! -L "${DEST}/rmm/${n}" ]] || return 1
        want="$(awk -v n="${n}" '$2==n{print $1}' "${DEST}/rmm/MANIFEST.sha256")"; h="$(rmm_hash "${DEST}/rmm/${n}")"
        [[ -n "${want}" && "${want}" == "${h}" ]] || return 1
    done
}
rmm_src_dir=""; rmm_tmp=""
if [[ -n "${RMM_FROM_REF}" ]]; then
    command -v git >/dev/null 2>&1 || { echo "ERROR: --rmm-from-ref needs git." >&2; exit 1; }
    [[ "${RMM_FROM_REF}" =~ ^[0-9a-f]{40}$ ]] || { echo "ERROR: --rmm-from-ref must be a full 40-hex commit id." >&2; exit 1; }
    # Hint only: what the app tree's composer.lock claims. Never used.
    hint="$(python3 -I -c 'import json,sys
for p in json.load(open(sys.argv[1]))["packages"]:
    if p["name"]=="rivet/rivet-core": print(p["source"]["reference"])' "$(dirname "${SRC}")/composer.lock" 2>/dev/null || true)"
    [[ -z "${hint}" ]] || echo "Hint: composer.lock (web-writable, NOT trusted) says rivet-core ${hint}; you asked for ${RMM_FROM_REF}."
    RMM_GIT_URL="${RMM_GIT_URL:-https://github.com/TheTractorHacker/rivet-core}"
    [[ "${RMM_GIT_URL}" =~ ^https://[A-Za-z0-9._~/-]+$ ]] || { echo "ERROR: --rmm-git-url must be a plain https:// URL (file://, ssh, ext:: and anything else are refused)." >&2; exit 1; }
    allow_file="/etc/rivetit/rmm-git-urls"
    if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_RMM_URL_ALLOWLIST:-}" ]]; then allow_file="${RIVETIT_RMM_URL_ALLOWLIST}"; fi
    url_ok=0; [[ "${RMM_GIT_URL}" == "https://github.com/TheTractorHacker/rivet-core" ]] && url_ok=1
    if [[ "${url_ok}" -eq 0 && -f "${allow_file}" ]] && declare -F rivetit_path_trusted >/dev/null && rivetit_path_trusted "${allow_file}" >/dev/null 2>&1; then
        grep -Fxq -- "${RMM_GIT_URL}" "${allow_file}" && url_ok=1
    fi
    [[ "${url_ok}" -eq 1 ]] || { echo "ERROR: ${RMM_GIT_URL} is not the built-in upstream and is not listed in the root-owned ${allow_file}." >&2; exit 1; }
    echo "Will pin the RMM scripts from ${RMM_GIT_URL} at commit ${RMM_FROM_REF}."
    if [[ -t 0 && "${ASSUME_YES}" -ne 1 ]]; then read -r -p "Proceed? [y/N] " ans; [[ "${ans}" == [yY]* ]] || { echo "Aborted." >&2; exit 1; }; fi
    rmm_tmp="$(mktemp -d)"; trap 'rm -rf "${rmm_tmp}"' EXIT
    gitc=(-c core.hooksPath=/dev/null -c transfer.fsckObjects=true -c fetch.fsckObjects=true -c protocol.allow=never -c protocol.https.allow=always)
    # Test hook (non-root + RIVETIT_TRUST_TEST_NONROOT only): serve the allow-listed URL from a local directory.
    if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_RMM_TEST_REPO:-}" ]]; then
        gitc=(-c core.hooksPath=/dev/null -c transfer.fsckObjects=true -c fetch.fsckObjects=true -c protocol.file.allow=always -c "url.${RIVETIT_RMM_TEST_REPO}.insteadOf=${RMM_GIT_URL}")
    fi
    export GIT_CONFIG_GLOBAL=/dev/null GIT_TERMINAL_PROMPT=0
    git "${gitc[@]}" init -q "${rmm_tmp}/repo" && git "${gitc[@]}" -C "${rmm_tmp}/repo" fetch -q --depth 1 "${RMM_GIT_URL}" "${RMM_FROM_REF}" \
        || { echo "ERROR: could not fetch ${RMM_GIT_URL} at ${RMM_FROM_REF}." >&2; exit 1; }
    [[ "$(git -C "${rmm_tmp}/repo" rev-parse "${RMM_FROM_REF}^{commit}" 2>/dev/null)" == "${RMM_FROM_REF}" ]] || { echo "ERROR: the fetched commit is not ${RMM_FROM_REF}." >&2; exit 1; }
    git -C "${rmm_tmp}/repo" fsck --strict --connectivity-only >/dev/null 2>&1 || { echo "ERROR: git fsck failed on the fetched repository." >&2; exit 1; }
    mkdir -p "${rmm_tmp}/ex" && git -C "${rmm_tmp}/repo" archive "${RMM_FROM_REF}" scripts/rmm-postgres-backup.sh scripts/rmm-postgres-restore.sh | tar -x -C "${rmm_tmp}/ex" \
        || { echo "ERROR: that commit has no RMM PostgreSQL scripts." >&2; exit 1; }
    rmm_src_dir="${rmm_tmp}/ex/scripts"
elif [[ -n "${RMM_TRUSTED_DIR}" ]]; then
    why="$(rmm_dir_trusted "${RMM_TRUSTED_DIR}")" || { echo "ERROR: --rmm-trusted-dir is not acceptable: ${why}" >&2; exit 1; }
    rmm_src_dir="${RMM_TRUSTED_DIR}"
elif [[ -n "${RMM_PIN_BACKUP}" || -n "${RMM_PIN_RESTORE}" ]]; then
    [[ "${RMM_PIN_BACKUP}" =~ ^[0-9a-f]{64}$ && "${RMM_PIN_RESTORE}" =~ ^[0-9a-f]{64}$ ]] || { echo "ERROR: give BOTH --rmm-sha256-backup and --rmm-sha256-restore as 64 lowercase hex characters." >&2; exit 1; }
    rmm_src_dir="${RMM_APP_SRC}"
fi
if [[ -n "${rmm_src_dir}" ]]; then
    for n in "${RMM_NAMES[@]}"; do [[ -f "${rmm_src_dir}/${n}" && ! -L "${rmm_src_dir}/${n}" ]] || { echo "ERROR: ${rmm_src_dir}/${n} is missing or a symlink." >&2; exit 1; }; done
    # private until the copy has been checked
    rm -rf "${DEST}/rmm.new"; install -d -m 0700 "${DEST}/rmm.new"
    for n in "${RMM_NAMES[@]}"; do install -m 0600 -- "${rmm_src_dir}/${n}" "${DEST}/rmm.new/${n}"; done
    # Hash the COPY (what will be executed), never the source after the fact.
    hb="$(rmm_hash "${DEST}/rmm.new/rmm-postgres-backup.sh")"; hr="$(rmm_hash "${DEST}/rmm.new/rmm-postgres-restore.sh")"
    if [[ -n "${RMM_PIN_BACKUP}" && ( "${hb}" != "${RMM_PIN_BACKUP}" || "${hr}" != "${RMM_PIN_RESTORE}" ) ]]; then
        rm -rf "${DEST}/rmm.new"
        echo "ERROR: the application's RMM PostgreSQL scripts do not match the pinned sha256 (backup ${hb}, restore ${hr}). Nothing installed; the vendor tree may have been modified." >&2; exit 1
    fi
    printf '%s  %s\n%s  %s\n' "${hb}" rmm-postgres-backup.sh "${hr}" rmm-postgres-restore.sh > "${DEST}/rmm.new/MANIFEST.sha256"; chmod 0644 "${DEST}/rmm.new/MANIFEST.sha256"
    for n in "${RMM_NAMES[@]}"; do chmod 0755 "${DEST}/rmm.new/${n}"; done
    chmod 0755 "${DEST}/rmm.new"
    if [[ "${EUID}" -eq 0 ]]; then chown -R root:root "${DEST}/rmm.new"; fi
    rm -rf "${DEST}/rmm.old"; [[ -d "${DEST}/rmm" ]] && mv "${DEST}/rmm" "${DEST}/rmm.old"
    mv "${DEST}/rmm.new" "${DEST}/rmm"; rm -rf "${DEST}/rmm.old"
    echo "Installed root-owned, hash-pinned RMM PostgreSQL scripts in ${DEST}/rmm (backup ${hb:0:12}..., restore ${hr:0:12}...)."
elif rmm_verify_existing; then
    echo "Kept the existing hash-pinned RMM PostgreSQL scripts in ${DEST}/rmm (they still match ${DEST}/rmm/MANIFEST.sha256)."
elif [[ -f "${RMM_APP_SRC}/rmm-postgres-backup.sh" ]]; then
    echo "WARNING: the app ships RMM PostgreSQL scripts but no trusted pin was given, so ${DEST}/rmm was NOT installed and the RMM PostgreSQL store will not be backed up/restored by root." >&2
    echo "         Re-run with --rmm-from-ref=<commit>, --rmm-trusted-dir=DIR or --rmm-sha256-backup=HEX --rmm-sha256-restore=HEX (see --help)." >&2
else
    echo "Note: no vendor RMM PostgreSQL scripts under ${RMM_APP_SRC}; ${DEST}/rmm not installed (only needed when the RMM data store is PostgreSQL)."
fi
echo "Installed root-owned tooling in ${DEST}/deploy. Run e.g. sudo ${DEST}/deploy/backup.sh --app-dir=<app> ..."

# (the unit repair lives in repoint_units, defined above; it runs here for --repoint-units and alone for --units-only)
if [[ "${REPOINT}" -eq 1 ]]; then repoint_units; fi
