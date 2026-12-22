#!/usr/bin/env bash
# deploy/auto-refresh-tooling.sh: the root-owned tools follow the app only to newer commits of the official channel. Runs without root, against a
# local stand-in for GitHub (the script's test hook), in a temporary folder.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
[[ "${EUID}" -ne 0 ]] || { echo "SKIP: run as an ordinary user"; exit 77; }
T="$(mktemp -d /tmp/rt-auto.XXXXXX)" || exit 2
trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.test GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.test
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUSTED_DIR="$T/dest" RIVETIT_REFRESH_TEST_REPO="$T/github"

git init -q -b production "$T/github" || exit 2
mkdir -p "$T/github/deploy"; cp -r "$ROOT/deploy/." "$T/github/deploy/"; cp "$ROOT/composer.lock" "$T/github/"
g() { git -C "$T/github" "$@"; }
publish() { g add -A && g commit -qm "$1"; }
publish one; one="$(g rev-parse HEAD)"
git clone -q "$T/github" "$T/app" || exit 2
app() { git -C "$T/app" "$@"; }
update_app() { app fetch -q origin && app checkout -q -B work "origin/$1"; }

refresh() { out="$(bash "$ROOT/deploy/auto-refresh-tooling.sh" "$@" 2>&1)"; rc=$?; }
installed() { cat "$T/dest/refresh.state" 2>/dev/null; }
state() { sed -n 's/^state=//p' "$T/dest/refresh.status" 2>/dev/null; }
marker() { grep -c "MARK-$1" "$T/dest/deploy/lib/common.sh" 2>/dev/null; }
refused() {   # $1 what, $2 text the refusal must contain
    local before="$had"; refresh
    [[ $rc -ne 0 && "$(state)" == failed && "$(installed)" == "$before" && "$out" == *"$2"* ]] && ok "$1: refused, tools unchanged" || bad "$1 (rc=$rc state=$(state)): $out"
}

mkdir -p "$T/dest"
refresh --enable --app-dir="$T/app" --channel=production
[[ $rc -eq 0 && "$(installed)" == "$one" && "$(state)" == ok && -f "$T/dest/deploy/backup.sh" ]] && ok "enable installs the version the app is on" || bad "enable: $out"
[[ -f "$T/dest/units/rivetit-tooling-refresh.timer" ]] && ok "a timer is written" || bad "no timer unit"

echo '# MARK-two' >>"$T/github/deploy/lib/common.sh"; publish two; two="$(g rev-parse HEAD)"
refresh; [[ $rc -eq 0 && "$(installed)" == "$one" ]] && ok "a new version on GitHub changes nothing until the app is on it" || bad "moved without the app: $out"
update_app production
refresh; [[ $rc -eq 0 && "$(installed)" == "$two" && "$(marker two)" == 1 && -d "$T/dest/deploy.previous" ]] && ok "after an app update the tools follow, the old copy is kept" || bad "follow: $out"
had="$two"

app checkout -q -B local && echo '# MARK-own' >>"$T/app/deploy/lib/common.sh" && app commit -qam own
refused "a commit that is not on GitHub" "not on the official"
[[ "$(marker own)" == 0 ]] || bad "foreign code was installed"
update_app production; app checkout -q -B work "$one"
refresh; [[ $rc -eq 0 && "$(installed)" == "$two" && "$(state)" == ahead ]] && ok "an app that was rolled back: newer tools stay, no failure" || bad "rollback: $(state) $out"

g checkout -q -b beta && echo '# MARK-beta' >>"$T/github/deploy/lib/common.sh" && publish betaonly && g checkout -q production
update_app beta
refused "a beta commit on the production channel" "not on the official production"

g checkout -q -b side && echo '# MARK-side' >>"$T/github/deploy/lib/common.sh" && publish side && side="$(g rev-parse HEAD)" && g checkout -q production
echo '# MARK-fix' >>"$T/github/deploy/lib/common.sh" && publish undo && g merge -q -X ours --no-ff -m merge side >/dev/null 2>&1
app fetch -q origin && app checkout -q -B work "$side"
refused "a commit of a merged side branch" "not on the official"

ln -s /etc/passwd "$T/github/deploy/evil" && publish link && update_app production
refused "a link in deploy/" "link or an unsafe path"
g rm -q deploy/evil && echo 'if [[' >"$T/github/deploy/broken.sh" && publish broken && update_app production
refused "a script that does not parse" "does not parse"
g rm -q deploy/broken.sh && echo '# MARK-good' >>"$T/github/deploy/lib/common.sh" && publish good && update_app production
good="$(g rev-parse HEAD)"

RIVETIT_REFRESH_TEST_REPO="$T/nowhere" refresh
[[ $rc -ne 0 && "$(installed)" == "$had" && "$out" == *"could not be reached"* ]] && ok "no network: reported, tools unchanged" || bad "no network: $out"

printf '#!/bin/sh\ntouch %s\n' "$T/ran" >"$T/hook.sh"; chmod +x "$T/hook.sh"; app config core.fsmonitor "$T/hook.sh"; app config core.hooksPath "$T"
(
    exec 8<"$T/dest/tools.lock"; flock -s 8
    refresh; [[ $rc -eq 0 && "$(installed)" == "$had" && "$out" == *"next time"* ]] && ok "while a backup or restore holds the tools, nothing is swapped" || bad "lock: $out"
    exit $fail
) || fail=1
refresh; [[ $rc -eq 0 && "$(installed)" == "$good" && "$(marker good)" == 1 ]] && ok "and it follows afterwards" || bad "after lock: $out"
[[ ! -e "$T/ran" ]] && ok "a command planted in the app's git configuration did not run" || bad "planted command ran"
had="$good"
[[ "$(stat -c %a "$T/dest/tools.lock")" == 600 && "$(stat -c %a "$T/dest/refresh.lock")" == 600 ]] && ok "the lock files are root-only" || bad "lock modes"
chmod 000 "$T/dest/tools.lock"
out="$(bash -c 'set -euo pipefail; source "$1/deploy/lib/common.sh"; rivetit_tools_lock; echo went-on' _ "$ROOT" 2>&1)"; [[ "$out" == went-on ]] && ok "a caller that cannot open the lock goes on quietly" || bad "unreadable lock: $out"
chmod 600 "$T/dest/tools.lock"

# the steps after the swap are retried until they work
echo '# MARK-post' >>"$T/github/deploy/lib/common.sh" && publish post && update_app production; post="$(g rev-parse HEAD)"
RIVETIT_REFRESH_TEST_POST=false refresh; [[ $rc -ne 0 && "$(installed)" == "$post" && "$(state)" == failed ]] && ok "a failed PostgreSQL step is reported" || bad "post: $(state) $out"
RIVETIT_REFRESH_TEST_POST=false refresh; [[ $rc -ne 0 && "$(state)" == failed ]] && ok "and stays reported on the next run" || bad "post again: $(state) $out"
refresh; [[ $rc -eq 0 && "$(state)" == ok ]] && ok "and is retried until it works" || bad "post retry: $(state) $out"
had="$post"

# a failed --enable changes nothing
before="$(cat "$T/dest/refresh.conf" "$T/dest/refresh.state" "$T/dest/refresh.status")"
RIVETIT_REFRESH_TEST_REPO="$T/nowhere" refresh --enable --app-dir="$T/app" --channel=beta
[[ $rc -ne 0 && "$(cat "$T/dest/refresh.conf" "$T/dest/refresh.state" "$T/dest/refresh.status")" == "$before" ]] && ok "a failed --enable leaves the working setup as it was" || bad "failed enable: $out"

# an installer that fails half way: the previous tools come back
cp "$T/github/deploy/install-trusted-tooling.sh" "$T/installer.keep"
printf '#!/usr/bin/env bash\nfor a in "$@"; do case "$a" in --dest=*) d="${a#*=}";; esac; done\n: > "$d/deploy/backup.sh"\nexit 1\n' >"$T/github/deploy/install-trusted-tooling.sh"; publish badinstaller; update_app production
refresh; [[ $rc -ne 0 && "$(installed)" == "$had" && -s "$T/dest/deploy/backup.sh" && "$out" == *"previous tools are back"* ]] && ok "a failing installer: the previous tools are put back" || bad "installer: $out"
cp "$T/installer.keep" "$T/github/deploy/install-trusted-tooling.sh"; publish goodinstaller; update_app production
refresh; [[ $rc -eq 0 ]] || bad "recover: $out"; had="$(installed)"

g reset -q --hard "$one" && echo '# MARK-rewritten' >>"$T/github/deploy/lib/common.sh" && publish rewritten && update_app production
refused "rewritten history" "rewritten"
: >"$T/dest/refresh.state"; had=""
refused "a missing record of what is installed" "record of the installed version is missing"

# a beta head that later is no longer on beta's first line (GitHub's beta merged into a local one and pushed)
g checkout -q beta && g reset -q --hard production && echo '# MARK-head' >>"$T/github/deploy/lib/common.sh" && publish oldhead && oldhead="$(g rev-parse HEAD)"
app fetch -q -f origin && app checkout -q -B work "$oldhead"
refresh --enable --app-dir="$T/app" --channel=beta; [[ $rc -eq 0 && "$(installed)" == "$oldhead" && "$out" == *"behind the newest on beta"* ]] && ok "--enable shows what the app is on and how far behind" || bad "enable beta: $out"
g checkout -q -b mine "$oldhead~1" && echo x >"$T/github/mine.txt" && publish mine && g merge -q --no-ff -m "merge beta" "$oldhead" && g branch -q -f beta mine && g checkout -q beta
newhead="$(g rev-parse HEAD)"
! g rev-list --first-parent beta | grep -qx "$oldhead" || bad "test setup: the old head is still on the first-parent line"
app fetch -q -f origin && app checkout -q -B work "$newhead"
refresh; [[ $rc -eq 0 && "$(installed)" == "$newhead" ]] && ok "an installed head that left the first-parent line does not stop the refresh" || bad "old head: $out"
app checkout -q -B work "$oldhead"
had="$newhead"; refresh; [[ $rc -ne 0 && "$out" == *"not on the official beta"* ]] && ok "the app's own commit must still be on the first-parent line" || bad "hint off line: $out"
g checkout -q production

refresh --disable; [[ $rc -eq 0 && "$(state)" == off ]] && ok "switched off" || bad "disable: $out"
refresh; [[ $rc -eq 0 && "$out" == *"is off"* ]] && ok "off means off" || bad "off: $out"

# what the pages say
notice() { php -r 'function h($s){return $s;} require $argv[1]."/includes/update_checks.php"; echo strip_tags(trustedToolingNotice($argv[2], $argv[3]));' -- "$ROOT" "$T/app" "$T/dest/deploy"; }
echo '# MARK-app' >>"$T/app/deploy/lib/common.sh"
st() { printf 'state=%s\nsince=%s\nchecked=%s\ndetail=%s\n' "$1" "$2" "$3" "$4" >"$T/dest/refresh.status"; }
now="$(date +%s)"
st ok "$now" "$now" x; [[ "$(notice)" == *"refresh by themselves"* ]] && ok "page: refreshes by itself" || bad "page ok: $(notice)"
st ahead "$now" "$now" x; [[ -z "$(notice)" ]] && ok "page: newer tools are not a warning" || bad "page ahead: $(notice)"
st failed "$((now - 3600))" "$now" "GitHub could not be reached"; [[ "$(notice)" == *"refresh by themselves"* ]] && ok "page: a short failure does not warn" || bad "page short: $(notice)"
st failed "$((now - 90000))" "$now" "GitHub could not be reached"; [[ "$(notice)" == *"is failing: GitHub could not be reached"* ]] && ok "page: a day of failure warns, with the reason" || bad "page long: $(notice)"
st ok "$((now - 200000))" "$((now - 100000))" x; [[ "$(notice)" == *"has not run for more than a day"* ]] && ok "page: a stopped timer warns" || bad "page stale: $(notice)"
st off "$now" "$now" x; [[ "$(notice)" == *"--enable"* ]] && ok "page: off, offers the one command" || bad "page off: $(notice)"
exit $fail
