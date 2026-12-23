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

# RivetIT — single-instance encrypted backup.
#
# Dumps one instance's database (mysqldump), its uploads/ directory
# (user-uploaded contracts/documents/tickets/etc — the content that isn't
# reproducible by re-cloning the git repo), and a small backup-manifest.json
# (installation_id + a fingerprint of config_settings_enc_key; the key itself is
# written to a SEPARATE 0600 file next to the archive, see do_backup() below),
# bundles all of it into one archive, encrypts it, and enforces a retention
# window on old encrypted backups. See deploy/restore.sh for the matching
# restore path.
#
# Meant to be driven by deploy/templates/itflow-backup.{service,timer} (a
# daily systemd timer) or root's own crontab — see this script's own
# argument parsing below for exactly what it needs. It is also called
# directly by deploy/update.sh as the mandatory pre-update backup step.
#
# Exit codes (the systemd unit and cron treat any non-zero as a failed run):
#   0  complete backup
#   1  no usable backup was made
#   3  archive made, the off-site copy failed
#   4  archive made, no table snapshot
#   5  archive made, but the restore tools would refuse its database dump
#   6  archive made, the check of its database dump did not complete
#   7  archive made, uploads/ is not in it (uploads/ is a link); deploy/update.sh goes on with a warning
# When more than one applies: 5 or 6 first, then 3 or 4, then 7.
#
# Usage:
#   backup.sh --app-dir=<path> --passphrase-file=<path> [options]
#   backup.sh --help
#
# Required:
#   --app-dir=<path>            Webroot of the RivetIT instance to
#                               back up (the directory containing config.php).
#   --passphrase-file=<path>    Path to a 600-permission file holding the
#                               encryption passphrase. REQUIRED — this script
#                               refuses to run without it rather than ever
#                               silently writing an unencrypted dump to disk.
#                               The database dump contains password hashes
#                               and this app's own encrypted-but-still-
#                               sensitive credential vault ciphertexts, so an
#                               unencrypted backup is a real exposure, not a
#                               theoretical one.
#
# Options:
#   --retention-days=<N>        Delete encrypted backups older than N days
#                               from --dest. Default: 14.
#   --dest=<dir>                Where encrypted backups are written. Default:
#                               <app-dir>/backups (see the long comment above
#                               cleanup_old_backups() for why sharing that
#                               directory with the app's own admin-panel
#                               backup feature is fine).
#
# Must be run as root (see require_root below): the final encrypted backup
# is deliberately chmod 600, owned root:root — NOT readable by www-data —
# since a webshell that somehow got code execution as www-data should not
# be able to read this instance's entire backup history. That means this
# script itself has to be run by something already running as root: root's
# own crontab, or (the recommended path) the itflow-backup.service systemd
# unit shipped in deploy/templates/, which runs as User=root.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"
rivetit_tools_lock   # never swapped by auto-refresh-tooling.sh while this runs

LOG_FILE="/var/log/itflow-backup.log"

# Recovery additions: checksum file, status report to the app, optional off-site copy (see lib/backup_extras.sh).
# shellcheck source=./lib/backup_extras.sh
source "${SCRIPT_DIR}/lib/backup_extras.sh"

APP_DIR=""
RETENTION_DAYS=14
DEST=""
PASSPHRASE_FILE=""
OFFSITE_ENABLED=0
OFFSITE_DISABLED=0
OFFSITE_CONFIG="/etc/itflow/offsite.conf"
OFFSITE_RETENTION_OVERRIDE=""
RESULT_FILE_ARG=""
SKIP_RETENTION=0

print_help() {
    cat <<'EOF'
RivetIT — single-instance encrypted backup

Usage:
  sudo /usr/local/lib/rivetit/deploy/backup.sh --app-dir=<path> --passphrase-file=<path> [options]

Required:
  --app-dir=<path>           Webroot of the instance to back up (must
                              contain config.php).
  --passphrase-file=<path>   600-permission file holding the encryption
                              passphrase. Refused if missing or not locked
                              down to owner-only access.

Options:
  --retention-days=<N>       Delete encrypted backups older than N days
                              from --dest. Default: 14.
  --dest=<dir>                Directory encrypted backups are written to.
                              Default: <app-dir>/backups.
  --offsite[=<config>]        Also copy each archive (and its .sha256 checksum
                              file) off this machine and apply retention there
                              too. <config> defaults to /etc/itflow/offsite.conf
                              (template: deploy/etc/offsite.conf.example; rclone,
                              S3, SFTP or a mounted directory).
  --no-offsite                Skip the off-site copy even if /etc/itflow/offsite.conf
                              exists (without --offsite/--no-offsite, that file's
                              presence turns the off-site copy on).
  --offsite-retention-days=<N>  Retention for the off-site copies (default: the
                              config's OFFSITE_RETENTION_DAYS, else --retention-days).
  --result-file=<path>        Write the path of the published archive to this file (for
                              callers that must not scan the web-writable --dest).
  --no-retention              Skip the age-based clean-up of old archives in --dest
                              (used by the restore tools' safety backup).
  --help                      Show this help and exit.

Exit codes: 0 ok; 3 off-site copy failed; 4 no table snapshot; 5 the restore tools would refuse the
database dump; 6 the dump check did not complete (its limit is RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT
seconds, default 1800); anything else is a failed backup.

Must be run as root. Every run's outcome (success + file size + duration,
or the specific failure) is logged to /var/log/itflow-backup.log.
EOF
}

parse_args() {
    local arg
    for arg in "$@"; do
        case "${arg}" in
            --app-dir=*)          APP_DIR="${arg#*=}" ;;
            --retention-days=*)   RETENTION_DAYS="${arg#*=}" ;;
            --dest=*)              DEST="${arg#*=}" ;;
            --passphrase-file=*)  PASSPHRASE_FILE="${arg#*=}" ;;
            --offsite)            OFFSITE_ENABLED=1 ;;
            --no-offsite)         OFFSITE_DISABLED=1 ;;
            --offsite=*)          OFFSITE_ENABLED=1; OFFSITE_CONFIG="${arg#*=}" ;;
            --offsite-retention-days=*) OFFSITE_RETENTION_OVERRIDE="${arg#*=}" ;;
            --result-file=*)      RESULT_FILE_ARG="${arg#*=}" ;;
            --no-retention)       SKIP_RETENTION=1 ;;
            --help|-h)
                print_help
                exit 0
                ;;
            *)
                print_help
                die "Unknown option: ${arg}"
                ;;
        esac
    done
}

validate_args() {
    [[ -n "${APP_DIR}" ]] || { print_help; die "--app-dir is required."; }
    [[ "${APP_DIR}" == /* ]] || die "--app-dir must be an absolute path (got: ${APP_DIR})"
    [[ -d "${APP_DIR}" ]] || die "--app-dir '${APP_DIR}' does not exist or is not a directory."
    [[ -f "${APP_DIR}/config.php" ]] || die "No config.php found under ${APP_DIR} — is this an installed RivetIT instance? (delete a partial install and re-run deploy/install.sh, or point --app-dir at the correct instance)."

    [[ -n "${PASSPHRASE_FILE}" ]] || { print_help; die "--passphrase-file is required — refusing to run without an encryption passphrase rather than silently writing an unencrypted database dump to disk."; }
    [[ -f "${PASSPHRASE_FILE}" ]] || die "--passphrase-file '${PASSPHRASE_FILE}' does not exist."

    local pf_perm
    pf_perm="$(stat -c '%a' "${PASSPHRASE_FILE}")"
    if [[ "${pf_perm: -2}" != "00" ]]; then
        die "--passphrase-file '${PASSPHRASE_FILE}' has permissions ${pf_perm} (group/other can access it). Expected 600, owner-only — this file gates the key that decrypts every backup this instance has ever taken. Fix with: chmod 600 '${PASSPHRASE_FILE}'"
    fi

    [[ "${RETENTION_DAYS}" =~ ^[0-9]+$ ]] || die "--retention-days must be a non-negative integer (got: '${RETENTION_DAYS}')."

    if [[ -z "${DEST}" ]]; then
        DEST="${APP_DIR}/backups"
    fi

    # The default off-site config being present is the opt-in, so an existing systemd unit needs no edit: drop the file in place.
    if [[ "${OFFSITE_ENABLED}" -eq 0 && "${OFFSITE_DISABLED}" -eq 0 && -f "${OFFSITE_CONFIG}" ]]; then
        OFFSITE_ENABLED=1
    fi
    # an if, not "[[ ]] && ...": as the LAST statement a false test made validate_args return 1 and set -e ended every run without --no-offsite before it dumped anything
    if [[ "${OFFSITE_DISABLED}" -eq 1 ]]; then OFFSITE_ENABLED=0; fi
    return 0
}

setup_logging() {
    touch "${LOG_FILE}"
    chmod 640 "${LOG_FILE}"
    chown root:root "${LOG_FILE}"
    # Every run's narration lands in both places: the terminal (useful when
    # run by hand) and the persistent logfile (what a systemd timer / cron
    # run leaves behind for later inspection or monitoring to grep). No
    # set -x here, unlike install.sh — every command below that touches a
    # secret already keeps it off argv (defaults-extra-file, -pass file:),
    # so nothing needs to be hidden from tracing, but a full command trace
    # would just add noise against the "log the outcome" ask this script
    # actually has.
    exec > >(tee -a "${LOG_FILE}") 2>&1
    BACKUP_LOG_ACTIVE=1
}

# PBKDF2 iterations for the archive passphrase (OpenSSL's own default is 10000).
BACKUP_PBKDF2_ITER=600000

# write_settings_key_file(path): writes the instance's config_settings_enc_key to a
# separate file, mode 0600 root:root, created without ever being group/world
# readable. Empty key (config.php without one) writes nothing and warns.
write_settings_key_file() {
    local path="$1"
    if [[ -z "${SETTINGS_ENC_KEY}" ]]; then
        warn "config.php has no \$config_settings_enc_key; no settings-key file written."
        return 0
    fi
    if [[ ! "${SETTINGS_ENC_KEY}" =~ ^[[:xdigit:]]{32,128}$ ]]; then   # IT-RT18: never write attacker-shaped text as root
        warn "The settings-encryption key is not a 32-128 character hex string; no settings-key file written."
        return 0
    fi
    ( umask 077; : > "${path}" )
    chmod 600 "${path}"
    # backup.sh itself always runs as root (require_root); the guard only lets tests source and exercise this function.
    if [[ "${EUID}" -eq 0 ]]; then chown root:root "${path}"; fi
    # The key travels in the environment, never on argv (visible in /proc/<pid>/cmdline): IT-DS-131.
    RIVETIT_KEY_IN="${SETTINGS_ENC_KEY}" php -r '
        $key = (string) getenv("RIVETIT_KEY_IN");
        $fp = substr(hash("sha256", "rivetit-settings-key-fingerprint|v1|" . $key), 0, 16);
        file_put_contents($argv[2],
            "# RivetIT settings-encryption key for " . $argv[1] . "\n" .
            "# fingerprint: " . $fp . "\n" .
            "# Keep this file OFF the server, apart from the archive and from the backup passphrase.\n" .
            $key . "\n");
    ' -- "$(basename "${path}" .settings-key).tar.gz.enc" "${path}"
    success "Settings-encryption key written to ${path} (0600). Move it off this server; it is deliberately NOT inside the archive."
}

# cleanup_old_backups(): enforces --retention-days on this script's OWN
# output (backup-*.enc) in --dest. When --dest is left at its default
# (<app-dir>/backups), that directory is shared with the app's own built-in
# admin-panel backup feature (admin/post/backup.php), which writes its own
# unencrypted dumps/zips there under different names — this only ever
# touches files matching this script's own backup-*.enc naming, so the two
# features coexist without either one deleting the other's files.
cleanup_old_backups() {
    info "Enforcing retention: removing backup-*.enc older than ${RETENTION_DAYS} day(s) from ${DEST_SHOWN:-${DEST}}..."
    local -a deleted=()
    # IT-RT15: a run of refused nightly dumps used to age out every restorable archive (retention counted age only). The newest archive that is NOT marked
    # <archive>.unrestorable is kept whatever its age; refused archives age out normally.
    # IT-RT16: one newest-restorable archive PER INSTANCE (the name before the timestamp): a shared --dest holding several instances' archives kept only the one newest of all
    local f k
    local -A keep=()
    while IFS= read -r -d '' f; do
        # a marker counts only as a plain file (never through a symlink)
        if [[ -f "${f}.unrestorable" && ! -L "${f}.unrestorable" ]]; then continue; fi
        # an archive without uploads/ is never the one that is kept in place of a complete one
        if [[ -f "${f}.nouploads" && ! -L "${f}.nouploads" ]]; then continue; fi
        k="$(basename -- "${f}")"
        if [[ "${k}" == *-[0-9]*T[0-9]*Z.tar.gz.enc ]]; then k="${k%-[0-9]*T[0-9]*Z.tar.gz.enc}"; else k="-"; fi
        if [[ -z "${keep[${k}]:-}" || "${f}" -nt "${keep[${k}]}" ]]; then keep["${k}"]="${f}"; fi
    done < <(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.enc' -print0)
    local is_kept
    while IFS= read -r -d '' f; do
        is_kept=0
        for k in "${!keep[@]}"; do if [[ "${keep[${k}]}" == "${f}" ]]; then is_kept=1; fi; done
        if [[ "${is_kept}" -eq 1 ]]; then
            info "Keeping ${f##*/} past the retention window: it is the newest backup of its instance whose database dump the restore tools accept."
            continue
        fi
        deleted+=("$(basename "${f}")")
        # IT-RT16: retention runs after the archive is published and must never end the run (a directory the web user planted at <archive>.unrestorable made
        # "rm -f" fail and set -e stop the run before the checksum / off-site copy): every removal here is best effort.
        rm -f -- "${f}" 2>/dev/null || warn "retention: could not remove ${f##*/}"
        if [[ -e "${f}.unrestorable" || -L "${f}.unrestorable" ]]; then rm -f -- "${f}.unrestorable" 2>/dev/null || warn "retention: could not remove ${f##*/}.unrestorable"; fi
    done < <(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.enc' -mtime "+${RETENTION_DAYS}" -print0)

    if [[ "${#deleted[@]}" -gt 0 ]]; then
        info "Deleted ${#deleted[@]} backup(s) older than ${RETENTION_DAYS}d: ${deleted[*]}"
    else
        info "No backups older than ${RETENTION_DAYS} day(s) to delete."
    fi
    # IT-RT17: a safety backup's <archive>.passphrase sidecar (restore_admin_zip.sh) ages out with its archive; one whose archive is gone is removed too
    # (best effort, plain files only: never through a symlink)
    while IFS= read -r -d '' f; do
        if [[ ! -e "${f%.passphrase}" ]]; then rm -f -- "${f}" 2>/dev/null || warn "retention: could not remove ${f##*/}"; fi
    done < <(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.enc.passphrase' -print0)
    # markers whose archive is gone
    while IFS= read -r -d '' f; do
        if [[ ! -e "${f%.unrestorable}" ]]; then rm -f -- "${f}" 2>/dev/null || warn "retention: could not remove ${f##*/}"; fi
    done < <(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.enc.unrestorable' -print0)
    while IFS= read -r -d '' f; do
        if [[ ! -e "${f%.nouploads}" ]]; then rm -f -- "${f}" 2>/dev/null || warn "retention: could not remove ${f##*/}"; fi
    done < <(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.enc.nouploads' -print0)
    # The settings-key files that belong to those archives age out with them.
    # (never the one that belongs to a kept archive: the key is what makes that archive's settings recoverable)
    while IFS= read -r -d '' f; do
        is_kept=0
        for k in "${!keep[@]}"; do if [[ "${keep[${k}]%.tar.gz.enc}.settings-key" == "${f}" ]]; then is_kept=1; fi; done
        if [[ "${is_kept}" -eq 0 ]]; then rm -f -- "${f}" 2>/dev/null || warn "retention: could not remove ${f##*/}"; fi
    done < <(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.settings-key' -mtime "+${RETENTION_DAYS}" -print0)
    # Staging directories left behind by a run that was killed (only root-owned ones; a SIGKILL skips the EXIT trap).
    # (the stage root is root-owned and web-unwritable; the old location inside ${DEST} is swept too, root-owned entries only)
    find "$(rivetit_stage_root)" -maxdepth 1 -type d -user root \( -name '.stage.*' -o -name '.snap.*' \) -mtime +1 -exec rm -rf -- {} + 2>/dev/null || true
    find "${DEST}" -maxdepth 1 -type d -user root -name '.stage.*' -mtime +1 -exec rm -rf -- {} + 2>/dev/null || true
}

do_backup() {
    local start_ts end_ts duration
    start_ts="$(date +%s)"

    rivetit_in_dir "${APP_DIR}" "${DEST}" true \
        || die "Cannot use ${DEST} for backups: it, or a folder above it inside ${APP_DIR}, is a link or not a folder. To keep backups on another disk, use a bind mount or --dest=<folder outside the application>. No backup was made."

    # Everything root writes while the backup runs goes into a fresh, root-only staging directory INSIDE ${DEST} (same filesystem, so the
    # final names are published with an atomic rename). ${DEST} is normally writable by the web user, and the intermediate names are
    # predictable (timestamp to the second): writing them straight into ${DEST} let that user plant symlinks that root's `: >`, chmod,
    # mysqldump, table snapshot and shred would then follow (IT-DS-twin-R11, the MSP-DS-19 pattern). mktemp -d creates the directory with
    # O_EXCL semantics, mode 0700, owned by root: the web user cannot enter it, and it also cannot hold a snapshot written as the web user
    # (backup_make_snapshot hands the app a temp file of its own for that instead).
    local stage
    STAGE_ROOT="$(rivetit_stage_root)"
    stage="$(mktemp -d -p "${STAGE_ROOT}" .stage.XXXXXXXXXX)"
    chmod 700 "${stage}"
    register_tmpfile "${stage}"

    local timestamp
    timestamp="$(date -u +%Y%m%dT%H%M%SZ)"
    local sql_file="${stage}/backup-${DB_NAME}-${timestamp}.sql"
    local combined="${stage}/backup-${DB_NAME}-${timestamp}.tar.gz"
    local staged_enc="${combined}.enc"
    local encrypted="${DEST}/backup-${DB_NAME}-${timestamp}.tar.gz.enc"
    local staged_key="${stage}/backup-${DB_NAME}-${timestamp}.settings-key"
    local keyfile="${DEST}/backup-${DB_NAME}-${timestamp}.settings-key"

    # Pre-create both intermediates chmod 600 BEFORE anything writes to
    # them. A plain `mysqldump > file` / `tar -czf file ...` creates the
    # file fresh via O_CREAT, which applies the process umask (typically
    # leaving it group/world-readable) — but open() only applies that mode
    # when it actually CREATES the file; if the file already exists with
    # tighter permissions, writing into it does not loosen them. So these
    # dumps are never even briefly world/group-readable on disk, not just
    # "cleaned up eventually" once encryption finishes.
    : > "${sql_file}"
    chmod 600 "${sql_file}"
    register_tmpfile "${sql_file}"

    : > "${combined}"
    chmod 600 "${combined}"
    register_tmpfile "${combined}"

    info "Dumping database '${DB_NAME}'..."
    local defaults_file
    defaults_file="$(mktemp)"
    chmod 600 "${defaults_file}"
    register_tmpfile "${defaults_file}"
    cat > "${defaults_file}" <<EOF
[client]
host=${DB_HOST}
user=${DB_USER}
password=${DB_PASS}
$(rivetit_server_options)
EOF

    # The rewrite turns DEFINER=`user`@`host` in view/trigger/routine headers into CURRENT_USER, so the dump imports under any account.
    if ! mysqldump --defaults-file="${defaults_file}" \
        --single-transaction --quick --routines --triggers \
        "${DB_NAME}" | php -d memory_limit=1G "${SCRIPT_DIR}/lib/sql_restore.php" rewrite > "${sql_file}"; then
        die "mysqldump failed for database '${DB_NAME}'. No encrypted backup was produced this run; the (600, root-only) partial dump will be shredded on exit."
    fi
    success "Database dump complete ($(du -h "${sql_file}" | awk '{print $1}'))."

    # IT-RT10: the restore tools read db.sql through deploy/lib/sql_dump_filter.php and refuse what it does not accept (a /* comment */ inside a trigger or
    # routine body, a DEFINER of another account ...). Only the in-app backup ran that check at backup time, so a CLI backup showed the problem on the day of
    # the restore. Run it now; the verdict is a warning (the backup is still written: it is the only copy of the data), not a failure.
    if command_exists "${PHP_BIN:-php}" && [[ -f "${SCRIPT_DIR}/lib/sql_dump_filter.php" ]]; then
        local filter_ver filter_out filter_rc=0
        filter_ver="$(mysql --defaults-file="${defaults_file}" -N -B -e 'SELECT VERSION()' 2>/dev/null | head -n1 || true)"
        # IT-RT13: with the restore's own context (schemas, DEFINER / privileges of the account, binary-log gate), not a bare run of the filter; when that helper cannot
        # get its context (the server is unreachable for it) it exits 71 / 72 and the bare run below is the fallback, so the check never gets weaker than before
        filter_out="$(rivetit_backup_dump_check "${defaults_file}" "${sql_file}" "${DB_NAME}" "${PHP_BIN:-php}")" || filter_rc=$?
        if [[ ${filter_rc} -ge 70 && ${filter_rc} -le 72 ]]; then
            filter_rc=0
            filter_out="$(timeout "${RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT:-1800}" "${PHP_BIN:-php}" -d memory_limit=512M "${SCRIPT_DIR}/lib/sql_dump_filter.php" --server-version="${filter_ver}" "${sql_file}" 2>&1)" || filter_rc=$?
        fi
        if [[ ${filter_rc} -eq 3 ]]; then
            warn "This backup was written, but the restore tools would REFUSE its database dump: ${filter_out:0:400}. Open the dump at the line it names, fix that object (or restore with the in-app tools) and back up again."
            # IT-RT12: record it where the application shows backup status (like the in-app backup does) instead of only a log line; the backup itself is still written.
            # IT-RT13: kept in BACKUP_DUMP_CHECK_ERROR and sent by the run's final report (an early report latched the one-report guard and hid the real outcome)
            BACKUP_DUMP_CHECK_ERROR="the backup was written, but its database dump would be refused by the restore tools: ${filter_out:0:300}"
            BACKUP_DUMP_CHECK_KIND="refused"
        elif [[ ${filter_rc} -ne 0 ]]; then
            # IT-RT12: a checker that could not run (usage error, PHP fatal, out of memory) is not a pass: it used to fall through silently
            warn "The restore check of this database dump did not complete (exit ${filter_rc}): ${filter_out:0:300}. Test the backup with the restore drill."
            BACKUP_DUMP_CHECK_ERROR="the restore check of the database dump did not complete (exit ${filter_rc})"
            BACKUP_DUMP_CHECK_KIND="incomplete"
        fi
    fi

    # backup-manifest.json travels inside the encrypted archive alongside the
    # dump. It carries a FINGERPRINT of config_settings_enc_key, not the key:
    # that key lives only in config.php (which this script does not back up)
    # and it unlocks every SMTP/IMAP password, RMM/webhook secret and the
    # wrapped credential-vault master key in the dump, so it must not travel
    # in the same file as the data it unlocks. The key itself is written to a
    # separate 0600 root-only file next to the archive (see below); copy that
    # file OFF this server, apart from the archive and from the passphrase.
    # deploy/restore.sh takes it back with --settings-key-file (or finds it
    # next to the archive) and checks it against the manifest fingerprint.
    local manifest_file="${stage}/backup-manifest.json"
    : > "${manifest_file}"
    chmod 600 "${manifest_file}"
    register_tmpfile "${manifest_file}"
    RIVETIT_KEY_IN="${SETTINGS_ENC_KEY}" php -r '
        $key = (string) getenv("RIVETIT_KEY_IN");
        $data = [
            "schema_version"               => 2,
            "db_name"                      => $argv[1],
            "installation_id"              => $argv[2],
            "settings_enc_key_fingerprint" => $key === "" ? "" : substr(hash("sha256", "rivetit-settings-key-fingerprint|v1|" . $key), 0, 16),
            "backup_timestamp"             => $argv[3],
        ];
        file_put_contents($argv[4], json_encode($data, JSON_PRETTY_PRINT));
    ' -- "${DB_NAME}" "${INSTALLATION_ID}" "${timestamp}" "${manifest_file}"

    # Table snapshot for the restore drill (names + counts only); the backup is complete without it.
    local snapshot_file="${stage}/table-snapshot.json"
    register_tmpfile "${snapshot_file}"
    local -a snapshot_member=()
    if backup_make_snapshot "${snapshot_file}"; then snapshot_member=("$(basename "${snapshot_file}")"); fi

    # RivetCore 1.0.0-rc.41 (issue #89 phase 4): the RMM hot tables, ONLY when the data store setting says 'postgres' (docs/rmm/POSTGRES.md
    # section 8). Travels inside this SAME encrypted archive (as rmm-postgres.dump) rather than a second file, so the existing retention,
    # checksum and off-site copy already cover it with no change to them.
    local pg_file="${stage}/rmm-postgres-${timestamp}.dump"
    register_tmpfile "${pg_file}"
    local -a pg_member=()
    local pg_rc=0
    backup_postgres_dump "${pg_file}" || pg_rc=$?
    if [[ ${pg_rc} -eq 0 ]]; then
        pg_member=("$(basename "${pg_file}")")
        # shellcheck disable=SC2034  # read by backup_report_status in lib/backup_extras.sh
        BACKUP_PG_INCLUDED=1   # reported to the application (backup_runs.run_stores): only a dump that is really in the archive is claimed
        # BackupHook's guidance: record the descriptor (never the password) in the manifest so a restore knows a second database
        # travelled with this archive.
        php -r '
            $m = json_decode(file_get_contents($argv[1]), true) ?: [];
            $m["rmm_data_store"] = "postgres";
            $m["rmm_postgres_member"] = $argv[2];
            file_put_contents($argv[1], json_encode($m, JSON_PRETTY_PRINT));
        ' -- "${manifest_file}" "$(basename "${pg_file}")"
    elif [[ ${pg_rc} -ne 1 ]]; then
        die "The RMM PostgreSQL dump failed (see above); aborting rather than writing an incomplete backup."
    fi

    info "Bundling the database dump with ${APP_DIR}/uploads into ${combined}..."
    local -a tar_members=(-C "$(dirname "${sql_file}")" "$(basename "${sql_file}")" "$(basename "${manifest_file}")" "${snapshot_member[@]}" "${pg_member[@]}")
    backup_bundle "${combined}" "${APP_DIR}" "${tar_members[@]}"
    success "Archive bundled ($(du -h "${combined}" | awk '{print $1}'))."

    info "Encrypting archive..."
    # Encrypt-then-MAC (IT-DS-8): AES-256-CBC + HMAC-SHA256 over the ciphertext, keys derived separately from the passphrase
    # (PBKDF2, ${BACKUP_PBKDF2_ITER} iterations, then HKDF). restore.sh / restore_drill.sh verify the tag before decrypting anything.
    if ! "${PHP_BIN:-php}" "${SCRIPT_DIR}/lib/backup_ae.php" encrypt "${PASSPHRASE_FILE}" "${combined}" "${staged_enc}" "${BACKUP_PBKDF2_ITER}"; then
        rm -f "${staged_enc}"
        die "Encryption failed. No usable backup was produced this run; the unencrypted intermediates will be shredded on exit, nothing sensitive was left on disk."
    fi

    # The unencrypted sql_file/combined are shredded by common.sh's shared
    # EXIT trap (they were register_tmpfile'd above) — no separate cleanup
    # needed here, and it fires whether this function returns normally or
    # the script dies partway through a later step.
    chmod 600 "${staged_enc}"
    chown root:root "${staged_enc}"
    # Publish with rename(2): a symlink the web user planted at the final name is replaced, never followed.
    rivetit_publish "${staged_enc}" "${encrypted}"
    # IT-RT16: tell a caller which archive THIS run published (it must not find it by scanning the web-writable folder)
    if [[ -n "${RESULT_FILE_ARG}" ]]; then
        # IT-RT17: root writes this file: never through a name that is a symlink or a directory, and never by truncating something that was already there (a plain
        # ">" followed a planted symlink and truncated its target). The old name is unlinked (unlink never follows) and the new file is created O_EXCL (noclobber).
        if [[ -d "${RESULT_FILE_ARG}" ]] || ! rm -f -- "${RESULT_FILE_ARG}" 2>/dev/null || ! ( set -C; umask 077; printf '%s\n' "${encrypted}" > "${RESULT_FILE_ARG}" ) 2>/dev/null; then
            warn "Could not write --result-file ${RESULT_FILE_ARG} (a directory or a link is in the way, or the folder is not writable); the archive itself is fine."
        fi
    fi

    # IT-RT15: the marker retention reads (see cleanup_old_backups); written beside the archive, never inside it
    if [[ "${BACKUP_DUMP_CHECK_KIND}" == "refused" ]]; then
        # written in the root-only staging directory and published with rivetit_publish (rename/link, never a write THROUGH a name the web user may have planted a symlink at)
        local staged_marker="${stage}/marker.unrestorable"
        printf 'the restore tools refuse this archive'"'"'s database dump\n' > "${staged_marker}"
        # rivetit_publish die()s (exit 1) on failure, which "|| true" cannot catch: a subshell turns that into a warning
        ( rivetit_publish "${staged_marker}" "${encrypted}.unrestorable" ) || warn "Could not publish the .unrestorable marker next to ${encrypted##*/} (something is in the way); the archive itself is fine."
    fi

    if [[ -n "${BACKUP_UPLOADS_ERROR}" ]]; then
        printf 'uploads/ is not in this archive\n' > "${stage}/marker.nouploads"
        ( rivetit_publish "${stage}/marker.nouploads" "${encrypted}.nouploads" ) || warn "Could not publish the .nouploads marker next to ${encrypted##*/}."
    fi

    write_settings_key_file "${staged_key}"
    if [[ -f "${staged_key}" ]]; then
        rivetit_publish "${staged_key}" "${keyfile}"
    fi

    end_ts="$(date +%s)"
    duration=$(( end_ts - start_ts ))
    local size_human
    size_human="$(du -h "${encrypted}" | awk '{print $1}')"

    BACKUP_RESULT_FILE="${encrypted}"
    # root's own copy, in the staging folder: the checksum, the report and the off-site copy use this one, not the published name
    # shellcheck disable=SC2034  # read by lib/backup_extras.sh
    BACKUP_OWN_FILE="${staged_enc}"
    if [[ -n "${BACKUP_UPLOADS_ERROR}" ]]; then
        error "Backup written WITHOUT uploads/: ${encrypted} (${size_human}, ${duration}s). ${BACKUP_UPLOADS_ERROR}"
    else
        success "Backup complete: ${encrypted} (${size_human}, ${duration}s)"
    fi
    log "BACKUP OK database=${DB_NAME} file=${encrypted} size=${size_human} duration=${duration}s"

    if [[ "${SKIP_RETENTION}" -eq 1 ]]; then
        info "Retention skipped (--no-retention)."
    elif [[ -n "${BACKUP_UPLOADS_ERROR}" ]]; then
        # older archives may be the only ones that hold the files
        warn "Retention skipped: this backup has no uploads/, so older backups are kept."
    else
        # from inside the folder, by plain name (rivetit_in_dir): a folder put in its place meanwhile is not touched
        rivetit_in_dir "${APP_DIR}" "${DEST}" rivetit_by_name cleanup_old_backups || warn "Retention clean-up failed; the backup itself is complete."
    fi
}

main() {
    # IT-RT16: registered FIRST, so a run that dies in require_root / validate_args / setup_logging / read_app_config is recorded as a failed run too (it used to leave no trace
    # in the log or in the app's backup_runs; the hook does nothing until APP_DIR names a real instance)
    register_exit_hook backup_exit_hook
    parse_args "$@"
    require_root "$@"
    validate_args
    setup_logging

    info "=== RivetIT backup starting for ${APP_DIR} ==="
    read_app_config "${APP_DIR}"
    # Called as a plain statement, deliberately NOT as `if ! do_backup;
    # then ...` — bash suspends `set -e` for the ENTIRE body of a function
    # called as an if/while condition, not just its final return value, so
    # wrapping it that way would silently swallow a failure in any command
    # inside do_backup that isn't individually guarded with its own
    # `if ! ...; then die; fi` (mysqldump/tar/openssl are; a handful of
    # simpler steps like `mkdir -p` are not). Calling it as a bare statement
    # keeps normal `set -e` propagation intact for the whole function, and
    # do_backup's own die() calls already log a specific, actionable message
    # for every failure that matters before this script exits non-zero.
    do_backup
    backup_post_steps
}

# Run only when executed, not when sourced (tests/backup_passphrase.php sources this file to exercise its functions).
if [[ "${BASH_SOURCE[0]}" == "${0}" ]]; then
    main "$@"
fi
