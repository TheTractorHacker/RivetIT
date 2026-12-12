#!/usr/bin/env bash
# Review IR38: rivetit_user_sudo_capable (the real helper in deploy/lib/common.sh) against fake sudoers files: user lists, User_Alias (nested),
# ALL with negations, shells/interpreters/env, wildcard and directory commands, Cmnd_Alias, continuations, #uid, groups, sudoers.d.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir -p "$T/d"
ME="$(id -un)"; MEUID="$(id -u)"
cap() { # cap USER 'sudoers text' [groups]   -> rc 0 when judged sudo-capable
    printf '%b\n' "$2" > "$T/sudoers"
    ( source "$ROOT/deploy/lib/common.sh"; RIVETIT_SUDOERS_FILE="$T/sudoers" RIVETIT_SUDOERS_DIR="$T/d" RIVETIT_USER_GROUPS="${3:-}" rivetit_user_sudo_capable "$1" ) >"$T/why" 2>&1
}
yes() { cap www-data "$2" "${3:-}" && ok "capable: $1" || bad "MISSED (not flagged): $1"; }
no()  { cap www-data "$2" "${3:-}" && bad "FALSE POSITIVE: $1 ($(cat "$T/why"))" || ok "not capable: $1"; }
yes "plain NOPASSWD ALL"            'www-data ALL=(ALL) NOPASSWD: ALL'
yes "user list with comma+space"    'www-data, deploy ALL=(ALL) NOPASSWD: ALL'
yes "user list second entry"        'deploy,www-data ALL=(ALL) ALL'
yes "User_Alias"                    'User_Alias WEB = www-data\nWEB ALL=(ALL) NOPASSWD: ALL'
yes "User_Alias defined after use"  'WEB ALL=(ALL) NOPASSWD: ALL\nUser_Alias WEB = deploy, www-data'
yes "nested User_Alias"             'User_Alias A = www-data\nUser_Alias B = bob, A\nB ALL=(ALL) ALL'
yes "ALL with a negation"           'www-data ALL=(ALL) NOPASSWD: ALL, !/usr/bin/passwd'
yes "ALL then !/bin/su"             'www-data ALL=(ALL) ALL, !/bin/su'
yes "/bin/bash"                     'www-data ALL=(root) NOPASSWD: /bin/bash'
yes "/bin/sh"                       'www-data ALL=(root) NOPASSWD: /bin/sh'
yes "/usr/bin/env"                  'www-data ALL=(root) NOPASSWD: /usr/bin/env'
yes "python interpreter"            'www-data ALL=(root) NOPASSWD: /usr/bin/python3 /tmp/x.py'
yes "shell among other commands"    'www-data ALL=(root) NOPASSWD: /usr/bin/id, /bin/bash'
yes "wildcard in the path"          'www-data ALL=(root) NOPASSWD: /usr/local/sbin/*'
yes "wildcard command /usr/bin/*"   'www-data ALL=(root) NOPASSWD: /usr/bin/*'
yes "whole directory"               'www-data ALL=(root) NOPASSWD: /usr/local/sbin/'
yes "everyone: ALL ALL=(ALL) ALL"   'ALL ALL=(ALL) ALL'
yes "%group rule"                   '%webgrp ALL=(ALL) ALL' "www-data webgrp"
yes "Cmnd_Alias of shells"          'Cmnd_Alias SH = /usr/bin/id, /bin/bash\nwww-data ALL=(root) NOPASSWD: SH'
yes "nested Cmnd_Alias"             'Cmnd_Alias X = /bin/sh\nCmnd_Alias Y = /usr/bin/id, X\nwww-data ALL=(root) Y'
yes "line continuation"             'www-data ALL=(root) \\\n  NOPASSWD: /usr/bin/id, \\\n  /bin/bash'
yes "ALL spelled with tags"         'www-data ALL=(ALL:ALL) NOPASSWD:SETENV: ALL'
yes "editor"                        'www-data ALL=(root) NOPASSWD: /usr/bin/vim /etc/hosts'
yes "systemctl"                     'www-data ALL=(root) NOPASSWD: /usr/bin/systemctl'
yes "sudo group membership"         '' "www-data sudo"
printf 'www-data ALL=(ALL) NOPASSWD: ALL\n' > "$T/d/90-web"; cap www-data '' && ok "capable: rule in sudoers.d" || bad "MISSED: sudoers.d"; rm -f "$T/d/90-web"
printf '%b\n' "#${MEUID} ALL=(ALL) ALL" > "$T/sudoers"; ( source "$ROOT/deploy/lib/common.sh"; RIVETIT_SUDOERS_FILE="$T/sudoers" RIVETIT_SUDOERS_DIR="$T/d" RIVETIT_USER_GROUPS="" rivetit_user_sudo_capable "$ME" ) >/dev/null 2>&1 && ok "capable: #uid rule" || bad "MISSED: #uid rule"
no "the Cron Manager rule"          'Defaults!/usr/local/sbin/rivetit-cron-schedule env_reset, !setenv\nwww-data ALL=(root) NOPASSWD: /usr/local/sbin/rivetit-cron-schedule'
no "old cron rule with an argument wildcard" 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/rivetit-cron-schedule --set example.com *'
no "narrow web-update.sh rule"      'www-data ALL=(root) NOPASSWD: /var/www/example.com/deploy/web-update.sh'
no "another user has ALL"           'deploy ALL=(ALL) NOPASSWD: ALL'
no "alias that does not name the user" 'User_Alias WEB = deploy\nWEB ALL=(ALL) NOPASSWD: ALL'
no "commented rule"                 '# www-data ALL=(ALL) NOPASSWD: ALL'
no "negation only"                  'www-data ALL=(root) NOPASSWD: /usr/bin/foo, !/bin/su'
no "similar user name"              'www-data2 ALL=(ALL) ALL'
no "group the user is not in"       '%ops ALL=(ALL) ALL' "www-data"
no "Defaults lines and aliases only" 'Defaults env_reset\nCmnd_Alias SH = /bin/bash\nUser_Alias WEB = www-data'
no "empty file"                     ''
# the helper's consumers still refuse such an account
printf 'User_Alias WEB = www-data\nWEB ALL=(ALL) NOPASSWD: ALL\n' > "$T/sudoers"
RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_USER_GROUPS="" RIVETIT_SUDOERS_FILE="$T/sudoers" RIVETIT_SUDOERS_DIR="$T/d" bash "$ROOT/deploy/install-trusted-tooling.sh" --dest="$T/dest2" --web-user=www-data >"$T/o2" 2>&1
id -u www-data >/dev/null 2>&1 && { [[ ! -f "$T/dest2/web-user" ]] && grep -q "refusing to record" "$T/o2" && ok "install-trusted-tooling refuses an aliased sudo-capable web user" || bad "installer accepted it: $(cat "$T/o2")"; }
exit $fail
