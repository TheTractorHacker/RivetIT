#!/usr/bin/env bash
# Review IR16: root never executes or re-trusts the web-writable deploy/ on update.
#  - update.sh run as root from anywhere but the root-owned copy refuses BEFORE sourcing any library;
#  - the root-owned copy is refreshed only from `--trust-commit <40-hex>`: deploy/ read from the git object database (a private scratch repo,
#    the checkout's own config/hooks/working tree are never read) and the commit's own installer is the one that runs;
#  - without the flag nothing is copied and the stale-copy warning prints the checkout's commit.
# Real helpers (rivetit_extract_deploy_from_commit, install-trusted-tooling.sh, update.sh), real git repo with planted fsmonitor/hook/pager
# config, a tampered working tree and a planted lib; only root itself is simulated through the non-root test hooks.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; chmod 755 "$T"; trap 'chmod -R u+w "$T" 2>/dev/null; rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_REFUSAL_LOG="$T/refusal.log"
mkdir -p "$T/bin"; printf '#!/bin/bash\necho "$*" >> %s/logger.out\n' "$T" > "$T/bin/logger"; chmod +x "$T/bin/logger"; export PATH="$T/bin:$PATH"
# the "application" repo: deploy/ committed, then tampered
APP="$T/app"; mkdir -p "$APP"; cp -r "$ROOT/deploy" "$APP/deploy"; rm -rf "$APP/deploy/stress"
( cd "$APP" && git init -q -b production && git config user.email a@b.c && git config user.name t && git add -A && git commit -qm "release" ) >/dev/null 2>&1
SHA="$(git -C "$APP" rev-parse HEAD)"
MARK="$T/MARK"
printf '#!/bin/sh\ntouch %s\nprintf "/\\0"\n' "$MARK" > "$T/fsm.sh"; chmod +x "$T/fsm.sh"
git -C "$APP" config core.fsmonitor "$T/fsm.sh"; git -C "$APP" config core.pager "touch $MARK"; git -C "$APP" config tar.tar.command "touch $MARK"
printf '#!/bin/sh\ntouch %s\n' "$MARK" > "$APP/.git/hooks/post-checkout"; chmod +x "$APP/.git/hooks/post-checkout"
echo "touch $MARK  # tampered by the web user" >> "$APP/deploy/lib/backup_extras.sh"
echo 'touch /nonexistent' > "$APP/deploy/evil.sh"
git -C "$APP" show "$SHA:deploy/lib/backup_extras.sh" > "$T/committed_extras.sh"
# 1. extraction
OUT="$T/stage"
msg="$( source "$ROOT/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$APP" "$SHA" "$OUT" 2>&1 )"; rc=$?
[[ $rc -eq 0 ]] && ok "full 40-hex commit extracted" || bad "extract failed: $msg"
[[ "$msg" == *"Trusting commit $SHA"* && "$msg" == *"subject: release"* ]] && ok "the commit (id, author, date, subject) is printed before use" || bad "no commit notice: $msg"
cmp -s "$OUT/deploy/lib/backup_extras.sh" "$T/committed_extras.sh" && ok "content is the committed file, not the tampered working tree" || bad "tampered content extracted"
[[ ! -e "$OUT/deploy/evil.sh" ]] && ok "untracked planted file is absent" || bad "evil.sh extracted"
[[ ! -e "$MARK" ]] && ok "planted fsmonitor / hook / pager / tar command did not run" || bad "repo config executed"
# control: plain git in the checkout DOES run the planted fsmonitor
git -C "$APP" status >/dev/null 2>&1; [[ -e "$MARK" ]] && ok "control: plain git in this checkout runs the planted command" || bad "control did not reproduce"; rm -f "$MARK"
# 2. refused commit forms
for bad_sha in "${SHA:0:12}" HEAD production "${SHA^^}" "$(printf '0%.0s' {1..40})" ""; do
    ( source "$ROOT/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$APP" "$bad_sha" "$T/stage2" ) >/dev/null 2>&1 && bad "accepted '$bad_sha'" || ok "refused '${bad_sha:0:14}'"
done
[[ ! -e "$T/stage2" ]] && ok "nothing unpacked for refused ids" || bad "stage2 created"
# 3. a commit carrying a symlink in deploy/ is refused
( cd "$APP" && git stash -q -u 2>/dev/null; ln -s /etc/passwd deploy/link && git add deploy/link && git commit -qm link ) >/dev/null 2>&1
LSHA="$(git -C "$APP" rev-parse HEAD)"
( source "$ROOT/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$APP" "$LSHA" "$T/stage3" ) >"$T/o3" 2>&1 && bad "symlink commit accepted" || { grep -q "link or a special file" "$T/o3" && ok "a commit whose deploy/ holds a symlink is refused"; }
# 3b. integrity: git does not re-hash loose objects it reads, so a planted object file named after the typed sha must be refused
ATK="$T/atk"; mkdir -p "$ATK"; cp -r "$ROOT/deploy" "$ATK/deploy"; rm -rf "$ATK/deploy/stress"
( cd "$ATK" && git init -q -b production && git config user.email a@b.c && git config user.name t && git add -A && git commit -qm good ) >/dev/null 2>&1
GOOD="$(git -C "$ATK" rev-parse HEAD)"
objpath() { echo "$ATK/.git/objects/${1:0:2}/${1:2}"; }
# forged commit (different content) built in a scratch clone
FORGE="$T/forge"; git clone -q "$ATK" "$FORGE" 2>/dev/null; ( cd "$FORGE" && git config user.email a@b.c && git config user.name t && echo 'touch /evil' >> deploy/lib/backup_extras.sh && git commit -qam evil ) >/dev/null 2>&1
EVIL="$(git -C "$FORGE" rev-parse HEAD)"
chmod u+w "$(objpath "$GOOD")"; cp "$FORGE/.git/objects/${EVIL:0:2}/${EVIL:2}" "$(objpath "$GOOD")"
( source "$ROOT/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$ATK" "$GOOD" "$T/stageA" ) >"$T/oA" 2>&1 && bad "forged commit object accepted" || ok "loose commit object with the wrong content refused"
[[ ! -e "$T/stageA/deploy" ]] && ok "nothing unpacked for the forged commit" || bad "forged commit unpacked"
# forged blob under the name of a real blob (tree points at it)
rm -rf "$ATK"; mkdir -p "$ATK"; cp -r "$ROOT/deploy" "$ATK/deploy"; rm -rf "$ATK/deploy/stress"
( cd "$ATK" && git init -q -b production && git config user.email a@b.c && git config user.name t && git add -A && git commit -qm good ) >/dev/null 2>&1
GOOD="$(git -C "$ATK" rev-parse HEAD)"; BLOB="$(git -C "$ATK" rev-parse "$GOOD:deploy/lib/backup_extras.sh")"
EBLOB="$(echo 'touch /evil' | git -C "$FORGE" hash-object -w --stdin)"
chmod u+w "$(objpath "$BLOB")"; cp "$FORGE/.git/objects/${EBLOB:0:2}/${EBLOB:2}" "$(objpath "$BLOB")"
( source "$ROOT/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$ATK" "$GOOD" "$T/stageB" ) >"$T/oB" 2>&1 && bad "forged blob accepted" || ok "loose blob with the wrong content refused"
# alternates are refused
rm -rf "$ATK"; mkdir -p "$ATK"; cp -r "$ROOT/deploy" "$ATK/deploy"; rm -rf "$ATK/deploy/stress"
( cd "$ATK" && git init -q -b production && git config user.email a@b.c && git config user.name t && git add -A && git commit -qm good ) >/dev/null 2>&1
GOOD="$(git -C "$ATK" rev-parse HEAD)"; echo "$FORGE/.git/objects" > "$ATK/.git/objects/info/alternates"
( source "$ROOT/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$ATK" "$GOOD" "$T/stageC" ) >"$T/oC" 2>&1 && bad "repo with alternates accepted" || { grep -q alternates "$T/oC" && ok "repository with objects/info/alternates refused"; }
# happy path on an untouched repo
rm -rf "$ATK"; mkdir -p "$ATK"; cp -r "$ROOT/deploy" "$ATK/deploy"; rm -rf "$ATK/deploy/stress"
( cd "$ATK" && git init -q -b production && git config user.email a@b.c && git config user.name t && git add -A && git commit -qm good && git gc -q ) >/dev/null 2>&1
GOOD="$(git -C "$ATK" rev-parse HEAD)"
( source "$ROOT/deploy/lib/common.sh"; rivetit_extract_deploy_from_commit "$ATK" "$GOOD" "$T/stageD" ) >"$T/oD" 2>&1 && cmp -s "$T/stageD/deploy/lib/common.sh" "$ROOT/deploy/lib/common.sh" && ok "untouched (packed) repository: committed deploy/ extracted" || bad "happy path: $(cat "$T/oD")"
# 4. update.sh --refresh-tooling from the root-owned copy: installs the committed deploy/, not the tree
mkdir -p "$T/trusted"; cp -r "$ROOT/deploy" "$T/trusted/deploy"; rm -rf "$T/trusted/deploy/stress"; chmod -R go-w "$T/trusted"; chmod 755 "$T/trusted"
git -C "$APP" reset -q --hard "$SHA" 2>/dev/null; echo 'touch /should/not/exist' >> "$APP/deploy/lib/backup_extras.sh"; echo x > "$APP/deploy/evil.sh"
export RIVETIT_TRUSTED_DIR="$T/trusted" RIVETIT_TEST_AS_ROOT=1 RIVETIT_ROUTES_TEST_NONROOT=1   # update.sh carries its own copy of the trust check (web-routes), with its own hook
# RR2-7: seed the root-owned copy so it DIFFERS from the commit (a stale marker line), so the cmp below proves the refresh replaced it
echo "# STALE-TRUSTED-COPY-MARKER" >> "$T/trusted/deploy/lib/backup_extras.sh"
cmp -s "$T/trusted/deploy/lib/backup_extras.sh" "$T/committed_extras.sh" && bad "seed: the trusted copy must differ from the commit before the refresh" || ok "seed: the root-owned copy differs from the commit before the refresh"
unset out; rc=999   # a skipped invocation must not leave a stale success behind
out="$(bash "$T/trusted/deploy/update.sh" --app-dir="$APP" --refresh-tooling --trust-commit="$SHA" 2>&1)"; rc=$?
[[ $rc -eq 0 ]] && ok "update.sh --refresh-tooling --trust-commit succeeds from the root-owned copy" || bad "refresh rc=$rc: $out"
cmp -s "$T/trusted/deploy/lib/backup_extras.sh" "$T/committed_extras.sh" && [[ ! -e "$T/trusted/deploy/evil.sh" ]] && ok "root-owned copy holds the committed deploy/, not the web-writable tree" || bad "copy was taken from the tree"
out="$(bash "$T/trusted/deploy/update.sh" --app-dir="$APP" --refresh-tooling 2>&1)"; rc=$?; [[ $rc -ne 0 && "$out" == *"--trust-commit"* ]] && ok "--refresh-tooling without a commit refuses" || bad "refresh without commit: rc=$rc $out"
out="$(bash "$T/trusted/deploy/update.sh" --app-dir="$APP" --refresh-tooling --trust-commit="${SHA:0:12}" 2>&1)"; rc=$?; [[ $rc -ne 0 ]] && ok "abbreviated commit refused by update.sh" || bad "abbrev accepted"
# 5. without --trust-commit: no copy, stale warning with the checkout's commit
cp "$T/trusted/deploy/update.sh" "$T/trusted/deploy/update_fn.sh"; sed -i '$d' "$T/trusted/deploy/update_fn.sh"
before="$(find "$T/trusted/deploy" -type f -exec sha256sum {} + | sha256sum)"
out="$(bash -c "source '$T/trusted/deploy/update_fn.sh'; OWNER=''; refresh_trusted_copy" 2>&1)"; rc=$?
after="$(find "$T/trusted/deploy" -type f -exec sha256sum {} + | sha256sum)"
[[ $rc -eq 0 && "$out" == *"was NOT refreshed"* && "$out" == *"--refresh-tooling --trust-commit="* && "$before" == "$after" ]] && ok "without --trust-commit nothing is copied; the operator is told how to refresh" || bad "no-flag path: $out"
# 6. root from the web-writable tree: refused before any library is sourced
echo "touch $MARK" > "$T/app/deploy/lib/common.sh.tmp"; { echo "touch $MARK"; cat "$APP/deploy/lib/common.sh"; } > "$T/app/deploy/lib/common.sh.new"; mv "$T/app/deploy/lib/common.sh.new" "$APP/deploy/lib/common.sh"; rm -f "$MARK"
out="$(bash "$APP/deploy/update.sh" --app-dir="$APP" --no-backup-confirmed 2>&1)"; rc=$?
[[ $rc -ne 0 && "$out" == *"must be run from the root-owned copy"* ]] && ok "root run from the app tree refused, with the right command" || bad "app-tree run: rc=$rc $out"
[[ ! -e "$MARK" ]] && ok "the app tree's common.sh was never sourced" || bad "app-tree library executed as root"
grep -q "update: update.sh must be run" "$T/logger.out" && ok "refusal logged to syslog" || bad "not logged"
# 7. the installer sources its OWN library, not the source tree's
mkdir -p "$T/src2/lib" "$T/own"; cp -r "$ROOT/deploy/." "$T/own/"; rm -rf "$T/own/stress"
printf 'touch %s\n' "$MARK" > "$T/src2/lib/common.sh"; cp "$ROOT/deploy/install-trusted-tooling.sh" "$T/src2/"
rm -f "$MARK"; RIVETIT_TRUST_UID="$(id -u)" bash "$T/own/install-trusted-tooling.sh" --src="$T/src2" --dest="$T/dest7" >/dev/null 2>&1
[[ ! -e "$MARK" ]] && ok "install-trusted-tooling.sh does not source \${SRC}/lib/common.sh" || bad "installer sourced the source tree's library"
exit $fail
