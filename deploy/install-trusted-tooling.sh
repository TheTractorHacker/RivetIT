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
#   sudo deploy/install-trusted-tooling.sh [--dest=/usr/local/lib/rivetit] [--web-user=NAME] [--app-dir=<app>] [--repoint-units]
#   sudo deploy/install-trusted-tooling.sh --web-user-only --web-user=NAME     (only write <dest>/web-user)
# The helper library this script sources is its own (next to it), never the one in the tree being copied. install.sh and
# full-restore-deploy.sh run it for you, from a reviewed clone, and then continue from the root-owned copy.
set -euo pipefail
DEST="/usr/local/lib/rivetit"
REPOINT=0
SRC_ARG=""
WEB_USER_ARG=""
FIX_GIT=0
WEB_ONLY=0
APP_ARG=""
UNIT_DIR="${RIVETIT_UNIT_DIR:-/etc/systemd/system}"
for a in "$@"; do case "$a" in --dest=*) DEST="${a#*=}" ;; --repoint-units) REPOINT=1 ;; --src=*) SRC_ARG="${a#*=}" ;; --web-user=*) WEB_USER_ARG="${a#*=}" ;; --fix-git-perms) FIX_GIT=1 ;; --web-user-only) WEB_ONLY=1 ;; --app-dir=*) APP_ARG="${a#*=}" ;; -h|--help) sed -n 2,19p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;; esac; done
[[ "${EUID}" -eq 0 || "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" ]] || { echo "Run as root." >&2; exit 1; }
# Test hook only (non-root run with RIVETIT_TRUST_TEST_NONROOT=1): the default destination can be redirected.
[[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_TRUSTED_DIR:-}" && "${DEST}" == "/usr/local/lib/rivetit" ]] && DEST="${RIVETIT_TRUSTED_DIR}"
SRC="$(cd "${SRC_ARG:-$(dirname "${BASH_SOURCE[0]}")}" && pwd)"
[[ ! -L "${SRC}" ]] || { echo "refusing: source is a symlink" >&2; exit 1; }
# The helper library is this installer's OWN (the directory it was started from), never ${SRC}/lib: root must not source a library out
# of the tree being copied, which may be the web-writable application tree (review IR16).
# shellcheck source=./lib/common.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib/common.sh"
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
rm -rf "${DEST}/deploy.old"; [[ -d "${DEST}/deploy" ]] && mv "${DEST}/deploy" "${DEST}/deploy.old"
mv "${DEST}/deploy.new" "${DEST}/deploy"; rm -rf "${DEST}/deploy.old"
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
# This always PRINTS what would change; it changes it only with --fix-git-perms (and only when run as root).
APP="${APP_ARG:-$(dirname "${SRC}")}"
if [[ -d "${APP}/.git" && -f "${APP}/scripts/update_cli.php" ]]; then
    GOWNER="$(stat -c '%U' -- "${APP}/scripts/update_cli.php")"
    mapfile -t BADGIT < <(find -P "${APP}/.git" \( ! -user "${GOWNER}" -o -perm /022 \) ! -type l -print 2>/dev/null | head -n 2000)
    if [[ "${#BADGIT[@]}" -gt 0 ]]; then
        echo "Git guard: ${#BADGIT[@]}+ entries under ${APP}/.git are not owned by '${GOWNER}' or are group/other-writable (Update App and update.sh will refuse)."
        echo "  Would run: chown -R -h ${GOWNER} '${APP}/.git' && find -P '${APP}/.git' ! -type l -exec chmod go-w {} +"
        if [[ "${FIX_GIT}" -eq 1 && "${EUID}" -eq 0 ]]; then
            chown -R -h "${GOWNER}" "${APP}/.git" && find -P "${APP}/.git" ! -type l -exec chmod go-w {} + && echo "  Done."
        else
            echo "  Not changed. Re-run as root with --fix-git-perms to apply it."
        fi
    else
        echo "Git guard: ${APP}/.git is owned by '${GOWNER}' and not group/other-writable."
    fi
fi
# The vendor RMM PostgreSQL scripts (only when rivet-core ships them): a root-owned copy outside the app tree.
RMM_SRC="${APP}/vendor/rivet/rivet-core/scripts"
if [[ -f "${RMM_SRC}/rmm-postgres-backup.sh" && -f "${RMM_SRC}/rmm-postgres-restore.sh" ]]; then
    rm -rf "${DEST}/rmm.new"; install -d -m 0755 "${DEST}/rmm.new"
    install -m 0755 -- "${RMM_SRC}/rmm-postgres-backup.sh" "${DEST}/rmm.new/rmm-postgres-backup.sh"
    install -m 0755 -- "${RMM_SRC}/rmm-postgres-restore.sh" "${DEST}/rmm.new/rmm-postgres-restore.sh"
    if [[ "${EUID}" -eq 0 ]]; then chown -R root:root "${DEST}/rmm.new"; fi
    rm -rf "${DEST}/rmm.old"; [[ -d "${DEST}/rmm" ]] && mv "${DEST}/rmm" "${DEST}/rmm.old"
    mv "${DEST}/rmm.new" "${DEST}/rmm"; rm -rf "${DEST}/rmm.old"
    echo "Installed root-owned RMM PostgreSQL scripts in ${DEST}/rmm."
else
    echo "Note: no vendor RMM PostgreSQL scripts under ${RMM_SRC}; ${DEST}/rmm not installed (only needed when the RMM data store is PostgreSQL)."
fi
echo "Installed root-owned tooling in ${DEST}/deploy. Run e.g. sudo ${DEST}/deploy/backup.sh --app-dir=<app> ..."

# Point the backup / restore-drill units at the root-owned copy (their ExecStart still names the app tree on installs made before
# IT-DS-28). Only the path changes. Run `systemctl daemon-reload` afterwards (done here when systemctl is available and root).
if [[ "${REPOINT}" -eq 1 ]]; then
    changed=0
    for u in "${UNIT_DIR}"/rivetit-backup-*.service "${UNIT_DIR}"/rivetit-restore-drill-*.service "${UNIT_DIR}"/itflow-backup*.service "${UNIT_DIR}"/itflow-restore-drill*.service; do
        [[ -f "${u}" ]] || continue
        if grep -Eq '^ExecStart=.*bash [^ ]*/deploy/(backup|restore_drill)\.sh' "${u}" && ! grep -Eq "^ExecStart=.*bash ${DEST}/deploy/" "${u}"; then
            sed -i -E "s#^(ExecStart=.*bash )[^ ]*/deploy/(backup|restore_drill)\.sh#\1${DEST}/deploy/\2.sh#" "${u}"
            echo "Repointed ${u}"; changed=1
        fi
    done
    if [[ "${changed}" -eq 1 && "${EUID}" -eq 0 ]] && command -v systemctl >/dev/null 2>&1; then systemctl daemon-reload; fi
fi
