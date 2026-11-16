#!/usr/bin/env bash
# RivetIT: install a root-owned copy of the privileged deploy tooling (IT-DS-28).
#
# backup.sh, restore*.sh, restore_drill.sh and update.sh run as root. Run from the application tree (owned by the web user) they
# execute code the web user can rewrite. This copies deploy/ to /usr/local/lib/rivetit/deploy as root:root, read-only for everyone
# else; run the tools (and point the systemd units) from there. Re-run after every update of deploy/.
#
#   sudo deploy/install-trusted-tooling.sh [--dest=/usr/local/lib/rivetit]
set -euo pipefail
DEST="/usr/local/lib/rivetit"
REPOINT=0
SRC_ARG=""
UNIT_DIR="${RIVETIT_UNIT_DIR:-/etc/systemd/system}"
for a in "$@"; do case "$a" in --dest=*) DEST="${a#*=}" ;; --repoint-units) REPOINT=1 ;; --src=*) SRC_ARG="${a#*=}" ;; -h|--help) sed -n 2,10p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;; esac; done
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
