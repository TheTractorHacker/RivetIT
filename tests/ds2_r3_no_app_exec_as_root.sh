#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# IT-DS-twin-R3: root-run deploy tooling (backup, restore, restore_admin_zip, restore_drill, update, lib/*) never executes or requires code
# from the web-writable application tree except through as_app_user / sudo -u OWNER / runuser. Static scan + the one allowed exception.
cd "$(dirname "$0")/.." || exit 1
fail=0
files=(deploy/backup.sh deploy/restore.sh deploy/restore_drill.sh deploy/restore_admin_zip.sh deploy/update.sh deploy/full-restore-deploy.sh deploy/lib/common.sh deploy/lib/backup_extras.sh deploy/lib/offsite.sh)
app='(\$\{APP_DIR\}|\$APP_DIR|\$\{app_dir\}|\$\{app\})'
hits="$(grep -nE "(php|bash|sh|source|\\.)[[:space:]]+[\"']?${app}/|^[[:space:]]*[\"']?${app}/(vendor|src|includes|cron|scripts|plugins|deploy)[^ ]*\"?[[:space:]]|require[^;]*vendor/autoload|\\$\\(\"?${app}/(vendor|scripts|deploy)" "${files[@]}" \
  | grep -vE '^\S+:[0-9]+:[[:space:]]*#' | grep -vE 'as_app_user|sudo -u|runuser|(^|:)[[:space:]]*(die|warn|info|error|echo|announce|success|printf|log) |cmd="sudo ' || true)"
# allowed: update.sh runs the installer (bash "${inst}") - from the root-owned copy when it is protected, else the bootstrap copy it is installing
allowed='deploy/update.sh:[0-9]+:.*bash "\$\{inst\}"'
bad="$(grep -vE "${allowed}" <<<"${hits}" | grep -v '^$' || true)"
if [[ -n "${bad}" ]]; then echo "FAIL root executes application-tree code without as_app_user:"; echo "${bad}"; fail=1; else echo "PASS no root execution of application-tree code outside as_app_user/sudo -u"; fi
# the vendor RMM scripts only through the root-owned copies
grep -qE 'rivetit_rmm_script rmm-postgres-backup.sh' deploy/lib/backup_extras.sh && grep -qE 'rivetit_rmm_script rmm-postgres-restore.sh' deploy/lib/common.sh && echo "PASS RMM PostgreSQL scripts come from rivetit_rmm_script" || { echo "FAIL rmm scripts not via rivetit_rmm_script"; fail=1; }
! grep -nE '"\$\{APP_DIR\}/vendor/rivet/rivet-core/scripts/rmm-postgres-(backup|restore)\.sh"[^)]*(>|<|\|)' deploy/*.sh deploy/lib/*.sh | grep -vE 'rivetit_rmm_script|RIVETIT_ALLOW' && echo "PASS no direct vendor rmm-postgres-*.sh execution" || { echo "FAIL direct vendor script"; fail=1; }
# the key file validation (vendor/autoload) runs as the app user
awk '/^install_key_file\(\)/,/^}/' deploy/lib/common.sh | grep -q 'as_app_user "${APP_DIR}" php -r .require' && echo "PASS install_key_file loads vendor/autoload.php as the app user" || { echo "FAIL install_key_file autoload"; fail=1; }
exit ${fail}
