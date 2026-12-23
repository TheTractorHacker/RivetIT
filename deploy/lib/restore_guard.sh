#!/usr/bin/env bash
# RivetIT - which database a restore may overwrite. Sourced by the restore tools after common.sh. PHP counterpart: restore_guard.php.

# The database comment by which an installation knows its own database (set by setup, update and restore; mysqldump does not carry it).
restore_database_mark() {
    printf 'rivetit:%s' "$(printf 'rivetit-database-v1|%s|%s' "$1" "$2" | sha256sum | cut -c1-32)"
}

_RESTORE_GUARD_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# restore_unknown_tables DEFAULTS_FILE DB APP_DIR: the tables, views, routines and events in DB that the application in APP_DIR does not create, one per line.
restore_unknown_tables() {
    local tables
    tables="$(mysql --defaults-file="$1" -N -B -e "SELECT table_name AS n FROM information_schema.tables WHERE table_schema = '$2' UNION SELECT routine_name FROM information_schema.routines WHERE routine_schema = '$2' UNION SELECT event_name FROM information_schema.events WHERE event_schema = '$2' ORDER BY n")" || return 1
    php "${_RESTORE_GUARD_DIR}/restore_guard.php" unknown "$3" <<< "${tables}"
}

# restore_mark_database DEFAULTS_FILE DB INSTALLATION_ID APP_DIR: a database that holds tables of something else is not marked.
restore_mark_database() {
    local unknown
    [[ -n "$3" ]] || return 0
    unknown="$(restore_unknown_tables "$1" "$2" "$4")" && [[ -z "${unknown}" ]] || return 0
    mysql --defaults-file="$1" -e "ALTER DATABASE \`$2\` COMMENT = '$(restore_database_mark "$3" "$2")'" 2>/dev/null \
        || warn "Could not record on database '$2' that it belongs to this installation; the next restore will ask for --confirm-database."
}

# restore_require_own_database DEFAULTS_FILE DB INSTALLATION_ID CONFIRMED_NAME UNATTENDED APP_DIR: a restore replaces what is in the database
# config.php names, so it must be empty, or carry this installation's mark and hold no tables of something else. Otherwise the operator types its name (or passes
# --confirm-database=<name>). Nothing from the backup is involved in this decision. Call before any change.
restore_require_own_database() {
    local defaults="$1" db="$2" id="$3" confirmed="$4" unattended="$5" app="$6" objects comment answer="" unknown others=""
    [[ "${db}" =~ ^[A-Za-z0-9_.\$-]{1,64}$ ]] || die "The database name in config.php ('${db}') cannot be restored into. Nothing was changed."
    case "${db,,}" in
        mysql|sys|information_schema|performance_schema) die "'${db}' is a database of the server itself, never a restore target. Check \$database in config.php. Nothing was changed." ;;
    esac
    objects="$(mysql --defaults-file="${defaults}" -N -B -e "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${db}')
        + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = '${db}') + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = '${db}')")" \
        || die "Cannot look into database '${db}'. Nothing was changed."
    [[ "${objects}" != "0" ]] || return 0
    unknown="$(restore_unknown_tables "${defaults}" "${db}" "${app}")" || die "Cannot check the tables of database '${db}'. Nothing was changed."
    if [[ -n "${unknown}" ]]; then
        others=" It holds $(wc -l <<< "${unknown}") table(s), view(s) or routine(s) that are not this application's, such as: $(head -n 3 <<< "${unknown}" | paste -sd ' ')."
    fi
    comment="$(mysql --defaults-file="${defaults}" -N -B -e "SELECT schema_comment FROM information_schema.schemata WHERE schema_name = '${db}'" 2>/dev/null || true)"
    [[ -z "${others}" && -n "${id}" && "${comment}" == "$(restore_database_mark "${id}" "${db}")" ]] && return 0
    [[ "${confirmed}" != "${db}" ]] || return 0
    local why="Database '${db}' holds ${objects} tables/routines and is not marked as this installation's own, and a restore deletes all of it."
    [[ -z "${others}" ]] || why="Database '${db}' holds ${objects} tables/routines and may be shared: a restore can delete them.${others}"
    if [[ -z "${confirmed}" && "${unattended}" != "1" && -t 0 ]]; then
        warn "${why} To go on, type the database name:"
        read -r answer || answer=""
        [[ "${answer}" != "${db}" ]] || return 0
    fi
    die "${why} Nothing was changed. If it really is the database of this installation (for example one set up by an earlier version), run again with --confirm-database=${db}"
}
