#!/usr/bin/env bash
# verify_signin_page(): passes on a sign-in page behind a self-signed certificate (noting it), and fails naming the program that holds the
# port, a port nobody serves, or a wrong answer. Uses throwaway listeners on high loopback ports; needs openssl, curl, ss.
set -uo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
common="${here}/../deploy/lib/common.sh"
d="$(mktemp -d)"; pids=()
trap 'kill "${pids[@]}" 2>/dev/null; rm -rf "${d}"' EXIT
fail=0
check() { if grep -q -- "$3" <<<"$2"; then echo "ok   $1"; else echo "FAIL $1: $2"; fail=1; fi; }
free_port() { local p; while p=$(( 20000 + RANDOM % 10000 )); [[ -n "$(ss -Hltn "sport = :${p}")" ]]; do :; done; echo "${p}"; }
listening() { local i; for i in $(seq 1 50); do [[ -n "$(ss -Hltn "sport = :$1")" ]] && return 0; sleep 0.1; done; return 1; }
run() { bash -c 'source "$1"; shift; verify_signin_page "$@"' _ "${common}" ci.example.test "$@" 2>&1; }

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=ci.example.test -keyout "${d}/key" -out "${d}/crt" >/dev/null 2>&1
serve() {   # serve <port> <dir>: a TLS server answering with the files in <dir>, headers included
    ( cd "$2" && exec openssl s_server -quiet -HTTP -accept "$1" -cert "${d}/crt" -key "${d}/key" </dev/null >/dev/null 2>&1 ) &
    pids+=($!); listening "$1"
}
mkdir "${d}/good" "${d}/bad"
printf 'HTTP/1.0 200 OK\r\n\r\n<form method="post"><input type="password" name="password"></form>\n' > "${d}/good/login.php"
printf 'HTTP/1.0 500 Internal Server Error\r\n\r\nbroken\n' > "${d}/bad/login.php"

p="$(free_port)"; serve "${p}" "${d}/good"
out="$(run "${p}")"; rc=$?
check "sign-in page answers" "${rc} ${out}" '^0 '
check "untrusted certificate is only noted" "${out}" 'not trusted'
p="$(free_port)"; serve "${p}" "${d}/bad"
out="$(run "${p}")"; rc=$?
check "another program on the port fails" "${rc}" '^1$'
check "and is named" "${out}" "already used by openssl"
# the drill's case: another program holds only one address of the port, and nothing answers on 127.0.0.1
p="$(free_port)"; openssl s_server -quiet -accept "127.0.0.2:${p}" -cert "${d}/crt" -key "${d}/key" </dev/null >/dev/null 2>&1 & pids+=($!); listening "${p}"
out="$(run "${p}")"; check "a program on 127.0.0.2 only is found" "${out}" "port ${p} is already used by openssl"
p="$(free_port)"; out="$(run "${p}")"; check "nothing listening is said" "${out}" "nothing is listening on port ${p}"
exit ${fail}
