#!/usr/bin/env bash
# deploy/lib/common.sh rivetit_unlocked: what runs as another account gets no handle on the tools' locks, so nothing it leaves behind
# can hold one. No root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'kill "${left:-0}" 2>/dev/null; rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
# shellcheck source=../deploy/lib/common.sh
source "$ROOT/deploy/lib/common.sh"; set +e
: >"$T/tools.lock"; : >"$T/refresh.lock"
free() { ( exec 7<"$T/$1"; flock -x -n 7 ); }
for way in plain rivetit_unlocked; do
    exec {A}<"$T/tools.lock" {B}<"$T/refresh.lock" {C}<"$T/tools.lock"; flock -s "$A"
    run=(); [[ $way == plain ]] || run=(rivetit_unlocked)
    # a command that leaves a detached child behind
    ${run[@]+"${run[@]}"} bash -c 'setsid sleep 30 >/dev/null 2>&1 </dev/null & echo $! >"$1"' sh "$T/pid"
    left="$(cat "$T/pid")"
    exec {A}<&- {B}<&- {C}<&-
    if [[ $way == plain ]]; then
        free tools.lock && bad "the stand-in does not show the problem" || ok "without it a child left behind keeps the lock"
    else
        free tools.lock && free refresh.lock && ok "through rivetit_unlocked both locks are free again" || bad "a lock is still held"
    fi
    kill "$left" 2>/dev/null; python3 -c 'import time; time.sleep(0.3)'
done
exec {A}<"$T/tools.lock"; flock -s "$A"
rivetit_unlocked true
free tools.lock && bad "the caller lost its own lock" || ok "the caller keeps its own lock"
grep -q '( rivetit_close_locks; exec "${priv\[@\]}" "${server}" ' "$ROOT/deploy/lib/common.sh" && [[ "$(grep -c 'rivetit_unlocked "${priv\[@\]}" "${installer}"' "$ROOT/deploy/lib/common.sh")" == 2 ]] \
    && ok "the restore preflight's temporary server and its installer get no lock handle" || bad "setpriv goes around it"
# every switch to another account goes through it (setup-build-host.sh takes no lock and sources no library; apply-web-routes.sh takes none
# and update.sh starts it through rivetit_unlocked)
miss="$(grep -nE '(^|[;&|(] *)(timeout [^"]*)?runuser -u ' "$ROOT"/deploy/{update,install,backup,restore,restore_admin_zip,restore_drill,auto-refresh-tooling,install-trusted-tooling}.sh "$ROOT/deploy/lib/common.sh" | grep -vE ':[0-9]+:\s*#' | grep -v rivetit_unlocked)"
[[ -z "$miss" ]] && ok "no runuser goes around it" || bad "goes around: $miss"
exit $fail
