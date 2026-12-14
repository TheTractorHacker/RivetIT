#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# IT-DS-131: the settings-encryption key never appears on a command line. A stub `php` records its argv; the real php does the work.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
REALPHP="$(command -v php)"
cat > "$T/php" <<S
#!/bin/bash
printf '%s\n' "\$*" >> "$T/argv.log"
exec "$REALPHP" "\$@"
S
chmod +x "$T/php"
KEY="$(head -c 32 /dev/urandom | xxd -p -c 64)"
PATH="$T:$PATH" bash -c "
  source '$ROOT/deploy/backup.sh'
  SETTINGS_ENC_KEY='$KEY'
  write_settings_key_file '$T/x.tar.gz.settings-key' >/dev/null 2>&1
" 
PATH="$T:$PATH" bash -c "source '$ROOT/deploy/lib/common.sh'; fp=\$(php -r 'echo 1;'); echo \$fp >/dev/null" >/dev/null 2>&1
fail=0
if grep -q "$KEY" "$T/argv.log" 2>/dev/null; then echo "FAIL key found on a php command line"; fail=1; else echo "ok   key not on any php argv"; fi
grep -q "$KEY" "$T/x.tar.gz.settings-key" 2>/dev/null && echo "ok   key file still contains the key" || { echo "FAIL key file wrong"; fail=1; }
grep -q 'fingerprint: [0-9a-f]\{16\}' "$T/x.tar.gz.settings-key" 2>/dev/null && echo "ok   fingerprint written" || { echo "FAIL fingerprint"; fail=1; }
exit $fail
