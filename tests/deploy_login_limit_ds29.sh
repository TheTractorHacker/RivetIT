#!/usr/bin/env bash
# IT-DS-29: login rate limit is per real client and counts POST only; proxy-mode vhost gets real_ip rules only for a configured proxy
# range; fail2ban port follows. Asserts the GENERATED text, then proves it with a real nginx on loopback (skipped without nginx).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; fail=0
ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
# shellcheck source=../deploy/lib/nginx_login_limit.sh
source "$ROOT/deploy/lib/nginx_login_limit.sh"
T="$(mktemp -d)"; trap 'nginx -c "$T/nginx.conf" -p "$T" -s stop >/dev/null 2>&1; rm -rf "$T"' EXIT

# --- the zone file -------------------------------------------------------------------------------------------------------
Z="$(rivetit_login_limit_conf)"
grep -qF 'map $request_method $itflow_login_key {' <<<"$Z" && grep -qE '^\s+default ""' <<<"$Z" && grep -qE '^\s+POST\s+\$binary_remote_addr;' <<<"$Z" \
  && grep -qF 'limit_req_zone $itflow_login_key zone=itflow_login:10m rate=5r/m;' <<<"$Z" && ! grep -qF 'limit_req_zone $binary_remote_addr' <<<"$Z" \
  && ok "zone file: POST-only map + zone keyed on it" || bad "zone file text"
# every script that writes it: same text
python3 - "$ROOT" <<'P' && ok "install.sh / harden.sh use the shared text; apply-web-routes.sh carries the identical text" || bad "script zone text"
import re,subprocess,sys
root=sys.argv[1]
lib=subprocess.run(['bash','-c','source %s/deploy/lib/nginx_login_limit.sh; rivetit_login_limit_conf'%root],capture_output=True,text=True).stdout
a=open(root+'/deploy/apply-web-routes.sh').read()
i=a.index("printf '%s\\n' '# Shared across every RivetIT vhost"); j=a.index('> "${STAGE}/zone.new"',i)
parts=re.findall(r"'((?:[^']|'\\'')*)'",a[i:j])[1:]
assert '\n'.join(parts)+'\n'==lib,(parts,lib)
for f in ('install.sh','harden.sh'):
    s=open(root+'/deploy/'+f).read()
    assert 'rivetit_login_limit_conf >' in s and 'limit_req_zone $binary_remote_addr zone' not in s,f
    assert 'rivetit_login_limit_is_legacy' in s,f
P
# legacy detection (harden's former "refuse if different" check)
printf '%s\n' '# old' 'limit_req_zone $binary_remote_addr zone=itflow_login:10m rate=5r/m;' > "$T/legacy.conf"
rivetit_login_limit_is_legacy "$T/legacy.conf" && ok "legacy single-zone file is recognised (upgraded, not refused)" || bad "legacy detection"
printf '%s\n' 'limit_req_zone $binary_remote_addr zone=itflow_login:10m rate=9r/m;' > "$T/hand.conf"
rivetit_login_limit_is_legacy "$T/hand.conf" && bad "hand-edited file treated as legacy" || ok "hand-edited zone file is NOT treated as legacy (still refused)"
rivetit_login_limit_conf > "$T/new.conf"; rivetit_login_limit_is_legacy "$T/new.conf" && bad "new file seen as legacy" || ok "the new file is not legacy"

# --- proxy range validation ------------------------------------------------------------------------------------------------
for v in 10.0.0.5 10.0.0.0/24 "10.0.0.5, 192.168.0.0/16" fd00::/8 2001:db8::1; do rivetit_valid_proxy_list "$v" && ok "valid proxy range: $v" || bad "should accept $v"; done
for v in "" 0.0.0.0/0 ::/0 1.0.0.0/4 300.1.1.1 10.0.0.5/33 'a;b' '10.0.0.5;}' "10.0.0.5,,10.0.0.6" example.com; do rivetit_valid_proxy_list "$v" && bad "should refuse '$v'" || ok "refused proxy range: '$v'"; done

# --- the rendered vhosts (same pipeline as install.sh) -----------------------------------------------------------------------
render() { # mode cidr
  local out="$T/vhost.$1"
  DOMAIN=t.example APP_ROOT=/var/www/t PHP_SOCK=/run/php/x.sock SSL_CERT_PATH=/c SSL_CERT_KEY_PATH=/k \
    envsubst '${DOMAIN} ${APP_ROOT} ${PHP_SOCK} ${SSL_CERT_PATH} ${SSL_CERT_KEY_PATH}' < "$ROOT/deploy/templates/nginx-vhost.conf.template" > "$out"
  sed -i '1,/^server {/{ /^server {/!d }' "$out"
  if [[ "$1" == proxy ]]; then
    sed -i '/# BEGIN DIRECT-TLS ONLY/,/# END DIRECT-TLS ONLY/d; /# __PROXY_MODE_BLOCK__/d; /# BEGIN PROXY-MODE ONLY/d; /# END PROXY-MODE ONLY/d' "$out"
    rivetit_render_real_ip "$out" "$2" || true
  else
    sed -i '/# BEGIN PROXY-MODE ONLY/,/# END PROXY-MODE ONLY/d; /# __PROXY_MODE_BLOCK__/d; /# BEGIN DIRECT-TLS ONLY/d; /# END DIRECT-TLS ONLY/d' "$out"
  fi
  echo "$out"
}
V="$(render proxy '10.0.0.0/24,192.168.1.5')"
grep -qE '^\s+set_real_ip_from 10\.0\.0\.0/24;' "$V" && grep -qE '^\s+set_real_ip_from 192\.168\.1\.5;' "$V" && grep -qE '^\s+real_ip_header X-Forwarded-For;' "$V" && grep -qE '^\s+real_ip_recursive on;' "$V" \
  && ! grep -q '__REAL_IP_RULES__' "$V" && ok "proxy mode + range: set_real_ip_from per range, real_ip_header X-Forwarded-For, real_ip_recursive on" || bad "proxy vhost with range"
V="$(render proxy '')"
! grep -qE 'set_real_ip_from|real_ip_header|real_ip_recursive|__REAL_IP_RULES__' "$V" && ok "proxy mode without a range: NO real_ip rules, no leftover placeholder" || bad "proxy vhost without range"
V="$(render proxy '0.0.0.0/0')"
! grep -q 'set_real_ip_from' "$V" && ok "proxy mode with 0.0.0.0/0: refused, no real_ip rules" || bad "0.0.0.0/0 accepted"
V="$(render direct '10.0.0.0/24')"
! grep -qE 'real_ip|__REAL_IP' "$V" && ok "direct-TLS mode never gets real_ip rules" || bad "direct vhost has real_ip"
grep -q 'listen 8443' "$(render proxy '10.0.0.5')" && ok "proxy vhost still listens on 8443" || bad "8443"

# --- fail2ban --------------------------------------------------------------------------------------------------------------
[[ "$(rivetit_fail2ban_port 1 1)" == "http,https,8443" && "$(rivetit_fail2ban_port 1 0)" == "http,https" && "$(rivetit_fail2ban_port 0 0)" == "http,https" ]] \
  && ok "fail2ban port: 8443 only in proxy mode WITH real_ip rules (else the proxy itself would be banned)" || bad "fail2ban port selection"
rivetit_render_jail "$ROOT/deploy/templates/jail-itflow.local" "$T/jail" "http,https,8443"
awk '/^\[itflow-auth\]/{f=1} f&&/^port = /{print}' "$T/jail" | grep -qx 'port = http,https,8443' && ! grep -q '^port = http,https$' "$T/jail" && ok "rendered jail has the real port" || bad "jail port"
grep -q '^\[sshd\]' "$T/jail" && ok "rest of the jail is untouched" || bad "jail body"
grep -q 'rivetit_render_jail' "$ROOT/deploy/install.sh" && grep -q 'rivetit_render_jail' "$ROOT/deploy/harden.sh" && ok "install.sh and harden.sh render the jail" || bad "jail not rendered by scripts"
for f in install.sh harden.sh apply-web-routes.sh lib/nginx_login_limit.sh; do bash -n "$ROOT/deploy/$f" && ok "bash -n $f" || bad "bash -n $f"; done
grep -q -- '--proxy-cidr' "$ROOT/deploy/install.sh" && grep -q -- '--proxy-cidr' "$ROOT/deploy/harden.sh" && ok "--proxy-cidr documented in both scripts" || bad "--proxy-cidr"

# --- real nginx ---------------------------------------------------------------------------------------------------------------
if command -v nginx >/dev/null 2>&1; then
  { cat <<CONF
pid $T/nginx.pid; error_log $T/error.log;
events {}
http {
  access_log off;
$(rivetit_login_limit_conf)
  server { listen 127.0.0.1:18197;
    set_real_ip_from 127.0.0.1; real_ip_header X-Forwarded-For; real_ip_recursive on;
    root $T;
    location /login.php { limit_req zone=itflow_login burst=3 nodelay; try_files /ok.txt =404; } }
}
CONF
  } > "$T/nginx.conf"
  if nginx -t -c "$T/nginx.conf" -p "$T" >"$T/t.log" 2>&1; then ok "nginx -t accepts the generated zone"; else bad "nginx -t: $(cat "$T/t.log")"; fi
  echo ok > "$T/ok.txt"; nginx -c "$T/nginx.conf" -p "$T" 2>/dev/null; sleep 0.5
  code(){ curl -s -o /dev/null -w '%{http_code}' "$@"; }
  r=""; for i in 1 2 3 4 5 6 7 8 9 10; do r+="$(code -H 'X-Forwarded-For: 203.0.113.9' http://127.0.0.1:18197/login.php) "; done
  [[ "$r" == "200 200 200 200 200 200 200 200 200 200 " ]] && ok "GETs of the login page are never limited" || bad "GET limited: $r"
  r=""; for i in 1 2 3 4 5 6; do r+="$(code -X POST -H 'X-Forwarded-For: 203.0.113.9' http://127.0.0.1:18197/login.php) "; done
  [[ "$r" == "405 405 405 405 503 503 " ]] && ok "POSTs from one real client: 1 + burst 3 pass (a static stub answers 405), then 503" || bad "POST limit: $r"
  [[ "$(code -X POST -H 'X-Forwarded-For: 203.0.113.77' http://127.0.0.1:18197/login.php)" == "405" ]] && ok "another real client is NOT locked out by the first" || bad "shared bucket"
  [[ "$(code http://127.0.0.1:18197/login.php)" == "200" ]] && ok "GET still works while a client's POST bucket is empty" || bad "GET blocked"
else
  echo "SKIP real-nginx check (no nginx binary)"
fi
exit $fail
