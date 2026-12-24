#!/usr/bin/env bash
# Where PHP comes from when Ubuntu's own archive is too old. ppa:ondrej/php is frozen and gets no more PHP security updates; its packages
# moved to https://packages.sury.org/php/. Sourced by install.sh; the caller provides die(), info() and warn().
# Nothing here ever switches a server from the PPA: that is the administrator's step (php_repo_ppa_commands).
# PHP_REPO_ROOT: tests only (never as root), a folder that stands for "/".

SURY_PHP_URI="https://packages.sury.org/php/"
SURY_KEYRING_URL="https://packages.sury.org/debsuryorg-archive-keyring.deb"
SURY_KEY_FINGERPRINT="15058500A0235D97F5D10063B188E2B695BD4743"
SURY_KEYRING="/usr/share/keyrings/debsuryorg-archive-keyring.gpg"
PHP_REPO_ADDED=0
PHP_REPO_KEYRING_NEW=0

_pr_root() { if [[ "${EUID}" -ne 0 ]]; then printf '%s' "${PHP_REPO_ROOT:-}"; fi; }

# _pr_sources_matching REGEX: the apt source files with an enabled entry whose address matches. Only reads; a file it cannot read is skipped.
_pr_sources_matching() {
    local re="$1" r f
    r="$(_pr_root)"
    for f in "${r}/etc/apt/sources.list" "${r}"/etc/apt/sources.list.d/*.list "${r}"/etc/apt/sources.list.d/*.sources; do
        [[ -f "${f}" && -r "${f}" ]] || continue
        if [[ "${f}" == *.sources ]]; then
            # deb822: stanzas end at an empty line; "Enabled: no" switches one off; URIs may continue on indented lines.
            RE="${re}" awk '
                function end_stanza() { if (!off && uris ~ ENVIRON["RE"]) found = 1; off = 0; uris = ""; field = "" }
                /^#/ { next }
                /^[[:space:]]*$/ { end_stanza(); next }
                /^[^[:space:]]/ { field = tolower($0); sub(/:.*/, "", field) }
                field == "uris" { line = $0; sub(/^[^[:space:]:]+:/, "", line); uris = uris " " line " " }
                field == "enabled" && tolower($0) ~ /:[[:space:]]*(no|false|off|0)[[:space:]]*$/ { off = 1 }
                END { end_stanza(); exit !found }
            ' "${f}" 2>/dev/null || continue
        else
            { grep -E '^[[:space:]]*deb(-src)?[[:space:]]' "${f}" 2>/dev/null || true; } | sed 's/[[:space:]]#.*$//' | grep -E -- "${re}" >/dev/null || continue
        fi
        printf '%s\n' "${f#"${r}"}"
    done
}

# php_repo_frozen_files: the apt source files that still use ppa:ondrej/php.
php_repo_frozen_files() { _pr_sources_matching 'ppa\.launchpad(content)?\.net/ondrej/php(/|[[:space:]]|$)'; }

# php_repo_ppa_commands CODENAME: what the administrator runs to get off the frozen PPA.
php_repo_ppa_commands() {
    case "$1" in
        resolute)
            echo "  sudo add-apt-repository --remove ppa:ondrej/php && sudo apt update" ;;
        noble|jammy)
            printf '  %s\n' "sudo apt update" "sudo apt install debsuryorg-repository-php" "sudo add-apt-repository --remove ppa:ondrej/php" \
                "sudo apt update" "sudo apt upgrade      # read the list before you answer yes" "sudo systemctl restart php8.5-fpm" ;;
        *)
            echo "  See https://packages.sury.org/php/README.txt for the supported source, then: sudo add-apt-repository --remove ppa:ondrej/php && sudo apt update" ;;
    esac
}

# php_repo_frozen_notice CODENAME: says so when the frozen PPA is still configured. Changes nothing and never fails.
php_repo_frozen_notice() {
    local files
    files="$(php_repo_frozen_files || true)"
    [[ -n "${files}" ]] || return 0
    warn "This server still uses ppa:ondrej/php (${files//$'\n'/, }). That PPA is frozen: PHP from it gets no more security updates. Nothing is switched automatically; run these yourself:"
    php_repo_ppa_commands "$1" >&2
}

# php_repo_tested_system OS_ID CODENAME: the releases this installer is tested on.
php_repo_tested_system() { [[ "$1" == ubuntu && ( "$2" == noble || "$2" == resolute ) ]]; }

# php_repo_untested_system PACKAGE...: any other system goes on only when every PHP package is already installed, or offered by the sources
# the owner configured. No repository is added there. Uses the caller's package_installed().
php_repo_untested_system() {
    local p missing=""
    for p in "$@"; do
        package_installed "${p}" || apt-cache show "${p}" >/dev/null 2>&1 || missing+="${missing:+ }${p}"
    done
    [[ -z "${missing}" ]] || die "This system is not Ubuntu 24.04 or 26.04 and PHP ${PHP_VERSION:-8.5} is not there (missing: ${missing}). Install it from a source you trust, then run the installer again, or use Ubuntu 26.04 or 24.04. No repository was added."
    warn "This system is not Ubuntu 24.04 or 26.04 and is NOT TESTED. PHP ${PHP_VERSION:-8.5} is already there, so the install goes on; no PHP repository is added, and keeping PHP updated is your job."
}

# php_repo_require_sury OS_ID CODENAME: stops unless this is a system packages.sury.org is added on. Called before anything is changed for it.
php_repo_require_sury() {
    [[ "$2" != resolute ]] || die "Ubuntu 26.04 has PHP ${PHP_VERSION:-8.5} in its own repositories, but apt does not offer it here. Check this server's Ubuntu sources and run 'apt-get update'. No third-party repository is added on 26.04."
    [[ "$1" == ubuntu && "$2" == noble ]] || die "PHP ${PHP_VERSION:-8.5} is not in this system's repositories, and this installer adds ${SURY_PHP_URI} on Ubuntu 24.04 only. Supported: Ubuntu 26.04 and 24.04. No repository was added."
}

# _pr_check_keyring EXTRACTED_DIR WORK_DIR: every key file the package would install holds the expected signing key and no other.
_pr_check_keyring() {
    local x="$1" work="$2" f got n=0
    [[ -f "${x}${SURY_KEYRING}" ]] || return 1
    mkdir -m 700 "${work}/gnupg" || return 1
    while IFS= read -r f; do
        [[ -f "${f}" && ! -L "${f}" ]] || return 1
        got="$(gpg --homedir "${work}/gnupg" --batch --quiet --show-keys --with-colons "${f}" 2>/dev/null \
            | awk -F: '$1 == "pub" { p = 1; next } p && $1 == "fpr" { print $10; p = 0 }')" || return 1
        [[ "${got}" == "${SURY_KEY_FINGERPRINT}" ]] || return 1
        n=$((n + 1))
    done < <(find "${x}/usr/share/keyrings" "${x}/etc/apt/trusted.gpg.d" ! -type d 2>/dev/null)
    [[ "${n}" -gt 0 ]]
}

# php_repo_add_sury CODENAME: adds packages.sury.org with its keyring package. Before installing it, the key files it ships are checked to
# hold the expected signing key and no other. That check says nothing about the rest of the package: dpkg -i runs its scripts as root, so
# the trust is HTTPS to packages.sury.org.
# Needs curl, ca-certificates and gpg. A source for it that is already there is left alone, so running this again changes nothing.
php_repo_add_sury() {
    local codename="$1" r list
    r="$(_pr_root)"
    list="${r}/etc/apt/sources.list.d/php.sources"
    if [[ -n "$(_pr_sources_matching 'packages\.sury\.org/php')" ]]; then
        info "${SURY_PHP_URI} is already configured."
        return 0
    fi
    [[ ! -e "${list}" ]] || die "/etc/apt/sources.list.d/php.sources already exists and is not an enabled ${SURY_PHP_URI} source. It was left as it is and no repository was added. Look at it, then run the installer again."
    [[ "$(dpkg-query -W -f='${Status}' debsuryorg-archive-keyring 2>/dev/null || true)" == "install ok installed" ]] || PHP_REPO_KEYRING_NEW=1
    (
        work="$(mktemp -d)" || die "Could not create a temporary folder. No repository was added."
        trap 'rm -rf "${work}"' EXIT
        curl -fsSL --proto '=https' --proto-redir '=https' --connect-timeout 20 --max-time 120 -o "${work}/keyring.deb" "${SURY_KEYRING_URL}" \
            || die "Could not download ${SURY_KEYRING_URL}. No repository was added."
        dpkg-deb -x "${work}/keyring.deb" "${work}/x" || die "The download from ${SURY_KEYRING_URL} is not a Debian package. No repository was added."
        _pr_check_keyring "${work}/x" "${work}" \
            || die "The signing key in the downloaded keyring package is not ${SURY_KEY_FINGERPRINT}. The package was NOT installed and no repository was added."
        DEBIAN_FRONTEND=noninteractive dpkg -i "${work}/keyring.deb" || die "Could not install the keyring package. No repository was added."
    ) || exit 1
    mkdir -p "${list%/*}"
    printf 'Types: deb\nURIs: %s\nSuites: %s\nComponents: main\nSigned-By: %s\n' "${SURY_PHP_URI}" "${codename}" "${SURY_KEYRING}" > "${list}"
    chmod 644 "${list}"
    PHP_REPO_ADDED=1
}

# php_repo_remove_added: takes back what php_repo_add_sury added in this run (used when the install step after it is refused).
php_repo_remove_added() {
    [[ "${PHP_REPO_ADDED}" -eq 1 ]] || return 0
    rm -f "$(_pr_root)/etc/apt/sources.list.d/php.sources"
    [[ "${PHP_REPO_KEYRING_NEW}" -ne 1 ]] || dpkg --purge debsuryorg-archive-keyring \
        || warn "Could not remove the keyring package again: run 'dpkg --purge debsuryorg-archive-keyring'."
    PHP_REPO_ADDED=0
}
