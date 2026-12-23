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
[[ ! -f "$T/slow" ]] || sleep 5
[[ ! -f "$T/dead" ]] || exit 3
[[ ! -f "$T/slowcopy" || -z "\${copy}" ]] || sleep 5
echo "PATH $T/kf/keys.json"
if [[ -f "$T/kf/keys.json" || -n "\${copy}" ]]; then echo "SOURCE file"; echo "SEAL ok"; else echo "SOURCE legacy"; echo "SEAL ok"; fi
echo "OPEN settings.a 111111111111 legacy:ENC2"
if [[ -f "$T/lose" ]] && ! cmp -s "$T/kf/keys.json" "$T/before.json"; then :; else echo "OPEN settings.b 222222222222 legacy:ENC2"; fi
[[ ! -f "$T/uses" ]] || echo "USE \$(cat "$T/uses") 3"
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
b="$(ls "$T/bak"/keys-*.json | tail -n1)"; cmp -s "$b" "$T/before.json" && [[ "$(stat -c %a "$b")" == 600 ]] && grep -q "$b" "$T/out" && ok "the file as it was is kept (600) and its path shown" || bad "copy"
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
echo k1 > "$T/uses"; keys retire k1; rc=$?; [[ $rc -ne 0 ]] && grep -q "still use" "$T/out" && unchanged && ok "a key in use cannot be retired" || bad "retired a used key"; rm "$T/uses"
keys set-active k1 && { echo wrong | keys retire "$new"; [[ $? -ne 0 ]] && grep -q "Not confirmed" "$T/out" && ok "retire wants the key id typed" || bad "no confirmation"; }
echo "$new" > "$T/vault"; echo "$new" | keys retire "$new" --force; rc=$?; rm "$T/vault"; [[ $rc -ne 0 ]] && grep -q "vault" "$T/out" && ok "the key under the vault data key stays, also with --force" || bad "vault retire rc=$rc"
: > "$T/novault"; echo "$new" | keys retire "$new"; rc=$?; rm "$T/novault"; [[ $rc -ne 0 ]] && ok "no answer about the vault: nothing is retired" || bad "novault"
echo "$new" | keys retire "$new" && [[ "$(kids)" == "k1 k1" && "$(entry k1)" == "$k1" ]] && ok "set-active and retire change only what was asked" || bad "set-active/retire"
for i in 1 2 3 4 5 6 7; do keys add-key; done; n="$(ls "$T/bak" | wc -l)"; [[ "$n" -eq 6 ]] && grep -l "\"$new\"" "$T/bak"/*.json >/dev/null && ok "the newest 5 copies, and the newest one with the removed key" || bad "copies: $n"
cp "$T/kf/keys.json" "$T/before.json"; : > "$T/breakrestore"; keys add-key; rc=$?; rm "$T/breakrestore"; chmod 700 "$T/kf"
[[ $rc -ne 0 ]] && grep -q "could not be put back" "$T/out" && grep -q "Copy $T/bak/keys-" "$T/out" && ok "a failed put-back says so and names the copy" || bad "failed put-back rc=$rc"
printf '{"version":1,"active":"x","keys":{"x":"%064d"}}' 0 > "$T/kf/keys.json"; cp "$T/kf/keys.json" "$T/before.json"
keys add-key; [[ $? -ne 0 ]] && unchanged && ok "an unusable key file is refused" || bad "bad file accepted"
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
rm "$skf" "$T/sf/.keys.lock"; ln -s "$T/target" "$T/sf/.keys.lock"; sf && [[ ! -L "$T/sf/.keys.lock" && "$(stat -c %a "$T/target")" == 600 ]] && ok "a planted lock name is replaced, not followed" || bad "lock name"
exit $fail
