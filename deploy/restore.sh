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

# RivetIT — restore an encrypted deploy/backup.sh archive.
#
# The counterpart backup.sh never had: decrypts a backup-*.tar.gz.enc
# produced by deploy/backup.sh, then overwrites the target instance's
# database and uploads/ with what's inside. This is the "new server, only
# have my offsite encrypted backup" disaster-recovery path — run
# deploy/install.sh first to stand up a fresh, empty instance (packages, db,
# vhost, first-run setup), then point this script at the backup to restore
# into it.
#
# Usage:
#   restore.sh --app-dir=<path> --backup=<path> --passphrase-file=<path> --confirm-restore [options]
#   restore.sh --help
#
# Required:
#   --app-dir=<path>            Webroot of the ALREADY-INSTALLED instance to
#                               restore into (must contain config.php — run
#                               deploy/install.sh first on a fresh box).
#   --backup=<path>             Path to the backup-*.tar.gz.enc file to
#                               restore (produced by deploy/backup.sh).
#   --passphrase-file=<path>    600-permission file holding the passphrase
#                               that encrypted --backup. Also used, unless
#                               --no-pre-restore-backup-confirmed is passed,
#                               to take a safety backup of --app-dir's
#                               CURRENT state before it's overwritten.
#   --confirm-restore            Required, no-value acknowledgment that this
#                               REPLACES every table in the target database
#                               and everything under --app-dir/uploads with
#                               what's in --backup. Refuses to run without it
#                               — there is no interactive y/n prompt anywhere
#                               in this tooling to accidentally click through.
#
# Options:
#   --no-pre-restore-backup-confirmed
#                               Explicit opt-out of the pre-restore safety
#                               backup. Only use this if --app-dir has
#                               nothing worth keeping (e.g. it was just
#                               created by install.sh and never used) or the
#                               box is critically low on disk space.
#   --strict-safety-backup       Stop (as before) when the safety backup was written but backup.sh
#                               reports a problem with it (exit 3-6, e.g. 5 = its database dump
#                               would be refused; 7 = uploads/ not in it, which is otherwise accepted
#                               only when --backup holds no uploads/). Default: warn loudly and go on.
#   --unattended                 Cron-friendly: output goes to
#                               /var/log/itflow-restore.log only. Without
#                               this flag, output goes to both the terminal
#                               and the logfile.
#   --help                       Show this help and exit.
#
# Must be run as root — needs to read config.php's db credentials, write
# root-owned temp files, and re-chown uploads/ back to www-data afterward.
#
# What it does NOT do: stop php-fpm, put the site in any kind of maintenance
# mode, or touch cron. mysqldump's own dumps are taken --single-transaction,
# so importing one is consistent even against a live schema, but a ticket
# automation rule or a user editing a record mid-restore can still race the
# import. For a real disaster-recovery drill this is moot (nothing is live
# yet); for a "restore over a running instance" scenario, stop traffic to it
# first if you can.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"
rivetit_tools_lock   # never swapped by auto-refresh-tooling.sh while this runs
# shellcheck source=./lib/restore_guard.sh
source "${SCRIPT_DIR}/lib/restore_guard.sh"
# shellcheck source=./lib/version_check.sh
source "${SCRIPT_DIR}/lib/version_check.sh"

LOG_FILE="/var/log/itflow-restore.log"

APP_DIR=""
BACKUP_FILE=""
PASSPHRASE_FILE=""
# SETTINGS_KEY_FILE is declared in lib/common.sh (read_manifest_dir uses it).
CONFIRM_RESTORE=0; ALLOW_UNAUTH=0
NO_PRE_RESTORE_BACKUP_CONFIRMED=0
STRICT_SAFETY_BACKUP=0
UNATTENDED=0
CONFIRM_DATABASE=""

# Populated later by read_app_config() / decrypt_and_extract() / read_manifest().
DB_HOST=""
DB_USER=""
DB_PASS=""
DB_NAME=""
INSTALLATION_ID=""
SETTINGS_ENC_KEY=""
EXTRACT_DIR=""
SQL_FILE=""
DECRYPTED_WITH=""
MANIFEST_SETTINGS_ENC_KEY=""

print_help() {
    cat <<'EOF'
RivetIT — restore an encrypted deploy/backup.sh archive

Usage:
  sudo /usr/local/lib/rivetit/deploy/restore.sh --app-dir=<path> --backup=<path> \
      --passphrase-file=<path> --confirm-restore [options]

Required:
  --app-dir=<path>            Webroot of the already-installed instance to
                              restore into (must contain config.php).
  --backup=<path>             Path to the backup-*.tar.gz.enc file to restore.
  --passphrase-file=<path>    600-permission file holding the decryption
                              passphrase. Also used for the pre-restore
                              safety backup unless opted out (see below).
  --allow-unauthenticated      Accept an archive in the OLD unauthenticated format (written before IT-DS-8). New archives are
                               integrity-checked before decrypting; this flag skips that for old ones, with a warning.
  --confirm-restore            Required acknowledgment that this overwrites
                              the target database and uploads/ entirely.

Options:
  --key-file=<path>           Offline copy of the Core crypto key file (keys.json). Installed at
                              --key-file-dest (default /etc/rivetit/keys.json), 0640. The archive never
                              contains it: keep it apart from the dump and the passphrase.
  --settings-key-file=<path>  File holding the original config_settings_enc_key
                              (backup.sh writes <archive>.settings-key next to
                              each archive; that sidecar is picked up automatically
                              when it sits next to --backup). Archives made before
                              the key moved out of the archive still carry it in
                              their manifest and need no file.
  --no-pre-restore-backup-confirmed
                              Skip taking a safety backup of --app-dir's
                              current state before overwriting it.
  --strict-safety-backup      Stop the restore when the safety backup was written but backup.sh
                              reports a problem with it (exit 3-6, e.g. 5 = its database dump would
                              be refused, or 7 = uploads/ not in it). Default: warn loudly and go on (the archive is kept).
  --skip-test-import           Do not test-import the dump on an isolated database server before touching the
                              target. Default: a private temporary server is started for it (or the one named
                              by RIVETIT_RESTORE_SCRATCH_DEFAULTS), so a dump that passes the statement check
                              but fails in the server is refused before anything is dropped.
  --restore-even-if-version-unknown
                              The restore first compares the backup's database version with the installed code: a newer backup is
                              refused (exit 20, nothing changed), an older one is restored and the database update must be run.
                              This option restores a backup even when the two versions cannot be compared. It never allows a newer one.
  --unattended                 Cron-friendly: log file only, no terminal echo.
  --confirm-database=<name>   Needed when the target database holds data and is not marked as this
                              installation's own (without it you are asked to type the name).
  --help                       Show this help and exit.

Steps performed, in order: pre-restore safety backup (or confirmed skip) ->
decrypt + extract --backup -> import its database dump -> replace
--app-dir/uploads with its uploads/ -> restore ownership/permissions ->
apply the backup's settings-encryption key to config.php, if its manifest
has one (see backup.sh; backups taken before this existed have no manifest
and print a warning instead - SMTP/IMAP/RMM/webhook secrets will need to be
re-entered by hand in that case).

To test a backup without touching a real instance, point --app-dir at a
disposable one instead - e.g. scripts/setup_cli.php --config-only against a
scratch database gives you a throwaway config.php to restore into and
inspect, then delete.
EOF
}

parse_args() {
    local arg
    for arg in "$@"; do
        case "${arg}" in
            --app-dir=*)              APP_DIR="${arg#*=}" ;;
            --backup=*)                BACKUP_FILE="${arg#*=}" ;;
            --passphrase-file=*)      PASSPHRASE_FILE="${arg#*=}" ;;
            --settings-key-file=*)    SETTINGS_KEY_FILE="${arg#*=}" ;;
            --key-file=*)             KEY_FILE_RESTORE="${arg#*=}" ;;
            --key-file-dest=*)        KEY_FILE_DEST="${arg#*=}" ;;
            --confirm-restore)         CONFIRM_RESTORE=1 ;;
            --allow-unauthenticated)   ALLOW_UNAUTH=1 ;;
            --no-pre-restore-backup-confirmed) NO_PRE_RESTORE_BACKUP_CONFIRMED=1 ;;
            --strict-safety-backup)    STRICT_SAFETY_BACKUP=1 ;;
            --confirm-database=*)     CONFIRM_DATABASE="${arg#*=}" ;;
            --unattended)               UNATTENDED=1 ;;
            --skip-test-import)         RESTORE_SKIP_TEST_IMPORT=1 ;;
            --restore-even-if-version-unknown) RESTORE_UNKNOWN_VERSION_OK=1 ;;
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
    [[ -f "${APP_DIR}/config.php" ]] || die "No config.php found under ${APP_DIR} — this restore script overwrites an EXISTING instance's data, it does not create one. Run deploy/install.sh first, then re-run this against the resulting --app-dir."

    [[ -n "${BACKUP_FILE}" ]] || { print_help; die "--backup is required."; }
    [[ -f "${BACKUP_FILE}" ]] || die "--backup '${BACKUP_FILE}' does not exist."

    [[ -n "${PASSPHRASE_FILE}" ]] || { print_help; die "--passphrase-file is required."; }
    [[ -f "${PASSPHRASE_FILE}" ]] || die "--passphrase-file '${PASSPHRASE_FILE}' does not exist."
    local pf_perm
    pf_perm="$(stat -c '%a' "${PASSPHRASE_FILE}")"
    if [[ "${pf_perm: -2}" != "00" ]]; then
        die "--passphrase-file '${PASSPHRASE_FILE}' has permissions ${pf_perm} (group/other can access it). Expected 600, owner-only. Fix with: chmod 600 '${PASSPHRASE_FILE}'"
    fi

    if [[ "${CONFIRM_RESTORE}" -ne 1 ]]; then
        print_help
        die "Refusing to run without --confirm-restore. This REPLACES every table in ${APP_DIR}'s database and everything under ${APP_DIR}/uploads with the contents of ${BACKUP_FILE}. Re-run with --confirm-restore once you're sure."
    fi

    command_exists openssl || die "openssl is required to decrypt --backup but is not on PATH."
    command_exists mysql || die "The mysql client is required to import the database dump but is not on PATH."
    mysql_require_sandbox
    command_exists rsync || die "rsync is required to restore uploads/ but is not on PATH. Install it: apt-get install rsync"
}

setup_logging() {
    touch "${LOG_FILE}"
    chmod 640 "${LOG_FILE}"
    chown root:root "${LOG_FILE}"
    if [[ "${UNATTENDED}" -eq 1 ]]; then
        exec >> "${LOG_FILE}" 2>&1
    else
        exec > >(tee -a "${LOG_FILE}") 2>&1
    fi
}

# DB_HOST/DB_USER/DB_PASS/DB_NAME/INSTALLATION_ID/SETTINGS_ENC_KEY are
# populated by lib/common.sh's shared read_app_config() (same helper
# backup.sh uses to write its manifest in the first place). Only the DB_*
# fields are actually used below — INSTALLATION_ID/SETTINGS_ENC_KEY here
# describe the TARGET's current config, not the backup being restored; see
# read_manifest() for the backup's own settings_enc_key.

# run_pre_restore_backup(): same mandatory-safety-net idiom update.sh uses
# for updates — this is the same kind of destructive step, so it gets the
# same "back up first, or make the operator explicitly opt out" gate.
run_pre_restore_backup() {
    if [[ "${NO_PRE_RESTORE_BACKUP_CONFIRMED}" -eq 1 ]]; then
        warn "Proceeding WITHOUT a pre-restore safety backup (--no-pre-restore-backup-confirmed was passed). ${APP_DIR}'s current data is about to be overwritten with no way back except --backup itself."
        return 0
    fi

    announce "Taking a safety backup of ${APP_DIR}'s CURRENT state via deploy/backup.sh before overwriting anything."
    local brc=0 verdict untouched=0
    # a backup without uploads/ means this restore replaces the database only
    [[ -z "${EXTRACT_DIR:-}" || -e "${EXTRACT_DIR}/uploads" || -L "${EXTRACT_DIR}/uploads" ]] || untouched=1
    "${SCRIPT_DIR}/backup.sh" --app-dir="${APP_DIR}" --passphrase-file="${PASSPHRASE_FILE}" --no-retention || brc=$?
    verdict="$(rivetit_safety_backup_verdict "${brc}" "${STRICT_SAFETY_BACKUP}" "${untouched}")"
    if [[ "${verdict}" == "fail" ]]; then
        die "Pre-restore safety backup failed (deploy/backup.sh exited ${brc}; see its output above). Aborting the restore entirely; ${APP_DIR} was NOT touched. Fix the backup failure, or re-run with --no-pre-restore-backup-confirmed if you accept the risk, and try again."
    elif [[ "${verdict}" == "warn" && "${brc}" -eq 7 ]]; then
        warn "The pre-restore safety backup holds the database only: uploads/ is not in it (see above). This restore does not change uploads/, so it goes on."
    elif [[ "${verdict}" == "warn" ]]; then
        # IT-RT15: the archive was written; its dump is probably not restorable by these tools (5/6), but the restore may be the very thing that replaces that database. Go on, loudly.
        warn "The pre-restore safety backup was written but deploy/backup.sh exited ${brc} (5 = the restore tools would refuse its database dump, 6 = that check did not complete, 4 = no table snapshot, 3 = off-site copy failed). Continuing with the restore; treat that safety archive as possibly NOT restorable. Re-run with --strict-safety-backup to stop in this case."
    else
        success "Pre-restore safety backup completed successfully."
    fi
}

decrypt_and_extract() {
    announce "Decrypting ${BACKUP_FILE}..."
    local combined

    # IT-DS-8: authenticated archives are verified (HMAC) before anything is decrypted; old ones need --allow-unauthenticated.
    local aedir; aedir="$(mktemp -d)"; chmod 700 "${aedir}"; register_tmpfile "${aedir}"
    if ! rivetit_ae_decrypt "${BACKUP_FILE}" "${PASSPHRASE_FILE}" "${aedir}" "${ALLOW_UNAUTH}"; then
        die "Decryption refused. See the message above: the archive failed authentication, is an old unauthenticated one, or --passphrase-file is wrong."
    fi
    combined="${aedir}/combined.tar.gz"
    DECRYPTED_WITH="${RIVETIT_AE_FORMAT}"
    success "Decrypted OK (format: ${DECRYPTED_WITH})."

    EXTRACT_DIR="$(mktemp -d)"
    register_tmpfile "${EXTRACT_DIR}"

    rivetit_check_archive "${combined}"
    info "Extracting archive..."
    if ! tar -xzf "${combined}" -C "${EXTRACT_DIR}" --no-same-owner; then
        die "tar extraction failed. ${BACKUP_FILE} may be corrupt, or --passphrase-file decrypted it into garbage (wrong passphrase can produce a file that 'looks' decrypted but isn't valid gzip)."
    fi

    local -a sql_matches
    mapfile -t sql_matches < <(find "${EXTRACT_DIR}" -maxdepth 1 -type f -name '*.sql')
    if [[ "${#sql_matches[@]}" -eq 0 ]]; then
        die "No .sql file found inside ${BACKUP_FILE} after extraction — this doesn't look like a deploy/backup.sh archive."
    fi
    if [[ "${#sql_matches[@]}" -gt 1 ]]; then
        die "Multiple .sql files found inside ${BACKUP_FILE} (${sql_matches[*]}) — expected exactly one. Refusing to guess which one to import."
    fi
    SQL_FILE="${sql_matches[0]}"
    success "Extracted OK ($(basename "${SQL_FILE}"))."
}

# read_manifest(): thin wrapper around lib/common.sh's read_manifest_dir(),
# shared with restore_admin_zip.sh (see its own comment there for the full
# three-case plaintext/encrypted/missing-manifest behavior). deploy/backup.sh's
# own manifest is plaintext JSON -- the outer .tar.gz.enc is what's encrypted --
# but an archive whose inner manifest is backup-manifest.json.enc (an older or
# hand-made one) is decrypted with the same --passphrase-file this script already
# requires, instead of dying with "no --passphrase-file was given".
# MANIFEST_SETTINGS_ENC_KEY (and friends) come back set as a side effect, exactly
# as before this was factored out into lib/common.sh.
read_manifest() {
    read_manifest_dir "${EXTRACT_DIR}" "${PASSPHRASE_FILE}"
}

# restore_defaults_file(): the target's client defaults (host/user/password from config.php) in a root-only temp file; sets RESTORE_DEFAULTS_FILE.
RESTORE_DEFAULTS_FILE=""
OBJECT_PROBLEMS=""
restore_defaults_file() {
    [[ -z "${RESTORE_DEFAULTS_FILE}" ]] || return 0
    RESTORE_DEFAULTS_FILE="$(mktemp)"
    chmod 600 "${RESTORE_DEFAULTS_FILE}"
    register_tmpfile "${RESTORE_DEFAULTS_FILE}"
    cat > "${RESTORE_DEFAULTS_FILE}" <<EOF
[client]
host=${DB_HOST}
user=${DB_USER}
password=${DB_PASS}
$(rivetit_server_options)
EOF
}

# preflight_database(): IT-RT5 - the dump is checked (statement allowlist + test import on an isolated server) BEFORE the pre-restore safety backup
# is taken, so a refused dump no longer costs a full backup on a nearly full disk. Nothing in the target is touched.
preflight_database() {
    restore_defaults_file
    local RIVETIT_PREFLIGHT_REQUIRED_PRIVS="CREATE VIEW,SHOW VIEW"
    sql_dump_preflight "${RESTORE_DEFAULTS_FILE}" "${SQL_FILE}" "${DB_NAME}"   # IT-RT-IT-DELTA-10
}

import_database() {
    announce "Importing $(basename "${SQL_FILE}") into database '${DB_NAME}'. This replaces every table the dump contains."
    restore_defaults_file
    local defaults_file="${RESTORE_DEFAULTS_FILE}"

    if ! rivetit_restore_import "${defaults_file}" "${DB_NAME}" "${SQL_FILE}"; then
        if [[ "${NO_PRE_RESTORE_BACKUP_CONFIRMED}" -eq 1 ]]; then
            die "Database import failed partway through (see mysql's output above). The database may now be partially restored, and no pre-restore safety backup was taken. Investigate manually before running the app."
        else
            die "Database import failed partway through (see mysql's output above). The database may now be partially restored — restore the safety backup taken at the start of this run (via this same script, or by hand) before running the app."
        fi
    fi
    # Reported now, fatal at the end of the run: uploads/ and the settings key are still worth restoring.
    OBJECT_PROBLEMS="$(rivetit_check_objects "${defaults_file}" "${DB_NAME}" "${RIVETIT_WORK_DIR}" "${EXTRACT_DIR}/table-snapshot.json")" || OBJECT_PROBLEMS="${OBJECT_PROBLEMS:-the schema check could not run}"
    if [[ -n "${OBJECT_PROBLEMS}" ]]; then
        error "After the import '${DB_NAME}' does not match the backup: ${OBJECT_PROBLEMS}"
    else
        success "Database import complete."
    fi
    rivetit_report_quarantine_records "${defaults_file}" "${DB_NAME}"
}

restore_uploads() {
    local src_uploads="${EXTRACT_DIR}/uploads"
    if [[ ! -d "${src_uploads}" ]]; then
        warn "${BACKUP_FILE} contains no uploads/ directory; leaving ${APP_DIR}/uploads untouched."
        return 0
    fi

    announce "Replacing ${APP_DIR}/uploads with the backup's uploads/ (rsync --delete — anything added since the backup that isn't in it will be removed)."
    rivetit_sync_uploads "${src_uploads}" "${APP_DIR}"
    rivetit_write_upload_guards "${APP_DIR}" "${RIVETIT_WORK_DIR}"
}

# restore_postgres(): RivetCore 1.0.0-rc.41 (issue #89 phase 4), docs/rmm/POSTGRES.md section 8.3. Only when THIS archive's manifest
# recorded a PostgreSQL member (backup.sh writes rmm_data_store/rmm_postgres_member only when the data store was 'postgres' at backup
# time) - most restores have neither key and this is a no-op. Must run AFTER import_database() (the restored control database holds the
# connection + sealed password) and AFTER apply_settings_enc_key() (the SecretBox key must already be in place to unseal it).
restore_postgres() {
    local member
    member="$(php -r '
        $m = @json_decode(file_get_contents($argv[1]), true);
        echo is_array($m) ? (string) ($m["rmm_postgres_member"] ?? "") : "";
    ' -- "${EXTRACT_DIR}/backup-manifest.json" 2>/dev/null)"
    [[ -n "${member}" ]] || return 0   # this backup's data store was 'mariadb' (or has no manifest): nothing to do
    # The member name comes from the archive's manifest (not authenticated): a plain file name only, never a path (IT-DS-28).
    [[ "${member}" =~ ^[A-Za-z0-9._-]{1,128}$ && "${member}" != .* ]] || die "The manifest names an unusable PostgreSQL dump member; refusing to use it."
    local dump_file="${EXTRACT_DIR}/${member}"
    [[ -f "${dump_file}" ]] || die "The manifest names a PostgreSQL dump member (${member}) but it is not inside the archive. The restore stopped before touching PostgreSQL; the control database has already been imported."

    rivetit_restore_postgres "${dump_file}"
}

main() {
    parse_args "$@"
    require_root "$@"
    validate_args
    setup_logging

    info "=== RivetIT restore starting: ${BACKUP_FILE} -> ${APP_DIR} ==="

    read_app_config "${APP_DIR}"
    rivetit_refuse_system_database "${DB_NAME}"
    info "Database that will be replaced: '${DB_NAME}' on host '${DB_HOST}'."
    restore_defaults_file
    restore_require_own_database "${RESTORE_DEFAULTS_FILE}" "${DB_NAME}" "${INSTALLATION_ID}" "${CONFIRM_DATABASE}" "${UNATTENDED}" "${APP_DIR}"
    # The key file backup.sh writes next to the archive is used automatically unless one was named.
    if [[ -z "${SETTINGS_KEY_FILE}" && -L "${BACKUP_FILE%.tar.gz.enc}.settings-key" ]]; then
        warn "Ignoring ${BACKUP_FILE%.tar.gz.enc}.settings-key: it is a symlink (the backup directory is writable by the web user). Pass the real file with --settings-key-file."
    elif [[ -z "${SETTINGS_KEY_FILE}" && -f "${BACKUP_FILE%.tar.gz.enc}.settings-key" ]]; then
        SETTINGS_KEY_FILE="${BACKUP_FILE%.tar.gz.enc}.settings-key"
        info "Found the settings-key file next to the archive: ${SETTINGS_KEY_FILE}"
    fi
    decrypt_and_extract
    check_backup_version "${APP_DIR}" "${SQL_FILE}"
    read_manifest
    # Every check comes before the first change.
    if grep -qs '"rmm_postgres_member"' "${EXTRACT_DIR}/backup-manifest.json" || compgen -G "${EXTRACT_DIR}/rmm-postgres*.dump" >/dev/null; then
        rivetit_require_postgres_restore
    fi
    rivetit_work_dir
    rivetit_prepare_dump "${SQL_FILE}" "${RIVETIT_WORK_DIR}"
    SQL_FILE="${RIVETIT_WORK_DIR}/restore.prepared"
    if [[ -e "${EXTRACT_DIR}/uploads" || -L "${EXTRACT_DIR}/uploads" ]]; then
        rivetit_prepare_uploads "${EXTRACT_DIR}/uploads" "${RIVETIT_WORK_DIR}"
        rivetit_prepare_upload_tool "${APP_DIR}"
    fi
    preflight_database
    rivetit_require_app_grants "${RESTORE_DEFAULTS_FILE}" "${DB_NAME}"
    run_pre_restore_backup
    rivetit_publish_quarantine "${RIVETIT_WORK_DIR}"
    restore_mark_database "${RESTORE_DEFAULTS_FILE}" "${DB_NAME}" "${INSTALLATION_ID}" "${APP_DIR}"
    import_database
    restore_mark_database "${RESTORE_DEFAULTS_FILE}" "${DB_NAME}" "${INSTALLATION_ID}" "${APP_DIR}"
    # the keys first: a copy of the uploads that fails must not leave the database without them
    apply_settings_enc_key "${APP_DIR}/config.php" "${MANIFEST_SETTINGS_ENC_KEY}"
    if [[ -n "${KEY_FILE_RESTORE}" ]]; then
        install_key_file "${KEY_FILE_RESTORE}" "${KEY_FILE_DEST}"
    else
        warn "No --key-file given: if this install used the Core key file (/etc/rivetit/keys.json), put the offline copy back, or v3 secrets stay unreadable."
    fi
    restore_postgres
    # last: the database, the keys and everything else are in place whatever happens to the files
    restore_uploads

    rivetit_report_skipped_uploads
    rivetit_report_kept_htaccess "${APP_DIR}"
    [[ -z "${OBJECT_PROBLEMS}" ]] \
        || die "Restore INCOMPLETE: the database is missing part of what ${BACKUP_FILE} lists: ${OBJECT_PROBLEMS}. Do not rely on this instance until it is fixed."

    success "=== Restore complete: ${APP_DIR} now reflects ${BACKUP_FILE} ==="
    log "RESTORE OK app_dir=${APP_DIR} backup=${BACKUP_FILE} database=${DB_NAME}"
    remind_database_update "${APP_DIR}"
    info "Reminder: credential vault data decrypts with each user's own password-derived key, not a separate secret in the dump. If the admin password changed after this backup was taken, use Settings -> Backup's 'retrieve master key' option (admin only) if vault access is needed."
}

# Run only when executed, not when sourced (tests/backup_passphrase.php sources this file to exercise its functions).
if [[ "${BASH_SOURCE[0]}" == "${0}" ]]; then
    main "$@"
fi
