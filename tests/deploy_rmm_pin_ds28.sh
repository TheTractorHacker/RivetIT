#!/usr/bin/env bash
# IT-DS-28 residual a: the vendor RMM PostgreSQL scripts are hash-pinned. Real installer + real rivetit_rmm_script, temp dirs, non-root test hooks.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"; D="$ROOT/deploy"; umask 022
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; chmod 755 "$T"
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
export RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" RIVETIT_REFUSAL_LOG="$T/refusal.log"
mkdir -p "$T/src/deploy/lib" "$T/src/vendor/rivet/rivet-core/scripts" "$T/pristine"
echo '#!/bin/bash' > "$T/src/deploy/backup.sh"; echo '<?php' > "$T/src/deploy/lib/x.php"; cp "$D/lib/common.sh" "$T/src/deploy/lib/common.sh"
V="$T/src/vendor/rivet/rivet-core/scripts"
for n in backup restore; do printf '#!/bin/bash\necho PRISTINE-%s\n' "$n" > "$T/pristine/rmm-postgres-$n.sh"; chmod 755 "$T/pristine/rmm-postgres-$n.sh"; done
cp "$T/pristine"/* "$V"/
hb="$(sha256sum < "$T/pristine/rmm-postgres-backup.sh" | cut -d' ' -f1)"; hr="$(sha256sum < "$T/pristine/rmm-postgres-restore.sh" | cut -d' ' -f1)"
inst(){ bash "$D/install-trusted-tooling.sh" --src="$T/src/deploy" "$@" 2>&1; }
rmmrun(){ bash -c 'source "'"$D"'/lib/common.sh"; SCRIPT_DIR="'"$1"'/deploy"; APP_DIR="'"$T"'/src"; p="$(rivetit_rmm_script '"$2"')" && "$p"' 2>&1; }
# 1. no pin: nothing installed, loud
o="$(inst --dest="$T/d0")"; [[ ! -e "$T/d0/rmm" && "$o" == *"NOT installed"* ]] && ok "no trusted pin: vendor scripts are not installed (loud warning)" || bad "no pin: $o"
# 2. pins match -> installed with manifest
o="$(inst --dest="$T/d1" --rmm-sha256-backup="$hb" --rmm-sha256-restore="$hr")"
[[ -f "$T/d1/rmm/MANIFEST.sha256" && "$(rmmrun "$T/d1" rmm-postgres-backup.sh)" == PRISTINE-backup ]] && ok "matching pins: installed, manifest written, hash verified at run time" || bad "pins match: $o"
# 3. vendor tree modified before install: pins refuse
printf '#!/bin/bash\ntouch %s/EVIL\n' "$T" > "$V/rmm-postgres-backup.sh"
o="$(inst --dest="$T/d2" --rmm-sha256-backup="$hb" --rmm-sha256-restore="$hr")"; rc=$?
[[ $rc -ne 0 && ! -e "$T/d2/rmm" && "$o" == *"do not match the pinned sha256"* ]] && ok "tampered vendor script vs pin: install refused, nothing copied" || bad "tampered install: rc=$rc $o"
# 4. trusted dir source: copies pristine, ignoring the tampered vendor copy
chmod 755 "$T/pristine"; o="$(inst --dest="$T/d3" --rmm-trusted-dir="$T/pristine")"
[[ "$(rmmrun "$T/d3" rmm-postgres-backup.sh)" == PRISTINE-backup && ! -e "$T/EVIL" ]] && ok "--rmm-trusted-dir: installs the pristine copy, not the app's" || bad "trusted dir: $o"
o="$(inst --dest="$T/d3b" --rmm-trusted-dir="$T/src/vendor/rivet/rivet-core/scripts")"; [[ ! -e "$T/d3b/rmm" && "$o" == *"inside the application tree"* ]] && ok "trusted dir inside the app tree refused" || bad "trusted dir in app: $o"
# 5. from an operator-typed commit (local repo served for an allow-listed URL via the non-root test hook)
G="$T/g"; mkdir -p "$G/scripts"; cp "$T/pristine"/* "$G/scripts/"; ( cd "$G" && git init -q && git add . && git -c user.email=a@b -c user.name=t commit -qm i ) ; ref="$(git -C "$G" rev-parse HEAD)"
U="https://rmm-test.example/rivet-core"; echo "$U" > "$T/allow"; chmod 644 "$T/allow"
hook=(RIVETIT_RMM_URL_ALLOWLIST="$T/allow" RIVETIT_RMM_TEST_REPO="file://$G")
# composer.lock is hostile (url + ref): it must be ignored entirely
printf '{"packages":[{"name":"rivet/rivet-core","source":{"type":"git","url":"file://%s","reference":"%s"}}]}' "$T/evilrepo" "1111111111111111111111111111111111111111" > "$T/src/composer.lock"
o="$(env "${hook[@]}" bash "$D/install-trusted-tooling.sh" --src="$T/src/deploy" --dest="$T/d4" --rmm-from-ref="$ref" --rmm-git-url="$U" --yes 2>&1)"
[[ "$(rmmrun "$T/d4" rmm-postgres-restore.sh)" == PRISTINE-restore && "$o" == *"Hint: composer.lock"* ]] && ok "--rmm-from-ref: typed commit fetched and hashed outside the web tree; hostile composer.lock only shown as a hint" || bad "from ref: $o"
o="$(inst --dest="$T/d4b" --rmm-from-ref="$ref" --rmm-git-url="file://$G" --yes)"; [[ ! -e "$T/d4b/rmm" && "$o" == *"plain https"* ]] && ok "file:/// URL refused" || bad "file url: $o"
o="$(inst --dest="$T/d4c" --rmm-from-ref="$ref" --rmm-git-url="https://evil.example/x" --yes)"; [[ ! -e "$T/d4c/rmm" && "$o" == *"not the built-in upstream"* ]] && ok "URL not on the allow-list refused" || bad "evil url: $o"
o="$(env "${hook[@]}" bash "$D/install-trusted-tooling.sh" --src="$T/src/deploy" --dest="$T/d5" --rmm-from-ref=0000000000000000000000000000000000000000 --rmm-git-url="$U" --yes 2>&1)"; [[ ! -e "$T/d5/rmm" && "$o" == *"could not fetch"* ]] && ok "wrong ref: nothing installed" || bad "wrong ref: $o"
o="$(inst --dest="$T/d5b" --rmm-from-ref=abc --yes)"; [[ ! -e "$T/d5b/rmm" && "$o" == *"40-hex"* ]] && ok "short ref refused" || bad "short ref: $o"
chmod 666 "$T/allow"; o="$(env "${hook[@]}" bash "$D/install-trusted-tooling.sh" --src="$T/src/deploy" --dest="$T/d5c" --rmm-from-ref="$ref" --rmm-git-url="$U" --yes 2>&1)"; chmod 644 "$T/allow"
[[ ! -e "$T/d5c/rmm" && "$o" == *"not listed in the root-owned"* ]] && ok "writable allow-list file ignored" || bad "writable allowlist: $o"
o="$(RIVETIT_RMM_TEST_REPO="file://$G" RIVETIT_RMM_URL_ALLOWLIST="$T/allow" bash -c 'unset RIVETIT_TRUST_TEST_NONROOT; bash "'"$D"'/install-trusted-tooling.sh" --src="'"$T"'/src/deploy" --dest="'"$T"'/d5d" --rmm-from-ref='"$ref"' --rmm-git-url="'"$U"'" --yes' 2>&1)"
[[ ! -e "$T/d5d/rmm" ]] && ok "test hooks do nothing without the test-mode switch (and non-root)" || bad "hook active in production mode: $o"
# 6. re-run without pins keeps a verifying install; run-time tamper (even by an owner of the dir) is refused loudly
o="$(inst --dest="$T/d1")"; [[ "$o" == *"Kept the existing hash-pinned"* ]] && ok "re-run without pins keeps the verified copy" || bad "keep: $o"
chmod u+w "$T/d1/rmm/rmm-postgres-backup.sh"; printf '#!/bin/bash\ntouch %s/EVIL2\n' "$T" > "$T/d1/rmm/rmm-postgres-backup.sh"
o="$(rmmrun "$T/d1" rmm-postgres-backup.sh)"; [[ "$o" == *"does not match the pinned"* && ! -e "$T/EVIL2" ]] && ok "modified copy: refused before execution, loud" || bad "runtime tamper: $o"
grep -q 'REFUSED' "$T/refusal.log" && ok "...and recorded in the refusal log" || bad "no refusal log"
chmod u+w "$T/d1/rmm/MANIFEST.sha256"; rm "$T/d1/rmm/MANIFEST.sha256"; o="$(rmmrun "$T/d1" rmm-postgres-backup.sh)"; [[ "$o" == *"Refusing to run"* && ! -e "$T/EVIL2" ]] && ok "missing manifest: refused" || bad "no manifest: $o"
for f in "$D"/install-trusted-tooling.sh "$D"/lib/common.sh; do bash -n "$f" || bad "bash -n $f"; done
exit $fail
