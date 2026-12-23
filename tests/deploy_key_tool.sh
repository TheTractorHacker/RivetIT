#!/usr/bin/env bash
# deploy/keys.sh without root, with a stand-in for the app's answer (deploy/lib/key_check.php): what the tool writes, keeps and puts back.
# The real thing, as root against a real app, is proven separately.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1
[[ "${EUID}" -ne 0 ]] || { echo "SKIP: not as root"; exit 77; }
T="$(mktemp -d)"; trap 'rm -rf "${T:?}"' EXIT
fail=0
ok()  { echo "PASS  $1"; }
bad() { echo "FAIL  $1"; sed 's/^/      /' "$T/out" | tail -n 6; fail=1; }
mkdir -p "$T/app" "$T/bin" "$T/kf" "$T/bak"; : > "$T/app/config.php"
# the stand-in: opens two secrets; files in $T change its answer
cat > "$T/bin/php" <<FAKE
#!/usr/bin/env bash
copy="\${3:-}"
if [[ "\$1" == -* ]]; then exit 9; fi
if [[ "\$1" == */key_probe.php ]]; then
    key="\$(cat)"
    if [[ -f "$T/untried" ]]; then echo "TRIED 0 OPENED 0"; elif [[ "\${key}" == "\$(cat "$T/right" 2>/dev/null)" ]]; then echo "TRIED 3 OPENED 3"; else echo "TRIED 3 OPENED 0"; fi
    exit 0
fi
[[ ! -f "$T/slow" ]] || sleep 5
[[ ! -f "$T/dead" ]] || exit 3
[[ ! -f "$T/slowcopy" || -z "\${copy}" ]] || sleep 5
echo "PATH $T/kf/keys.json"
if [[ -f "$T/kf/keys.json" || -n "\${copy}" ]]; then echo "SOURCE file"; echo "SEAL ok"; else echo "SOURCE legacy"; echo "SEAL ok"; fi
echo "OPEN settings.a 111111111111 legacy:ENC2"
if [[ -f "$T/lose" ]] && ! cmp -s "$T/kf/keys.json" "$T/before.json"; then :; else echo "OPEN settings.b 222222222222 legacy:ENC2"; fi
[[ ! -f "$T/uses" ]] || echo "USE \$(cat "$T/uses") 3 settings.a"
[[ -n "\${copy}" ]] || echo "LEGACY \$(printf '%s' "\$(printf 'ab%.0s' {1..4})0123456789abcdef0123456789abcdef0123456789abcdef01234567" | base64 -w0)"
[[ -f "$T/novault" ]] || echo "VAULT \$(cat "$T/vault" 2>/dev/null || echo -)"
if [[ -f "$T/breakrestore" ]] && ! cmp -s "$T/kf/keys.json" "$T/before.json"; then chmod 500 "$T/kf"; exit 3; fi
echo DONE
FAKE
chmod +x "$T/bin/php"
keys() { PATH="$T/bin:$PATH" RIVETIT_KEYS_TEST=1 bash deploy/keys.sh --app-dir="$T/app" --keyfile="$T/kf/keys.json" --backup-dir="$T/bak" "$@" >"$T/out" 2>&1; }
kids() { python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(" ".join(sorted(d["keys"])), d["active"])' "$T/kf/keys.json"; }
entry() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["keys"][sys.argv[2]])' "$T/kf/keys.json" "$1"; }
hex() { python3 -c 'import json,sys; print("\n".join(e["key"] for e in json.load(open(sys.argv[1]))["keys"].values()))' "$T/kf/keys.json"; }

keys generate && [[ "$(kids)" == "k1 k1" && "$(stat -c %a "$T/kf/keys.json")" == 640 ]] && ok "generate: k1 from the config.php key, mode 640" || bad "generate"
grep -q "SAVE A COPY OF $T/kf/keys.json OFF THIS SERVER" "$T/out" && ok "it says to save the file off the server" || bad "no save text"
! grep -qFf <(hex) "$T/out" && ok "no key in the output" || bad "a key is printed"
keys generate; [[ $? -ne 0 ]] && ok "generate never replaces a file" || bad "generate replaced"
k1="$(entry k1)"; cp "$T/kf/keys.json" "$T/before.json"
keys add-key && [[ "$(entry k1)" == "$k1" && "$(kids)" != "k1 k1" ]] && ok "add-key: k1 unchanged, the new key is active" || bad "add-key"
new="$(kids | awk '{print $NF}')"
b="$(ls "$T/bak"/*/keys-*.json | tail -n1)"; cmp -s "$b" "$T/before.json" && [[ "$(stat -c %a "$b")" == 600 ]] && grep -q "$b" "$T/out" && ok "the file as it was is kept (600) and its path shown" || bad "copy"
! grep -qFf <(hex) "$T/out" && ok "no key in the output of add-key" || bad "a key is printed"
cp "$T/kf/keys.json" "$T/before.json"
unchanged() { cmp -s "$T/kf/keys.json" "$T/before.json" && ! ls -a "$T/kf" | grep -q '^\.keys\.[A-Za-z0-9_]\{6,\}$' && [[ -z "$(ls -d "${TMPDIR:-/tmp}"/rivetit-keycheck-* 2>/dev/null)" ]]; }
: > "$T/lose"; keys add-key; rc=$?; rm "$T/lose"; [[ $rc -ne 0 ]] && grep -q "previous state was put back" "$T/out" && unchanged && ok "a secret that no longer opens puts the old file back" || bad "no rollback"
: > "$T/dead"; keys add-key; rc=$?; rm "$T/dead"; [[ $rc -ne 0 ]] && unchanged && ok "the app cannot be asked: nothing changes" || bad "dead app"
( ulimit -f 0; keys add-key ); rc=$?; [[ $rc -ne 0 ]] && unchanged && ok "no space to write: the old file stays" || bad "full disk"
: > "$T/slow"; keys add-key & first=$!; timeout 1 tail -f /dev/null; keys add-key; rc=$?; grep -q "Another key change is running" "$T/out" && ok "a second run is turned away" || bad "two runs rc=$rc"
pkill -TERM -f "keys_tool.py --app-dir=$T/app" ; wait $first 2>/dev/null; rm "$T/slow"; unchanged && ok "stopped half way: the old file stays" || bad "abort"
cp "$T/kf/keys.json" "$T/before.json"
: > "$T/slowcopy"; keys add-key & first=$!; for _ in $(seq 100); do cmp -s "$T/kf/keys.json" "$T/before.json" || break; timeout 0.1 tail -f /dev/null; done
! cmp -s "$T/kf/keys.json" "$T/before.json"; wrote=$?; pkill -TERM -f "keys_tool.py --app-dir=$T/app"; wait $first 2>/dev/null; rm "$T/slowcopy"
[[ $wrote -eq 0 ]] && unchanged && ok "stopped after the write: the old file is put back" || bad "abort after write (wrote=$wrote)"
keys status && grep -q ACTIVE "$T/out" && ! grep -qFf <(hex) "$T/out" && ok "status shows the keys by id only" || bad "status"
keys retire "$new"; [[ $? -ne 0 ]] && unchanged && ok "the active key cannot be retired" || bad "retired active"
echo k1 > "$T/uses"; keys retire k1; rc=$?; [[ $rc -ne 0 ]] && grep -q "still use key \"k1\" (settings.a: 3)" "$T/out" && unchanged && ok "a key in use cannot be retired" || bad "retired a used key"; rm "$T/uses"
keys set-active k1 && { echo wrong | keys retire "$new"; [[ $? -ne 0 ]] && grep -q "Not confirmed" "$T/out" && ok "retire wants the key id typed" || bad "no confirmation"; }
echo "$new" > "$T/vault"; echo "$new" | keys retire "$new" --force; rc=$?; rm "$T/vault"; [[ $rc -ne 0 ]] && grep -q "vault" "$T/out" && ok "the key under the vault data key stays, also with --force" || bad "vault retire rc=$rc"
: > "$T/novault"; echo "$new" | keys retire "$new"; rc=$?; rm "$T/novault"; [[ $rc -ne 0 ]] && ok "no answer about the vault: nothing is retired" || bad "novault"
echo "$new" | keys retire "$new" && [[ "$(kids)" == "k1 k1" && "$(entry k1)" == "$k1" ]] && ok "set-active and retire change only what was asked" || bad "set-active/retire"
for i in 1 2 3 4 5 6 7; do keys add-key; done; own="$(dirname "$b")"; n="$(ls "$own"/keys-*.json | wc -l)"; [[ "$n" -eq 6 && "$(cat "$own/key-file-path.txt")" == "$T/kf/keys.json" ]] && grep -l "\"$new\"" "$own"/*.json >/dev/null && ok "the newest 5 copies, and the newest one with the removed key" || bad "copies: $n"
cp "$T/kf/keys.json" "$T/before.json"; : > "$T/breakrestore"; keys add-key; rc=$?; rm "$T/breakrestore"; chmod 700 "$T/kf"
[[ $rc -ne 0 ]] && grep -q "could not be put back" "$T/out" && grep -q "Copy $own/keys-" "$T/out" && ok "a failed put-back says so and names the copy" || bad "failed put-back rc=$rc"
printf '{"version":1,"active":"x","keys":{"x":"%064d"}}' 0 > "$T/kf/keys.json"; cp "$T/kf/keys.json" "$T/before.json"
keys add-key; [[ $? -ne 0 ]] && unchanged && ok "an unusable key file is refused" || bad "bad file accepted"
# two key files on one server, both with a key called k1: each has its own copies, and one never prunes the other's
mkdir -p "$T/two"; rm -f "$T/kf/keys.json"; rm -rf "$T/bak"; mkdir "$T/bak"
printf '{"version":1,"active":"k1","keys":{"k1":{"key":"%s"}}}' "$(openssl rand -hex 32)" > "$T/two/keys.json"; echo '{"keys":{"k1":{"key":"old"}}}' > "$T/bak/keys-00000000-old.json"
two() { PATH="$T/bin:$PATH" RIVETIT_KEYS_TEST=1 bash deploy/keys.sh --app-dir="$T/app" --keyfile="$T/two/keys.json" --backup-dir="$T/bak" "$@" >"$T/out" 2>&1; }
keys generate; a1="$(entry k1)"; keys add-key; n2="$(kids | awk '{print $NF}')"; keys set-active "$n2"; echo k1 | keys retire k1
for i in 1 2 3 4 5 6 7; do two add-key; done
held=0; for f in "$T/bak"/*/keys-*.json; do python3 -c 'import json,sys; sys.exit(0 if str(json.load(open(sys.argv[1]))["keys"].get("k1"))==sys.argv[2] else 1)' "$f" "$a1" && held=1; done
[[ $held -eq 1 && "$(ls -d "$T/bak"/*/ | wc -l)" -eq 2 && -f "$T/bak/keys-00000000-old.json" ]] && ok "changes to a second key file leave the first one's retired k1; copies from the shared folder stay" || bad "two key files held=$held"
# the same id with another key counts as another key: the copy with the earlier k1 stays
own_k1() { python3 -c 'import json,secrets,sys; k=secrets.token_hex(32); json.dump({"version":1,"active":"k1","keys":{"k1":{"key":k}}},open(sys.argv[1],"w")); print(k)' "$T/two/keys.json"; }
first_k1="$(own_k1)"; two add-key; own_k1 >/dev/null; for i in 1 2 3 4 5 6 7; do two add-key; printf '{"version":1,"active":"k1","keys":{"k1":%s}}' "$(python3 -c 'import json,sys; print(json.dumps(json.load(open(sys.argv[1]))["keys"]["k1"]))' "$T/two/keys.json")" > "$T/two/keys.json"; done
d2="$(dirname "$(grep -l "$T/two/keys.json" "$T/bak"/*/key-file-path.txt)")"; grep -lF "$first_k1" "$d2"/keys-*.json >/dev/null && ok "pruning compares id and key" || bad "prune by id"
# restore-key: a removed key comes back from an older copy, once it has shown that it is the right one
rk="$T/rk"; mkdir -p "$rk"; printf '{"version":1,"active":"k2","keys":{"k2":{"key":"%s"}}}' "$(openssl rand -hex 32)" > "$T/kf/keys.json"; cp "$T/kf/keys.json" "$T/before.json"
good="$(openssl rand -hex 32)"; echo "$good" > "$T/right"; k2="$(entry k2)"
printf '{"keys":{"k1":{"key":"%s"}}}' "$good" > "$rk/good.json"; printf '{"keys":{"k1":{"key":"%s"}}}' "$(openssl rand -hex 32)" > "$rk/bad.json"
keys restore-key k1 --from="$rk/bad.json"; [[ $? -ne 0 ]] && grep -q "This is not the key" "$T/out" && unchanged && ok "restore-key: a wrong key under the right id is refused" || bad "wrong key"
keys restore-key k9 --from="$rk/good.json"; [[ $? -ne 0 ]] && unchanged && ok "restore-key: an id the copy does not hold" || bad "absent id"
: > "$T/untried"; keys restore-key k1 --from="$rk/good.json"; rc=$?; [[ $rc -ne 0 ]] && grep -q "fingerprint" "$T/out" && unchanged && ok "restore-key: an id no value uses needs its fingerprint" || bad "untried"
keys restore-key k1 --from="$rk/good.json" --fingerprint=0000000000000000; [[ $? -ne 0 ]] && unchanged && ok "restore-key: a wrong fingerprint is refused" || bad "wrong fingerprint"
rm "$T/untried"
keys restore-key k1 --from="$rk/good.json" && [[ "$(kids)" == "k1 k2 k2" && "$(entry k2)" == "$k2" ]] && grep -q "opened 3 of 3" "$T/out" && ! grep -qF "$good" "$T/out" && ok "restore-key: the key is back, the active key stays, no key printed" || bad "restore"
n="$(find "$T/bak" -name 'keys-*.json' | wc -l)"; keys restore-key k1 --from="$rk/good.json" && grep -q "Nothing to do" "$T/out" && [[ "$(find "$T/bak" -name 'keys-*.json' | wc -l)" == "$n" ]] && ok "restore-key: a second run has nothing to do" || bad "second run"
printf '{"version":1,"active":"k1","keys":{"k2":%s}}' "$(python3 -c 'import json,sys; print(json.dumps(json.load(open(sys.argv[1]))["keys"]["k2"]))' "$T/kf/keys.json")" > "$T/kf/keys.json"
keys restore-key k1 --from="$rk/good.json" && [[ "$(kids)" == "k1 k2 k1" ]] && ok "restore-key: also when the missing key is the active one" || bad "restore active"
rm "$T/right"
# text in the key file never reaches the terminal as it is
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); d["keys"]["k1"]["created"]="\x1b]0;x\x07"; json.dump(d,open(sys.argv[1],"w"))' "$T/two/keys.json"
two status && ! grep -q $'\x1b' "$T/out" && grep -q "created unknown" "$T/out" && ok "a created text that is no date is not printed" || bad "created"
# a pipe in the lock's place does not make the tool wait
rm "$T/two/.keys.lock"; mkfifo "$T/two/.keys.lock"; PATH="$T/bin:$PATH" RIVETIT_KEYS_TEST=1 timeout 20 bash deploy/keys.sh --app-dir="$T/app" --keyfile="$T/two/keys.json" --backup-dir="$T/bak" add-key >"$T/out" 2>&1; rc=$?; rm "$T/two/.keys.lock"
[[ $rc -ne 0 && $rc -ne 124 ]] && grep -q "lock" "$T/out" && ok "a pipe as lock file is refused at once" || bad "fifo lock rc=$rc"
# secure-folder: a folder without a valid key file is not taken over
mkdir -p "$T/empty"; chmod 700 "$T/empty"; PATH="$T/bin:$PATH" RIVETIT_KEYS_TEST=1 bash deploy/keys.sh --app-dir="$T/app" --keyfile="$T/empty/keys.json" --backup-dir="$T/bak" secure-folder >"$T/out" 2>&1; rc=$?
[[ $rc -ne 0 && "$(stat -c %a "$T/empty")" == 700 ]] && ok "secure-folder wants a key file" || bad "empty folder rc=$rc"
echo nonsense > "$T/empty/keys.json"; PATH="$T/bin:$PATH" RIVETIT_KEYS_TEST=1 bash deploy/keys.sh --app-dir="$T/app" --keyfile="$T/empty/keys.json" --backup-dir="$T/bak" secure-folder >"$T/out" 2>&1; rc=$?
[[ $rc -ne 0 && "$(stat -c %a "$T/empty")" == 700 ]] && ok "secure-folder wants a valid key file" || bad "invalid file rc=$rc"
# secure-folder: the key file is written anew; nothing else that has a name there is changed or followed
mkdir -p "$T/sf"; skf="$T/sf/keys.json"
sf() { PATH="$T/bin:$PATH" RIVETIT_KEYS_TEST=1 bash deploy/keys.sh --app-dir="$T/app" --keyfile="$skf" --backup-dir="$T/bak" secure-folder >"$T/out" 2>&1; }
python3 -c 'import json,secrets,sys; json.dump({"version":1,"active":"k1","keys":{"k1":{"key":secrets.token_hex(32)}}},open(sys.argv[1],"w"))' "$skf"
cp "$skf" "$T/sf.before"; chmod 666 "$skf"; chmod 777 "$T/sf"; ino="$(stat -c %i "$skf")"
sf && [[ "$(stat -c %a "$T/sf") $(stat -c %a "$skf")" == "755 640" && "$(stat -c %i "$skf")" != "$ino" ]] && cmp -s "$skf" "$T/sf.before" && ok "secure-folder: folder 755, a new file 640 with the same keys" || bad "secure-folder"
echo precious > "$T/target"; chmod 600 "$T/target"; rm "$skf"; ln -s "$T/target" "$skf"; sf; rc=$?
[[ $rc -ne 0 && -L "$skf" && "$(stat -c %a "$T/target") $(cat "$T/target")" == "600 precious" ]] && ok "a link in the key file's place is not followed" || bad "link rc=$rc"
rm "$skf"; cp "$T/sf.before" "$T/target"; ln "$T/target" "$skf"; sf; rc=$?
[[ $rc -ne 0 && "$(stat -c '%a %h' "$T/target")" == "600 2" ]] && ok "a second name of another file is left alone" || bad "hard link rc=$rc"
rm "$skf" "$T/sf/.keys.lock"; cp "$T/sf.before" "$skf"; ln -s "$T/target" "$T/sf/.keys.lock"; sf && [[ ! -L "$T/sf/.keys.lock" && "$(stat -c %a "$T/target")" == 600 ]] && ok "a planted lock name is replaced, not followed" || bad "lock name"
exit $fail
