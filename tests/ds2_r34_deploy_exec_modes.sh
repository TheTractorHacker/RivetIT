#!/usr/bin/env bash
# IT-DS-twin-R34: every deploy script that has a shebang, or that an operator is told to run directly, is committed 100755.
cd "$(dirname "$0")/.." || exit 1
fail=0
while read -r mode _ _ path; do
    [[ "${path}" =~ ^deploy/[^/]+\.sh$ ]] || continue   # top-level deploy scripts are entry points; deploy/lib/* are sourced
    if head -1 "${path}" | grep -q '^#!' && [[ "${mode}" != 100755 ]]; then echo "FAIL ${path} is ${mode}, has a shebang"; fail=1; fi
done < <(git ls-files -s deploy)
# any 'sudo deploy/<x>.sh' remediation text must name a committed-executable file
while read -r p; do
    [[ -z "${p}" ]] && continue
    mode="$(git ls-files -s "${p}" | awk '{print $1}')"
    [[ "${mode}" == 100755 ]] || { echo "FAIL remediation text tells operators to run ${p} (mode ${mode:-missing})"; fail=1; }
done < <(grep -rhoE 'sudo deploy/[A-Za-z0-9_.-]+\.sh' deploy docs README.md 2>/dev/null | sed 's/^sudo //' | sort -u)
[[ ${fail} -eq 0 ]] && echo "PASS deploy scripts are committed executable"
exit ${fail}
