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
for a in "$@"; do case "$a" in --dest=*) DEST="${a#*=}" ;; -h|--help) sed -n 2,10p "$0"; exit 0 ;; *) echo "unknown option: $a" >&2; exit 2 ;; esac; done
[[ "${EUID}" -eq 0 || "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" ]] || { echo "Run as root." >&2; exit 1; }
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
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
