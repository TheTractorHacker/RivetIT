#!/usr/bin/env bash
# RivetIT — fresh company installer.
#
# Stands up a brand-new, standalone instance of this app on a fresh Ubuntu/
# Debian box, or adds ANOTHER company's independent instance (own vhost, own
# database, own database user) alongside one or more instances already
# running on the same box. This is NOT a multi-tenant installer — every
# company gets its own separate database and its own separate config.php.
#
# Usage:
#   sudo deploy/install.sh --domain=rivetit.example.com [options]
#   sudo deploy/install.sh --help
#
# See print_help() below for the full flag reference.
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

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./lib/common.sh
source "${SCRIPT_DIR}/lib/common.sh"
# shellcheck source=./lib/pkg_guard.sh
source "${SCRIPT_DIR}/lib/pkg_guard.sh"
# shellcheck source=./lib/php_repo.sh
source "${SCRIPT_DIR}/lib/php_repo.sh"
# shellcheck source=./lib/version_check.sh
source "${SCRIPT_DIR}/lib/version_check.sh"
# shellcheck source=./lib/cron_manager.sh
source "${SCRIPT_DIR}/lib/cron_manager.sh"
# shellcheck source=./lib/nginx_login_limit.sh
source "${SCRIPT_DIR}/lib/nginx_login_limit.sh"

# ---------------------------------------------------------------------------
# Constants
# ---------------------------------------------------------------------------
# The repository the project is published from today (the same one as
# APP_REPO_URL in includes/branding.php); change both when the project moves.
REPO_URL="https://github.com/TheTractorHacker/RivetIT.git"
REPO_BRANCH="production"
HAD_TOOLING=0; [[ ! -d /usr/local/lib/rivetit/deploy ]] || HAD_TOOLING=1   # before anything here installs the tools
AUTO_TOOLING=1
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
TEMPLATES_DIR="${SCRIPT_DIR}/templates"
LOG_FILE="/var/log/itflow-install.log"

# The PHP version fresh installs get. Bump this, not the individual
# references below (they all read this constant) — checked working
# (php -l on every app file, a representative page sweep with zero new
# warnings) on 2026-09-28 before adopting it here; see REBRANDING.md.
# An install that already exists keeps whatever PHP version it was
# provisioned with — deploy/update.sh and deploy/harden.sh both detect the
# box's actual running php-fpm version rather than assuming this constant,
# so bumping it here never affects them.
PHP_VERSION="8.5"
PHP_SOCK="/run/php/php${PHP_VERSION}-fpm.sock"

# Base packages needed regardless of PHP version. gettext-base provides
# envsubst (used to render the nginx vhost template); rsync is used when
# install.sh is run from inside an already-cloned checkout (see
# provision_app_code). redis-server backs live ticket/chat push, rate limits
# and job locks. The app expects it on 127.0.0.1:6380, not the package's
# default 6379, so ensure_rivetit_redis (deploy/lib/common.sh) starts a
# dedicated rivetit-redis instance there. The app degrades without Redis,
# but installing it here means a fresh install gets full functionality by
# default instead of a silent degrade nobody notices. All are near-universally preinstalled/packaged on Ubuntu, but are
# listed explicitly so a minimal/container base image still works.
REQUIRED_BASE_PACKAGES=(nginx mariadb-server certbot python3-certbot-nginx ufw fail2ban git composer openssl unattended-upgrades gettext-base rsync redis-server poppler-utils util-linux cron curl iproute2)

# poppler-utils (pdfinfo/pdftoppm/pdftotext/pdftohtml) and util-linux (prlimit) are run by the Training PDF
# lessons and the KB PDF import; without them every PDF upload fails with "not a readable PDF".

# php-mysqli is not a real package name — mysqli/pdo_mysql ship
# together in php-mysql. php-sodium does not exist either: libsodium has been
# a PHP core (bundled) extension since PHP 7.2, so it comes for free with
# php-common (a dependency of every package below) — nothing to list.
# php-opcache is ALSO bundled by default as of the 8.5 deb.sury.org build (it
# was still its own package for 8.4 and earlier) — confirmed empirically
# 2026-09-28 (`apt-cache policy php8.5-opcache` -> no such package, while
# `php8.5 -v` already reports "with Zend OPcache"); deliberately not listed
# for the same "comes bundled, would 404" reason as sodium above. If a
# future PHP_VERSION reintroduces a separate opcache package, add it back.
REQUIRED_PHP_PACKAGES=("php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-mysql" "php${PHP_VERSION}-curl" "php${PHP_VERSION}-gd" "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-intl" "php${PHP_VERSION}-xml" "php${PHP_VERSION}-zip" "php${PHP_VERSION}-bcmath")

# Every uploads/* subdirectory the application writes to. All but `kb` also
# appear in .gitignore, each normally holding a tracked `index.php` placeholder
# that denies directory listing.
#
# `kb` is the KB media tree - DOCX/PDF-imported inline images and article
# attachments. Until now nothing created it here and the importers relied on
# mkdirMissing() at first use, which makes the directory under PHP-FPM's umask
# instead of the ownership and mode set_file_permissions() applies to
# everything else. Creating it here puts it on the same footing. NOTE for
# whoever owns .gitignore: it still has no `uploads/kb/*` entry, so KB images
# imported in a git working copy show up as untracked files; that entry should
# land with the rest of this change.
UPLOAD_SUBDIRS=(contracts clients custom documents document_templates expenses kb recurring_tickets settings training users tmp tickets ticket_templates)

# ---------------------------------------------------------------------------
# Options (defaults — populated by parse_args)
# ---------------------------------------------------------------------------
DOMAIN=""
APP_DIR=""
DB_NAME=""
USE_EXISTING_KEYFILE_ARG=0   # IT-RT4: --use-existing-keyfile: with --keyfile, accept a key file that already exists (a re-run, or one placed first)
KEYFILE_ARG=""   # IT-RT3: --keyfile=<abs path>: a key file of this instance's own; unset = the host key ring (/etc/rivetit/keys.json), shared by its instances
PROXY_MODE=0
REAL_IP_WRITTEN=0
PROXY_CIDR=""   # IT-DS-29: address range(s) of the reverse proxy(ies) that connect to this box in --proxy-mode (set_real_ip_from)
SKIP_FIREWALL=0
SKIP_FAIL2BAN=0
SKIP_TLS=0
SKIP_DEPENDENCIES=0
NON_INTERACTIVE=0
CERTBOT_EMAIL=""
ADMIN_NAME=""
ADMIN_EMAIL=""
ADMIN_PASSWORD=""
LOCALE=""
TIMEZONE=""
CURRENCY=""
COMPANY_NAME=""
COUNTRY=""
ADDRESS=""
CITY=""
STATE=""
ZIP=""
PHONE=""
COMPANY_EMAIL=""
WEBSITE=""
RESTORE_FROM=""
RESTORE_PASSPHRASE_FILE=""
RESTORE_ALLOW_UNSIGNED=0
RESTORE_SETTINGS_KEY_FILE=""
RESTORE_ALLOW_UNAUTH=0
INSTALL_BACKUP_TIMERS=0
# RMM Agent Builder (deploy/setup-build-host.sh): "" = not decided (asked interactively, defaults to no unattended), 1 = install, 0 = skip.
# The unattended switch is the environment variable RIVETIT_WITH_BUILD_HOST=1|0 (the flags --with-build-host / --no-build-host win over it).
WITH_BUILD_HOST="${RIVETIT_WITH_BUILD_HOST:-}"
# Network path in front of the app. Empty = not given on the command line (asked, or defaulted below).
LOCAL_PROXIES=""
BEHIND_CLOUDFLARE=""
# 1 when the operator actually answered/passed the network path (as opposed to it being defaulted), so a
# re-run against an existing install never overwrites saved values with defaults.
NETWORK_EXPLICIT=0

# Populated later in main(), after DOMAIN/PROXY_MODE/SKIP_TLS are known.
NEED_CERTBOT=0
SSL_CERT_PATH=""
SSL_CERT_KEY_PATH=""
DB_PASSWORD=""

# ---------------------------------------------------------------------------
# Help / argument parsing
# ---------------------------------------------------------------------------
print_help() {
    cat <<'EOF'
RivetIT — fresh company installer

Usage:
  sudo deploy/install.sh --domain=<fqdn> [options]

Required:
  --domain=<fqdn>          Public hostname for this instance, e.g.
                            rivetit.example.com. Only [a-zA-Z0-9.-] allowed —
                            this value is interpolated into a generated
                            nginx config and shell commands.

Deployment options:
  --app-dir=<path>          Webroot for this instance (default: /var/www/<domain>)
  --db-name=<name>          MariaDB database + username (default: derived
                            from --domain, sanitized to [a-z0-9_])
  --keyfile=<abs path>      Key file of its own for this instance. The installer
                            creates it as root (root:www-data 0640, its folder
                            0750 if it has to create that) before the app
                            setup runs. A file that already exists is refused
                            unless --use-existing-keyfile is also given.
                            Not combinable with --restore-from (a restore puts
                            the backup's key file back; see restore.sh
                            --key-file-dest). Default (no --keyfile): the host's
                            key ring /etc/rivetit/keys.json, which the app
                            setup creates on the first install (as root: only
                            if /etc/rivetit already exists and is writable by
                            www-data; otherwise it warns and the install runs
                            on the config.php key until you create it with
                            deploy/keys.sh generate) and every later instance on
                            the box shares.
  --use-existing-keyfile    With --keyfile: use that file although it already
                            exists.
  --proxy-mode              This box sits behind an existing external reverse
                            proxy that already terminates public TLS
                            elsewhere. Skips certbot; generates a self-signed
                            backend cert instead, and configures the vhost so
                            nginx's own redirects stay relative (no internal
                            hostname/port ever leaks to an end user).
  --proxy-cidr=<list>       With --proxy-mode: comma-separated address(es) or CIDR range(s) of the reverse
                            proxy(ies) that connect to this box, e.g. 10.0.0.5 or 10.0.0.0/24. Used
                            for nginx set_real_ip_from so the login rate limit and fail2ban see the
                            real client address, not the proxy. Without it (or with --local-proxies=0)
                            no real_ip rules are written, and X-Forwarded-For is never trusted.
  --skip-tls                 Skip certbot AND proxy-mode's redirect tweaks —
                            serve a self-signed cert directly and leave real
                            TLS for you to configure later (e.g. no public
                            DNS yet). Implies --email is not required.
  --no-auto-tooling          Do not keep the root-owned tools in step with the app automatically
                             (they are then refreshed by hand, see deploy/README.md).
  --install-backup-timers    Also install systemd timers for the encrypted
                            backup (deploy/backup.sh, 02:30) and its restore
                            drill (deploy/restore_drill.sh, 03:30), creating
                            /etc/itflow/backup-passphrase if it does not exist
                            (COPY IT OFFLINE: without it the archives cannot be
                            opened). Off by default. Off-site copies switch on
                            by creating /etc/itflow/offsite.conf from
                            deploy/etc/offsite.conf.example. See
                            docs/RECOVERY_RUNBOOK.md.
  --with-build-host          Also install the RMM Agent Builder: build the agent .exe/.msi
                            on this server from the web UI (Administration > Agent
                            updates). Runs deploy/setup-build-host.sh, which installs
                            Docker and gives ONE account (rivetit-build) docker group
                            membership, which is root-equivalent for that account.
                            Needs a working https site (not --skip-tls). Can be added
                            later: sudo /usr/local/lib/rivetit/deploy/setup-build-host.sh --app-dir=<app>
  --no-build-host            Do not install it and do not ask. Without either flag an
                            interactive run asks [y/N]; an unattended run defaults to
                            no. Environment: RIVETIT_WITH_BUILD_HOST=1 or 0.
  --skip-firewall            Do not touch ufw.
  --skip-fail2ban             Do not touch fail2ban.
  --skip-dependencies         Do not install nginx, PHP, MariaDB, Redis, or
                            cron, and do not ask about it either — use this
                            when they are already provisioned the way you
                            want (a different PHP build, a managed database,
                            etc.) and everything else here (the app code,
                            vhost, TLS, hardening) should still be set up
                            against them. Without this flag, an interactive
                            run ASKS first ("Install dependencies? [Y/n]");
                            --non-interactive installs them by default,
                            exactly like today, unless this flag is also
                            given.
  --non-interactive           Fail instead of prompting for anything missing.
                            Requires --admin-name, --admin-email,
                            --admin-password, --locale, --timezone,
                            --currency, --company-name, --country, and
                            --email (unless --proxy-mode or --skip-tls).

Certificates:
  --email=<address>          Contact email for Let's Encrypt registration.
                            Required unless --proxy-mode or --skip-tls.

First admin user (optional — omitted values are prompted for interactively
unless --non-interactive):
  --admin-name=<name>
  --admin-email=<address>
  --admin-password=<password>   WARNING: exposed via `ps` while setup runs.
                            Omit this flag and answer the prompt instead
                            whenever you have an interactive terminal.

Network path (what sits in front of this app; used to record the real client
address instead of a proxy's — also editable later in Admin > Security):
  --local-proxies=<N>       Number of reverse proxies on YOUR side between the
                            internet (or Cloudflare) and this server, 0-10.
                            Do not count Cloudflare. 0 = users connect straight
                            to this box. Default: 1 with --proxy-mode, else 0.
  --cloudflare=<yes|no>     Whether public traffic arrives through Cloudflare.
                            Default: no.
                            Both are asked interactively when omitted, and
                            defaulted (not asked) with --non-interactive.

Company / localization details (optional — same prompt-if-omitted rule):
  --locale=<locale>              e.g. en_US
  --timezone=<tz>                 e.g. America/New_York
  --currency=<code>                e.g. USD
  --company-name=<name>
  --country=<name>
  --address=<address>
  --city=<city>
  --state=<state>
  --zip=<zip>
  --phone=<phone>
  --company-email=<address>
  --website=<url>

Restore onto this new box instead of a fresh company setup (--restore-from
required; every company/localization/admin-user option above is ignored and
not prompted for — the restored backup already has all of that):
  --restore-from=<path>            Path to EITHER a backup-*.tar.gz.enc
                            produced by deploy/backup.sh, OR an in-app
                            itflow_<timestamp>_*.zip from this app's own
                            Settings > Backup feature (detected by the
                            .zip extension) — handed off to restore.sh or
                            restore_admin_zip.sh respectively.
  --restore-passphrase-file=<path>  600-permission file holding the
                            passphrase that backup was encrypted with.
                            Always required with a backup-*.tar.gz.enc.
                            With a .zip, only required if an admin had a
                            backup passphrase set (Settings > Backup) when
                            that specific backup was taken — restore_admin_zip.sh
                            itself refuses clearly if the backup turns out
                            to need one and none was given; this installer
                            cannot know that ahead of time from the file
                            alone, so it never requires this flag for a
                            .zip, only passes it through when given.
  --allow-unsigned          (.zip only) Pass --allow-unsigned to restore_admin_zip.sh:
                            restore a zip whose HMAC signature is missing or does
                            not verify (zips made before signing existed, or an
                            install whose settings key was empty). Never the
                            default; only after verifying where the zip came from.
  --restore-even-if-version-unknown
                             Passed to the restore script: restore even when the backup's database version cannot be
                             compared with this code. A backup newer than this code is always refused.
  --settings-key-file=<path>  Pass --settings-key-file to restore.sh /
                            restore_admin_zip.sh: the file holding the original
                            config_settings_enc_key (the .settings-key sidecar
                            next to a backup.sh archive is found automatically;
                            a zip signed under a key you must supply needs this).
  --allow-unauthenticated   (backup-*.tar.gz.enc only) Pass --allow-unauthenticated
                            to restore.sh: accept an archive in the old,
                            unauthenticated format written before IT-DS-8.

  --help                           Show this help and exit.

Adding another company to a box that already runs a RivetIT
instance: re-run this exact script with a different --domain (and, if
sharing the box, a different --db-name). Already-installed packages and an
already-active firewall/fail2ban are detected and left alone.
EOF
}

parse_args() {
    local arg
    for arg in "$@"; do
        case "${arg}" in
            --domain=*)          DOMAIN="${arg#*=}" ;;
            --app-dir=*)         APP_DIR="${arg#*=}" ;;
            --db-name=*)         DB_NAME="${arg#*=}" ;;
            --keyfile=*)         KEYFILE_ARG="${arg#*=}" ;;
            --use-existing-keyfile) USE_EXISTING_KEYFILE_ARG=1 ;;
            --proxy-mode)        PROXY_MODE=1 ;;
            --skip-firewall)     SKIP_FIREWALL=1 ;;
            --skip-fail2ban)     SKIP_FAIL2BAN=1 ;;
            --skip-dependencies) SKIP_DEPENDENCIES=1 ;;
            --skip-tls)          SKIP_TLS=1 ;;
            --install-backup-timers) INSTALL_BACKUP_TIMERS=1 ;;
            --no-auto-tooling) AUTO_TOOLING=0 ;;
            --with-build-host)   WITH_BUILD_HOST=1 ;;
            --no-build-host)     WITH_BUILD_HOST=0 ;;
            --non-interactive)   NON_INTERACTIVE=1 ;;
            --email=*)           CERTBOT_EMAIL="${arg#*=}" ;;
            --admin-name=*)      ADMIN_NAME="${arg#*=}" ;;
            --admin-email=*)     ADMIN_EMAIL="${arg#*=}" ;;
            --admin-password=*)  ADMIN_PASSWORD="${arg#*=}" ;;
            --locale=*)          LOCALE="${arg#*=}" ;;
            --timezone=*)        TIMEZONE="${arg#*=}" ;;
            --currency=*)        CURRENCY="${arg#*=}" ;;
            --company-name=*)    COMPANY_NAME="${arg#*=}" ;;
            --country=*)         COUNTRY="${arg#*=}" ;;
            --address=*)         ADDRESS="${arg#*=}" ;;
            --city=*)             CITY="${arg#*=}" ;;
            --state=*)            STATE="${arg#*=}" ;;
            --zip=*)               ZIP="${arg#*=}" ;;
            --phone=*)              PHONE="${arg#*=}" ;;
            --company-email=*)   COMPANY_EMAIL="${arg#*=}" ;;
            --website=*)          WEBSITE="${arg#*=}" ;;
            --local-proxies=*)   LOCAL_PROXIES="${arg#*=}" ;;
            --proxy-cidr=*)      PROXY_CIDR="${arg#*=}" ;;
            --cloudflare=*)      BEHIND_CLOUDFLARE="${arg#*=}" ;;
            --restore-from=*)              RESTORE_FROM="${arg#*=}" ;;
            --restore-passphrase-file=*)   RESTORE_PASSPHRASE_FILE="${arg#*=}" ;;
            --allow-unsigned)              RESTORE_ALLOW_UNSIGNED=1 ;;
            --settings-key-file=*)         RESTORE_SETTINGS_KEY_FILE="${arg#*=}" ;;
            --allow-unauthenticated)       RESTORE_ALLOW_UNAUTH=1 ;;
            --restore-even-if-version-unknown) RESTORE_UNKNOWN_VERSION_OK=1 ;;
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

# add_opt_arg ARRAY_NAME FLAG VALUE — appends --FLAG=VALUE to the named
# array only when VALUE is non-empty. Deliberately not written as the more
# obvious `[[ -n "$value" ]] && arr+=(...)` — that bare form's exit status is
# 1 (false) whenever the condition doesn't hold, and under `set -e` a bare
# top-level `cond && action` statement with no trailing `|| ...` aborts the
# whole script the moment cond is false. Wrapping it in a real function with
# an `if` avoids that footgun at every call site below.
add_opt_arg() {
    local -n arr_ref="$1"
    local flag="$2" value="$3"
    if [[ -n "${value}" ]]; then
        local entry="--${flag}=${value}"
        arr_ref+=("${entry}")
    fi
}

validate_domain() {
    local d="$1"
    if [[ ! "${d}" =~ ^[a-zA-Z0-9.-]+$ ]]; then
        die "Invalid --domain '${d}': only letters, digits, '.' and '-' are allowed (this value is interpolated into a generated nginx config and shell commands)."
    fi
    if [[ "${d}" == .* || "${d}" == *. || "${d}" == -* || "${d}" == *- ]]; then
        die "Invalid --domain '${d}': must not start or end with '.' or '-'."
    fi
    if [[ "${d}" != *.* ]]; then
        warn "--domain '${d}' has no dot in it, which is unusual for a real hostname — proceeding anyway since it passes character validation."
    fi
}

# default_db_name(domain): lowercase the domain and replace every run of
# non-[a-z0-9] characters with a single underscore, trimming leading/
# trailing underscores. Guards against a leading digit (some MariaDB/MySQL
# tooling is unhappy with an unquoted identifier that starts with one) and
# caps the result at 32 characters, since this value doubles as the MariaDB
# username, not just the database name.
default_db_name() {
    local raw="$1" s
    s="$(printf '%s' "${raw}" | tr '[:upper:]' '[:lower:]' | sed -E 's/[^a-z0-9]+/_/g; s/_+/_/g; s/^_+//; s/_+$//')"
    if [[ -z "${s}" ]]; then
        s="rivetit"
    fi
    if [[ "${s}" =~ ^[0-9] ]]; then
        s="db_${s}"
    fi
    printf '%s' "${s:0:32}"
}

validate_restore_args() {
    # IT-RT4: --keyfile is checked here, at argument time (it used to fail at step 8, after the system was already changed)
    if [[ -n "${KEYFILE_ARG}" ]]; then
        [[ "${KEYFILE_ARG}" == /* ]] || die "--keyfile must be an absolute path (got '${KEYFILE_ARG}')."
        [[ -z "${RESTORE_FROM}" ]] || die "--keyfile cannot be combined with --restore-from: a restore puts the backup's own key file back (deploy/restore.sh --key-file-dest sets where)."
    elif [[ "${USE_EXISTING_KEYFILE_ARG}" -eq 1 ]]; then
        die "--use-existing-keyfile only applies together with --keyfile=<abs path>."
    fi
    if [[ -z "${RESTORE_FROM}" ]] && { [[ "${RESTORE_ALLOW_UNSIGNED}" -eq 1 || "${RESTORE_ALLOW_UNAUTH}" -eq 1 || "${RESTORE_UNKNOWN_VERSION_OK}" -eq 1 || -n "${RESTORE_SETTINGS_KEY_FILE}" ]]; }; then
        die "--allow-unsigned / --allow-unauthenticated / --settings-key-file / --restore-even-if-version-unknown only apply together with --restore-from."
    fi
    if [[ -n "${RESTORE_FROM}" || -n "${RESTORE_PASSPHRASE_FILE}" ]]; then
        [[ -n "${RESTORE_FROM}" ]] || die "--restore-passphrase-file was given without --restore-from — both are required together."
        [[ -f "${RESTORE_FROM}" ]] || die "--restore-from '${RESTORE_FROM}' does not exist."

        # The in-app backup .zip's own bytes are never encrypted, unlike
        # deploy/backup.sh's backup-*.tar.gz.enc (restore.sh) - only the
        # latter unconditionally needs a passphrase to decrypt it. A .zip's
        # backup-manifest.json MAY still be passphrase-encrypted (whenever
        # an admin had one set when that backup was taken) - restore_admin_zip.sh
        # itself is what actually knows, and refuses clearly if that specific
        # backup needs one and none was given, so this check stays permissive
        # for .zip either way.
        if [[ "${RESTORE_FROM}" != *.zip && -z "${RESTORE_PASSPHRASE_FILE}" ]]; then
            die "--restore-from was given without --restore-passphrase-file — both are required together (unless --restore-from ends in .zip, which only sometimes needs one - see --help)."
        fi
        if [[ "${RESTORE_FROM}" == *.zip && "${RESTORE_ALLOW_UNAUTH}" -eq 1 ]]; then
            die "--allow-unauthenticated applies to a backup-*.tar.gz.enc (restore.sh); an in-app .zip uses --allow-unsigned."
        fi
        if [[ "${RESTORE_FROM}" != *.zip && "${RESTORE_ALLOW_UNSIGNED}" -eq 1 ]]; then
            die "--allow-unsigned applies to an in-app .zip (restore_admin_zip.sh); a backup-*.tar.gz.enc uses --allow-unauthenticated."
        fi
        if [[ -n "${RESTORE_SETTINGS_KEY_FILE}" && ! -f "${RESTORE_SETTINGS_KEY_FILE}" ]]; then
            die "--settings-key-file '${RESTORE_SETTINGS_KEY_FILE}' does not exist."
        fi
        if [[ -n "${RESTORE_PASSPHRASE_FILE}" ]]; then
            [[ -f "${RESTORE_PASSPHRASE_FILE}" ]] || die "--restore-passphrase-file '${RESTORE_PASSPHRASE_FILE}' does not exist."
        fi
    fi
}

validate_non_interactive_requirements() {
    [[ "${NON_INTERACTIVE}" -eq 1 ]] || return 0

    local missing=()
    # Restoring a backup skips scripts/setup_cli.php's company/localization/
    # admin-user prompts entirely (run_app_restore uses --config-only
    # instead) — none of those flags apply, and requiring them here would
    # just be dead weight a restore-from-backup script has to pass anyway.
    if [[ -z "${RESTORE_FROM}" ]]; then
        [[ -n "${ADMIN_NAME}" ]]     || missing+=("--admin-name")
        [[ -n "${ADMIN_EMAIL}" ]]    || missing+=("--admin-email")
        [[ -n "${ADMIN_PASSWORD}" ]] || missing+=("--admin-password")
        [[ -n "${LOCALE}" ]]         || missing+=("--locale")
        [[ -n "${TIMEZONE}" ]]       || missing+=("--timezone")
        [[ -n "${CURRENCY}" ]]       || missing+=("--currency")
        [[ -n "${COMPANY_NAME}" ]]   || missing+=("--company-name")
        [[ -n "${COUNTRY}" ]]        || missing+=("--country")
    fi
    if [[ "${NEED_CERTBOT}" -eq 1 && -z "${CERTBOT_EMAIL}" ]]; then
        missing+=("--email")
    fi

    if [[ "${#missing[@]}" -gt 0 ]]; then
        die "--non-interactive requires the following flag(s), missing: ${missing[*]}"
    fi
}

# normalize_yes_no VALUE — prints 1 for yes-ish, 0 for no-ish, nothing (and returns 1) otherwise.
normalize_yes_no() {
    case "$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')" in
        y|yes|1|true|on)  echo 1 ;;
        n|no|0|false|off) echo 0 ;;
        *) return 1 ;;
    esac
}

validate_network_args() {
    if [[ -n "${PROXY_CIDR}" ]]; then
        [[ "${PROXY_MODE}" -eq 1 ]] || die "--proxy-cidr only makes sense with --proxy-mode."
        rivetit_valid_proxy_list "${PROXY_CIDR}" || die "--proxy-cidr must be a comma-separated list of IP addresses or CIDR ranges (IPv4 prefix /8 or longer; never 0.0.0.0/0): got '${PROXY_CIDR}'."
    fi
    if [[ -n "${LOCAL_PROXIES}" ]]; then
        [[ "${LOCAL_PROXIES}" =~ ^[0-9]+$ && "${LOCAL_PROXIES}" -le 10 ]] || die "--local-proxies must be a whole number from 0 to 10 (got: ${LOCAL_PROXIES})."
    fi
    if [[ -n "${BEHIND_CLOUDFLARE}" ]]; then
        BEHIND_CLOUDFLARE="$(normalize_yes_no "${BEHIND_CLOUDFLARE}")" || die "--cloudflare must be yes or no."
    fi
}

# Fills in LOCAL_PROXIES / BEHIND_CLOUDFLARE: asks on an interactive terminal, otherwise takes defaults.
collect_network_path() {
    local default_proxies=0
    [[ "${PROXY_MODE}" -eq 1 ]] && default_proxies=1
    if [[ -n "${LOCAL_PROXIES}" || -n "${BEHIND_CLOUDFLARE}" || ( "${NON_INTERACTIVE}" -eq 0 && -t 0 ) ]]; then
        NETWORK_EXPLICIT=1
    fi

    if [[ "${NON_INTERACTIVE}" -eq 0 && -t 0 ]]; then
        local answer=""
        if [[ -z "${LOCAL_PROXIES}" ]]; then
            while true; do
                read -r -p "How many reverse proxies on your side sit in front of this app (nginx, HAProxy, load balancer; not counting Cloudflare)? [${default_proxies}] " answer || true
                answer="${answer:-${default_proxies}}"
                if [[ "${answer}" =~ ^[0-9]+$ && "${answer}" -le 10 ]]; then
                    LOCAL_PROXIES="${answer}"
                    break
                fi
                echo "Please enter a whole number from 0 to 10."
            done
        fi
        if [[ -z "${BEHIND_CLOUDFLARE}" ]]; then
            while true; do
                read -r -p "Is Cloudflare in front of this app? [y/N] " answer || true
                if BEHIND_CLOUDFLARE="$(normalize_yes_no "${answer:-n}")"; then
                    break
                fi
                echo "Please answer yes or no."
            done
        fi
    fi

    LOCAL_PROXIES="${LOCAL_PROXIES:-${default_proxies}}"
    BEHIND_CLOUDFLARE="${BEHIND_CLOUDFLARE:-0}"
}

setup_logging() {
    touch "${LOG_FILE}"
    chmod 640 "${LOG_FILE}"
    chown root:root "${LOG_FILE}"
    # Everything from here on is both shown on the terminal and appended to
    # the logfile. set -x traces every command into that same log — except
    # around the one line in run_app_setup() that carries the DB/admin
    # passwords, which explicitly disables tracing for that single command.
    exec > >(tee -a "${LOG_FILE}") 2>&1
    set -x
}

# ---------------------------------------------------------------------------
# Step 1: packages
# ---------------------------------------------------------------------------
# check_packages PACKAGE...: what installing the missing ones would do, worked out before anything is installed (lib/pkg_guard.sh).
check_packages() {
    local pkg
    local -a wanted=()
    for pkg in "$@"; do
        package_installed "${pkg}" || wanted+=("${pkg}")
    done
    [[ "${#wanted[@]}" -eq 0 ]] || pkg_guard_apt install -y "${wanted[@]}"
}

apt_install_if_missing() {
    local pkg missing=()
    for pkg in "$@"; do
        package_installed "${pkg}" || missing+=("${pkg}")
    done
    if [[ "${#missing[@]}" -gt 0 ]]; then
        pkg_guard_apt install -y "${missing[@]}"
        info "Installing packages: ${missing[*]}"
        # One retry after refreshing the package lists: a mirror that rotated a package out (404) between the
        # earlier `apt-get update` and now makes the first attempt fail on an otherwise healthy box.
        if ! DEBIAN_FRONTEND=noninteractive apt-get install -y --no-remove "${missing[@]}"; then
            warn "apt-get install failed; refreshing package lists and retrying once."
            apt-get update -qq
            DEBIAN_FRONTEND=noninteractive apt-get install -y --no-remove "${missing[@]}"
        fi
    else
        info "Requested packages already installed, skipping apt-get install for: $*"
    fi
}

# RivetIT needs MariaDB (its database updates do not run on MySQL). Refused before any package, repository or file is touched.
# With --skip-dependencies nothing is installed, so only the server program on this machine is looked at.
refuse_mysql_server() {
    local v="" d=""
    if [[ "${SKIP_DEPENDENCIES}" -ne 1 ]]; then
        pkg_guard_no_mysql "Use another server or a container without MySQL (Docker Compose, in README.md, runs MariaDB in its own container), or move to MariaDB first: docs/DEPLOYMENT.md, \"RivetIT needs MariaDB\"."
        return 0
    fi
    # MariaDB ships mariadbd; its version text can be set to anything, so the name is not judged when that is there
    { ! command -v mariadbd >/dev/null 2>&1 && [[ ! -x /usr/sbin/mariadbd ]]; } || return 0
    for d in "$(command -v mysqld || true)" /usr/sbin/mysqld /usr/local/mysql/bin/mysqld; do
        [[ -n "${d}" && -x "${d}" ]] && { v="$("${d}" --version 2>/dev/null || true)"; break; }
    done
    [[ -z "${v}" || "${v}" == *MariaDB* ]] || die "This machine runs MySQL (${v}). RivetIT needs MariaDB 10.6 or newer. Nothing was changed. Use a machine without MySQL, or move to MariaDB first: docs/DEPLOYMENT.md, \"RivetIT needs MariaDB\"."
}

install_packages() {
    info "Updating APT package index..."
    apt-get update -qq

    # An installed MariaDB server is left out of the list, so it keeps its version.
    local -a base=() first=()
    mapfile -t base < <(pkg_guard_without_installed_mariadb "${REQUIRED_BASE_PACKAGES[@]}")
    [[ "${#base[@]}" -eq "${#REQUIRED_BASE_PACKAGES[@]}" ]] || info "MariaDB is already installed: keeping it."
    # Checked before any package or repository is added. PHP is part of it when the configured repositories have it.
    php_repo_tested_system "${OS_ID}" "${OS_CODENAME}" || php_repo_untested_system "${REQUIRED_PHP_PACKAGES[@]}"
    first=("${base[@]}")
    if apt-cache show "php${PHP_VERSION}-fpm" >/dev/null 2>&1; then first+=("${REQUIRED_PHP_PACKAGES[@]}"); fi
    check_packages "${first[@]}"

    if php_repo_tested_system "${OS_ID}" "${OS_CODENAME}" && ! apt-cache show "php${PHP_VERSION}-fpm" >/dev/null 2>&1; then
        # Ubuntu 24.04 only; 26.04 stops here, with no third-party repository added (lib/php_repo.sh).
        php_repo_require_sury "${OS_ID}" "${OS_CODENAME}"
        announce "Adding ${SURY_PHP_URI} to provide PHP ${PHP_VERSION} (Ubuntu 24.04's own PHP is 8.3). It also carries newer builds of some system libraries; installing PHP upgrades the ones it needs."
        apt_install_if_missing ca-certificates curl gpg
        php_repo_add_sury "${OS_CODENAME}"
        if ! ( apt-get update -qq || die "apt-get update failed with the new source."
               apt-cache show "php${PHP_VERSION}-fpm" >/dev/null 2>&1 || die "apt still does not offer php${PHP_VERSION}-fpm (is packages.sury.org reachable?)."
               check_packages "${base[@]}" "${REQUIRED_PHP_PACKAGES[@]}" ); then
            php_repo_remove_added
            apt-get update -qq || true
            die "Stopped before installing PHP. A repository added by this run was removed again."
        fi
    fi

    apt_install_if_missing "${base[@]}" "${REQUIRED_PHP_PACKAGES[@]}"

    # Installing a package does not always start/enable it (and definitely
    # doesn't on a re-run where it was already installed) — make sure the
    # five services this instance needs are actually up before we lean on
    # them below.
    if ! service_is_active "php${PHP_VERSION}-fpm"; then
        systemctl enable --now "php${PHP_VERSION}-fpm"
    fi
    if ! service_is_active mariadb; then
        systemctl enable --now mariadb
    fi
    if ! service_is_active nginx; then
        systemctl enable --now nginx
    fi
    if ! service_is_active cron; then
        systemctl enable --now cron
    fi
}

# ---------------------------------------------------------------------------
# Step 2: application code
# ---------------------------------------------------------------------------
provision_app_code() {
    if [[ -f "${APP_DIR}/functions.php" && -f "${APP_DIR}/db.sql" ]]; then
        info "Application code already present at ${APP_DIR}; skipping clone/copy."
        return 0
    fi

    if [[ -e "${APP_DIR}" ]] && [[ -n "$(ls -A "${APP_DIR}" 2>/dev/null)" ]]; then
        die "${APP_DIR} already exists, is non-empty, and does not look like a RivetIT checkout (missing functions.php/db.sql). Refusing to overwrite it — remove it first or choose a different --app-dir."
    fi

    mkdir -p "$(dirname "${APP_DIR}")"

    if [[ -d "${REPO_ROOT}/.git" ]]; then
        # This exact file's own directory tree contains .git two levels up —
        # install.sh is running from inside an already-cloned checkout, so a
        # company that already has the code locally doesn't need network
        # access to GitHub. .git itself is deliberately copied along with
        # everything else so scripts/update_cli.php's `git pull` keeps
        # working against the new copy.
        info "Running from inside an existing checkout (${REPO_ROOT}); copying it to ${APP_DIR} instead of cloning from GitHub."
        mkdir -p "${APP_DIR}"
        # /uploads/ and /backups/ are EXCLUDED even though they may contain
        # real, non-git-tracked data: if ${REPO_ROOT} is itself a live
        # instance (e.g. an admin adding a second company by running
        # /var/www/company1.com/deploy/install.sh --domain=company2.com),
        # those two directories are where company1's actual client
        # files/contracts/ticket attachments and encrypted DB backups live —
        # copying them into a brand-new company's webroot would leak one
        # customer's data straight into another's install. setup_upload_dirs
        # (called right after this) recreates empty per-instance uploads/
        # subdirectories; backups/ is likewise recreated empty.
        rsync -a \
            --exclude='/config.php' \
            --exclude='/node_modules/' \
            --exclude='/.beta_db_pw' \
            --exclude='/keystore_base64.txt' \
            --exclude='/.claude/' \
            --exclude='/uploads/' \
            --exclude='/backups/' \
            "${REPO_ROOT}/" "${APP_DIR}/"
    else
        info "Cloning ${REPO_URL} (branch: ${REPO_BRANCH}) into ${APP_DIR}..."
        git clone --branch "${REPO_BRANCH}" --single-branch "${REPO_URL}" "${APP_DIR}"
    fi

    if [[ -f "${APP_DIR}/composer.json" ]] && command_exists composer; then
        info "Installing PHP dependencies via composer..."
        # RivetCore (rivet/rivet-core) is installed from its GitHub repository, so the server needs outbound access to github.com.
        if ! ( cd "${APP_DIR}" && composer install --no-dev --optimize-autoloader --no-interaction ); then
            die "composer install failed. RivetCore is downloaded from github.com: check that this server can reach it, then re-run the installer."
        fi
    fi
}

# detect_web_user(): the account the PHP-FPM pool this installer set up runs as (the account that owns the application tree and that
# application code must be dropped to), from the pool file, defaulting to the Debian/Ubuntu www-data. Never from file ownership.
detect_web_user() {
    local pool="/etc/php/${PHP_VERSION}/fpm/pool.d/www.conf" u=""
    [[ "${RIVETIT_TRUST_TEST_NONROOT:-}" == "1" && "${EUID}" -ne 0 && -n "${RIVETIT_PHP_POOL_FILE:-}" ]] && pool="${RIVETIT_PHP_POOL_FILE}"   # test hook
    [[ -r "${pool}" ]] && u="$(sed -n -E 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*([A-Za-z_][A-Za-z0-9_-]*)[[:space:]]*$/\1/p' "${pool}" | head -n 1)"
    [[ -n "${u}" ]] || u="www-data"
    [[ "${u}" == "www-data" ]] || warn "The PHP-FPM pool runs as '${u}', but this installer owns the application tree as www-data; recording '${u}' as the web user."
    printf '%s' "${u}"
}

# record_web_user(): write the root-owned web-user record that backup.sh / restore*.sh / the drill read (deploy/install-trusted-tooling.sh
# --web-user), as soon as the account exists. Without it every root-run tool refuses to run application code (review IR15).
record_web_user() {
    local u; u="$(detect_web_user)"
    id -u -- "${u}" >/dev/null 2>&1 || die "The web user '${u}' does not exist (is php-fpm installed?); cannot record it for the backup/restore tooling."
    bash "${SCRIPT_DIR}/install-trusted-tooling.sh" --web-user-only --web-user="${u}" \
        || die "Could not record '${u}' as the web user (see above); the backup and restore tools would refuse to run."
    success "Recorded '${u}' as the application account for the root-run tooling."
}

setup_upload_dirs() {
    info "Ensuring uploads/ and backups/ directories exist..."
    local d
    # Only the folders: set_file_permissions() adds the index.php placeholders once the tree belongs to the web user.
    for d in "${UPLOAD_SUBDIRS[@]}"; do
        rivetit_in_dir "${APP_DIR}" "${APP_DIR}/uploads/${d}" true || die "Cannot create ${APP_DIR}/uploads/${d}: it, or a folder above it, is a link or not a folder."
    done
    rivetit_in_dir "${APP_DIR}" "${APP_DIR}/backups" true || die "Cannot create ${APP_DIR}/backups: it is a link or not a folder."
}

# IT-RT18: config.php is made 640 by the web user itself (setup_cli.php already created it www-data-owned): root never chmod/chowns a name the web
# user can swap for a symlink to another file.
install_fix_config_perms() {
    local c="${APP_DIR}/config.php"
    [[ -f "${c}" && ! -L "${c}" ]] || return 0
    command -v runuser >/dev/null 2>&1 || die "runuser is required to set permissions on ${c} without following a web-planted link."
    ( cd / && rivetit_unlocked runuser -u www-data -- chmod 640 "${c}" ) || warn "Could not set 640 on ${c}."  # IT-RT20: www-data owns it (set_file_permissions chowns the literal www-data)
}

set_file_permissions() {
    info "Setting ownership (www-data:www-data) and permissions under ${APP_DIR}..."
    chown -R www-data:www-data "${APP_DIR}"
    # IT-RT19/RT20: the listing-denying index.php placeholders (most are tracked in git; the installer does not copy uploads/) are created by the web
    # user, never by root by name inside a tree the web user owns (a planted symlink would be followed).
    local _pd
    for _pd in "${UPLOAD_SUBDIRS[@]}"; do
        if [[ -d "${APP_DIR}/uploads/${_pd}" && ! -L "${APP_DIR}/uploads/${_pd}" && ! -e "${APP_DIR}/uploads/${_pd}/index.php" && ! -L "${APP_DIR}/uploads/${_pd}/index.php" ]]; then
            ( cd / && rivetit_unlocked runuser -u www-data -- touch "${APP_DIR}/uploads/${_pd}/index.php" ) || warn "Could not create ${APP_DIR}/uploads/${_pd}/index.php."
        fi
    done
    # IT-RT20: as the web user from /: it owns the tree after the chown, so a link it plants is never followed by root.
    ( cd / && rivetit_unlocked runuser -u www-data -- find -P "${APP_DIR}" -xdev ! -type l -type d -exec chmod 750 {} + ) || warn "Could not normalise directory modes under ${APP_DIR}."
    ( cd / && rivetit_unlocked runuser -u www-data -- find -P "${APP_DIR}" -xdev ! -type l -type f -exec chmod 640 {} + ) || warn "Could not normalise file modes under ${APP_DIR}."

    # Re-widen exactly what the app needs to write to or execute directly.
    # IT-RT18: never through a symlink the web user planted (chmod -R follows a command-line symlink): refuse it, and walk with find -P -xdev.
    local _d
    for _d in uploads backups; do
        if [[ -L "${APP_DIR}/${_d}" ]]; then die "${APP_DIR}/${_d} is a symlink; refusing to widen permissions through it. Remove it and re-run."; fi
        # IT-RT19: as the web user (it owns the tree after the chown above): find lists, then acts, so a root chmod could be aimed at another file in between.
        [[ -d "${APP_DIR}/${_d}" ]] && { ( cd / && rivetit_unlocked runuser -u www-data -- find -P "${APP_DIR}/${_d}" -xdev ! -type l -exec chmod u+rwX,g+rwX {} + ) || warn "Could not widen ${APP_DIR}/${_d}."; }
    done
    # Where a restore from the setup wizard (the web user) puts files that do not belong in uploads/: outside the web root, private to it.
    [[ -d /var/lib/rivetit ]] || install -d -m 0755 /var/lib/rivetit
    install -d -m 0700 -o www-data -g www-data /var/lib/rivetit/restore-quarantine

    # u+x,g+x only (not a bare +x, which would also grant other-execute on
    # top of the 640 these files already have from the chmod above — a
    # readable-only-by-owner/group file gaining other-execute is harmless in
    # practice here since "other" still can't read it to run it, but it's
    # unintended and easy to avoid).
    if [[ -f "${APP_DIR}/scripts/setup_cli.php" ]]; then
        ( cd / && rivetit_unlocked runuser -u www-data -- chmod u+x,g+x "${APP_DIR}/scripts/setup_cli.php" )
    fi
    if [[ -f "${APP_DIR}/scripts/update_cli.php" ]]; then
        ( cd / && rivetit_unlocked runuser -u www-data -- chmod u+x,g+x "${APP_DIR}/scripts/update_cli.php" )
    fi
    if [[ -d "${APP_DIR}/deploy" ]]; then
        ( cd / && rivetit_unlocked runuser -u www-data -- find -P "${APP_DIR}/deploy" -maxdepth 1 -name '*.sh' ! -type l -exec chmod u+x,g+x {} + )
    fi
    if [[ -d "${APP_DIR}/vendor/rivet/rivet-core/scripts" ]]; then
        ( cd / && rivetit_unlocked runuser -u www-data -- find -P "${APP_DIR}/vendor/rivet/rivet-core/scripts" -maxdepth 1 -name '*.sh' ! -type l -exec chmod u+x,g+x {} + )
    fi
    if [[ -d "${APP_DIR}/cron" ]]; then
        ( cd / && rivetit_unlocked runuser -u www-data -- find -P "${APP_DIR}/cron" -maxdepth 1 -name '*.php' ! -type l -exec chmod u+x,g+x {} + )
    fi
    success "Ownership and permissions set."
}

# ---------------------------------------------------------------------------
# Step 3: database
# ---------------------------------------------------------------------------
provision_database() {
    # Once config.php exists, the app-level setup this DB feeds into
    # (run_app_setup, below) has either already completed or refuses to
    # run again — so re-provisioning here on a later re-run of this script
    # would do nothing useful and (worse, see the ALTER USER below) would
    # reset a live, in-use password out from under a working config.php.
    if [[ -f "${APP_DIR}/config.php" ]]; then
        info "config.php already exists in ${APP_DIR}; leaving the existing database/user/password as-is."
        return 0
    fi

    # No config.php: a new install, or a re-run after one that failed before writing it. A user or database left by that run gets the new
    # password and grants, but only when nothing else is using them.
    local existing
    existing="$(mysql -u root -N -e "SELECT (SELECT COUNT(*) FROM mysql.user WHERE user = '${DB_NAME}') + (SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '${DB_NAME}')")"
    [[ "${existing}" == 0 ]] || db_account_reusable "${APP_DIR}" "${DB_NAME}"
    # "_" is a wildcard in a grant's database name (ex_com would also cover exacom): escape it.
    local db_grant="${DB_NAME//_/\\_}"

    info "Provisioning MariaDB database and user '${DB_NAME}'..."

    local defaults_file
    defaults_file="$(mktemp)"
    chmod 600 "${defaults_file}"
    register_tmpfile "${defaults_file}"
    # Fresh Ubuntu/Debian mariadb-server installs authenticate root@localhost
    # via unix_socket (no password) when connected as the OS root user,
    # which install.sh already is (require_root). This file exists so the
    # invocation below never needs `-p<password>` on argv even if that
    # assumption ever stops holding on some box.
    cat > "${defaults_file}" <<'EOF'
[client]
user=root
EOF

    # The name alone never refuses a server (a proxy or --version= can rewrite it): MySQL is a server that answers and has none of MariaDB's own.
    local server_version executable aria
    server_version="$(mysql --defaults-extra-file="${defaults_file}" -N -e 'SELECT VERSION()' 2>/dev/null || true)"
    if [[ "${server_version}" != *MariaDB* ]]; then
        executable="$(mysql --defaults-extra-file="${defaults_file}" --comments -N -e 'SELECT 0 /*M! +1 */' 2>/dev/null || true)"
        aria="$(mysql --defaults-extra-file="${defaults_file}" -N -e "SHOW VARIABLES LIKE 'aria_block_size'" 2>/dev/null)" || aria="unknown"
        if [[ -n "${server_version}" && "${executable}" == "0" && -z "${aria}" ]]; then
            die "The database server is MySQL (it reports ${server_version}). RivetIT needs MariaDB 10.6 or newer. No database was created."
        elif [[ "${executable}" != "1" && ( -z "${aria}" || "${aria}" == "unknown" ) ]]; then
            warn "Could not tell whether this database server is MariaDB (it reports '${server_version}'). RivetIT needs MariaDB 10.6 or newer; going on."
        fi
    fi

    # Least privilege: SELECT/INSERT/UPDATE/DELETE for normal operation, plus
    # CREATE/ALTER/DROP/INDEX because the app's own versioned migration
    # runner (admin/database_updates.php, invoked via scripts/update_cli.php
    # --update_db) executes live schema changes as this same app-level user
    # — and because db.sql's own CREATE TABLE statements need them for this
    # initial import. Deliberately NOT granted: anything on *.*, and no
    # SUPER/FILE/PROCESS/GRANT OPTION. The user is bound to 'localhost' only.
    # CREATE VIEW: RivetCore migration 0047 and the rpt_* views of DB 2.6.210/2.6.238; SHOW VIEW: backups dump the views and
    # Administration > Reporting reads their definitions. No migration creates triggers, routines or events.
    mysql --defaults-extra-file="${defaults_file}" <<SQL || die "Database/user provisioning failed for '${DB_NAME}'."
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS '${DB_NAME}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
-- CREATE USER IF NOT EXISTS silently no-ops (and does NOT update the
-- password) when '${DB_NAME}'@'localhost' already exists from a prior
-- run that generated a DB_PASSWORD but died before config.php got
-- written (config.php not existing is what let us reach this point at
-- all — see the guard above) — so the freshly generated DB_PASSWORD
-- above and the user's actual stored password would otherwise silently
-- diverge. ALTER USER unconditionally syncs it to what config.php is
-- about to be written with, making this self-healing on retry.
ALTER USER '${DB_NAME}'@'localhost' IDENTIFIED BY '${DB_PASSWORD}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES, CREATE VIEW, SHOW VIEW ON \`${db_grant}\`.* TO '${DB_NAME}'@'localhost';
FLUSH PRIVILEGES;
SQL
    # a wildcard grant an earlier installer made for this same user is replaced by the escaped one above
    if [[ "${db_grant}" != "${DB_NAME}" ]] && mysql -u root -N -r -e "SHOW GRANTS FOR '${DB_NAME}'@'localhost'" | grep -qF "ON \`${DB_NAME}\`.*"; then
        mysql -u root -e "REVOKE ALL PRIVILEGES ON \`${DB_NAME}\`.* FROM '${DB_NAME}'@'localhost'"
    fi

    success "Database '${DB_NAME}' and user '${DB_NAME}'@'localhost' are ready."
}

# ---------------------------------------------------------------------------
# Step 4: certificates + nginx vhost
# ---------------------------------------------------------------------------
bootstrap_selfsigned_cert() {
    if [[ -f "${SSL_CERT_PATH}" && -f "${SSL_CERT_KEY_PATH}" ]]; then
        info "Certificate files already present at ${SSL_CERT_PATH} / ${SSL_CERT_KEY_PATH}; leaving them as-is."
        return 0
    fi

    # A cert must exist on disk before `nginx -t` will accept a vhost that
    # references it — including on the certbot path below, which needs a
    # config that ALREADY passes `nginx -t` before certbot can parse and
    # rewrite it. So this bootstrap cert is generated unconditionally, even
    # when certbot is about to replace it moments later: certbot's own run
    # then updates ssl_certificate/ssl_certificate_key in place and reloads
    # nginx itself. In --proxy-mode or --skip-tls, this cert is what
    # actually stays in service long-term, hence the 10-year validity.
    announce "Generating a self-signed certificate for ${DOMAIN} (10-year validity) as a bootstrap/fallback cert."
    mkdir -p "$(dirname "${SSL_CERT_KEY_PATH}")" "$(dirname "${SSL_CERT_PATH}")"
    openssl req -x509 -nodes -newkey rsa:2048 \
        -keyout "${SSL_CERT_KEY_PATH}" \
        -out "${SSL_CERT_PATH}" \
        -days 3650 \
        -subj "/CN=${DOMAIN}"
    chmod 600 "${SSL_CERT_KEY_PATH}"
    chmod 644 "${SSL_CERT_PATH}"
    chown root:root "${SSL_CERT_KEY_PATH}" "${SSL_CERT_PATH}"
}

render_nginx_vhost() {
    local nginx_template="${TEMPLATES_DIR}/nginx-vhost.conf.template"
    local vhost_available="/etc/nginx/sites-available/${DOMAIN}.conf"
    local vhost_enabled="/etc/nginx/sites-enabled/${DOMAIN}.conf"
    local rate_limit_conf="/etc/nginx/conf.d/itflow-rate-limit.conf"

    [[ -f "${nginx_template}" ]] || die "nginx vhost template not found at ${nginx_template} (expected alongside this script under deploy/templates/)."
    [[ -f /etc/nginx/snippets/fastcgi-php.conf ]] || die "Expected /etc/nginx/snippets/fastcgi-php.conf (normally installed by the nginx package) is missing."
    grep -q '# __PROXY_MODE_BLOCK__' "${nginx_template}" || die "nginx-vhost.conf.template is missing the '# __PROXY_MODE_BLOCK__' sentinel this script relies on to strip proxy-mode/direct-TLS blocks correctly. Refusing to render a possibly-mixed-mode vhost."

    # limit_req_zone must live in nginx's http{} context, not inside a
    # server{} block, so it's a separate top-level file shared by every
    # RivetIT vhost on this box — write it once, never twice (nginx refuses
    # to start if the same zone name is defined in two included files).
    if [[ ! -f "${rate_limit_conf}" ]]; then
        info "Writing shared rate-limit zone: ${rate_limit_conf}"
        rivetit_login_limit_conf > "${rate_limit_conf}"
    elif rivetit_login_limit_is_legacy "${rate_limit_conf}"; then
        # IT-DS-29: written by an earlier installer: keyed on the connecting address for every method, so behind a proxy it was one
        # bucket for everybody. Replace it (a hand-edited file is not recognised and is left alone).
        info "Upgrading the shared rate-limit zone at ${rate_limit_conf} (POST only, per client address)."
        backup_if_exists "${rate_limit_conf}"
        rivetit_login_limit_conf > "${rate_limit_conf}"
    else
        info "Shared rate-limit zone already present at ${rate_limit_conf}; leaving as-is."
    fi

    # The routes (every `location`) are ONE shared file the vhost pulls in with a single include; deploy/apply-web-routes.sh keeps it,
    # and every older vhost, current from then on. Installed before the vhost so `nginx -t` below can read it.
    local routes_template="${TEMPLATES_DIR}/rivetit-locations.conf"
    local routes_dest="/etc/nginx/snippets/rivetit-locations.conf"
    [[ -f "${routes_template}" ]] || die "Routes template not found at ${routes_template} (expected alongside nginx-vhost.conf.template under deploy/templates/)."
    backup_if_exists "${routes_dest}"
    install -m 644 -o root -g root "${routes_template}" "${routes_dest}"
    info "Installed the shared web-server routes: ${routes_dest} (update later with: sudo ${SCRIPT_DIR}/apply-web-routes.sh --domain ${DOMAIN})"

    backup_if_exists "${vhost_available}"

    info "Rendering nginx vhost for ${DOMAIN} (mode: $([[ "${PROXY_MODE}" -eq 1 ]] && echo proxy || echo direct-tls))..."
    local APP_ROOT="${APP_DIR}"
    export DOMAIN APP_ROOT PHP_SOCK SSL_CERT_PATH SSL_CERT_KEY_PATH
    # Restrict envsubst to exactly these placeholders. The template is
    # otherwise full of nginx's OWN $variables ($request_uri, $host, ...)
    # that must be left untouched, not substituted as if they were shell
    # environment variables — see the template's own header comment.
    envsubst '${DOMAIN} ${APP_ROOT} ${PHP_SOCK} ${SSL_CERT_PATH} ${SSL_CERT_KEY_PATH}' \
        < "${nginx_template}" > "${vhost_available}"

    # Strip the template's own leading documentation header (everything
    # before the first real `server {` line) before touching markers below.
    # Verified by hand: that header's prose explaining the marker
    # convention itself contains a line mentioning both
    # "# BEGIN DIRECT-TLS ONLY" and "# END DIRECT-TLS ONLY" together (as
    # inline-code documentation, not a real marker pair). GNU sed's
    # `/start/,/end/` range does not test the end-pattern against the same
    # line that matched the start-pattern, so applying the mode sed below
    # directly against the un-stripped file makes that single doc line open
    # a range that only closes at the REAL "# END DIRECT-TLS ONLY" marker
    # far below — silently deleting everything in between, including both
    # PROXY-MODE-ONLY blocks. Confirmed by rendering both modes and diffing
    # against the un-stripped output before adding this line.
    sed -i '1,/^server {/{ /^server {/!d }' "${vhost_available}"

    # PROXY MODE vs DIRECT-TLS MODE — the template documents this exact
    # sed contract in its own header comment; kept in sync with it here.
    REAL_IP_WRITTEN=0
    if [[ "${PROXY_MODE}" -eq 1 ]]; then
        sed -i '/# BEGIN DIRECT-TLS ONLY/,/# END DIRECT-TLS ONLY/d; /# __PROXY_MODE_BLOCK__/d; /# BEGIN PROXY-MODE ONLY/d; /# END PROXY-MODE ONLY/d' "${vhost_available}"
        # IT-DS-29: real client address behind the proxy - only with a configured proxy range AND at least one local proxy.
        if [[ "${LOCAL_PROXIES:-0}" -ge 1 ]] && rivetit_render_real_ip "${vhost_available}" "${PROXY_CIDR}"; then
            REAL_IP_WRITTEN=1
            info "Proxy mode: nginx takes the client address from X-Forwarded-For for connections from ${PROXY_CIDR}."
        else
            rivetit_render_real_ip "${vhost_available}" "" || true
            warn "Proxy mode without --proxy-cidr (or with 0 local proxies): no real_ip rules written, so nginx sees the proxy's address for every user. The login limit now counts only POSTs, but is still one bucket for everybody; re-run with --proxy-cidr=<proxy address or range> to fix that."
        fi
    else
        sed -i '/# BEGIN PROXY-MODE ONLY/,/# END PROXY-MODE ONLY/d; /# __PROXY_MODE_BLOCK__/d; /# BEGIN DIRECT-TLS ONLY/d; /# END DIRECT-TLS ONLY/d' "${vhost_available}"
    fi

    ln -sf "${vhost_available}" "${vhost_enabled}"

    local nginx_test_log
    nginx_test_log="$(mktemp)"
    if ! nginx -t >"${nginx_test_log}" 2>&1; then
        error "nginx -t failed after rendering ${vhost_available}:"
        cat "${nginx_test_log}" >&2
        rm -f "${vhost_enabled}" "${nginx_test_log}"
        die "Refusing to leave a broken site enabled. ${vhost_available} was left in place for inspection; its sites-enabled symlink was removed."
    fi
    rm -f "${nginx_test_log}"

    announce "Reloading nginx to activate the vhost for ${DOMAIN}."
    systemctl reload nginx
    success "nginx vhost for ${DOMAIN} is live."
}

maybe_run_certbot() {
    if [[ "${NEED_CERTBOT}" -eq 0 ]]; then
        if [[ "${PROXY_MODE}" -eq 1 ]]; then
            info "Proxy mode: skipping certbot. The public TLS endpoint is expected to be terminated by the upstream reverse proxy; this box serves the self-signed backend cert generated above on :8443."
        else
            warn "Skipping certbot (--skip-tls). ${DOMAIN} is currently serving a self-signed certificate that browsers will not trust. Run 'certbot --nginx -d ${DOMAIN}' manually once DNS/networking is ready, or re-run this installer without --skip-tls."
        fi
        return 0
    fi

    announce "Requesting a Let's Encrypt certificate for ${DOMAIN} via certbot (contact: ${CERTBOT_EMAIL})."
    certbot --nginx -d "${DOMAIN}" --non-interactive --agree-tos -m "${CERTBOT_EMAIL}" --redirect
    success "Let's Encrypt certificate installed for ${DOMAIN}."
}

# ---------------------------------------------------------------------------
# Step 5: PHP-FPM / MariaDB hardening drop-ins
# ---------------------------------------------------------------------------
apply_php_hardening() {
    local src="${TEMPLATES_DIR}/php-hardening.ini"
    local dst="/etc/php/${PHP_VERSION}/fpm/conf.d/99-itflow-hardening.ini"

    if [[ ! -f "${src}" ]]; then
        warn "PHP hardening template not found at ${src}; skipping PHP-FPM hardening."
        return 0
    fi

    # On a box that already runs another RivetIT instance, this template is
    # identical every time — skip the restart entirely rather than bouncing
    # php${PHP_VERSION}-fpm (and every other company's in-flight requests on it) for a
    # no-op file write.
    if [[ -f "${dst}" ]] && cmp -s "${src}" "${dst}"; then
        info "PHP-FPM hardening already up to date at ${dst}; not restarting php${PHP_VERSION}-fpm."
        return 0
    fi

    backup_if_exists "${dst}"
    cp "${src}" "${dst}"
    chmod 644 "${dst}"
    chown root:root "${dst}"

    if ! "php-fpm${PHP_VERSION}" -t; then
        die "php-fpm${PHP_VERSION} -t failed after installing ${dst}. Not restarting php${PHP_VERSION}-fpm with a config that fails to validate — inspect the file and re-run."
    fi

    announce "Restarting php${PHP_VERSION}-fpm to apply hardening settings."
    if ! systemctl restart "php${PHP_VERSION}-fpm"; then
        error "php${PHP_VERSION}-fpm failed to restart after applying ${dst}; rolling back."
        rm -f "${dst}"
        systemctl restart "php${PHP_VERSION}-fpm" || die "php${PHP_VERSION}-fpm did not come back up even after rollback — manual intervention required."
        die "Rolled back ${dst}; php${PHP_VERSION}-fpm is back on its previous config. Investigate before re-applying hardening."
    fi
    if ! service_is_active "php${PHP_VERSION}-fpm"; then
        die "php${PHP_VERSION}-fpm is not active after restart even though the restart command itself succeeded — investigate manually."
    fi
    success "PHP-FPM hardening applied and php${PHP_VERSION}-fpm restarted."
}

apply_mariadb_hardening() {
    local src="${TEMPLATES_DIR}/mariadb-hardening.cnf"
    local dst="/etc/mysql/mariadb.conf.d/99-itflow-hardening.cnf"

    if [[ ! -f "${src}" ]]; then
        warn "MariaDB hardening template not found at ${src}; skipping."
        return 0
    fi

    # Same reasoning as apply_php_hardening: an unchanged file on a
    # multi-instance box must never trigger `systemctl restart mariadb`,
    # which drops every other company's live DB connections on this host.
    if [[ -f "${dst}" ]] && cmp -s "${src}" "${dst}"; then
        info "MariaDB hardening already up to date at ${dst}; not restarting mariadb."
        return 0
    fi

    backup_if_exists "${dst}"
    cp "${src}" "${dst}"
    chmod 644 "${dst}"
    chown root:root "${dst}"

    announce "Restarting mariadb to apply hardening settings."
    if ! systemctl restart mariadb; then
        error "mariadb failed to restart after applying ${dst}; rolling back."
        rm -f "${dst}"
        systemctl restart mariadb || die "mariadb did not come back up even after rollback — manual intervention required."
        die "Rolled back ${dst}; mariadb is back on its previous config (this box's data is otherwise untouched). Investigate before re-applying hardening."
    fi
    if ! service_is_active mariadb; then
        die "mariadb is not active after restart even though the restart command itself succeeded — investigate manually."
    fi
    success "MariaDB hardening applied and mariadb restarted."
}

# ---------------------------------------------------------------------------
# Step 6: firewall / fail2ban
# ---------------------------------------------------------------------------
configure_firewall() {
    if [[ "${SKIP_FIREWALL}" -eq 1 ]]; then
        info "Skipping firewall configuration (--skip-firewall)."
        return 0
    fi

    local ssh_port
    ssh_port="$(detect_ssh_port)"

    # SSH must be allowed BEFORE `ufw --force enable`, unconditionally — a
    # default-deny-incoming firewall with no SSH rule yet would lock out the
    # very session running this installer.
    announce "Allowing SSH (port ${ssh_port}/tcp) through ufw before enabling it."
    ufw allow "${ssh_port}/tcp" comment 'SSH'

    announce "Allowing HTTP/HTTPS (80,443/tcp) through ufw for ${DOMAIN}."
    ufw allow 'Nginx Full'

    if ufw status | grep -q '^Status: active'; then
        info "ufw is already active (rules from a prior instance on this box, if any, are preserved) — the allow rules above were added to it."
    else
        announce "Enabling ufw (default-deny incoming; SSH and HTTP/HTTPS are already allowed above)."
        ufw --force enable
    fi
    success "Firewall rules applied."
}

configure_fail2ban() {
    if [[ "${SKIP_FAIL2BAN}" -eq 1 ]]; then
        info "Skipping fail2ban configuration (--skip-fail2ban)."
        return 0
    fi

    local src="${TEMPLATES_DIR}/jail-itflow.local"
    local dst="/etc/fail2ban/jail.d/itflow.local"
    local filter_dst="/etc/fail2ban/filter.d/itflow-auth.conf"

    if [[ ! -f "${src}" ]]; then
        warn "fail2ban jail template not found at ${src}; skipping fail2ban configuration."
        return 0
    fi

    # Same reasoning as the PHP/MariaDB hardening steps: don't restart
    # fail2ban (and drop its current ban-state tracking) for a no-op
    # re-application of an already-identical jail on a multi-instance box.
    # IT-DS-29: in proxy mode with real_ip rules the jail also watches the backend port (8443); see rivetit_fail2ban_port.
    local jail_rendered
    jail_rendered="$(mktemp)"
    rivetit_render_jail "${src}" "${jail_rendered}" "$(rivetit_fail2ban_port "${PROXY_MODE}" "${REAL_IP_WRITTEN:-0}")"
    if [[ -f "${dst}" ]] && cmp -s "${jail_rendered}" "${dst}" && [[ -f "${filter_dst}" ]]; then
        info "fail2ban jail already up to date at ${dst}; not restarting fail2ban."
        rm -f "${jail_rendered}"
        return 0
    fi

    backup_if_exists "${dst}"
    cp "${jail_rendered}" "${dst}"
    rm -f "${jail_rendered}"
    chmod 644 "${dst}"
    chown root:root "${dst}"

    # The [itflow-auth] jail in jail-itflow.local references filter =
    # itflow-auth, which must exist under filter.d/ or fail2ban refuses to
    # start — jail.d/ and filter.d/ are separate directories, so the jail
    # file's own header comment documents this exact content rather than
    # carrying it itself; reproduced here so the two halves stay in sync.
    if [[ ! -f "${filter_dst}" ]]; then
        cat > "${filter_dst}" <<'EOF'
[Definition]
failregex = ^<HOST> .* "POST /(login|post)\.php[^"]*" (401|403|429)
ignoreregex =
EOF
        chmod 644 "${filter_dst}"
        chown root:root "${filter_dst}"
    fi

    announce "Restarting fail2ban to apply the sshd and itflow-auth jails."
    if ! systemctl restart fail2ban; then
        error "fail2ban failed to restart after applying ${dst}; rolling back."
        rm -f "${dst}"
        systemctl restart fail2ban || die "fail2ban did not come back up even after rollback — manual intervention required."
        die "Rolled back ${dst}; fail2ban is back on its previous config. Investigate before re-applying."
    fi
    success "fail2ban configured (sshd + itflow-auth jails)."
}

# ---------------------------------------------------------------------------
# Step 7: cron
# ---------------------------------------------------------------------------
cron_job_exists_for_app() {
    local target="$1" entry
    for entry in /etc/cron.d/*; do
        [[ -f "${entry}" && "${entry##*/}" =~ ^[A-Za-z0-9_-]+$ ]] || continue
        if awk -v target="${target}" '$0 !~ /^[[:space:]]*#/ && index($0, target) { found=1; exit } END { exit !found }' "${entry}"; then
            return 0
        fi
    done
    return 1
}

ensure_cron_job() {
    local cron_file="$1" app_root="$2" script="$3" schedule="$4" log="$5" args="${6:-}"
    local target="${app_root}/cron/${script}${args:+ ${args}}"
    if ! cron_job_exists_for_app "${target}"; then
        printf '%s www-data /usr/bin/php %s/cron/%s%s >> %s 2>&1\n' \
            "${schedule}" "${app_root}" "${script}" "${args:+ ${args}}" "${log}" >> "${cron_file}"
    fi
}

install_cron_entry() {
    local safe_name cron_file cron_log mail_log parser_log backup_log training_log metrics_log sync_log refresh_log legacy_file existing_file
    safe_name="$(printf '%s' "${DOMAIN}" | tr -c 'a-zA-Z0-9' '-')"
    cron_file="/etc/cron.d/rivetit-${safe_name}"
    legacy_file="/etc/cron.d/itflow-${safe_name}"
    cron_log="/var/log/rivetit-cron-${safe_name}.log"
    mail_log="/var/log/rivetit-mail-${safe_name}.log"
    parser_log="/var/log/rivetit-mail-parser-${safe_name}.log"
    backup_log="/var/log/rivetit-backup-${safe_name}.log"
    training_log="/var/log/rivetit-training-${safe_name}.log"
    metrics_log="/var/log/rivetit-metrics-${safe_name}.log"
    sync_log="/var/log/rivetit-sync-${safe_name}.log"
    refresh_log="/var/log/rivetit-refresh-${safe_name}.log"

    command_exists cron || die "cron is not installed. Install the cron package and rerun the installer."
    if ! service_is_active cron; then
        systemctl enable --now cron || die "Could not start the cron service; no scheduled jobs will run."
    fi

    # An existing shared installation may deliberately use only selected
    # jobs. Do not silently add the full dispatcher on a rerun; it can send
    # duplicate mail when another instance shares client/SMTP data.
    if [[ -f "${APP_DIR}/config.php" && ! -f "${cron_file}" ]] &&
       ! { [[ -f "${legacy_file}" ]] && grep -Fq -- "${APP_DIR}/cron/cron.php" "${legacy_file}"; }; then
        for existing_file in /etc/cron.d/*; do
            [[ -f "${existing_file}" && "${existing_file##*/}" =~ ^[A-Za-z0-9_-]+$ ]] || continue
            if grep -Fq -- "/usr/bin/php ${APP_DIR}/cron/" "${existing_file}"; then
                warn "Existing jobs already target ${APP_DIR}; leaving the full cron/cron.php job absent. Review mail and integration effects before adding it manually."
                return 0
            fi
        done
    fi

    # Cron runs commands as www-data, including their shell redirections.
    # Without writable logs the shell fails before PHP even starts.
    for existing_file in "${cron_log}" "${mail_log}" "${parser_log}" "${backup_log}" "${training_log}" "${metrics_log}" "${sync_log}" "${refresh_log}"; do
        touch "${existing_file}"
        chown www-data:www-data "${existing_file}"
        chmod 640 "${existing_file}"
    done

    # Keep an administrator's existing schedule when the installer is rerun.
    if [[ -f "${cron_file}" ]] && [[ "$(grep -Fc -- "${APP_DIR}/cron/cron.php" "${cron_file}" || true)" -eq 1 ]]; then
        info "Preserving existing cron schedule in ${cron_file}."
    else
        backup_if_exists "${cron_file}"
        cat > "${cron_file}" <<EOF
# Managed by deploy/install.sh for the RivetIT instance at
# ${DOMAIN} (${APP_DIR}). This fires every 5 minutes unconditionally —
# whether cron/cron.php actually does anything is gated by the app's own
# "config_enable_cron" setting (a DB row, defaulting to OFF). An admin must
# turn it on from within the app (Settings) before this has any effect.
# The OS schedule below controls frequency; the app setting only enables or
# disables the job's work.
*/5 * * * * www-data /usr/bin/php ${APP_DIR}/cron/cron.php >> ${cron_log} 2>&1
EOF
    fi
    # An earlier installer used itflow-<domain>. Retire that file before
    # checking for companion jobs so entries in the old file are recreated
    # under the RivetIT name instead of disappearing with the old file.
    if [[ -f "${legacy_file}" ]]; then
        if grep -Fq -- "${APP_DIR}/cron/cron.php" "${legacy_file}"; then
            backup_if_exists "${legacy_file}"
            rm -f "${legacy_file}"
        else
            warn "Leaving unrelated legacy cron file untouched: ${legacy_file}"
        fi
    fi
    # Add standalone jobs once. Each script checks its own feature setting;
    # modules that are off remain idle until an admin enables them.
    ensure_cron_job "${cron_file}" "${APP_DIR}" mail_queue.php '*/5 * * * *' "${mail_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" ticket_email_parser.php '*/5 * * * *' "${parser_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" backup_cron.php '7 * * * *' "${backup_log}"
    # Nightly restore drill of the newest in-app backup zip. Does nothing until an admin enables it (Admin > Backup > Restore drill).
    ensure_cron_job "${cron_file}" "${APP_DIR}" restore_drill.php '45 3 * * *' "${backup_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" metrics_collect.php '*/5 * * * *' "${metrics_log}"
    # Follows an agent build started from the Agent updates card and publishes it when asked to. Exits at once when no build is running.
    ensure_cron_job "${cron_file}" "${APP_DIR}" agent_build_check.php '*/5 * * * *' "${cron_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" outlook_schedule_sync.php '*/15 * * * *' "${sync_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" domain_refresher.php '0 3 * * *' "${refresh_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" certificate_refresher.php '0 4 * * *' "${refresh_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" odoo_sync_cron.php '30 4 * * *' "${training_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" training_cron.php '15 5 * * *' "${training_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" workflow_cron.php '*/15 * * * *' "${cron_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" training_kiosk_cron.php '0-59/10 * * * *' "${training_log}"
    ensure_cron_job "${cron_file}" "${APP_DIR}" training_worker.php '*/10 * * * *' "${training_log}" '--task=odoo'
    ensure_cron_job "${cron_file}" "${APP_DIR}" training_worker.php '40 5 * * *' "${training_log}" '--task=daily'
    # Quality module (issue #52): QMS health check, signed event queue and delivery. Exits at once while the module is off or not set up.
    ensure_cron_job "${cron_file}" "${APP_DIR}" quality_worker.php '*/5 * * * *' "${training_log}"
    chmod 644 "${cron_file}"
    chown root:root "${cron_file}"
    success "Installed system cron entry: ${cron_file} (log: ${cron_log})"
}

# ---------------------------------------------------------------------------
# Backup + restore-drill systemd timers (opt-in: --install-backup-timers)
# ---------------------------------------------------------------------------
# Renders deploy/templates/itflow-backup.{service,timer} and itflow-restore-drill.{service,timer} for THIS instance under a name
# that carries the domain (two instances on one box need distinct unit names), generates the passphrase file if there is none, and
# enables the timers. Skipped when a backup unit for this app directory already exists (an older hand-installed itflow-backup.*),
# so a box is never backed up twice. The off-site copy is NOT set up here: it switches on when /etc/itflow/offsite.conf exists.
install_backup_timers() {
    if [[ "${INSTALL_BACKUP_TIMERS}" -ne 1 ]]; then
        info "Skipping backup timers (pass --install-backup-timers to install them; see docs/RECOVERY_RUNBOOK.md)."
        return 0
    fi
    local safe_name unit_dir="/etc/systemd/system" tpl="${SCRIPT_DIR}/templates" pass_file="/etc/itflow/backup-passphrase" f
    safe_name="$(printf '%s' "${DOMAIN}" | tr -c 'a-zA-Z0-9' '-')"

    for f in "${unit_dir}"/itflow-backup*.service "${unit_dir}"/rivetit-backup*.service; do
        [[ -f "${f}" ]] || continue
        if grep -Fq -- "--app-dir=${APP_DIR}" "${f}"; then
            warn "A backup unit for ${APP_DIR} already exists (${f}); leaving the backup timers as they are."
            return 0
        fi
    done

    install -d -m 700 -o root -g root /etc/itflow
    if [[ ! -f "${pass_file}" ]]; then
        openssl rand -base64 48 > "${pass_file}"
        chmod 600 "${pass_file}"; chown root:root "${pass_file}"
        warn "Created ${pass_file}. COPY IT TO AN OFFLINE PLACE NOW (password manager vault + a printed sealed copy): every encrypted backup is unreadable without it."
    fi

    # The timers run as root: they execute a root-owned copy, never the web-user-writable app tree (IT-DS-28).
    bash "${SCRIPT_DIR}/install-trusted-tooling.sh" --web-user="$(detect_web_user)" --app-dir="${APP_DIR}"

    local unit
    for unit in backup restore-drill; do
        sed "s|\${APP_DIR}|${APP_DIR}|g" "${tpl}/itflow-${unit}.service" > "${unit_dir}/rivetit-${unit}-${safe_name}.service"
        sed "s|\${APP_DIR}|${APP_DIR}|g" "${tpl}/itflow-${unit}.timer"   > "${unit_dir}/rivetit-${unit}-${safe_name}.timer"
        chmod 644 "${unit_dir}/rivetit-${unit}-${safe_name}.service" "${unit_dir}/rivetit-${unit}-${safe_name}.timer"
        # A timer fires the service of the same name.
    done
    # IT-RT20: the off-site drop-in is rendered by write_offsite_dropin (same parser as deploy/lib/offsite.sh); update.sh re-renders it on every run.
    RIVETIT_UNIT_DIR="${unit_dir}" bash "${SCRIPT_DIR}/install-trusted-tooling.sh" --units-only --dest=/usr/local/lib/rivetit  # renders the sandbox + off-site drop-ins
    systemctl daemon-reload
    systemctl enable --now "rivetit-backup-${safe_name}.timer" "rivetit-restore-drill-${safe_name}.timer"
    success "Installed backup timers: rivetit-backup-${safe_name}.timer (02:30) and rivetit-restore-drill-${safe_name}.timer (03:30)."
    info "Next: create /etc/itflow/offsite.conf for an off-site copy, and the drill_% database account for the restore drill (docs/RECOVERY_RUNBOOK.md)."
}

# The root-owned copy of the tools follows the app by itself (deploy/auto-refresh-tooling.sh): fetched from GitHub by root, never from the
# web folder. Not fatal: without a network or on another branch the tools are refreshed by hand as before.
enable_tooling_refresh() {
    [[ "${AUTO_TOOLING}" -eq 1 ]] || { info "Automatic refresh of the root-owned tools: skipped (--no-auto-tooling)."; return 0; }
    [[ "${REPO_BRANCH}" == "production" || "${REPO_BRANCH}" == "beta" ]] && [[ -d "${APP_DIR}/.git" ]] || return 0
    # Only a first installation may take an older version without asking; a server that already had the tools is asked like --enable.
    local -a accept=(); [[ "${HAD_TOOLING}" -eq 1 ]] || accept=(--accept-app-version)
    bash "${SCRIPT_DIR}/install-trusted-tooling.sh" --web-user="$(detect_web_user)" --app-dir="${APP_DIR}" >/dev/null \
        && bash /usr/local/lib/rivetit/deploy/auto-refresh-tooling.sh --enable "${accept[@]}" --app-dir="${APP_DIR}" --channel="${REPO_BRANCH}" \
        || warn "The automatic refresh of the root-owned tools is not on. Later: sudo /usr/local/lib/rivetit/deploy/auto-refresh-tooling.sh --enable --app-dir=${APP_DIR} --channel=${REPO_BRANCH}"
}

install_cron_manager_helper() {
    # Shared with deploy/install-cron-manager.sh (the narrow step for existing hosts): see deploy/lib/cron_manager.sh.
    rivetit_install_cron_manager "${DOMAIN}" "${APP_DIR}" "${SCRIPT_DIR}"
    info "Existing hosts can apply just this step: sudo /usr/local/lib/rivetit/deploy/install-cron-manager.sh --domain=${DOMAIN} --app-dir=${APP_DIR}"
}

# ---------------------------------------------------------------------------
# Step 8: application-level setup (scripts/setup_cli.php)
# ---------------------------------------------------------------------------
# create_instance_keyfile (IT-RT4): make the --keyfile file as root. scripts/setup_cli.php runs as www-data and cannot create a file under /etc (or
# /etc/rivetit itself), and a root-made file used to be refused afterwards ("a key file already exists"). The ring is generated by the app's own key code
# as www-data into a private temp folder (root never runs the web user's PHP), then installed root:www-data 0640 in a root:www-data 0750 folder.
_KEYFILE_TMP=""
_keyfile_tmp_cleanup() {
    [[ -n "${_KEYFILE_TMP}" && -d "${_KEYFILE_TMP}" && ! -L "${_KEYFILE_TMP}" ]] && rm -rf -- "${_KEYFILE_TMP}"
    _KEYFILE_TMP=""
}
create_instance_keyfile() {
    local kf="${KEYFILE_ARG}" kdir areal kreal parent work www_uid f
    if [[ -e "${kf}" || -L "${kf}" ]]; then
        [[ "${USE_EXISTING_KEYFILE_ARG}" -eq 1 ]] || die "The key file ${kf} already exists. Pass --use-existing-keyfile to install on it on purpose, or choose another --keyfile path."
        [[ -f "${kf}" ]] || die "${kf} exists but is not a regular file."
        info "Using the existing key file ${kf} (--use-existing-keyfile)."
        return 0
    fi
    kdir="$(dirname -- "${kf}")"
    # IT-RT5: compare REAL paths. "--keyfile=/srv/link/keys.json" with /srv/link -> the app folder passed a plain string-prefix test and the ring was
    # installed in the web root before setup_cli refused it. realpath -m resolves the existing part of the path (symlinks included).
    areal="$(realpath -- "${APP_DIR}" 2>/dev/null || echo "${APP_DIR}")"
    kreal="$(realpath -m -- "${kdir}" 2>/dev/null || echo "${kdir}")"
    case "${kreal%/}/" in "${areal%/}/"*) die "--keyfile ${kf} is inside the application folder ${APP_DIR} (it resolves to ${kreal}); keep it outside the web root." ;; esac
    [[ -d "${kdir}" ]] || install -d -o root -g www-data -m 0750 -- "${kdir}" || die "Cannot create ${kdir} for the key file."
    # IT-RT5: root never reads a file out of a folder the web user controls. The ring is made by www-data in a folder INSIDE a root-owned private
    # parent (so www-data cannot rename or replace that folder), then the folder is taken back by root before anything is read, and the file must be a
    # plain single-link file owned by www-data (no symlink to a root-only file, no hard link).
    parent="$(mktemp -d)"; _KEYFILE_TMP="${parent}"; register_exit_hook _keyfile_tmp_cleanup
    chmod 711 "${parent}"
    work="${parent}/w"
    install -d -o www-data -m 0700 -- "${work}"
    ( cd "${APP_DIR}" && sudo -u www-data "${RIVETIT_UMASK[@]}" php -r 'require $argv[1] . "/vendor/autoload.php"; $r = \ITFlow\Crypto\KeyAdmin::generate($argv[2], true, ""); echo "Key file made (kid " . $r["kid"] . ", fingerprint " . $r["fingerprint"] . ")\n";' "${APP_DIR}" "${work}/keys.json" ) \
        || die "Could not generate the key ring for ${kf}."
    chown root:root "${work}"; chmod 700 "${work}"
    f="${work}/keys.json"
    www_uid="$(id -u www-data)"
    [[ -f "${f}" && ! -L "${f}" && "$(stat -c '%h %u' -- "${f}")" == "1 ${www_uid}" ]] \
        || die "The generated key ring ${f} is not a plain single-link file owned by www-data; refusing to copy it."
    install -o root -g www-data -m 0640 -- "${f}" "${kf}" || die "Could not install the key file at ${kf}."
    _keyfile_tmp_cleanup
    success "Key file created at ${kf} (root:www-data 0640). Back it up OFFLINE, apart from the database dump."
}

run_app_setup() {
    if [[ -f "${APP_DIR}/config.php" ]]; then
        info "config.php already exists in ${APP_DIR}; scripts/setup_cli.php refuses to run again. Skipping app-level setup (already completed by a previous run)."
        return 0
    fi

    info "Running the application's own CLI installer (scripts/setup_cli.php) as www-data..."

    local -a setup_args=(
        --host=localhost
        --username="${DB_NAME}"
        --database="${DB_NAME}"
        --base-url="${DOMAIN}"
    )
    # IT-RT3: setup_cli.php refuses to adopt a key file that already exists unless told to. A production install on a box that already has the host key
    # ring means exactly that (every instance on the box shares it); --keyfile gives this instance a file of its own instead.
    if [[ -n "${KEYFILE_ARG}" ]]; then
        [[ "${KEYFILE_ARG}" == /* ]] || die "--keyfile must be an absolute path."
        create_instance_keyfile
        setup_args+=("--keyfile=${KEYFILE_ARG}" --use-existing-keyfile)   # it exists now (made above, or the operator's with --use-existing-keyfile)
    else
        setup_args+=(--use-existing-keyfile)
    fi
    add_opt_arg setup_args locale "${LOCALE}"
    add_opt_arg setup_args timezone "${TIMEZONE}"
    add_opt_arg setup_args currency "${CURRENCY}"
    add_opt_arg setup_args company-name "${COMPANY_NAME}"
    add_opt_arg setup_args country "${COUNTRY}"
    add_opt_arg setup_args address "${ADDRESS}"
    add_opt_arg setup_args city "${CITY}"
    add_opt_arg setup_args state "${STATE}"
    add_opt_arg setup_args zip "${ZIP}"
    add_opt_arg setup_args phone "${PHONE}"
    add_opt_arg setup_args company-email "${COMPANY_EMAIL}"
    add_opt_arg setup_args website "${WEBSITE}"
    add_opt_arg setup_args user-name "${ADMIN_NAME}"
    add_opt_arg setup_args user-email "${ADMIN_EMAIL}"

    if [[ -n "${ADMIN_PASSWORD}" ]]; then
        warn "--admin-password was supplied: it is passed to setup_cli.php via the RIVETIT_ADMIN_PASSWORD environment variable (not argv), so it never appears in 'ps' output — but it did appear on THIS script's own command line/shell history. Omit --admin-password (and --non-interactive) whenever you have an interactive terminal, and answer setup_cli.php's prompt instead, which never touches argv, env, or history."
    fi
    if [[ "${NON_INTERACTIVE}" -eq 1 ]]; then
        setup_args+=(--non-interactive)
    fi

    # setup_cli.php (patched alongside this installer) reads the DB and admin
    # passwords from RIVETIT_DB_PASSWORD / RIVETIT_ADMIN_PASSWORD in preference
    # to --password/--user-password on argv, so neither secret is ever passed
    # as a command-line argument here — env vars are invisible to `ps` and to
    # any other local user without root/ptrace access to this process's
    # /proc/<pid>/environ (root can always read it, but root can read
    # everything anyway). Deliberately NOT setting --password/--user-password
    # as a fallback: doing so would silently reintroduce the exact argv
    # exposure this exists to avoid the moment either env var were ever unset.
    # ITFLOW_DB_PASSWORD / ITFLOW_ADMIN_PASSWORD are the deprecated names of the
    # same variables (setup_cli.php still honours them); they are set too, so
    # an older setup_cli.php in an already-installed app directory still works.

    # Never let `set -x` echo DB_PASSWORD/ADMIN_PASSWORD into the install
    # log — disable tracing for exactly this one invocation, nothing else.
    set +x
    local setup_status=0
    if ( cd "${APP_DIR}/scripts" && sudo -u www-data "${RIVETIT_UMASK[@]}" env RIVETIT_DB_PASSWORD="${DB_PASSWORD}" RIVETIT_ADMIN_PASSWORD="${ADMIN_PASSWORD}" ITFLOW_DB_PASSWORD="${DB_PASSWORD}" ITFLOW_ADMIN_PASSWORD="${ADMIN_PASSWORD}" php setup_cli.php "${setup_args[@]}" ); then
        setup_status=0
    else
        setup_status=$?
    fi
    set -x

    if [[ "${setup_status}" -ne 0 ]]; then
        die "scripts/setup_cli.php exited with status ${setup_status}. See its output above (no secret from this run was written to ${LOG_FILE}). If it stopped over the key file, pass --keyfile=<abs path> for a file of this instance's own."
    fi

    install_fix_config_perms
    success "Application setup complete."
}

# run_app_restore(): the --restore-from counterpart to run_app_setup() —
# writes config.php via setup_cli.php --config-only (no schema import, no
# admin user/company created, since the backup already has all of that),
# then hands off to deploy/restore.sh (backup-*.tar.gz.enc) or
# deploy/restore_admin_zip.sh (an in-app *.zip, detected by extension) to
# import it. restore_admin_zip.sh's other auth mode, --admin-user (an
# existing Administrator's login as a fallback when the backup passphrase is
# lost), never applies here - this function only ever restores onto a box
# that JUST had config.php written moments ago, with no existing admin
# account of its own to authenticate against yet; --passphrase-file is the
# only mode a from-scratch install can use. Only config_enable_setup is left
# for THIS function to set afterward:
# setup_cli.php --config-only
# deliberately does not set it, so a restore that fails partway still leaves
# the box bouncing to /setup for a retry instead of claiming to be ready.
# Argument lists for the two restore scripts (functions so tests/deploy_restore_passthrough.sh can check them with the real parsing).
build_zip_restore_args() {
    local -n out_ref="$1"
    out_ref=(--app-dir="${APP_DIR}" --backup="${RESTORE_FROM}" --confirm-restore --no-pre-restore-backup-confirmed)
    if [[ -n "${RESTORE_PASSPHRASE_FILE}" ]]; then out_ref+=(--passphrase-file="${RESTORE_PASSPHRASE_FILE}"); fi
    if [[ "${RESTORE_ALLOW_UNSIGNED}" -eq 1 ]]; then out_ref+=(--allow-unsigned); fi
    if [[ -n "${RESTORE_SETTINGS_KEY_FILE}" ]]; then out_ref+=(--settings-key-file="${RESTORE_SETTINGS_KEY_FILE}"); fi
    if [[ "${RESTORE_UNKNOWN_VERSION_OK}" -eq 1 ]]; then out_ref+=(--restore-even-if-version-unknown); fi
}
build_tar_restore_args() {
    local -n out_ref="$1"
    out_ref=(--app-dir="${APP_DIR}" --backup="${RESTORE_FROM}" --passphrase-file="${RESTORE_PASSPHRASE_FILE}" --confirm-restore --no-pre-restore-backup-confirmed)
    if [[ "${RESTORE_ALLOW_UNAUTH}" -eq 1 ]]; then out_ref+=(--allow-unauthenticated); fi
    if [[ -n "${RESTORE_SETTINGS_KEY_FILE}" ]]; then out_ref+=(--settings-key-file="${RESTORE_SETTINGS_KEY_FILE}"); fi
    if [[ "${RESTORE_UNKNOWN_VERSION_OK}" -eq 1 ]]; then out_ref+=(--restore-even-if-version-unknown); fi
}

# A restore refused for the backup's version (see the restore script's message above): say where the new server stands.
die_restore_version_refused() {
    die "The restore was refused because of the backup's version (see the message above). State of this server: RivetIT is installed in ${APP_DIR} with its web server, an empty database '${DB_NAME}' and config.php; nothing from the backup was imported, and /setup is still open. If the backup is newer than this code: clone the beta branch (git clone --branch beta ${REPO_URL}) or a newer release into a new folder, remove ${APP_DIR}, and run that copy's deploy/install.sh with the same options (if ${APP_DIR} is a checkout you cloned yourself, update it and remove only ${APP_DIR}/config.php instead). If the version could not be read and you know the backup is not newer: remove ${APP_DIR}/config.php and run the installer again with --restore-even-if-version-unknown added."
}

run_app_restore() {
    if [[ -f "${APP_DIR}/config.php" ]]; then
        info "config.php already exists in ${APP_DIR}; skipping restore (already completed by a previous run)."
        return 0
    fi

    info "Writing config.php for the restore target (scripts/setup_cli.php --config-only)..."
    set +x
    # --non-interactive unconditionally: every value --config-only needs
    # (host/username/database/base-url via flags, password via the env var
    # below) is always already known here, so there is no legitimate prompt
    # to wait on — only a risk of silently hanging on STDIN if that were
    # ever untrue in an unattended run.
    if ! ( cd "${APP_DIR}/scripts" && sudo -u www-data "${RIVETIT_UMASK[@]}" env RIVETIT_DB_PASSWORD="${DB_PASSWORD}" ITFLOW_DB_PASSWORD="${DB_PASSWORD}" php setup_cli.php \
        --config-only --non-interactive --host=localhost --username="${DB_NAME}" --database="${DB_NAME}" --base-url="${DOMAIN}" ); then
        set -x
        die "scripts/setup_cli.php --config-only failed. See its output above."
    fi
    set -x
    install_fix_config_perms

    # --no-pre-restore-backup-confirmed on both branches below: config.php
    # was just written above against a database provision_database() created
    # moments ago in this same run — there is nothing yet in it worth a
    # safety backup of.
    if [[ "${RESTORE_FROM}" == *.zip ]]; then
        announce "Restoring ${RESTORE_FROM} into ${APP_DIR} (deploy/restore_admin_zip.sh)..."
        local -a zip_restore_args=()
        build_zip_restore_args zip_restore_args
        local rc=0
        "${SCRIPT_DIR}/restore_admin_zip.sh" "${zip_restore_args[@]}" || rc=$?
        [[ "${rc}" -ne "${RIVETIT_EXIT_VERSION}" ]] || die_restore_version_refused
        if [[ "${rc}" -ne 0 ]]; then
            die "deploy/restore_admin_zip.sh failed. See its output above; ${APP_DIR}/config.php exists but config_enable_setup was NOT disabled, so it still bounces to /setup — fix the failure and re-run restore_admin_zip.sh directly (this installer refuses to re-run app-level setup once config.php exists). If it refused for lacking a passphrase, that specific backup had one set when it was taken - re-run with --restore-passphrase-file=<path>. If it refused over the zip signature (older zip, or an install with an empty settings key), re-run restore_admin_zip.sh with --allow-unsigned (only after verifying where the zip came from) or --settings-key-file=<path>."
        fi
    else
        announce "Restoring ${RESTORE_FROM} into ${APP_DIR} (deploy/restore.sh)..."
        local -a tar_restore_args=()
        build_tar_restore_args tar_restore_args
        local rc=0
        "${SCRIPT_DIR}/restore.sh" "${tar_restore_args[@]}" || rc=$?
        [[ "${rc}" -ne "${RIVETIT_EXIT_VERSION}" ]] || die_restore_version_refused
        if [[ "${rc}" -ne 0 ]]; then
            die "deploy/restore.sh failed. See its output above; ${APP_DIR}/config.php exists but config_enable_setup was NOT disabled, so it still bounces to /setup — fix the failure and re-run restore.sh directly (this installer refuses to re-run app-level setup once config.php exists). If it refused because the archive is in the old unauthenticated format, re-run restore.sh with --allow-unauthenticated."
        fi
    fi

    # Mirrors setup_cli.php's own finalize step, and only reached once the
    # restore above actually succeeded. Neither restore_admin_zip.sh nor
    # restore.sh sets this line themselves (it's an app-level concept, not a
    # backup/restore one) — kept unconditional for both branches so this
    # function has exactly one "did the restore finish" contract regardless
    # of which one ran.
    local config_file="${APP_DIR}/config.php"
    if ! grep -q '^\$config_enable_setup = 0;' "${config_file}"; then
        printf '$config_enable_setup = 0;\n\n' | sudo -u www-data tee -a "${config_file}" >/dev/null
    fi
    success "Restore complete; ${DOMAIN} is ready to log in with the restored data."
}

# run_db_migrations(): scripts/update_cli.php --update_db applies ONE version step per call, so repeat it
# until the database reports the latest version (or stops advancing). Needed after a fresh install (db.sql is
# an older schema snapshot) and after a restore (the backup may be older than this code).
run_db_migrations() {
    info "Bringing the database schema up to date (scripts/update_cli.php --update_db)..."
    local i out
    for (( i = 1; i <= 200; i++ )); do
        if ! out="$( cd "${APP_DIR}/scripts" && sudo -u www-data "${RIVETIT_UMASK[@]}" php update_cli.php --update_db 2>&1 )"; then
            error "update_cli.php --update_db failed: ${out}"
            return 1
        fi
        if grep -q "already at the latest version" <<<"${out}"; then
            success "Database schema is current."
            return 0
        fi
    done
    error "Database schema still not current after 200 update steps."
    return 1
}

# apply_network_settings(): writes the proxy count / Cloudflare answers into the app's settings.
apply_network_settings() {
    info "Recording network path: ${LOCAL_PROXIES} local reverse prox$([[ "${LOCAL_PROXIES}" -eq 1 ]] && echo y || echo ies), Cloudflare $([[ "${BEHIND_CLOUDFLARE}" -eq 1 ]] && echo yes || echo no)..."
    if ! ( cd "${APP_DIR}/scripts" && sudo -u www-data "${RIVETIT_UMASK[@]}" php set_network_cli.php --proxies="${LOCAL_PROXIES}" --cloudflare="$([[ "${BEHIND_CLOUDFLARE}" -eq 1 ]] && echo yes || echo no)" ); then
        warn "Could not save the network path. Set it later in Admin > Security > Network path."
        return 0
    fi
    success "Network path saved (change it any time in Admin > Security)."
}

# ---------------------------------------------------------------------------
# Final summary
# ---------------------------------------------------------------------------
# RMM Agent Builder (opt-in): hands over to deploy/setup-build-host.sh once the app and its database exist. A failure here never fails the install;
# the helper can be re-run on its own at any time.
maybe_install_build_host() {
    case "${WITH_BUILD_HOST}" in
        1|y|Y|yes|true) WITH_BUILD_HOST=1 ;;
        0|n|N|no|false) WITH_BUILD_HOST=0 ;;
        "")
            if [[ "${NON_INTERACTIVE}" -eq 0 && -t 0 ]]; then
                local answer=""
                read -r -p "Would you like to install the RMM Agent Builder (build the agent .exe/.msi on this server from the web UI)? [y/N] " answer || true
                WITH_BUILD_HOST="$(normalize_yes_no "${answer:-n}" || echo 0)"
            else
                WITH_BUILD_HOST=0
            fi
            ;;
        *) warn "RIVETIT_WITH_BUILD_HOST has the value '${WITH_BUILD_HOST}'; expected 1 or 0. Skipping the RMM Agent Builder."; WITH_BUILD_HOST=0 ;;
    esac
    if [[ "${WITH_BUILD_HOST}" -ne 1 ]]; then
        info "Skipping the RMM Agent Builder (install it later with: sudo /usr/local/lib/rivetit/deploy/setup-build-host.sh --app-dir=${APP_DIR})."
        return 0
    fi
    if [[ "${SKIP_TLS}" -eq 1 ]]; then
        warn "The RMM Agent Builder needs an https site with a trusted certificate, and --skip-tls leaves a self-signed one. Not installing it now; run 'sudo /usr/local/lib/rivetit/deploy/setup-build-host.sh --app-dir=${APP_DIR}' once TLS works."
        return 0
    fi
    info "Installing the RMM Agent Builder (deploy/setup-build-host.sh)..."
    if ! "${SCRIPT_DIR}/setup-build-host.sh" --yes "--app-dir=${APP_DIR}" "--site-url=https://${DOMAIN}"; then
        warn "The RMM Agent Builder did not finish. The RivetIT install itself is fine. Fix the message above and re-run: sudo /usr/local/lib/rivetit/deploy/setup-build-host.sh --app-dir=${APP_DIR} --site-url=https://${DOMAIN}"
    fi
}

print_summary() {
    local mode_desc
    if [[ "${PROXY_MODE}" -eq 1 ]]; then
        mode_desc="reverse-proxy backend (self-signed cert on :8443 — a proxy in front of this box owns the public TLS endpoint)"
    else
        mode_desc="direct TLS"
    fi

    cat <<EOF

=============================================================================
  RivetIT installed for ${DOMAIN}
=============================================================================

  URL:              https://${DOMAIN}/
  App directory:    ${APP_DIR}
  Database:         ${DB_NAME} (user: ${DB_NAME}@localhost)
  Mode:             ${mode_desc}
  Network path:     ${LOCAL_PROXIES} local reverse prox$([[ "${LOCAL_PROXIES}" -eq 1 ]] && echo y || echo ies), Cloudflare $([[ "${BEHIND_CLOUDFLARE}" -eq 1 ]] && echo yes || echo no)
                    (change in Admin > Security > Network path; its self-check shows
                    the client address the app sees)

  The generated database password was written straight into
  ${APP_DIR}/config.php by scripts/setup_cli.php and was never printed to
  this terminal or to ${LOG_FILE}. It's readable there by root and
  www-data only if you need it again.

  NEXT STEPS
  ----------
  1. $([[ -n "${RESTORE_FROM}" ]] && echo "Log in at the URL above with an account from the restored backup (${RESTORE_FROM})." || echo "Log in at the URL above with the admin account you just created (or were prompted to create).")
  2. The main job in /etc/cron.d/rivetit-${DOMAIN//./-} fires every 5 minutes, but cron/cron.php
     does nothing until you turn on "Enable Cron" in Settings inside the
     app — it defaults to off. Edit the root-owned cron file to change
     frequency. Cron Manager lists this instance's jobs and lets admins edit
     their schedules from the web UI.
  3. See deploy/README.md for updates and backups.
  4. See docs/ISO27001-COMPLIANCE.md for the full Annex A control mapping
     this deployment supports.

  ANOTHER COMPANY?
  -----------------
  Re-run this exact script with a different --domain (and, if sharing this
  box, a different --db-name) to add another company's independent
  instance alongside this one. Already-installed packages and an
  already-active ufw/fail2ban are detected and left alone.

=============================================================================
EOF
}

# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------
main() {
    parse_args "$@"

    if [[ -z "${DOMAIN}" ]]; then
        print_help
        die "--domain is required."
    fi
    validate_domain "${DOMAIN}"

    # First of all: nothing, the root-owned copy of the tools included, is written on a server this cannot be installed on.
    refuse_mysql_server

    # Bootstrap from a reviewed clone: validate it, copy deploy/ to the root-owned tooling dir and continue from that copy (review IR14/IR15).
    rivetit_bootstrap_root "${BASH_SOURCE[0]}" www-data 0 "$@"
    # The clone the operator started from (validated above) is still the SOURCE of the application code (not a fresh GitHub clone).
    [[ -n "${RIVETIT_BOOTSTRAP_CLONE:-}" ]] && REPO_ROOT="${RIVETIT_BOOTSTRAP_CLONE}"
    detect_os

    if [[ -z "${APP_DIR}" ]]; then
        APP_DIR="/var/www/${DOMAIN}"
    fi
    [[ "${APP_DIR}" == /* ]] || die "--app-dir must be an absolute path (got: ${APP_DIR})"

    if [[ -n "${DB_NAME}" ]]; then
        [[ "${DB_NAME}" =~ ^[a-z][a-z0-9_]{0,31}$ ]] || die "--db-name must start with a lowercase letter and contain only [a-z0-9_], max 32 characters (it also becomes the MariaDB username)."
    else
        DB_NAME="$(default_db_name "${DOMAIN}")"
    fi

    NEED_CERTBOT=0
    if [[ "${PROXY_MODE}" -eq 0 && "${SKIP_TLS}" -eq 0 ]]; then
        NEED_CERTBOT=1
    fi
    SSL_CERT_PATH="/etc/ssl/certs/${DOMAIN}.crt"
    SSL_CERT_KEY_PATH="/etc/ssl/private/${DOMAIN}.key"

    validate_restore_args
    validate_non_interactive_requirements
    validate_network_args
    collect_network_path

    setup_logging

    info "=== RivetIT installer starting for ${DOMAIN} ==="
    info "App directory: ${APP_DIR}"
    info "Database name / user: ${DB_NAME}"
    php_repo_frozen_notice "${OS_CODENAME}"
    info "Mode: $([[ "${PROXY_MODE}" -eq 1 ]] && echo 'reverse-proxy backend (self-signed cert)' || echo 'direct TLS')"
    info "Network path: ${LOCAL_PROXIES} local reverse prox$([[ "${LOCAL_PROXIES}" -eq 1 ]] && echo y || echo ies), Cloudflare $([[ "${BEHIND_CLOUDFLARE}" -eq 1 ]] && echo yes || echo no)"

    if [[ "${SKIP_DEPENDENCIES}" -eq 1 ]]; then
        info "Skipping dependency installation (--skip-dependencies): nginx, PHP ${PHP_VERSION}, MariaDB, Redis, and cron must already be installed and available."
    elif [[ "${NON_INTERACTIVE}" -eq 1 ]]; then
        install_packages
    else
        # An interactive run always asks, even with other flags supplied — this is a genuine
        # system-level change (may add a package repository, runs apt-get install, enables/starts services) that
        # --skip-firewall/--skip-fail2ban's silent-flag convention doesn't fit as well: those
        # only affect THIS instance, installing packages affects the whole box. Default answer
        # is yes (a bare Enter installs) since that is what a genuinely fresh box needs.
        install_deps_answer=""
        read -r -p "Install dependencies (nginx, PHP ${PHP_VERSION}, MariaDB, Redis, cron)? [Y/n] " install_deps_answer || true
        case "${install_deps_answer}" in
            [nN]*)
                info "Skipping dependency installation (answered no): nginx, PHP ${PHP_VERSION}, MariaDB, Redis, and cron must already be installed and available."
                ;;
            *)
                install_packages
                ;;
        esac
    fi
    provision_app_code
    setup_upload_dirs
    set_file_permissions
    ignore_git_filemode "${APP_DIR}" www-data
    record_web_user

    # set -x is already active here (setup_logging above) — disable tracing
    # for exactly this assignment so the secret never lands in the terminal
    # or in ${LOG_FILE} as a "+ DB_PASSWORD=..." trace line.
    set +x
    DB_PASSWORD="$(gen_secret 32)"
    set -x
    ensure_rivetit_redis "${SCRIPT_DIR}/templates"
    provision_database

    bootstrap_selfsigned_cert
    render_nginx_vhost
    maybe_run_certbot

    apply_php_hardening
    apply_mariadb_hardening

    configure_firewall
    configure_fail2ban

    install_cron_entry
    install_backup_timers
    enable_tooling_refresh
    install_cron_manager_helper
    local fresh_app=0
    [[ -f "${APP_DIR}/config.php" ]] || fresh_app=1
    if [[ -n "${RESTORE_FROM}" ]]; then
        run_app_restore
    else
        run_app_setup
    fi
    run_db_migrations || die "The database update did not finish (see the error above), so this install is NOT complete. Fix the cause, then run: cd ${APP_DIR}/scripts && sudo -u www-data php update_cli.php --update_db   (repeat until it reports the latest version)."
    if [[ "${fresh_app}" -eq 1 || "${NETWORK_EXPLICIT}" -eq 1 ]]; then
        apply_network_settings
    else
        info "Existing install and no --local-proxies/--cloudflare given: leaving the saved network path unchanged."
    fi

    maybe_install_build_host

    # What people will actually open. Direct TLS and --skip-tls serve https on 443 (80 only redirects); --proxy-mode adds 8443 for the proxy.
    verify_signin_page "${DOMAIN}" "$([[ "${PROXY_MODE}" -eq 1 ]] && echo 8443 || echo 443)" 80 443

    set +x
    print_summary
    php_repo_frozen_notice "${OS_CODENAME}"
}

main "$@"
