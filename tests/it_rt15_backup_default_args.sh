#!/usr/bin/env bash
# IT-RT15: backup.sh run with DEFAULT arguments (no --no-offsite, no off-site config) must dump and exit 0. BEFORE (RIVETIT_RT15_BEFORE=1): the 7a4c2fd03 backup.sh, whose
# validate_args ended in a false '[[ ]] && ...' and (under set -e) ended every default run before anything was dumped. Stubs for mysqldump/mysql/chown/root; no database.
# Also: no deploy/ or scripts/ shell file may end a function or a script with a bare '[ ] && x' / '$VAR && x' list (the same trap).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"   # RR4-9: never reach the live Redis from a child (the isolation scan requires it)
W="$(mktemp -d /tmp/rt15d.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
command -v php >/dev/null || { echo "SKIP: needs php"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
mkdir -p "$W/tree" "$W/app/uploads" "$W/bin" "$W/stage" "$W/dest"
cp -a "$ROOT/deploy" "$W/tree/deploy"
if [[ "${RIVETIT_RT15_BEFORE:-0}" == 1 ]]; then git -C "$ROOT" show 7a4c2fd03:deploy/backup.sh > "$W/tree/deploy/backup.sh"; echo "(BEFORE: 7a4c2fd03 backup.sh)"; fi
: > "$W/app/config.php"; printf 'secret-passphrase-for-test\n' > "$W/pp"; chmod 600 "$W/pp"
cat > "$W/bin/mysqldump" <<'S'
#!/bin/sh
printf -- '-- stub dump\nCREATE TABLE `t` (`a` int) ENGINE=InnoDB;\nINSERT INTO `t` VALUES (1);\n'
S
printf '#!/bin/sh\nexit 0\n' > "$W/bin/mysql"; chmod +x "$W/bin/mysqldump" "$W/bin/mysql"
run(){ # exit status of main with default args
  ( export PATH="$W/bin:$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"
    cd "$W/tree/deploy" || exit 99
    # shellcheck disable=SC1091
    . ./backup.sh
    require_root(){ :; }; setup_logging(){ :; }; LOG_FILE=/dev/null
    read_app_config(){ DB_HOST=localhost; DB_USER=u; DB_PASS=p; DB_NAME=rt15db; SETTINGS_ENC_KEY=""; INSTALLATION_ID="x"; }
    rivetit_path_trusted(){ return 0; }; chown(){ :; }
    backup_make_snapshot(){ return 1; }; backup_postgres_dump(){ return 1; }
    as_app_user(){ shift; "$@"; }
    backup_write_checksum(){ :; }; backup_cleanup_checksums(){ :; }; backup_report_status(){ :; }
    OFFSITE_CONFIG="$W/nonexistent-offsite.conf"
    main --app-dir="$W/app" --passphrase-file="$W/pp" --dest="$W/dest" >"$W/out.log" 2>&1
    echo "RC=$?" >> "$W/out.log" )
}
run
rc="$(grep -o 'RC=[0-9]*' "$W/out.log" | tail -1 | cut -d= -f2)"
n="$(find "$W/dest" -maxdepth 1 -name 'backup-*.tar.gz.enc' | wc -l)"
if [[ "$rc" == 0 && "$n" -ge 1 ]]; then ok "default args: exit 0 and an archive exists ($n)"; else bad "default args: rc=$rc archives=$n ($(tail -3 "$W/out.log" | tr '\n' ' '))"; fi
# a refused dump writes <archive>.unrestorable: a symlink planted at that name must be replaced, never written through (victim unchanged)
cat > "$W/bin/mysqldump" <<'S'
#!/bin/sh
printf -- 'DROP DATABASE victim;\nCREATE TABLE `t` (`a` int) ENGINE=InnoDB;\n'
S
rm -rf "$W/dest"; mkdir -p "$W/dest"; printf 'VICTIM' > "$W/victim"; ln -s "$W/victim" "$W/dest/backup-rt15db-20260101T000000Z.tar.gz.enc.unrestorable"
( export PATH="$W/bin:$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"
  cd "$W/tree/deploy" || exit 99; . ./backup.sh
  require_root(){ :; }; setup_logging(){ :; }; LOG_FILE=/dev/null
  read_app_config(){ DB_HOST=localhost; DB_USER=u; DB_PASS=p; DB_NAME=rt15db; SETTINGS_ENC_KEY=""; INSTALLATION_ID="x"; }
  rivetit_path_trusted(){ return 0; }; chown(){ :; }; backup_make_snapshot(){ return 1; }; backup_postgres_dump(){ return 1; }
  as_app_user(){ shift; "$@"; }; backup_write_checksum(){ :; }; backup_cleanup_checksums(){ :; }; backup_report_status(){ :; }
  date(){ if [[ "$*" == *%Y%m%d* ]]; then echo 20260101T000000Z; else command date "$@"; fi; }
  OFFSITE_CONFIG="$W/nonexistent-offsite.conf"
  mrc=0; main --app-dir="$W/app" --passphrase-file="$W/pp" --dest="$W/dest" >"$W/out2.log" 2>&1 || mrc=$?; echo "RC=$mrc" >> "$W/out2.log" )
rc2="$(grep -o 'RC=[0-9]*' "$W/out2.log" | tail -1 | cut -d= -f2)"
m="$W/dest/backup-rt15db-20260101T000000Z.tar.gz.enc.unrestorable"
[[ "$(cat "$W/victim")" == VICTIM ]] && ok "planted symlink at the .unrestorable name: victim file unchanged" || bad "victim overwritten: $(cat "$W/victim")"
[[ "$rc2" == 5 && -f "$m" && ! -L "$m" ]] && ok "refused dump: exit 5 and a plain-file marker replaced the symlink" || bad "marker rc=$rc2 link=$([[ -L "$m" ]] && echo y || echo n) $(tail -2 "$W/out2.log" | tr '\n' ' ')"
# the static scan: a function or script whose LAST statement is a bare '&&' list returns that list's (false) status
python3 -I - "$ROOT" <<'P' || fail=1
import os,re,subprocess,sys
root=sys.argv[1]
# IT-RT17: an exported tree (tarball, CI unpack) has no git checkout: walk the directories instead of failing with a traceback
try:
    files=subprocess.check_output(['git','-C',root,'ls-files','deploy','scripts','docker'],text=True,stderr=subprocess.DEVNULL).split()
except Exception:
    files=[]
if not files:
    for d in ('deploy','scripts','docker'):
        for dp,dn,fn in os.walk(os.path.join(root,d)):
            files+=[os.path.relpath(os.path.join(dp,x),root) for x in fn]
bad=[]
for f in files:
    try: L=open(f"{root}/{f}",errors='replace').read().split('\n')
    except Exception: continue
    if not (f.endswith('.sh') or (L and L[0].startswith('#!') and 'sh' in L[0])): continue
    code=[(i,l.strip()) for i,l in enumerate(L) if l.strip() and not l.strip().startswith('#')]
    for k,(i,s) in enumerate(code):
        nxt=code[k+1][1] if k+1<len(code) else 'EOF'
        # last statement of a function / of the file
        if nxt in ('}','EOF') and re.match(r'^(\[\[.*\]\]|\[ .* \]|\$\w+)\s*&&\s',s) and not s.endswith('\\'):
            bad.append(f"{f}:{i+1}: {s[:90]}")
print("ok   no deploy/scripts/docker function or script ends in a bare '&&' list" if not bad else "FAIL trailing '&&' lists:\n  "+"\n  ".join(bad))
sys.exit(1 if bad else 0)
P
exit "$fail"
