#!/usr/bin/env bash
# The restore's temporary test database server is stopped when the preflight is done, on the root path too, and one that survives is named.
# Real functions of deploy/lib/common.sh; the root path through the test hook, with stand-ins for the database programs, setpriv, chown and
# install. No root, no database.
# Run: bash tests/deploy_restore_temp_server.sh
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"
command -v python3 >/dev/null || { echo "SKIP: needs python3"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
T="$(mktemp -d /tmp/rts.XXXXXX)" || exit 1   # short: a unix socket path has a length limit
# whatever a failed run left behind is a process with a path under T in its arguments
trap 'for f in $(grep -lzF -- "${T:?}/" /proc/[0-9]*/cmdline 2>/dev/null); do p="${f#/proc/}"; kill "${p%/cmdline}" 2>/dev/null; done; rm -rf -- "${T:?}"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
mkdir "$T/bin" "$T/tmp"
cat > "$T/bin/mariadbd" <<'PY'
#!/usr/bin/env python3
import socket, sys, time
s = socket.socket(socket.AF_UNIX)
s.bind(next(a.split("=", 1)[1] for a in sys.argv if a.startswith("--socket=")))
time.sleep(120)
PY
printf '#!/bin/sh\nexit 0\n' > "$T/bin/mariadb-install-db"
printf '#!/bin/sh\nexit 0\n' > "$T/bin/mysql"
printf '#!/bin/sh\nexit 0\n' > "$T/bin/chown"
printf '#!/bin/sh\nwhile [ "$1" != -- ]; do shift; done; shift; exec "$@"\n' > "$T/bin/setpriv"
# install -d -o UID -g GID -m 700 DIR...
printf '#!/bin/sh\nshift 7; exec mkdir -p "$@"\n' > "$T/bin/install"
chmod 755 "$T"/bin/*
echo 'SELECT 1;' > "$T/dump.sql"

# run CODE: a shell with the real common.sh that takes itself for root, after a started preflight server
run() {
    ( export PATH="$T/bin:$PATH" TMPDIR="$T/tmp" RIVETIT_RESTORE_TMPDIR="$T/tmp" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TEST_AS_ROOT=1 T
      source "$ROOT/deploy/lib/common.sh"; set +e
      _preflight_pick_svc_user() { _PREFLIGHT_SVC_USER="$(id -un)"; }
      _preflight_start_temp_instance "$T/dump.sql" || { echo "STARTFAIL ${_PREFLIGHT_TEMP_ERR}"; exit 1; }
      d="${_PREFLIGHT_TEMP_DIR}"; echo "$d" > "$T/dir"
      eval "$1" ) 2>&1
}
servers() { local f; for f in $(printf -- '--datadir=%s/data\n' "$(cat "$T/dir")" | grep -lzxF -f - /proc/[0-9]*/cmdline 2>/dev/null); do f="${f#/proc/}"; echo "${f%/cmdline}"; done; }

o="$(run 'echo "RECORDED=$(tr "\0" " " < /proc/${_PREFLIGHT_TEMP_PID}/cmdline)"; _preflight_drop_scratch; echo DROPPED')"
[[ "$o" == *"RECORDED="*"/bin/mariadbd --no-defaults"* ]] && ok "the recorded process is the server itself" || bad "recorded: $o"
[[ "$o" == *DROPPED* && -s "$T/dir" && -z "$(servers)" ]] && ok "the server is stopped by the preflight cleanup" || bad "server still running: $(servers) $o"
[[ "$o" != *"still running"* && ! -e "$(cat "$T/dir")" ]] && ok "no warning, and its folder is removed" || bad "after cleanup: $o"

# the server holds no handle on the tools' locks, and the restore keeps its own
: > "$T/tools.lock"
o="$(run 'exec {lk}<"$T/tools.lock"; _preflight_drop_scratch; _preflight_start_temp_instance "$T/dump.sql"; echo "$_PREFLIGHT_TEMP_DIR" > "$T/dir"
    n=0; for f in /proc/${_PREFLIGHT_TEMP_PID}/fd/*; do [[ "$(readlink "$f")" != "$T/tools.lock" ]] || n=$((n+1)); done; echo "SERVER_HOLDS=$n"
    [[ -e /proc/$BASHPID/fd/$lk ]] && echo CALLER_KEEPS; _preflight_drop_scratch')"
[[ "$o" == *SERVER_HOLDS=0* && "$o" == *CALLER_KEEPS* ]] && ok "the server gets no handle on the tools' lock, the restore keeps it" || bad "locks: $o"

# a server the cleanup did not stop (here: another process was recorded) is named, with the command
o="$(run 'real=$_PREFLIGHT_TEMP_PID; sleep 60 & _PREFLIGHT_TEMP_PID=$!; echo "REAL=$real"; _preflight_drop_scratch; echo DROPPED')"
real="$(sed -n 's/^REAL=//p' <<<"$o")"
[[ -n "$real" && "$o" == *"still running (process ${real}). It has no network port; stop it with: sudo kill ${real}"* && "$o" == *DROPPED* ]] \
    && ok "a surviving server is named with the command that stops it" || bad "warning: $o"
[[ ! -e "$(cat "$T/dir")" ]] && ok "the folder is removed all the same" || bad "folder left"

# the command in CHANGELOG.md finds such a server and nothing else of this test
pat="$(grep -o "pkill -f '[^']*'" "$ROOT/CHANGELOG.md" | head -1 | cut -d"'" -f2)"
[[ -n "$pat" ]] && pgrep -f "$pat" | grep -qx "${real:-0}" && ok "the CHANGELOG command matches a leftover server" || bad "pattern '$pat' does not match process ${real}"
[[ -z "$real" ]] || kill "$real" 2>/dev/null
for i in $(seq 50); do [[ -z "$(servers)" ]] && break; sleep 0.1; done

# folders a killed restore left are removed by the next one: only these names, real directories, a day old
S="$T/sweep"; mkdir -p "$S/rivetit-restore-test.old001/data" "$S/rivetit-restore-ctl.old002" "$S/rivetit-restore-test.new003" "$S/rivetit-restore-test.toolong04" "$S/other.old005" "$S/kept"
ln -s "$S/kept" "$S/rivetit-restore-ctl.link06"
touch -h -d '2 days ago' "$S"/rivetit-restore-test.old001 "$S"/rivetit-restore-ctl.* "$S/rivetit-restore-test.toolong04" "$S/other.old005" "$S/kept"
( export PATH="$T/bin:$PATH"; source "$ROOT/deploy/lib/common.sh"; set +e; _preflight_sweep_leftovers "$S" )
left="$(cd "$S" && echo *)"
[[ "$left" == "kept other.old005 rivetit-restore-ctl.link06 rivetit-restore-test.new003 rivetit-restore-test.toolong04" ]] && ok "old leftover folders are removed, nothing else" || bad "left: $left"
exit $fail
