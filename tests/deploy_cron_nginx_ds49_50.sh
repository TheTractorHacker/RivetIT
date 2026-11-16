#!/usr/bin/env bash
# IT-DS-49: cron schedule validator rejects non-ASCII digits. IT-DS-50: docker nginx serves barcode.php through FPM, denies other plugin PHP.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
r="$(python3 - "$ROOT/deploy" <<'P'
import sys; sys.path.insert(0, sys.argv[1]); import cron_schedule as c
def t(s):
    try: c.validate_schedule(s); return 'ok'
    except ValueError: return 'rej'
print(t('0 2 * * *'), t('０ 2 * * *'), t('0 ٢ * * *'), t('*/5 * * * *'), t('1-5 2 * * *'))
P
)"
[[ "$r" == "ok rej rej ok ok" ]] && ok "validate_schedule: ASCII ok, full-width/Arabic-Indic digits rejected ($r)" || bad "validate_schedule: $r"
n="$ROOT/docker/nginx.conf"
python3 - "$n" <<'P' && ok "docker nginx: barcode.php fastcgi block inside /plugins/, other .php denied" || bad "docker nginx blocks"
import sys,re
s=open(sys.argv[1]).read()
i=s.index('location ^~ /plugins/ {'); blk=s[i:i+1800]
assert re.search(r'location ~ \^/plugins/barcode/barcode\\\.php\$ \{[^}]*fastcgi_pass',blk,re.S)
assert 'location ~ \\.php$ { deny all; }' in blk
P
exit $fail
