# shellcheck shell=bash
# The restore scripts' database-version check (sourced after common.sh). It runs before anything on the target is changed.

# Exit status of a restore refused for the backup's version, so deploy/install.sh can tell it from other failures.
RIVETIT_EXIT_VERSION=20
RESTORE_UNKNOWN_VERSION_OK=0   # --restore-even-if-version-unknown
_BACKUP_IS_OLDER=""

# check_backup_version APP_DIR DUMP: refuses a backup newer than the installed code, or one whose version cannot be read.
check_backup_version() {
    local app="$1" dump="$2" core out
    local -a r
    # The installed rivet-core's migration list is application code, so it is asked as the web user.
    core="$(as_app_user "${app}" php -r 'require $argv[1] . "/vendor/autoload.php"; foreach (RivetCore\Migration\CoreMigrations::all() as $m) { echo $m->id(), "\n"; }' -- "${app}" 2>/dev/null)" || core=""
    out="$(php -d memory_limit=512M "$(dirname "${BASH_SOURCE[0]}")/backup_version.php" "${dump}" "${app}/includes/database_version.php" <<<"${core}")" \
        || die "Could not check the backup's database version. Nothing was changed."
    mapfile -t r <<<"${out}"
    case "${r[0]}" in
        same) info "Version check: the backup matches the installed code (${r[2]})." ;;
        older)
            _BACKUP_IS_OLDER="The backup (${r[1]}) is older than the installed code (${r[2]})."
            info "Version check: ${_BACKUP_IS_OLDER} The database update must be run after the restore." ;;
        newer)
            error "Refusing to restore: this backup is newer than the installed code. Backup: ${r[1]}. Installed code: ${r[2]}. Nothing was changed. Install the beta branch, or a newer release, then run this again."
            exit "${RIVETIT_EXIT_VERSION}" ;;
        *)
            if [[ "${RESTORE_UNKNOWN_VERSION_OK}" -eq 1 ]]; then
                _BACKUP_IS_OLDER="The backup's version could not be compared with the installed code (backup: ${r[1]}; code: ${r[2]})."
                warn "${_BACKUP_IS_OLDER} Continuing: --restore-even-if-version-unknown was passed."
            else
                error "Refusing to restore: the version cannot be compared. Backup: ${r[1]}. Installed code: ${r[2]}. Nothing was changed. If you know this backup is not newer than the installed code, re-run with --restore-even-if-version-unknown."
                exit "${RIVETIT_EXIT_VERSION}"
            fi ;;
    esac
}

# remind_database_update APP_DIR: the last word of a restore that left an older database behind.
remind_database_update() {
    [[ -n "${_BACKUP_IS_OLDER}" ]] || return 0
    local owner
    owner="$(stat -c '%U' -- "$1/scripts/update_cli.php" 2>/dev/null || echo www-data)"
    warn "${_BACKUP_IS_OLDER} Run the database update now: cd $1/scripts && sudo -u ${owner} php update_cli.php --update_db"
}
