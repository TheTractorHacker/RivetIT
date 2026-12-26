#!/usr/bin/env bash
# The instant "Run now" installer, run as an ordinary user in private folders (systemd is not called): what it writes and what it refuses.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
[[ "$(id -u)" -ne 0 ]] || { echo "SKIP  run as an ordinary user"; exit 77; }
T="$(mktemp -d /tmp/instant-dep.XXXXXX)"; trap 'rm -rf "${T:?}"' EXIT
fail=0
ok() { if [[ "$1" -eq 0 ]]; then echo "PASS  $2"; else echo "FAIL  $2"; sed 's/^/      /' "$T/log" | tail -n 8; fail=1; fi; }
me=nobody   # an account without administrator rights; nothing is run as it
mkdir -p "$T/dest" "$T/units" "$T/app/vendor/rivet/rivet-core/scripts" "$T/app2/vendor/rivet/rivet-core/scripts" "$T/tools"
touch "$T/app/vendor/rivet/rivet-core/scripts/rmm-instant-hub.php" "$T/app2/vendor/rivet/rivet-core/scripts/rmm-instant-hub.php"
cp -r "$ROOT/deploy/." "$T/tools/"
echo "$me" > "$T/web-user"
echo "user $me;" > "$T/nginx.conf"
run() {   # run ARGS... (the web-user record and "root" ownership are the test's own)
    env RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_TRUSTED_DIR="$T/dest" RIVETIT_UNIT_DIR="$T/units" \
        RIVETIT_NGINX_CONF="${NGINX_CONF_T:-$T/nginx.conf}" RIVETIT_WEB_USER_FILE="$T/web-user" RIVETIT_SYSTEMCTL="${SYSTEMCTL_T:-true}" bash "$T/tools/install-instant-delivery.sh" "$@" >"$T/log" 2>&1
}
chmod -R go-w "$T"
run --app-dir="$T/app"; ok $? "installs"
u="$T/units/rivetit-instant.service"
grep -qx "User=$me" "$u" && grep -qF "$T/app/vendor/rivet/rivet-core/scripts/rmm-instant-hub.php --dir=/run/rivetit-instant" "$u" && ! grep -q '^[^#]*@[A-Z_]*@' "$u"; ok $? "the unit runs as the web user, from the app folder, with every name filled in"
[[ "$(cat "$T/dest/instant.conf")" == "app_dir=$T/app" ]]; ok $? "the record names the app folder"
run --app-dir="$T/app2"; [[ $? -ne 0 ]] && grep -q 'already belongs' "$T/log"; ok $? "a second installation is refused"
run --app-dir="$T/app/../app"; [[ $? -ne 0 ]]; ok $? "a path with .. is refused"
run --app-dir="$T/a b"; [[ $? -ne 0 ]]; ok $? "a path with a space is refused"
echo "user daemon;" > "$T/other.conf"; NGINX_CONF_T="$T/other.conf" run --app-dir="$T/app"; [[ $? -ne 0 ]] && grep -q 'gpasswd' "$T/log"; ok $? "nginx under an account that cannot enter the directory is refused, with the command"
# a service that does not start: nothing is left, and the next run sets it up
printf '#!/bin/sh\necho "$*" >> "%s/sc.log"\n[ "$1" = "$(cat "%s/sc.fail")" ] && exit 1\nexit 0\n' "$T" "$T" > "$T/systemctl"; chmod 0755 "$T/systemctl"
for step in enable restart is-active; do
    echo "$step" > "$T/sc.fail"; : > "$T/sc.log"
    SYSTEMCTL_T="$T/systemctl" run --app-dir="$T/app"
    [[ $? -ne 0 && ! -e "$u" && ! -e "$T/dest/instant.conf" ]] && grep -q '^disable --now' "$T/sc.log" && [[ -z "$(ls "$T/dest" "$T/units" | grep '\.new$')" ]]
    ok $? "a failing '$step' leaves no unit, no record and nothing enabled"
done
echo none > "$T/sc.fail"; SYSTEMCTL_T="$T/systemctl" run --app-dir="$T/app"
[[ $? -eq 0 && -f "$u" && "$(cat "$T/dest/instant.conf")" == "app_dir=$T/app" ]] && ! grep -q 'disable' <(tail -n 3 "$T/sc.log"); ok $? "running it again sets it up"
run --remove; [[ $? -eq 0 && ! -e "$u" && ! -e "$T/dest/instant.conf" ]]; ok $? "--remove takes the unit and the record away"
exit $fail
