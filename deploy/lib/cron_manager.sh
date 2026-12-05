#!/usr/bin/env bash
# RivetIT Cron Manager privileged helper: one shared installer (IT-DS-cronmgr).
#
# Sourced by deploy/install.sh (install_cron_manager_helper) and by deploy/install-cron-manager.sh, so both do exactly the same thing.
# rivetit_install_cron_manager DOMAIN APP_DIR [SRC_DIR]
#   - installs SRC_DIR/cron_schedule.py as /usr/local/sbin/rivetit-cron-schedule (root:root 0755)
#   - writes /etc/rivetit/cron-manager-<site>.json (root:root 0644) with app_root and the instance name
#   - writes the single argument-free sudoers rule to /etc/sudoers.d/rivetit-cron-<site> (validated with visudo -cf, 0440 root:root)
# Idempotent. Needs info/success/die from lib/common.sh. Test hook (non-root + RIVETIT_TRUST_TEST_NONROOT=1 only): the three
# RIVETIT_CRONMGR_* directories below.

rivetit_cron_manager_safe_name() { printf '%s' "$1" | tr -c 'a-zA-Z0-9' '-'; }

rivetit_install_cron_manager() {
    local domain="$1" app_dir="$2" src_dir="${3:-}" safe_name config_file config_temp sudoers_file sudoers_temp
    local sbin_dir="/usr/local/sbin" etc_dir="/etc/rivetit" sudoers_dir="/etc/sudoers.d" owner=(-o root -g root)
    [[ -n "${src_dir}" ]] || src_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    if [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 ]]; then
        sbin_dir="${RIVETIT_CRONMGR_SBIN:-${sbin_dir}}"; etc_dir="${RIVETIT_CRONMGR_ETC:-${etc_dir}}"
        sudoers_dir="${RIVETIT_CRONMGR_SUDOERS:-${sudoers_dir}}"; owner=()
    fi
    [[ -n "${domain}" && -n "${app_dir}" && -d "${app_dir}" ]] || die "Cron Manager: a domain and an existing application directory are required"
    [[ -f "${src_dir}/cron_schedule.py" ]] || die "Cron Manager: ${src_dir}/cron_schedule.py is missing"
    safe_name="$(rivetit_cron_manager_safe_name "${domain}")"
    config_file="${etc_dir}/cron-manager-${safe_name}.json"
    sudoers_file="${sudoers_dir}/rivetit-cron-${safe_name}"

    install "${owner[@]}" -m 0755 "${src_dir}/cron_schedule.py" "${sbin_dir}/rivetit-cron-schedule"
    install -d "${owner[@]}" -m 0755 "${etc_dir}"
    config_temp="$(mktemp)"
    # -I: isolated mode (no cwd / PYTHON* on sys.path); root must not import a json.py planted in the operator's current directory (review IR13)
    python3 -I - "${app_dir}" "${safe_name}" > "${config_temp}" <<'PY'
import json
import os
import sys
print(json.dumps({'app_root': os.path.realpath(sys.argv[1]), 'instance': sys.argv[2]}))
PY
    install "${owner[@]}" -m 0644 "${config_temp}" "${config_file}"
    rm -f "${config_temp}"

    sudoers_temp="$(mktemp)"
    # One argument-free rule: the helper validates every argument itself (deploy/cron_schedule.py), so no
    # sudoers wildcard is needed. Same file name as older installs, so a re-run replaces the old '--set <site> *' rule.
    {
        printf 'Defaults!/usr/local/sbin/rivetit-cron-schedule env_reset, !setenv\n'
        printf 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/rivetit-cron-schedule\n'
    } > "${sudoers_temp}"
    chmod 0440 "${sudoers_temp}"
    visudo -cf "${sudoers_temp}" || { rm -f "${sudoers_temp}"; die "Invalid Cron Manager sudoers rule"; }
    install "${owner[@]}" -m 0440 "${sudoers_temp}" "${sudoers_file}"
    rm -f "${sudoers_temp}"
    success "Cron Manager can edit schedules for ${domain}."
}
