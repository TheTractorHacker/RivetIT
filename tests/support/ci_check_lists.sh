#!/usr/bin/env bash
# CI: every test file under tests/ is in tests/ci_tests.txt or tests/ci_excluded.md, and every listed file exists.
# A helper that is not a test says so in its first lines ("RT-GATE-HELPER" or "gate:helper").
set -u
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || exit 2
list=tests/support/ci_tests.txt; excluded=tests/support/ci_excluded.md
listed="$( { sed -e 's/#.*//' -e 's/[[:space:]]*$//' "$list"; grep -o '`tests/[^`]*`' "$excluded" | tr -d '`'; } | grep -v '^$' | sort -u)"
rc=0
shopt -s nullglob
for t in tests/*.php tests/*.sh tests/*.js tests/*.mjs; do
  head -n 15 "$t" | grep -q 'RT-GATE-HELPER' && continue
  head -n 8 "$t" | grep -q 'gate:helper' && continue
  grep -qxF "$t" <<<"$listed" || { echo "NOT LISTED: $t - add it to $list so CI runs it, or to $excluded with the reason it cannot."; rc=1; }
done
while read -r t; do [ -f "$t" ] || { echo "LISTED BUT MISSING: $t - remove it from $list / $excluded."; rc=1; }; done <<<"$listed"
[ $rc -eq 0 ] && echo "every test file is listed"
exit $rc
