#!/usr/bin/env bash
# IT-RT17 (lane B): (1) backup.sh --result-file is never written THROUGH a planted symlink (victim untouched) and a directory there is only a warning;
# (2) retention removes <archive>.passphrase sidecars with their archive (and orphans) but keeps the one of a kept archive.
# BEFORE: RIVETIT_RT17_BEFORE=1 uses the 4ec67ecea scripts. No database, no root.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
. "$ROOT/tests/support/test_env.sh"   # RR4-9: the isolation env (tests/redis_isolation_scan.php enforces it for every test that runs php)
W="$(mktemp -d /tmp/rt17m.XXXXXX)"; trap 'rm -rf "$W"' EXIT; trap 'exit 143' INT TERM HUP
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
command -v php >/dev/null || { echo "SKIP: needs php"; exit 77; }
[[ "$(id -u)" != 0 ]] || { echo "SKIP: unprivileged user only"; exit 77; }
BEF="${RIVETIT_RT17_BEFORE:-0}"; src(){ if [[ "$BEF" == 1 ]]; then git -C "$ROOT" show "4ec67ecea:$1"; else cat "$ROOT/$1"; fi; }
[[ "$BEF" == 1 ]] && echo "(BEFORE: 4ec67ecea scripts)"
mkdir -p "$W/tree" "$W/app/uploads" "$W/bin" "$W/stage"; cp -a "$ROOT/deploy" "$W/tree/deploy"
for f in deploy/backup.sh deploy/lib/common.sh deploy/lib/backup_extras.sh; do src "$f" > "$W/tree/$f"; done
{ echo '#!/bin/sh'; echo "printf -- '-- stub dump\nCREATE TABLE \`t\` (\`a\` int) ENGINE=InnoDB;\nINSERT INTO \`t\` VALUES (1);\n'"; } > "$W/bin/mysqldump"; printf '#!/bin/sh\nexit 0\n' > "$W/bin/mysql"; chmod +x "$W/bin/"*
: > "$W/app/config.php"; printf 'secret-passphrase-for-test\n' > "$W/pp"; chmod 600 "$W/pp"
dorun(){ # <result-file>
  D="$W/dest"; rm -rf "$D"; mkdir -p "$D"
  ( export PATH="$W/bin:$PATH" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_STAGE_ROOT="$W/stage"
    cd "$W/tree/deploy" || exit 99; . ./backup.sh
    require_root(){ :; }; setup_logging(){ :; }; LOG_FILE=/dev/null
    read_app_config(){ DB_HOST=localhost; DB_USER=u; DB_PASS=p; DB_NAME=rt17db; SETTINGS_ENC_KEY=""; INSTALLATION_ID="x"; }
    rivetit_path_trusted(){ return 0; }; chown(){ :; }; backup_make_snapshot(){ return 1; }; backup_postgres_dump(){ return 1; }
    as_app_user(){ shift; "$@"; }; backup_write_checksum(){ :; }; backup_cleanup_checksums(){ :; }; backup_report_status(){ :; }
    OFFSITE_CONFIG="$W/nonexistent-offsite.conf"
    main --app-dir="$W/app" --passphrase-file="$W/pp" --dest="$D" --no-offsite --result-file="$1" >"$W/out.log" 2>&1; echo "RC=$?" >> "$W/out.log" ); }
printf 'VICTIM' > "$W/victim"; ln -s "$W/victim" "$W/resultlink"
dorun "$W/resultlink"
[[ "$(cat "$W/victim")" == VICTIM ]] && ok "--result-file symlink: the victim file is not overwritten" || bad "victim overwritten through the --result-file symlink: $(head -c 60 "$W/victim")"
mkdir "$W/resultdir"; dorun "$W/resultdir"; rc="$(grep -o 'RC=[0-9]*' "$W/out.log" | tail -1 | cut -d= -f2)"
[[ "$rc" == 0 ]] && ok "--result-file naming a directory: a warning only, the run still ends 0" || bad "directory result-file: rc=$rc $(tail -2 "$W/out.log" | tr '\n' ' ' | cut -c1-200)"
rm -rf "$W/rf"; dorun "$W/rf"; [[ "$(cat "$W/rf" 2>/dev/null)" == "$D"/backup-rt17db-*.tar.gz.enc ]] && ok "--result-file normal: names the published archive" || bad "normal result-file: $(cat "$W/rf" 2>/dev/null)"
# ---- (2) retention + .passphrase sidecars
CL="$W/cl.sh"; src deploy/backup.sh | awk '/^cleanup_old_backups\(\) \{/,/^}/' > "$CL"
D3="$W/dest3"; mkdir -p "$D3"
mk(){ : > "$D3/$1"; touch -d "$2 days ago" "$D3/$1"; }
mk backup-dbA-20250101T000000Z.tar.gz.enc 40; mk backup-dbA-20250102T000000Z.tar.gz.enc 30
mk backup-dbA-20250101T000000Z.tar.gz.enc.passphrase 40; mk backup-dbA-20250102T000000Z.tar.gz.enc.passphrase 30; mk backup-dbZ-20240101T000000Z.tar.gz.enc.passphrase 400
( set +e; DEST="$D3"; RETENTION_DAYS=14; info(){ :; }; warn(){ :; }; rivetit_stage_root(){ echo "$W/stage"; }; . "$W/tree/deploy/lib/common.sh" 2>/dev/null; . "$CL"; cleanup_old_backups ) >/dev/null 2>&1
left="$(ls "$D3" | tr '\n' ' ')"
[[ "$left" == *dbA-20250102T000000Z.tar.gz.enc.passphrase* && "$left" != *dbA-20250101T000000Z.tar.gz.enc.passphrase* && "$left" != *dbZ-* ]] && ok "retention: the sidecar of the aged archive and an orphan are gone, the kept archive keeps its passphrase ($left)" || bad "sidecars: $left"
exit $fail
