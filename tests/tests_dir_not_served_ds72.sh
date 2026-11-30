#!/usr/bin/env bash
# IT-DS-72: tests/ is denied on Apache and its web-reachable scripts refuse a non-CLI SAPI. Static (no web server here).
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; fail=0
grep -q "Require all denied" "$ROOT/tests/.htaccess" && echo "ok   tests/.htaccess denies" || { echo "FAIL .htaccess"; fail=1; }
for f in tests/mock/chat_platforms.php tests/restore_manifest_key.php; do
  grep -q "PHP_SAPI, \['cli', 'cli-server'\]" "$ROOT/$f" && echo "ok   $f has the SAPI guard" || { echo "FAIL $f"; fail=1; }
done
exit $fail
