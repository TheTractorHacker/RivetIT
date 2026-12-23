#!/usr/bin/env bash
# Temporary copies of config.php: private while written, removed on exit, INT, TERM and HUP, cleared by the next update when a kill left one,
# and refused by the web rules. Real functions of deploy/ and setup/, temporary folders, stubs, a throwaway nginx when the binary is there;
# no root, no database.
# Run: bash tests/deploy_config_temp_copies.sh
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
command -v php >/dev/null || { echo "SKIP: needs php"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
umask 022
T="$(mktemp -d)" || exit 1; NGINX_PID=""
trap '[[ -z "$NGINX_PID" ]] || kill "$NGINX_PID" 2>/dev/null; rm -rf -- "${T:?}"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
HEX="$(printf 'ab%.0s' {1..16})"
# run CODE: in a shell with the real common.sh; this account stands in for the web account
run() { ( source "$ROOT/deploy/lib/common.sh"; set +e; as_app_user() { shift; "$@"; }; T="$T"; eval "$1" ) 2>&1; }
fresh() { rm -rf -- "${T:?}/app"; mkdir "$T/app"; printf "<?php\n\$config_settings_enc_key = 'aa';\n\$config_app_name = 'x';\n" > "$T/app/config.php"
          chmod "${1:-640}" "$T/app/config.php"; cp -p "$T/app/config.php" "$T/before"; : > "$T/seen"; }
untouched() { cmp -s "$T/app/config.php" "$T/before" && [[ "$(ls -A "$T/app")" == config.php ]]; }

echo "-- restore: the settings key"
# a stand-in chmod, the step between writing the copy and the rename: note the copy's name, mode and content, then signal the writer
mkdir "$T/bin"
cat > "$T/bin/chmod" <<SH
#!/bin/sh
for f; do :; done
stat -c '%a %n' -- "\$f" > "$T/seen"
grep -q "$HEX" "\$f" && echo has-key >> "$T/seen"
[ -z "\$SIG" ] || { kill -s "\$SIG" "\$PPID"; exit 0; }
exit 1
SH
chmod 755 "$T/bin/chmod"
for sig in INT TERM HUP ''; do
    fresh
    o="$(SIG="$sig" run "PATH=\"$T/bin:\$PATH\"; as_app_user() { shift; env --default-signal=INT,TERM,HUP \"\$@\"; }; apply_settings_enc_key \"$T/app/config.php\" $HEX; echo WENT-ON")"
    name="${sig:-a failed step}"
    [[ "$(head -1 "$T/seen")" == "600 $T/app/.config.php."???????? && "$(sed -n 2p "$T/seen")" == has-key ]] && ok "$name: the copy is .config.php.XXXXXXXX, 0600 while it holds the key" || bad "$name: $(cat "$T/seen") $o"
    untouched && [[ "$o" != *WENT-ON* ]] && ok "$name: the copy is removed, config.php unchanged" || bad "$name: $(ls -A "$T/app") $o"
done
# as root, runuser adds its own TERM to the signal the whole restore got: a second signal must not cut the removal short
fresh
printf '#!/bin/sh\nkill -s INT "$PPID"; kill -s TERM "$PPID"\n' > "$T/bin/chmod"
for i in 1 2 3 4 5; do
    o="$(run "PATH=\"$T/bin:\$PATH\"; as_app_user() { shift; env --default-signal=INT,TERM,HUP \"\$@\"; }; apply_settings_enc_key \"$T/app/config.php\" $HEX; echo WENT-ON")"
    untouched && [[ "$o" != *WENT-ON* ]] || break
done
untouched && [[ "$o" != *WENT-ON* ]] && ok "two signals at once: the copy is removed, config.php unchanged" || bad "two signals: $(ls -A "$T/app") $o"
# ...also when the second one lands inside the cleanup itself: here a TERM is sent just before the rm that removes the copy
fresh
cat > "$T/second" <<'SH'
rm() { echo sent >> "$SENT"; kill -s TERM $$; command rm "$@"; }
SH
printf '#!/bin/sh\nkill -s INT "$PPID"\n' > "$T/bin/chmod"; : > "$T/sent"
o="$(run "PATH=\"$T/bin:\$PATH\"; as_app_user() { shift; [[ \$1 == bash ]] || { \"\$@\"; return; }; env --default-signal=INT,TERM,HUP BASH_ENV=\"$T/second\" SENT=\"$T/sent\" \"\$@\"; }; apply_settings_enc_key \"$T/app/config.php\" $HEX; echo WENT-ON")"
[[ -s "$T/sent" ]] && untouched && [[ "$o" != *WENT-ON* ]] && ok "a second signal during the cleanup: the copy is still removed" || bad "signal in cleanup (sent: $(cat "$T/sent")): $(ls -A "$T/app") $o"
for mode in 640 600 660; do
    fresh "$mode"; g="$(stat -c %u:%g "$T/app/config.php")"; o="$(run "apply_settings_enc_key \"$T/app/config.php\" $HEX")"
    grep -q "'$HEX';" "$T/app/config.php" && grep -q "config_app_name = 'x'" "$T/app/config.php" && [[ "$(stat -c %a "$T/app/config.php")" == "$mode" && "$(stat -c %u:%g "$T/app/config.php")" == "$g" && "$(ls -A "$T/app")" == config.php ]] \
        && ok "rewritten, mode $mode and owner kept, nothing left" || bad "mode $mode: $o / $(ls -lA "$T/app")"
done
other="$(id -G | tr ' ' '\n' | grep -vx "$(id -g)" | head -1)"
fresh
if [[ -n "$other" ]] && chgrp "$other" "$T/app/config.php" 2>/dev/null; then
    run "apply_settings_enc_key \"$T/app/config.php\" $HEX" >/dev/null
    [[ "$(stat -c %g "$T/app/config.php")" == "$other" ]] && ok "config.php keeps its group" || bad "group: $(stat -c %g "$T/app/config.php") != $other"
else echo "SKIP group check: this account has one group"; fi

echo "-- setup code"
fresh
MODEFILE="$T/seen" php -d disable_functions=chmod -r '
function chmod($f, $m) { file_put_contents(getenv("MODEFILE"), sprintf("%o %s", fileperms($f) & 0777, basename($f))); exit(3); }
require $argv[1]; setConfigFlagAtomic($argv[2], "config_enable_setup", 0);' "$ROOT/setup/setup_functions.php" "$T/app/config.php" >/dev/null 2>&1
[[ "$(cat "$T/seen")" == "600 .config.php."???????? ]] && untouched && ok "setup: 0600 copy with the dot name, removed on exit" || bad "setup: $(cat "$T/seen") / $(ls -A "$T/app")"
fresh
php -r 'require $argv[1]; setConfigFlagAtomic($argv[2], "config_enable_setup", 0);' "$ROOT/setup/setup_functions.php" "$T/app/config.php"
grep -q 'config_enable_setup = 0;' "$T/app/config.php" && [[ "$(stat -c %a "$T/app/config.php")" == 640 && "$(ls -A "$T/app")" == config.php ]] && ok "setup: written, mode kept, nothing left" || bad "setup write: $(ls -lA "$T/app")"

echo "-- the next update clears old leftovers"
fresh
old=(.config.php.Ab12Cd34 .config.php.zzzzzzzz)
keep=(.config.php.Ab12Cd .config.php.Ab12Cd3 .config.php.Ab12Cd345 .config.php.bak .config.php.Ab-2Cd34 config.php.Ab12Cd34 x.config.php.Ab12Cd34)
mkdir "$T/app/sub"
for f in "${old[@]}" "${keep[@]}" sub/.config.php.Ab12Cd34; do echo s > "$T/app/$f"; touch -d '2 hours ago' "$T/app/$f"; done
echo s > "$T/app/.config.php.New12345"; ln -s config.php "$T/app/.config.php.Link1234"; touch -h -d '2 hours ago' "$T/app/.config.php.Link1234"
# leftovers OWNER: the real function; WEB is the recorded web account, the stub sudo notes which account was asked for
leftovers() { ( eval "$(sed -n '/^remove_config_leftovers() {/,/^}/p' "$ROOT/deploy/update.sh")"; APP_DIR="$T/app"; OWNER="$1"; : > "$T/users"
    rivetit_web_user() { echo "${WEB:-}"; }; sudo() { echo "$2" >> "$T/users"; shift 2; "$@"; }; warn() { echo "WARN $*"; }; remove_config_leftovers ) 2>&1; }
o="$(WEB=web-account leftovers code-owner)"
gone=1; for f in "${old[@]}"; do [[ -e "$T/app/$f" ]] && gone=0; done
[[ $gone == 1 && "$(sort -u "$T/users")" == web-account ]] && ok "old leftovers are removed, as the web user" || bad "left: $(ls -A "$T/app") $o"
kept=1; for f in "${keep[@]}" sub/.config.php.Ab12Cd34 .config.php.New12345 .config.php.Link1234 config.php; do [[ -e "$T/app/$f" ]] || kept=0; done
[[ $kept == 1 ]] && ok "other names, a fresh copy, a link and a subfolder are left alone" || bad "removed too much: $(ls -A "$T/app")"
o="$(WEB='' leftovers root)"
[[ "$o" == *WARN* && ! -s "$T/users" ]] && ok "root is never the account that removes" || bad "root: $o $(cat "$T/users")"
awk '/^main\(\) \{/,/^}/' "$ROOT/deploy/update.sh" | grep -qx '    remove_config_leftovers' && ok "update.sh calls it" || bad "update.sh does not call it"

echo "-- web server rules"
# Apache: the root .htaccess patterns, matched as regular expressions (no live Apache here)
for p in /.config.php.Ab12Cd34 /sub/dir/.config.php.Ab12Cd34; do
    hit=0; while read -r re; do [[ "$p" =~ $re ]] && hit=1; done < <(sed -n 's/^RedirectMatch 404 //p' "$ROOT/.htaccess")
    [[ $hit == 1 ]] && ok ".htaccess pattern refuses $p" || bad ".htaccess does not refuse $p"
done
for f in deploy/templates/rivetit-locations.conf docker/nginx.conf; do
    grep -qF 'location ~ /\. {' "$ROOT/$f" && ok "$f has the dot-file rule" || bad "$f: no dot-file rule"
done
if command -v nginx >/dev/null && command -v curl >/dev/null; then
    port="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')"
    mkdir "$T/web" "$T/ng"; echo SECRET > "$T/web/.config.php.Ab12Cd34"; echo x > "$T/web/plain.txt"
    rule="$(awk '/^location ~ \/\\\. \{/,/^}/' "$ROOT/deploy/templates/rivetit-locations.conf")"
    {
        printf 'daemon off; pid %s/ng/pid; error_log %s/ng/err; events {}\n' "$T" "$T"
        printf 'http { access_log off;\n'
        for d in client_body proxy fastcgi uwsgi scgi; do printf '%s_temp_path %s/ng/%s;\n' "$d" "$T" "$d"; done
        printf 'server { listen 127.0.0.1:%s; root %s/web;\n%s\n} }\n' "$port" "$T" "$rule"
    } > "$T/ng/conf"
    nginx -e "$T/ng/err" -c "$T/ng/conf" >/dev/null 2>&1 & NGINX_PID=$!
    code() { curl -s -o /dev/null -w '%{http_code}' --path-as-is "http://127.0.0.1:$port$1"; }
    for _ in $(seq 50); do [[ "$(code /plain.txt)" == 200 ]] && break; sleep 0.1; done
    if [[ "$(code /plain.txt)" == 200 ]]; then
        c="$(code /.config.php.Ab12Cd34) $(code /%2Econfig.php.Ab12Cd34)"
        [[ "$c" == "403 403" ]] && ok "nginx dot-file rule refuses the copy" || bad "nginx answers $c"
    else bad "throwaway nginx did not start: $(cat "$T/ng/err" 2>/dev/null)"; fi
else echo "SKIP nginx rule: no nginx or curl"; fi
exit $fail
