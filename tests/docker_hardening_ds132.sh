#!/usr/bin/env bash
# IT-DS-132: static check of the Docker defaults.
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; fail=0
for k in "display_errors = Off" "expose_php = Off" "log_errors = On"; do grep -q "^$k" "$ROOT/docker/php-overrides.ini" && echo "ok   $k" || { echo "FAIL $k"; fail=1; }; done
grep -q '"${APP_BIND:-127.0.0.1}:${APP_PORT:-8080}:80"' "$ROOT/docker-compose.yml" && echo "ok   published on loopback by default" || { echo "FAIL port binding"; fail=1; }
exit $fail
