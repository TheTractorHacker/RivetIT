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

# RivetIT — safe update wrapper around scripts/update_cli.php.
#
# This script does NOT reimplement update_cli.php's git-pull / migration
# logic — it orchestrates it safely: take a backup first (or make the
# operator explicitly opt out), run the update as the file-owning user
# update_cli.php itself requires, refresh Composer dependencies, run DB migrations,
# deps, and reload php-fpm so opcache never keeps serving pre-update bytecode.
#
# Usage:
#   update.sh --app-dir=<path> [--passphrase-file=<path>] [--no-backup-confirmed] [--unattended]
#   update.sh --help
#
# Required:
#   --app-dir=<path>            Webroot of the instance to update.
#
# Backup (exactly one of these two must apply — see main() below):
#   --passphrase-file=<path>    Runs deploy/backup.sh with this passphrase
#                               file before touching anything. The whole
#                               update aborts if that backup fails — this
#                               script never updates an instance without a
#                               fresh, successful backup unless told to.
#   --no-backup-confirmed       Explicit, required opt-out when you are not
#                               providing --passphrase-file. Without EITHER
#                               flag, this script refuses to run at all.
#
# Options:
#   --unattended                 Cron-friendly mode: see setup_logging()
#                               below for exactly what this changes.
#   --help                       Show this help and exit.
#
# Must be run as root — reloading php-fpm requires it, and update_cli.php's
# own steps are then run via `sudo -u <owner-of-update_cli.php>` internally,
# matching the file-owner enforcement update_cli.php has always had.
#
# KNOWN ISSUE (do not silently "fix" by editing update_cli.php — see this
# project's shared context): update_cli.php's --force_update hardcodes
# `git reset --hard origin/master`, but this repository's real default
# branch is `production`. This script therefore deliberately NEVER passes
# --force_update — only plain `--update` (a `git pull`, which tracks
# whatever branch is actually checked out and is unaffected by that
# hardcoded name).

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RIVETIT_TRUSTED_DIR="${RIVETIT_TRUSTED_DIR:-/usr/local/lib/rivetit}"
# Root runs ONLY the root-owned copy of this tooling (review IR16). This check comes before any library is sourced, so nothing from a
# web-writable tree ever executes as root here. The copy is refreshed from a git commit the operator names (--trust-commit), never from the
# working tree. (Test hook: RIVETIT_TRUST_TEST_NONROOT=1 with RIVETIT_TEST_AS_ROOT=1 makes a non-root test take the root branch.)
if [[ "${EUID}" -eq 0 || ( "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${RIVETIT_TEST_AS_ROOT:-}" == "1" ) ]]; then
    if [[ "$(readlink -f -- "${SCRIPT_DIR}")" != "$(readlink -f -- "${RIVETIT_TRUSTED_DIR}")/deploy" ]]; then
        _msg="update.sh must be run from the root-owned copy of the deploy tooling, not from ${SCRIPT_DIR}: root would execute files the web user can rewrite. Run: sudo ${RIVETIT_TRUSTED_DIR}/deploy/update.sh $*  -- If that copy does not exist yet, install it from a fresh download made by root: docs/DEPLOYMENT.md, Running the server tools as root."
        command -v logger >/dev/null 2>&1 && logger -t rivetit-deploy -p auth.err -- "update: ${_msg}" 2>/dev/null || true
        echo "[FAIL] ${_msg}" >&2
        exit 1
    fi
fi
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"
rivetit_tools_lock   # never swapped by auto-refresh-tooling.sh while this runs

LOG_FILE="/var/log/itflow-update.log"

RIVETIT_UNIT_DIR="${RIVETIT_UNIT_DIR:-/etc/systemd/system}"

# ensure_trusted_tooling(): a backup/restore-drill unit whose ExecStart still points into the app tree will REFUSE to run once this
# version is installed, and the nightly backup would stop. Say so loudly and repoint the units at this (root-owned) copy. The copy itself is
# only ever refreshed from a verified git commit (refresh_trusted_copy), never from the web-writable tree.
ensure_trusted_tooling() {
    local u stale=()
    for u in "${RIVETIT_UNIT_DIR}"/rivetit-backup-*.service "${RIVETIT_UNIT_DIR}"/rivetit-restore-drill-*.service "${RIVETIT_UNIT_DIR}"/itflow-backup*.service "${RIVETIT_UNIT_DIR}"/itflow-restore-drill*.service; do
        [[ -f "${u}" ]] || continue
        grep -Eq '^ExecStart=.*bash [^ ]*/deploy/(backup|restore_drill)\.sh' "${u}" || continue
        grep -Eq "^ExecStart=.*bash ${RIVETIT_TRUSTED_DIR}/deploy/" "${u}" || stale+=("${u}")
    done
    if [[ ${#stale[@]} -gt 0 ]]; then
        warn "################################################################"
        warn "HOST STEP REQUIRED: these systemd units still run the backup tooling from the web folder:"
        for u in "${stale[@]}"; do warn "  ${u}"; done
        warn "That tooling now refuses to run as root from a web-user-writable tree, so the nightly backup would FAIL."
        warn "Repointing the units at the root-owned copy now (same as: sudo ${RIVETIT_TRUSTED_DIR}/deploy/install-trusted-tooling.sh --repoint-units && sudo systemctl daemon-reload)."
        warn "################################################################"
        logger -t rivetit-deploy -p auth.warning -- "update.sh: backup units pointed into the app tree; repointing them at the root-owned tooling copy" 2>/dev/null || true
        bash "${SCRIPT_DIR}/install-trusted-tooling.sh" --src="${SCRIPT_DIR}" --dest="${RIVETIT_TRUSTED_DIR}" --repoint-units \
            || die "install-trusted-tooling.sh --repoint-units failed; run it by hand before the next backup."
    fi
    # Anything else that still runs a tool from the web folder (a unit under another name, a crontab line) is named, not changed.
    local left
    left="$(grep -lsF -- "${APP_DIR%/}/deploy/" "${RIVETIT_UNIT_DIR}"/*.service /etc/cron.d/* /etc/crontab /var/spool/cron/crontabs/root 2>/dev/null || true)"
    if [[ -n "${left}" ]]; then
        warn "These still run a script from the web folder as root; point them at ${RIVETIT_TRUSTED_DIR}/deploy/ instead: ${left//$'\n'/ }"
    fi
    # IT-RT20: idempotent unit repair on every update (sandbox state-directory drop-in from IT-RT18/19 units, off-site ReadWritePaths drop-in, daemon-reload).
    # --units-only copies nothing: it only edits unit drop-ins, so running it from this (root-owned) script directory is safe.
    bash "${SCRIPT_DIR}/install-trusted-tooling.sh" --dest="${RIVETIT_TRUSTED_DIR}" --units-only \
        || warn "Could not refresh the backup unit drop-ins (install-trusted-tooling.sh --units-only); run it by hand."
}

# refresh_trusted_copy(): replace the root-owned copy of deploy/ with deploy/ of the commit the operator typed (--trust-commit), extracted from
# the repository's object database (rivetit_extract_deploy_from_commit); the installer that then runs is that commit's own, not the working
# tree's. Without --trust-commit nothing is copied: the copy may be older than the code just pulled, and the operator is told how to refresh it.
# refresh_rmm_scripts CORE_REF: the RMM PostgreSQL scripts are part of the root-owned tools. Needed when the data store is PostgreSQL (or
# when a copy is already installed); taken from the RivetCore commit the trusted release names. Never silent when it cannot.
RMM_REFRESH_FAILED=0
refresh_rmm_scripts() {
    local ref="$1" env_out="" env_rc=0
    env_out="$(as_app_user "${APP_DIR}" php "${RIVETIT_TRUSTED_DIR}/deploy/lib/pg_dump_env.php" "${APP_DIR}" 2>/dev/null)" || env_rc=$?
    if [[ -z "${env_out}" && ! -d "${RIVETIT_TRUSTED_DIR}/rmm" ]]; then
        [[ ${env_rc} -eq 0 ]] || warn "Could not tell whether the RMM data store is PostgreSQL. If it is, also run: ${RIVETIT_TRUSTED_DIR}/deploy/install-trusted-tooling.sh --dest=${RIVETIT_TRUSTED_DIR} --app-dir=${APP_DIR} --rmm-from-ref=${ref:-<RivetCore commit of this release>}"
        return 0
    fi
    if [[ "${ref}" =~ ^[0-9a-f]{40}$ ]] && bash "${RIVETIT_TRUSTED_DIR}/deploy/install-trusted-tooling.sh" --dest="${RIVETIT_TRUSTED_DIR}" --app-dir="${APP_DIR}" --rmm-from-ref="${ref}" --yes; then
        return 0
    fi
    [[ -z "${env_out}" ]] || RMM_REFRESH_FAILED=1
    warn "The RMM PostgreSQL scripts were NOT brought up to date. Without them, deploy/backup.sh (the pre-update backup and any root timer) and restores run as root fail; backups made by the app are not affected. Run as root:"
    warn "  ${RIVETIT_TRUSTED_DIR}/deploy/install-trusted-tooling.sh --dest=${RIVETIT_TRUSTED_DIR} --app-dir=${APP_DIR} --rmm-from-ref=${ref:-<RivetCore commit of this release>}"
}

refresh_trusted_copy() {
    local stage rc=0 head=""
    if [[ -z "${TRUST_COMMIT}" ]]; then
        [[ -n "${OWNER}" ]] && head="$(sudo -u "${OWNER}" "${RIVETIT_UMASK[@]}" env "${GIT_SAFE_ENV[@]}" git "${GIT_SAFE_FLAGS[@]}" -C "${APP_DIR}" rev-parse HEAD 2>/dev/null || true)"
        warn "The root-owned tooling copy in ${RIVETIT_TRUSTED_DIR}/deploy was NOT refreshed (it is only refreshed from a commit you name, never from the web folder)."
        warn "If deploy/ changed in this update, verify the commit (the checkout is now at: ${head:-unknown}) against the project's release, then run:"
        warn "  sudo ${RIVETIT_TRUSTED_DIR}/deploy/update.sh --app-dir=${APP_DIR} --refresh-tooling --trust-commit=<that 40-character commit id>"
        return 0
    fi
    stage="$(mktemp -d)"; chmod 700 "${stage}"
    if ! rivetit_extract_deploy_from_commit "${APP_DIR}" "${TRUST_COMMIT}" "${stage}"; then
        rm -rf "${stage}"; return 1
    fi
    local -a inst_args=(--src="${stage}/deploy" --dest="${RIVETIT_TRUSTED_DIR}" --app-dir="${APP_DIR}")
    [[ -n "${WEB_USER_ARG}" ]] && inst_args+=(--web-user="${WEB_USER_ARG}")
    local core_ref=""
    [[ ! -f "${stage}/composer.lock" ]] || core_ref="$(python3 -I -c 'import json,sys
for p in json.load(open(sys.argv[1]))["packages"]:
    if p["name"] == "rivet/rivet-core": print(p["source"]["reference"])' "${stage}/composer.lock" 2>/dev/null || true)"
    bash "${stage}/deploy/install-trusted-tooling.sh" "${inst_args[@]}" >/dev/null || rc=$?
    rm -rf "${stage}"
    [[ "${rc}" -ne 0 ]] || refresh_rmm_scripts "${core_ref}"
    # The record the automatic refresh goes by: it then never steps back behind a copy refreshed by hand.
    if [[ "${rc}" -eq 0 ]]; then
        printf '%s\n' "${TRUST_COMMIT}" > "${RIVETIT_TRUSTED_DIR}/refresh.state" && chmod 0644 "${RIVETIT_TRUSTED_DIR}/refresh.state"
        : > "${RIVETIT_TRUSTED_DIR}/refresh.done"
    fi
    # IT-RT21: repair the units with the NEW installer in this same run (ensure_trusted_tooling above ran the old script of this process).
    if [[ "${rc}" -eq 0 ]]; then
        bash "${RIVETIT_TRUSTED_DIR}/deploy/install-trusted-tooling.sh" --dest="${RIVETIT_TRUSTED_DIR}" --units-only \
            || warn "Could not refresh the backup unit drop-ins with the new installer; run: sudo ${RIVETIT_TRUSTED_DIR}/deploy/install-trusted-tooling.sh --units-only"
    fi
    return "${rc}"
}

APP_DIR=""
TRUST_COMMIT=""
REFRESH_ONLY=0
WEB_USER_ARG=""
PASSPHRASE_FILE=""
NO_BACKUP_CONFIRMED=0
ACCEPT_UNVERIFIED_BACKUP=0
UNATTENDED=0

# Populated later in main() by determine_owner().
OWNER=""

print_help() {
    cat <<'EOF'
RivetIT — safe update wrapper

Usage:
  sudo /usr/local/lib/rivetit/deploy/update.sh --app-dir=<path> [options]

Required:
  --app-dir=<path>            Webroot of the instance to update.

Backup (pass exactly one; the script refuses to run with neither):
  --passphrase-file=<path>    Take a backup (via deploy/backup.sh) before
                              updating. Aborts the whole update if the
                              backup fails.
  --no-backup-confirmed       Explicitly proceed WITHOUT taking a backup
                              first. Only use this if you already have a
                              recent backup from elsewhere.

Options:
  --accept-unverified-backup  With --passphrase-file: go on with the update when the pre-update backup was
                              WRITTEN but backup.sh exited 6 (its dump check did not complete, e.g. a very
                              large database hit the 1800 s limit; raise it with RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT=<seconds>),
                              4 (no table snapshot) or 3 (off-site copy failed). Never accepts exit 5 (the
                              restore tools would REFUSE the dump) or a failed backup.
  --trust-commit=<sha>        After the update, replace the root-owned copy of the deploy tooling
                              (/usr/local/lib/rivetit/deploy) with deploy/ of THIS commit, read from the
                              repository's object database (never from the web folder). Give the full
                              40-character id of a commit you verified against the project's release; it is
                              printed before use. Without it the copy is left alone and a stale-copy
                              warning shows the checkout's commit.
  --refresh-tooling           With --trust-commit: only refresh that copy, then exit (no backup, no update).
  --web-user=<name>           Also (re)record the application account in /usr/local/lib/rivetit/web-user.
  --unattended                 Cron-friendly: output goes to
                              /var/log/itflow-update.log only, not the
                              terminal (there usually isn't one). Without
                              this flag, output goes to both.
  --help                       Show this help and exit.

Steps performed, in order: pre-update backup (or confirmed skip) -> git
pull via scripts/update_cli.php --update (run as that file's owner) ->
composer install (if composer.json exists) -> database migrations via
scripts/update_cli.php --update_db -> php-fpm reload (auto-detected) -> web server
routes check (a dry run, and only from a root-owned copy of deploy/apply-web-routes.sh;
otherwise it prints the command: update.sh never changes nginx itself).
EOF
}

parse_args() {
    local arg
    for arg in "$@"; do
        case "${arg}" in
            --app-dir=*)             APP_DIR="${arg#*=}" ;;
            --passphrase-file=*)     PASSPHRASE_FILE="${arg#*=}" ;;
            --no-backup-confirmed)   NO_BACKUP_CONFIRMED=1 ;;
            --accept-unverified-backup) ACCEPT_UNVERIFIED_BACKUP=1 ;;
            --trust-commit=*)        TRUST_COMMIT="${arg#*=}" ;;
            --refresh-tooling)       REFRESH_ONLY=1 ;;
            --web-user=*)            WEB_USER_ARG="${arg#*=}" ;;
            --unattended)             UNATTENDED=1 ;;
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
    [[ -f "${APP_DIR}/scripts/update_cli.php" ]] || die "No scripts/update_cli.php found under ${APP_DIR} — is this an installed RivetIT instance?"
    [[ -f "${APP_DIR}/config.php" ]] || die "No config.php found under ${APP_DIR} — update_cli.php requires it (it require_once's ../config.php) and this instance doesn't look set up yet."

    if [[ -n "${PASSPHRASE_FILE}" && "${NO_BACKUP_CONFIRMED}" -eq 1 ]]; then
        die "Pass --passphrase-file OR --no-backup-confirmed, not both — it's ambiguous whether you want a backup taken."
    fi
    if [[ -z "${PASSPHRASE_FILE}" && "${NO_BACKUP_CONFIRMED}" -eq 0 ]]; then
        print_help
        die "Refusing to update without a backup. Pass --passphrase-file=<path> to take one automatically first, or pass --no-backup-confirmed to explicitly proceed without one."
    fi
}

setup_logging() {
    touch "${LOG_FILE}"
    chmod 640 "${LOG_FILE}"
    chown root:root "${LOG_FILE}"
    if [[ "${UNATTENDED}" -eq 1 ]]; then
        # Cron-friendly: there is normally no terminal attached to a cron/
        # systemd-timer invocation, so duplicating output there via tee (as
        # the interactive branch below does) would be pointless — append
        # straight to the persistent logfile instead. Exit code is still
        # what a cron wrapper / systemd OnFailure= hook should alert on;
        # the logfile is where the "clear summary" this script prints ends
        # up for later review.
        exec >> "${LOG_FILE}" 2>&1
    else
        # Interactive default: a human is presumably watching, so show
        # progress live AND keep the same persistent record unattended runs
        # get, for consistency.
        exec > >(tee -a "${LOG_FILE}") 2>&1
    fi
}

# run_pre_update_backup(): implements the mandatory-backup-or-explicit-
# opt-out gate. validate_args() already guarantees exactly one of
# PASSPHRASE_FILE / NO_BACKUP_CONFIRMED is set by the time this runs.
run_pre_update_backup() {
    if [[ -n "${PASSPHRASE_FILE}" ]]; then
        announce "Taking a pre-update backup via deploy/backup.sh before touching anything."
        local backup_script="${SCRIPT_DIR}/backup.sh"
        # Prefer the root-owned copy: the tree copy refuses to run as root while the web user can write it.
        [[ -x "${RIVETIT_TRUSTED_DIR}/deploy/backup.sh" ]] && backup_script="${RIVETIT_TRUSTED_DIR}/deploy/backup.sh"
        local brc=0
        "${backup_script}" --app-dir="${APP_DIR}" --passphrase-file="${PASSPHRASE_FILE}" || brc=$?
        if [[ "${brc}" -eq 5 ]]; then
            # IT-RT14: backup.sh wrote the archive, but the restore tools would refuse its database dump: it is not a way back
            die "The pre-update backup was written, but its database dump would be REFUSED by the restore tools (deploy/backup.sh exit 5 — the reason is printed above). Aborting the update entirely; ${APP_DIR} was NOT touched. Fix that object and re-run, or pass --no-backup-confirmed to update without a restorable backup."
        elif [[ "${brc}" -eq 7 ]]; then
            # an update does not touch uploads/, and the database is in the archive
            warn "The pre-update backup holds the database but NOT uploads/ (deploy/backup.sh exit 7: uploads/ is a link). Continuing with the update. Back up uploads/ separately, or use a bind mount instead of the link (deploy/README.md, \"Uploads on another disk\")."
            return 0
        elif [[ "${ACCEPT_UNVERIFIED_BACKUP}" -eq 1 && ( "${brc}" -eq 6 || "${brc}" -eq 4 || "${brc}" -eq 3 ) ]]; then
            # IT-RT16: the archive exists; only its check / snapshot / off-site copy is incomplete. Opt-in, loud, never for exit 5.
            warn "The pre-update backup was written but deploy/backup.sh exited ${brc} (6 = dump check did not complete, 4 = no table snapshot, 3 = off-site copy failed). Continuing because --accept-unverified-backup was passed: treat that archive as NOT proven restorable."
            return 0
        elif [[ "${brc}" -eq 6 ]]; then
            # IT-RT15: the archive was written but the dump check could not run (timeout / PHP fatal / OOM): not proven restorable, so the update still stops, with its own message
            die "The pre-update backup was written, but the restore check of its database dump did not complete (deploy/backup.sh exit 6 — see its output above), so it is not proven restorable. Aborting the update entirely; ${APP_DIR} was NOT touched. Run the restore drill, raise the limit (RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT=<seconds>, default 1800) and re-run, pass --accept-unverified-backup to go on with the written archive, or pass --no-backup-confirmed to update without a proven backup."
        elif [[ "${brc}" -eq 3 || "${brc}" -eq 4 ]]; then
            # IT-RT17: the local archive is good (its dump was checked: 5/6 would have been reported first); only the off-site copy / the table snapshot is missing
            die "The pre-update backup was written and its database dump passed the restore check, but deploy/backup.sh exited ${brc} ($([[ "${brc}" -eq 3 ]] && echo 'the off-site copy failed' || echo 'no table snapshot was taken')) — see its output above. Aborting the update entirely; ${APP_DIR} was NOT touched. Fix that and re-run, or pass --accept-unverified-backup to go on with the written local archive (it never accepts a refused dump)."
        elif [[ "${brc}" -ne 0 ]]; then
            die "Pre-update backup failed (deploy/backup.sh exited ${brc} — see its output above). Aborting the update entirely; ${APP_DIR} was NOT touched. Fix the backup failure and re-run."
        fi
        success "Pre-update backup completed successfully."
    else
        warn "Proceeding WITHOUT a pre-update backup (--no-backup-confirmed was passed). If this update goes wrong, there is nothing from this run to roll back to."
    fi
}

# determine_owner(): update_cli.php enforces posix_geteuid() === its own
# fileowner() and refuses to run otherwise — mirror that requirement here
# by finding that owner and running every PHP/composer step as them via
# sudo -u, rather than trying to run update_cli.php as root and having it
# reject us with its own error.
determine_owner() {
    OWNER="$(stat -c '%U' "${APP_DIR}/scripts/update_cli.php")"
    [[ -n "${OWNER}" ]] || die "Could not determine the owner of ${APP_DIR}/scripts/update_cli.php via stat."
    info "scripts/update_cli.php is owned by '${OWNER}'; running update_cli.php and composer as that user (sudo -u ${OWNER})."
    require_owner_code_protected "${APP_DIR}" "${OWNER}"
}

# update_cli.php loads config.php and code from the app folder. Run as root or as a sudo-capable account, whoever else can change one of
# those files would act with that account's rights, so then the folders it loads code from, and everything in them, must belong to root or the
# owner, be writable by no one else and hold no link (composer's own links in vendor/bin apart). Folders the app writes to (uploads, backups,
# the audit anchor in config/) are not code. The usual install (everything owned by the unprivileged web user) is not affected.
require_owner_code_protected() {
    local app="$1" owner="$2" hit="" d
    if [[ "$(id -u -- "${owner}")" != "0" ]] && ! rivetit_user_sudo_capable "${owner}" >/dev/null; then return 0; fi
    local -a foreign=( '!' -user root '!' -user "${owner}" )
    local -a linked=( -type l '!' -path '*/vendor/bin/*' )
    local -a bad=( '(' '(' "${foreign[@]}" ')' -o '(' '!' -type l -perm -002 ')' -o '(' "${linked[@]}" ')' ')' -print -quit )
    local -a grouped=( '!' -type l -perm -020 -print0 )   # group write counts only when someone else gets it
    local parent; parent="$(dirname -- "${app}")"
    hit="$(find "${parent}" -maxdepth 0 '(' '(' "${foreign[@]}" ')' -o '(' -perm /022 '!' -perm -1000 ')' ')' -print)" || die "Refusing to update: could not check ${parent}."
    [[ -z "${hit}" ]] || die "Refusing to update: it would run as '${owner}', which has administrator rights, while the folder ${parent} belongs to another account or is writable by group or others, so the app folder could be swapped. It must belong to root or '${owner}' and not be writable by group or others."
    local -a dirs=()
    for d in includes src scripts admin agent custom vendor plugins deploy "${RIVETIT_GIT_CODE_PARTS[@]}"; do
        [[ ! -e "${app}/${d}" && ! -L "${app}/${d}" ]] || dirs+=("${app}/${d}")
    done
    local -a top=( -maxdepth 1 '(' -path "${app}" -o -name '*.php' -o -name 'composer.*' ')' )
    # the app folder itself and the PHP and composer files at the top; config/ (not a link, its PHP files); then all of the code folders
    _owner_scan() {   # _owner_scan <test array name>: the first hit, or nothing
        local -n test="$1"
        local out=""
        out="$(find "${app}" "${top[@]}" "${test[@]}")" || return 1
        [[ -n "${out}" || ! -L "${app}/config" ]] || out="${app}/config"
        [[ -n "${out}" || ! -d "${app}/config" ]] || out="$(find "${app}/config" -name '*.php' "${test[@]}")" || return 1
        [[ -n "${out}" || ${#dirs[@]} -eq 0 ]] || out="$(find "${dirs[@]}" "${test[@]}")" || return 1
        printf '%s' "${out}"
    }
    hit="$(_owner_scan bad)" || die "Refusing to update: could not check the code in ${app}."
    if [[ -z "${hit}" ]]; then
        hit="$(set -o pipefail
               { find "${app}" "${top[@]}" "${grouped[@]}" \
                 && { [[ ! -d "${app}/config" ]] || find "${app}/config" -name '*.php' "${grouped[@]}"; } \
                 && { [[ ${#dirs[@]} -eq 0 ]] || find "${dirs[@]}" "${grouped[@]}"; }; } | rivetit_group_write_shared "${owner}")" \
            || die "Refusing to update: could not check the code in ${app}."
    fi
    [[ -n "${hit}" ]] || return 0
    die "Refusing to update: it would run as '${owner}', which has administrator rights, while $(printf '%q' "${hit}") can be changed by another account (or is a link). Do not run git there or change owners or permissions. See 'When an update refuses the .git folder' in docs/DEPLOYMENT.md."
}

# IT-DS-twin-R12 / RR2: every git the owner runs here is pinned against the checkout's own config (the web user may share write access to
# .git): no system/global config, no hooks, fsmonitor, ssh command, credential helper, include.path or ext:: transport.
# GIT_SAFE_FLAGS for direct git calls; GIT_SAFE_ENV for the git processes scripts/update_cli.php starts. Pinning cannot cover every key that
# runs code (remote.*.uploadpack, filter.*.smudge, ...), so git_repo_guard() refuses to run git at all unless .git and its config belong to
# the owner, are not group/other-writable and name no command-running key.
GIT_SAFE_FLAGS=(-c core.sshCommand=ssh -c credential.helper= -c protocol.ext.allow=never -c core.hooksPath=/dev/null -c core.fsmonitor=false)
GIT_SAFE_ENV=(GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0
              GIT_CONFIG_COUNT=5
              GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null GIT_CONFIG_KEY_1=core.fsmonitor GIT_CONFIG_VALUE_1=false
              GIT_CONFIG_KEY_2=protocol.ext.allow GIT_CONFIG_VALUE_2=never GIT_CONFIG_KEY_3=core.sshCommand GIT_CONFIG_VALUE_3=ssh
              GIT_CONFIG_KEY_4=credential.helper GIT_CONFIG_VALUE_4=)
GIT_FORBIDDEN_KEYS_RE='^(diff\.external|include\.path|includeif\..+|core\.(worktree|sshcommand|gitproxy|fsmonitor|hookspath|pager|editor|askpass|alternaterefscommand|attributesfile|excludesfile)|filter\..+\.(smudge|clean|process)|remote\..+\.(uploadpack|receivepack|vcs|proxy)|credential(\..+)?\.(helper|username)|diff\..+\.(textconv|command)|merge\..+\.driver|gpg(\..+)?\.program|url\..+\.(pushinsteadof|insteadof)|protocol\..+|sequence\.editor|ssh\.variant|alias\..+)$'

# git_repo_guard APP_DIR OWNER: die unless the checkout's .git is the owner's and protected (IT-DS-twin-RR2). There is no waiver.
# Reads the config as a plain file: no git runs.
git_repo_guard() {
    local app="$1" owner="$2" p t u m key line
    local repair="Do not change its owner or permissions by hand. See 'When an update refuses the .git folder' in docs/DEPLOYMENT.md."
    for p in "${app}/.git" "${app}/.git/config"; do
        [[ -e "${p}" || -L "${p}" ]] || die "Refusing to update: ${p} is missing."
        [[ ! -L "${p}" ]] || die "Refusing to update: ${p} is a symlink."
        t="$(stat -c '%F' -- "${p}")"
        if [[ "${p}" == */config ]]; then [[ "${t}" == "regular file" ]] || die "Refusing to update: ${p} is not a regular file."
        else [[ "${t}" == "directory" ]] || die "Refusing to update: ${p} is not a directory."; fi
        read -r u m < <(stat -c '%U %a' -- "${p}")
        [[ "${u}" == "${owner}" ]] || die "Refusing to update: ${p} is owned by '${u}', not '${owner}'. ${repair}"
        if (( (8#${m} & 8#002) != 0 )) || { (( (8#${m} & 8#020) != 0 )) && [[ -n "$(printf '%s\0' "${p}" | rivetit_group_write_shared "${owner}")" ]]; }; then
            die "Refusing to update: ${p} is writable by group or others (mode ${m}); another account could plant git config that runs code as ${owner}. ${repair}"
        fi
    done
    while IFS= read -r line; do
        key="$(printf '%s' "${line%%=*}" | tr 'A-Z' 'a-z')"
        if [[ "${key}" =~ ${GIT_FORBIDDEN_KEYS_RE} ]]; then die "Refusing to update: ${app}/.git/config sets '${key}', which can make git run a command. Remove it."; fi
    done < <(GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null timeout 10 git config --file "${app}/.git/config" --list 2>/dev/null)
    return 0
}

run_git_pull() {
    local before_hash after_hash
    git_repo_guard "${APP_DIR}" "${OWNER}"
    before_hash="$(sudo -u "${OWNER}" "${RIVETIT_UMASK[@]}" git "${GIT_SAFE_FLAGS[@]}" -C "${APP_DIR}" rev-parse --short HEAD 2>/dev/null || echo unknown)"

    announce "Running scripts/update_cli.php --update (git pull) as ${OWNER}."
    # Deliberately --update, never --force_update — see this script's own
    # header comment on the origin/master vs. main branch-name mismatch.
    # update_cli.php's own stdout streams straight through here (this
    # command is not captured into a variable) so its own "Update
    # successful" / "Already up to date." messages reach the log verbatim,
    # per this script's own requirement to surface that output, not
    # swallow it.
    if ! sudo -u "${OWNER}" "${RIVETIT_UMASK[@]}" env "${GIT_SAFE_ENV[@]}" php "${APP_DIR}/scripts/update_cli.php" --update; then
        die "scripts/update_cli.php --update failed (see its output above). Database migrations were NOT run."
    fi

    after_hash="$(sudo -u "${OWNER}" "${RIVETIT_UMASK[@]}" git "${GIT_SAFE_FLAGS[@]}" -C "${APP_DIR}" rev-parse --short HEAD 2>/dev/null || echo unknown)"
    if [[ "${before_hash}" == "${after_hash}" ]]; then
        info "Code unchanged (still at ${after_hash})."
    else
        success "Code updated: ${before_hash} -> ${after_hash}"
    fi
}

# remove_config_leftovers(): a temporary copy of config.php (.config.php. and 8 letters or digits) stays behind when its writer is killed
# outright, and it holds the same secrets. Only that name, only plain files in the application folder, and only after an hour, so none that is
# being written. Removed by an unprivileged account that can write the folder, never by root. Never stops the update.
remove_config_leftovers() {
    local user
    for user in "$( (rivetit_web_user "${APP_DIR}") 2>/dev/null || true)" "${OWNER}"; do
        [[ -n "${user}" && "${user}" != "root" ]] && sudo -u "${user}" test -w "${APP_DIR}" || continue
        sudo -u "${user}" find "${APP_DIR}/." -maxdepth 1 -type f -regextype posix-extended \
            -regex '.*/\.config\.php\.[A-Za-z0-9]{8}' -mmin +60 -delete \
            || warn "Could not remove old temporary copies of config.php (.config.php.*) in ${APP_DIR}; delete them by hand."
        return 0
    done
    warn "No unprivileged account can write ${APP_DIR}; old temporary copies of config.php (.config.php.*) there were not looked for."
}

# run_preflight(): the database account must be able to take the update (RivetCore's reporting views need CREATE VIEW). Nothing changes
# before it passes; the check and the exact GRANT it prints live in includes/db_privileges.php.
run_preflight() {
    grep -q "preflight" "${APP_DIR}/scripts/update_cli.php" || return 0
    announce "Checking that the database account can take this update."
    if ! sudo -u "${OWNER}" "${RIVETIT_UMASK[@]}" env "${GIT_SAFE_ENV[@]}" php "${APP_DIR}/scripts/update_cli.php" --preflight; then
        die "Update stopped by the pre-update check (see above). No app file and no database was changed."
    fi
}

run_db_migrations() {
    announce "Running scripts/update_cli.php --update_db as ${OWNER}."
    if ! sudo -u "${OWNER}" "${RIVETIT_UMASK[@]}" env "${GIT_SAFE_ENV[@]}" php "${APP_DIR}/scripts/update_cli.php" --update_db; then
        die "scripts/update_cli.php --update_db failed (see its output above). Code was already updated by the previous step — the database schema may now be behind the code. Investigate before running the app."
    fi
}

# Note: plugins/composer.json (webklex/php-imap) is a separate, nested Composer
# project whose plugins/vendor/ is committed to git, so the git pull above already
# delivers its code; it is intentionally NOT installed here. Keep it current with
# `composer update --working-dir=plugins` + `composer audit --locked --working-dir=plugins`
# and commit plugins/vendor (Dependabot watches /plugins too).
run_composer_install() {
    if [[ ! -f "${APP_DIR}/composer.json" ]]; then
        info "No composer.json at ${APP_DIR}; skipping composer install."
        return 0
    fi
    if ! command_exists composer; then
        die "composer.json exists at ${APP_DIR} but the 'composer' command is not on PATH. Install Composer before updating this release."
    fi

    announce "Running composer install as ${OWNER}."
    if ! sudo -u "${OWNER}" "${RIVETIT_UMASK[@]}" bash -c "cd '${APP_DIR}' && composer install --no-dev --optimize-autoloader --no-interaction"; then
        die "composer install failed (see its output above). Code was updated but database migrations have not run. Investigate before running the app."
    fi
    success "composer dependencies refreshed."
}

reload_php_fpm() {
    # Belt-and-suspenders: php-hardening.ini ships
    # opcache.validate_timestamps=1 specifically so a self-update's changed
    # files get picked up without this step — but reloading here means
    # updated code is guaranteed live immediately after this script exits,
    # rather than after opcache's next timestamp-revalidation window.
    #
    # The PHP version is NOT assumed (deploy/install.sh provisions whatever
    # PHP_VERSION says at install time, which changes over time — an install
    # from before 2026-09-28 is on 8.4, a fresh one now is on 8.5): detect
    # the box's own running php-fpm service the same way deploy/harden.sh
    # already does, via `php -v`'s own major.minor, rather than hardcode one.
    local php_ver php_full php_fpm_svc="" cand tried=""
    php_ver="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    php_full="$(php -r 'echo PHP_VERSION;' 2>/dev/null | grep -oE '^[0-9]+\.[0-9]+\.[0-9]+' || true)"
    if [[ -z "${php_ver}" ]]; then
        warn "Could not detect the running PHP version (php -v failed); skipping the php-fpm reload. Reload it yourself: systemctl reload php<version>-fpm."
        return 0
    fi
    # A distro package names its unit php<major.minor>-fpm (php8.5-fpm); a PHP built from source here runs as
    # php<major.minor.patch>-fpm (php8.5.12-fpm). Try the full-version name first, then the short one, and reload
    # whichever is actually running.
    for cand in ${php_full:+"php${php_full}-fpm"} "php${php_ver}-fpm"; do
        tried+="${tried:+, }${cand}"
        if service_is_active "${cand}"; then php_fpm_svc="${cand}"; break; fi
    done
    if [[ -z "${php_fpm_svc}" ]]; then
        warn "No active php-fpm unit found (tried: ${tried}); skipping reload (nothing to reload). If PHP-FPM runs under another unit name, reload it yourself so opcache drops the old bytecode."
        return 0
    fi
    announce "Reloading ${php_fpm_svc} to drop any opcache-cached pre-update bytecode."
    systemctl reload "${php_fpm_svc}"
    success "${php_fpm_svc} reloaded."
}

# The instant "Run now" service keeps the code it started with, so it is restarted after an update (docs/INSTANT_RUN.md). Only where it is set up.
restart_instant_delivery() {
    [[ -f /etc/systemd/system/rivetit-instant.service ]] && command_exists systemctl || return 0
    systemctl try-restart rivetit-instant.service || warn "Could not restart rivetit-instant; run: systemctl restart rivetit-instant"
}

# The trust check below is the same text as in deploy/apply-web-routes.sh (tests/web_routes_trust.php keeps them identical).
# BEGIN trust-check
# rivetit_path_trusted PATH: succeeds only when PATH, what it resolves to, and every parent directory of both are owned by root
# and not writable by group or others. On failure it prints why. (Test hook: a non-root test run may name another trusted owner.)
rivetit_path_trusted() {
    local p="$1" want=0 stop="/" q d u m
    if [[ "${RIVETIT_ROUTES_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then want="${RIVETIT_TRUST_UID:-0}"; stop="${RIVETIT_TRUST_STOP:-/}"; fi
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
# END trust-check

# apply_web_routes(): a release can need a new nginx route (Remote MCP sign-in, kiosk links, ...). Routes live in one shared file that
# deploy/apply-web-routes.sh keeps current. THIS SCRIPT NEVER APPLIES THEM, because it runs as root and the app tree is normally owned
# by the web user: it will only run the apply tool when the tool and everything it loads (and every parent directory) is root-owned and
# not group/world writable, and then only as a DRY RUN that shows the diff and prints the exact command to apply it after a human has
# read it. Otherwise it just prints the command. Never fatal.
apply_web_routes() {
    local domain cmd rc=0 cand why f untrusted="" tool_dir script="" out
    domain="$(sed -n "s/^\\\$config_base_url = ['\"]\\([^'\"]*\\)['\"];.*/\\1/p" "${APP_DIR}/config.php" 2>/dev/null | head -n1)"
    domain="${domain%%:*}"
    if ! command_exists nginx || [[ ! -d /etc/nginx/sites-enabled ]]; then
        info "Web server routes: nginx is not managed here (Docker/Apache install?); skipping."
        return 0
    fi
    if [[ ! -f "${APP_DIR}/deploy/apply-web-routes.sh" ]]; then
        info "Web server routes: this release has no deploy/apply-web-routes.sh; skipping."
        return 0
    fi
    if [[ -z "${domain}" || ! "${domain}" =~ ^[A-Za-z0-9.-]+$ ]]; then
        warn "Web server routes: could not read this site's domain from ${APP_DIR}/config.php. When ready, review with: sudo ${RIVETIT_TRUSTED_DIR}/deploy/apply-web-routes.sh --domain <your domain> --dry-run"
        return 0
    fi
    cmd="sudo ${RIVETIT_TRUSTED_DIR}/deploy/apply-web-routes.sh --domain ${domain} --dry-run"
    # The root-owned copy of the tools or a root-owned checkout may be run; a web-writable one may not. lib/common.sh: only a full
    # install counts, not the few files an older release could copy there by themselves.
    for cand in /usr/local/lib/rivetit "${APP_DIR}"; do
        untrusted=""
        for f in deploy/apply-web-routes.sh deploy/lib/common.sh deploy/lib/web_routes_tool.php src/Ops/NginxConf.php src/Ops/WebRoutes.php src/Ops/WebRoutesConverter.php deploy/templates/rivetit-locations.conf; do
            if ! why="$(rivetit_path_trusted "${cand}/${f}")"; then untrusted="${why}"; break; fi
        done
        if [[ -z "${untrusted}" ]]; then script="${cand}/deploy/apply-web-routes.sh"; break; fi
    done
    if [[ "$(id -u)" -ne 0 || -z "${script}" ]]; then
        warn "Web server routes were NOT applied by this update (on purpose: ${untrusted:-not running as root}). A release may add routes; review and apply them with:"
        warn "    ${cmd}"
        warn "  (then the --yes-diff-sha command it prints). To have updates check this by themselves, install the root-owned copy of the tools: docs/DEPLOYMENT.md, Running the server tools as root."
        return 0
    fi
    announce "Checking the web server routes with the root-owned tool (dry run, nothing is changed)."
    out="$(rivetit_unlocked "${script}" --domain "${domain}" --dry-run 2>&1)" || rc=$?
    printf '%s\n' "${out}"
    if [[ "${rc}" -ne 0 ]]; then
        warn "Web server routes could not be checked (exit ${rc}). The update itself is complete. Look at the message above, then run: ${cmd}"
    elif grep -q '^DIFF-SHA: ' <<< "${out}"; then
        warn "The web server routes are out of date. Read the diff above, then apply it with the command printed above (--yes-diff-sha ...). This update did not change nginx."
    else
        success "Web server routes are current."
    fi
    return 0
}

main() {
    parse_args "$@"
    require_root "$@"
    if [[ "${REFRESH_ONLY}" -eq 1 ]]; then
        [[ -n "${APP_DIR}" && "${APP_DIR}" == /* && -d "${APP_DIR}" ]] || die "--refresh-tooling needs an existing absolute --app-dir."
        [[ -n "${TRUST_COMMIT}" ]] || die "--refresh-tooling needs --trust-commit=<40-character commit id>."
        refresh_trusted_copy || die "Could not refresh ${RIVETIT_TRUSTED_DIR}/deploy from ${TRUST_COMMIT}; nothing was changed."
        success "Refreshed ${RIVETIT_TRUSTED_DIR}/deploy from commit ${TRUST_COMMIT}."
        [[ "${RMM_REFRESH_FAILED}" -eq 0 ]] || die "The RMM PostgreSQL scripts are still missing (see above); the pre-update backup, root timers and restores run as root fail until the printed command has run."
        exit 0
    fi
    validate_args
    setup_logging
    ensure_trusted_tooling

    info "=== RivetIT update starting for ${APP_DIR} ==="

    # OWNER is intentionally a plain (non-local) global here, set by
    # determine_owner() and read by every run_*() step below — same
    # single-script "populated later in main()" convention install.sh uses
    # for DB_PASSWORD, not a scoping accident.
    determine_owner
    run_preflight
    run_pre_update_backup
    ignore_git_filemode "${APP_DIR}" "${OWNER}"

    run_git_pull
    run_composer_install
    remove_config_leftovers
    run_db_migrations
    # Existing installs gain the dedicated Redis instance on their next update (idempotent, never fatal).
    ensure_rivetit_redis "${SCRIPT_DIR}/templates"
    reload_php_fpm
    restart_instant_delivery
    apply_web_routes
    # deploy/ itself may have changed in this update. The root-owned copy the timers run is refreshed ONLY from the commit the operator named.
    refresh_trusted_copy || warn "Could not refresh ${RIVETIT_TRUSTED_DIR}/deploy from ${TRUST_COMMIT}; the update itself is done. Re-run: sudo ${RIVETIT_TRUSTED_DIR}/deploy/update.sh --app-dir=${APP_DIR} --refresh-tooling --trust-commit=<id>"

    success "=== Update complete for ${APP_DIR} ==="
}

main "$@"
