#!/usr/bin/env bash
# deploy/repair-git.sh: a .git another account could write is replaced by a clean official copy, never adopted. Runs without root against a
# local stand-in for the official repository (the script's test hook). Also: nothing tells the administrator to chown or chmod .git.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETIT_REDIS_ENV_FILE=/nonexistent
[[ "${EUID}" -ne 0 ]] || { echo "SKIP: run as an ordinary user"; exit 77; }
T="$(mktemp -d /tmp/rt-git.XXXXXX)" || exit 2
trap 'rm -rf "${T:?}"' EXIT
fail=0; ok(){ echo "PASS  $1"; }; bad(){ echo "FAIL  $1"; fail=1; }
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.test GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.test
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_REPAIR_TEST_REPO="$T/official"
git init -q -b beta "$T/official"; mkdir -p "$T/official/scripts"; echo '<?php' >"$T/official/scripts/update_cli.php"; echo one >"$T/official/file"
git -C "$T/official" add -A; git -C "$T/official" commit -qm one; one="$(git -C "$T/official" rev-parse HEAD)"
git -C "$T/official" commit -q --allow-empty -m two
dirty() {   # a fresh app checkout with everything someone could plant
    rm -rf "${T:?}/app"; git clone -q "$T/official" "$T/app"; git -C "$T/app" reset -q --hard "$one"
    printf '#!/bin/sh\ntouch %s\n' "$T/ran" >"$T/app/.git/hooks/post-merge"; chmod +x "$T/app/.git/hooks/post-merge"
    git -C "$T/app" config core.fsmonitor "$T/app/.git/hooks/post-merge"; git -C "$T/app" remote add evil https://example.test/x
    git -C "$T/app" checkout -q -b local-work; echo mine >"$T/app/mine"; git -C "$T/app" add mine; git -C "$T/app" -c core.fsmonitor=false -c core.hooksPath=/dev/null commit -qm mine; git -C "$T/app" -c core.fsmonitor=false -c core.hooksPath=/dev/null checkout -q beta
    echo changed >"$T/app/file"; chmod -R g+w "$T/app/.git"; rm -f "$T/ran"
}
run() { out="$(bash "$ROOT/deploy/repair-git.sh" --app-dir="$T/app" --keep-dir="$T/keep" "$@" 2>&1)"; rc=$?; }
guard() { php -r 'require $argv[1]."/includes/release_channel.php"; echo releaseGitRepoGuard($argv[2]) ?? "OK";' -- "$ROOT" "$T/app"; }
snap() { find "$T/app/.git" -type f | sort | xargs sha256sum | sha256sum; }

dirty; g="$(guard)"
[[ "$g" == *"repair-git.sh"* && "$g" != *chown* && "$g" != *chmod* ]] && ok "the Update page's message points to the repair, with no chown or chmod" || bad "guard: $g"
run
[[ $rc -eq 0 && "$(guard)" == OK ]] && ok "repaired: the update check passes" || bad "repair: $out"
[[ "$(git -C "$T/app" rev-parse HEAD)" == "$one" && "$(git -C "$T/app" symbolic-ref --short HEAD)" == beta && "$(cat "$T/app/file")" == changed ]] && ok "same version and channel, the app's files untouched" || bad "version"
[[ ! -e "$T/app/.git/hooks/post-merge" && -z "$(git -C "$T/app" config core.fsmonitor)" && "$(git -C "$T/app" remote)" == origin && ! -e "$T/ran" ]] && ok "no planted hook, setting or remote came over, and none ran" || bad "carried over"
[[ "$out" == *"hook: post-merge"* && "$out" == *"core.fsmonitor"* && "$out" == *"remote.evil.url"* && "$out" == *"local-work"* ]] && ok "the differences are listed" || bad "report: $out"
kept=("$T"/keep/git-before-repair-*); [[ -f "${kept[0]}/hooks/post-merge" && "$(stat -c %a "$T/keep")" == 700 ]] && ok "the old one is kept, outside the app" || bad "not kept"

dirty; git -C "$T/app" -c core.fsmonitor=false -c core.hooksPath=/dev/null commit -q --allow-empty -m forged; before="$(snap)"
run; [[ $rc -ne 0 && "$out" == *"not part of the official"* && "$(snap)" == "$before" ]] && ok "a version that is not official: nothing changed" || bad "forged: $out"
dirty; before="$(snap)"
RIVETIT_REPAIR_TEST_REPO="$T/nowhere" run; [[ $rc -ne 0 && "$out" == *"could not be fetched"* && "$(snap)" == "$before" ]] && ok "no network: nothing changed" || bad "offline: $out"

dirty; before="$(snap)"
RIVETIT_REPAIR_TEST_ABORT=1 run; [[ $rc -ne 0 && "$(snap)" == "$before" ]] && ok "stopped between the two renames: the old .git is back" || bad "abort: $out"
[[ -z "$(find "$T" -maxdepth 1 -name '.rivetit-repair.*')" ]] && ok "no work folder left beside the app" || bad "work folder left"
dirty; : >"$T/nodir"; run_keep_fails() { out="$(bash "$ROOT/deploy/repair-git.sh" --app-dir="$T/app" --keep-dir="$T/nodir/x" 2>&1)"; rc=$?; }
run_keep_fails; left="$(find "$T" -maxdepth 2 -type d -name old-git)"
[[ $rc -eq 0 && "$(guard)" == OK && -n "$left" && "$out" == *"could not be copied"* ]] && ok "the keep folder cannot be written: repaired, and the old one is not lost" || bad "keep fails: $out"
rm -rf "${T:?}"/.rivetit-repair.*
for i in 1 2 3 4 5 6 7; do dirty; run; sleep 1; done
[[ "$(find "$T/keep" -maxdepth 1 -name 'git-before-repair-*' | wc -l)" == 5 && "$out" == *"Removed the oldest"* ]] && ok "only the five newest old copies are kept" || bad "kept: $(ls "$T/keep")"

# no script tells anyone to chown or chmod the app's .git
hits="$(grep -nE '(chown|chmod)[^#]*\.git' "$ROOT/deploy/update.sh" "$ROOT/deploy/install-trusted-tooling.sh" "$ROOT/includes/release_channel.php" "$ROOT/deploy/README.md" "$ROOT/docs/DEPLOYMENT.md" | grep -vE ':[[:space:]]*#' || true)"
[[ -z "$hits" ]] && ok "no message or document suggests changing .git by hand" || bad "$hits"
exit $fail
