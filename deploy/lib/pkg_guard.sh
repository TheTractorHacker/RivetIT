#!/usr/bin/env bash
# Checks made before a package or a repository is touched. Sourced by the deploy scripts that install packages; the caller provides die().
# PKG_GUARD_ROOT: tests only (never as root), a folder that stands for "/" where the data folder, /proc and the server programs are read.

_pg_root() { if [[ "${EUID}" -ne 0 ]]; then printf '%s' "${PKG_GUARD_ROOT:-}"; fi; }

# _pg_packages PATTERN...: "name version" of every matching package that has files on this system (a removed one that left only settings does not).
_pg_packages() {
    { dpkg-query -W -f='${db:Status-Status} ${Package} ${Version}\n' "$@" 2>/dev/null || true; } \
        | awk '$1 != "not-installed" && $1 != "config-files" && NF >= 2 { print $2, $3 }'
}

# pkg_guard_mariadb_packages: the installed MariaDB server packages.
pkg_guard_mariadb_packages() { _pg_packages 'mariadb-server' 'mariadb-server-[0-9]*' | awk '{ print $1 }'; }

_pg_has_mariadb() {
    local r
    r="$(_pg_root)"
    [[ -n "$(pkg_guard_mariadb_packages)" || -x "${r}/usr/sbin/mariadbd" ]]
}

# _pg_owned_by_mariadb PATH: the program is MariaDB's (MariaDB before 10.5 calls its server mysqld too).
_pg_owned_by_mariadb() { { dpkg-query -S "$1" 2>/dev/null || true; } | grep -q '^mariadb'; }

# pkg_guard_mysql_signs: one line for each sign of a MySQL (or Percona) server on this system; nothing when there is none.
pkg_guard_mysql_signs() {
    local r name version d real v p comm exe list
    r="$(_pg_root)"

    while read -r name version; do
        [[ -n "${name}" && "${version,,}" != *mariadb* ]] || continue
        echo "package ${name} ${version} is installed"
    done < <(_pg_packages 'mysql-server' 'mysql-server-*' 'mysql-community-server' 'mysql-community-server-*' 'mysql-commercial-server*' \
                          'mysql-cluster-*server*' 'percona-server-server*' 'percona-xtradb-cluster' 'percona-xtradb-cluster-server*' 'percona-xtradb-cluster-full*')

    list=("${r}/usr/sbin/mysqld" "${r}/usr/libexec/mysqld" "${r}/usr/local/mysql/bin/mysqld" "${r}"/usr/local/mysql*/bin/mysqld "${r}"/opt/mysql/*/bin/mysqld)
    [[ -n "${r}" ]] || { d="$(command -v mysqld 2>/dev/null || true)"; [[ -z "${d}" ]] || list+=("${d}"); }
    local seen=" "
    for d in "${list[@]}"; do
        [[ -x "${d}" && ! -d "${d}" ]] || continue
        real="$(readlink -f -- "${d}" 2>/dev/null || printf '%s' "${d}")"
        [[ "${seen}" != *" ${real} "* ]] || continue
        seen+="${real} "
        [[ "${real##*/}" != mariadbd* ]] || continue
        v="$(timeout 20 "${d}" --version 2>/dev/null || true)"
        [[ "${v}" != *MariaDB* ]] || continue
        ! _pg_owned_by_mariadb "${d}" || continue
        echo "the server program ${d#"${r}"} is there${v:+ (${v##*/})}"
    done

    for p in "${r}"/proc/[0-9]*; do
        comm="$(cat "${p}/comm" 2>/dev/null || true)"
        [[ "${comm}" == mysqld ]] || continue
        exe="$(readlink "${p}/exe" 2>/dev/null || true)"
        exe="${exe% (deleted)}"
        [[ "${exe##*/}" != mariadbd* ]] || continue
        ! _pg_owned_by_mariadb "${exe:-/usr/sbin/mysqld}" || continue
        echo "a mysqld process is running (process ${p##*/})"
        break
    done

    # A listening database port or socket with no MariaDB server here to own it (the server may run from anywhere, a container included).
    if ! _pg_has_mariadb; then
        if { cat "${r}/proc/net/tcp" "${r}/proc/net/tcp6" 2>/dev/null || true; } | awk '$4 == "0A" && $2 ~ /:(0CEA|8124)$/ { found = 1 } END { exit !found }'; then
            echo "something is listening on the MySQL port (3306 or 33060)"
        elif awk '$4 == "00010000" && $8 ~ /\/mysqld?\.sock$/ { found = 1 } END { exit !found }' "${r}/proc/net/unix" 2>/dev/null; then
            echo "something is listening on a MySQL socket"
        fi
    fi

    # The data folder: MySQL 8 keeps mysql.ibd in it; MariaDB always has aria_log_control.
    d="${r}/var/lib/mysql"
    if [[ -e "${d}/mysql.ibd" ]]; then
        echo "/var/lib/mysql holds MySQL data"
    elif [[ -d "${d}" ]] && ! _pg_has_mariadb && [[ -n "$(find -H "${d}" -mindepth 1 -maxdepth 1 ! -name lost+found -print -quit 2>/dev/null)" ]]; then
        if [[ ! -e "${d}/aria_log_control" ]] && ! grep -qsi mariadb "${d}/mariadb_upgrade_info" "${d}/mysql_upgrade_info"; then
            echo "/var/lib/mysql is not empty and is not MariaDB's"
        fi
    fi
}

# pkg_guard_no_mysql ADVICE: stops, before anything changes, on a system with a MySQL server or its data.
pkg_guard_no_mysql() {
    local signs
    signs="$(pkg_guard_mysql_signs)"
    [[ -z "${signs}" ]] || die "This server already has MySQL, or another database server or its data: ${signs//$'\n'/; }. This installer sets up MariaDB and does not touch an existing database server. Nothing was changed. $1"
}

# pkg_guard_without_installed_mariadb PACKAGE...: the list, one per line, without mariadb-server when a MariaDB server is already installed
# (it is kept at the version it has).
pkg_guard_without_installed_mariadb() {
    local p have
    have="$(pkg_guard_mariadb_packages)"
    for p in "$@"; do
        [[ "${p}" == mariadb-server && -n "${have}" ]] && continue
        printf '%s\n' "${p}"
    done
}

# pkg_guard_apt APT-GET-ARGUMENTS...: works the step out without doing it (apt-get -s) and stops if it would remove any package, or move an
# installed MariaDB server to another major version without a "yes". PKG_GUARD_MAY_REMOVE: package names a removal step is meant to remove.
# The real command must still be given --no-remove (a step that only removes excepted).
pkg_guard_apt() {
    local out gone="" name major answer
    if ! out="$(LC_ALL=C DEBIAN_FRONTEND=noninteractive apt-get -s "$@" 2>&1)"; then
        apt-get update -qq || true
        out="$(LC_ALL=C DEBIAN_FRONTEND=noninteractive apt-get -s "$@" 2>&1)" \
            || die "apt cannot work out this step (apt-get -s $*): $(tail -n 8 <<<"${out}" | tr '\n' ' ') Nothing was installed or removed. Fix what apt reports, then run this again."
    fi
    while read -r name; do
        [[ -n "${name}" && " ${PKG_GUARD_MAY_REMOVE:-} " != *" ${name} "* ]] || continue
        gone+="${gone:+ }${name}"
    done < <(awk '$1 == "Remv" || $1 == "Purg" { print $2 }' <<<"${out}" | sort -u)
    [[ -z "${gone}" ]] || die "Stopped: this step would remove packages from this server: ${gone}. Nothing was installed or removed. Use another server, or remove or replace those packages yourself first if you no longer need them."

    # "Inst mariadb-server [1:10.11.13-1] (1:11.4.5-1 ...)": an installed server changing its major version (the first two numbers).
    major="$(awk '$1 == "Inst" && $2 ~ /^mariadb-server(-core)?(-[0-9.]+)?$/ && $3 ~ /^\[/ {
            old = substr($3, 2, length($3) - 2); new = substr($4, 2)
            sub(/^[0-9]+:/, "", old); sub(/^[0-9]+:/, "", new)
            split(old, o, /[.+~-]/); split(new, n, /[.+~-]/)
            if (o[1] "." o[2] != n[1] "." n[2]) { print o[1] "." o[2] " to " n[1] "." n[2]; exit }
        }' <<<"${out}")"
    [[ -n "${major}" ]] || return 0
    [[ "${NON_INTERACTIVE:-0}" != 1 && -t 0 ]] \
        || die "Stopped: this step would upgrade MariaDB from ${major}. An unattended run does not upgrade it. Nothing was installed or removed. Back up the database and upgrade MariaDB yourself, or run this in a terminal."
    read -r -p "This step would upgrade MariaDB from ${major}, for every database on this server. Back them up first. Upgrade? [y/N] " answer || answer=""
    [[ "${answer}" =~ ^[Yy]([Ee][Ss])?$ ]] || die "Stopped; nothing was installed or removed."
}
