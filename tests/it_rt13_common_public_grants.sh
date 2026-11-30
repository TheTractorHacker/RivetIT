#!/usr/bin/env bash
# IT-RT13: deploy/lib/common.sh _restore_account_reason reads SHOW GRANTS FOR PUBLIC like the setup wizard: a failure counts as "no PUBLIC role" only on MySQL /
# MariaDB < 10.11 or a syntax error (1064); on MariaDB >= 10.11 every other failure refuses. A stub "mysql" on PATH answers; no server is touched.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"   # RR4-9: never reach the live Redis from a child (the isolation scan requires it)
command -v php >/dev/null || { echo "SKIP: needs php"; exit 77; }
W="$(mktemp -d /tmp/rt13p.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cat > "$W/mysql" <<'STUB'
#!/usr/bin/env bash
# behaviour from $RT13_VER and $RT13_PUBERR (a full "ERROR ..." line; empty = PUBLIC works and returns no rows)
q=""; while [[ $# -gt 0 ]]; do [[ "$1" == "-e" ]] && { q="$2"; break; }; shift; done
case "$q" in
  'SHOW GRANTS FOR PUBLIC') [[ -n "${RT13_PUBERR:-}" ]] && { echo "${RT13_PUBERR}" >&2; exit 1; }; exit 0;;
  'SHOW GRANTS') printf '%s\n' 'GRANT USAGE ON *.* TO `app`@`localhost`' 'GRANT ALL PRIVILEGES ON `rt13db`.* TO `app`@`localhost`'; exit 0;;
  'SELECT VERSION()') echo "${RT13_VER}"; exit 0;;
  *CURRENT_ROLE*) echo ""; exit 0;;
  *APPLICABLE_ROLES*) echo 0; exit 0;;
esac
exit 0
STUB
chmod +x "$W/mysql"
printf 'information_schema\nperformance_schema\nrt13db\n' > "$W/schemas"
run(){ # VERSION PUBERR -> prints OK or the reason
  ( export PATH="$W:$PATH" RT13_VER="$1" RT13_PUBERR="$2"; . "$ROOT/deploy/lib/common.sh"; set +e; MYSQL_SANDBOX_ARGS=()
    out="$(_restore_account_reason "$W/none.cnf" rt13db "$W/schemas" 2>&1)" && echo OK || echo "REFUSED $out" )
}
for case_ in "11.8.6-MariaDB|ERROR 1064 (42000): You have an error in your SQL syntax|OK" "11.8.6-MariaDB|ERROR 1141 (42000): There is no such grant|REFUSED" "11.8.6-MariaDB|ERROR 1227 (42000): Access denied|REFUSED" \
  "11.8.6-MariaDB|ERROR 2006 (HY000): MySQL server has gone away|REFUSED" "5.5.5-10.11.2-MariaDB|ERROR 1147 (42000): no grant|REFUSED" "5.5.5-10.6.18-MariaDB|ERROR 1227 (42000): denied|OK" \
  "5.5.5-10.6.18-MariaDB|ERROR 1064 (42000): syntax|OK" "8.0.36|ERROR 1064 (42000): syntax|OK" "8.4.0-Ubuntu|ERROR 1141 (42000): no such grant|OK" "8.0.36|ERROR 1227 (42000): denied|OK" \
  "|ERROR 1227 (42000): denied|REFUSED" "11.8.6-MariaDB||OK"; do
  IFS='|' read -r ver err want <<< "$case_"
  got="$(run "$ver" "$err")"
  if [[ "$want" == OK ]]; then [[ "$got" == OK ]] && ok "[$ver] '${err:0:30}' -> continues" || bad "[$ver] '${err:0:30}' -> $got"
  else [[ "$got" == REFUSED*"PUBLIC"* ]] && ok "[$ver] '${err:0:30}' -> refused" || bad "[$ver] '${err:0:30}' -> $got"; fi
done
exit "$fail"
