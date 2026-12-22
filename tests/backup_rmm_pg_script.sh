#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# The RMM PostgreSQL scripts run through bash (no file mode needed), and a failed in-app dump says why. No database.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
grep -qF "proc_open(array_merge(['/bin/bash'], \$cmd['argv'])" "$ROOT/admin/post/backup.php" && ok "the in-app backup runs the dump script with bash" || bad "in-app backup"
grep -qF 'bash "${pgscript}" > "${out}"' "$ROOT/deploy/lib/backup_extras.sh" && grep -qF 'bash "${pgscript}" < "${dump_file}"' "$ROOT/deploy/lib/common.sh" && ok "backup.sh and restore.sh run them with bash" || bad "deploy callers"
out="$(php -r '$s = file_get_contents($argv[1]); preg_match("/^function backup_rmm_postgres_reason\(.*?^}$/ms", $s, $m) || exit(1); eval($m[0]);
  echo backup_rmm_postgres_reason(2, "rmm-postgres-backup: pg_dump not found on PATH\n"), "\n";
  echo backup_rmm_postgres_reason(1, "pg_dump: error: aborting because of server version mismatch\npg_dump: detail: server version: 17.0; pg_dump version: 16.4\n"), "\n";
  echo backup_rmm_postgres_reason(1, "password authentication failed\n"), "\n";' "$ROOT/admin/post/backup.php")"
[[ "$out" == *"pg_dump is not installed"* && "$out" == *"older than the PostgreSQL server"*"16.4"* && "$out" == *"(exit 1): password authentication failed"* ]] && ok "a missing and an old pg_dump are named, other failures keep the tool's message" || bad "reasons: $out"
exit $fail
