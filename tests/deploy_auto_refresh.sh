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
installed() { cat "$RIVETIT_TRUSTED_DIR/refresh.state" 2>/dev/null; }
state() { sed -n 's/^state=//p' "$RIVETIT_TRUSTED_DIR/refresh.status" 2>/dev/null; }
marker() { grep -c "MARK-$1" "$RIVETIT_TRUSTED_DIR/deploy/lib/common.sh" 2>/dev/null; }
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

# --- the tools never go back, and --enable is all or nothing (each case on a fresh stand-in)
fresh() {
    export RIVETIT_TRUSTED_DIR="$T/$1/dest" RIVETIT_REFRESH_TEST_REPO="$T/$1/github"
    mkdir -p "$T/$1/dest"; git init -q -b production "$T/$1/github"; mkdir -p "$T/$1/github/deploy"; cp -r "$ROOT/deploy/." "$T/$1/github/deploy/"; cp "$ROOT/composer.lock" "$T/$1/github/"
    D="$T/$1"; gg() { git -C "$D/github" "$@"; }; pub() { gg add -A && gg commit -qm "$1" && gg rev-parse HEAD; }
    mv "$D/github/deploy/auto-refresh-tooling.sh" "$D/refresher"; bare="$(pub without-the-refresher)"
    mv "$D/refresher" "$D/github/deploy/auto-refresh-tooling.sh"; old="$(pub old)"
    echo '# MARK-new' >>"$D/github/deploy/lib/common.sh"; new="$(pub new)"
    git clone -q "$D/github" "$D/app"
}
at() { git -C "$D/app" checkout -q -B work "$1"; }
snap() { (cd "$D/dest" && find . -type f ! -path './refresh-repo/*' ! -name 'refresh.lock' ! -name 'tools.lock' ! -path './deploy.previous/*' | sort | xargs -r sha256sum) | sha256sum; }
enable() { refresh --enable --app-dir="$D/app" --channel=production "$@"; }

fresh a
at "$old"; enable </dev/null; [[ $rc -ne 0 && "$out" == *"not on the newest"* && ! -e "$D/dest/deploy" && ! -e "$D/dest/refresh.conf" ]] && ok "no record, app behind, no terminal: refused, nothing created" || bad "behind: $out"
at "$bare"; enable --accept-app-version; [[ $rc -ne 0 && "$out" == *"before the automatic refresh"* && ! -e "$D/dest/deploy" ]] && ok "a version without the refresher is never installed, even when accepted" || bad "bare: $out"
at "$new"; enable </dev/null; [[ $rc -eq 0 && "$(installed)" == "$new" ]] && ok "no record, app on the newest version: enabled without a question" || bad "enable new: $out"
before="$(snap)"
at "$old"; enable --accept-app-version; [[ $rc -ne 0 && "$out" == *"older version"* && "$(installed)" == "$new" && "$(snap)" == "$before" ]] && ok "with a record, --enable cannot go back to an older version" || bad "back with record: $out"
at "$bare"; refresh; [[ "$(installed)" == "$new" && "$(marker new)" == 1 ]] && ok "nor can the timer" || bad "timer back: $out"

fresh b
at "$old"; enable --accept-app-version; [[ $rc -eq 0 && "$(installed)" == "$old" ]] && ok "install.sh's flag accepts the version it has just downloaded" || bad "accept: $out"

# every step of --enable can fail without leaving a trace
fresh c
at "$old"; enable --accept-app-version; before="$(snap)"; at "$new"
fails_clean() { [[ $rc -ne 0 && "$(snap)" == "$before" ]] && ok "failed --enable ($1): everything as before" || bad "$1 (rc=$rc): $out"; }
RIVETIT_REFRESH_TEST_REPO="$D/nowhere" enable; fails_clean "GitHub unreachable"
git -C "$D/app" checkout -q -B mine "$new"; git -C "$D/app" commit -q --allow-empty -m mine; enable; fails_clean "app not on the channel"; at "$new"
RIVETIT_REFRESH_TEST_POST=false enable; fails_clean "the step after the swap"
echo 'if [[' >"$D/github/deploy/broken.sh"; bad1="$(pub broken)"; git -C "$D/app" fetch -q origin; at "$bad1"; enable; fails_clean "a script that does not parse"
gg rm -q deploy/broken.sh; printf '#!/usr/bin/env bash\nfor a in "$@"; do case "$a" in --dest=*) d="${a#*=}";; esac; done\n: > "$d/deploy/backup.sh"\nexit 1\n' >"$D/github/deploy/install-trusted-tooling.sh"; bad2="$(pub badinstaller)"
git -C "$D/app" fetch -q origin; at "$bad2"; enable; fails_clean "the installer failing half way"

fresh e
at "$old"; enable --accept-app-version; before="$(snap)"; at "$new"
# a backup that starts right after the swap (the stand-in for logger runs just then) and holds the lock past the wait
mkdir -p "$D/late"; printf '#!/bin/sh\nflock -s "%s" sleep 8 >/dev/null 2>&1 </dev/null &\nsleep 0.5\n' "$D/dest/tools.lock" >"$D/late/logger"; chmod +x "$D/late/logger"
PATH="$D/late:$PATH" enable
# the backup holds the lock, so the tools are not swapped back under it: the new ones stay
[[ $rc -ne 0 && "$(installed)" == "$new" && "$out" == *"newly installed tools stay"* ]] && ok "a backup starting between the two steps: fails, and does not replace the tools without the lock" || bad "late rc=$rc: $out"
[[ "$out" != *"refresh is on"* ]] && ok "and it does not say it is on" || bad "says on: $out"

fresh f
at "$new"; enable; hand() { out="$(bash "$D/hand/deploy/install-trusted-tooling.sh" --src="$D/hand/deploy" --dest="$D/dest" --app-dir="$D/app" 2>&1)"; }
mkdir "$D/hand"; cp -r "$D/github/deploy" "$D/hand/"; hand; [[ "$(installed)" == "$new" ]] && ok "a run by hand with the same tools keeps the record" || bad "same: $out"
echo '# MARK-hand' >>"$D/hand/deploy/lib/common.sh"; hand
[[ ! -e "$D/dest/refresh.state" && "$out" == *"--enable again"* ]] && ok "a run by hand that changes the tools clears the record" || bad "hand: $out"
refresh; [[ $rc -ne 0 && "$(state)" == failed ]] && ok "and the timer says so instead of guessing" || bad "after hand rc=$rc: $out"
grep -q 'HAD_TOOLING}" -eq 1 \]\] || accept=(--accept-app-version)' "$ROOT/deploy/install.sh" && ok "install.sh accepts an older version on a first installation only" || bad "install.sh accept"

fresh d
at "$new"; enable; [[ $rc -eq 0 ]] || bad "setup d: $out"
rm "$D/dest/units/rivetit-tooling-refresh.timer"; refresh; [[ "$(state)" == failed ]] && ok "no timer: the status does not say ok" || bad "no timer: $(state)"
mkfifo "$D/pipe"; git -C "$D/app" config include.path "$D/pipe"
started=$SECONDS; timeout 90 bash "$ROOT/deploy/auto-refresh-tooling.sh" >"$D/hang.log" 2>&1; rc=$?
[[ $rc -ne 0 && $rc -ne 124 && $((SECONDS - started)) -lt 60 && "$(cat "$D/hang.log")" == *"could not read which version"* ]] && ok "a git configuration that hangs is cut off" || bad "hang rc=$rc after $((SECONDS - started)) s: $(cat "$D/hang.log")"

# what runs through sudo does not inherit the lock
mkdir -p "$D/bin"; printf '#!/bin/sh\nls -l /proc/self/fd | grep -c tools.lock\nexit 5\n' >"$D/bin/sudo"; chmod +x "$D/bin/sudo"
out="$(PATH="$D/bin:$PATH" bash -c 'set -uo pipefail; source "$1/deploy/lib/common.sh"; set +e; rivetit_tools_lock; sudo -u x true; echo "rc=$?"' _ "$ROOT" 2>&1)"
[[ "$out" == $'0\nrc=5' ]] && ok "sudo gets no lock handle, and its exit code comes through" || bad "sudo: $out"
grep -q 'refresh.state' "$ROOT/deploy/update.sh" && ok "update.sh --refresh-tooling writes the same record" || bad "update.sh record"
export RIVETIT_TRUSTED_DIR="$T/dest" RIVETIT_REFRESH_TEST_REPO="$T/github"

# a copy with a file missing is completed, whatever the file's type, also with the version unchanged
export RIVETIT_TRUSTED_DIR="$T/g/dest" RIVETIT_REFRESH_TEST_REPO="$T/g/github"
fresh g
cp -r "$ROOT/src" "$D/github/"; full="$(pub with-sources)"; git -C "$D/app" fetch -q origin; at "$full"; enable </dev/null
listed() { cat "$D/dest/refresh.files"; }
[[ $rc -eq 0 ]] && listed | grep -qx src/Ops/WebRoutes.php && listed | grep -qx deploy/lib/pg_dump_env.php && ok "the list of files the version brings is kept" || bad "list: $out"
for f in src/Ops/WebRoutes.php deploy/lib/pg_dump_env.php deploy/templates/rivetit-locations.conf; do
    rm "$D/dest/$f"; refresh --status; said="$out"; refresh
    [[ "$said" == *"state=incomplete"* && $rc -eq 0 && -f "$D/dest/$f" && "$(installed)" == "$full" && "$(state)" == ok ]] && ok "missing $f: --status says incomplete, the next run completes it" || bad "missing $f rc=$rc: $said / $out"
done
# what an older refresher leaves: no list, and src/Ops empty
rm "$D/dest/refresh.files" "$D"/dest/src/Ops/*; refresh; [[ $rc -eq 0 && -f "$D/dest/src/Ops/WebRoutes.php" && -f "$D/dest/refresh.files" ]] && ok "an empty src/Ops left by an older refresher is filled" || bad "empty src: $out"
at "$old"; rm "$D/dest/src/Ops/WebRoutes.php"; refresh
[[ $rc -eq 0 && "$(installed)" == "$full" && -f "$D/dest/src/Ops/WebRoutes.php" ]] && ok "app rolled back: the newer tools are completed, not stepped back" || bad "rolled back and incomplete: $out"
export RIVETIT_TRUSTED_DIR="$T/dest" RIVETIT_REFRESH_TEST_REPO="$T/github"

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
st incomplete "$((now - 90000))" "$now" "files are missing"; [[ "$(notice)" == *"is failing: files are missing"* ]] && ok "page: incomplete for a day warns" || bad "page incomplete: $(notice)"
st off "$now" "$now" x; [[ "$(notice)" == *"--enable"* ]] && ok "page: off, offers the one command" || bad "page off: $(notice)"
exit $fail
