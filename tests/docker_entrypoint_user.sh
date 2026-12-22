#!/usr/bin/env bash
# docker/entrypoint.sh install_composer_deps: PHP and composer from the checkout run as the web user, never as root. Stand-ins, no Docker.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
APP_DIR="$T/app"; mkdir -p "$APP_DIR"; echo '{}' >"$APP_DIR/composer.json"
log="$T/log"; answer="packages missing"
runuser() { [[ "$1 $2 $3" == "-u www-data --" ]] || { echo "BADUSER $*" >>"$log"; return 1; }; shift 3; echo "as-web $*" >>"$log"; [[ "$1" != php ]] || printf '%s' "$answer"; }
php() { echo "AS-ROOT php $*" >>"$log"; }
composer() { echo "AS-ROOT composer $*" >>"$log"; }
chown() { echo "chown $*" >>"$log"; }
eval "$(sed -n '/^install_composer_deps() {/,/^}/p' "$ROOT/docker/entrypoint.sh")"
install_composer_deps >/dev/null 2>&1
grep -q '^as-web php ' "$log" && grep -q '^as-web env COMPOSER_HOME=.* composer install .*--no-plugins --no-scripts' "$log" && ok "check and install run as the web user" || bad "$(cat "$log")"
grep -q '^AS-ROOT\|^BADUSER' "$log" && bad "something ran as root: $(cat "$log")" || ok "nothing ran as root"
: >"$log"; answer=""; install_composer_deps >/dev/null 2>&1; grep -q 'composer install' "$log" && bad "installed although nothing was missing" || ok "nothing missing: nothing installed"
: >"$log"; answer="x"; rm -rf "${APP_DIR:?}/vendor"; ln -s /tmp "$APP_DIR/vendor"
install_composer_deps >/dev/null 2>&1; grep -q 'composer install\|^chown' "$log" && bad "followed a vendor link" || ok "a vendor link is left alone"
exit $fail
