#!/usr/bin/env bash
# RT-GATE-HELPER. Temporary proof, GitHub runner as root: install.sh, then deploy/repair-git.sh on the real install against a stand-in for
# GitHub (a local https server answering as github.com), followed by a normal update as the web user and by update.sh.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
identity() { :; }   # that check belongs to the restore drill
pkill -x outbound-proxy 2>/dev/null || true
T=/root/proof; mkdir -p "$T"; lib=/usr/local/lib/rivetit
step "install.sh"
install_server proof.example.test
bash "$app/deploy/install-trusted-tooling.sh" --web-user=www-data --app-dir="$app" >/dev/null
W() { sudo -u www-data env GIT_CONFIG_GLOBAL=/dev/null git -c core.hooksPath=/dev/null -c core.fsmonitor=false -C "$app" "$@"; }
W checkout -q -B beta
M "$(dbname)" -e "UPDATE settings SET config_release_channel = 'beta'"   # this server follows beta, as its checkout does

step "a stand-in for GitHub over https"
git -c safe.directory="$src" clone -q --bare "$src" "$T/www/TheTractorHacker/RivetIT"
G() { git --git-dir="$T/www/TheTractorHacker/RivetIT" -c user.name=p -c user.email=p@example.test "$@"; }
G update-ref refs/heads/beta "$DRILL_SHA"; G update-server-info
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=github.com" -addext "subjectAltName=DNS:github.com" -keyout "$T/key.pem" -out "$T/cert.pem" 2>/dev/null
cp "$T/cert.pem" /usr/local/share/ca-certificates/proof-github.crt; update-ca-certificates >/dev/null
cat > "$T/serve.py" <<'PY'
import http.server, ssl, functools, sys
s = http.server.ThreadingHTTPServer(('127.0.0.1', 443), functools.partial(http.server.SimpleHTTPRequestHandler, directory=sys.argv[1]))
c = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); c.load_cert_chain(sys.argv[2], sys.argv[3])
s.socket = c.wrap_socket(s.socket, server_side=True); s.serve_forever()
PY
systemctl stop nginx
python3 "$T/serve.py" "$T/www" "$T/cert.pem" "$T/key.pem" >"$T/serve.log" 2>&1 & sleep 2
cp /etc/hosts "$T/hosts.real"; echo "127.0.0.1 github.com" >>/etc/hosts
repair() { "$lib/deploy/repair-git.sh" --app-dir="$app" "$@" >"$T/repair.log" 2>&1; }
snap() { find "$app/.git" -type f ! -name index | sort | xargs sha256sum | sha256sum; }
works() { W rev-parse HEAD >/dev/null && W status --porcelain >/dev/null; }
no_leftover() { [ -z "$(find /var/www -maxdepth 1 -name '.rivetit-repair.*')" ]; }

step "planted hook and setting, an unpushed local branch"
printf '#!/bin/sh\ntouch /tmp/planted-ran\n' >"$app/.git/hooks/post-merge"; chmod 755 "$app/.git/hooks/post-merge"; cp "$app/.git/hooks/post-merge" "$app/.git/hooks/post-checkout"
W config core.fsmonitor "$app/.git/hooks/post-merge"; W config core.sshCommand /tmp/x
W checkout -q -b local-work; echo mine >"$app/mine.txt"; chown www-data: "$app/mine.txt"; W add mine.txt; W -c user.name=w -c user.email=w@example.test commit -qm mine; local_sha="$(W rev-parse HEAD)"; W checkout -q beta
chmod -R g+w "$app/.git"; rm -f /tmp/planted-ran
out="$(cd "$app/scripts" && sudo -u www-data php8.5 update_cli.php --update 2>&1 || true)"
grep -q 'repair-git.sh' <<<"$out" && ! grep -qE 'chown|chmod' <<<"$out" && ok "the update refuses and names the repair, without chown or chmod" || { echo "$out"; fail "refusal"; }

step "no network, a full disk, a stopped run: the old .git keeps working"
before="$(snap)"
sed -i 's/^127.0.0.1 github.com$/127.0.0.2 github.com/' /etc/hosts
repair && fail "no network: succeeded" || { [ "$(snap)" = "$before" ] && no_leftover && ok "no network: nothing changed" || { cat "$T/repair.log"; fail "no network"; }; }
sed -i 's/^127.0.0.2 github.com$/127.0.0.1 github.com/' /etc/hosts
bash -c 'ulimit -f 200; exec "$@"' _ "$lib/deploy/repair-git.sh" --app-dir="$app" >"$T/repair.log" 2>&1 && fail "full disk: succeeded" || { [ "$(snap)" = "$before" ] && no_leftover && ok "cannot write (size limit, as on a full disk): nothing changed" || { cat "$T/repair.log"; fail "full disk"; }; }
timeout -s TERM 1 "$lib/deploy/repair-git.sh" --app-dir="$app" >"$T/repair.log" 2>&1 && echo "NOTE  finished within a second" || { [ "$(snap)" = "$before" ] && ok "stopped in the middle: the old .git is unchanged" || { cat "$T/repair.log"; fail "stopped"; }; }
works && ok "the old .git still works" || fail "old .git broken"

step "a version that is not official"
W -c user.name=w -c user.email=w@example.test commit -q --allow-empty -m forged; before="$(snap)"
repair && fail "forged accepted" || { [ "$(snap)" = "$before" ] && grep -q 'not part of the official' "$T/repair.log" && ok "not official: nothing changed" || { cat "$T/repair.log"; fail "forged"; }; }
W reset -q --soft HEAD~1

step "the repair"
if repair; then ok "repaired"; else cat "$T/repair.log"; fail "repair"; fi
cat "$T/repair.log"
[ ! -e /tmp/planted-ran ] && ok "no planted hook or setting ran" || fail "planted code ran"
[ ! -e "$app/.git/hooks/post-merge" ] && [ -z "$(W config core.sshCommand || true)" ] && [ "$(stat -c '%U' "$app/.git")" = www-data ] && ok "nothing planted was taken over; .git belongs to the web user" || fail "carried over"
grep -q 'local-work' "$T/repair.log" && kept="$(ls -d /var/backups/rivetit/git-before-repair-* | tail -n1)" && grep -q "$local_sha" "$kept/refs/heads/local-work" && git --git-dir="$kept" -c safe.directory="$kept" cat-file -e "$local_sha" && ok "the unpushed branch is listed and is in the kept copy" || fail "local branch"
[ "$(stat -c '%a %U' /var/backups/rivetit)" = "700 root" ] && ok "kept copies are root-only" || fail "keep mode"

step "afterwards: the web user's update, and update.sh"
git -c safe.directory='*' clone -q "$T/www/TheTractorHacker/RivetIT" "$T/dev"
push() { ( cd "$T/dev" && git checkout -q -B beta origin/beta && echo "$1" >>docs/DEPLOYMENT.md && git -c user.name=p -c user.email=p@example.test commit -qam "$1" && git push -q origin beta ); G update-server-info; }
push PROOF-WEB
( cd "$app/scripts" && sudo -u www-data php8.5 update_cli.php --update ) >"$T/web.log" 2>&1 && grep -q PROOF-WEB "$app/docs/DEPLOYMENT.md" && ok "the web user's update works" || { tail -20 "$T/web.log"; fail "web update"; }
push PROOF-SH
"$lib/deploy/update.sh" --app-dir="$app" --no-backup-confirmed >"$T/sh.log" 2>&1 && grep -q PROOF-SH "$app/docs/DEPLOYMENT.md" && ok "update.sh works" || { tail -30 "$T/sh.log"; fail "update.sh"; }
[ $rc -eq 0 ] && echo "PROOF PASSED"
exit $rc
