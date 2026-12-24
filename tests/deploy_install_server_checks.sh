#!/usr/bin/env bash
# The checks deploy/ makes before it installs packages (lib/pkg_guard.sh): a MySQL server, a step that would remove packages or move MariaDB
# to another major version. Stubbed dpkg-query / apt-get and a made-up system folder; nothing on this machine is read or changed.
set -uo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="${here}/.."
d="$(mktemp -d)"
trap 'rm -rf "${d}"' EXIT
fail=0
ok() { echo "ok   $1"; }
bad() { echo "FAIL $1: ${2:-}"; fail=1; }
has() { if grep -qF -- "$3" <<<"$2"; then ok "$1"; else bad "$1" "$2"; fi; }
is() { if [[ "$2" == "$3" ]]; then ok "$1"; else bad "$1" "got '$2', expected '$3'"; fi; }

[[ "${EUID}" -ne 0 ]] || { echo "SKIP: run as an ordinary user (the made-up system folder is not honoured for root)"; exit 77; }

mkdir "${d}/bin"
cat > "${d}/bin/dpkg-query" <<'STUB'
#!/usr/bin/env bash
# fixture lines in $PKGS: name status version
if [[ "$1" == "-S" ]]; then grep -qxF -- "$2" "${OWNED}" 2>/dev/null && { echo "mariadb-server-core: $2"; exit 0; }; exit 1; fi
fmt="$2"; shift 2
rc=1
while read -r name status version; do
    for pat in "$@"; do
        # shellcheck disable=SC2053
        if [[ "${name}" == ${pat} ]]; then
            rc=0
            if [[ "${fmt}" == *db:Status-Status* ]]; then echo "${status} ${name} ${version}"; else printf 'install ok %s' "${status}"; fi
            break
        fi
    done
done < "${PKGS}"
exit "${rc}"
STUB
cat > "${d}/bin/apt-get" <<'STUB'
#!/usr/bin/env bash
echo "apt-get $*" >> "${CALLS}"
[[ "$1" != "-s" ]] || { cat "${SIM}" 2>/dev/null; exit "${SIM_RC:-0}"; }
exit 0
STUB
cat > "${d}/bin/apt-cache" <<'STUB'
#!/usr/bin/env bash
exit "${APT_CACHE_RC:-0}"
STUB
cat > "${d}/bin/add-apt-repository" <<'STUB'
#!/usr/bin/env bash
echo "add-apt-repository $*" >> "${CALLS}"
STUB
chmod +x "${d}/bin/"*
export PATH="${d}/bin:${PATH}" PKGS="${d}/pkgs" CALLS="${d}/calls" SIM="${d}/sim" OWNED="${d}/owned" NON_INTERACTIVE=1

system() { rm -rf "${d}/root"; mkdir -p "${d}/root/var/lib/mysql" "${d}/root/usr/sbin" "${d}/root/proc/net"; : > "${PKGS}"; : > "${CALLS}"; : > "${SIM}"; : > "${OWNED}"; export PKG_GUARD_ROOT="${d}/root"; }
guard() { bash -c 'set -euo pipefail; die() { echo "DIE $*"; exit 1; }; source "$1"; shift; "$@"' _ "${repo}/deploy/lib/pkg_guard.sh" "$@" 2>&1; }
program() { printf '#!/bin/sh\necho "%s"\n' "$2" > "${d}/root/$1"; chmod +x "${d}/root/$1"; }
refused() { local out rc; out="$(guard pkg_guard_no_mysql "ADVICE")"; rc=$?; if [[ ${rc} -eq 1 && "${out}" == *"Nothing was changed. ADVICE"* && "${out}" == *"$2"* ]]; then ok "refused: $1"; else bad "refused: $1" "${rc} ${out}"; fi; }
accepted() { local out rc; out="$(guard pkg_guard_no_mysql "ADVICE")"; rc=$?; if [[ ${rc} -eq 0 && -z "${out}" ]]; then ok "accepted: $1"; else bad "accepted: $1" "${rc} ${out}"; fi; }
LISTEN='  0: 0100007F:0CEA 00000000:0000 0A 00000000:00000000 00:00000000 00000000   999        0 1 1'

system; accepted "an empty server"
system; mkdir "${d}/root/var/lib/mysql/lost+found"; accepted "a data folder with only lost+found"
system; echo "mysql-common installed 5.8+1.1" > "${PKGS}"; echo "mysql-client-8.0 installed 8.0.41" >> "${PKGS}"; echo "mysql-server config-files 8.0" >> "${PKGS}"; accepted "MySQL client libraries and a removed server's leftovers"
for p in mysql-server mysql-server-8.0 mysql-server-core-8.4 mysql-community-server percona-server-server percona-xtradb-cluster-server; do
    system; echo "${p} installed 8.0.1" > "${PKGS}"; refused "package ${p}" "package ${p}"
done
system; echo "mysql-server half-configured 8.4.0" > "${PKGS}"; refused "a half-installed MySQL server" "package mysql-server"
system; program usr/sbin/mysqld "/usr/sbin/mysqld  Ver 8.4.6 (MySQL Community Server - GPL)"; refused "a MySQL server program" "server program /usr/sbin/mysqld"
system; program usr/sbin/mariadbd "mariadbd Ver 10.11"; ln -s mariadbd "${d}/root/usr/sbin/mysqld"; accepted "MariaDB's mysqld name"
system; program usr/sbin/mysqld "mysqld  Ver 10.3.39-MariaDB"; accepted "an older MariaDB called mysqld"
system; mkdir -p "${d}/root/proc/77"; echo mysqld > "${d}/root/proc/77/comm"; ln -s /usr/sbin/mysqld "${d}/root/proc/77/exe"; refused "a running mysqld" "process 77"
system; mkdir -p "${d}/root/proc/78"; echo mysqld > "${d}/root/proc/78/comm"; ln -s /usr/sbin/mariadbd "${d}/root/proc/78/exe"; accepted "a running MariaDB"
system; echo "${LISTEN}" > "${d}/root/proc/net/tcp"; refused "something on port 3306" "listening on the MySQL port"
system; echo "${LISTEN}" > "${d}/root/proc/net/tcp"; echo "mariadb-server installed 1:10.11.13" > "${PKGS}"; accepted "MariaDB listening on its port"
system; : > "${d}/root/var/lib/mysql/ibdata1"; refused "a data folder that is not MariaDB's" "is not MariaDB's"
system; : > "${d}/root/var/lib/mysql/ibdata1"; : > "${d}/root/var/lib/mysql/mysql.ibd"; echo "mariadb-server installed 1:10.11.13" > "${PKGS}"; refused "MySQL 8 data beside MariaDB" "holds MySQL data"
system; : > "${d}/root/var/lib/mysql/aria_log_control"; : > "${d}/root/var/lib/mysql/ibdata1"; accepted "MariaDB data left behind"
system; : > "${d}/root/var/lib/mysql/ibdata1"; echo "mariadb-server installed 1:10.11.13" > "${PKGS}"; accepted "an installed MariaDB and its data"

# ---- the package list and the simulated step
system
is "without MariaDB, mariadb-server stays in the list" "$(guard pkg_guard_without_installed_mariadb nginx mariadb-server | paste -sd' ')" "nginx mariadb-server"
echo "mariadb-server-10.11 installed 1:10.11.13" > "${PKGS}"
is "an installed MariaDB is left alone" "$(guard pkg_guard_without_installed_mariadb nginx mariadb-server | paste -sd' ')" "nginx"
sim() { system; printf '%s\n' "$@" > "${SIM}"; }
sim "Inst nginx (1.24 Ubuntu)"; guard pkg_guard_apt install -y nginx >/dev/null; is "a step that only adds goes on" "$?" 0
sim "Remv mysql-server [8.0.41]" "Remv apache2 [2.4]" "Inst mariadb-server (1:10.11 Ubuntu)"
out="$(guard pkg_guard_apt install -y nginx)"; is "a removal stops" "$?" 1; has "the packages are named" "${out}" "remove packages from this server: apache2 mysql-server."
is "nothing was run but the simulation" "$(grep -v '^apt-get -s ' "${CALLS}")" ""
sim "Purg docker.io [27]"; PKG_GUARD_MAY_REMOVE=docker.io guard pkg_guard_apt purge -y docker.io >/dev/null; is "the removal that was asked for goes on" "$?" 0
sim "Purg docker.io [27]" "Remv docker-compose-v2 [2]"; out="$(PKG_GUARD_MAY_REMOVE=docker.io guard pkg_guard_apt purge -y docker.io)"; is "a removal beyond it stops" "$?" 1
sim "Inst mariadb-server [1:10.11.13-0ubuntu0.24.04.1] (1:11.4.5+maria~ubu2404 MariaDB [amd64])"
out="$(guard pkg_guard_apt install -y x)"; is "an unattended run does not upgrade MariaDB" "$?" 1; has "both versions are named" "${out}" "from 10.11 to 11.4"
sim "Inst mariadb-server-core [1:10.11.13-0ubuntu0.24.04.1] (1:10.11.14-0ubuntu0.24.04.1 Ubuntu [amd64])"; guard pkg_guard_apt install -y x >/dev/null; is "a patch release is not a major upgrade" "$?" 0
sim "E: broken"; out="$(SIM_RC=100 guard pkg_guard_apt install -y x)"; is "a step apt cannot work out stops" "$?" 1

# ---- install.sh: install_packages, and where the MySQL check stands
fn() { sed -n "/^$1() {/,/^}/p" "${repo}/deploy/install.sh"; }
run_install() {
    bash -c 'set -euo pipefail
        die() { echo "DIE $*"; exit 1; }; info() { :; }; warn() { :; }; success() { :; }; announce() { :; }
        source "$1"; source "${1%/*}/php_repo.sh"; eval "$2"
        package_installed() { [[ "$1" != nginx && "$1" != php* ]]; }
        ensure_service() { :; }; service_is_active() { return 0; }
        PHP_VERSION=8.5 OS_ID=ubuntu OS_CODENAME=noble REQUIRED_BASE_PACKAGES=(nginx mariadb-server) REQUIRED_PHP_PACKAGES=(php8.5-fpm)
        install_packages' _ "${repo}/deploy/lib/pkg_guard.sh" "$(fn check_packages; fn apt_install_if_missing; fn install_packages)" 2>&1
}
sim "Remv mysql-server [8.0]"; out="$(APT_CACHE_RC=1 run_install)"; is "install.sh stops on a removal" "$?" 1
is "no repository is added" "$(grep -c add-apt-repository "${CALLS}")" 0
is "nothing is installed" "$(grep -E '^apt-get (install|remove|purge)' "${CALLS}")" ""
sim "Inst nginx (1.24 Ubuntu)"; out="$(run_install)"; is "install.sh installs when nothing is removed" "$?" 0
has "and tells apt never to remove" "$(cat "${CALLS}")" "apt-get install -y --no-remove nginx"
bare="$(grep -nE 'apt-get (-[a-zA-Z-]+ )*install ' "${repo}/deploy/install.sh" "${repo}/deploy/harden.sh" "${repo}/deploy/setup-build-host.sh" \
    | grep -E '(DEBIAN_FRONTEND|run_or_log|^[^#]*:[[:space:]]+apt-get)' | grep -v -- '--no-remove' || true)"
is "every install command refuses removals" "${bare}" ""
at() { fn main | grep -nE "$1" | head -n 1 | cut -d: -f1; }
guard_line="$(at '^ *(pkg_guard_no_mysql|refuse_mysql_server)')"
for later in setup_logging install_packages rivetit_bootstrap_root; do
    line="$(at "^ *${later}")"
    [[ -z "${line}" ]] || { if [[ -n "${guard_line}" && "${guard_line}" -lt "${line}" ]]; then ok "MySQL is checked before ${later}"; else bad "MySQL is checked before ${later}" "${guard_line} ${line}"; fi; }
done

exit "${fail}"
