#!/usr/bin/env bash
# RivetIT deployment tooling — shared helper library.
#
# Sourced (never executed directly) by deploy/install.sh and by the other
# deploy/*.sh scripts in this directory (e.g. deploy/harden.sh,
# deploy/update.sh). Function names/signatures here are a shared interface
# across those scripts — keep them stable and generic rather than tailoring
# them to install.sh's needs specifically.
#
# Usage from a caller:
#   SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
#   # shellcheck source=./lib/common.sh
#   source "${SCRIPT_DIR}/lib/common.sh"

set -euo pipefail

# ---------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------
# Colored only when stderr is an actual terminal that claims 8+ colors —
# never emit raw escape codes into a redirected log file (e.g. install.sh's
# `exec > >(tee -a /var/log/itflow-install.log)`), where they'd just show up
# as literal "\033[..." noise.
if [[ -t 2 ]] && command -v tput >/dev/null 2>&1 && [[ "$(tput colors 2>/dev/null || echo 0)" -ge 8 ]]; then
    C_RED=$'\033[0;31m'
    C_GREEN=$'\033[0;32m'
    C_YELLOW=$'\033[0;33m'
    C_BLUE=$'\033[0;34m'
    C_BOLD=$'\033[1m'
    C_RESET=$'\033[0m'
else
    C_RED=""; C_GREEN=""; C_YELLOW=""; C_BLUE=""; C_BOLD=""; C_RESET=""
fi

_ts() { date '+%Y-%m-%d %H:%M:%S'; }

# log(): plain, uncolored step marker. Used for routine narration that other
# tooling (e.g. a CI log scraper) might grep for without ANSI codes in the way.
log() {
    printf '%s [%s]\n' "$(_ts)" "$*"
}

# info()/warn()/error(): colored, leveled output. warn/error go to stderr so
# a caller can separate them from stdout even when both are also being
# tee'd to the same logfile.
info() {
    printf '%s %s[INFO]%s %s\n' "$(_ts)" "${C_BLUE}" "${C_RESET}" "$*"
}

success() {
    printf '%s %s[ OK ]%s %s\n' "$(_ts)" "${C_GREEN}" "${C_RESET}" "$*"
}

warn() {
    printf '%s %s[WARN]%s %s\n' "$(_ts)" "${C_YELLOW}" "${C_RESET}" "$*" >&2
}

error() {
    RIVETIT_LAST_FAIL="$*"   # IT-RT17: what THIS run last reported as failed (an exit hook reads it; it never greps a shared log that older runs wrote)
    printf '%s %s[FAIL]%s %s\n' "$(_ts)" "${C_RED}" "${C_RESET}" "$*" >&2
}

# die(): print an error and exit non-zero. The one and only way scripts
# using this library should abort on a fatal condition.
die() {
    error "$*"
    exit 1
}

# ---------------------------------------------------------------------------
# mysql client sandbox (IT-DS-8, IT-RT2 / IT-DELTA-10)
# ---------------------------------------------------------------------------
# The mysql/mariadb CLI executes client commands found in its input even in batch mode: a "\!" line runs a shell command as the invoking
# user, "source" reads a file, "connect" re-points the session at another server, and LOAD DATA LOCAL INFILE makes the client send ANY file
# root can read to the server (where it lands in a table the web user can read). Backup SQL is untrusted (an admin zip is plain, unsigned),
# so every import goes through a client with all of that turned off:
#   MariaDB:  --sandbox (no file-system commands) --binary-mode (every other client command is parsed as SQL text, so "connect", "source",
#             "system", "\g" ... are syntax errors; only DELIMITER stays) --local-infile=0 (the client refuses LOAD DATA LOCAL)
#   MySQL 8.0.40+/8.4.3+:  --commands=OFF --binary-mode --local-infile=0
# Fails closed when the installed client has neither --sandbox nor --commands. Sets the global array MYSQL_SANDBOX_ARGS.
# (Only the MariaDB client is exercised by the tests; the MySQL flag set follows its documentation.)
MYSQL_SANDBOX_ARGS=()
RIVETIT_PINNED_SQL_MODE='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'
# rivetit_server_options: the socket and CA settings of the server's global option files, for the client option files the deploy tools write
# (those are given with --defaults-file, which reads nothing else). No personal option file is read.
rivetit_server_options() {
    local word
    for word in $(HOME=/nonexistent MYSQL_TEST_LOGIN_FILE=/dev/null mysql --print-defaults 2>/dev/null); do
        case "${word}" in
            --socket=?*) printf 'socket=%s\n' "${word#*=}" ;;
            --ssl-ca=?*) printf 'ssl-ca=%s\n' "${word#*=}" ;;
            --ssl_ca=?*) printf 'ssl-ca=%s\n' "${word#*=}" ;;
        esac
    done
}

# The restore tools give the target account to the client with --defaults-file (not --defaults-extra-file): with the latter a ~/.my.cnf of the
# invoking user overrides the account, and another account would be checked and used.
mysql_require_sandbox() {
    local help_text
    # No pipe into "grep -q": under pipefail a closed pipe (SIGPIPE) made this fail at random and blame the client.
    help_text="$(mysql --help 2>/dev/null || true)"
    if [[ "${help_text}" == *"--sandbox"* ]]; then
        MYSQL_SANDBOX_ARGS=(--sandbox)
    elif [[ "${help_text}" == *"--commands"* ]]; then
        MYSQL_SANDBOX_ARGS=(--commands=OFF)
    else
        die "This mysql client has neither --sandbox (MariaDB 10.5.25+/11.x) nor --commands=OFF (MySQL 8.0.40+/8.4.3+), so it cannot safely import a backup whose SQL is not authenticated (a \\! line would run a shell command as root). Upgrade the client package and retry."
    fi
    if [[ "${help_text}" != *"--binary-mode"* ]]; then
        die "This mysql client has no --binary-mode, which is needed to stop it interpreting client commands in a backup's SQL. Upgrade the client package and retry."
    fi
    MYSQL_SANDBOX_ARGS+=(--binary-mode --local-infile=0)
    # IT-RT5: a PINNED session. The tokenizer in sql_dump_filter.php models one client character set and one SQL mode (backslash escapes in strings,
    # double quote = string); a target server whose global sql_mode has NO_BACKSLASH_ESCAPES / ANSI_QUOTES, or whose default character set is a
    # multi-byte one, would read the same bytes differently and the client would split statements somewhere the filter did not look. So every
    # connection made with these arguments starts with fixed values (command-line options beat the defaults files): utf8mb4 and a plain sql_mode.
    # The dump may only restore these values (the filter allows SET ... = @OLD_x only for a variable saved from the same system variable and
    # refuses a trigger/routine body that touches it) or set one from a short list of harmless modes. MariaDB also gets a per-statement time limit,
    # so a trigger that loops (or a SLEEP-like call) ends in an error instead of hanging the restore.
    # IT-RT17: character_set_collations too (MariaDB 11.2+): the dump's own SET NAMES utf8mb4 re-reads the SERVER's default collation for utf8mb4 (uca1400_ai_ci on 11.8, general_ci on older) and
    # undid the collation_connection pin below, so the test import and the target could still differ.
    # IT-RT16: also the other session values a body can read and a target's global config can change (div_precision_increment, lc_time_names, default_week_format, group_concat_max_len, collation_connection).
    # IT-RT15: and a pinned session time zone ('+00:00'): a DEFAULT / CHECK / generated column / trigger that reads NOW() against UTC_TIMESTAMP() (or converts a TIMESTAMP)
    # gave the OS zone of whichever server ran it, so the test import and the target could differ.
    MYSQL_SANDBOX_ARGS+=(--default-character-set=utf8mb4)
    if [[ "${help_text}" == *"--sandbox"* ]]; then
        # IT-RT6: the time limit sits in a MariaDB-only executable comment. The CLIENT being MariaDB (Debian's default-mysql-client) says nothing about the
        # SERVER: a MySQL server ignores the comment instead of failing every connection with "Unknown system variable". Default 900 s per statement
        # (a hostile looping statement used to hold a restore for up to an hour); RIVETIT_RESTORE_STATEMENT_TIMEOUT raises it for a huge table.
        local stmt_s="${RIVETIT_RESTORE_STATEMENT_TIMEOUT:-900}"
        [[ "${stmt_s}" =~ ^[0-9]+$ && "${stmt_s}" -ge 1 ]] || stmt_s=900
        MYSQL_SANDBOX_ARGS+=("--init-command=SET SESSION sql_mode='${RIVETIT_PINNED_SQL_MODE}', time_zone='+00:00', div_precision_increment=4, lc_time_names='en_US', default_week_format=0, group_concat_max_len=1048576, collation_connection='utf8mb4_general_ci' /*M!110200 , character_set_collations='utf8mb4=utf8mb4_general_ci' */ /*M!100108 , max_statement_time=${stmt_s} */")
    else
        MYSQL_SANDBOX_ARGS+=("--init-command=SET SESSION sql_mode='${RIVETIT_PINNED_SQL_MODE}', time_zone='+00:00', div_precision_increment=4, lc_time_names='en_US', default_week_format=0, group_concat_max_len=1048576, collation_connection='utf8mb4_general_ci' /*M!110200 , character_set_collations='utf8mb4=utf8mb4_general_ci' */")
    fi
}

# Directory of this library (deploy/lib), for helpers that ship next to it.
_COMMON_LIB_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Throwaway-schema state for the scratch import; cleaned from the single EXIT trap (and INT/TERM, which exit through it).
_PREFLIGHT_SCRATCH_DEFAULTS=""
_PREFLIGHT_SCRATCH_OPT=""       # --defaults-file=<f> (the private temporary server: nothing else is read) or --defaults-file=<f> (the operator's own)
_PREFLIGHT_CTL_DIR=""           # root-only 0700 folder with the temporary server's client.cnf and logs (never owned by the server's OS user)
_PREFLIGHT_SCRATCH_DB=""
_PREFLIGHT_CHILD=""
_PREFLIGHT_TEMP_DIR=""
_PREFLIGHT_TEMP_PID=""
_PREFLIGHT_TEMP_DEFAULTS=""
_PREFLIGHT_TEMP_ERR=""
_preflight_drop_scratch() {
    local left=""
    if [[ -n "${_PREFLIGHT_CHILD}" ]]; then
        kill "${_PREFLIGHT_CHILD}" 2>/dev/null || true
        wait "${_PREFLIGHT_CHILD}" 2>/dev/null || true
        _PREFLIGHT_CHILD=""
    fi
    if [[ -n "${_PREFLIGHT_SCRATCH_DB}" && -n "${_PREFLIGHT_SCRATCH_DEFAULTS}" && -z "${_PREFLIGHT_TEMP_PID}" ]]; then
        # IT-RT6: killing the client does not stop the statement it started; the server thread spins on and a DROP DATABASE would wait for its lock.
        # An operator's own scratch server: KILL whatever still runs in the throwaway schema first. (The private temporary server is simply stopped below.)
        mysql "${_PREFLIGHT_SCRATCH_OPT}=${_PREFLIGHT_SCRATCH_DEFAULTS}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B \
            -e "SELECT CONCAT('KILL ', ID, ';') FROM information_schema.PROCESSLIST WHERE DB = '${_PREFLIGHT_SCRATCH_DB}' AND ID <> CONNECTION_ID()" 2>/dev/null \
            | mysql "${_PREFLIGHT_SCRATCH_OPT}=${_PREFLIGHT_SCRATCH_DEFAULTS}" "${MYSQL_SANDBOX_ARGS[@]}" --force >/dev/null 2>&1 || true
        mysql "${_PREFLIGHT_SCRATCH_OPT}=${_PREFLIGHT_SCRATCH_DEFAULTS}" "${MYSQL_SANDBOX_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`${_PREFLIGHT_SCRATCH_DB}\`" >/dev/null 2>&1 || true
    fi
    _PREFLIGHT_SCRATCH_DB=""
    if [[ -n "${_PREFLIGHT_TEMP_PID}" ]]; then
        local i
        kill "${_PREFLIGHT_TEMP_PID}" 2>/dev/null || true
        for i in $(seq 1 60); do kill -0 "${_PREFLIGHT_TEMP_PID}" 2>/dev/null || break; sleep 0.5; done
        kill -9 "${_PREFLIGHT_TEMP_PID}" 2>/dev/null || true
        wait "${_PREFLIGHT_TEMP_PID}" 2>/dev/null || true
        _PREFLIGHT_TEMP_PID=""
    fi
    if [[ -n "${_PREFLIGHT_TEMP_DIR}" ]]; then
        left="$(_preflight_server_pids "${_PREFLIGHT_TEMP_DIR}")"
        rm -rf -- "${_PREFLIGHT_TEMP_DIR}" 2>/dev/null || true
        _PREFLIGHT_TEMP_DIR=""
    fi
    if [[ -n "${_PREFLIGHT_CTL_DIR}" ]]; then
        rm -rf -- "${_PREFLIGHT_CTL_DIR}" 2>/dev/null || true
        _PREFLIGHT_CTL_DIR=""
    fi
    # last: a log pipe that is already gone must not cost any of the cleanup above
    [[ -z "${left}" ]] || warn "The temporary test database server is still running (process ${left}). It has no network port; stop it with: sudo kill ${left}"
}

# _preflight_server_pids DIR: the processes (space separated) that still use DIR/data as their data directory. The argument is read from a
# pipe, so this search does not find itself.
_preflight_server_pids() {
    local f out=""
    while IFS= read -r f; do
        f="${f#/proc/}"; out+="${f%/cmdline} "
    done < <(printf -- '--datadir=%s/data\n' "$1" | grep -lzxF -f - /proc/[0-9]*/cmdline 2>/dev/null || true)
    printf '%s' "${out% }"
}

# _preflight_tail FILE: the last lines of a log for an error message. The logs of the temporary server live in the root-only control folder (the
# server's stderr is redirected there by root, never written by the server's own account), and are read without following a link or opening a FIFO.
_preflight_tail() {
    [[ -f "$1" && ! -L "$1" ]] || return 0
    dd if="$1" iflag=nofollow,nonblock bs=64k count=1 2>/dev/null | tail -n 6 | tr -cd '[:print:]\n' | sed 's/^/    /' || true
}

# _preflight_errlines FILE: the error lines of a server / installer log (IT-RT8: its last lines are generic help text), falling back to the tail.
_preflight_errlines() {
    local e
    [[ -f "$1" && ! -L "$1" ]] || return 0
    e="$(dd if="$1" iflag=nofollow,nonblock bs=64k count=1 2>/dev/null | tr -cd '[:print:]\n' | grep -E '\[ERROR\]|error: [0-9]+|^ERROR' | head -n 5 | sed 's/^/    /')" || true
    if [[ -n "${e}" ]]; then printf '%s\n' "${e}"; else _preflight_tail "$1"; fi
}

# _preflight_pick_svc_user [LIVE_DATADIR]: sets _PREFLIGHT_SVC_USER to the unprivileged system account the temporary server runs as, or returns 1
# with the reason in _PREFLIGHT_TEMP_ERR. IT-RT5: the account is resolved to a UID and refused when it is root, owns the live server's data
# directory (or /var/lib/mysql), owns the application folder, is the web user, or has a login shell; "nobody" is no longer a fallback (a shared
# account other processes on the host run as could read the test import's data). The dedicated "rivetit-restore" account is created on demand
# when running as root.
_PREFLIGHT_SVC_USER=""
_preflight_pick_svc_user() {
    local cand uid shell_ datadir bad=0 web_uid="" app_uid="" live_uid="" name why=""
    _PREFLIGHT_SVC_USER=""
    cand="${RIVETIT_RESTORE_TEMP_USER:-rivetit-restore}"
    if ! id "${cand}" >/dev/null 2>&1 && [[ "${cand}" == "rivetit-restore" ]] && command_exists useradd; then
        useradd --system --no-create-home --user-group --shell /usr/sbin/nologin rivetit-restore >/dev/null 2>&1 || true
    fi
    id "${cand}" >/dev/null 2>&1 || { _PREFLIGHT_TEMP_ERR="running as root needs an unprivileged system account for the temporary server and '${cand}' does not exist (create it with: useradd --system --no-create-home --user-group --shell /usr/sbin/nologin rivetit-restore)"; return 1; }
    uid="$(id -u "${cand}")"
    shell_="$(getent passwd "${cand}" | cut -d: -f7)"
    [[ "${uid}" != "0" ]] || why="it is root"
    if [[ -z "${why}" ]]; then
        web_uid="$(id -u www-data 2>/dev/null || true)"
        [[ -z "${web_uid}" || "${uid}" != "${web_uid}" ]] || why="it is the web user"
    fi
    if [[ -z "${why}" && -n "${APP_DIR:-}" && -d "${APP_DIR}" ]]; then
        app_uid="$(stat -c %u -- "${APP_DIR}" 2>/dev/null || true)"
        [[ -z "${app_uid}" || "${uid}" != "${app_uid}" ]] || why="it owns the application folder"
    fi
    if [[ -z "${why}" ]]; then
        datadir="${1:-/var/lib/mysql}"
        for name in "${datadir}" /var/lib/mysql /var/lib/mariadb; do
            [[ -d "${name}" ]] || continue
            live_uid="$(stat -c %u -- "${name}" 2>/dev/null || true)"
            [[ -z "${live_uid}" || "${uid}" != "${live_uid}" ]] || { why="it owns the live database server's data directory (${name})"; break; }
        done
    fi
    if [[ -z "${why}" ]]; then
        case "${shell_}" in */nologin|*/false|"") ;; *) why="it has a login shell (${shell_})";; esac
    fi
    [[ -z "${why}" ]] || { _PREFLIGHT_TEMP_ERR="the account '${cand}' cannot run the temporary server: ${why}. Use a dedicated account (RIVETIT_RESTORE_TEMP_USER, default 'rivetit-restore')."; return 1; }
    _PREFLIGHT_SVC_USER="${cand}"
    return 0
}

# _preflight_start_temp_instance DUMP [TARGET_DEFAULTS]: start a private, throwaway database server (no defaults file, unix socket only, its own datadir and tmpdir,
# no file privileges) just for the test import, so the default restore still test-imports the untrusted dump without touching the live server (IT-RT3 /
# round-3 #86). Sets _PREFLIGHT_TEMP_DIR / _PREFLIGHT_TEMP_PID and prints the path of a client defaults file on stdout. Returns 1 with a reason on
# stderr when it cannot (no server binary, not enough disk, startup failed).
# IT-RT5: as root the installer and the server are run AS the service account (setpriv drops privileges BEFORE the program starts); --user is never
# passed. mariadb-install-db --user as root chowns the live server's PAM helper folder to that account and makes it setuid root, and an
# AppArmor-confined mariadbd has no setuid/setgid capability, so --user could not even start there.
# _preflight_sweep_leftovers BASE: a restore that was killed outright (SIGKILL, power loss) runs no cleanup and leaves its two folders. Removes the ones
# with exactly these names that are real directories, owned by the account running the restore and unchanged for a day; none while a temporary
# server is running.
_preflight_sweep_leftovers() {
    ! pgrep -f '(mariadbd|mysqld) .*/rivetit-restore-test\.' >/dev/null 2>&1 || return 0
    find "${1%/}/" -mindepth 1 -maxdepth 1 -type d -uid "$(id -u)" -mmin +1440 \
        \( -name 'rivetit-restore-test.??????' -o -name 'rivetit-restore-ctl.??????' \) -exec rm -rf -- {} + 2>/dev/null || true
}
_preflight_start_temp_instance() {
    local dump="$1" target_defaults="${2:-}" server="" installer="" base d c need_kb have_kb dump_kb i svc_user="" svc_uid="" svc_gid="" priv=() pw datadir=""
    for server in mariadbd mysqld; do command_exists "${server}" && break; server=""; done
    [[ -n "${server}" ]] || { _PREFLIGHT_TEMP_ERR="no mariadbd/mysqld binary on PATH (this host has only the database client; install the server package, point RIVETIT_RESTORE_SCRATCH_DEFAULTS at an isolated server, or pass --skip-test-import / set RIVETIT_RESTORE_SKIP_TEST_IMPORT=1)"; return 1; }
    for installer in mariadb-install-db mysql_install_db; do command_exists "${installer}" && break; installer=""; done
    [[ -n "${installer}" ]] || { _PREFLIGHT_TEMP_ERR="no mariadb-install-db on PATH (the database server package is missing)"; return 1; }
    base="${RIVETIT_RESTORE_TMPDIR:-${TMPDIR:-/var/tmp}}"
    [[ -d "${base}" && -w "${base}" ]] || { _PREFLIGHT_TEMP_ERR="${base} is not a writable directory (set RIVETIT_RESTORE_TMPDIR)"; return 1; }
    _preflight_sweep_leftovers "${base}"
    dump_kb=$(( ($(stat -c %s -- "${dump}") + 1023) / 1024 ))
    need_kb=$(( dump_kb * 4 + 400 * 1024 ))
    have_kb="$(df -Pk -- "${base}" | awk 'NR==2{print $4}')"
    [[ "${have_kb:-0}" -ge "${need_kb}" ]] || { _PREFLIGHT_TEMP_ERR="not enough free space in ${base} for a test import (need about $(( need_kb / 1024 )) MB, have $(( ${have_kb:-0} / 1024 )) MB; set RIVETIT_RESTORE_TMPDIR to a bigger disk)"; return 1; }
    d="$(mktemp -d "${base%/}/rivetit-restore-test.XXXXXX")" || { _PREFLIGHT_TEMP_ERR="cannot create a temporary directory in ${base}"; return 1; }
    _PREFLIGHT_TEMP_DIR="${d}"
    # IT-RT4: the client's defaults file and the logs live in a root-only 0700 folder; the server's own folders sit under a root-owned traversal-only
    # parent, so the server's OS account can never replace a file the root client reads (it used to own the folder that held client.cnf).
    c="$(mktemp -d "${base%/}/rivetit-restore-ctl.XXXXXX")" || { _PREFLIGHT_TEMP_ERR="cannot create a temporary directory in ${base}"; return 1; }
    _PREFLIGHT_CTL_DIR="${c}"
    chmod 700 "${c}"
    register_exit_hook _preflight_drop_scratch
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap 'exit 129' HUP   # IT-RT8: a dropped SSH session ends the restore through the exit hooks too
    if _rivetit_is_root; then
        if [[ -n "${target_defaults}" ]]; then
            datadir="$(mysql --defaults-file="${target_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT @@datadir' 2>/dev/null || true)"
        fi
        _preflight_pick_svc_user "${datadir}" || return 1
        svc_user="${_PREFLIGHT_SVC_USER}"
        svc_uid="$(id -u "${svc_user}")"; svc_gid="$(id -g "${svc_user}")"
        command_exists setpriv || { _PREFLIGHT_TEMP_ERR="setpriv (util-linux) is needed to run the temporary server without root"; return 1; }
        priv=(setpriv --reuid="${svc_uid}" --regid="${svc_gid}" --clear-groups --)
        chown root:root "${d}"; chmod 711 "${d}"
        install -d -o "${svc_uid}" -g "${svc_gid}" -m 700 "${d}/data" "${d}/tmp" "${d}/run"
    else
        chmod 700 "${d}"
        mkdir -p "${d}/data" "${d}/tmp" "${d}/run"
    fi
    # IT-RT6: SQL root is reachable ONLY through the unix socket by the OS account that runs the restore (root, or the invoking user in a test): the
    # server maps that uid to the SQL account (--auth-root-authentication-method=socket), so there is no passwordless root and no password to leak. An
    # older server without that option falls back to a root password sent on stdin (never argv) and the closed run/ folder below.
    local auth="socket" sock_user
    if _rivetit_is_root; then sock_user="root"; else sock_user="$(id -un)"; fi
    local inst_auth=(--auth-root-authentication-method=socket "--auth-root-socket-user=${sock_user}")
    # (test hook: RIVETIT_RESTORE_TEMP_AUTH=normal makes the first attempt fail, to exercise the fallback on a server that has socket authentication)
    [[ "${RIVETIT_RESTORE_TEMP_AUTH:-socket}" != "normal" ]] || inst_auth=(--rt6-force-the-fallback)
    rivetit_unlocked "${priv[@]}" "${installer}" --no-defaults --datadir="${d}/data" "${inst_auth[@]}" --skip-test-db >"${c}/install.log" 2>&1 \
        || {
            # IT-RT8: fall back to password authentication ONLY when the server did not know the socket-auth option; any other failure (AppArmor, a locked
            # file, no disk) would fail the same way again after another 30 s, and its real message is in the [ERROR] lines, not in the closing help text
            if ! grep -qiE 'unknown (variable|option)|unrecognized option|unrecognised option' "${c}/install.log" 2>/dev/null; then
                _PREFLIGHT_TEMP_ERR="initialising the temporary server failed: $(_preflight_errlines "${c}/install.log" | tr '\n' ' ') (the directory ${base} must be writable by the server and allowed by its AppArmor profile; /tmp and /var/tmp are, set RIVETIT_RESTORE_TMPDIR to one of them)"
                return 1
            fi
            auth="normal"
            find "${d}/data" -mindepth 1 -delete 2>/dev/null || true
            rivetit_unlocked "${priv[@]}" "${installer}" --no-defaults --datadir="${d}/data" --auth-root-authentication-method=normal --skip-test-db >>"${c}/install.log" 2>&1 \
                || { _PREFLIGHT_TEMP_ERR="initialising the temporary server failed: $(_preflight_errlines "${c}/install.log" | tr '\n' ' ')"; return 1; }
        }
    # Like the target where it matters for a faithful import: a big max_allowed_packet (a pasted image in a ticket reply is a multi-MB row) and a
    # redo log that holds a big transaction. The server's stderr goes to a root-only file (no --log-error: that file would belong to its account).
    # Not through rivetit_unlocked: a function started with "&" runs in a subshell of its own, so "$!" would be that subshell, and stopping it
    # would leave the server running. This subshell closes the lock handles and then becomes the server (exec), which "$!" therefore names.
    ( rivetit_close_locks; exec "${priv[@]}" "${server}" --no-defaults --datadir="${d}/data" --tmpdir="${d}/tmp" --socket="${d}/run/s.sock" --pid-file="${d}/run/s.pid" --skip-networking \
        --symbolic-links=0 --default-time-zone='+00:00' --innodb-buffer-pool-size=128M --innodb-log-file-size=96M --max-allowed-packet="${_PREFLIGHT_PKT:-1073741824}" \
        --local-infile=0 --secure-file-priv="${d}/tmp" ) >"${c}/err.log" 2>&1 &
    _PREFLIGHT_TEMP_PID=$!
    # --defaults-file (exclusive) is used for every call: root's ~/.my.cnf or a global [client] socket/host/password cannot redirect or break it. An
    # empty password= line also beats an exported MYSQL_PWD.
    local sql_user="root" start_s="${RIVETIT_RESTORE_TEMP_START_TIMEOUT:-180}"
    [[ "${auth}" == "socket" ]] && sql_user="${sock_user}"
    [[ "${start_s}" =~ ^[0-9]+$ && "${start_s}" -ge 10 ]] || start_s=180
    printf '[client]\nsocket=%s\nprotocol=socket\nuser=%s\npassword=\nmax_allowed_packet=%s\n' "${d}/run/s.sock" "${sql_user}" "${_PREFLIGHT_PKT:-1073741824}" > "${c}/client.cnf"
    chmod 600 "${c}/client.cnf"
    # Wait for the socket (as long as the server is alive: a slow disk needs minutes), then take the folder away from the server's account: it can no
    # longer swap s.sock for a link to another server (the root client would log in there as SQL root), and what is left is a socket that account owns.
    for i in $(seq 1 $((start_s * 4))); do
        kill -0 "${_PREFLIGHT_TEMP_PID}" 2>/dev/null || { _PREFLIGHT_TEMP_ERR="the temporary server exited at startup: $(_preflight_tail "${c}/err.log" | tr '\n' ' ')"; return 1; }
        [[ -S "${d}/run/s.sock" || -L "${d}/run/s.sock" ]] && break
        sleep 0.25
    done
    [[ -S "${d}/run/s.sock" || -L "${d}/run/s.sock" ]] \
        || { _PREFLIGHT_TEMP_ERR="the temporary server did not create its socket within ${start_s} s (RIVETIT_RESTORE_TEMP_START_TIMEOUT): $(_preflight_tail "${c}/err.log" | tr '\n' ' ')"; return 1; }
    if _rivetit_is_root; then
        # IT-RT6: 0700, not 0711: nobody but root can reach the socket (it is mode 777), whatever the SQL accounts allow
        chown root:root "${d}/run"; chmod 700 "${d}/run"
        [[ -S "${d}/run/s.sock" && ! -L "${d}/run/s.sock" && "$(stat -c %u -- "${d}/run/s.sock")" == "${svc_uid}" ]] \
            || { _PREFLIGHT_TEMP_ERR="the temporary server's socket is not a plain socket owned by '${svc_user}' (refusing to connect)"; return 1; }
    else
        [[ ! -L "${d}/run/s.sock" ]] || { _PREFLIGHT_TEMP_ERR="the temporary server's socket is a link (refusing to connect)"; return 1; }
    fi
    for i in $(seq 1 $((start_s * 2))); do
        kill -0 "${_PREFLIGHT_TEMP_PID}" 2>/dev/null || { _PREFLIGHT_TEMP_ERR="the temporary server exited at startup: $(_preflight_tail "${c}/err.log" | tr '\n' ' ')"; return 1; }
        mysql --defaults-file="${c}/client.cnf" -e 'SELECT 1' >/dev/null 2>&1 && break
        sleep 0.5
    done
    mysql --defaults-file="${c}/client.cnf" -e 'SELECT 1' >/dev/null 2>&1 || { _PREFLIGHT_TEMP_ERR="the temporary server did not start answering within ${start_s} s: $(_preflight_tail "${c}/err.log" | tr '\n' ' ')"; return 1; }
    if [[ "${auth}" == "normal" ]]; then
        # Fallback only (server without socket authentication): the new server's root has no password; give it a random one that only this
        # root-only client file knows. The statement goes in on STDIN: an -e argument is readable by every local user in /proc/<pid>/cmdline.
        pw="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)"
        if [[ ${#pw} -ge 16 ]] && printf "ALTER USER 'root'@'localhost' IDENTIFIED BY '%s';\n" "${pw}" | mysql --defaults-file="${c}/client.cnf" >/dev/null 2>&1; then
            printf '[client]\nsocket=%s\nprotocol=socket\nuser=root\npassword=%s\nmax_allowed_packet=%s\n' "${d}/run/s.sock" "${pw}" "${_PREFLIGHT_PKT:-1073741824}" > "${c}/client.cnf"
            chmod 600 "${c}/client.cnf"
        else
            _PREFLIGHT_TEMP_ERR="could not set a password on the temporary server"; return 1
        fi
    fi
    _PREFLIGHT_TEMP_DEFAULTS="${c}/client.cnf"
}

# _preflight_scratch_defaults_reason FILE: allowlist check of an operator-supplied scratch-server defaults file (IT-RT5: a denylist was bypassed by the
# loose-/enable-/maximum- prefixes, abbreviations and !include). Only the client groups and plain connection options are accepted; anything else,
# every "!" directive and every option not named here is refused. Prints the reason and returns 1.
_preflight_scratch_defaults_reason() {
    local f="$1" line key sect="" n=0
    local allow=" host port socket user password protocol ssl ssl-ca ssl-capath ssl-cert ssl-cipher ssl-key ssl-crl ssl-crlpath ssl-verify-server-cert connect-timeout max-allowed-packet default-character-set "
    while IFS= read -r line || [[ -n "${line}" ]]; do
        n=$((n + 1))
        line="${line#"${line%%[![:space:]]*}"}"; line="${line%"${line##*[![:space:]]}"}"
        [[ -z "${line}" || "${line}" == \#* || "${line}" == \;* ]] && continue
        if [[ "${line}" == \!* ]]; then echo "line ${n}: a '!' directive (!include / !includedir) is not accepted"; return 1; fi
        if [[ "${line}" == \[* ]]; then
            sect="${line//[[:space:]]/}"
            case "${sect}" in
                '[client]'|'[mysql]'|'[mariadb-client]'|'[client-server]'|'[client-mariadb]'|'[mysql-client]') ;;
                *) echo "line ${n}: the option group ${sect} is not accepted (only [client] / [mysql] / [mariadb-client] / [client-server] / [client-mariadb])"; return 1;;
            esac
            continue
        fi
        [[ -n "${sect}" ]] || { echo "line ${n}: an option before any [group]"; return 1; }
        key="${line%%=*}"; key="${key%"${key##*[![:space:]]}"}"; key="${key//_/-}"; key="${key,,}"
        [[ "${allow}" == *" ${key} "* ]] || { echo "line ${n}: the option '${key}' is not accepted (allowed: ${allow})"; return 1; }
    done < "${f}"
    return 0
}

# _restore_account_reason DEFAULTS_FILE DB SCHEMAS_FILE [PRIVS_OUT_FILE]: the restore account must be confined to the target schema DB. Prints why and returns
# 1 when it is not. IT-RT6: judged as an ALLOWLIST of exact SHOW GRANTS shapes (sql_dump_filter.php --check-account: only USAGE on *.* and grants on the
# target schema itself; any role, proxy, wildcard schema, other schema, mysql schema, global privilege or GRANT OPTION is refused), plus what the session
# really has: no active or applicable role, and no schema other than the target visible in SHOW DATABASES (SCHEMAS_FILE holds that list). The account's
# privileges on the target schema are written to PRIVS_OUT_FILE for the DEFINER / object-privilege check of the dump. RIVETIT_RESTORE_ALLOW_PRIVILEGED=1
# accepts an unconfined account knowingly (the caller). deploy/install.sh creates an account limited to the application schema.
_restore_account_reason() {
    # runs in a $(...) subshell in the caller, so its temp file is removed here (the caller's exit hook never sees it)
    local gf rc=0
    gf="$(mktemp)" || { echo "cannot create a temporary file"; return 1; }
    _restore_account_reason_in "$1" "$2" "$3" "${4:-}" "${gf}" || rc=$?
    # the grant lines carry the account's password hash (IT-RT8: shredded like the other secret-bearing temp files)
    shred -u -- "${gf}" 2>/dev/null || rm -f -- "${gf}"
    return "${rc}"
}
# _restore_server_has_public_role VERSION: IT-RT13 (same rule as setupServerHasPublicRole in setup/setup_functions.php): only MariaDB >= 10.11 has the PUBLIC role;
# MySQL (any version) and older MariaDB cannot. An unreadable version counts as "has it" (fail closed).
_restore_server_has_public_role() {
    local v="${1:-}" vc="${2:-}"
    v="${v#"${v%%[![:space:]]*}"}"
    [[ -n "${v}" ]] || return 0
    # IT-RT14: VERSION() is rewritten by "mariadbd --version=8.0.x" and by SQL proxies; @@version_comment still says MariaDB (version unknown: fail closed)
    if [[ "${v,,}" != *mariadb* ]]; then [[ "${vc,,}" == *mariadb* ]]; return; fi
    v="${v#5.5.5-}"
    [[ "${v}" =~ ^([0-9]+)\.([0-9]+) ]] || return 0
    (( BASH_REMATCH[1] > 10 || (BASH_REMATCH[1] == 10 && BASH_REMATCH[2] >= 11) ))
}
_restore_account_reason_in() {
    local defaults_file="$1" db="$2" schemas_file="$3" privs_out="$4" grants_file="$5" out role roles extra
    command_exists php || { echo "php is needed to read the account's grants"; return 1; }
    # IT-RT8: plain SHOW GRANTS (the account's own and its roles' lines) PLUS the grants made TO PUBLIC (MariaDB >= 10.11 only; the statement fails on other
    # servers, which have no PUBLIC): FOR CURRENT_USER() left them out, so an account holding only a schema grant looked confined while PUBLIC gave it
    # FILE / CREATE USER / SELECT on mysql.global_priv
    mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B --raw -e 'SHOW GRANTS' > "${grants_file}" 2>/dev/null || { echo "SHOW GRANTS failed"; return 1; }
    # IT-RT13: parity with the setup wizard (setupCheckRestoreSql): a failure of the PUBLIC statement means "no PUBLIC grants" only where the server cannot have a PUBLIC
    # role (MySQL, MariaDB < 10.11) or on a plain syntax error (1064); on MariaDB >= 10.11 any other failure (a dropped connection, a privilege error) could be hiding
    # table- or routine-level PUBLIC grants, so the restore is refused instead of reading "|| true" as "none"
    local pub_err pub_rc=0 pub_ver pub_vc
    pub_err="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B --raw -e 'SHOW GRANTS FOR PUBLIC' 2>&1 >> "${grants_file}")" || pub_rc=$?
    if [[ ${pub_rc} -ne 0 && "${pub_err}" != *"ERROR 1064"* ]]; then
        pub_ver="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT VERSION()' 2>/dev/null | head -n1 || true)"
        pub_vc="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT @@version_comment' 2>/dev/null | head -n1 || true)"
        if _restore_server_has_public_role "${pub_ver}" "${pub_vc}"; then
            echo "SHOW GRANTS FOR PUBLIC failed (${pub_err:0:120}), so the privileges granted to every account cannot be checked"; return 1
        fi
    fi
    out="$(php "${_COMMON_LIB_DIR}/sql_dump_filter.php" --check-account --target-db="${db}" --deny-schemas-file="${schemas_file}" "${grants_file}" 2>&1)" || { echo "${out}"; return 1; }
    role="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "SELECT IFNULL(CURRENT_ROLE(), '')" 2>/dev/null || true)"
    if [[ -n "${role}" && "${role}" != "NONE" ]]; then echo "the restore session has an active role (${role}), which carries privileges SHOW GRANTS does not list"; return 1; fi
    roles="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT COUNT(*) FROM information_schema.APPLICABLE_ROLES' 2>/dev/null || echo 0)"
    if [[ "${roles:-0}" =~ ^[0-9]+$ && "${roles:-0}" -gt 0 ]]; then echo "the restore account can use ${roles} role(s), which carry privileges SHOW GRANTS does not list"; return 1; fi
    extra="$(grep -v -x -F -e information_schema -e performance_schema -e "${db}" -- "${schemas_file}" 2>/dev/null | head -3 | tr '\n' ' ' || true)"
    if [[ -n "${extra// /}" ]]; then echo "the restore account can see other schemas (${extra% }), so it is not limited to '${db}'"; return 1; fi
    [[ -z "${privs_out}" ]] || printf '%s\n' "${out#PRIVS=}" > "${privs_out}"
    return 0
}

# _restore_target_packet DEFAULTS_FILE: the TARGET server's max_allowed_packet (IT-RT8). The test import used to run with a fixed 1G, so a statement bigger than
# the target accepts (a 20 MB pasted-image row on a 16 MB server) passed the preflight and failed in the real import, after the drops. Clipped to the server's
# own range; 16 MB (the default) when it cannot be read.
_restore_target_packet() {
    local v
    v="$(mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT @@global.max_allowed_packet' 2>/dev/null | head -n1 || true)"
    [[ "${v}" =~ ^[0-9]+$ ]] || v=16777216
    [[ "${v}" -ge 1024 ]] || v=1024
    [[ "${v}" -le 1073741824 ]] || v=1073741824
    printf '%s' "${v}"
}

# rivetit_restore_import DEFAULTS_FILE DB DUMP: the REAL import, under the same overall time limit as the test import (RIVETIT_RESTORE_IMPORT_TIMEOUT, default
# 14400 s; the per-statement limit is in the pinned session). Returns the client's status (124 / 137 = time limit).
# IT-RT9: the import runs in the BACKGROUND and is waited for (like the test import), so a Ctrl-C / hang-up / TERM is handled at once by the traps below: they
# stop the client and then KILL the import's own server thread. That thread is found by a named lock the import session takes first (GET_LOCK in front of the
# dump; IS_USED_LOCK names its connection id): a client that was stopped does not end the statement it started (a looping trigger, SLEEP, a wait function
# keep a thread and its metadata locks alive), and a filter on "TIME >= 30" missed a loop that runs many short statements. A MySQL server has no per-statement
# limit, so on MySQL the time limit stops the client and this kill stops the server side.
_RESTORE_IMPORT_PID=""
_RESTORE_IMPORT_LOCK=""
_RESTORE_IMPORT_DEFAULTS=""
_RESTORE_IMPORT_DB=""
_restore_import_cleanup() {
    local i
    if [[ -n "${_RESTORE_IMPORT_PID}" ]]; then
        # IT-RT10: the import was still running when this script was told to stop (Ctrl-C, a dropped SSH session, TERM): the restore scripts' own "may be partially
        # restored" text never runs on this path, so say it here, once, whatever stopped the script
        warn "The restore was INTERRUPTED while the database import was running: the database may now be partially restored. Do not use it as it is: run the restore again, or restore the pre-restore safety backup if this run took one (it did not when --no-pre-restore-backup-confirmed was passed, and the restore.sh / restore_admin_zip.sh output above says where it was written)."
        kill -TERM "${_RESTORE_IMPORT_PID}" 2>/dev/null || true   # timeout relays it to the client
        for i in $(seq 1 20); do kill -0 "${_RESTORE_IMPORT_PID}" 2>/dev/null || break; sleep 0.25; done
        kill -KILL "${_RESTORE_IMPORT_PID}" 2>/dev/null || true
        wait "${_RESTORE_IMPORT_PID}" 2>/dev/null || true
        _RESTORE_IMPORT_PID=""
        _restore_kill_import_threads "${_RESTORE_IMPORT_DEFAULTS}" "${_RESTORE_IMPORT_DB}" "${_RESTORE_IMPORT_LOCK}"
    fi
    return 0
}
rivetit_restore_import() {
    local rc=0 limit="${RIVETIT_RESTORE_IMPORT_TIMEOUT:-14400}" pkt lock
    pkt="$(_restore_target_packet "$1")"
    [[ "${limit}" =~ ^[0-9]+$ && "${limit}" -ge 1 ]] || limit=14400
    lock="rivetit_restore_$$_${RANDOM}${RANDOM}"
    _RESTORE_IMPORT_LOCK="${lock}"; _RESTORE_IMPORT_DEFAULTS="$1"; _RESTORE_IMPORT_DB="$2"
    register_exit_hook _restore_import_cleanup
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap 'exit 129' HUP
    # IT-RT10: the lock statement goes on the SAME line as the dump's first line (a space, no newline), so the "ERROR nnnn at line N" the client prints is the
    # line of the dump file itself; a dump that starts with a DELIMITER line (only valid at the start of a line) gets the lock on a line of its own
    local lsep=' '
    # IT-RT11: judged on the first line with its leading blanks removed (" DELIMITER $$" is a client command too), not on the file's first 9 bytes
    [[ "$(head -c 4096 -- "$3" 2>/dev/null | sed -n -e '1{s/^[[:space:]]*//;p;q}' | head -c 9 | tr 'a-z' 'A-Z')" != "DELIMITER" ]] || lsep=$'\n'
    { printf "DO GET_LOCK('%s', 0);%s" "${lock}" "${lsep}"; cat -- "$3"; } | timeout --kill-after=30 "${limit}" mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" --max-allowed-packet="${pkt}" "$2" &
    _RESTORE_IMPORT_PID=$!
    wait "${_RESTORE_IMPORT_PID}" || rc=$?
    if [[ ${rc} -eq 124 || ${rc} -eq 137 ]]; then
        warn "The import did not finish within ${limit} s (RIVETIT_RESTORE_IMPORT_TIMEOUT) and was stopped."
    fi
    # the client has ended (or was stopped by the time limit); the statement it ran may not have: kill what still holds the import's lock
    _RESTORE_IMPORT_PID=""
    if [[ ${rc} -ne 0 ]]; then
        _restore_kill_import_threads "$1" "$2" "${lock}"
    fi
    return "${rc}"
}

# _restore_kill_import_threads DEFAULTS_FILE DB LOCK: KILL CONNECTION for the session that holds the named lock the import took (IS_USED_LOCK = its connection id).
# Retried, and the answer is reported: a thread that cannot be killed is a warning, never silence. Never fatal.
_restore_kill_import_threads() {
    local lock="${3:-}" id left i qrc failed=0
    [[ -n "${1:-}" && "${lock}" =~ ^rivetit_restore_[0-9]+_[0-9]+$ ]] || return 0
    for i in 1 2 3; do
        qrc=0
        id="$(timeout 20 mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "SELECT IFNULL(IS_USED_LOCK('${lock}'), '')" 2>/dev/null)" || qrc=$?
        if [[ ${qrc} -ne 0 ]]; then
            # IT-RT10: the question itself failed (the account is at MAX_USER_CONNECTIONS because the looping thread still holds its slot, the server is at
            # max_connections, the query timed out): that is NOT "nothing holds the lock" - the thread may well still be running. Try again, then say so.
            failed=1
            sleep 1
            continue
        fi
        failed=0
        [[ "${id}" =~ ^[0-9]+$ ]] || return 0   # nothing holds the lock: the import session is gone
        timeout 20 mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" -e "KILL CONNECTION ${id}" >/dev/null 2>&1 || true
        sleep 1
    done
    if [[ ${failed} -eq 1 ]]; then
        warn "Could not ask the database server whether the import's server thread is still running (the query failed or timed out, e.g. the account is at its connection limit). A looping trigger may still be running: look for it with SHOW PROCESSLIST (the session holding the lock '${lock}') and KILL CONNECTION it before restoring again."
        return 0
    fi
    left="$(timeout 20 mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "SELECT IFNULL(IS_USED_LOCK('${lock}'), '')" 2>/dev/null || true)"
    [[ ! "${left}" =~ ^[0-9]+$ ]] || warn "The import's server thread (connection ${left}) could not be killed; kill it by hand (KILL CONNECTION ${left}) before restoring again."
    return 0
}

# _preflight_make_confined_account PRIVS_CSV DEFINERS_FILE: on the private temporary server, create an account that holds exactly the restore account's
# privileges on the throwaway schema (and the DEFINER accounts the dump names, locked, with the same privileges, so a trigger can fire), then write a
# client defaults file for it in the root-only control folder (the password never reaches an argument list). IT-RT7: the test import used to run as
# the temporary server's root, which passes every privilege and DEFINER error the confined account of the REAL import would hit. Prints the defaults file
# path; returns 1 (with nothing created that matters: the server is thrown away) when the account cannot be built, and the caller then falls back to root.
_preflight_make_confined_account() {
    local privs_csv="$1" definers_file="$2" acct pw pw2 plist="" pv sql="" du dh d q bs sq need_set_user=0
    bs='\'; sq="'"
    [[ -n "${_PREFLIGHT_TEMP_PID}" && -n "${_PREFLIGHT_CTL_DIR}" && -n "${_PREFLIGHT_TEMP_DEFAULTS}" ]] || return 1
    acct="rcheck_u${RANDOM}${RANDOM}"
    pw="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)"
    pw2="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)"   # the definer accounts are never logged into
    [[ ${#pw} -ge 16 && ${#pw2} -ge 16 ]] || return 1
    local IFS=','
    for pv in ${privs_csv}; do
        pv="${pv#"${pv%%[![:space:]]*}"}"; pv="${pv%"${pv##*[![:space:]]}"}"
        [[ -n "${pv}" ]] || continue
        [[ "${pv}" =~ ^[A-Z][A-Z\ ]*$ ]] || return 1
        [[ "${pv}" != "USAGE" ]] || continue
        [[ "${pv}" != "ALL" ]] || pv="ALL PRIVILEGES"
        plist+="${plist:+, }${pv}"
    done
    unset IFS
    [[ -n "${plist}" ]] || return 1
    q="\`${_PREFLIGHT_SCRATCH_DB}\`"
    local dplist="${plist}"
    [[ "${plist}" == *"ALL PRIVILEGES"* ]] || dplist="${plist}, EXECUTE, ALTER ROUTINE"
    sql="CREATE USER '${acct}'@'localhost' IDENTIFIED BY '${pw}';
GRANT ${plist} ON ${q}.* TO '${acct}'@'localhost';
"
    if [[ -n "${definers_file}" && -s "${definers_file}" ]]; then
        while IFS= read -r d || [[ -n "${d}" ]]; do
            [[ "${d}" == *@* ]] || continue
            du="${d%@*}"; dh="${d##*@}"
            du="${du//${bs}/${bs}${bs}}"; du="${du//${sq}/${sq}${sq}}"; dh="${dh//${bs}/${bs}${bs}}"; dh="${dh//${sq}/${sq}${sq}}"
            # IT-RT8: ACCOUNT LOCK (nobody logs in as a definer; a trigger or routine of a locked definer still runs). The definer also gets EXECUTE and
            # ALTER ROUTINE on the scratch schema: in the REAL import the creator is the definer, and automatic_sp_privileges gives the creator those two on
            # every routine it creates; here the creator is the test account, so without them a view or trigger that calls the dump's own routine failed
            # the test import (ERROR 1370) although the real import works
            sql+="CREATE USER IF NOT EXISTS '${du}'@'${dh}' IDENTIFIED BY '${pw2}' ACCOUNT LOCK;
GRANT ${dplist} ON ${q}.* TO '${du}'@'${dh}';
"
            need_set_user=1
        done < "${definers_file}"
    fi
    # the account may create objects for the definers above (the real account is one of them); not needed, so not granted, when the dump names no definer
    [[ ${need_set_user} -eq 0 ]] || sql+="GRANT SET USER ON *.* TO '${acct}'@'localhost';
"
    printf '%s' "${sql}" | mysql --defaults-file="${_PREFLIGHT_TEMP_DEFAULTS}" --force >/dev/null 2>"${_PREFLIGHT_CTL_DIR}/acct.err" || true
    # a bad CREATE/GRANT must not be hidden by --force: prove the account holds what was asked
    local got
    got="$(mysql --defaults-file="${_PREFLIGHT_TEMP_DEFAULTS}" -N -B -e "SHOW GRANTS FOR '${acct}'@'localhost'" 2>/dev/null)" || return 1
    grep -q -F "${q}" <<< "${got}" || return 1
    if [[ ${need_set_user} -eq 1 ]] && ! grep -q -E 'SET USER|SUPER|ALL PRIVILEGES ON \*\.\*' <<< "${got}"; then
        # IT-RT8: a server older than MariaDB 10.5.2 has no SET USER privilege (the GRANT above failed under --force): SUPER does the same job, and this
        # server is thrown away. If that fails too the caller falls back to root with its warning, instead of refusing a valid restore.
        printf "GRANT SUPER ON *.* TO '%s'@'localhost';\n" "${acct}" | mysql --defaults-file="${_PREFLIGHT_TEMP_DEFAULTS}" >/dev/null 2>&1 || return 1
    fi
    printf '[client]\nsocket=%s\nprotocol=socket\nuser=%s\npassword=%s\nmax_allowed_packet=%s\n' "${_PREFLIGHT_TEMP_DIR}/run/s.sock" "${acct}" "${pw}" "${_PREFLIGHT_PKT:-1073741824}" > "${_PREFLIGHT_CTL_DIR}/acct.cnf"
    chmod 600 "${_PREFLIGHT_CTL_DIR}/acct.cnf"
    mysql --defaults-file="${_PREFLIGHT_CTL_DIR}/acct.cnf" -e 'SELECT 1' >/dev/null 2>&1 || return 1
    printf '%s' "${_PREFLIGHT_CTL_DIR}/acct.cnf"
}

# (7 = uploads/ is not in the safety backup: accepted, with "warn", only when the caller says its restore leaves uploads/ alone and not strict.)
# rivetit_safety_backup_verdict <backup.sh exit status> [strict 0|1] [uploads untouched 0|1]: IT-RT15. What a restore tool does with the exit status of its pre-restore safety backup.
# Prints "ok" (0), "warn" (the archive was written but backup.sh has a complaint: 3 off-site copy failed, 4 no table snapshot, 5 the restore tools would refuse the
# archive's dump, 6 the dump check did not complete) or "fail" (nothing usable was written). A refused dump check must NOT stop a restore: the safety archive still
# holds the data, and the restore may be exactly what repairs the problem. With strict=1 (the operator's explicit --strict-safety-backup) 3-6 fail as before.
rivetit_safety_backup_verdict() {
    local rc="$1" strict="${2:-0}" untouched="${3:-0}"
    case "${rc}" in
        0) printf 'ok' ;;
        3|4|5|6) if [[ "${strict}" == "1" ]]; then printf 'fail'; else printf 'warn'; fi ;;
        7) if [[ "${untouched}" == "1" && "${strict}" != "1" ]]; then printf 'warn'; else printf 'fail'; fi ;;
        *) printf 'fail' ;;
    esac
}

# rivetit_backup_dump_check DEFAULTS_FILE DUMP DB [PHP]: IT-RT13. The restore-time statement check (sql_dump_filter.php) run at BACKUP time with the SAME context the restore
# gives it (the schemas on the server, the server version, the confined account's privileges and CURRENT_USER for the DEFINER / privilege checks, the binary-log
# gate), so a dump that only the restore's own context would refuse (another DEFINER, a missing TRIGGER / CREATE VIEW privilege, a trigger under log_bin with
# log_bin_trust_function_creators=0) is found now and not on the day of the restore. It does NOT run the test import (that needs a private server). Prints the
# checker's output; returns the checker's status (0 = passes, 3 = refused, anything else = it could not run). Never dies and never touches the caller's state
# (the whole body runs in a subshell), so a backup run can call it without risk.
rivetit_backup_dump_check() {
    (
        local defaults_file="$1" dump="$2" db="$3" php_bin="${4:-php}" deny_file privs_file cur_user server_version binlog_v rc=0 args=()
        deny_file="$(mktemp)" || exit 70
        privs_file="$(mktemp)" || { rm -f -- "${deny_file}"; exit 70; }
        trap 'rm -f -- "${deny_file}" "${privs_file}"' EXIT
        MYSQL_SANDBOX_ARGS=()
        # die() exits the shell it runs in: probe in a nested subshell first, so an unsuitable client is exit 71 and not a stray exit 1
        ( mysql_require_sandbox ) >/dev/null 2>&1 || exit 71
        mysql_require_sandbox >/dev/null 2>&1
        mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SHOW DATABASES' > "${deny_file}" 2>/dev/null || exit 72
        server_version="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT VERSION()' 2>/dev/null | head -n1 || true)"
        local acct_why=""
        if acct_why="$(_restore_account_reason "${defaults_file}" "${db}" "${deny_file}" "${privs_file}" 2>/dev/null)"; then
            cur_user="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT CURRENT_USER()' 2>/dev/null | head -n1 || true)"
            binlog_v="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT @@global.log_bin, @@global.log_bin_trust_function_creators' 2>/dev/null | head -n1 || true)"
            [[ "${binlog_v}" != $'1\t0' ]] || args+=(--binlog-no-trust)
            args+=(--account-privs="$(head -n1 "${privs_file}" 2>/dev/null || true)")
            [[ -z "${cur_user}" ]] || args+=(--current-user="${cur_user}")
        else
            # IT-RT14: the backup account is not confined to the application schema, so the privilege checks cannot run (the restore does not run them either for a
            # privileged restore: it only warns about a DEFINER); the operator is told on stderr (the caller captures stdout only) that the restore tools refuse this
            # account unless RIVETIT_RESTORE_ALLOW_PRIVILEGED=1, instead of the backup looking fine
            echo "NOTE: the database account of this backup is not confined to '${db}' (${acct_why:-no reason given}); the privilege checks were skipped, and a restore as this account is refused unless RIVETIT_RESTORE_ALLOW_PRIVILEGED=1" >&2
        fi
        # IT-RT14: the target's own schema stays on the deny list; the checker is told its name and lets a CREATE VIEW (only) qualify with it, exact spelling
        # (no second, predictable temp file: the filtered list used to be "${deny_file}.f" in /tmp, which a local account could plant)
        args+=(--own-schema="${db}")
        [[ "$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT @@lower_case_table_names' 2>/dev/null | head -n1 || true)" =~ ^[12]$ ]] && args+=(--own-schema-ci)
        # IT-RT14: bounded (the checker reads about 9 MB/s): a stuck or very slow run ends as exit 124, which deploy/backup.sh reports as "the restore check did not complete"
        timeout "${RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT:-1800}" "${php_bin}" -d memory_limit=512M "${_COMMON_LIB_DIR}/sql_dump_filter.php" --deny-schemas-file="${deny_file}" --server-version="${server_version}" "${args[@]}" "${dump}" 2>&1 || rc=$?
        exit "${rc}"
    )
}

# sql_dump_preflight: check a dump BEFORE anything in the target database is dropped.
#  1. The whole dump goes through deploy/lib/sql_dump_filter.php, an exact-allowlist tokenizer (strings, comments, executable comments, DELIMITER):
#     anything it does not recognise is hostile (a backslash command, USE/CONNECT/SOURCE/LOAD DATA/SYSTEM/GRANT, CREATE/DROP DATABASE, a
#     schema-qualified name, an executable comment that is not one mysqldump writes, a hex-built SQL mode ...). Bodies of views/triggers/routines may not
#     name a schema that exists on the target's server (SHOW DATABASES is fed to the filter). The filter is defence in depth: the real isolation is the
#     client flags (MYSQL_SANDBOX_ARGS), the test import below and, where you can, a restore account that only has rights on the target schema.
#  2. A test import (sandboxed) always runs, ONLY on an isolated instance, never on the target's own server:
#       - RIVETIT_RESTORE_SCRATCH_DEFAULTS=<mysql defaults file> names a SEPARATE server that holds no user schemas (root-owned file, not group/other
#         writable; the server must be dedicated to this: it is refused when it holds any schema of its own, or the target's); or
#       - unset (the default): a private temporary mariadbd is started on a unix socket in RIVETIT_RESTORE_TMPDIR (default /var/tmp), the dump is
#         imported there and the server and its files are removed again on exit, interrupt and termination;
#       - RESTORE_SKIP_TEST_IMPORT=1 (the scripts' --skip-test-import) skips it on purpose, with a warning. Nothing else skips it.
#     The throwaway schema is dropped on exit, interrupt and termination.
# $1 = mysql --defaults-extra-file of the TARGET, $2 = dump file, $3 = target database name. Needs mysql_require_sandbox to have run.
sql_dump_preflight() {
    local defaults_file="$1" dump="$2" db="$3"
    command_exists php || die "php is required to check the dump before import (deploy/lib/sql_dump_filter.php) but is not on PATH."
    local out rc=0 deny_file
    # The schemas that exist on the target's server: a view/trigger/routine body in the dump may not name any of them (IT-RT3 M4). The dump's own
    # target schema is on the list too (mysqldump never qualifies a name with it).
    deny_file="$(mktemp)"; register_tmpfile "${deny_file}"
    mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SHOW DATABASES' > "${deny_file}" 2>/dev/null \
        || die "Cannot list the schemas on the target server to check the dump against (SHOW DATABASES failed). Nothing in '${db}' was changed."
    # IT-RT5: the filter reads a backslash as an escape and a double quote as a string quote. A target whose global sql_mode has NO_BACKSLASH_ESCAPES or
    # ANSI_QUOTES used to be refused; now every connection of the restore starts from a PINNED session (mysql_require_sandbox: utf8mb4, a plain sql_mode),
    # so the target's own setting cannot change how a dump is read, and the dump itself may only restore the pinned values or set a mode from a short list.
    local target_modes
    target_modes="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "SELECT CONCAT(@@GLOBAL.sql_mode, '|', @@SESSION.sql_mode)" 2>/dev/null)" \
        || die "Cannot read the target server's sql_mode. Nothing in '${db}' was changed."
    if [[ "${target_modes%%|*}" == *NO_BACKSLASH_ESCAPES* || "${target_modes%%|*}" == *ANSI_QUOTES* ]]; then
        info "The target's global sql_mode (${target_modes%%|*}) includes NO_BACKSLASH_ESCAPES / ANSI_QUOTES; the restore session overrides it with a pinned sql_mode, so the dump is read the way it was checked."
    fi
    # The restore must not run as a server-wide account: whatever slips through the checks is then confined to the target schema.
    local acct_why privs_file definers_file confined=0 filter_args=()
    privs_file="$(mktemp)"; register_tmpfile "${privs_file}"
    definers_file="$(mktemp)"; register_tmpfile "${definers_file}"
    if ! acct_why="$(_restore_account_reason "${defaults_file}" "${db}" "${deny_file}" "${privs_file}")"; then
        if [[ "${RIVETIT_RESTORE_ALLOW_PRIVILEGED:-0}" == "1" ]]; then
            warn "The restore account is not confined to the application schema (${acct_why}); continuing because RIVETIT_RESTORE_ALLOW_PRIVILEGED=1."
        else
            die "Refusing to restore as a server-wide account: ${acct_why}. Use the application's own database user (limited to '${db}'), or set RIVETIT_RESTORE_ALLOW_PRIVILEGED=1 to accept the risk. Nothing in '${db}' was changed."
        fi
    else
        # IT-RT6: the real import runs as THIS confined account, so the checker also refuses, before anything is dropped, a trigger / view / routine with
        # another DEFINER or one the account has no TRIGGER / CREATE VIEW / CREATE ROUTINE privilege for (the test import runs as the temp server's root and
        # would pass it, then the real import died midway).
        local cur_user
        cur_user="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT CURRENT_USER()' 2>/dev/null || true)"
        confined=1
        # IT-RT8: binary log on + log_bin_trust_function_creators=0 + an account without SUPER (a confined account never has it): a trigger or function in
        # the dump cannot be created by the real import (ERROR 1419 / 1418), which the SUPER-less private test server (no binlog) does not show
        local binlog_v
        binlog_v="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT @@global.log_bin, @@global.log_bin_trust_function_creators' 2>/dev/null | head -n1 || true)"
        [[ "${binlog_v}" != $'1\t0' ]] || filter_args+=(--binlog-no-trust)
        if [[ -n "${RIVETIT_PREFLIGHT_REQUIRED_PRIVS:-}" ]]; then   # restore scripts: rivetit_require_app_grants asks for these afterwards
            printf '%s,%s\n' "$(head -n1 "${privs_file}" 2>/dev/null || true)" "${RIVETIT_PREFLIGHT_REQUIRED_PRIVS}" > "${privs_file}.new" && cat "${privs_file}.new" > "${privs_file}"; rm -f "${privs_file}.new"
        fi
        filter_args+=(--account-privs="$(head -n1 "${privs_file}" 2>/dev/null || true)")
        [[ -z "${cur_user}" ]] || filter_args+=(--current-user="${cur_user}")
    fi
    # IT-RT6: "/*M!100616" comments are executed only by MariaDB >= 10.6.16; the checker needs to know which server will read the dump.
    local server_version
    server_version="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT VERSION()' 2>/dev/null || true)"
    # IT-RT14: the target's own schema stays on the deny list; the checker is told its name and lets a CREATE VIEW (only) qualify with it, with the exact spelling
    # (no predictable "${deny_file}.f" in /tmp any more); a case-insensitive match only where the server folds schema names (lower_case_table_names 1/2)
    filter_args+=(--own-schema="${db}")
    [[ "$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e 'SELECT @@lower_case_table_names' 2>/dev/null | head -n1 || true)" =~ ^[12]$ ]] && filter_args+=(--own-schema-ci)
    out="$(php -d memory_limit=512M "${_COMMON_LIB_DIR}/sql_dump_filter.php" --deny-schemas-file="${deny_file}" --server-version="${server_version}" --definers-file="${definers_file}" "${filter_args[@]}" "${dump}" 2>&1)" || rc=$?
    if [[ ${rc} -ne 0 ]]; then
        die "Refusing to import ${dump}: ${out:-the dump checker failed (exit ${rc})}. Nothing in '${db}' was changed."
    fi
    info "The dump passed the statement allowlist check."
    # IT-RT7: every DEFINER the dump names, against the target's accounts. A confined restore account was already compared by the checker (a DEFINER other
    # than the account itself is refused). A privileged restore can create an object for any account, whether it exists or not; an object whose definer
    # does not exist is created with a warning and then fails every time it is used ("The user specified as a definer does not exist"), so say so now.
    if [[ ${confined} -eq 0 && -s "${definers_file}" ]]; then
        local have_accts missing_d="" dn
        if have_accts="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "SELECT CONCAT(User, '@', LOWER(Host)) FROM mysql.user" 2>/dev/null)"; then
            while IFS= read -r dn || [[ -n "${dn}" ]]; do
                [[ -n "${dn}" ]] || continue
                grep -qxF -- "${dn}" <<<"${have_accts}" || missing_d+="${dn} "
            done < "${definers_file}"
            [[ -z "${missing_d}" ]] || warn "The dump creates triggers/views/routines for DEFINER account(s) that do not exist on the target server (${missing_d% }): they will be created but fail when used. Create the account(s) or edit the dump."
        else
            warn "Cannot read mysql.user to compare the dump's DEFINER accounts ($(tr '\n' ' ' < "${definers_file}" | cut -c1-120)) with the target's; check them by hand."
        fi
    fi

    _PREFLIGHT_PKT="$(_restore_target_packet "${defaults_file}")"   # IT-RT8: the test import has the target's packet limit
    local scratch_defaults="${RIVETIT_RESTORE_SCRATCH_DEFAULTS:-}" scratch_opt="--defaults-file"
    if [[ -z "${scratch_defaults}" ]]; then
        if [[ "${RESTORE_SKIP_TEST_IMPORT:-0}" == "1" || "${RIVETIT_RESTORE_SKIP_TEST_IMPORT:-0}" == "1" ]]; then
            warn "The test import was skipped on request (--skip-test-import): the dump was only checked by the statement allowlist; the real import is sandboxed (--sandbox --binary-mode --local-infile=0)."
            return 0
        fi
        info "Starting a private temporary database server for the test import (set RIVETIT_RESTORE_SCRATCH_DEFAULTS to use your own isolated one, or pass --skip-test-import to skip it)..."
        _preflight_start_temp_instance "${dump}" "${defaults_file}" \
            || die "Cannot run the test import on a temporary server: ${_PREFLIGHT_TEMP_ERR:-unknown reason}. Nothing in '${db}' was changed. Fix that, point RIVETIT_RESTORE_SCRATCH_DEFAULTS at an isolated server, or re-run with --skip-test-import to go without it."
        scratch_defaults="${_PREFLIGHT_TEMP_DEFAULTS}"
        scratch_opt="--defaults-file"
    else
        [[ -r "${scratch_defaults}" ]] || die "RIVETIT_RESTORE_SCRATCH_DEFAULTS=${scratch_defaults} is not readable. Nothing in '${db}' was changed."
        # The defaults file decides which server the root-run client talks to and which plugins it loads: it must not be rewritable by anyone else.
        local why
        why="$(rivetit_path_trusted "${scratch_defaults}")" || die "RIVETIT_RESTORE_SCRATCH_DEFAULTS=${scratch_defaults} is not trusted (${why}): it and its folders must be owned by root and not group/other writable. Nothing in '${db}' was changed."
        # IT-RT5: an ALLOWLIST (client groups, connection options only; no "!" directive). A denylist was bypassed by loose-/enable-/maximum-
        # prefixes, abbreviations and !include. The options the client ends up with (--print-defaults) are checked against the same list as well.
        local dwhy
        dwhy="$(_preflight_scratch_defaults_reason "${scratch_defaults}")" || die "RIVETIT_RESTORE_SCRATCH_DEFAULTS=${scratch_defaults} is refused: ${dwhy}. Nothing in '${db}' was changed."
        local popt
        while IFS= read -r popt; do
            [[ "${popt}" == --* ]] || continue
            # IT-RT6: --print-defaults echoes the spelling of the file ("max_allowed_packet"); the options are the same with "_" or "-"
            local popt_name="${popt%%=*}"; popt_name="${popt_name//_/-}"; popt_name="${popt_name,,}"
            case "${popt_name}" in
                --host|--port|--socket|--user|--password|--protocol|--ssl*|--connect-timeout|--max-allowed-packet|--default-character-set|--print-defaults) ;;
                *) die "RIVETIT_RESTORE_SCRATCH_DEFAULTS=${scratch_defaults} yields the client option '${popt%%=*}', which is not accepted. Nothing in '${db}' was changed." ;;
            esac
        done < <(mysql --defaults-file="${scratch_defaults}" --print-defaults 2>/dev/null | tr ' ' '\n')
    fi
    local ident_q="SELECT CONCAT_WS('|', @@hostname, @@port, @@socket, @@datadir)" id_target id_scratch wsrep_t wsrep_s
    local wsrep_q="SHOW GLOBAL STATUS LIKE 'wsrep_cluster_state_uuid'"
    wsrep_t="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "${wsrep_q}" 2>/dev/null | awk '{print $2}' || true)"
    wsrep_s="$(mysql "${scratch_opt}=${scratch_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "${wsrep_q}" 2>/dev/null | awk '{print $2}' || true)"
    id_target="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "${ident_q}" 2>/dev/null || true)|${wsrep_t}"
    id_scratch="$(mysql "${scratch_opt}=${scratch_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "${ident_q}" 2>/dev/null || true)"
    [[ -n "${id_scratch}" ]] || die "Cannot connect to the scratch instance. Nothing in '${db}' was changed."
    id_scratch="${id_scratch}|${wsrep_s}"
    [[ "${id_scratch}" != "${id_target}" ]] || die "The scratch instance is the same server as the restore target; the test import must run on a separate instance. Nothing in '${db}' was changed."
    # Not the same server under another name (a replica, a second endpoint of one Galera cluster, ...): a scratch server has NO user schemas at all, so the
    # target's schema (and every other one) must be absent from it.
    local user_schemas
    user_schemas="$(mysql "${scratch_opt}=${scratch_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME NOT IN ('information_schema','mysql','performance_schema','sys') AND SCHEMA_NAME NOT LIKE 'rcheck\\_%'" 2>/dev/null)" \
        || die "Cannot list the schemas on the scratch instance. Nothing in '${db}' was changed."
    [[ -z "${user_schemas}" ]] || die "The scratch instance holds schemas of its own ($(echo "${user_schemas}" | head -3 | tr '\n' ' ')...): a test import server must hold no data (it may be the target's server or a replica of it; a schema that is not named rcheck_* was not left by this tool). Nothing in '${db}' was changed."
    _PREFLIGHT_SCRATCH_DEFAULTS="${scratch_defaults}"
    _PREFLIGHT_SCRATCH_OPT="${scratch_opt}"
    register_exit_hook _preflight_drop_scratch
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap 'exit 129' HUP   # IT-RT8: a dropped SSH session ends the restore through the exit hooks too
    # IT-RT9: the throwaway schema has the TARGET's name and default character set / collation. It used to be called rcheck_<pid>_<n> with the temporary server's
    # defaults, so a trigger or routine could branch on what it saw (an error text that names the schema, @@collation_database, the schema's collation) and
    # behave only in the real import, after the drops. The scratch server was just proven to hold no schema of its own, so the name is free; it is dropped
    # again on exit (only after this CREATE succeeded, so a schema that already existed is never dropped).
    local scratch_name="rcheck_$$_${RANDOM}" tcs tcol cs_clause=""
    # IT-RT10: the target's NAME only on the private temporary server (it is fresh and thrown away, so a leftover cannot exist); an operator's scratch server keeps
    # an rcheck_ name, which the "holds schemas of its own" check above tolerates, so a run that was killed hard (no exit hook) does not block every later restore
    if [[ "${db}" =~ ^[A-Za-z0-9_]{1,64}$ ]]; then
        [[ -z "${_PREFLIGHT_TEMP_PID}" ]] || scratch_name="${db}"
        tcs="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "SELECT CONCAT(DEFAULT_CHARACTER_SET_NAME, ' ', DEFAULT_COLLATION_NAME) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '${db}'" 2>/dev/null | head -n1 || true)"
        if [[ "${tcs}" =~ ^([a-z0-9_]+)\ ([A-Za-z0-9_]+)$ ]]; then
            tcol="${BASH_REMATCH[2]}"; cs_clause=" CHARACTER SET ${BASH_REMATCH[1]} COLLATE ${tcol}"
        fi
    fi
    # IT-RT15: an operator's scratch server never lost the rcheck_<pid>_<n> schemas of runs killed hard (SIGKILL / OOM / power): each holds a full copy of a dump. Dropped here when
    # the schema is exactly that name, none of its tables is younger than a day and its pid is not alive on THIS host (a live run of another host keeps its fresh tables). IT-RT16/17: a schema with NO base table yet (empty, or views only) is never swept (a concurrent run on another host has just created it, before its first CREATE TABLE).
    if [[ -z "${_PREFLIGHT_TEMP_PID}" ]]; then
        local stale_days="${RIVETIT_RCHECK_STALE_DAYS:-1}"
        [[ "${stale_days}" =~ ^[0-9]{1,3}$ ]] || stale_days=1
        # IT-RT17: the knob exists for a test (a table cannot be back-dated); a production run never sweeps schemas younger than a day (0 would drop another host's live one)
        if (( 10#${stale_days} < 1 )) && [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" != "1" ]]; then stale_days=1; fi
        local stale_q="SELECT s.SCHEMA_NAME FROM information_schema.SCHEMATA s WHERE s.SCHEMA_NAME REGEXP '^rcheck_[0-9]+_[0-9]+\$' AND EXISTS (SELECT 1 FROM information_schema.TABLES t0 WHERE t0.TABLE_SCHEMA = s.SCHEMA_NAME AND t0.TABLE_TYPE = 'BASE TABLE') AND NOT EXISTS (SELECT 1 FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA = s.SCHEMA_NAME AND t.CREATE_TIME > NOW() - INTERVAL ${stale_days} DAY)" stale_s stale_pid
        while IFS= read -r stale_s; do
            [[ "${stale_s}" =~ ^rcheck_([0-9]+)_[0-9]+$ ]] || continue
            stale_pid="${BASH_REMATCH[1]}"
            # IT-RT17: "not alive" means kill -0 fails AND /proc/<pid> is gone (a live process of another user answers kill -0 with EPERM, which is also a failure)
            if ! kill -0 "${stale_pid}" 2>/dev/null && [[ ! -d "/proc/${stale_pid}" ]]; then
                mysql "${scratch_opt}=${scratch_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -e "DROP DATABASE IF EXISTS \`${stale_s}\`" >/dev/null 2>&1 || true
            fi
        done < <(mysql "${scratch_opt}=${scratch_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -N -B -e "${stale_q}" 2>/dev/null || true)
    fi
    if ! mysql "${scratch_opt}=${scratch_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -e "CREATE DATABASE \`${scratch_name}\`${cs_clause}" >/dev/null 2>&1; then
        # the scratch server may not know the target's collation (another version): the same name with its own defaults, then
        mysql "${scratch_opt}=${scratch_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" -e "CREATE DATABASE \`${scratch_name}\`" >/dev/null 2>&1 \
            || die "Cannot create a throwaway schema on the scratch instance. Nothing in '${db}' was changed."
    fi
    _PREFLIGHT_SCRATCH_DB="${scratch_name}"
    rc=0
    # In the background and waited for, so a TERM/INT is handled at once (a foreground child would delay the trap until it finished).
    # The client's own complaint is kept (root-only temp file) and shown on failure; it used to be thrown away.
    local imp_err imp_why=""
    imp_err="$(mktemp)"; register_tmpfile "${imp_err}"
    # IT-RT5: a time limit on top of the per-statement limit (max_statement_time in the pinned session): a dump that loops or waits cannot hang the restore.
    # IT-RT7: on the private temporary server the test import runs as an account with the restore account's privileges on the throwaway schema (not as the
    # server's root), so a privilege / DEFINER error the real import would hit shows here, before anything is dropped.
    local imp_defaults="${scratch_defaults}" imp_opt="${scratch_opt}" acct_defaults=""
    if [[ ${confined} -eq 1 && -n "${_PREFLIGHT_TEMP_PID}" ]]; then
        if acct_defaults="$(_preflight_make_confined_account "$(head -n1 "${privs_file}" 2>/dev/null || true)" "${definers_file}")" && [[ -n "${acct_defaults}" ]]; then
            imp_defaults="${acct_defaults}"; imp_opt="--defaults-file"
            info "The test import runs as an account with the restore account's privileges on the throwaway schema."
        else
            warn "Could not build a confined account on the temporary server; the test import runs as its root and cannot show privilege / DEFINER errors (the checker above covers them)."
        fi
    else
        warn "The test import does not run as the restore account (it runs as the scratch server's own account): privilege and DEFINER errors are judged by the checker above only."
    fi
    timeout --kill-after=30 "${RIVETIT_RESTORE_TEST_IMPORT_TIMEOUT:-7200}" mysql "${imp_opt}=${imp_defaults}" "${MYSQL_SANDBOX_ARGS[@]}" --max-allowed-packet="${_PREFLIGHT_PKT:-1073741824}" "${_PREFLIGHT_SCRATCH_DB}" < "${dump}" >/dev/null 2>"${imp_err}" &
    _PREFLIGHT_CHILD=$!
    wait "${_PREFLIGHT_CHILD}" || rc=$?
    _PREFLIGHT_CHILD=""
    if [[ ${rc} -ne 0 ]]; then
        imp_why="$(tail -n 3 -- "${imp_err}" 2>/dev/null | tr -cd '[:print:]\n' | tr '\n' ' ')"
        [[ ${rc} -ne 124 && ${rc} -ne 137 ]] || imp_why="the import did not finish within the time limit (RIVETIT_RESTORE_TEST_IMPORT_TIMEOUT, default 7200 s); ${imp_why}"
        [[ -z "${_PREFLIGHT_CTL_DIR}" ]] || imp_why="${imp_why} $(_preflight_tail "${_PREFLIGHT_CTL_DIR}/err.log" | tr '\n' ' ')"
    fi
    _preflight_drop_scratch
    [[ ${rc} -eq 0 ]] || die "Test import of ${dump} on the scratch instance failed (mysql exit ${rc}: ${imp_why:-no message}); nothing in '${db}' was changed."
    info "Test import on the isolated scratch instance passed."
}

# announce(): for invasive/hard-to-reverse steps (service restarts, ufw
# enable, cert issuance, destructive file writes). Prints what is ABOUT to
# happen, distinctly from routine info(), before the caller does it.
announce() {
    printf '%s %s%s[ACTION]%s %s\n' "$(_ts)" "${C_BOLD}" "${C_YELLOW}" "${C_RESET}" "$*"
}

# ---------------------------------------------------------------------------
# Environment / privilege checks
# ---------------------------------------------------------------------------

# require_root(): dies with a clear, actionable message if not running as
# EUID 0. Every script in deploy/ that touches system packages, /etc, or
# service state should call this before doing anything else.
require_root() {
    if ! _rivetit_is_root; then
        die "This script must be run as root. Re-run with: sudo /usr/local/lib/rivetit/deploy/$(basename -- "$0") $*"
    fi
    require_trusted_tooling "${BASH_SOURCE[1]:-}" "$@"
}

# ---------------------------------------------------------------------------
# Root must not run code the web user can rewrite (IT-DS-28)
# ---------------------------------------------------------------------------
# rivetit_path_trusted PATH: succeeds only when PATH, what it resolves to, and every parent directory are owned by root and not
# writable by group or others. Prints why on failure. (Test hook: RIVETIT_TRUST_TEST_NONROOT=1 lets a non-root test name
# another trusted owner via RIVETIT_TRUST_UID and a stop directory via RIVETIT_TRUST_STOP.)
rivetit_path_trusted() {
    local p="$1" want=0 stop="/" q d u m
    if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then want="${RIVETIT_TRUST_UID:-0}"; stop="${RIVETIT_TRUST_STOP:-/}"; fi
    [[ "${p}" == /* ]] || { echo "not an absolute path: ${p}"; return 1; }
    for q in "${p}" "$(readlink -f -- "${p}" 2>/dev/null || echo "${p}")"; do
        [[ -e "${q}" ]] || { echo "missing: ${q}"; return 1; }
        d="${q}"
        while :; do
            read -r u m < <(stat -c '%u %a' -- "${d}")
            [[ "${u}" == "${want}" ]] || { echo "${d} is not owned by root"; return 1; }
            if (( (8#${m} & 8#022) != 0 )); then echo "${d} is writable by group or others (mode ${m})"; return 1; fi
            [[ "${d}" == "/" || "${d}" == "${stop}" ]] && break
            d="$(dirname -- "${d}")"
        done
    done
    return 0
}

# ---------------------------------------------------------------------------
# Bootstrap from a reviewed clone (review IR14)
# ---------------------------------------------------------------------------
# The documented bare-metal and disaster-recovery flows run install.sh / full-restore-deploy.sh / harden.sh from a git clone the OPERATOR owns
# (there is no web tree yet, or it is gone). The normal gate (require_trusted_tooling) wants root-owned tooling, which does not exist on a fresh
# box. So these three bootstrap scripts call rivetit_bootstrap_root instead of require_root:
#   1. it refuses a clone the web user or another account could have changed (not owned by root or by the invoking sudo user, group/other
#      writable anywhere in deploy/ or above it, owned by the web user, symlinks/special files in deploy/);
#   2. it prints exactly what is being trusted (path, owner, a fingerprint of deploy/) before using it;
#   3. it copies deploy/ into the root-owned tooling directory FIRST (install-trusted-tooling.sh) and re-runs the script from that copy, so
#      everything after this first step executes from /usr/local/lib/rivetit/deploy, not from the clone.
# The clone itself is still used as DATA (install.sh copies it into the new web root instead of cloning from GitHub): RIVETIT_BOOTSTRAP_CLONE.

# rivetit_bootstrap_clone_reason DEPLOY_DIR [WEB_UID...]: succeeds (prints nothing) when DEPLOY_DIR and everything above it is acceptable as a
# bootstrap source; otherwise prints why and returns 1. Accepted owners: root, and the account that ran sudo (SUDO_UID). Test hooks (only with
# RIVETIT_TRUST_TEST_NONROOT=1 and a non-root user): RIVETIT_BOOTSTRAP_ROOT_UID replaces uid 0, RIVETIT_TRUST_STOP ends the walk upwards.
rivetit_bootstrap_clone_reason() {
    local src="$1"; shift
    local rootuid=0 stop="/" sudo_uid="${SUDO_UID:-}" u m path w d
    if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then rootuid="${RIVETIT_BOOTSTRAP_ROOT_UID:-0}"; stop="${RIVETIT_TRUST_STOP:-/}"; fi
    [[ "${sudo_uid}" =~ ^[0-9]+$ ]] || sudo_uid=""
    [[ "${sudo_uid}" == "0" ]] && sudo_uid=""
    [[ -d "${src}" && ! -L "${src}" ]] || { echo "${src} is not a directory"; return 1; }
    src="$(cd "${src}" && pwd -P)"
    local -a extra=("${src}")
    [[ -d "$(dirname "${src}")/vendor/rivet/rivet-core/scripts" ]] && extra+=("$(dirname "${src}")/vendor/rivet/rivet-core/scripts")
    local root_dir
    for root_dir in "${extra[@]}"; do
        local odd; odd="$(find -P "${root_dir}" -xdev \( -type l -o -type p -o -type s -o -type b -o -type c \) -print -quit 2>/dev/null)"
        [[ -z "${odd}" ]] || { echo "${odd} is a symlink or special file"; return 1; }
        while IFS= read -r -d '' rec; do
            u="${rec%% *}"; rec="${rec#* }"; m="${rec%% *}"; path="${rec#* }"
            for w in "$@"; do [[ -n "${w}" && "${u}" == "${w}" ]] && { echo "${path} is owned by the web user (uid ${u})"; return 1; }; done
            if [[ "${u}" != "${rootuid}" && ( -z "${sudo_uid}" || "${u}" != "${sudo_uid}" ) ]]; then echo "${path} is owned by uid ${u}, which is neither root nor the account that ran sudo"; return 1; fi
            if (( (8#${m} & 8#022) != 0 )); then echo "${path} is writable by group or others (mode ${m})"; return 1; fi
        done < <(find -P "${root_dir}" -xdev -printf '%U %m %p\0' 2>/dev/null)
    done
    d="$(dirname "${src}")"
    while :; do
        read -r u m < <(stat -c '%u %a' -- "${d}")
        for w in "$@"; do [[ -n "${w}" && "${u}" == "${w}" ]] && { echo "${d} is owned by the web user (uid ${u})"; return 1; }; done
        if [[ "${u}" != "${rootuid}" && ( -z "${sudo_uid}" || "${u}" != "${sudo_uid}" ) ]]; then echo "${d} is owned by uid ${u}, which is neither root nor the account that ran sudo"; return 1; fi
        # a sticky, root-owned directory (/tmp) is fine: others cannot rename or delete what is inside
        if (( (8#${m} & 8#022) != 0 )) && ! { (( (8#${m} & 8#1000) != 0 )) && [[ "${u}" == "${rootuid}" ]]; }; then echo "${d} is writable by group or others (mode ${m})"; return 1; fi
        [[ "${d}" == "/" || "${d}" == "${stop}" ]] && break
        d="$(dirname -- "${d}")"
    done
    return 0
}

# rivetit_bootstrap_root CALLER WEB_USER DRY_RUN ARGS...: replaces require_root in the bootstrap scripts. CALLER is the script (BASH_SOURCE[0]),
# WEB_USER the account the script configures (may be empty; it is also recorded when the account already exists), DRY_RUN 1 = validate and
# print only (no copy, no re-exec). Returns normally when the script is running from a root-protected tree; otherwise it either re-executes
# the script from the root-owned copy (never returns) or dies.
rivetit_bootstrap_root() {
    local caller="$1" web_user="$2" dry="$3"; shift 3
    if [[ "${EUID}" -ne 0 ]] && ! _rivetit_is_root; then die "This script must be run as root. Re-run with: sudo ${caller} $*"; fi
    local lib src dest why webuids=() bn fp w caller_dir
    caller_dir="$(cd "$(dirname "${caller}")" && pwd)"; bn="$(basename "${caller}")"; caller="${caller_dir}/${bn}"
    lib="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; src="$(dirname "${lib}")"
    dest="/usr/local/lib/rivetit"
    [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_TRUSTED_DIR:-}" ]] && dest="${RIVETIT_TRUSTED_DIR}"
    # already the root-owned copy (or any root-protected tree): the normal gate. A re-exec'd copy must pass it too; the flag only prevents a loop.
    if rivetit_path_trusted "${lib}/common.sh" >/dev/null 2>&1 && rivetit_path_trusted "${caller}" >/dev/null 2>&1; then
        [[ -n "${RIVETIT_BOOTSTRAP_CLONE:-}" ]] && { rivetit_bootstrap_clone_reason "${RIVETIT_BOOTSTRAP_CLONE}/deploy" >/dev/null 2>&1 || { warn "Ignoring RIVETIT_BOOTSTRAP_CLONE: the clone is no longer acceptable."; unset RIVETIT_BOOTSTRAP_CLONE; }; }
        [[ "${RIVETIT_BOOTSTRAPPED:-}" == "1" ]] || unset RIVETIT_BOOTSTRAP_CLONE
        require_trusted_tooling "${caller}" "$@"; return
    fi
    [[ "${RIVETIT_BOOTSTRAPPED:-}" != "1" ]] || die "The re-executed copy ${caller} is not root-protected; refusing to loop. Check ${dest}."
    [[ "${caller_dir}" == "${src}" ]] || die "${caller} is not in ${src}; cannot bootstrap."
    # the web user(s): the account this script configures and, by default, www-data
    for w in "${web_user}" www-data; do [[ -n "${w}" ]] && id -u -- "${w}" >/dev/null 2>&1 && webuids+=("$(id -u -- "${w}")"); done
    if ! why="$(rivetit_bootstrap_clone_reason "${src}" "${webuids[@]:-}")"; then
        local msg="Refusing to run as root from ${src}: ${why}. The deploy scripts run as root, so they may only come from a clone owned by root, or by the account that ran sudo, that nobody else (and not the web user) can write. Fix: clone the repository as your own user into a private directory (git clone ... ~/RivetIT) and run it with sudo from there; if the tree is an installed web root, use the root-owned copy instead: sudo ${dest}/deploy/${bn} (install it from a fresh download by root (docs/DEPLOYMENT.md, Running the server tools as root): deploy/install-trusted-tooling.sh --web-user=www-data)."
        rivetit_report_refusal "${caller}" "${msg}" "$@"
        die "${msg}"
    fi
    fp="$( (cd "${src}" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum) 2>/dev/null | cut -c1-16 )"
    announce "This script is running from ${src}, which is not root-owned tooling. It trusts that clone: owner uid $(stat -c %u -- "${src}") (root, or the account that ran sudo: ${SUDO_USER:-unknown}), not writable by group/others, not owned by the web user, no symlinks. deploy/ fingerprint (sha256 of all file hashes, first 16 hex): ${fp:-unknown}. Review the clone before relying on it."
    if [[ "${dry}" == "1" ]]; then
        warn "Dry run: nothing is copied; continuing from ${src} only to preview."
        return 0
    fi
    announce "Copying ${src} to ${dest}/deploy (root-owned) and re-running ${bn} from there; everything after this step runs from the copy."
    local -a inst=(--src="${src}" --dest="${dest}" --app-dir="$(dirname "${src}")")
    [[ -n "${web_user}" ]] && id -u -- "${web_user}" >/dev/null 2>&1 && inst+=(--web-user="${web_user}")
    bash "${src}/install-trusted-tooling.sh" "${inst[@]}" || die "install-trusted-tooling.sh failed; not continuing."
    [[ -f "${dest}/deploy/${bn}" ]] || die "${dest}/deploy/${bn} does not exist after the copy; not continuing."
    local -a reexec_env=(RIVETIT_BOOTSTRAPPED=1 RIVETIT_BOOTSTRAP_CLONE="$(dirname "${src}")")
    # test hook: the copy is owned by the test user, not by root
    [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_BOOTSTRAP_REEXEC_TRUST_UID:-}" ]] && reexec_env+=(RIVETIT_TRUST_UID="${RIVETIT_BOOTSTRAP_REEXEC_TRUST_UID}")
    exec env "${reexec_env[@]}" bash "${dest}/deploy/${bn}" "$@"
}

# rivetit_extract_deploy_from_commit REPO SHA OUTDIR (review IR16): extract deploy/ of ONE commit into OUTDIR (created, owner = the caller).
# SHA must be the full 40-hex id the operator typed. The checkout's .git is web-writable, so nothing in it is trusted as-is: git never re-hashes
# a loose object it reads, so a planted file named after the sha would be accepted by a plain read. Instead the commit is FETCHED into a
# private root-owned scratch repository with fsck enabled (every object is re-hashed on arrival; an object whose content does not hash to its
# name is rejected), `git fsck --strict` then checks the closure of the commit, and the id git reports must equal the typed id. No alternates
# are ever used (a source repo that has objects/info/alternates is refused), and the checkout's own config/hooks/working tree are never read
# by the scratch repo. System/global git config are off. Only then is `git archive` run, from the scratch repo. The archive is listed before
# it is unpacked (no absolute or `..` names, no links or special files) and unpacked without owners/modes taken from it. The commit (id, author,
# date, subject) is printed so the operator sees what is being trusted.
rivetit_extract_deploy_from_commit() {
    local repo="$1" sha="$2" out="$3" tmp objdir resolved names
    [[ "${sha}" =~ ^[0-9a-f]{40}$ ]] || { error "The commit must be the full 40-character lowercase hex id (got '${sha}')."; return 1; }
    objdir="${repo}/.git/objects"
    [[ -d "${objdir}" && ! -L "${repo}/.git" && ! -L "${objdir}" ]] || { error "${repo}/.git/objects is not a plain directory."; return 1; }
    if [[ -e "${objdir}/info/alternates" || -L "${objdir}/info/alternates" ]]; then error "${objdir}/info/alternates exists; refusing a repository that borrows objects from elsewhere."; return 1; fi
    tmp="$(mktemp -d)" || return 1; chmod 700 "${tmp}"
    # On a standard install .git belongs to the web user, and git will not read another account's repository as root ("dubious ownership";
    # safe.directory does not help here). The sending side then runs as that account; what arrives is verified against the commit id.
    local owner; local -a upload=()
    owner="$(stat -c %U -- "${repo}/.git")"
    if [[ "${EUID}" -eq 0 && "${owner}" != "root" ]]; then
        [[ "${owner}" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || { error "${repo}/.git belongs to an account with an unusable name ('${owner}')."; rm -rf "${tmp}"; return 1; }
        upload=("--upload-pack=runuser -u ${owner} -- git-upload-pack")
    fi
    local -a G=(env -i "PATH=${PATH}" HOME=/nonexistent GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0 LC_ALL=C "GIT_DIR=${tmp}/g" git)
    if ! "${G[@]}" init -q --bare --template= "${tmp}/g" >/dev/null 2>&1; then rm -rf "${tmp}"; error "Could not create a scratch git repository."; return 1; fi
    if ! rivetit_unlocked "${G[@]}" -c transfer.fsckObjects=true -c fetch.fsckObjects=true -c protocol.file.allow=always -c protocol.version=2 \
            fetch -q --no-tags --no-recurse-submodules "${upload[@]}" "file://${repo}" "${sha}" >"${tmp}/fetch.log" 2>&1; then
        rm -rf "${tmp}"; error "Commit ${sha} could not be fetched with verification from ${repo} (missing, or an object does not match its name)."; return 1
    fi
    if ! "${G[@]}" fsck --strict --connectivity-only "${sha}" >"${tmp}/fsck.log" 2>&1; then
        rm -rf "${tmp}"; error "git fsck rejected commit ${sha}."; return 1
    fi
    resolved="$("${G[@]}" rev-parse --verify --quiet "${sha}^{commit}" 2>/dev/null || true)"
    if [[ "${resolved}" != "${sha}" ]]; then rm -rf "${tmp}"; error "Commit ${sha} did not verify (git resolved '${resolved}')."; return 1; fi
    "${G[@]}" log -1 --format='Trusting commit %H%n  author: %an  date: %ad%n  subject: %s' "${sha}" 2>/dev/null || true
    # composer.lock of the named commit (not the web folder's): it says which RivetCore commit belongs to this release
    install -d -m 0700 "${out}"
    "${G[@]}" show "${sha}:composer.lock" > "${out}/composer.lock" 2>/dev/null || rm -f "${out}/composer.lock"
    local -a extra=(); local x; for x in "${RIVETIT_TOOL_SOURCES[@]}"; do ! "${G[@]}" cat-file -e "${sha}:${x}" 2>/dev/null || extra+=("${x}"); done
    if ! "${G[@]}" archive --format=tar -o "${tmp}/deploy.tar" "${sha}" deploy ${extra[@]+"${extra[@]}"} 2>/dev/null; then rm -rf "${tmp}"; error "Commit ${sha} has no deploy/ directory."; return 1; fi
    names="$(tar -tf "${tmp}/deploy.tar" 2>/dev/null)" || { rm -rf "${tmp}"; error "The archive could not be listed."; return 1; }
    local longnames; longnames="$(tar -tvf "${tmp}/deploy.tar" 2>/dev/null)" || true   # captured, not piped into grep -q: SIGPIPE would trip pipefail
    if grep -Eq '(^/|(^|/)\.\.(/|$))' <<< "${names}" || grep -Eq '^[lhcbps]' <<< "${longnames}"; then
        rm -rf "${tmp}"; error "The archive of ${sha} contains an absolute or '..' path, a link or a special file; refusing it."; return 1
    fi
    install -d -m 0700 "${out}"
    if ! tar -xf "${tmp}/deploy.tar" --no-same-owner --no-same-permissions --no-overwrite-dir -C "${out}"; then rm -rf "${tmp}"; error "Could not unpack the archive."; return 1; fi
    rm -rf "${tmp}"
    [[ -f "${out}/deploy/install-trusted-tooling.sh" && -f "${out}/deploy/lib/common.sh" ]] || { error "Commit ${sha} has no deploy/install-trusted-tooling.sh and deploy/lib/common.sh."; return 1; }
    return 0
}

# rivetit_tools_lock: held (shared) by everything that uses the root-owned tools, so that auto-refresh-tooling.sh, which takes it exclusively,
# never swaps them in the middle of a backup or restore. Nothing to lock on a server without the installed tools.
rivetit_tools_lock() {
    local d="/usr/local/lib/rivetit"
    [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_TRUSTED_DIR:-}" ]] && d="${RIVETIT_TRUSTED_DIR}"
    # root-only (0600): anyone who could open it could hold it and stop every backup. Every real caller is root.
    [[ -f "${d}/tools.lock" && ! -L "${d}/tools.lock" && -r "${d}/tools.lock" ]] || return 0
    exec {RIVETIT_TOOLS_LOCK_FD}<"${d}/tools.lock" || return 0
    flock -s -w 900 "${RIVETIT_TOOLS_LOCK_FD}" || die "The root-owned tools are being refreshed; try again in a minute."
    # update_cli.php and composer run through sudo: they must not inherit the lock either
    sudo() { rivetit_unlocked command sudo "$@"; }
}

# rivetit_report_refusal CALLER MESSAGE [ARGS...]: a refusal must never be silent (a backup that quietly stops already happened once).
# It goes to syslog/journal (auth.err), to the log the script normally writes, and, for backup.sh, into the app as a FAILED backup
# run (so Admin > Backup shows it, the failure alert fires and the "backup is stale" age keeps growing). The app step runs as the
# web user, never as root, because the tree it comes from is exactly what was found untrusted.
rivetit_report_refusal() {
    local caller="$1" msg="$2"; shift 2
    local name logf app="" a
    name="$(basename "${caller:-unknown}" .sh)"
    command -v logger >/dev/null 2>&1 && logger -t rivetit-deploy -p auth.err -- "${name}: ${msg}" 2>/dev/null || true
    case "${name}" in
        backup) logf="/var/log/itflow-backup.log" ;;
        restore_drill) logf="/var/log/itflow-restore-drill.log" ;;
        restore_admin_zip) logf="/var/log/itflow-restore-admin-zip.log" ;;
        *) logf="/var/log/itflow-${name}.log" ;;
    esac
    logf="${RIVETIT_REFUSAL_LOG:-${logf}}"
    { printf '%s [REFUSED] %s: %s\n' "$(_ts)" "${name}" "${msg}" >> "${logf}"; chmod 640 "${logf}"; } 2>/dev/null || true
    for a in "$@"; do [[ "${a}" == --app-dir=* ]] && app="${a#--app-dir=}"; done
    if [[ "${name}" == "backup" && -n "${app}" && -f "${app}/config.php" ]] && _rivetit_is_root; then
        local lib; lib="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
        as_app_user "${app}" php "${lib}/backup_status.php" --app-dir="${app}" --ok=0 --started="$(date +%s)" \
            --error="Backup refused: deploy tooling is writable by the web user (run deploy/install-trusted-tooling.sh)" >/dev/null 2>&1 || true
    fi
}

# require_trusted_tooling CALLER [script args...]: refuse (exit 1, reported) to run privileged tooling (backup, restore, drill) from a
# tree the web user can write: that user could replace common.sh/backup_extras.sh/the script itself and get root at the next timer run.
# Install the root-owned copy with deploy/install-trusted-tooling.sh and run (and point the systemd units at) that copy.
# RIVETIT_ALLOW_UNTRUSTED_TOOLING=1 overrides, for an operator who reviewed the tree; the shipped units never set it.
# RIVETIT_TOOLING_BOOTSTRAP=1 (update.sh only) warns, and reports, instead of refusing: update.sh is the tool that installs the copy.
require_trusted_tooling() {
    local caller="${1:-}" lib why f
    shift || true
    lib="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    for f in "${lib}/common.sh" "${caller}"; do
        [[ -n "${f}" ]] || continue
        [[ "${f}" == /* ]] || f="$(cd "$(dirname "${f}")" && pwd)/$(basename "${f}")"
        if ! why="$(rivetit_path_trusted "${f}")"; then
            if [[ "${RIVETIT_ALLOW_UNTRUSTED_TOOLING:-}" == "1" ]]; then
                warn "Running although the tooling is not root-protected (${why}); RIVETIT_ALLOW_UNTRUSTED_TOOLING=1 was set."
                return 0
            fi
            local msg="Refusing to run as root from a tree the web user can modify (${why}). From a fresh download by root (docs/DEPLOYMENT.md, Running the server tools as root), run deploy/install-trusted-tooling.sh --repoint-units, then systemctl daemon-reload, then use /usr/local/lib/rivetit/deploy/$(basename "${caller:-backup.sh}")."
            if [[ "${RIVETIT_TOOLING_BOOTSTRAP:-}" == "1" ]]; then
                warn "${msg} (continuing: this script installs the root-owned copy.)"
                rivetit_report_refusal "${caller}" "WARNING ${msg}" "$@"
                return 0
            fi
            rivetit_report_refusal "${caller}" "${msg}" "$@"
            die "${msg}"
        fi
    done
    return 0
}

# _rivetit_is_root: true when this shell is root. (Test hook, only with RIVETIT_TRUST_TEST_NONROOT=1 and a non-root user:
# RIVETIT_TEST_AS_ROOT=1 makes the root-only branches run, with runuser stubbed by the test.)
_rivetit_is_root() {
    [[ "${EUID}" -eq 0 ]] && return 0
    [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${RIVETIT_TEST_AS_ROOT:-}" == "1" ]]
}

# _rsc_token_matches TOKEN: (helper of rivetit_user_sudo_capable; reads the caller's locals u, uid, groups and matched_aliases by dynamic scope)
_rsc_token_matches() {
    local t="$1" g a
    [[ "${t}" == "${u}" || "${t}" == "ALL" || "${t}" == "#${uid}" ]] && return 0
    if [[ "${t}" == %* ]]; then for g in ${groups}; do [[ "${t}" == "%${g}" || "${t}" == "%:${g}" ]] && return 0; done; fi
    for a in ${matched_aliases}; do [[ "${t}" == "${a}" ]] && return 0; done
    return 1
}

# _rsc_item_dangerous ITEM: one entry of a sudoers command list (runas and NOPASSWD:-style tags already removed): true when it hands out a root
# shell or an unbounded command: ALL; a shell, interpreter, `env`, su/sudo, editor, pager or file-copy/permission tool that can be turned into one;
# a whole directory (trailing /); or a wildcard in the command path. Anything that cannot be classified by looking at the path counts as dangerous.
_rsc_item_dangerous() {
    local item="$1" cmd base
    item="${item#"${item%%[![:space:]]*}"}"; item="${item%"${item##*[![:space:]]}"}"
    [[ -n "${item}" ]] || return 1
    [[ "${item}" == "ALL" ]] && return 0
    [[ "${item}" == '!'* ]] && return 1
    cmd="${item%%[[:space:]]*}"
    [[ "${cmd}" == *[\*\?\[]* ]] && return 0
    [[ "${cmd}" == */ ]] && return 0
    [[ "${cmd}" == ALL ]] && return 0
    base="${cmd##*/}"
    case "${base}" in
        sh|bash|dash|zsh|ksh|csh|tcsh|fish|ash|busybox|rbash|env|su|sudo|sudoedit|pkexec|doas|runuser|setpriv|nsenter|chroot|unshare|script|screen|tmux|\
        python|python2|python3|python3.*|perl|ruby|php|php[0-9]*|node|nodejs|lua|tclsh|awk|gawk|mawk|nawk|expect|\
        vi|vim|view|nano|ed|ex|emacs|less|more|man|pg|find|xargs|tee|cp|mv|ln|install|rsync|dd|chmod|chown|chgrp|mount|umount|\
        tar|zip|unzip|git|ssh|scp|ftp|nc|ncat|socat|curl|wget|systemctl|service|journalctl|mysql|mariadb|psql|visudo|useradd|usermod|passwd|chpasswd|adduser|crontab|at|batch|apt|apt-get|dpkg|snap|pip|pip3|gdb|strace|ltrace|nmap|tcpdump|env|time|timeout|nice|nohup|watch|stdbuf|taskset|ionice|flock|setsid)
            return 0 ;;
    esac
    return 1
}

# rivetit_user_sudo_capable USER: succeeds (prints why) when USER can become root, judged conservatively (in doubt: sudo-capable). True for: a member
# of sudo/admin/wheel; a name matched in sudoers (the user, a user list `a, b`, %group, #uid, ALL, or a User_Alias that contains one of those, including
# nested aliases) with a command list that contains ALL (negations like `!/bin/su` do not take it back), a shell/interpreter/editor/env, a whole
# directory, a wildcard command or a Cmnd_Alias that expands to any of those. A narrow NOPASSWD rule for one named, non-shell program
# (/usr/local/sbin/rivetit-cron-schedule, the web-update.sh rule) is not "sudo-capable". Backslash line continuations are joined.
# (Test hooks: RIVETIT_SUDOERS_FILE / RIVETIT_SUDOERS_DIR name the sudoers locations; RIVETIT_USER_GROUPS replaces `id -nG`.)
rivetit_user_sudo_capable() {
    local u="$1" groups g f line uid matched_aliases="" a body name changed pass
    uid="$(id -u -- "${u}" 2>/dev/null || echo -1)"
    groups="${RIVETIT_USER_GROUPS:-$(id -nG -- "${u}" 2>/dev/null || true)}"
    for g in ${groups}; do
        case "${g}" in sudo|admin|wheel) echo "${u} is a member of the '${g}' group"; return 0 ;; esac
    done
    local -a files=("${RIVETIT_SUDOERS_FILE:-/etc/sudoers}")
    local d="${RIVETIT_SUDOERS_DIR:-/etc/sudoers.d}"
    if [[ -d "${d}" ]]; then for f in "${d}"/*; do [[ -f "${f}" ]] && files+=("${f}"); done; fi
    # logical lines of all files, comments dropped (a '#' followed by a digit is a uid, not a comment)
    local -a lines=() lfiles=()
    local cur
    for f in "${files[@]}"; do
        [[ -r "${f}" ]] || continue
        cur=""
        while IFS= read -r line || [[ -n "${line}" ]]; do
            line="$(printf '%s' "${line}" | sed -E 's/(^|[[:space:]])#([^0-9].*|$)//')"
            if [[ "${line}" == *\\ ]]; then cur+="${line%\\} "; continue; fi
            cur+="${line}"
            if [[ -n "${cur//[[:space:]]/}" ]]; then lines+=("${cur}"); lfiles+=("${f}"); fi
            cur=""
        done < "${f}"
    done
    local -A UA=() CA=()
    local i part
    for i in "${!lines[@]}"; do
        line="${lines[$i]}"
        if [[ "${line}" =~ ^[[:space:]]*(User_Alias|Cmnd_Alias|Cmd_Alias)[[:space:]]+(.*)$ ]]; then
            local kind="${BASH_REMATCH[1]}"
            while IFS= read -r part; do
                [[ "${part}" == *=* ]] || continue
                name="${part%%=*}"; name="${name//[[:space:]]/}"; body="${part#*=}"
                [[ -n "${name}" ]] || continue
                if [[ "${kind}" == User_Alias ]]; then UA["${name}"]+="${body},"; else CA["${name}"]+="${body},"; fi
            done < <(printf '%s\n' "${BASH_REMATCH[2]}" | tr ':' '\n')
        fi
    done
    # resolve the User_Aliases that name this user, to a fixed point (nested aliases)
    changed=1; pass=0
    while [[ "${changed}" -eq 1 && "${pass}" -lt 10 ]]; do
        changed=0; pass=$((pass+1))
        for name in "${!UA[@]}"; do
            [[ " ${matched_aliases} " == *" ${name} "* ]] && continue
            while IFS= read -r part; do
                part="${part//[[:space:]]/}"; [[ -n "${part}" && "${part}" != '!'* ]] || continue
                if _rsc_token_matches "${part}"; then matched_aliases+=" ${name}"; changed=1; break; fi
            done < <(printf '%s\n' "${UA[${name}]}" | tr ',' '\n')
        done
    done
    local lhs rhs userlist hostword item tok k
    for i in "${!lines[@]}"; do
        line="${lines[$i]}"; f="${lfiles[$i]}"
        [[ "${line}" =~ ^[[:space:]]*(Defaults|User_Alias|Cmnd_Alias|Cmd_Alias|Host_Alias|Runas_Alias|@include|@includedir) ]] && continue
        [[ "${line}" == *=* ]] || continue
        lhs="${line%%=*}"; rhs="${line#*=}"
        lhs="${lhs%"${lhs##*[![:space:]]}"}"
        [[ "${lhs}" == *[[:space:]]* ]] || continue         # "user host" needs at least two words
        hostword="${lhs##*[[:space:]]}"; userlist="${lhs%"${hostword}"}"
        local hit=0
        while IFS= read -r tok; do
            tok="${tok//[[:space:]]/}"; [[ -n "${tok}" && "${tok}" != '!'* ]] || continue
            if _rsc_token_matches "${tok}"; then hit=1; break; fi
        done < <(printf '%s\n' "${userlist}" | tr ',' '\n')
        [[ "${hit}" -eq 1 ]] || continue
        # every entry of the command list; a Cmnd_Alias name is replaced by its members (bounded work queue, so a loop cannot spin)
        rhs="${rhs//\\,/ }"
        local -a queue=(); local budget=400
        while IFS= read -r item; do queue+=("${item}"); done < <(printf '%s\n' "${rhs}" | tr ',' '\n')
        while [[ ${#queue[@]} -gt 0 && ${budget} -gt 0 ]]; do
            budget=$((budget-1)); item="${queue[0]}"; queue=("${queue[@]:1}")
            # strip "(runas)" and "TAG:" prefixes (NOPASSWD:, SETENV:, NOEXEC:, ...)
            while [[ "${item}" =~ ^[[:space:]]*(\([^\)]*\)|[A-Z_]+:)[[:space:]]*(.*)$ ]]; do item="${BASH_REMATCH[2]}"; done
            item="${item#"${item%%[![:space:]]*}"}"; item="${item%"${item##*[![:space:]]}"}"
            [[ "${item}" == '!'* ]] && continue
            if [[ "${item}" =~ ^[A-Za-z][A-Za-z0-9_]*$ && -n "${CA[${item}]:-}" ]]; then
                while IFS= read -r k; do queue+=("${k}"); done < <(printf '%s\n' "${CA[${item}]}" | tr ',' '\n')
                continue
            fi
            if _rsc_item_dangerous "${item}"; then echo "${u} may run '${item%%[[:space:]]*}' (a root shell or an unbounded command) through sudo (${f})"; return 0; fi
        done
        if [[ ${budget} -le 0 ]]; then echo "${u}: sudoers rule in ${f} is too deeply nested to judge (treated as sudo-capable)"; return 0; fi
    done
    return 1
}

# rivetit_web_user APP_DIR (IT-DS-twin-RR1): the account application code must run as when this shell is root, taken ONLY from a record root owns:
# <tooling root>/web-user (written by install-trusted-tooling.sh --web-user=NAME into the root-owned tooling directory), /usr/local/lib/rivetit/web-user
# (the same record, found from a script that runs elsewhere) or /etc/rivetit/web-user,
# each root-owned and not group/other-writable. NOT derived from config.php (the web user can rename it away or move a root-owned file onto it)
# and NOT from the owner of APP_DIR (that may be a sudo-capable operator account). The account must exist, must not be uid 0 and must not be
# sudo-capable. Prints the name; dies otherwise, so no caller ever runs application code as root or as a root-equivalent user.
# (Test hook with RIVETIT_TRUST_TEST_NONROOT=1: RIVETIT_WEB_USER_FILE names the record.)
rivetit_web_user() {
    local app="$1" f u="" lib root why
    lib="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; root="$(dirname "$(dirname "${lib}")")"
    # The record lives in the root-owned tooling directory. A script run from the (web-writable) application tree has a different <root>,
    # so the installed tooling directory is looked at too: that is how a refused/stale backup still finds the account to report as, and how
    # restore.sh run from an install clone finds the record install-trusted-tooling.sh wrote (review IR15/IR37).
    local trusted="/usr/local/lib/rivetit"
    [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_TRUSTED_DIR:-}" ]] && trusted="${RIVETIT_TRUSTED_DIR}"
    local -a cands=("${root}/web-user" "${trusted}/web-user" "/etc/rivetit/web-user")
    [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && -n "${RIVETIT_WEB_USER_FILE:-}" ]] && cands=("${RIVETIT_WEB_USER_FILE}")
    for f in "${cands[@]}"; do
        [[ -f "${f}" && ! -L "${f}" ]] || continue
        rivetit_path_trusted "${f}" >/dev/null || continue
        u="$(timeout 5 head -c 64 -- "${f}" 2>/dev/null | head -n 1 | tr -d '[:space:]')"
        [[ -n "${u}" ]] && break
    done
    [[ "${u}" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || die "No root-owned web-user record (looked at ${root}/web-user, ${trusted}/web-user and /etc/rivetit/web-user). From a fresh download by root (docs/DEPLOYMENT.md, Running the server tools as root), run deploy/install-trusted-tooling.sh --web-user=NAME (NAME = the account PHP-FPM runs as, e.g. www-data). Refusing to run application code as root."
    [[ "${u}" != "root" ]] || die "The web user resolved to root; refusing to run application code as root."
    id -u -- "${u}" >/dev/null 2>&1 || die "The web user '${u}' does not exist; refusing to run application code as root."
    [[ "$(id -u -- "${u}")" != "0" ]] || die "The web user '${u}' has uid 0; refusing to run application code as root."
    if why="$(rivetit_user_sudo_capable "${u}")"; then die "The web user '${u}' is sudo-capable (${why}); refusing to run application code as a root-equivalent account. Use a dedicated unprivileged web account."; fi
    printf '%s' "${u}"
}

# rivetit_record_web_user NAME DEST: write the web-user record (DEST/web-user, root:root 0644) that root-run tooling takes the application
# account from (rivetit_web_user). NAME must be an existing, non-root, non-sudo-capable account. Returns 1 (message on stderr) otherwise.
# Callers pass the account THEY configured (install.sh: the PHP-FPM pool user), never one inferred from who owns a file (review IR15).
rivetit_record_web_user() {
    local name="$1" dest="$2" why
    if ! [[ "${name}" =~ ^[a-z_][a-z0-9_-]{0,31}$ && "${name}" != "root" ]] || ! id -u -- "${name}" >/dev/null 2>&1 || [[ "$(id -u -- "${name}")" == "0" ]]; then
        echo "ERROR: '${name}' is not an existing non-root account." >&2; return 1
    fi
    if why="$(rivetit_user_sudo_capable "${name}")"; then
        echo "ERROR: refusing to record '${name}' as the web user: ${why}. Use a dedicated unprivileged account." >&2; return 1
    fi
    [[ -d "${dest}" ]] || install -d -m 0755 "${dest}"
    printf '%s\n' "${name}" > "${dest}/web-user.new" && chmod 0644 "${dest}/web-user.new"
    if [[ "${EUID}" -eq 0 ]]; then chown root:root "${dest}/web-user.new"; fi
    mv -f "${dest}/web-user.new" "${dest}/web-user"
    echo "Recorded web user '${name}' in ${dest}/web-user."
}

# as_app_user APP_DIR CMD...: run CMD as the web user when this shell is root, so application PHP (config.php, vendor/, includes/) never
# executes with root rights. The account comes from rivetit_web_user (a root-controlled source), never from the owner of config.php, and a
# root caller NEVER runs the command without dropping privileges: no web user means die. A non-root caller runs CMD as itself.
as_app_user() {
    local app="$1" owner; shift
    if _rivetit_is_root; then
        local errf; errf="$(mktemp)"
        if ! owner="$(rivetit_web_user "${app}" 2>"${errf}")"; then
            # loud, like the trusted-tooling refusal: syslog + the script's log file (no app step: there is no safe account to run it as)
            local why; why="$(sed 's/^[0-9: -]*\[FAIL\] //' "${errf}" | head -c 600)"
            cat "${errf}" >&2; rm -f "${errf}"
            rivetit_report_refusal "${0:-unknown}" "Refusing to run application code: ${why}"
            exit 1
        fi
        rm -f "${errf}"
        command -v runuser >/dev/null 2>&1 || die "runuser (util-linux) is required to run application code as ${owner} instead of root."
        rivetit_unlocked runuser -u "${owner}" -- "$@"
        return
    fi
    "$@"
}

# rivetit_rmm_script NAME: path of a root-owned copy of one of rivet-core's RMM PostgreSQL scripts, installed by
# deploy/install-trusted-tooling.sh to <install root>/rmm (next to the deploy/ tree this script runs from). Root never runs the copy
# under vendor/, which the web user can rewrite (IT-DS-28). Prints the path; dies loudly when the copy is missing or not root-protected.
# RIVETIT_ALLOW_UNTRUSTED_TOOLING=1 falls back to the application's copy with a warning, as for the rest of the tooling.
# (Test hook, only with RIVETIT_TRUST_TEST_NONROOT=1 and a non-root user: RIVETIT_RMM_DIR names the directory.)
rivetit_rmm_script() {
    local name="$1" dir why
    case "${name}" in rmm-postgres-backup.sh|rmm-postgres-restore.sh) ;; *) die "internal error: '${name}' is not a trusted RMM script name." ;; esac
    dir="$(dirname -- "${SCRIPT_DIR}")/rmm"
    if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_RMM_DIR:-}" ]]; then dir="${RIVETIT_RMM_DIR}"; fi
    if why="$(rivetit_path_trusted "${dir}/${name}")"; then
        # Pinned copy (IT-DS-28 residual a): the sha256 recorded at install time, from a source outside the web tree, must still match.
        local want have
        why="" ; want="$(awk -v n="${name}" '$2==n{print $1; exit}' "${dir}/MANIFEST.sha256" 2>/dev/null || true)"
        if ! rivetit_path_trusted "${dir}/MANIFEST.sha256" >/dev/null 2>&1 || [[ ! "${want}" =~ ^[0-9a-f]{64}$ ]]; then
            why="no root-owned hash manifest ${dir}/MANIFEST.sha256 entry for it"
        else
            have="$(sha256sum -- "${dir}/${name}" 2>/dev/null | cut -d' ' -f1)"
            if [[ "${have}" == "${want}" ]]; then printf '%s' "${dir}/${name}"; return 0; fi
            why="sha256 ${have:-unreadable} does not match the pinned ${want}"
            rivetit_report_refusal "${0:-unknown}" "Refusing to run ${name} as root: ${why}"
            die "Refusing to run ${name} as root: ${why}. The copy in ${dir} was modified after install; reinstall from a fresh download by root (docs/DEPLOYMENT.md, Running the server tools as root): deploy/install-trusted-tooling.sh --rmm-from-ref=<commit>."
        fi
    fi
    if [[ "${RIVETIT_ALLOW_UNTRUSTED_TOOLING:-}" == "1" && -f "${APP_DIR}/vendor/rivet/rivet-core/scripts/${name}" ]]; then
        warn "No root-owned copy of ${name} (${why}); using the application's copy because RIVETIT_ALLOW_UNTRUSTED_TOOLING=1 was set." >&2
        printf '%s' "${APP_DIR}/vendor/rivet/rivet-core/scripts/${name}"; return 0
    fi
    die "Refusing to run ${name} as root from the application tree (${why}). From a fresh download by root (docs/DEPLOYMENT.md, Running the server tools as root), run deploy/install-trusted-tooling.sh --repoint-units (it installs a root-owned copy in ${dir})."
}

# rivetit_pg_with_env ENV_LINES CMD...: runs CMD with the RMM PostgreSQL connection that pg_dump_env.php (run as the web user) described.
# Everything in ENV_LINES is VALUES only: a strict allow-list of names and shapes, no path, command or variable name outside it is ever
# accepted; the pgpass file is created here, by root, in a root-owned 0700 directory, and only that file and directory are removed
# afterwards. stdin/stdout of the call are CMD's.
rivetit_pg_with_env() {
    local env_lines="$1"; shift
    local -A pgv=()
    local line k v pgpassfile="" pgdir=""
    local val_re='^[A-Za-z0-9_.$@+-]{0,128}$'   # in a variable: an inline $@ inside [[ =~ ]] would expand to the function's arguments
    while IFS= read -r line; do
        [[ -z "${line}" ]] && continue
        [[ "${line}" =~ ^export\ (RIVETCORE_PG_(DATABASE|USER|HOST|PORT|SSLMODE|SCHEMA|PASSWORD_B64))=\'([^\'\\]*)\'$ ]] \
            || die "pg_dump_env.php produced an unexpected line; refusing to use it."
        k="${BASH_REMATCH[1]}"; v="${BASH_REMATCH[3]}"
        case "${k}" in
            RIVETCORE_PG_PORT) [[ "${v}" =~ ^[0-9]{1,5}$ ]] || die "pg_dump_env.php: invalid port." ;;
            RIVETCORE_PG_HOST) [[ "${v}" =~ ^[A-Za-z0-9._/:-]{1,255}$ ]] || die "pg_dump_env.php: invalid host." ;;
            RIVETCORE_PG_PASSWORD_B64)
                [[ "${v}" =~ ^[A-Za-z0-9+/=]{1,1024}$ ]] || die "pg_dump_env.php: invalid password encoding."
                v="$(printf '%s' "${v}" | base64 -d 2>/dev/null)" || die "pg_dump_env.php: invalid password encoding."
                [[ ${#v} -ge 1 && ${#v} -le 512 && "${v}" != *[[:cntrl:]]* ]] || die "pg_dump_env.php: invalid password (empty, too long or control characters)."
                k="RIVETCORE_PG_PASSWORD" ;;
            *) [[ "${v}" =~ ${val_re} ]] || die "pg_dump_env.php: invalid value for ${k}." ;;
        esac
        pgv["${k}"]="${v}"
    done <<< "${env_lines}"
    if [[ -n "${pgv[RIVETCORE_PG_PASSWORD]:-}" ]]; then
        pgdir="$(mktemp -d)"; chmod 700 "${pgdir}"
        pgpassfile="${pgdir}/pgpass"
        ( umask 077; : > "${pgpassfile}" ); chmod 600 "${pgpassfile}"
        local e_host e_db e_user e_pw
        esc_pgpass() { local x="$1"; x="${x//\\/\\\\}"; x="${x//:/\\:}"; printf '%s' "${x}"; }
        e_host="$(esc_pgpass "${pgv[RIVETCORE_PG_HOST]:-}")"; e_db="$(esc_pgpass "${pgv[RIVETCORE_PG_DATABASE]:-}")"
        e_user="$(esc_pgpass "${pgv[RIVETCORE_PG_USER]:-}")"; e_pw="$(esc_pgpass "${pgv[RIVETCORE_PG_PASSWORD]}")"
        printf '%s:%s:%s:%s:%s\n' "${e_host}" "${pgv[RIVETCORE_PG_PORT]:-5432}" "${e_db}" "${e_user}" "${e_pw}" > "${pgpassfile}"
    fi
    (
        for k in RIVETCORE_PG_DATABASE RIVETCORE_PG_USER RIVETCORE_PG_HOST RIVETCORE_PG_PORT RIVETCORE_PG_SSLMODE RIVETCORE_PG_SCHEMA; do
            [[ -n "${pgv[${k}]+x}" ]] && export "${k}=${pgv[${k}]}"
        done
        [[ -n "${pgpassfile}" ]] && export PGPASSFILE="${pgpassfile}"
        trap '[[ -n "${pgpassfile}" ]] && { shred -u "${pgpassfile}" 2>/dev/null || rm -f "${pgpassfile}"; rmdir "${pgdir}" 2>/dev/null || true; }' EXIT
        "$@"
    )
}

# rivetit_verify_backup_integrity DIR ALLOW_UNSIGNED VERIFIER_PHP [KEY...] (IT-DS-8): authenticate an extracted admin zip BEFORE anything
# from it is imported. The zip carries backup-integrity.json, an HMAC (key derived from the install's settings key) over every entry's
# SHA-256 and the entry list. Each KEY is tried (the key from the operator's key file / the passphrase-decrypted manifest, then the
# target's own); the first that verifies wins. An unsigned zip (made before signing existed, or with the signature entry stripped), a
# mismatching one (any entry changed, added or removed) and a signed one for which no key is available are all REFUSED, unless
# ALLOW_UNSIGNED=1 (--allow-unsigned), which warns loudly and continues. Keys reach the verifier through its environment, not argv.
rivetit_verify_backup_integrity() {
    local dir="$1" allow="$2" verifier="$3"; shift 3
    local key out verdict="nokey"
    if [[ ! -f "${dir}/backup-integrity.json" ]]; then
        verdict="unsigned"
    else
        for key in "$@"; do
            [[ -n "${key}" ]] || continue
            out="$(RIVETIT_INTEGRITY_KEY="${key}" php "${verifier}" "${dir}" 2>/dev/null)" || true
            case "${out}" in
                OK) success "Backup integrity verified (HMAC over db.sql, uploads.zip, the manifest and the file list)."; return 0 ;;
                UNSIGNED) verdict="unsigned"; break ;;
                MISMATCH) verdict="mismatch" ;;
            esac
        done
    fi
    local why
    case "${verdict}" in
        unsigned) why="this backup zip is UNSIGNED: it was made before backup signing existed (or its signature entry was removed), so nothing proves db.sql and uploads.zip are what the instance wrote. If you trust where it came from (you took it yourself, off a medium you control), verify the source and re-run with --allow-unsigned to restore it anyway." ;;
        mismatch) why="the signature of this backup zip does NOT match its contents (db.sql, uploads.zip, the manifest or the file list was changed after the backup was written, or the settings key is not this backup's). Do not restore it. If you are certain the zip is genuine and the key is simply the wrong one, re-run with --settings-key-file=<this backup's key> or, only after verifying the source, --allow-unsigned." ;;
        *) why="this backup zip is signed but no settings-encryption key is available to check the signature with. Give --passphrase-file (its manifest carries the key), --settings-key-file, or restore onto the install that made it. Only after verifying the source can --allow-unsigned override this." ;;
    esac
    if [[ "${allow}" == "1" ]]; then
        warn "UNVERIFIED RESTORE (--allow-unsigned): ${why}"
        log "RESTORE UNVERIFIED (--allow-unsigned) verdict=${verdict}"
        return 0
    fi
    die "Refusing to restore: ${why} Nothing was imported."
}

# detect_os(): dies cleanly on anything that isn't a Debian/Ubuntu apt-based
# system — that's the only target this tooling supports in v1. On success,
# exports OS_ID / OS_VERSION_ID / OS_CODENAME / OS_PRETTY_NAME for callers
# that want to branch on specifics (e.g. Ubuntu 24.04 "noble").
detect_os() {
    if [[ ! -r /etc/os-release ]]; then
        die "Cannot detect the operating system (/etc/os-release missing). This installer only supports Debian/Ubuntu (apt-based) systems."
    fi

    # shellcheck disable=SC1091
    . /etc/os-release

    local id="${ID:-}"
    local id_like="${ID_LIKE:-}"
    if [[ "${id}" != "ubuntu" && "${id}" != "debian" && "${id_like}" != *debian* && "${id_like}" != *ubuntu* ]]; then
        die "Unsupported OS '${PRETTY_NAME:-$id}'. This installer only supports Debian/Ubuntu (apt-based) systems."
    fi

    if ! command -v apt-get >/dev/null 2>&1; then
        die "apt-get not found. This installer requires an apt-based system."
    fi

    OS_ID="${id}"
    OS_VERSION_ID="${VERSION_ID:-}"
    OS_CODENAME="${VERSION_CODENAME:-}"
    OS_PRETTY_NAME="${PRETTY_NAME:-$id}"
    export OS_ID OS_VERSION_ID OS_CODENAME OS_PRETTY_NAME

    info "Detected OS: ${OS_PRETTY_NAME}"
}

# ---------------------------------------------------------------------------
# Secrets
# ---------------------------------------------------------------------------

# gen_secret([length]): a random secret safe to drop into shell command
# lines, my.cnf/ini files, or URLs without quoting gymnastics — alphanumeric
# only, so '/', '+', '=' (base64's non-alnum characters) can never land in
# it. Loops rather than a single truncated call so the result always has the
# requested length even after stripping. Default length is 32.
gen_secret() {
    local length="${1:-32}"
    local secret=""
    while [[ "${#secret}" -lt "${length}" ]]; do
        secret+="$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9')"
    done
    printf '%s' "${secret:0:${length}}"
}

# ---------------------------------------------------------------------------
# Package / service state
# ---------------------------------------------------------------------------

# package_installed(name): true if a .deb package is installed (any state
# short of fully-installed, e.g. "half-configured", counts as NOT installed
# so callers re-attempt installation rather than trusting a broken package).
package_installed() {
    local status
    status="$(dpkg-query -W -f='${Status}' "$1" 2>/dev/null || true)"
    [[ "${status}" == "install ok installed" ]]
}

# service_is_active(name): true if a systemd unit is currently active.
service_is_active() {
    systemctl is-active --quiet "$1" 2>/dev/null
}

# command_exists(name): thin wrapper kept for readability at call sites.
command_exists() {
    command -v "$1" >/dev/null 2>&1
}

# ---------------------------------------------------------------------------
# Application config (config.php)
# ---------------------------------------------------------------------------

# read_app_config(app_dir): populates DB_HOST/DB_USER/DB_PASS/DB_NAME/
# INSTALLATION_ID/SETTINGS_ENC_KEY by shelling out to `php -r` with a small
# trusted snippet that requires app_dir/config.php and echoes the six values
# it defines. Shared by backup.sh (to capture INSTALLATION_ID/
# SETTINGS_ENC_KEY into its backup manifest) and restore.sh (to find the
# target database). Deliberately NOT parsed out of the file with grep/sed
# (config.php's values go through var_export(), so they can contain escaped
# quotes, unicode, etc. — a text-munging parse would be fragile) and
# deliberately NOT eval'd as arbitrary PHP from an untrusted source —
# config.php is a trusted local file this same install already wrote (or
# that scripts/setup_cli.php --config-only just wrote), so requiring it here
# carries no more risk than the app's own every-request bootstrap already
# does.
read_app_config() {
    local app_dir="$1"
    info "Reading configuration from ${app_dir}/config.php..."
    local raw
    if ! raw="$(as_app_user "${app_dir}" php -r '
        require $argv[1];
        echo $dbhost . "\n" . $dbusername . "\n" . $dbpassword . "\n" . $database . "\n";
        echo ($installation_id ?? "") . "\n";
        echo ($config_settings_enc_key ?? "") . "\n";
    ' -- "${app_dir}/config.php")"; then
        # No usable web-user record means PHP never ran, so say that instead of pointing at the database.
        if _rivetit_is_root && ! ( rivetit_web_user "${app_dir}" ) >/dev/null 2>&1; then
            die "Configuration was not read from ${app_dir}/config.php: there is no usable account to run application code as (see the refusal above)."
        fi
        die "Failed to read configuration from ${app_dir}/config.php via 'php -r' (see PHP's error output above). config.php connects to MySQL as a side effect of being require()'d — this usually means the database is unreachable, not just a bad config file."
    fi

    local -a cfg_lines
    mapfile -t cfg_lines <<< "${raw}"
    DB_HOST="${cfg_lines[0]:-}"
    DB_USER="${cfg_lines[1]:-}"
    DB_PASS="${cfg_lines[2]:-}"
    DB_NAME="${cfg_lines[3]:-}"
    INSTALLATION_ID="${cfg_lines[4]:-}"
    SETTINGS_ENC_KEY="${cfg_lines[5]:-}"
    # IT-RT18: config.php is written by the web user, and root later writes this value into a file: only a hex key may pass (no newline/text smuggling).
    if [[ -n "${SETTINGS_ENC_KEY}" && ! "${SETTINGS_ENC_KEY}" =~ ^[[:xdigit:]]{32,128}$ ]]; then
        warn "config.php's settings-encryption key is not a 32-128 character hex string; ignoring it."
        SETTINGS_ENC_KEY=""
    fi

    # These values come from app code run as the web user (IT-DS-28): they are only ever used as values (client options, a defaults
    # file), but refuse shapes that could not be a real host or schema name.
    if [[ ! "${DB_HOST}" =~ ^[A-Za-z0-9._:/-]*$ || ! "${DB_NAME}" =~ ^[A-Za-z0-9_.$-]*$ ]]; then
        die "config.php holds a database host or name with unexpected characters; refusing to use it."
    fi

    if [[ -z "${DB_HOST}" || -z "${DB_USER}" || -z "${DB_NAME}" ]]; then
        die "config.php did not yield usable database settings (host='${DB_HOST}' user='${DB_USER}' database='${DB_NAME}'). Refusing to proceed with an incomplete target."
    fi
}

# ---------------------------------------------------------------------------
# Backup manifest (backup-manifest.json[.enc])
# ---------------------------------------------------------------------------
# Shared by restore.sh (deploy/backup.sh archives — manifest always plaintext,
# since the whole archive around it is already openssl-encrypted) and
# restore_admin_zip.sh (admin/post/backup.php zips — the manifest ITSELF may
# be openssl-encrypted with an admin-set config_backup_passphrase, same
# aes-256-cbc/-pbkdf2/-salt scheme, see build_backup_manifest() in
# admin/post/backup.php). One reader handles both shapes so both restore
# tools recover settings_enc_key the same way instead of drifting apart.

MANIFEST_SETTINGS_ENC_KEY=""
MANIFEST_SETTINGS_ENC_KEY_FINGERPRINT=""
# Optional: file holding the original config_settings_enc_key (written by backup.sh next to each archive as
# <archive>.settings-key). Set by restore.sh / restore_admin_zip.sh from --settings-key-file or the archive's sidecar.
SETTINGS_KEY_FILE=""
# Core crypto key file (RivetCore\Crypto, docs/KEY_MANAGEMENT.md): the offline copy of /etc/rivetit/keys.json. Set from --key-file; KEY_FILE_DEST
# is where it is installed (--key-file-dest). Without it the v3 secrets in a restored database do not open: the archive never carries this file.
KEY_FILE_RESTORE=""
KEY_FILE_DEST="/etc/rivetit/keys.json"
MANIFEST_INSTALLATION_ID=""
MANIFEST_DB_NAME=""
MANIFEST_BACKUP_TIMESTAMP=""

# read_manifest_dir(dir, [passphrase_file]): looks for backup-manifest.json
# (plaintext) then backup-manifest.json.enc (openssl-encrypted) directly
# inside `dir`, and populates MANIFEST_SETTINGS_ENC_KEY/MANIFEST_INSTALLATION_ID/
# MANIFEST_DB_NAME/MANIFEST_BACKUP_TIMESTAMP from whichever it finds (always
# reset to empty first, so a caller can tell "found nothing" from a stale
# previous call).
#
# Three cases:
#   - No manifest file at all (a backup taken before this feature existed):
#     WARN and return 0 — the restore itself (data, uploads) is still fully
#     valid without it, only encrypted-setting columns are affected.
#   - Plaintext backup-manifest.json: read and parse it, no passphrase needed.
#   - Encrypted backup-manifest.json.enc: `passphrase_file` is REQUIRED to
#     decrypt it. Unlike the "no manifest" case above, this is "a manifest
#     exists but can't be read" — die() rather than silently degrading, the
#     same "never silently treat explicit encryption as if it weren't there"
#     rule build_backup_manifest() itself follows when writing one. A caller
#     that genuinely has no passphrase for this backup must supply the
#     correct one before a restore can recover its settings_enc_key.
read_manifest_dir() {
    local dir="$1" passphrase_file="${2:-}"
    MANIFEST_SETTINGS_ENC_KEY=""
    MANIFEST_SETTINGS_ENC_KEY_FINGERPRINT=""
    MANIFEST_INSTALLATION_ID=""
    MANIFEST_DB_NAME=""
    MANIFEST_BACKUP_TIMESTAMP=""

    local plain="${dir}/backup-manifest.json"
    local enc="${dir}/backup-manifest.json.enc"
    local manifest_file=""

    # An encrypted manifest always wins; a plaintext one next to it is ignored (it could only be tampering). IT-WEB-4.
    if [[ -f "${enc}" ]]; then
        [[ -n "${passphrase_file}" ]] || die "This backup's manifest (${enc}) is encrypted, but no --passphrase-file was given. Supply the passphrase that was set in Admin > Backup when this backup was taken."
        [[ -f "${passphrase_file}" ]] || die "--passphrase-file '${passphrase_file}' does not exist."
        local tmp_decrypted
        tmp_decrypted="$(mktemp)"
        chmod 600 "${tmp_decrypted}"
        register_tmpfile "${tmp_decrypted}"
        # openssl's exit status is not enough (CBC has no integrity check: a wrong passphrase can "decrypt" to garbage), so the result must
        # also be a JSON object with the fields every backup writes.
        if ! openssl enc -d -aes-256-cbc -pbkdf2 -salt -in "${enc}" -out "${tmp_decrypted}" -pass file:"${passphrase_file}" 2>/dev/null \
            || ! php -r '$d = json_decode((string) file_get_contents($argv[1]), true);
                exit(is_array($d) && !array_diff_key(array_flip(["schema_version", "db_name", "installation_id", "backup_timestamp"]), $d) ? 0 : 1);' -- "${tmp_decrypted}"; then
            die "Failed to decrypt ${enc} with --passphrase-file. Wrong passphrase, or the file is corrupt. Nothing was changed."
        fi
        manifest_file="${tmp_decrypted}"
    elif [[ -f "${plain}" ]]; then
        manifest_file="${plain}"
    else
        warn "No backup-manifest.json or backup-manifest.json.enc found in ${dir} — this backup predates manifest capture. The target's config_settings_enc_key will be left as-is, which will NOT match what encrypted this backup's SMTP/IMAP passwords, RMM/webhook secrets, and wrapped vault master key — those will need to be re-entered manually after this restore completes."
        return 0
    fi

    local raw
    if ! raw="$(php -r '
        $data = json_decode(file_get_contents($argv[1]), true);
        if (!is_array($data)) { fwrite(STDERR, "not a JSON object\n"); exit(1); }
        echo ($data["settings_enc_key"] ?? "") . "\n";
        echo ($data["installation_id"] ?? "") . "\n";
        echo ($data["db_name"] ?? "") . "\n";
        echo ($data["backup_timestamp"] ?? "") . "\n";
        echo ($data["settings_enc_key_fingerprint"] ?? "") . "\n";
    ' -- "${manifest_file}")"; then
        # The encryption carries no check value: about one wrong passphrase in 256 "decrypts" to garbage without openssl noticing.
        [[ "${manifest_file}" == "${plain}" ]] || die "Failed to decrypt ${enc} with --passphrase-file. Wrong passphrase, or the file is corrupt."
        warn "Found ${manifest_file##*/} but failed to parse it as JSON; proceeding as if it were absent (secrets will need to be re-entered manually — see the warning above)."
        return 0
    fi

    local -a m_lines
    mapfile -t m_lines <<< "${raw}"
    MANIFEST_SETTINGS_ENC_KEY="${m_lines[0]:-}"
    MANIFEST_INSTALLATION_ID="${m_lines[1]:-}"
    MANIFEST_DB_NAME="${m_lines[2]:-}"
    MANIFEST_BACKUP_TIMESTAMP="${m_lines[3]:-}"
    MANIFEST_SETTINGS_ENC_KEY_FINGERPRINT="${m_lines[4]:-}"

    # A plaintext manifest never carries a key since 26.10.30, so one in it is forged: ignore it (the operator's --settings-key-file,
    # checked against the fingerprint, is the only source). With an encrypted manifest the operator's key file still wins, but only
    # when it matches the fingerprint (load_settings_key_file dies otherwise). IT-DS-64.
    if [[ "${manifest_file}" == "${plain}" && -n "${MANIFEST_SETTINGS_ENC_KEY}" ]]; then
        warn "${manifest_file##*/} is plaintext but carries a settings_enc_key; ignoring it (forged or legacy). Supply --settings-key-file."
        MANIFEST_SETTINGS_ENC_KEY=""
    elif [[ -n "${MANIFEST_SETTINGS_ENC_KEY}" && -n "${SETTINGS_KEY_FILE:-}" ]]; then
        load_settings_key_file "${SETTINGS_KEY_FILE}" "${MANIFEST_SETTINGS_ENC_KEY_FINGERPRINT}"
        return 0
    fi

    # The key is later written into config.php (PHP code): refuse anything that is not plain hex. IT-WEB-4.
    if [[ -n "${MANIFEST_SETTINGS_ENC_KEY}" && ! "${MANIFEST_SETTINGS_ENC_KEY}" =~ ^[[:xdigit:]]{32,128}$ ]]; then
        warn "${manifest_file##*/} has a settings_enc_key that is not a hex string (tampered or corrupt manifest); ignoring it. config_settings_enc_key will be left as-is."
        MANIFEST_SETTINGS_ENC_KEY=""
    fi

    if [[ -z "${MANIFEST_SETTINGS_ENC_KEY}" ]]; then
        # Manifests written since the key moved out of the archive hold a fingerprint only. The operator supplies the key.
        if [[ -n "${SETTINGS_KEY_FILE}" ]]; then
            load_settings_key_file "${SETTINGS_KEY_FILE}" "${MANIFEST_SETTINGS_ENC_KEY_FINGERPRINT}"
            return 0
        fi
        if [[ -n "${MANIFEST_SETTINGS_ENC_KEY_FINGERPRINT}" ]]; then
            warn "${manifest_file##*/} does not contain the settings-encryption key (key fingerprint ${MANIFEST_SETTINGS_ENC_KEY_FINGERPRINT}). Supply it with --settings-key-file=<path> (the <archive>.settings-key file backup.sh wrote, or a file holding the original config.php's \$config_settings_enc_key). Without it SMTP/IMAP passwords, RMM/webhook secrets and the credential vault will not decrypt after this restore unless this config.php already has that key."
        else
            warn "${manifest_file##*/} is present but has no usable settings_enc_key; proceeding as if it were absent."
        fi
        return 0
    fi
    success "Found this backup's settings-encryption key in its manifest (installation_id=${MANIFEST_INSTALLATION_ID:-N/A}, taken ${MANIFEST_BACKUP_TIMESTAMP:-N/A}) — will apply it to config.php after import."
}

# rivetit_safe_read_file PATH [MAXBYTES] (IT-DS-twin-RR3): print a file that lives in a directory the web user can write, as root, without
# the hazards of a plain open: lstat FIRST (refuse anything but a regular, non-symlink file with one hard link: a planted FIFO would
# hang root forever, a device node would be opened), open with O_NOFOLLOW|O_NONBLOCK (dd iflag=nofollow,nonblock) under `timeout`, and
# compare dev:inode (and type) before and after so a swap during the read is refused. At most MAXBYTES (default 65536) are read; a larger file is
# refused. Returns non-zero (message on stderr) rather than dying so callers choose; use `|| die`.
rivetit_safe_read_file() {
    local p="$1" max="${2:-65536}" t before after out rc
    [[ -n "${p}" ]] || { echo "rivetit_safe_read_file: empty path" >&2; return 1; }
    [[ ! -L "${p}" ]] || { echo "'${p}' is a symlink; refusing to follow it as root." >&2; return 1; }
    # ONE lstat gives type and identity together, so the identity compared after the read is the one the type check was made on.
    before="$(stat -c '%F|%d:%i:%h:%s' -- "${p}" 2>/dev/null)" || { echo "'${p}' does not exist." >&2; return 1; }
    t="${before%%|*}"; before="${before#*|}"
    [[ "${t}" == "regular file" || "${t}" == "regular empty file" ]] || { echo "'${p}' is a ${t}, not a regular file; refusing to open it as root." >&2; return 1; }
    [[ "${before}" == *:1:* ]] || { echo "'${p}' has more than one hard link; refusing it." >&2; return 1; }
    (( ${before##*:} <= max )) || { echo "'${p}' is larger than ${max} bytes; refusing it." >&2; return 1; }
    out="$(mktemp)" || return 1
    timeout 10 dd if="${p}" of="${out}" bs=$((max + 1)) count=1 iflag=nofollow,nonblock status=none 2>/dev/null; rc=$?
    after="$(stat -c '%F|%d:%i:%h:%s' -- "${p}" 2>/dev/null || true)"
    if [[ "${rc}" -ne 0 || "${after}" != "${t}|${before}" || -L "${p}" ]]; then
        rm -f "${out}"; echo "'${p}' could not be read safely (timed out, changed or was replaced while being read)." >&2; return 1
    fi
    cat -- "${out}"; rm -f "${out}"
}

# rivetit_safe_copy SRC DEST: root's own copy of a file that sits in a folder the web user can write. Same rules as rivetit_safe_read_file (a
# plain file with one hard link, never opened through a link, the same file before and after). No fixed size limit: it must fit twice in the
# free space beside DEST (the copy and what is decrypted from it), and no more than its size is read. The reason for a refusal goes to stderr.
rivetit_safe_copy() {
    local p="$1" out="$2" before after size free why
    [[ ! -L "${p}" ]] || { echo "'${p}' is a symlink; refusing to follow it as root." >&2; return 1; }
    before="$(stat -c '%F|%d:%i:%h:%s' -- "${p}" 2>/dev/null)" || { echo "'${p}' does not exist." >&2; return 1; }
    [[ "${before}" == "regular file|"* || "${before}" == "regular empty file|"* ]] || { echo "'${p}' is not a regular file; refusing to open it as root." >&2; return 1; }
    [[ "${before%:*}" == *:1 ]] || { echo "'${p}' has more than one hard link; refusing it." >&2; return 1; }
    size="${before##*:}"
    free="$(df -P -B1 -- "$(dirname -- "${out}")" 2>/dev/null | awk 'NR==2 {print $4}' || true)"
    if [[ "${free}" =~ ^[0-9]+$ ]] && (( size > free / 2 )); then
        echo "not enough free space in $(dirname -- "$(dirname -- "${out}")"): the archive is ${size} bytes, the drill needs twice that and ${free} are free. Set TMPDIR to a folder on a larger disk." >&2
        return 1
    fi
    if ! why="$( umask 077; LC_ALL=C timeout 3600 dd if="${p}" of="${out}" bs=1M iflag=nofollow,nonblock,fullblock,count_bytes count="$(( size + 1 ))" status=none 2>&1 )"; then
        rm -f -- "${out}"; echo "'${p}' could not be copied: ${why:-timed out}" >&2; return 1
    fi
    after="$(stat -c '%F|%d:%i:%h:%s' -- "${p}" 2>/dev/null || true)"
    [[ "${after}" == "${before}" && ! -L "${p}" ]] || { rm -f -- "${out}"; echo "'${p}' changed or was replaced while being copied." >&2; return 1; }
}

# rivetit_in_dir APP DIR CMD...: run CMD inside DIR, making the folders that are missing. Below APP (which the web user writes) every step
# refuses a link and checks that it entered the folder it looked at, so nothing is created or removed anywhere else. CMD works by plain names.
# Returns 1 when DIR cannot be used that way.
rivetit_in_dir() {
    local app="${1%/}" dir="$2"; shift 2
    while [[ "${dir}" == */ && "${dir}" != "/" ]]; do dir="${dir%/}"; done
    (
        if [[ -n "${app}" && "${dir}" == "${app}"/* ]]; then
            cd -P -- "${app}" || exit 1
            rest="${dir#"${app}"/}"
        else
            mkdir -p -- "$(dirname -- "${dir}")" && cd -P -- "$(dirname -- "${dir}")" || exit 1
            rest="$(basename -- "${dir}")"
        fi
        IFS=/ read -r -a parts <<< "${rest}"
        for part in "${parts[@]}"; do
            [[ -n "${part}" ]] || continue
            [[ "${part}" != ".." ]] || exit 1
            [[ -e "./${part}" || -L "./${part}" ]] || mkdir -- "./${part}" 2>/dev/null || true
            pin="$(stat -c '%F|%d:%i' -- "./${part}" 2>/dev/null)"
            [[ "${pin}" == "directory|"* ]] || exit 1
            cd -P -- "./${part}" || exit 1
            [[ "$(stat -c '%F|%d:%i' -- .)" == "${pin}" ]] || exit 1
        done
        "$@"
    )
}

# rivetit_by_name CMD...: for rivetit_in_dir: CMD sees the folder it is in as DEST (DEST_SHOWN keeps the path for messages).
rivetit_by_name() {
    local DEST_SHOWN="${DEST}" DEST=.
    "$@"
}

# rivetit_stage_root (IT-DS-twin-R11 follow-up): the directory root stages backups in. It lives in a root-owned place the web user cannot write
# (<tooling root>/stage when the tooling root is root-protected, else /var/lib/rivetit/stage; created root:root 0711 when missing) and is checked
# with rivetit_path_trusted on every use. Staging inside the web-writable backups/ directory let the web user rename or replace the (root-owned)
# stage directory with a symlink between mktemp and use. 0711: traversable (names are random, unlistable) so a per-run subdirectory handed to
# the web user (table snapshot) can be reached; nothing in it is readable by the web user. Prints the path. (Test hook with
# RIVETIT_TRUST_TEST_NONROOT=1: RIVETIT_STAGE_ROOT.)
rivetit_stage_root() {
    local lib root d why
    lib="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; root="$(dirname "$(dirname "${lib}")")"
    if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && -n "${RIVETIT_STAGE_ROOT:-}" ]]; then d="${RIVETIT_STAGE_ROOT}"
    elif rivetit_path_trusted "${root}" >/dev/null 2>&1; then d="${root}/stage"
    else d="/var/lib/rivetit/stage"; fi
    if [[ ! -d "${d}" && ! -L "${d}" ]]; then
        { mkdir -p -- "$(dirname "${d}")" && mkdir -m 0711 -- "${d}"; } 2>/dev/null || die "Cannot create the root-owned staging directory ${d}. Run deploy/install-trusted-tooling.sh."
    fi
    [[ ! -L "${d}" && -d "${d}" ]] || die "Staging directory ${d} is not a plain directory; refusing it."
    if ! why="$(rivetit_path_trusted "${d}")"; then die "Refusing to stage root-written backup files in ${d}: ${why}. Run deploy/install-trusted-tooling.sh."; fi
    printf '%s' "${d}"
}

# rivetit_publish SRC DEST (IT-DS-28 residual b): put a finished root-owned file at DEST in a directory the web user can write, such that
# only OUR inode can ever end up under DEST. The web user owns that directory, so it can rename or unlink any name in it at any moment;
# a name created and then renamed "by name" can therefore be swapped for a file the web user made. So:
#   1. the working file is created with O_EXCL|O_CREAT (bash noclobber) and root keeps the OPEN FILE DESCRIPTOR; the content is written through it,
#      so the inode is provably the one root created, whatever happens to its name afterwards;
#   2. DEST is removed (unlink never follows a link) and the inode is linked to it with link(2) via /proc/self/fd (ln -T -L): link fails with
#      EEXIST instead of replacing anything, so a file the web user races in at DEST makes the publish FAIL, never publish theirs;
#   3. the working name is unlinked, and DEST is re-checked: same dev:inode as the descriptor, one hard link, the source's size and sha256.
# Any mismatch removes what was linked and dies. (Test hook, only with RIVETIT_TRUST_TEST_NONROOT=1: the function named by
# RIVETIT_PUBLISH_TEST_HOOK is called with the working name after it is written, to simulate the web user swapping it.)
# rivetit_safety_archive_ok <archive> <dir>: the archive a safety backup reported is a plain, root-owned, single-link file named backup-*.tar.gz.enc directly in <dir>
# (a path read back from backup.sh's own result file is still checked: never act on a symlink, a directory or another user's file).
rivetit_safety_archive_ok() {
    local f="$1" dir="$2" owner
    [[ -n "${f}" && "${f}" != *$'\n'* && "$(dirname -- "${f}")" == "${dir%/}" && "$(basename -- "${f}")" == backup-*.tar.gz.enc ]] || return 1
    [[ -f "${f}" && ! -L "${f}" ]] || return 1
    owner="$(stat -c '%u:%h' -- "${f}" 2>/dev/null || true)"
    [[ "${owner}" == "0:1" || ( "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${owner}" == "$(id -u):1" ) ]]
}

rivetit_publish() {
    # IT-RT18: the whole publish runs in a subshell that has cd -P'ed into DEST's directory after pinning its dev:inode, and every step uses bare names
    # (./base). The web user owns the parent of the backups directory and can rename the directory to a symlink at any moment; after the pin such a
    # rename cannot redirect a single write. die() inside the subshell only ends the subshell; the parent then dies too, so callers behave as before.
    local src="$1" dest="$2" ddir dbase id_pin
    [[ -f "${src}" && ! -L "${src}" ]] || die "rivetit_publish: ${src} is not a plain file."
    [[ "${src}" == /* ]] || src="${PWD}/${src}"
    ddir="$(dirname -- "${dest}")"; dbase="$(basename -- "${dest}")"
    [[ ! -L "${ddir}" && -d "${ddir}" ]] || die "Could not publish ${dest}: its directory is missing, not a directory or a symlink; refusing."
    id_pin="$(stat -c '%d:%i:%u' -- "${ddir}" 2>/dev/null || true)"
    [[ -n "${id_pin}" ]] || die "Could not publish ${dest}: cannot stat its directory."
    ( _rivetit_publish_pinned "${src}" "${dest}" "${ddir}" "${dbase}" "${id_pin}" ) || die "Could not publish ${dest}. Nothing was published."
}

_rivetit_publish_pinned() {
    local src="$1" dest="$2" ddir="$3" dbase="$4" id_pin="$5" tmpb tmp fd="" id_fd id_dest want_sha have_sha size_src size_dest nl attempt linked=0 old_umask
    cd -P -- "${ddir}" 2>/dev/null || die "Could not publish ${dest}: cannot enter its directory."
    [[ "$(stat -c '%d:%i:%u' -- . 2>/dev/null)" == "${id_pin}" ]] || die "Could not publish ${dest}: its directory was replaced while publishing (dev:inode/owner changed); refusing."
    # IT-RT17: DEST must never be (or lead into) a directory: a planted directory, or a symlink to one, would make link(2) create the file INSIDE it.
    [[ ! -d "./${dbase}" ]] || die "Could not publish ${dest}: it is a directory (or a link to one); refusing to write into it."
    want_sha="$(sha256sum -- "${src}" | cut -d' ' -f1)"; size_src="$(stat -c %s -- "${src}")"
    # If the working name is renamed/unlinked while we hold it (the web user owns the directory), the inode has no name left and link(2) cannot
    # re-attach it: start again with a fresh working file (a few times), never publish whatever the name points at now.
    for attempt in 1 2 3; do
        tmpb="${dbase}.part.$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')"; tmp="./${tmpb}"
        old_umask="$(umask)"; umask 077   # the artifact is root's: 0600, as the mktemp-created file was
        set -C; exec {fd}>"${tmp}" || { set +C; umask "${old_umask}"; die "Cannot create a new (O_EXCL) working file next to ${dest}."; }; set +C; umask "${old_umask}"
        if ! cat -- "${src}" >&"${fd}"; then exec {fd}>&-; rm -f -- "${tmp}"; die "Could not write the working file for ${dest}."; fi
        if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && -n "${RIVETIT_PUBLISH_TEST_HOOK:-}" && "${attempt}" -eq 1 ]]; then "${RIVETIT_PUBLISH_TEST_HOOK}" "${ddir}/${tmpb}" || true; fi
        id_fd="$(stat -L -c '%d:%i' "/proc/self/fd/${fd}" 2>/dev/null || true)"
        [[ -n "${id_fd}" ]] || { exec {fd}>&-; rm -f -- "${tmp}"; die "Could not identify the working file for ${dest}."; }
        if [[ "$(stat -L -c %h "/proc/self/fd/${fd}" 2>/dev/null)" != 1 ]]; then
            exec {fd}>&-; rm -f -- "${tmp}"; continue   # our inode lost its name (swapped) or gained another: do not publish; retry
        fi
        if ! rm -f -- "./${dbase}"; then exec {fd}>&-; rm -f -- "${tmp}"; die "Could not publish ${dest}: the existing name could not be removed. Nothing was published."; fi
        # -T: DEST is the link NAME, never a target directory (a directory or symlink-to-directory raced in at DEST fails with EEXIST instead of receiving the file inside it)
        if ln -T -L "/proc/self/fd/${fd}" "./${dbase}" 2>/dev/null; then linked=1; fi
        exec {fd}>&-
        rm -f -- "${tmp}"
        [[ "${linked}" -eq 1 ]] && break
        die "Could not publish ${dest}: the name could not be created exclusively (something appeared at it while publishing). Nothing was published."
    done
    [[ "${linked}" -eq 1 ]] || die "Could not publish ${dest}: the working file kept being replaced in the backup directory. Nothing was published."
    id_dest="$(stat -c '%d:%i' -- "./${dbase}" 2>/dev/null || true)"; nl="$(stat -c %h -- "./${dbase}" 2>/dev/null || true)"
    size_dest="$(stat -c %s -- "./${dbase}" 2>/dev/null || true)"
    if [[ -L "./${dbase}" || "${id_dest}" != "${id_fd}" || "${nl}" != 1 || "${size_dest}" != "${size_src}" ]]; then
        rm -f -- "./${dbase}"; die "Could not publish ${dest}: it is not the file that was written (inode/links/size check failed)."
    fi
    have_sha="$(sha256sum -- "./${dbase}" | cut -d' ' -f1)"
    [[ "${have_sha}" == "${want_sha}" ]] || { rm -f -- "./${dbase}"; die "Could not publish ${dest}: sha256 of the published file differs from the source."; }
}

# rivetit_check_key_file PATH [LABEL] (IT-DS-twin-R2): a key file named on the command line, or auto-discovered next to an archive in a directory the
# web user can write, is only accepted as a regular file that is NOT a symlink, has a single hard link, is small, and is owned by root, the
# application's owner, the user who ran sudo, or the current user. Root never reads or copies through a planted symlink/hardlink
# (the web user could otherwise aim `.settings-key` at /etc/shadow or a root-only passphrase and get a readable copy). Dies otherwise.
rivetit_check_key_file() {
    local p="$1" label="${2:-key file}" uid nlink size owner_uid="" ok=0 u
    [[ -n "${p}" ]] || die "${label}: empty path."
    [[ ! -L "${p}" ]] || die "${label} '${p}' is a symlink; refusing to follow it as root. Pass the real file."
    [[ -e "${p}" ]] || die "${label} '${p}' does not exist or is not a regular file."
    # lstat-type BEFORE anything opens the path: a FIFO planted here would hang root, a device node would be opened (IT-DS-twin-RR3).
    [[ "$(stat -c '%F' -- "${p}" 2>/dev/null)" == regular*file ]] || die "${label} '${p}' is not a regular file ($(stat -c '%F' -- "${p}" 2>/dev/null)); refusing to open it as root."
    read -r uid nlink size < <(stat -c '%u %h %s' -- "${p}")
    [[ "${nlink}" == 1 ]] || die "${label} '${p}' has ${nlink} hard links; refusing it (a hard link can alias a root-only file)."
    (( size <= 65536 )) || die "${label} '${p}' is larger than 64 KiB; not a key file."
    if [[ -n "${APP_DIR:-}" ]] && _rivetit_is_root; then owner_uid="$(id -u -- "$(rivetit_web_user "${APP_DIR}")" 2>/dev/null || true)"
    elif [[ -n "${APP_DIR:-}" && -f "${APP_DIR}/config.php" ]]; then owner_uid="$(stat -c '%u' -- "${APP_DIR}/config.php")"; fi
    for u in 0 "${owner_uid}" "${SUDO_UID:-}" "${EUID}"; do
        [[ -n "${u}" && "${uid}" == "${u}" ]] && { ok=1; break; }
    done
    [[ "${ok}" -eq 1 ]] || die "${label} '${p}' is owned by uid ${uid}, which is neither root, the application's owner nor the invoking user."
}

# install_key_file(src, dest): validates the key file with the app's own loader (no key material is printed), keeps any file already at dest as
# <dest>.pre-restore-<ts>, and installs it 0640 (root:www-data when run as root and the group exists).
install_key_file() {
    local src="$1" dest="$2"
    rivetit_check_key_file "${src}" "--key-file"
    local kids
    # The app's vendor/ autoloader is application code: it runs as the web user, never root (IT-DS-28); the key file goes in on stdin.
    kids="$(as_app_user "${APP_DIR}" php -r 'require $argv[1] . "/vendor/autoload.php"; try { $r = RivetCore\Crypto\KeyFile::ringFromJson((string) stream_get_contents(STDIN)); echo implode(",", $r->kids()), " active=", $r->activeKid(); } catch (Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(1); }' -- "${APP_DIR}" < <(rivetit_safe_read_file "${src}" 65536))" \
        || die "${src} is not a usable key file."
    if [[ -f "${dest}" ]] && ! cmp -s "${src}" "${dest}"; then
        local keep="${dest}.pre-restore-$(date +%Y%m%d%H%M%S)"
        cp -p "${dest}" "${keep}" && warn "A different key file was already at ${dest}; kept as ${keep}."
    fi
    install -d -m 0750 "$(dirname "${dest}")" || die "Cannot create $(dirname "${dest}")."
    if [[ "$(id -u)" -eq 0 ]] && getent group www-data >/dev/null 2>&1; then
        install -m 0640 -o root -g www-data "${src}" "${dest}"
    else
        install -m 0640 "${src}" "${dest}"
    fi
    success "Key file installed at ${dest} (keys: ${kids})."
}

# load_settings_key_file(path, [fingerprint]): reads the original config_settings_enc_key from `path`
# (the last line that is not a # comment; backup.sh writes <archive>.settings-key this way) into
# MANIFEST_SETTINGS_ENC_KEY. When the manifest gave a fingerprint, the key must match it or this dies:
# applying the wrong key would make every stored secret unreadable.
load_settings_key_file() {
    local path="$1" want_fp="${2:-}"
    rivetit_check_key_file "${path}" "--settings-key-file"
    local perm
    perm="$(stat -c '%a' "${path}")"
    if [[ "${perm}" =~ [0-7][0-7][1-7]$ || "${perm}" =~ [0-7][1-7][0-7]$ ]]; then
        warn "${path} has permissions ${perm}; it holds a secret and should be 600."
    fi
    local key
    key="$(rivetit_safe_read_file "${path}" 65536 | grep -v '^[[:space:]]*#' | grep -v '^[[:space:]]*$' | tail -n 1 | tr -d '[:space:]')" \
        || die "${path} could not be read safely (it must stay a plain regular file while it is read)."
    [[ "${key}" =~ ^[[:xdigit:]]{32,128}$ ]] || die "${path} does not contain a hex settings-encryption key."
    if [[ -n "${want_fp}" ]]; then
        local got_fp
        got_fp="$(RIVETIT_KEY_IN="${key}" php -r 'echo substr(hash("sha256", "rivetit-settings-key-fingerprint|v1|" . getenv("RIVETIT_KEY_IN")), 0, 16);')"
        [[ "${got_fp}" == "${want_fp}" ]] || die "The key in ${path} (fingerprint ${got_fp}) does not match this backup (fingerprint ${want_fp}). Refusing to apply it."
    fi
    MANIFEST_SETTINGS_ENC_KEY="${key}"
    success "Settings-encryption key read from ${path}$( [[ -n "${want_fp}" ]] && printf ' (fingerprint matches the backup)' ) - will apply it to config.php after import."
}

# rivetit_sync_uploads SRC_DIR APP_DIR (IT-DS-twin-RR4): replace APP_DIR/uploads with SRC_DIR's contents (SRC_DIR is moved, not copied).
# APP_DIR belongs to the web user, so anything under uploads/ can change while the restore runs: root does no work there. The copy, and every
# look into the folder afterwards, run AS the web user, which can then reach nothing it could not reach on its own. A linked uploads/ is not
# used at all (rivetit_uploads_link_problem): use a bind mount for another disk.
rivetit_sync_uploads_user() {   # APP_DIR: the account uploads/ belongs to
    if _rivetit_is_root; then rivetit_web_user "$1"; else id -un; fi
}

# rivetit_uploads_link_problem APP_DIR: why uploads/ cannot be used because it is a link; prints nothing otherwise. The link is never resolved.
rivetit_uploads_link_problem() {
    [[ -L "$1/uploads" ]] || return 0
    echo "$1/uploads is a link. The restore and backup scripts do not work through a link: to keep uploads on another disk, mount it there with a bind mount instead (deploy/README.md, \"Uploads on another disk\")"
}

# rivetit_printable NAME: NAME as it can be shown on a terminal: with control or non-ASCII bytes, in the shell's quoted form.
rivetit_printable() {
    local LC_ALL=C
    if [[ "$1" == *[![:print:]]* ]]; then printf '%q' "$1"; else printf '%s' "$1"; fi
}

# rivetit_uploads_owner_problem APP_DIR: why the old content of uploads/ could not be replaced; prints nothing when it can. A file of another
# account does not matter (it is removed from a folder of the web user's and written again); a FOLDER of another account does, and so does
# anything marked immutable or append-only. Looked at as the web user, before anything changes.
rivetit_uploads_owner_problem() {
    local up="$1/uploads" user other way
    [[ -d "${up}" && ! -L "${up}" ]] || return 0
    user="$(rivetit_sync_uploads_user "$1")" || exit 1
    way='rename the uploads folder and create a new one (deploy/README.md, "When uploads cannot be replaced")'
    other="$(as_app_user "$1" find -P "${up}" -type d '!' -user "${user}" -print -quit 2>/dev/null || true)"
    if [[ -n "${other}" ]]; then
        echo "$(rivetit_printable "${other}") is a folder of another account, so the web server account ${user} cannot replace what is in it: ${way}"
        return 0
    fi
    other="$(as_app_user "$1" find -P "${up}" '(' -type d '(' '!' -readable -o '!' -executable ')' -o -type f '!' -readable ')' -print -quit 2>/dev/null || true)"
    if [[ -n "${other}" ]]; then
        echo "$(rivetit_printable "${other}") cannot be read by the web server account ${user}: give it back to that account (owner and read permission), or ${way}"
        return 0
    fi
    command -v lsattr >/dev/null 2>&1 || return 0
    other="$(as_app_user "$1" lsattr -R -a "${up}" 2>/dev/null | awk '$1 ~ /^[-A-Za-z]+$/ && $1 ~ /[ia]/ { sub(/^[^ ]+ +/, ""); if ($0 !~ /\/\.\.$/) { print; exit } }' || true)"
    [[ -z "${other}" ]] || echo "$(rivetit_printable "${other}") is marked immutable or append-only (lsattr shows it), so it cannot be replaced: clear that mark, or ${way}"
}

# rivetit_guards_now APP_DIR: the guard files (index.php, .htaccess) go in before the files are copied, and again when the copy stops.
rivetit_guards_now() {
    ( rivetit_write_upload_guards "$1" "${RIVETIT_WORK_DIR:-/nonexistent}" ) \
        || warn "The guard files in $1/uploads could not be written. Do not open the site until a restore has finished."
}

rivetit_sync_uploads() {
    local src="$1" app="$2" up why hold stage wu="" wg="" removed=0 copied=0
    up="${app}/uploads"
    why="$(rivetit_uploads_link_problem "${app}")" || exit 1
    [[ -z "${why}" ]] || die "Refusing to restore uploads: ${why}."
    [[ ! -e "${up}" || -d "${up}" ]] || die "Refusing to restore uploads: ${up} is not a directory."
    if _rivetit_is_root; then wu="$(rivetit_web_user "${app}")" || exit 1; wg="$(id -gn -- "${wu}")"; fi
    if [[ ! -e "${up}" ]] && ! as_app_user "${app}" mkdir -- "${up}" 2>/dev/null; then
        { mkdir -- "${up}" && { [[ -z "${wu}" ]] || chown -h -- "${wu}:${wg}" "${up}"; }; } || die "Cannot create ${up}."
    fi
    why="$(rivetit_uploads_owner_problem "${app}")" || exit 1
    [[ -z "${why}" ]] || die "Refusing to restore uploads: ${why}."
    # the web user reads its copy from a folder only it and root can reach, under one of root's (nothing else can be put in its place)
    hold="$(mktemp -d)"; register_tmpfile "${hold}"
    stage="${hold}/stage"; mkdir -- "${stage}" || die "Cannot stage the backup's uploads."
    mv -- "${src}" "${stage}/uploads" || die "Cannot stage the backup's uploads."
    if [[ -n "${wu}" ]]; then
        { chown -R -h -- "${wu}:${wg}" "${stage}" && chgrp -- "${wg}" "${hold}" && chmod 710 "${hold}"; } || die "Cannot hand the staged uploads to ${wu}."
    fi
    info "Restoring uploads into ${up}${wu:+ as ${wu}}: the old content is removed, then the backup's files are copied..."
    as_app_user "${app}" find -P "${up}/" -type d -user "${wu:-$(id -un)}" -exec chmod u+rwx {} + 2>/dev/null || true
    # The guard files go in first, and the delete leaves the .htaccess of uploads/ and at the top of each private folder in place (they cover
    # everything below), so none of those is ever missing. Every other folder is emptied and removed: nothing is left in the way of the copy.
    rivetit_guards_now "${app}"
    as_app_user "${app}" sh -c 'cd -P -- "$1" || exit 1
        find -P . -mindepth 1 ! -type d ! \( -type f \( -path ./.htaccess -o -path ./kb/.htaccess -o -path ./training/.htaccess -o -path ./task_attachments/.htaccess \) \) -delete || exit 1
        find -P . -mindepth 1 -depth -type d -empty -delete' sh "${up}" || removed=$?
    # D770/F660 = the 750/640 base plus the group write install.sh gives uploads/
    as_app_user "${app}" rsync -rlptD --safe-links --no-owner --no-group --chmod=D770,F660 "${stage}/uploads/" "${up}/" || copied=$?
    # back to root before anything is cleaned up
    [[ -z "${wu}" ]] || chown -R -h -- root:root "${hold}" || warn "Could not take back ${hold}."
    if [[ "${removed}" -ne 0 || "${copied}" -ne 0 ]]; then
        rivetit_guards_now "${app}"
        die "The files in ${up} were NOT restored completely: the old content is removed before the copy, so ${up} now holds only part of the backup's files. The database and the keys are in place. Fix the cause shown above (for example free disk space), then run this restore again with the same backup. The safety backup taken at the start of this run (unless it was switched off) holds the files as they were."
    fi
    # a link found now was put there during the restore, or came with the backup: say so rather than carry on
    if [[ -n "$(as_app_user "${app}" find -P "${up}/" -type l -print -quit 2>/dev/null)" ]]; then
        rivetit_guards_now "${app}"
        die "A symlink exists inside ${up} after the restore (planted during it, or present in the backup); refusing to continue. Inspect ${up} before using the instance."
    fi
    # Back-fill the index.php guard into every restored upload folder (IT-RT3-PANEL-GUARD); never fatal.
    if [[ -f "${app}/scripts/guard_upload_folders.php" ]] && command -v php >/dev/null 2>&1; then
        as_app_user "${app}" php "${app}/scripts/guard_upload_folders.php" >/dev/null 2>&1 || warn "guard_upload_folders.php failed; run it manually."
    fi
    success "uploads/ restored."
}

# ---------------------------------------------------------------------------
# Restore helpers shared by restore.sh and restore_admin_zip.sh (lib/sql_restore.php, lib/upload_guard.php)
# ---------------------------------------------------------------------------

# rivetit_work_dir: a root-only folder (RIVETIT_WORK_DIR) for everything a restore generates. Nothing from an archive is unpacked into it.
RIVETIT_WORK_DIR=""
rivetit_work_dir() {
    [[ -z "${RIVETIT_WORK_DIR}" ]] || return 0
    RIVETIT_WORK_DIR="$(mktemp -d)"
    chmod 700 "${RIVETIT_WORK_DIR}"
    register_tmpfile "${RIVETIT_WORK_DIR}"
}

# rivetit_check_archive TARGZ: a deploy/backup.sh archive holds only plain files and folders, under the names backup.sh gives them. Call
# BEFORE unpacking; stops otherwise.
rivetit_check_archive() {
    local names types why
    names="$(tar --quoting-style=escape -tzf "$1")" && types="$(tar --quoting-style=escape -tvzf "$1" | cut -c1)" \
        || die "Cannot read the list of files in the backup archive. Nothing was changed."
    why="$(paste -d ' ' <(printf '%s\n' "${types}") <(printf '%s\n' "${names}") | awk '
        { type = substr($0, 1, 1); name = substr($0, 3); sub(/^\.\//, "", name); inner = "/" name "/" }
        # "h" is a hard link: inside uploads/ it restores as a copy (tar cannot point it outside the unpacked files)
        type != "-" && type != "d" && !(type == "h" && name ~ /^uploads\/./) { print "\"" name "\" is not a plain file or folder"; exit }
        substr(name, 1, 1) == "/" || index(inner, "/../") { print "\"" name "\" is not a path inside the archive"; exit }
        name ~ /^uploads\/./ || (type == "d" && (name == "" || name == "uploads" || name == "uploads/")) { next }
        type == "-" && (name ~ /^[^\/]+\.sql$/ || name == "backup-manifest.json" || name == "table-snapshot.json" || name ~ /^rmm-postgres[A-Za-z0-9._-]*\.dump$/) { next }
        { print "\"" name "\" is not something a backup holds"; exit }')"
    [[ -z "${why}" ]] || die "This archive did not pass the restore input checks: ${why}. Nothing was changed. (A link inside uploads/ also stops a restore: unpack the archive by hand, remove it, and pack it again.)"
}

# rivetit_refuse_system_database DB: the server's own databases are never a restore target.
rivetit_refuse_system_database() {
    case "${1,,}" in
        mysql|sys|information_schema|performance_schema) die "'$1' is a database of the server itself, never a restore target. Check \$database in config.php. Nothing was changed." ;;
    esac
}

# rivetit_require_postgres_restore: what restoring the RMM PostgreSQL store needs, checked BEFORE anything is changed.
rivetit_require_postgres_restore() {
    ( rivetit_rmm_script rmm-postgres-restore.sh ) >/dev/null 2>&1 \
        || die "This backup holds the RMM PostgreSQL store, and the root-owned restore script for it is not installed. Nothing was changed. As root, run: ${SCRIPT_DIR}/install-trusted-tooling.sh --rmm-from-ref=<RivetCore commit of this release> (the commit id from the RivetCore release page), then run the restore again."
    command_exists pg_restore || die "This backup holds the RMM PostgreSQL store, and pg_restore is not installed (apt-get install postgresql-client). Nothing was changed."
}

# rivetit_restore_postgres DUMP: after the control database (which holds the connection) is imported and the settings key is in place.
rivetit_restore_postgres() {
    local dump_file="$1"
    announce "This backup includes an RMM PostgreSQL dump ($(basename "${dump_file}")). Restoring it into the RMM PostgreSQL store."
    local env_lines
    if ! env_lines="$(as_app_user "${APP_DIR}" php "${SCRIPT_DIR}/lib/pg_dump_env.php" "${APP_DIR}")"; then
        die "Could not read the RMM PostgreSQL connection from the restored control database (pg_dump_env.php failed); see its stderr above. The control database was restored; PostgreSQL was not."
    fi
    if [[ -z "${env_lines}" ]]; then
        die "The manifest says this backup includes a PostgreSQL dump, but the restored control database's data store setting is not 'postgres'. Investigate before trusting this restore (the setting may have changed between the backup and this archive, or the restore target is wrong)."
    fi
    # Root runs the root-owned copy of the restore script with values from the web user's helper, validated (no eval, no path from the app).
    local pgscript
    pgscript="$(rivetit_rmm_script rmm-postgres-restore.sh)" || die "No trusted rmm-postgres-restore.sh; the control database was restored, PostgreSQL was not."
    info "Restoring into the RMM PostgreSQL store (RMM_PG_RESTORE_CLEAN=1: the target schema is dropped first, same as the control database import replacing its tables)..."
    ( export RMM_PG_RESTORE_CLEAN=1; rivetit_pg_with_env "${env_lines}" bash "${pgscript}" < "${dump_file}" )
    local rc=$?
    [[ ${rc} -eq 0 ]] || die "rmm-postgres-restore.sh failed (exit ${rc}, see above). The control database has already been imported; PostgreSQL may now be partially restored. Fix the cause and run the restore again, or restore PostgreSQL by hand from ${dump_file}."
    success "RMM PostgreSQL store restored."

    info "Reconciling the control database against the restored PostgreSQL store (read-only)..."
    if ! as_app_user "${APP_DIR}" php "${APP_DIR}/vendor/rivet/rivet-core/scripts/rmm-store-verify.php" --bootstrap="${APP_DIR}/includes/rmm_store_cli_bootstrap.php"; then
        warn "rmm-store-verify.php reported findings (see above) or could not run - review them before trusting the RMM history (orphan rows, ledger drift and a hot store older/newer than the control database are all explained in docs/rmm/POSTGRES.md section 8.6). This does NOT fail the restore: both databases are already restored."
    fi
}

# rivetit_prepare_dump DUMP WORKDIR: MariaDB and MySQL write DEFINER=`user`@`host` into views, triggers, routines and events; on a new server that
# account does not exist, and keeping another account's definer needs SET USER. Writes WORKDIR/restore.prepared (those headers, never data, now
# name CURRENT_USER) and WORKDIR/restore.inventory.json (what the dump creates). The prepared file is what gets checked and imported.
rivetit_prepare_dump() {
    info "Reading $(basename "$1")..."
    php -d memory_limit=1G "${_COMMON_LIB_DIR}/sql_restore.php" prepare "$1" "$2/restore.prepared" "$2/restore.inventory.json" \
        || die "Could not read the database dump (see above). Nothing was changed: the database and uploads/ are as they were."
}

# rivetit_check_objects DEFAULTS_FILE DB WORKDIR SNAPSHOT: what the backup lists (the dump's CREATE statements and, when it has one, its table
# snapshot) and DB does not have. Prints it; non-zero when anything is missing or the check cannot run.
rivetit_check_objects() {
    local actual
    actual="$(php "${_COMMON_LIB_DIR}/sql_restore.php" query objects | mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" -N -r "$2")" \
        || return 1
    php "${_COMMON_LIB_DIR}/sql_restore.php" check "$3/restore.inventory.json" "--snapshot=$4" <<< "${actual}"
}

# rivetit_require_app_grants DEFAULTS_FILE DB: the instance's database account must hold on its own database what deploy/install.sh grants.
# Nothing is granted here: the command to run is printed and the restore stops. Call after every other check, before anything changes.
rivetit_require_app_grants() {
    local defaults_file="$1" db="$2" grants account sql
    grants="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -r -e "SHOW GRANTS")" \
        && account="$(mysql --defaults-file="${defaults_file}" "${MYSQL_SANDBOX_ARGS[@]}" -N -r -e "SELECT CURRENT_USER()")" \
        && sql="$(php "${_COMMON_LIB_DIR}/sql_restore.php" grant-sql "${db}" "${account}" <<< "${grants}")" \
        || die "Could not check the database account's privileges on '${db}'. Nothing was changed."
    [[ -n "${sql}" ]] || return 0
    [[ "${account}${db}" != *[\'\\]* ]] || die "Database account '${account}' lacks privileges on '${db}'. Grant what deploy/install.sh grants, then run the restore again. Nothing was changed."
    die "Database account '${account}' lacks privileges on '${db}' that this release needs. Nothing was changed. On the database server, run:
  sudo mysql -e '${sql}'
then run the restore again."
}

# rivetit_prepare_uploads DIR WORKDIR: decides, on the unpacked private copy and before anything is changed, which uploads are restored (by name
# only). Files that could run are set aside; rivetit_publish_quarantine keeps them next to the restore log (${LOG_FILE}) once the restore goes
# ahead. Guard files from the archive are not used. Sets RIVETIT_SKIPPED_UPLOADS; the known guards go to WORKDIR/upload-guards.json.
RIVETIT_SKIPPED_UPLOADS=""
RIVETIT_QUARANTINE_DIR=""
rivetit_prepare_uploads() {
    [[ -d "$1" && ! -L "$1" ]] || die "uploads in the backup is not a directory. Nothing was changed."
    RIVETIT_QUARANTINE_DIR="${LOG_FILE%.log}-quarantine/$(date -u +%Y%m%dT%H%M%SZ)-$$"
    RIVETIT_SKIPPED_UPLOADS="$(php "${_COMMON_LIB_DIR}/upload_guard.php" sanitize "$1" "$2/upload-guards.json" "$2/quarantine")" \
        || die "Could not check the uploads in the backup (see above). Nothing was changed: the database and uploads/ are as they were."
}

rivetit_publish_quarantine() {
    [[ -d "$1/quarantine" ]] || return 0
    ( umask 077; mkdir -p -- "$(dirname "${RIVETIT_QUARANTINE_DIR}")" && cp -a -- "$1/quarantine" "${RIVETIT_QUARANTINE_DIR}" ) \
        || die "Could not write the quarantine folder ${RIVETIT_QUARANTINE_DIR}. The database and uploads/ are as they were."
    rivetit_report_skipped_uploads
}

# rivetit_prepare_upload_tool APP_DIR: the guard files are written by a copy of the tooling the web user can read (the script may run from a
# folder it cannot, such as a clone under /root). Checked, with the destination, BEFORE anything is replaced.
RIVETIT_UPLOAD_TOOL_DIR=""
rivetit_prepare_upload_tool() {
    local dest="$1/uploads" probe
    local why
    why="$(rivetit_uploads_link_problem "$1")" || exit 1
    [[ -z "${why}" ]] || die "Nothing was changed: ${why}."
    why="$(rivetit_uploads_owner_problem "$1")" || exit 1
    [[ -z "${why}" ]] || die "Nothing was changed: ${why}."
    RIVETIT_UPLOAD_TOOL_DIR="$(mktemp -d)"; register_tmpfile "${RIVETIT_UPLOAD_TOOL_DIR}"; chmod 755 "${RIVETIT_UPLOAD_TOOL_DIR}"
    install -m 0644 "${_COMMON_LIB_DIR}/upload_guard.php" "${_COMMON_LIB_DIR}/uploads.htaccess" "${RIVETIT_UPLOAD_TOOL_DIR}/"
    probe="${dest}"; [[ -d "${probe}" ]] || probe="$1"
    ( as_app_user "$1" php "${RIVETIT_UPLOAD_TOOL_DIR}/upload_guard.php" columns-query > /dev/null && as_app_user "$1" test -w "${probe}" ) \
        || die "The web user cannot write the upload guard files into ${dest} (it must be able to write there and to read a temporary folder under ${TMPDIR:-/tmp}). Nothing was changed."
    rivetit_keep_old_htaccess "$1"
}

# rivetit_keep_old_htaccess APP_DIR: an uploads/.htaccess that differs from the shipped one is replaced by a command-line restore, so a copy is
# kept beside the restore log first (root only, never inside the web folder). Called before anything is changed.
RIVETIT_KEPT_HTACCESS=""
rivetit_keep_old_htaccess() {
    local file="$1/uploads/.htaccess" dir
    [[ -f "${file}" && ! -L "${file}" && -n "${LOG_FILE:-}" ]] || return 0
    dir="${LOG_FILE%.log}-kept/$(date -u +%Y%m%dT%H%M%SZ)-$$"
    ( umask 077; mkdir -p -- "${dir}" && as_app_user "$1" timeout 10 head -c 1048576 -- "${file}" > "${dir}/uploads.htaccess" ) \
        || die "Cannot keep a copy of ${file} in ${dir}. Nothing was changed."
    if cmp -s -- "${dir}/uploads.htaccess" "${_COMMON_LIB_DIR}/uploads.htaccess"; then
        rm -f -- "${dir}/uploads.htaccess"; rmdir -- "${dir}" 2>/dev/null || true
        return 0
    fi
    RIVETIT_KEPT_HTACCESS="${dir}/uploads.htaccess"
}

rivetit_report_kept_htaccess() {   # APP_DIR
    [[ -n "${RIVETIT_KEPT_HTACCESS}" ]] || return 0
    ! as_app_user "$1" timeout 10 cat -- "$1/uploads/.htaccess" 2>/dev/null | cmp -s - "${RIVETIT_KEPT_HTACCESS}" || return 0
    warn "Your customised $1/uploads/.htaccess was replaced by the shipped one. The previous file is kept at ${RIVETIT_KEPT_HTACCESS}: compare the two and put your changes back."
}

rivetit_report_skipped_uploads() {
    [[ -n "${RIVETIT_SKIPPED_UPLOADS}" ]] || return 0
    local name reason
    warn "Not put back into uploads/, kept in ${RIVETIT_QUARANTINE_DIR} (same relative paths):"
    while IFS=$'\t' read -r name reason; do
        warn "  ${name} (${reason})"
    done <<< "${RIVETIT_SKIPPED_UPLOADS}"
}

# rivetit_report_quarantine_records DEFAULTS_FILE DB: which records point at the quarantined files (best effort, after the import).
rivetit_report_quarantine_records() {
    [[ -n "${RIVETIT_SKIPPED_UPLOADS}" && -d "${RIVETIT_QUARANTINE_DIR}" ]] || return 0
    local columns sql name record
    columns="$(php "${_COMMON_LIB_DIR}/upload_guard.php" columns-query | mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" -N -r "$2")" || return 0
    sql="$(php "${_COMMON_LIB_DIR}/upload_guard.php" records-query "${RIVETIT_QUARANTINE_DIR}" <<< "${columns}")" || return 0
    mysql --defaults-file="$1" "${MYSQL_SANDBOX_ARGS[@]}" -N -r "$2" <<< "${sql}" | while IFS=$'\t' read -r name record; do
        warn "  quarantined ${name//[^[:print:]]/?} belongs to ${record}"
    done || true
}

# rivetit_write_upload_guards APP_DIR WORKDIR: the guard files (index.php, .htaccess), written by the tooling as the web user after the copy.
rivetit_write_upload_guards() {
    local stage
    [[ -n "${RIVETIT_UPLOAD_TOOL_DIR}" ]] || rivetit_prepare_upload_tool "$1"
    stage="$(mktemp -d)"; register_tmpfile "${stage}"; chmod 755 "${stage}"
    if [[ -f "$2/upload-guards.json" ]]; then install -m 644 "$2/upload-guards.json" "${stage}/guards.json"; fi
    as_app_user "$1" php "${RIVETIT_UPLOAD_TOOL_DIR}/upload_guard.php" guards "$1/uploads" "${stage}/guards.json" \
        || die "uploads/ was copied but its guard files could not be written. Fix the cause and run the restore again before using the site."
}

# apply_settings_enc_key(config_file, key): rewrites config.php's
# $config_settings_enc_key line in place to `key` (typically
# MANIFEST_SETTINGS_ENC_KEY from read_manifest_dir above), so every secret
# column the just-imported dump contains keeps decrypting correctly under
# the instance's new config.php. A no-op when `key` is empty (the caller's
# manifest read found nothing — the warning was already printed there).
# setup_cli.php always emits this exact `$config_settings_enc_key = '...';`
# line (single-quoted hex string, no embedded quotes/backslashes possible —
# it's bin2hex output) whether config.php was just generated fresh by
# --config-only or is this instance's original one, so a plain sed
# substitution is safe here without needing config.php's own PHP parser.
apply_settings_enc_key() {
    local config_file="$1" key="$2" app
    local -a writer=()
    if [[ -z "${key}" ]]; then
        return 0
    fi

    # (IT-DS-twin-RR4) root rewrites this file in a directory the web user owns: never through a symlink or an aliased hard link.
    [[ ! -L "${config_file}" && -f "${config_file}" ]] || die "Refusing to rewrite ${config_file}: it is a symlink or not a regular file (root will not follow it)."
    [[ "$(stat -c '%h' -- "${config_file}")" == "1" ]] || die "Refusing to rewrite ${config_file}: it has more than one hard link."
    # Where the web user can write the folder (a standard install), it does the reading and the rewrite: names there can change at any moment.
    app="$(dirname -- "${config_file}")"
    if as_app_user "${app}" test -w "${app}"; then
        writer=(as_app_user "${app}")
        "${writer[@]}" test -r "${config_file}" || die "The web server account cannot read ${config_file}. Give it back to that account, then run the restore again."
    fi
    if ! "${writer[@]}" grep -q '^\$config_settings_enc_key = ' "${config_file}"; then
        warn "${config_file} has no \$config_settings_enc_key line to replace; leaving it untouched. This instance's config.php may predate that setting — investigate before trusting restored SMTP/IMAP/RMM/webhook secrets."
        return 0
    fi

    # Defence in depth (callers validate too): the key becomes PHP source, so it must be plain hex. IT-WEB-4.
    if [[ ! "${key}" =~ ^[[:xdigit:]]{32,128}$ ]]; then
        warn "Refusing to write a settings-encryption key that is not a hex string into ${config_file}; leaving it untouched."
        return 0
    fi

    info "Applying the backup's settings-encryption key to ${config_file}..."
    # the script and the key go over stdin, never on a command line. The new file holds the same secrets as config.php: it is written beside it
    # as .config.php.XXXXXXXX (a dot name, refused by the web rules), private (0600) until it gets config.php's owner, group and mode just before
    # the rename, and removed on exit, INT, TERM and HUP (update.sh clears one that a kill left).
    printf '%s\n' "s/^\\\$config_settings_enc_key = '.*';\$/\\\$config_settings_enc_key = '${key}';/" | "${writer[@]}" bash -c '
        set -e
        umask 077
        tmp=""
        # Stopped as root, this shell is signalled twice (the group, then runuser), and the second must not cut the removal short. So every
        # trap first ignores further signals and removes the copy itself. PIPE is ignored: the log pipe dies with the same signal.
        drop() { trap "" HUP INT TERM; [[ -z "${tmp}" ]] || rm -f -- "${tmp}"; }
        trap "" PIPE
        trap drop EXIT
        trap "drop; exit 129" HUP
        trap "drop; exit 130" INT
        trap "drop; exit 143" TERM
        tmp="$(mktemp "$(dirname -- "$1")/.config.php.XXXXXXXX")"
        sed -f - -- "$1" > "${tmp}"
        # as sed -i did: the owner and group where the writer may set them, else the group, else its own
        chown --reference="$1" -- "${tmp}" 2>/dev/null || chgrp --reference="$1" -- "${tmp}" 2>/dev/null || true
        chmod --reference="$1" -- "${tmp}"
        mv -fT -- "${tmp}" "$1"
    ' _ "${config_file}" \
        || die "Could not write the settings-encryption key into ${config_file}."
    printf '%s\n' "${key}" | "${writer[@]}" grep -qF -f - -- "${config_file}" || die "The settings-encryption key is not in ${config_file} after the rewrite."
    success "config_settings_enc_key restored from the backup's manifest — SMTP/IMAP passwords, RMM/webhook secrets, and the wrapped vault master key should now decrypt normally."
}

# ---------------------------------------------------------------------------
# Misc
# ---------------------------------------------------------------------------

# backup_if_exists(path): if `path` already exists, copy it aside to
# path.bak-<timestamp> before a caller overwrites it. Keeps re-running an
# install/update idempotent-but-non-destructive of local edits, per this
# tooling's general rule of never silently clobbering an existing file.
backup_if_exists() {
    local target="$1"
    if [[ -e "${target}" ]]; then
        local backup
        backup="${target}.bak-$(date +%Y%m%d%H%M%S)"
        cp -a "${target}" "${backup}"
        warn "Existing file backed up: ${target} -> ${backup}"
    fi
}

# detect_ssh_port(): best-effort read of the configured sshd port from
# /etc/ssh/sshd_config AND /etc/ssh/sshd_config.d/*.conf (Ubuntu 24.04's
# default layout drops a machine-generated port override into the latter,
# not the former — checking only sshd_config misses it), falling back to
# the IANA default (22) when no directive is found or nothing is readable.
# Used before any `ufw enable` so the firewall never locks out the very
# session running the installer.
detect_ssh_port() {
    local port=""
    port="$( { [[ -f /etc/ssh/sshd_config ]] && grep -E '^[[:space:]]*Port[[:space:]]+[0-9]+' /etc/ssh/sshd_config;
               compgen -G '/etc/ssh/sshd_config.d/*.conf' >/dev/null && grep -hE '^[[:space:]]*Port[[:space:]]+[0-9]+' /etc/ssh/sshd_config.d/*.conf; } \
             2>/dev/null | awk '{print $2; exit}' || true )"
    printf '%s' "${port:-22}"
}

# ---------------------------------------------------------------------------
# Temp-file cleanup (secrets)
# ---------------------------------------------------------------------------
# Any script that writes a secret to a temp file (a generated DB password, a
# `mysql --defaults-extra-file`) OR extracts one into a temp directory (e.g.
# a decrypted backup archive) should register it here with
# register_tmpfile() rather than rolling its own trap. This is the ONE EXIT
# trap for the whole process — bash keeps only a single handler per signal,
# so a script that later called `trap ... EXIT` again would silently replace
# this one and skip secret cleanup. Add cleanup work by calling
# register_tmpfile(), never by setting a second EXIT trap.
declare -a _ITFLOW_TMPFILES=()

register_tmpfile() {
    _ITFLOW_TMPFILES+=("$1")
}

# register_exit_hook <function>: run <function> <exit-code> from the same single EXIT trap, before temp files are shredded. Used by
# backup.sh to report a failed run (die() exits through here). Hooks must not fail the script: errors are ignored.
declare -a _ITFLOW_EXIT_HOOKS=()
register_exit_hook() {
    _ITFLOW_EXIT_HOOKS+=("$1")
}

_cleanup_tmpfiles() {
    local _rc=$? h f
    set +e   # IT-RT18: every step is best effort; one failing find/shred must not strand the rest of the secret temp files
    for h in "${_ITFLOW_EXIT_HOOKS[@]:-}"; do
        [[ -n "${h}" ]] && { "${h}" "${_rc}" || true; }
    done
    for f in "${_ITFLOW_TMPFILES[@]:-}"; do
        [[ -n "${f}" && -e "${f}" ]] || continue
        if [[ -d "${f}" ]]; then
            # A registered directory (e.g. restore.sh's decrypted-archive extraction dir) may hold sensitive files of its own: shred each one
            # before removing the tree. IT-RT18: only inside what WE own. A subtree owned by another user (the restore drill hands WORK/unpacked
            # to the web user) is pruned: shred follows intermediate symlinks, so shredding by path inside a tree someone else controls lets them
            # aim root's shred at any file. That subtree is shredded as its owner by the script that handed it over, then removed by rm -rf
            # (which never follows a symlink) with --one-file-system.
            find -P "${f}" -xdev \( -type d ! -user "$(id -u)" -prune \) -o \( -type f -user "$(id -u)" -exec shred -u {} + \) 2>/dev/null || true
            rm -rf --one-file-system -- "${f}" || true
        else
            shred -u "${f}" 2>/dev/null || rm -f "${f}"
        fi
    done
}
# Put between `sudo -u <owner>` / `runuser -u <owner> --` and the command for every git, composer and update_cli call run as the owner.
# On Ubuntu, classic sudo gives an account with a same-named group umask 002, and what git or composer then writes is group-writable.
# It has to be set inside the child: the account switch sets the umask anew.
RIVETIT_UMASK=(sh -c 'umask 022; exec "$@"' sh)

# The parts of .git that hold code or settings: update.sh checks them for a privileged owner, and the installer's report says the same.
# What the tools load from outside deploy/ (apply-web-routes.sh): copied to <dest>/src/Ops in every way the tools get installed.
RIVETIT_TOOL_SOURCES=(src/Ops/NginxConf.php src/Ops/WebRoutes.php src/Ops/WebRoutesConverter.php)
RIVETIT_GIT_CODE_PARTS=(.git/objects .git/refs .git/HEAD .git/hooks .git/info)

# rivetit_group_write_shared OWNER: reads NUL-separated paths that have the group write bit; prints the first one where that bit lets
# someone other than OWNER (or root) write (lib/group_write_shared.py says when), and nothing when none does.
rivetit_group_write_shared() {
    local lib; lib="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/group_write_shared.py"
    python3 -I "${lib}" "$1" || echo "(group membership could not be checked)"
}

# rivetit_unlocked CMD...: every switch to another account goes through this. The command gets no handle on the tools' locks: a process
# it leaves behind could otherwise hold one and block every later backup, restore and update.
rivetit_unlocked() {
    ( rivetit_close_locks
      "$@" )
}

# rivetit_close_locks: closes this shell's handles on the tools' locks. Only in a subshell: the caller's own locks must stay held.
rivetit_close_locks() {
    local _f _n
    for _f in /proc/"${BASHPID}"/fd/*; do
        case "$(readlink -- "${_f}" 2>/dev/null)" in
            */tools.lock|*/refresh.lock) _n="${_f##*/}"; exec {_n}<&- ;;
        esac
    done
}

# ignore_git_filemode APP_DIR [OWNER]: install.sh's set_file_permissions rewrites every file to 640/750, which git sees as
# mode changes on the tracked executables (cron/*.php, scripts/*.php, deploy/*.sh). A later `git pull` that touches any of
# them aborts with "Your local changes would be overwritten", leaving the instance un-updatable. Mode bits are not content,
# so tell this checkout to ignore them. Idempotent, never fatal.
ignore_git_filemode() {
    local app="${1:?app dir}" owner="${2:-}"
    [[ -d "${app}/.git" ]] || return 0
    local -a g=(git -c core.hooksPath=/dev/null -c core.fsmonitor=false -c protocol.ext.allow=never -C "${app}")
    [[ -n "${owner}" ]] && g=(sudo -u "${owner}" "${RIVETIT_UMASK[@]}" git -c core.hooksPath=/dev/null -c core.fsmonitor=false -c protocol.ext.allow=never -C "${app}")
    [[ "$("${g[@]}" config --get core.fileMode 2>/dev/null || true)" == "false" ]] && return 0
    "${g[@]}" config core.fileMode false || warn "Could not set core.fileMode=false in ${app}; a later update may be blocked by file-mode differences."
}

trap _cleanup_tmpfiles EXIT

# ---------------------------------------------------------------------------
# RivetIT's own Redis instance
# ---------------------------------------------------------------------------
# ensure_rivetit_redis <templates_dir> [port]
#
# The app expects Redis on 127.0.0.1:6380 (includes/redis_functions.php), not the distribution's default 6379,
# which another service may already use. This installs a dedicated, loopback-only, non-persistent instance as the
# systemd unit rivetit-redis and starts it. Idempotent and never fatal: Redis is optional (every feature fails
# open), so any problem is a warning and the caller carries on. The config file is written once and never
# overwritten, so later edits and Administration > Redis "memory limit" saves survive re-runs.
ensure_rivetit_redis() {
    local template_dir="${1:?templates dir}" port="${2:-6380}"
    local conf_dir=/etc/redis-rivetit unit=/etc/systemd/system/rivetit-redis.service

    if ! command_exists redis-server; then
        warn "redis-server is not installed; skipping RivetIT Redis (live ticket/chat push stays off; the app runs without it)."
        return 0
    fi
    if [[ ! -d /run/systemd/system ]] || ! command_exists systemctl; then
        warn "systemd is not running here; skipping the rivetit-redis service. Start Redis yourself on 127.0.0.1:${port}."
        return 0
    fi
    if ! getent passwd redis >/dev/null 2>&1; then
        warn "No 'redis' system user (the redis-server package normally creates it); skipping RivetIT Redis."
        return 0
    fi
    if [[ ! -f "${template_dir}/rivetit-redis.service" || ! -f "${template_dir}/rivetit-redis.conf" ]]; then
        warn "Redis templates not found in ${template_dir}; skipping RivetIT Redis."
        return 0
    fi

    if ! service_is_active rivetit-redis && command_exists ss && ss -ltn "sport = :${port}" 2>/dev/null | grep -q LISTEN; then
        warn "Something other than rivetit-redis is already listening on port ${port}; leaving it alone. Point RivetIT at it in Administration > Redis if that is intended."
        return 0
    fi

    install -d -o redis -g redis -m 0750 "$conf_dir" || { warn "Could not create ${conf_dir}; skipping RivetIT Redis."; return 0; }
    if [[ ! -f "${conf_dir}/redis.conf" ]]; then
        install -o redis -g redis -m 0640 "${template_dir}/rivetit-redis.conf" "${conf_dir}/redis.conf" \
            || { warn "Could not write ${conf_dir}/redis.conf; skipping RivetIT Redis."; return 0; }
        sed -i "s/^port .*/port ${port}/" "${conf_dir}/redis.conf"
    fi
    if ! cmp -s "${template_dir}/rivetit-redis.service" "$unit"; then
        install -o root -g root -m 0644 "${template_dir}/rivetit-redis.service" "$unit" \
            || { warn "Could not install ${unit}; skipping RivetIT Redis."; return 0; }
        systemctl daemon-reload || true
    fi

    systemctl enable --now rivetit-redis >/dev/null 2>&1 || { warn "Could not start rivetit-redis. See: journalctl -u rivetit-redis"; return 0; }

    for _ in 1 2 3 4 5 6 7 8 9 10; do
        if command_exists redis-cli && [[ "$(redis-cli -h 127.0.0.1 -p "$port" ping 2>/dev/null)" == "PONG" ]]; then
            success "RivetIT Redis is running on 127.0.0.1:${port}."
            return 0
        fi
        sleep 0.5
    done
    warn "rivetit-redis started but did not answer on 127.0.0.1:${port}. See: journalctl -u rivetit-redis"
    return 0
}

# rivetit_ae_decrypt ARCHIVE PASSFILE OUTDIR ALLOW_UNAUTH (IT-DS-8): turn a backup-*.tar.gz.enc into OUTDIR/combined.tar.gz. Archives written by
# backup.sh since IT-DS-8 are encrypt-then-MAC (lib/backup_ae.php): the HMAC over the whole ciphertext is verified, in constant time, BEFORE a
# single byte is decrypted, so a tampered or truncated archive never reaches gzip/tar. An archive in the old unauthenticated openssl-CBC format
# is refused unless ALLOW_UNAUTH=1 (--allow-unauthenticated), and then only with a loud warning. Sets RIVETIT_AE_FORMAT=ae2|legacy.
# Returns non-zero with a message on stderr instead of dying so the caller picks the wording (drill_fail / die).
rivetit_ae_decrypt() {
    local enc="$1" pass="$2" outdir="$3" allow="${4:-0}" lib rc extra
    lib="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    RIVETIT_AE_FORMAT=""
    local verr; rc=0
    verr="$("${PHP_BIN:-php}" "${lib}/backup_ae.php" verify "${pass}" "${enc}" 2>&1)" || rc=$?
    case "${rc}" in
        0) "${PHP_BIN:-php}" "${lib}/backup_ae.php" decrypt "${pass}" "${enc}" "${outdir}/combined.tar.gz" || return 1
           RIVETIT_AE_FORMAT="ae2"; return 0 ;;
        3) ;;   # legacy format, below
        *) echo "Refusing ${enc}: it failed authentication (${verr:-modified, truncated, or wrong passphrase}). Nothing was decrypted." >&2; return 1 ;;
    esac
    if [[ "${allow}" != "1" ]]; then
        echo "Refusing ${enc}: it is in the old UNAUTHENTICATED backup format (openssl CBC with no integrity check), so a tampered archive could not be detected. Re-run with --allow-unauthenticated only if you created it yourself and trust where it has been; then take a fresh backup." >&2
        return 1
    fi
    warn "WARNING: --allow-unauthenticated: ${enc} is an OLD-FORMAT archive with NO integrity protection. Anything that could write to it could have altered the database dump or uploads. Proceeding only because you asked."
    for extra in "-iter 600000" ""; do
        # shellcheck disable=SC2086
        if openssl enc -d -aes-256-cbc -pbkdf2 ${extra} -in "${enc}" -out "${outdir}/combined.tar.gz" -pass file:"${pass}" 2>/dev/null && gzip -t "${outdir}/combined.tar.gz" 2>/dev/null; then
            RIVETIT_AE_FORMAT="legacy"; return 0
        fi
        rm -f "${outdir}/combined.tar.gz"
    done
    echo "Decryption failed (wrong passphrase or damaged archive)." >&2; return 1
}

# verify_signin_page DOMAIN PORT [OTHER_PORT...]: open https://DOMAIN/login.php once, from this server, on the local PORT nginx should serve
# it on (443; 8443 behind a reverse proxy). An install that nobody can sign in to must not report success: nginx keeps serving what it had
# when it cannot bind a port (another program on any address of that port is enough). A certificate browsers do not trust is only noted.
verify_signin_page() {
    local domain="$1" port="$2"
    shift 2
    if ! command -v curl >/dev/null 2>&1; then
        warn "curl is not installed, so the sign-in page was not checked: open https://${domain}/login.php yourself."
        return 0
    fi
    local url="https://${domain}/login.php" body code="" try p holder
    local -a to=(--noproxy '*' --connect-to "${domain}:443:127.0.0.1:${port}" --max-time 20)
    body="$(mktemp)"
    for try in 1 2 3; do
        code="$(curl -ksS "${to[@]}" -o "${body}" -w '%{http_code}' "${url}" 2>/dev/null)" || true
        if [[ "${code}" == 200 ]] && grep -qiE 'name="(password|login)"|sign in' "${body}"; then
            rm -f "${body}"
            success "The sign-in page answers at ${url} (checked from this server, port ${port})."
            if ! curl -sS "${to[@]}" -o /dev/null "${url}" >/dev/null 2>&1; then
                warn "The certificate on port ${port} is not trusted (self-signed or from an unknown authority): browsers will warn until a trusted one is in place. Behind a reverse proxy this is expected."
            fi
            return 0
        fi
        [[ "${try}" -eq 3 ]] || sleep 2
    done
    rm -f "${body}"
    for p in "${port}" "$@"; do
        holder="$(ss -Hltnp "sport = :${p}" 2>/dev/null | grep -oE '\("[^"]+",pid=[0-9]+' | grep -v '^("nginx"' | cut -d'"' -f2 | sort -u | paste -sd, -)" || true
        if [[ -n "${holder}" ]]; then
            die "The sign-in page does not answer at ${url}: port ${p} is already used by ${holder}, so nginx cannot open it. See 'sudo ss -ltnp \"sport = :${p}\"', stop or move that program, run 'sudo systemctl restart nginx', then open ${url}. This install is NOT complete."
        fi
    done
    if [[ -z "$(ss -Hltn "sport = :${port}" 2>/dev/null)" ]]; then
        die "The sign-in page does not answer at ${url}: nothing is listening on port ${port}. See 'journalctl -u nginx' and /var/log/nginx/error.log (look for 'bind()'), fix it, run 'sudo systemctl restart nginx', then open ${url}. This install is NOT complete."
    fi
    die "The sign-in page does not answer at ${url} (port ${port} returned HTTP ${code:-nothing}). See /var/log/nginx/error.log and the PHP-FPM log, fix the error, then open ${url}. This install is NOT complete."
}

# db_account_reusable APP_DIR NAME [CONFIG_GLOB]: before install.sh gives an EXISTING database or user NAME a new password (a re-run after
# a failure), make sure nothing else uses them: no other instance's config.php names them, the account has no rights anywhere else and no
# open connection, and the database is empty. Stops with the reason; changes nothing. NAME is [a-z0-9_] only.
db_account_reusable() {
    local app="$1" name="$2" glob="${3:-/var/www/*/config.php}" f grants line scope
    # shellcheck disable=SC2086
    for f in ${glob}; do
        [[ -f "${f}" && "${f%/config.php}" != "${app%/}" ]] || continue
        if grep -qE "^[[:space:]]*\\\$(dbusername|database)[[:space:]]*=[[:space:]]*['\"]${name}['\"]" "${f}"; then
            die "The database or user '${name}' is used by ${f}. Pick another with --db-name; nothing was changed."
        fi
    done
    grants="$(mysql -u root -N -r -e "SHOW GRANTS FOR '${name}'@'localhost'" 2>/dev/null || true)"
    while IFS= read -r line; do
        [[ "${line}" == "GRANT "* && "${line}" != "GRANT USAGE ON *.*"* ]] || continue
        scope="${line#* ON }"; scope="${scope%% TO *}"; scope="${scope//\\/}"
        [[ "${scope}" == "\`${name}\`."* ]] || die "The database user '${name}' already exists with rights beyond '${name}' (${line%% IDENTIFIED*}), so another application may use it. Pick another --db-name, or remove that user yourself; nothing was changed."
    done <<<"${grants}"
    [[ "$(mysql -u root -N -e "SELECT COUNT(*) FROM information_schema.processlist WHERE user = '${name}'")" == 0 ]] \
        || die "The database user '${name}' has open connections, so something is using it. Stop that first, or pick another --db-name; nothing was changed."
    [[ "$(mysql -u root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '${name}'")" == 0 ]] \
        || die "The database '${name}' already has tables but ${app} has no config.php, so it may hold data. Pick another --db-name, or drop it yourself if it is a failed install's leftover; nothing was changed."
}
