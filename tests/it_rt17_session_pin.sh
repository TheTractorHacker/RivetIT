#!/usr/bin/env bash
# IT-RT17 (lane B): the pinned restore session keeps collation_connection after the dump's own "SET NAMES utf8mb4" (needs a private MariaDB >= 11.2: RT17_DB_SOCK).
# BEFORE: RIVETIT_RT17_BEFORE=1 uses the 4ec67ecea common.sh / RestoreDrill.php.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
[[ -n "${RT17_DB_SOCK:-}" ]] || { echo "SKIP: needs RT17_DB_SOCK (a private MariaDB >= 11.2 socket)"; exit 77; }
command -v mariadb >/dev/null || { echo "SKIP: needs mariadb client"; exit 77; }
W="$(mktemp -d /tmp/rt17p.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
BEF="${RIVETIT_RT17_BEFORE:-0}"; src(){ if [[ "$BEF" == 1 ]]; then git -C "$ROOT" show "4ec67ecea:$1"; else cat "$ROOT/$1"; fi; }
src deploy/lib/common.sh > "$W/common.sh"; src src/Recovery/RestoreDrill.php > "$W/RestoreDrill.php"
# (1) the shell side: the real mysql_require_sandbox() arguments
init="$( . "$W/common.sh" 2>/dev/null; mysql_require_sandbox >/dev/null 2>&1; printf '%s\n' "${MYSQL_SANDBOX_ARGS[@]}" | grep -- '--init-command=' | head -1 | sed 's/^--init-command=//' )"
[[ -n "$init" ]] || { echo "SKIP: no sandbox-capable mysql client"; exit 77; }
got="$(mariadb -S "$RT17_DB_SOCK" -uroot --init-command="$init" -N -B -e "SET NAMES utf8mb4; SELECT @@collation_connection" 2>&1)"
[[ "$got" == utf8mb4_general_ci ]] && ok "common.sh pins: after the dump's SET NAMES utf8mb4 the connection collation is still utf8mb4_general_ci" || bad "common.sh: collation after SET NAMES is '$got'"
# (2) the PHP side: the same pins in RestoreDrill::clientFlags
mode="$(grep -o "SET SESSION sql_mode='[^\"]*\"" "$W/RestoreDrill.php" | head -1 | sed 's/"$//')"
got="$(mariadb -S "$RT17_DB_SOCK" -uroot --init-command="$mode" -N -B -e "SET NAMES utf8mb4; SELECT @@collation_connection" 2>&1)"
[[ "$got" == utf8mb4_general_ci ]] && ok "RestoreDrill pins: same" || bad "RestoreDrill: collation after SET NAMES is '$got'"
exit $fail
