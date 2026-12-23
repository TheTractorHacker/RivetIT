#!/usr/bin/env bash
# uploads/ can change while a restore or a backup runs (it belongs to the web server account). The real restore_uploads() of restore.sh and
# restore_admin_zip.sh and the real backup_bundle() of backup.sh, with uploads/ exchanged for a link to another folder during the run.
#   unprivileged (CI): the exchange happens before every single command, one run each; the web-account stand-in cannot write the other folder.
#   RIVETIT_DISPOSABLE=1 as root (the restore drill): the real web account, with the exchange running continuously beside the scripts.
# Run: bash tests/deploy_uploads_swap.sh
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
command -v rsync >/dev/null && command -v php >/dev/null || { echo "SKIP: needs rsync and php"; exit 77; }
real=0
if [[ "$(id -u)" == 0 ]]; then
    [[ "${RIVETIT_DISPOSABLE:-}" == 1 ]] || { echo "SKIP: as root only on a disposable machine (RIVETIT_DISPOSABLE=1)"; exit 77; }
    command -v python3 >/dev/null && command -v runuser >/dev/null && id www-data >/dev/null 2>&1 || { echo "SKIP: needs python3, runuser and www-data"; exit 77; }
    real=1
fi
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
umask 022
T="$(mktemp -d)"; chmod 755 "$T"; SW=""
trap '[[ -n "$SW" ]] && kill "$SW" 2>/dev/null; chmod -R u+w "$T" 2>/dev/null; rm -rf "$T"' EXIT
tool="$T/tool"; cp -r "${UPLOADS_SWAP_DEPLOY:-$ROOT/deploy}" "$tool"; chmod -R a+rX "$tool"; sed -i '$d' "$tool/restore_admin_zip.sh"
A="$T/app"; V="$T/other"

fresh() {   # an app with its uploads, a folder that must stay as it is, and a backup's uploads
    chmod -R u+w "$T/other" 2>/dev/null; rm -rf "$A" "$V" "$T/x" "$T/arch.tgz"
    mkdir -p "$A/uploads/clients" "$V/sub" "$T/x/uploads/clients" "$T/db"
    echo old > "$A/uploads/clients/old.txt"; echo new > "$T/x/uploads/clients/new.txt"; echo keep > "$V/keep.txt"; echo keep2 > "$V/sub/keep2.txt"; echo 'select 1;' > "$T/db/db.sql"
    if [[ $real -eq 1 ]]; then chown -R www-data:www-data "$A"; fi
}
state() { find "$V" -printf '%P %y %u %m %s\n' | sort; }

# one script, run in its own shell: $1 = restore | restore_admin_zip | backup
cat > "$T/run.sh" <<'RUN'
what="$1" T="$2" A="$2/app" V="$2/other" real="$3" AT="${4:-0}"
case "$what" in
    restore) source "$T/tool/restore.sh" ;;
    restore_admin_zip) source "$T/tool/restore_admin_zip.sh" ;;
    backup) SCRIPT_DIR="$T/tool"; source "$T/tool/lib/common.sh"; source "$T/tool/lib/backup_extras.sh" ;;
esac
set +e
APP_DIR="$A" LOG_FILE="$T/run.log" BACKUP_FILE=backup EXTRACT_DIR="$T/x" UPLOADS_EXTRACT="$T/x/uploads"
if [[ "$real" == 1 ]]; then rivetit_web_user() { echo www-data; }; else
    # the web account cannot write the other folder; this process owns it, so whatever an "as the web user" command did there is undone
    as_app_user() { shift; command rm -rf "$V.keep"; command cp -a "$V" "$V.keep"; "$@"; local r=$?; command rm -rf "$V"; command mv "$V.keep" "$V"; return $r; }
fi
go() {
    if [[ "$what" == backup ]]; then backup_bundle "$T/arch.tgz" "$A" -C "$T/db" db.sql; else
        RIVETIT_WORK_DIR="$T/work"; mkdir -p "$RIVETIT_WORK_DIR"; restore_uploads
    fi
}
if [[ "$AT" -gt 0 ]]; then
    n=0; set -o functrace
    trap 'n=$((n+1)); if [[ $n -eq $AT && ! -L "$A/uploads" ]]; then command mv "$A/uploads" "$A/uploads.real" 2>/dev/null; command ln -s "$V" "$A/uploads"; fi' DEBUG
fi
go
trap - DEBUG
echo "commands=${n:-0}"
RUN

for what in restore restore_admin_zip backup; do
    fresh; before="$(state)"; out="$(bash "$T/run.sh" $what "$T" $real 2>&1)"
    if [[ $what == backup ]]; then
        [[ "$(tar -tzf "$T/arch.tgz" 2>/dev/null)" == *uploads/clients/old.txt* ]] && ok "$what: an ordinary run works" || bad "$what: ordinary run: $out"
    else
        [[ -f "$A/uploads/clients/new.txt" && ! -e "$A/uploads/clients/old.txt" && "$(state)" == "$before" ]] && ok "$what: an ordinary run works" || bad "$what: ordinary run: $out"
    fi
    wrong=""
    if [[ $real -eq 0 ]]; then
        fresh; total=$(bash "$T/run.sh" $what "$T" 0 1000000 2>&1 | sed -n 's/^commands=//p' | tail -1); total=${total:-150}
        for ((at = 1; at <= total; at++)); do
            fresh; before="$(state)"; out="$(bash "$T/run.sh" $what "$T" 0 $at 2>&1)"
            [[ "$(state)" == "$before" ]] || wrong="the other folder changed (exchange before command $at): $(diff <(echo "$before") <(state); echo "$out" | tail -3)"
            [[ $what != backup ]] || ! tar -tzf "$T/arch.tgz" 2>/dev/null | grep keep >/dev/null || wrong="the archive holds the other folder (command $at)"
            [[ -z "$wrong" ]] || break
        done
        n_runs="$total exchange points"
    else
        for ((run = 1; run <= 40; run++)); do
            fresh; ln -s "$V" "$A/alt"; chown -h www-data:www-data "$A/alt"; before="$(state)"
            runuser -u www-data -- python3 -c '
import ctypes, sys, time
libc = ctypes.CDLL(None, use_errno=True)
a, b = (sys.argv[1] + "/uploads").encode(), (sys.argv[1] + "/alt").encode()
import os
end = time.time() + 30
while time.time() < end and not os.path.exists(sys.argv[2]):
    libc.renameat2(-100, a, -100, b, 2)   # RENAME_EXCHANGE
    time.sleep((int(time.time() * 1e6) % 7) / 20000)
' "$A" "$T/stop" & SW=$!
            out="$(bash "$T/run.sh" $what "$T" 1 2>&1)"
            : > "$T/stop"; wait "$SW" 2>/dev/null; SW=""; rm -f "$T/stop"
            [[ "$(state)" == "$before" ]] || wrong="the other folder changed (run $run): $out"
            [[ $what != backup ]] || ! tar -tzf "$T/arch.tgz" 2>/dev/null | grep keep >/dev/null || wrong="the archive holds the other folder (run $run)"
            [[ -z "$wrong" ]] || break
        done
        n_runs="40 runs"
    fi
    [[ -z "$wrong" ]] && ok "$what: the other folder is untouched ($n_runs)" || bad "$what: ${wrong:0:70} ... $(tail -c 400 <<< "$wrong")"
done

# a linked uploads/ to begin with
for what in restore restore_admin_zip; do
    fresh; mv "$A/uploads" "$T/elsewhere.$what"; ln -s "$T/elsewhere.$what" "$A/uploads"; out="$(bash "$T/run.sh" $what "$T" $real 2>&1)"
    [[ "$out" == *"is a link"*"bind mount"* && -f "$A/uploads/clients/old.txt" && ! -e "$A/uploads/clients/new.txt" ]] && ok "$what: a linked uploads is refused and left alone" || bad "$what link: $out"
done
fresh; mv "$A/uploads" "$T/elsewhere.b"; ln -s "$T/elsewhere.b" "$A/uploads"; out="$(bash "$T/run.sh" backup "$T" $real 2>&1)"
list="$(tar -tzf "$T/arch.tgz" 2>/dev/null)"
[[ "$list" == "db.sql" && "$out" == *"NOT in this backup"*"bind mount"* ]] && ok "backup: a linked uploads is left out, with an error; the database is in the archive" || bad "backup link: $list / $out"
# files and folders of another account, deep inside uploads/ (needs root to make them)
if [[ $real -eq 1 ]]; then
    for what in restore restore_admin_zip; do
        fresh; mkdir -p "$A/uploads/clients/1/2"; chown -R www-data:www-data "$A"
        echo stale > "$A/uploads/clients/1/2/a.pdf"; printf '# own\n' > "$A/uploads/clients/1/2/.htaccess"   # root's files
        mkdir -p "$T/x/uploads/clients/1/2"; echo fresh > "$T/x/uploads/clients/1/2/a.pdf"
        out="$(bash "$T/run.sh" $what "$T" 1 2>&1)"
        [[ "$(cat "$A/uploads/clients/1/2/a.pdf" 2>/dev/null)" == fresh && "$(stat -c %U "$A/uploads/clients/1/2/a.pdf")" == www-data && -f "$A/uploads/index.php" ]] \
            && ok "$what: a file of another account, deep inside, is replaced" || bad "$what foreign file: $out"
        fresh; mkdir -p "$A/uploads/clients/1"; chown -R www-data:www-data "$A"; mkdir "$A/uploads/clients/1/theirs"; echo x > "$A/uploads/clients/1/theirs/f"   # root's folder
        out="$(bash -c 'source "$1/restore.sh"; rivetit_web_user() { echo www-data; }; rivetit_prepare_upload_tool "$2"; echo WENT-ON' _ "$tool" "$A" 2>&1)"
        [[ "$out" == *"Nothing was changed"*"clients/1/theirs is a folder of another account"* && "$out" != *WENT-ON* && "$out" != *chown* ]] \
            && ok "$what: a folder of another account, deep inside, stops it before the database is touched" || bad "$what foreign folder: $out"
        out="$(bash "$T/run.sh" $what "$T" 1 2>&1)"
        [[ -f "$A/uploads/clients/old.txt" && -f "$A/uploads/clients/1/theirs/f" && ! -e "$A/uploads/clients/new.txt" ]] && ok "$what: ...and nothing in uploads changes" || bad "$what folder: $out"
        fresh; echo x > "$A/uploads/clients/fixed.pdf"; chown -R www-data:www-data "$A"
        if chattr +i "$A/uploads/clients/fixed.pdf" 2>/dev/null; then
            out="$(bash "$T/run.sh" $what "$T" 1 2>&1)"
            [[ "$out" == *"fixed.pdf is marked immutable"* && -f "$A/uploads/clients/old.txt" && ! -e "$A/uploads/clients/new.txt" ]] \
                && ok "$what: an immutable file stops it before anything changes" || bad "$what immutable: $out"
            chattr -i "$A/uploads/clients/fixed.pdf"
        else
            echo "note $what: this filesystem cannot mark a file immutable; not tried"
        fi
    done
fi
exit $fail
