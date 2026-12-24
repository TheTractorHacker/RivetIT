#!/usr/bin/env bash
# Where PHP comes from (lib/php_repo.sh, includes/php_repo.php): packages.sury.org on 24.04 with the signing key checked first, nothing
# third-party on 26.04, and a notice (never a switch) for a server still on the frozen ppa:ondrej/php. Stubbed curl / dpkg / gpg and a
# made-up system folder; nothing on this machine is read or changed and nothing is downloaded.
set -uo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="${here}/.."
. "${here}/support/test_env.sh"   # tests/redis_isolation_scan.php: a test that runs php never reaches the live Redis
d="$(mktemp -d)"
trap 'rm -rf "${d}"' EXIT
fail=0
ok() { echo "ok   $1"; }
bad() { echo "FAIL $1: ${2:-}"; fail=1; }
has() { if grep -qF -- "$3" <<<"$2"; then ok "$1"; else bad "$1" "$2"; fi; }
is() { if [[ "$2" == "$3" ]]; then ok "$1"; else bad "$1" "got '$2', expected '$3'"; fi; }

[[ "${EUID}" -ne 0 ]] || { echo "SKIP: run as an ordinary user (the made-up system folder is not honoured for root)"; exit 77; }

FPR=15058500A0235D97F5D10063B188E2B695BD4743
mkdir "${d}/bin"
cat > "${d}/bin/curl" <<'STUB'
#!/usr/bin/env bash
echo "curl $*" >> "${CALLS}"
[[ "${CURL_RC:-0}" == 0 ]] || exit "${CURL_RC}"
while [[ $# -gt 0 ]]; do [[ "$1" != -o ]] || : > "$2"; shift; done
STUB
cat > "${d}/bin/dpkg-deb" <<'STUB'
#!/usr/bin/env bash
mkdir -p "$3/usr/share/keyrings" "$3/etc/apt/trusted.gpg.d"
echo "${KEY_FPR}" > "$3/usr/share/keyrings/debsuryorg-archive-keyring.gpg"
echo "${OTHER_FPR:-${KEY_FPR}}" > "$3/etc/apt/trusted.gpg.d/debsuryorg-archive.gpg"
STUB
cat > "${d}/bin/gpg" <<'STUB'
#!/usr/bin/env bash
file="${!#}"
while read -r fpr; do printf 'pub:-:3072:1:X:1:::-:::scESC:\nfpr:::::::::%s:\nsub:-:\nfpr:::::::::0000:\n' "${fpr}"; done < <(tr ' ' '\n' < "${file}")
STUB
cat > "${d}/bin/dpkg" <<'STUB'
#!/usr/bin/env bash
echo "dpkg $*" >> "${CALLS}"
STUB
cat > "${d}/bin/dpkg-query" <<'STUB'
#!/usr/bin/env bash
exit 1
STUB
chmod +x "${d}/bin/"*
export PATH="${d}/bin:${PATH}" CALLS="${d}/calls" PHP_REPO_ROOT="${d}/root"

apt="${d}/root/etc/apt"
system() { rm -rf "${d}/root"; mkdir -p "${apt}/sources.list.d"; : > "${CALLS}"; export KEY_FPR="${FPR}" OTHER_FPR="" CURL_RC=0; }
lib() { bash -c 'set -euo pipefail; die() { echo "DIE $*"; exit 1; }; info() { echo "INFO $*"; }; warn() { echo "WARN $*" >&2; }; source "$1"; shift; eval "$*"' _ "${repo}/deploy/lib/php_repo.sh" "$@" 2>&1; }
src="${apt}/sources.list.d/php.sources"

# ---- adding the source
system; out="$(lib 'php_repo_add_sury noble')"; is "24.04: the source is added" "$?" 0
is "as a deb822 entry with Signed-By" "$(cat "${src}" 2>/dev/null)" "$(printf 'Types: deb\nURIs: https://packages.sury.org/php/\nSuites: noble\nComponents: main\nSigned-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg')"
has "the keyring package is installed" "$(cat "${CALLS}")" "dpkg -i "
has "it is fetched over https only" "$(cat "${CALLS}")" "--proto =https"
: > "${CALLS}"; out="$(lib 'php_repo_add_sury noble')"; is "a second run succeeds" "$?" 0
is "and downloads and installs nothing" "$(cat "${CALLS}")" ""
system; export KEY_FPR=1111111111111111111111111111111111111111; out="$(lib 'php_repo_add_sury noble')"; is "a wrong key stops" "$?" 1
has "and says why" "${out}" "NOT installed"
is "no package is installed" "$(grep -c '^dpkg -i' "${CALLS}")" 0
is "no source is written" "$([[ -e "${src}" ]] && echo yes || echo no)" no
system; export OTHER_FPR="${FPR} 2222222222222222222222222222222222222222"; out="$(lib 'php_repo_add_sury noble')"; is "an extra key in the package stops" "$?" 1
is "no package is installed" "$(grep -c '^dpkg -i' "${CALLS}")" 0
system; export CURL_RC=22; out="$(lib 'php_repo_add_sury noble')"; is "a failed download stops" "$?" 1
is "nothing is installed or written" "$(grep -c '^dpkg' "${CALLS}")$([[ -e "${src}" ]] && echo yes || echo no)" 0no
system; echo "Types: deb" > "${src}"; out="$(lib 'php_repo_add_sury noble')"; is "another php.sources is not overwritten" "$?" 1
system; lib 'php_repo_add_sury noble; php_repo_remove_added' >/dev/null; is "a refused install takes the source back" "$([[ -e "${src}" ]] && echo yes || echo no)" no
has "and the keyring package" "$(cat "${CALLS}")" "dpkg --purge debsuryorg-archive-keyring"
out="$(lib 'php_repo_require_sury ubuntu noble')"; is "24.04 may add it" "$?" 0
for os in "ubuntu resolute" "ubuntu jammy" "debian trixie"; do
    out="$(lib "php_repo_require_sury ${os}")"; is "${os}: no third-party repository" "$?" 1
done

# ---- the frozen PPA
PPA=https://ppa.launchpadcontent.net/ondrej/php/ubuntu/
frozen() { lib php_repo_frozen_files; }
php_frozen() { php -r 'require $argv[1]; foreach (phpRepoFrozenPpaFiles($argv[2]) as $f) { echo substr($f, strlen($argv[3])), "\n"; }' "${repo}/includes/php_repo.php" "${apt}" "${d}/root" 2>&1; }
both() { is "$1 (shell)" "$(frozen)" "$2"; is "$1 (PHP)" "$(php_frozen)" "$2"; }
one=/etc/apt/sources.list.d/ondrej.sources
system; both "no apt sources at all" ""
system; printf 'Types: deb\nURIs: %s\nSuites: noble\nComponents: main\nSigned-By:\n -----BEGIN-----\n .\n x\n' "${PPA}" > "${d}/root${one}"; both "a deb822 entry is found" "${one}"
system; printf 'Types: deb\nURIs: %s\nSuites: noble\nEnabled: no\n' "${PPA}" > "${d}/root${one}"; both "a disabled entry is not" ""
system; printf 'Types: deb\nURIs: http://archive.ubuntu.com/ubuntu/\nEnabled: no\n\nTypes: deb\nURIs:\n %s\n' "${PPA}" > "${d}/root${one}"; both "a second stanza with a continued URI line" "${one}"
system; echo "deb [signed-by=/x.gpg] http://ppa.launchpad.net/ondrej/php/ubuntu noble main" > "${apt}/sources.list"; both "a one-line entry in sources.list" /etc/apt/sources.list
system; printf '# deb %s noble main\ndeb http://archive.ubuntu.com/ubuntu noble main # %s\ndeb https://ppa.launchpadcontent.net/ondrej/php-qa/ubuntu noble main\ndeb https://ppa.launchpadcontent.net/ondrej/nginx/ubuntu noble main\ndeb https://packages.sury.org/php/ noble main\n' "${PPA}" "${PPA}" > "${apt}/sources.list.d/a.list"; both "comments, other PPAs and sury are not" ""
system; printf 'URIs: %s\n' "${PPA}" > "${d}/root${one}"; chmod 000 "${d}/root${one}"; both "an unreadable file is skipped without an error" ""
out="$(lib 'php_repo_frozen_notice noble; echo after')"; is "and the notice does not fail" "${out}" after
system; echo "deb ${PPA} noble main" > "${apt}/sources.list"
out="$(lib 'php_repo_frozen_notice noble')"; has "24.04 is told how to move" "${out}" "sudo apt install debsuryorg-repository-php"
has "and to review the upgrade" "${out}" "read the list"
is "the notice changes nothing" "$(cat "${apt}/sources.list")$(cat "${CALLS}")" "deb ${PPA} noble main"
echo 'VERSION_CODENAME=resolute' > "${d}/os"
out="$(php -r 'require $argv[1]; echo phpRepoFrozenPpaNotice($argv[2], $argv[3]);' "${repo}/includes/php_repo.php" "${apt}" "${d}/os")"
has "26.04 is told to remove the PPA" "${out}" "sudo add-apt-repository --remove ppa:ondrej/php && sudo apt update"
is "and nothing else is suggested" "$(grep -c debsuryorg <<<"${out}")" 0

# ---- install.sh: install_packages
fn() { sed -n "/^$1() {/,/^}/p" "${repo}/deploy/install.sh"; }
cat > "${d}/bin/apt-cache" <<'STUB'
#!/usr/bin/env bash
grep -qs packages.sury.org "${PHP_REPO_ROOT}/etc/apt/sources.list.d/php.sources"
STUB
cat > "${d}/bin/apt-get" <<'STUB'
#!/usr/bin/env bash
echo "apt-get $*" >> "${CALLS}"
[[ "$1" != -s ]] || cat "${SIM}" 2>/dev/null
exit 0
STUB
chmod +x "${d}/bin/apt-cache" "${d}/bin/apt-get"
export SIM="${d}/sim" NON_INTERACTIVE=1
run_install() {
    bash -c 'set -euo pipefail
        die() { echo "DIE $*"; exit 1; }; info() { :; }; warn() { echo "WARN $*"; }; success() { :; }; announce() { :; }
        source "$1"; source "$2"; eval "$3"
        package_installed() { [[ "$1" != nginx && ( "$1" != php* || -n "${PHP_INSTALLED:-}" ) ]]; }
        ensure_service() { :; }; service_is_active() { return 0; }
        PHP_VERSION=8.5 OS_ID="${5}" OS_CODENAME="$4" REQUIRED_BASE_PACKAGES=(nginx) REQUIRED_PHP_PACKAGES=(php8.5-fpm)
        install_packages' _ "${repo}/deploy/lib/pkg_guard.sh" "${repo}/deploy/lib/php_repo.sh" "$(fn check_packages; fn apt_install_if_missing; fn install_packages)" "$1" "${2:-ubuntu}" 2>&1
}
system; : > "${SIM}"; out="$(run_install noble)"; is "install.sh on 24.04 adds the source and installs PHP" "$?" 0
has "PHP is installed without removals" "$(cat "${CALLS}")" "apt-get install -y --no-remove nginx php8.5-fpm"
system; out="$(run_install resolute)"; is "install.sh on 26.04 without PHP stops" "$?" 1
is "and adds nothing" "$(grep -c '^curl\|^dpkg' "${CALLS}")$([[ -e "${src}" ]] && echo yes || echo no)" 0no
# ---- any other system: goes on only when PHP is already there, and never gets a repository
for os in "jammy ubuntu" "trixie debian"; do
    read -r code id <<<"${os}"
    system; out="$(run_install "${code}" "${id}")"; is "${id} ${code} without PHP stops" "$?" 1
    has "naming what is missing" "${out}" "missing: php8.5-fpm"
    is "before anything is installed or added (${code})" "$(grep -cE '^(curl|dpkg)|^apt-get (install|-s)' "${CALLS}")$([[ -e "${src}" ]] && echo yes || echo no)" 0no
    system; out="$(PHP_INSTALLED=1 run_install "${code}" "${id}")"; is "${id} ${code} with PHP installed goes on" "$?" 0
    has "and says it is not tested" "${out}" "NOT TESTED"
    has "and that updates are the owner's job" "${out}" "keeping PHP updated is your job"
    is "no repository is added (${code})" "$(grep -cE '^(curl|dpkg)|add-apt' "${CALLS}")$([[ -e "${src}" ]] && echo yes || echo no)" 0no
done
system; out="$(PHP_INSTALLED=1 run_install noble)"; is "24.04 gets no such notice" "$(grep -c 'NOT TESTED' <<<"${out}")" 0

system; echo "Remv something [1]" > "${d}/sim.after"
cat > "${d}/bin/apt-get" <<'STUB'
#!/usr/bin/env bash
echo "apt-get $*" >> "${CALLS}"
# removals only once the new repository is there
[[ "$1" != -s || ! -e "${PHP_REPO_ROOT}/etc/apt/sources.list.d/php.sources" ]] || echo "Remv something [1]"
exit 0
STUB
out="$(run_install noble)"; is "a removal after adding the source stops" "$?" 1
is "and the source is taken back" "$([[ -e "${src}" ]] && echo yes || echo no)" no
is "nothing from it was installed" "$(grep -c 'install -y --no-remove .*php' "${CALLS}")" 0
system
cat > "${d}/bin/apt-get" <<'STUB'
#!/usr/bin/env bash
echo "apt-get $*" >> "${CALLS}"
# the index refresh fails once the new repository is there
[[ "$1" != update || ! -e "${PHP_REPO_ROOT}/etc/apt/sources.list.d/php.sources" ]] || exit 100
exit 0
STUB
out="$(run_install noble)"; is "a failed apt-get update after adding the source stops" "$?" 1
has "saying so" "${out}" "apt-get update failed with the new source"
is "and the source is taken back" "$([[ -e "${src}" ]] && echo yes || echo no)" no
has "with the keyring package" "$(cat "${CALLS}")" "dpkg --purge debsuryorg-archive-keyring"
is "install.sh no longer adds the PPA" "$(grep -c 'add-apt-repository -y ppa:' "${repo}/deploy/install.sh")" 0

exit "${fail}"
