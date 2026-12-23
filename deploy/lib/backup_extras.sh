#!/usr/bin/env bash
# RivetIT - recovery additions for deploy/backup.sh: checksum file, table snapshot, status report to the application, optional
# off-site copy with retention. Sourced by backup.sh; kept out of backup.sh so the backup procedure itself stays as it was.
#
# Variables used (set by backup.sh): APP_DIR, DEST, RETENTION_DAYS, OFFSITE_ENABLED, OFFSITE_CONFIG, OFFSITE_RETENTION_OVERRIDE,
# SCRIPT_DIR, LOG_FILE. State kept here: BACKUP_STARTED_TS, BACKUP_RESULT_FILE, BACKUP_STATUS_SENT, BACKUP_OFFSITE_RESULT.

# shellcheck source=./offsite.sh
source "${SCRIPT_DIR}/lib/offsite.sh"

BACKUP_STARTED_TS="$(date +%s)"
BACKUP_RESULT_FILE=""
BACKUP_OWN_FILE=""   # set by backup.sh: the archive in root's staging folder
BACKUP_STATUS_SENT=0
# IT-RT17: where the shared log ended when THIS run started (an early failure never reaches the log, so the last [FAIL] line in it belongs to an older run)
BACKUP_LOG_OFFSET="$(stat -c '%s' -- "${LOG_FILE:-/nonexistent}" 2>/dev/null || echo 0)"
BACKUP_LOG_ACTIVE=0   # set by backup.sh's setup_logging
# IT-RT13: set by backup.sh when the restore check of the dump refused it / could not run; reported ONCE by the final backup_report_status (with the file, size, sha256
# and off-site result of the run), instead of an early report that latched BACKUP_STATUS_SENT and hid the real outcome of the run
BACKUP_DUMP_CHECK_ERROR=""
# IT-RT15: "refused" (the filter said no: exit 5) or "incomplete" (the check could not run: timeout / PHP fatal / OOM: exit 6); empty when the error above is empty
BACKUP_DUMP_CHECK_KIND=""
BACKUP_OFFSITE_RESULT=""
BACKUP_PG_INCLUDED=0

# backup_make_snapshot <dest-file>: table snapshot (names + counts, no data) for the restore drill. App code runs as the web user (IT-DS-28),
# so the file it writes is a fresh root-created temp file handed to the application's owner with mode 0600 (not world-writable: nobody
# else can alter what ends up in the archive); root copies the content into <dest-file> (root-only, in the staging directory) and removes it.
# Returns 1 when no snapshot could be made. That is LOUD (IT-DS-twin-R11): a warning in the log now, and backup_post_steps turns it into a
# failed unit (exit 4) after the otherwise good archive is recorded - the drill's row-count check silently vanishing is what this prevents.
BACKUP_SNAPSHOT_MISSING=0
backup_make_snapshot() {
    local out="$1" tmp owner snapdir root
    # The app writes the snapshot as the web user, so the file lives in a per-run directory that root creates INSIDE the root-owned staging root,
    # hands to the web user (0700), and checks with lstat before reading. Root reads it through rivetit_safe_read_file (lstat first, O_NOFOLLOW,
    # O_NONBLOCK, timeout, same-inode re-check), never with a plain cat of a path the web user controls.
    root="$(rivetit_stage_root)"
    snapdir="$(mktemp -d -p "${root}" .snap.XXXXXXXXXX)"; register_tmpfile "${snapdir}"
    if _rivetit_is_root; then
        owner="$(rivetit_web_user "${APP_DIR}")" || return 1
        chown -h "${owner}" "${snapdir}" || { warn "Cannot hand ${snapdir} to ${owner}."; return 1; }
    fi
    chmod 700 "${snapdir}"
    tmp="${snapdir}/snapshot.json"
    as_app_user "${APP_DIR}" php "${SCRIPT_DIR}/lib/table_snapshot.php" "${APP_DIR}" "${tmp}" || true
    : > "${out}"; chmod 600 "${out}"
    if [[ -d "${snapdir}" && ! -L "${snapdir}" ]]; then rivetit_safe_read_file "${tmp}" 16777216 > "${out}" 2>/dev/null || : > "${out}"; fi
    rm -rf -- "${snapdir}"
    if [[ ! -s "${out}" ]]; then
        BACKUP_SNAPSHOT_MISSING=1
        warn "TABLE SNAPSHOT MISSING: lib/table_snapshot.php produced no file. This archive has no table-snapshot.json, so restore drills cannot check row counts for it."
        return 1
    fi
    return 0
}

# backup_postgres_dump <dest-file>: RivetCore 1.0.0-rc.41 (issue #89 phase 4), docs/rmm/POSTGRES.md section 8. Only when the RMM data store
# is 'postgres' (read from the control database, never assumed): pg_dump of the whole RMM store to <dest-file>, via
# rmm-postgres-backup.sh, using the SAME encrypted archive and retention as the control database dump instead of a second file/pipeline -
# this edition's own backup.sh already encrypts one combined tar.gz with openssl, so the PostgreSQL dump travels inside it (as
# rmm-postgres.dump) rather than through POSTGRES.md's generic age/gpg example, which is for an edition with no existing pipeline.
# Connection details come ONLY from the stored data store setting (pg_dump_env.php), never from a command-line argument; the password
# reaches pg_dump only via PGPASSFILE (0600, shredded in the same subshell it is used in). Returns 1 (skip, not a failure) on MariaDB.
backup_postgres_dump() {
    local out="$1" env_lines
    if ! env_lines="$(as_app_user "${APP_DIR}" php "${SCRIPT_DIR}/lib/pg_dump_env.php" "${APP_DIR}")"; then
        error "Could not read the RMM PostgreSQL connection (pg_dump_env.php failed); see its stderr above. No PostgreSQL dump was produced this run."
        return 2
    fi
    [[ -n "${env_lines}" ]] || return 1   # data store is 'mariadb': nothing to dump here
    : > "${out}"; chmod 600 "${out}"
    # Everything in env_lines came from app code running as the web user: common.sh's rivetit_pg_with_env treats it as VALUES only (strict
    # allow-list, root creates the pgpass file itself) and the dump script is the root-owned copy, never the one under vendor/ (IT-DS-28).
    local pgscript
    pgscript="$(rivetit_rmm_script rmm-postgres-backup.sh)" || {
        error "No backup was made by this script (deploy/backup.sh: root timers and the pre-update backup of update.sh; backups made by the app are not affected): the RMM data store is PostgreSQL and the root-owned script for it is not installed. As root, run: ${SCRIPT_DIR}/install-trusted-tooling.sh --rmm-from-ref=<RivetCore commit of this release>"
        return 2
    }
    info "Dumping the RMM PostgreSQL store..."
    rivetit_pg_with_env "${env_lines}" bash "${pgscript}" > "${out}"
    local rc=$?
    if [[ ${rc} -ne 0 || ! -s "${out}" ]]; then
        error "rmm-postgres-backup.sh failed (exit ${rc}). No usable backup was produced this run; nothing sensitive was left on disk."
        die "PostgreSQL dump failed; aborting (the control database dump alone would not be a complete backup while the data store is postgres)."
    fi
    success "RMM PostgreSQL dump complete ($(du -h "${out}" | awk '{print $1}'))."
    return 0
}

# backup_write_checksum <own-file> <published-file>: writes <published-file>.sha256 ("<hash>  <name>", readable by sha256sum -c) from root's own
# copy of the archive, keeps the same file next to that copy (for the off-site push) and prints the hash.
backup_write_checksum() {
    local own="$1" enc="${2:-$1}" hash
    hash="$(sha256sum "${own}" | awk '{print $1}')"
    # A random sibling name (O_EXCL) renamed over the final name: a symlink planted at <enc>.sha256 in the web-writable backup directory
    # is replaced, never written through (IT-DS-twin-R11).
    local tmp sroot
    sroot="$(rivetit_stage_root)" || return 1   # IT-RT17: not inside the mktemp substitution (a refused stage root made mktemp fall back to /tmp)
    tmp="$(mktemp -p "${sroot}" .sha.XXXXXXXX)"
    printf '%s  %s\n' "${hash}" "$(basename "${enc}")" > "${tmp}"
    chmod 600 "${tmp}"
    rivetit_publish "${tmp}" "${enc}.sha256"
    if [[ "${own}" != "${enc}" ]]; then mv -f -- "${tmp}" "${own}.sha256"; else rm -f -- "${tmp}"; fi
    printf '%s' "${hash}"
}

# backup_cleanup_checksums: remove .sha256 files whose archive retention has already removed.
backup_cleanup_checksums() {   # from inside the folder, by plain name (rivetit_in_dir)
    rivetit_in_dir "${APP_DIR:-}" "${DEST}" rivetit_by_name _backup_cleanup_checksums_here
}
_backup_cleanup_checksums_here() {
    local s
    while IFS= read -r -d '' s; do
        [[ -f "${s%.sha256}" ]] || rm -f -- "${s}"
    done < <(find "${DEST}" -maxdepth 1 -type f -name 'backup-*.enc.sha256' -print0)
}

# backup_report_status <ok 0|1> [error]: tell the application (best effort, never fails the backup).
backup_report_status() {
    local ok="$1" err="${2:-}" size="" sha=""
    [[ "${BACKUP_STATUS_SENT}" -eq 1 ]] && return 0
    BACKUP_STATUS_SENT=1
    [[ -f "${APP_DIR}/config.php" && -f "${SCRIPT_DIR}/lib/backup_status.php" ]] || return 0
    # IT-RT13: a run whose dump the restore tools would refuse is a FAILED run, but it still has a file: record the file / size / sha256 / off-site result with it
    local withfile=0
    [[ "${ok}" == "1" ]] && withfile=1
    if [[ "${ok}" == "1" && -n "${BACKUP_DUMP_CHECK_ERROR}" ]]; then ok=0; err="${BACKUP_DUMP_CHECK_ERROR}"; fi
    if [[ -n "${BACKUP_UPLOADS_ERROR:-}" ]]; then ok=0; err="${err:+${err} }${BACKUP_UPLOADS_ERROR}"; fi
    local -a args=(--app-dir="${APP_DIR}" --ok="${ok}" --started="${BACKUP_STARTED_TS}")
    local own="${BACKUP_OWN_FILE:-${BACKUP_RESULT_FILE}}"
    if [[ "${withfile}" == "1" && -n "${BACKUP_RESULT_FILE}" && -f "${own}" ]]; then
        size="$(stat -c '%s' "${own}")"
        sha="$(awk '{print $1}' "${own}.sha256" 2>/dev/null || true)"
        args+=(--file="$(basename "${BACKUP_RESULT_FILE}")" --size="${size}" --sha256="${sha}")
        # What this run really contained and did (RivetCore compliance backup facts): the archive is a .enc written by openssl, so every file of it is
        # encrypted; the PostgreSQL store only when its dump is really inside.
        local stores="control_db"
        [[ "${BACKUP_PG_INCLUDED}" -eq 1 ]] && stores="control_db,rmm_postgres"
        args+=(--stores="${stores}" --encrypted=1 --retention-days="${RETENTION_DAYS}")
    fi
    [[ -n "${err}" ]] && args+=(--error="${err}")
    [[ -n "${BACKUP_OFFSITE_RESULT}" ]] && args+=(--offsite="${BACKUP_OFFSITE_RESULT}")
    as_app_user "${APP_DIR}" php "${SCRIPT_DIR}/lib/backup_status.php" "${args[@]}" >/dev/null 2>&1 || true
}

# backup_exit_hook <exit-code>: registered with register_exit_hook; reports a run that died before backup_post_steps finished.
backup_exit_hook() {
    local rc="$1" err="" size
    [[ "${BACKUP_STATUS_SENT}" -eq 1 ]] && return 0
    [[ "${rc}" -eq 0 ]] && return 0
    # IT-RT17: the failure of THIS run: the last message error()/die() reported (RIVETIT_LAST_FAIL), else the last [FAIL] line this run wrote to the log
    # (never an older run's line), else a plain "exited with status".
    err="${RIVETIT_LAST_FAIL:-}"
    if [[ -z "${err}" && "${BACKUP_LOG_ACTIVE}" -eq 1 && -f "${LOG_FILE:-}" && ! -L "${LOG_FILE:-}" ]]; then
        size="$(stat -c '%s' -- "${LOG_FILE}" 2>/dev/null || echo 0)"
        (( size >= BACKUP_LOG_OFFSET )) || BACKUP_LOG_OFFSET=0
        err="$(tail -c "+$(( BACKUP_LOG_OFFSET + 1 ))" -- "${LOG_FILE}" 2>/dev/null | grep -F '[FAIL]' | tail -n1 | sed 's/\x1b\[[0-9;]*m//g' | sed 's/^.*\[FAIL\][[:space:]]*//' || true)"
    fi
    err="$(printf '%s' "${err}" | sed 's/\x1b\[[0-9;]*m//g' | tr -d '\n' | cut -c1-500)"
    # an early failure (before setup_logging) left no line in the log: write one (the log is root's; never through a symlink)
    if [[ "${BACKUP_LOG_ACTIVE}" -ne 1 && -n "${LOG_FILE:-}" && "${EUID}" -eq 0 && ! -L "${LOG_FILE}" ]]; then
        printf '%s [FAIL] backup.sh stopped before logging started (exit %s): %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "${rc}" "${err:-no message}" >> "${LOG_FILE}" 2>/dev/null || true
    fi
    BACKUP_RESULT_FILE=""
    backup_report_status 0 "${err:-backup.sh exited with status ${rc}}"
}

# backup_post_steps: after do_backup succeeded. Checksum, off-site copy (when asked), retention there too, then the status report.
# An off-site failure never deletes or hides the good local archive; it is recorded and makes the script exit non-zero (3) so the
# systemd unit shows as failed.
backup_post_steps() {
    local rc=0 encrypted="${BACKUP_RESULT_FILE}" own="${BACKUP_OWN_FILE:-${BACKUP_RESULT_FILE}}"
    [[ -f "${own}" ]] || return 0
    backup_write_checksum "${own}" "${encrypted}" >/dev/null
    backup_cleanup_checksums || warn "Could not clean up old checksum files in ${DEST}."
    success "Checksum file written: ${encrypted}.sha256"

    if [[ "${OFFSITE_ENABLED}" -eq 1 ]]; then
        if ! offsite_load_config "${OFFSITE_CONFIG}"; then
            BACKUP_OFFSITE_RESULT="failed: offsite config ${OFFSITE_CONFIG} is not usable"
            error "${BACKUP_OFFSITE_RESULT}"
            rc=3
        else
            info "Copying to off-site destination (${OFFSITE_METHOD})..."
            if BACKUP_OFFSITE_RESULT="$(offsite_push "${own}" "${own}.sha256")"; then
                success "Off-site: ${BACKUP_OFFSITE_RESULT}"
                local days="${OFFSITE_RETENTION_OVERRIDE:-${OFFSITE_RETENTION_DAYS:-${RETENTION_DAYS}}}" removed
                if [[ -n "${BACKUP_UPLOADS_ERROR:-}" ]]; then
                    warn "Off-site retention skipped: this backup has no uploads/, so older copies are kept."
                    # recorded as a problem: what is off-site does not hold the files (src/Recovery/OffsiteStatus.php reads this wording)
                    BACKUP_OFFSITE_RESULT="failed: uploads/ is not in this backup; only the database was copied off-site"
                else
                    removed="$(offsite_apply_retention "${days}" | tr '\n' ' ')"
                    info "Off-site retention (${days} days): ${removed:-nothing to remove}"
                fi
            else
                error "Off-site copy FAILED: ${BACKUP_OFFSITE_RESULT}. The local archive is intact."
                rc=3
            fi
        fi
    else
        BACKUP_OFFSITE_RESULT="not configured"
        warn "No off-site copy (create ${OFFSITE_CONFIG} from deploy/etc/offsite.conf.example, or pass --offsite=<config>). Copies on this disk share its fate."
    fi
    if [[ "${BACKUP_SNAPSHOT_MISSING}" -eq 1 ]]; then
        error "This backup has NO table snapshot (see the TABLE SNAPSHOT MISSING warning above): the archive is usable but restore drills will skip the row-count check."
        [[ "${rc}" -eq 0 ]] && rc=4
    fi
    # IT-RT14: a run whose database dump the restore tools would refuse is not a good backup: exit 5 (the archive is written and reported), so deploy/update.sh's
    # mandatory pre-update backup stops instead of printing "completed successfully", and the systemd unit shows the run as failed
    # IT-RT15: 5 = the filter REFUSED the dump; 6 = the check itself did not complete (timeout, PHP fatal, OOM): the restore tools get a different verdict for each
    if [[ -n "${BACKUP_DUMP_CHECK_ERROR}" ]]; then
        error "${BACKUP_DUMP_CHECK_ERROR}"
        # IT-RT17: 5/6 are the verdicts about the DUMP and win over 3 (off-site failed) / 4 (no snapshot): update.sh --accept-unverified-backup must not
        # let a refused dump through just because another problem happened too
        if [[ "${BACKUP_DUMP_CHECK_KIND}" == "incomplete" ]]; then rc=6; else rc=5; fi
    fi
    # 7: only the files are missing. Any other verdict comes first, so update.sh never goes on past one of those because of this.
    if [[ -n "${BACKUP_UPLOADS_ERROR}" && "${rc}" -eq 0 ]]; then rc=7; fi
    backup_report_status 1
    return "${rc}"
}

# backup_bundle ARCHIVE APP_DIR TAR_ARGS...: the archive of TAR_ARGS plus APP_DIR/uploads. A linked uploads/ is never followed and the link
# itself is left out (a restore refuses an archive that holds one), so the database stays restorable; BACKUP_UPLOADS_ERROR then says why the
# run is reported as failed.
BACKUP_UPLOADS_ERROR=""
backup_bundle() {
    local archive="$1" app="$2" why=""; shift 2
    local -a uploads=()
    if [[ -L "${app}/uploads" ]]; then
        why="it is a link"
    elif [[ -d "${app}/uploads" ]]; then
        uploads=(-C "${app}" uploads)
    else
        warn "${app}/uploads does not exist; backing up the database only. (Every RivetIT install creates this directory — check --app-dir is correct.)"
    fi
    tar -czf "${archive}" "$@" "${uploads[@]}" || die "tar failed while bundling the backup archive. No encrypted backup was produced this run."
    # the folder can be replaced by a link between the look and tar (which stores, and never follows, a link): make the archive again without it
    if [[ ${#uploads[@]} -gt 0 ]] && tar -tvzf "${archive}" | grep -E '^l.* uploads -> ' >/dev/null; then
        why="it was replaced by a link while the backup ran"
        tar -czf "${archive}" "$@" || die "tar failed while bundling the backup archive. No encrypted backup was produced this run."
    fi
    if [[ -n "${why}" ]]; then
        BACKUP_UPLOADS_ERROR="The files in uploads/ are NOT in this backup (${why}); the database is. To keep uploads on another disk, use a bind mount instead of a link (deploy/README.md, \"Uploads on another disk\")."
        error "${BACKUP_UPLOADS_ERROR}"
    fi
}
