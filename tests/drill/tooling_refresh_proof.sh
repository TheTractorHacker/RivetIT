#!/usr/bin/env bash
# RT-GATE-HELPER. Temporary proof, GitHub runner as root: install.sh, then the automatic tool refresh with real systemd against a stand-in
# for GitHub (a local https server answering as github.com), a real backup and restore, and the PostgreSQL scripts from the real GitHub.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pkill -x outbound-proxy 2>/dev/null || true   # a GitHub runner may hold port 443 with it (as make_backup.sh does)
T=/root/proof; mkdir -p "$T"; lib=/usr/local/lib/rivetit
step "install.sh end to end"
install_server proof.example.test
[ -f "$lib/deploy/auto-refresh-tooling.sh" ] && ok "installer put the refresher in the root-owned tools" || echo "NOTE  no trusted copy from install.sh (no backup timers asked); making it now"
bash "$app/deploy/install-trusted-tooling.sh" --web-user=www-data --app-dir="$app" >/dev/null

step "a stand-in for GitHub over https"
git -c safe.directory="$src" clone -q --bare "$src" "$T/www/TheTractorHacker/RivetIT"
G() { git --git-dir="$T/www/TheTractorHacker/RivetIT" -c user.name=p -c user.email=p@example.test "$@"; }
G update-ref refs/heads/production "$(git -c safe.directory="$src" -C "$src" rev-parse HEAD)"; G update-server-info
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=github.com" -addext "subjectAltName=DNS:github.com" -keyout "$T/key.pem" -out "$T/cert.pem" 2>/dev/null
cp "$T/cert.pem" /usr/local/share/ca-certificates/proof-github.crt; update-ca-certificates >/dev/null
cat > "$T/serve.py" <<'PY'
import http.server, ssl, functools, sys
h = functools.partial(http.server.SimpleHTTPRequestHandler, directory=sys.argv[1])
s = http.server.ThreadingHTTPServer(('127.0.0.1', 443), h)
c = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); c.load_cert_chain(sys.argv[2], sys.argv[3])
s.socket = c.wrap_socket(s.socket, server_side=True); s.serve_forever()
PY
systemctl stop nginx
python3 "$T/serve.py" "$T/www" "$T/cert.pem" "$T/key.pem" >"$T/serve.log" 2>&1 & sleep 2
cp /etc/hosts "$T/hosts.real"; echo "127.0.0.1 github.com" >>/etc/hosts

step "--enable as root"
"$lib/deploy/auto-refresh-tooling.sh" --enable --app-dir="$app" --channel=production || true
"$lib/deploy/auto-refresh-tooling.sh" --status
systemctl is-enabled rivetit-tooling-refresh.timer && systemctl is-active rivetit-tooling-refresh.timer && ok "the timer is enabled and active" || fail "timer"
stat -c '%a %U %n' "$lib/tools.lock" "$lib/refresh.lock"
[ "$(cat "$lib/refresh.state")" = "$DRILL_SHA" ] && ok "installed the version the app is on" || fail "state"

step "an app update, then the timer's service"
git -c safe.directory='*' clone -q "$T/www/TheTractorHacker/RivetIT" "$T/dev"
( cd "$T/dev" && git checkout -q -B production origin/production && echo '# PROOF-NEW' >>deploy/lib/common.sh && git -c user.name=p -c user.email=p@example.test commit -qam new && git push -q origin production )
G update-server-info; new="$(G rev-parse production)"
chmod -R a+rX /root "$T" 2>/dev/null || true; cp -a "$T/www/TheTractorHacker/RivetIT" /tmp/upd.git; chown -R www-data:www-data /tmp/upd.git
sudo -u www-data git -C "$app" fetch -q /tmp/upd.git production && sudo -u www-data git -C "$app" merge -q --ff-only FETCH_HEAD
# the stand-in has no rivet-core repository, so the PostgreSQL step must fail here, be reported, and not stop the tools themselves
if systemctl start rivetit-tooling-refresh.service; then echo "NOTE  service exit 0"; else grep -q 'PostgreSQL scripts could not be fetched' "$lib/refresh.status" && ok "the only failure is the PostgreSQL download, and it is reported" || { journalctl -u rivetit-tooling-refresh.service --no-pager | tail -20; fail "service"; }; fi
[ "$(cat "$lib/refresh.state")" = "$new" ] && grep -q PROOF-NEW "$lib/deploy/lib/common.sh" && ok "the tools followed the update" || fail "not followed: $(cat "$lib/refresh.status")"
cat "$lib/refresh.status"

step "as_app_user as root while the lock is held: exit code, piped input, no inherited handle"
out="$(bash -c 'set -uo pipefail; source "$1/deploy/lib/common.sh"; rivetit_tools_lock; echo "fd=${RIVETIT_TOOLS_LOCK_FD:-none}"
  as_app_user "$2" sh -c "exit 7" && echo rc=0 || echo "rc=$?"
  echo piped-in | as_app_user "$2" cat
  as_app_user "$2" php8.5 -r "exit(3);" && echo phprc=0 || echo "phprc=$?"
  as_app_user "$2" sh -c "ls -l /proc/self/fd | grep -c tools.lock || true"; true' _ "$lib" "$app" 2>&1)"; echo "$out"
grep -q '^rc=7$' <<<"$out" && grep -q '^phprc=3$' <<<"$out" && grep -q '^piped-in$' <<<"$out" && grep -q '^0$' <<<"$out" && grep -qv '^fd=none$' <<<"$out" && ok "as_app_user" || fail "as_app_user"

step "a backup while the refresher wants to run, then a restore"
openssl rand -hex 24 >"$T/pass"; chmod 600 "$T/pass"
( cd "$T/dev" && echo '# PROOF-DURING' >>deploy/lib/common.sh && git -c user.name=p -c user.email=p@example.test commit -qam during && git push -q origin production ); G update-server-info
rm -rf /tmp/upd.git; cp -a "$T/www/TheTractorHacker/RivetIT" /tmp/upd.git; chown -R www-data:www-data /tmp/upd.git
sudo -u www-data git -C "$app" fetch -q /tmp/upd.git production && sudo -u www-data git -C "$app" merge -q --ff-only FETCH_HEAD
( exec 8<"$lib/tools.lock"; flock -s 8; sleep 100 ) & holder=$!; sleep 1
systemctl start rivetit-tooling-refresh.service || true
! grep -q PROOF-DURING "$lib/deploy/lib/common.sh" && ok "no swap while the tools are in use" || fail "swapped under a user of the tools"
kill $holder 2>/dev/null || true; wait $holder 2>/dev/null || true
"$lib/deploy/backup.sh" --app-dir="$app" --passphrase-file="$T/pass" --no-offsite >"$T/backup.log" 2>&1 && ok "backup.sh succeeds" || { tail -20 "$T/backup.log"; fail "backup.sh"; }
archive="$(ls -t "$app"/backups/backup-*.tar.gz.enc | head -n1)"
"$lib/deploy/restore.sh" --app-dir="$app" --backup="$archive" --passphrase-file="$T/pass" --confirm-restore --no-pre-restore-backup-confirmed --unattended >"$T/restore.log" 2>&1 && ok "restore.sh succeeds" || { tail -30 "$T/restore.log" /var/log/*restore*.log; fail "restore.sh"; }
assert_migrated "after the restore"
systemctl start rivetit-tooling-refresh.service || true
grep -q PROOF-DURING "$lib/deploy/lib/common.sh" && ok "and the refresh follows afterwards" || fail "no refresh afterwards: $(cat "$lib/refresh.status")"

step "never an older version, a hanging git config, and a failed --enable, as real root"
[ ! -e "$lib/rmm" ] && ok "a MariaDB server fetched no PostgreSQL scripts" || fail "rmm present"
have="$(cat "$lib/refresh.state")"
keep() { find "$lib" -type f ! -path "$lib/refresh-repo/*" ! -path "$lib/deploy.previous/*" ! -name '*.lock' | sort | xargs sha256sum | sha256sum; }
before="$(keep)"
sudo -u www-data git -C "$app" checkout -q -B old "$DRILL_SHA"
"$lib/deploy/auto-refresh-tooling.sh" --enable --app-dir="$app" --channel=production </dev/null >"$T/old.log" 2>&1 && fail "an older version was accepted" || { grep -q 'older version' "$T/old.log" && [ "$(cat "$lib/refresh.state")" = "$have" ] && [ "$(keep)" = "$before" ] && ok "an older version is refused and nothing changes" || { cat "$T/old.log"; fail "older"; }; }
sudo -u www-data git -C "$app" checkout -q -
mkfifo /tmp/pipe; chmod 666 /tmp/pipe; sudo -u www-data git -C "$app" config include.path /tmp/pipe
s=$SECONDS; "$lib/deploy/auto-refresh-tooling.sh" >"$T/hang.log" 2>&1 && fail "hang: exit 0" || true
{ [ $((SECONDS - s)) -lt 60 ] && grep -q 'could not read which version' "$T/hang.log"; } && ok "a hanging git config is cut off ($((SECONDS - s)) s)" || { cat "$T/hang.log"; fail "hang"; }
pgrep -u www-data -f 'rev-parse HEAD' >/dev/null && fail "a git of the web user was left running" || ok "nothing left running"
rm -f /tmp/pipe; sudo -u www-data git -C "$app" config --unset include.path   # the pipe goes first: git would wait on it
sed -i 's/^127.0.0.1 github.com$/127.0.0.2 github.com/' /etc/hosts
before="$(keep)"; "$lib/deploy/auto-refresh-tooling.sh" --enable --app-dir="$app" --channel=production </dev/null >"$T/net.log" 2>&1 && fail "enable without GitHub succeeded" || { [ "$(keep)" = "$before" ] && systemctl is-active rivetit-tooling-refresh.timer >/dev/null && ok "a failed --enable leaves tools, records and the running timer" || { cat "$T/net.log"; fail "failed enable"; }; }
sed -i 's/^127.0.0.2 github.com$/127.0.0.1 github.com/' /etc/hosts

step "the PostgreSQL scripts from the real GitHub"
cp "$T/hosts.real" /etc/hosts
: >"$lib/refresh.done"; mkdir -p "$lib/rmm"   # a server that has the scripts keeps them current
systemctl start rivetit-tooling-refresh.service || true
cat "$lib/refresh.status"; ls -l "$lib/rmm" 2>/dev/null || true
grep -q '^state=ok' "$lib/refresh.status" && [ -s "$lib/rmm/MANIFEST.sha256" ] && ok "PostgreSQL scripts fetched and pinned" || { journalctl -u rivetit-tooling-refresh.service --no-pager | tail -20; fail "PostgreSQL scripts"; }
[ $rc -eq 0 ] && echo "PROOF PASSED"
exit $rc
