#!/usr/bin/env bash
# IT-RT17 (lane B): the root-side routes validator (deploy/apply-web-routes.sh) accepts a limit_req on the constant-key zone itflow_token (an install-wide ceiling on the token
# endpoints) next to itflow_login, and still refuses any other zone or a malformed argument. BEFORE: RIVETIT_RT17_BEFORE=1 uses the 4ec67ecea script.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
if [[ "${RIVETIT_RT17_BEFORE:-0}" == 1 ]]; then git -C "$ROOT" show 4ec67ecea:deploy/apply-web-routes.sh > "$T/a.sh"; echo "(BEFORE: 4ec67ecea)"; else cp "$ROOT/deploy/apply-web-routes.sh" "$T/a.sh"; fi
sed -n '/^read -r -d .. PY_VALIDATOR <<.PYEOF. || true$/,/^PYEOF$/p' "$T/a.sh" | sed '1d;$d' | sed '$d' > "$T/v.py"
python3 - "$T/v.py" <<'P'
import sys
ns={'__name__':'v'}; exec(compile(open(sys.argv[1]).read(),'v','exec'),ns)
v=ns['validate_routes']; res=[]
def t(label,text,want_ok):
    errs=v(text,['/x']); ok=(errs==[])==want_ok
    print(('ok   ' if ok else 'FAIL ')+label+('' if ok else ' '+str(errs))); res.append(ok)
t('login zone (unchanged)','location /x { limit_req zone=itflow_login burst=10 nodelay; return 404; }',True)
t('constant-key token zone','location /x { limit_req zone=itflow_token burst=20 nodelay; return 404; }',True)
t('another zone is refused','location /x { limit_req zone=other burst=1; return 404; }',False)
t('a malformed argument is refused','location /x { limit_req zone=itflow_token rate=1r/s; return 404; }',False)
t('limit_req_zone itself is not allowed in the routes file','location /x { limit_req_zone x zone=itflow_token:1m rate=1r/s; }',False)
sys.exit(0 if all(res) else 1)
P
