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
#   sudo deploy/install-trusted-tooling.sh [--dest=/usr/local/lib/rivetit]
set -euo pipefail
DEST="/usr/local/lib/rivetit"
REPOINT=0
SRC_ARG=""
WEB_USER_ARG=""
UNIT_DIR="${RIVETIT_UNIT_DIR:-/etc/systemd/system}"
for a in "$@"; do case "$a" in --dest=*) DEST="${a#*=}" ;; --repoint-units) REPOINT=1 ;; --src=*) SRC_ARG="${a#*=}" ;; --web-user=*) WEB_USER_ARG="${a#*=}" ;; -h|--help) sed -n 2,16p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;; esac; done
[[ "${EUID}" -eq 0 || "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" ]] || { echo "Run as root." >&2; exit 1; }
SRC="$(cd "${SRC_ARG:-$(dirname "${BASH_SOURCE[0]}")}" && pwd)"
[[ ! -L "${SRC}" ]] || { echo "refusing: source is a symlink" >&2; exit 1; }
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
# The web user (IT-DS-twin-RR1): record the account application code runs as in the root-owned directory, so root-run tooling takes it from
# here and never from the owner of a file in the web-writable tree. --web-user=NAME, else the owner of the application directory.
WEB_USER="${WEB_USER_ARG:-$(stat -c '%U' -- "$(dirname "${SRC}")" 2>/dev/null || true)}"
if [[ "${WEB_USER}" =~ ^[a-z_][a-z0-9_-]{0,31}$ && "${WEB_USER}" != "root" ]] && id -u -- "${WEB_USER}" >/dev/null 2>&1; then
    printf '%s\n' "${WEB_USER}" > "${DEST}/web-user.new" && chmod 0644 "${DEST}/web-user.new"
    if [[ "${EUID}" -eq 0 ]]; then chown root:root "${DEST}/web-user.new"; fi
    mv -f "${DEST}/web-user.new" "${DEST}/web-user"
    echo "Recorded web user '${WEB_USER}' in ${DEST}/web-user."
else
    echo "WARNING: could not determine a non-root web user (got '${WEB_USER}'); root tooling will refuse to run application code. Re-run with --web-user=NAME." >&2
fi
# The vendor RMM PostgreSQL scripts (only when rivet-core ships them): a root-owned copy outside the app tree.
RMM_SRC="$(dirname "${SRC}")/vendor/rivet/rivet-core/scripts"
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
