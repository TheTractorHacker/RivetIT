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

# RivetIT - restore drill for the root-only encrypted archives made by deploy/backup.sh.
#
# The nightly drill (cron/restore_drill.php, runs as www-data) can only read the in-app zips: the encrypted backup-*.tar.gz.enc is
# deliberately root:root 600. This script is its root-side twin. It:
#   1. picks the newest backup-*.tar.gz.enc (or --backup=<file>) in --dest,
#   2. checks it against its .sha256 checksum file,
#   3. decrypts it with the passphrase file into a private temp directory and unpacks it,
#   4. hands the unpacked archive to cron/restore_drill.php, which restores the SQL into a scratch database drill_<date>_enc with the
#      scoped drill_% account, runs every check and records the result (restore_drill_log, kind "enc") - and always drops the scratch
#      database,
#   5. shreds the decrypted material on exit, whatever happens.
# It never touches the live database, never starts the application against the scratch copy, and runs no sync or cron code.
#
# Usage:
#   sudo /usr/local/lib/rivetit/deploy/restore_drill.sh --app-dir=<path> --passphrase-file=<path> [--backup=<file>] [--dest=<dir>] [--php=<bin>]
# Exit code: that of cron/restore_drill.php (0 pass/warn, 1 fail/error, 2 not configured).

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"
rivetit_tools_lock   # never swapped by auto-refresh-tooling.sh while this runs

APP_DIR=""; PASSPHRASE_FILE=""; BACKUP_FILE=""; DEST=""; PHP_BIN="php"; KEY_FILE=""; ALLOW_UNAUTH=0
LOG_FILE="${DRILL_LOG_FILE:-/var/log/itflow-restore-drill.log}"

print_help() {
    cat <<'HELP'
RivetIT - restore drill for deploy/backup.sh archives (run as root)

  sudo /usr/local/lib/rivetit/deploy/restore_drill.sh --app-dir=<path> --passphrase-file=<path> [options]

Required:
  --app-dir=<path>           Webroot of the instance (contains config.php, cron/restore_drill.php).
  --passphrase-file=<path>   600-permission file holding the backup passphrase.
Options:
  --backup=<file>            Drill this archive instead of the newest in --dest.
  --dest=<dir>               Where the archives are. Default: <app-dir>/backups.
  --settings-key-file=<file> The backup-<db>-<ts>.settings-key file backup.sh wrote for this archive. Default: the file with the
                             same name next to the archive, if present. The drill checks that it matches the archive's manifest
                             fingerprint; without it the drill compares the manifest with this installation's current key.
  --php=<bin>                PHP CLI to use. Default: php.
  --allow-unauthenticated    Accept an old-format (unauthenticated) archive; new ones are integrity-checked before decrypting.
The scoped drill_% database account must be set up first: see docs/RECOVERY_RUNBOOK.md.
HELP
}

for arg in "$@"; do
    case "${arg}" in
        --app-dir=*)         APP_DIR="${arg#*=}" ;;
        --passphrase-file=*) PASSPHRASE_FILE="${arg#*=}" ;;
        --backup=*)          BACKUP_FILE="${arg#*=}" ;;
        --dest=*)            DEST="${arg#*=}" ;;
        --php=*)             PHP_BIN="${arg#*=}" ;;
        --allow-unauthenticated) ALLOW_UNAUTH=1 ;;
        --settings-key-file=*) KEY_FILE="${arg#*=}" ;;
        --help|-h)           print_help; exit 0 ;;
        *)                   print_help; die "Unknown option: ${arg}" ;;
    esac
done

require_root "$@"
[[ -n "${APP_DIR}" && -d "${APP_DIR}" && -f "${APP_DIR}/cron/restore_drill.php" ]] || die "--app-dir must be a RivetIT webroot containing cron/restore_drill.php."
[[ -n "${PASSPHRASE_FILE}" && -f "${PASSPHRASE_FILE}" ]] || die "--passphrase-file is required and must exist."
pf_perm="$(stat -c '%a' "${PASSPHRASE_FILE}")"
[[ "${pf_perm: -2}" == "00" ]] || die "--passphrase-file has permissions ${pf_perm}; it must be owner-only (chmod 600)."
[[ -n "${DEST}" ]] || DEST="${APP_DIR}/backups"

touch "${LOG_FILE}" 2>/dev/null && chmod 640 "${LOG_FILE}" && exec > >(tee -a "${LOG_FILE}") 2>&1 || warn "cannot write ${LOG_FILE}; logging to the terminal only"

# 1. which archive
if [[ -z "${BACKUP_FILE}" ]]; then
    BACKUP_FILE="$(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.tar.gz.enc' -printf '%T@ %p\n' | sort -rn | head -n1 | cut -d' ' -f2-)"
fi
[[ -n "${BACKUP_FILE}" && -f "${BACKUP_FILE}" && ! -L "${BACKUP_FILE}" ]] || die "No backup-*.tar.gz.enc found in ${DEST} (it must be a plain regular file, not a symlink)."
NAME="$(basename "${BACKUP_FILE}")"
MTIME="$(stat -c '%Y' "${BACKUP_FILE}")"
info "=== restore drill: ${NAME} ==="

drill_fail() {   # record "this archive cannot be restored" as the drill result and stop
    error "$1"
    # The drill is application code (config.php, vendor/, src/): it runs as the web user, never as root (IT-DS-28).
    as_app_user "${APP_DIR}" "${PHP_BIN}" "${APP_DIR}/cron/restore_drill.php" --trigger=script --fail="$1" --source-name="${NAME}" || true
    exit 1
}

# 2. root's own copy of the archive, in a private directory (shredded by the shared EXIT trap). Everything below reads that copy: the name in
# DEST can be given to another file at any moment.
WORK="$(mktemp -d)"; chmod 700 "${WORK}"; register_tmpfile "${WORK}"
OWN="${WORK}/archive.enc"
copyerr="$(rivetit_safe_copy "${BACKUP_FILE}" "${OWN}" 2>&1)" || drill_fail "${NAME} was not copied for the drill: ${copyerr//"${OWN}"/the private copy}"

# checksum file
if [[ -f "${BACKUP_FILE}.sha256" ]]; then
    want="$(rivetit_safe_read_file "${BACKUP_FILE}.sha256" 4096 | awk '{print $1}')" || drill_fail "${NAME}.sha256 is not a plain regular file (a symlink, FIFO or device was planted there)"
    got="$(sha256sum "${OWN}" | awk '{print $1}')"
    [[ "${want}" == "${got}" ]] || drill_fail "${NAME} does not match its .sha256 checksum file (the archive is damaged or was altered)"
    success "Checksum matches ${NAME}.sha256"
else
    warn "No ${NAME}.sha256 checksum file (archives from before the checksum step have none)."
fi

# 3. decrypt + unpack
COMBINED="${WORK}/combined.tar.gz"
# IT-DS-8: the archive's HMAC is verified before anything is decrypted (old-format archives only with --allow-unauthenticated).
if ! aeerr="$(rivetit_ae_decrypt "${OWN}" "${PASSPHRASE_FILE}" "${WORK}" "${ALLOW_UNAUTH}" 2>&1)" || ! tar -tzf "${COMBINED}" >/dev/null 2>&1; then
    aeerr="${aeerr//"${OWN}"/${NAME}}"
    drill_fail "${NAME} could not be authenticated, decrypted and unpacked: ${aeerr:-damaged archive}"
fi
aeerr="${aeerr//"${OWN}"/${NAME}}"
rm -f -- "${OWN}"
[[ -z "${aeerr}" ]] || warn "${aeerr}"
( rivetit_check_archive "${COMBINED}" ) || drill_fail "${NAME} did not pass the restore input checks (see above)"
UNPACKED="${WORK}/unpacked"; mkdir -p "${UNPACKED}"
tar -xzf "${COMBINED}" -C "${UNPACKED}" --no-same-owner --no-same-permissions
shred -u "${COMBINED}" 2>/dev/null || rm -f "${COMBINED}"
success "Decrypted and unpacked."

# 4. the drill itself (PHP does the restore into the scratch database and every check)
# The settings key travels apart from the archive (backup-<db>-<ts>.settings-key, see backup.sh); use it when it is next to the archive.
# DEST is writable by the web user: only a plain regular file (never a symlink it planted) is picked up, and it is checked again below.
[[ -n "${KEY_FILE}" ]] || { cand="${BACKUP_FILE%.tar.gz.enc}.settings-key"; [[ -f "${cand}" && ! -L "${cand}" ]] && KEY_FILE="${cand}"; }
KEY_ARGS=()
# The web user runs the drill, so it gets its own copy of the unpacked archive and of the key file (root-only originals stay root-only);
# the private work directory is only traversable by it. Everything is shredded by the EXIT trap as before.
# (IT-DS-twin-RR1) from a root-controlled record, never from config.php: as root, no web user means die, not "run the app as root".
APP_OWNER=""; if _rivetit_is_root; then APP_OWNER="$(rivetit_web_user "${APP_DIR}")" || exit 1; fi
if [[ -n "${KEY_FILE}" ]]; then
    rivetit_check_key_file "${KEY_FILE}" "--settings-key-file"
    # rivetit_safe_read_file: lstat first, O_NOFOLLOW|O_NONBLOCK under a timeout, same-inode re-check (a planted FIFO/device/symlink never
    # reaches an open() by root; IT-DS-twin-R2, RR3). The copy is made from what it printed.
    mkdir -p "${WORK}/key"; rivetit_safe_read_file "${KEY_FILE}" 65536 > "${WORK}/key/settings-key" || die "The settings-key file could not be read safely; refusing it."
    [[ -f "${WORK}/key/settings-key" && ! -L "${WORK}/key/settings-key" ]] || die "The settings-key file changed while it was being copied; refusing it."
    chmod 600 "${WORK}/key/settings-key"
    KEY_ARGS=(--settings-key-file="${WORK}/key/settings-key")
fi
if [[ "${EUID}" -eq 0 && -n "${APP_OWNER}" ]]; then
    chown -R -h "${APP_OWNER}" "${UNPACKED}" "${WORK}/key" 2>/dev/null || chown -R -h "${APP_OWNER}" "${UNPACKED}"
    chmod 711 "${WORK}"
fi
# IT-RT18: the web user owns WORK/unpacked and WORK/key from here on, so root never shreds inside them (a directory swapped for a symlink would aim
# root's shred anywhere). The exit hook shreds them AS the app user (what it can reach it already owns); the shared trap then rm -rf's the rest.
_drill_shred_as_owner() {
    [[ -n "${APP_OWNER}" ]] || return 0
    # IT-RT20: WORK/key exists only when a settings-key file was copied; a missing path made find exit 1 and every such drill warned falsely.
    local WORK_KEY_ARG=""; [[ -e "${WORK}/key" ]] && WORK_KEY_ARG="${WORK}/key"
    # IT-RT19: from a neutral directory (the web user may not be able to enter the caller's cwd, which made find do nothing), with -f for read-only files, and a warning on failure.
    ( cd / && as_app_user "${APP_DIR}" find -P "${UNPACKED}" ${WORK_KEY_ARG} -xdev -type f -exec shred -f -u {} + ) >/dev/null 2>&1 || warn "Could not shred every decrypted file as the app user; the shared cleanup removes them."
}
register_exit_hook _drill_shred_as_owner
set +e
as_app_user "${APP_DIR}" "${PHP_BIN}" "${APP_DIR}/cron/restore_drill.php" --trigger=script --extracted-dir="${UNPACKED}" --source-name="${NAME}" --source-mtime="${MTIME}" "${KEY_ARGS[@]}"
rc=$?
set -e
exit "${rc}"
