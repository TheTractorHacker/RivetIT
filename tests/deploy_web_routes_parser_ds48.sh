#!/usr/bin/env bash
# IT-DS-48: the root-side nginx validator's tokenizer must not hide directives behind an escaped $ followed by {.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
sed -n '/^read -r -d .. PY_VALIDATOR <<.PYEOF. || true$/,/^PYEOF$/p' "$ROOT/deploy/apply-web-routes.sh" | sed '1d;$d' | sed '$d' > "$T/v.py"   # drop the here-doc lines and the trailing main()
python3 - "$T/v.py" "$ROOT/deploy/templates/rivetit-locations.conf" <<'P'
import sys
src=open(sys.argv[1]).read(); good=open(sys.argv[2]).read()
ns={'__name__':'v'}; exec(compile(src,'v','exec'),ns)
parse,Bad=ns['parse'],ns['Bad']
res=[]
def t(label,text,expect_bad):
    try: parse(text); bad=False
    except Bad: bad=True
    print(('ok   ' if bad==expect_bad else 'FAIL ')+label); res.append(bad==expect_bad)
t('real routes template still parses',good,False)
t('${var} still parses','server { set $a ${b}; location /x { return 200; } }',False)
evil=good.replace("location ^~ /uploads/training/ {","location ^~ /uploads/training/ {\n location ~ zz\\${\n access_log /etc/ld.so.preload;\n } location ~ \\.zzz$ { deny all; }\n",1)
assert evil!=good
t('escaped-dollar block hiding access_log is rejected',evil,True)
t('${ with a non-name body is rejected','location /x { set $a $$ {foo bar}; }',True)
sys.exit(0 if all(res) else 1)
P
