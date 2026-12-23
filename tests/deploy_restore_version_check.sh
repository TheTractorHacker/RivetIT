#!/usr/bin/env bash
# The restore scripts compare the backup's database version with the installed code BEFORE anything on the target is changed
# (deploy/lib/version_check.sh). The REAL main() of restore.sh and restore_admin_zip.sh (decrypt / extract / check) and the setup wizard's gate; every step that
# changes the target is stubbed to record that it ran. No database, no root, temp dirs only.
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
cp -r "$ROOT/deploy" "$T/deploy"; rm -rf "$T/deploy/stress"; D="$T/deploy"
for n in restore restore_admin_zip install; do sed '$d' "$ROOT/deploy/$n.sh" > "$D/${n}_fn.sh"; done
# restore.sh ends in an "executed, not sourced" block: drop all of it
sed '/^# Run only when executed/,$d' "$ROOT/deploy/restore.sh" > "$D/restore_fn.sh"

A="$T/app"; mkdir -p "$A/includes" "$A/vendor" "$A/scripts"; : > "$A/config.php"
printf '<?php\nDEFINE("LATEST_DATABASE_VERSION", "2.6.100");\n' > "$A/includes/database_version.php"
cat > "$A/vendor/autoload.php" <<'PHP'
<?php
namespace RivetCore\Migration;
final class CoreMigrations { public static function all(): array {
    return array_map(static fn ($i) => new class($i) { public function __construct(private string $i) {} public function id(): string { return $this->i; } }, ['0001_a', '0002_b']);
} }
PHP
: > "$A/scripts/update_cli.php"

# dump FILE STYLE DBVERSION CORE-ID...   (STYLE: mysqldump = no column names, rows on their own lines; app = the in-app dump's form)
dump(){ local f="$1" style="$2" v="$3"; shift 3
    { printf 'CREATE TABLE `settings` (\n  `company_id` int(11) NOT NULL,\n  `config_note` text,\n  `config_current_database_version` varchar(10) NOT NULL,\n  PRIMARY KEY (`company_id`)\n) ENGINE=InnoDB;\n'
      printf 'CREATE TABLE `rivet_core_migrations` (\n  `migration_id` varchar(100) NOT NULL,\n  `applied_at` datetime NOT NULL\n);\n'
      if [[ -n "$v" && "$style" == app ]]; then printf "INSERT INTO \`settings\` (\`company_id\`, \`config_note\`, \`config_current_database_version\`) VALUES ('1', 'it\\\\'s (a), 9.9.9;', '%s');\n" "$v"
      elif [[ -n "$v" ]]; then printf "INSERT INTO \`settings\` VALUES\n(1,'it\\\\'s (a), 9.9.9;','%s');\n" "$v"; fi
      local id; for id in "$@"; do
          if [[ "$style" == app ]]; then printf "INSERT INTO \`rivet_core_migrations\` (\`migration_id\`, \`applied_at\`) VALUES ('%s', '2026-01-01 00:00:00');\n" "$id"
          else printf "INSERT INTO \`rivet_core_migrations\` VALUES ('%s','2026-01-01 00:00:00');\n" "$id"; fi
      done; } > "$f"; }

printf 'pass-phrase-for-test\n' > "$T/pp"; printf 'another-phrase\n' > "$T/pp.wrong"; chmod 600 "$T/pp" "$T/pp.wrong"
mktar(){ rm -rf "$T/src"; mkdir -p "$T/src"; dump "$T/src/db.sql" mysqldump "$@"; mkdir "$T/src/uploads"; echo x > "$T/src/uploads/x.php"; tar -czf "$T/p.tar.gz" -C "$T/src" db.sql uploads
    openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -in "$T/p.tar.gz" -out "$T/b.tar.gz.enc" -pass file:"$T/pp"; rm -rf "$T/src" "$T/p.tar.gz"; }
mkzip(){ rm -rf "$T/src" "$T/b.zip"; mkdir -p "$T/src"; dump "$T/src/db.sql" app "$@"; php -r '$z=new ZipArchive; $z->open($argv[1], ZipArchive::CREATE); $z->addFromString("x.php", "x"); $z->close();' "$T/src/uploads.zip"
    (cd "$T/src" && php -r '$z=new ZipArchive; $z->open($argv[1], ZipArchive::CREATE); foreach (["db.sql","uploads.zip"] as $n) { $z->addFile($n); } $z->close();' "$T/b.zip"); rm -rf "$T/src"; }

# run restore|restore_admin_zip ARGS...: the script's real main with the target-changing steps recorded in $T/touched
run(){ local s="$1"; shift; rm -rf "$T/tmp" "$T/touched" "$T"/restore-quarantine; mkdir "$T/tmp"
    out="$(TMPDIR="$T/tmp" bash -c '
        T="$1"; source "$2"; shift 2
        require_root(){ :; }; setup_logging(){ :; }; command_exists(){ return 0; }; mysql_require_sandbox(){ :; }; log(){ :; }
        read_app_config(){ DB_NAME=testdb; }; LOG_FILE="$T/restore.log"
        restore_require_own_database(){ :; }; restore_mark_database(){ :; }; rivetit_require_app_grants(){ :; }   # these need a database server; they have their own tests
        for f in preflight_database run_pre_restore_backup import_database restore_uploads apply_settings_enc_key install_key_file restore_postgres; do
            eval "$f(){ echo $f >> \"$T/touched\"; }"
        done
        main "$@"' _ "$T" "$D/${s}_fn.sh" --app-dir="$A" --passphrase-file="$T/pp" --confirm-restore "$@" 2>&1)"; rc=$?; }
tar_run(){ run restore --backup="$T/b.tar.gz.enc" --allow-unauthenticated "$@"; }
zip_run(){ run restore_admin_zip --backup="$T/b.zip" --allow-unsigned "$@"; }

untouched(){ [[ ! -e "$T/touched" && -z "$(ls -A "$T/tmp")" && ! -e "$T/restore-quarantine" ]]; }   # no changing step ran, no quarantine folder, no decrypted data left
restored(){ grep -qx import_database "$T/touched" 2>/dev/null; }

for path in tar zip; do
    "mk$path" 2.6.100 0001_a 0002_b; "${path}_run"
    [[ $rc -eq 0 && "$out" == *"matches the installed code"* && "$out" != *"--update_db"* && -e "$T/restore-quarantine" ]] && restored && ok "$path: same version restores" || bad "$path same: $rc $out"
    "mk$path" 2.6.99 0001_a; "${path}_run"
    [[ $rc -eq 0 && "$out" == *"2.6.99) is older"* && "$out" == *"cd $A/scripts && sudo -u "*" php update_cli.php --update_db"* ]] && restored \
        && ok "$path: an older backup (2.6.99 < 2.6.100) restores and ends with the update command" || bad "$path older: $rc $out"
    "mk$path" 2.6.100 0001_a; "${path}_run"
    [[ $rc -eq 0 && "$out" == *"--update_db"* ]] && ok "$path: a pending Core migration counts as older" || bad "$path core older: $rc $out"
    "mk$path" 2.6.101 0001_a 0002_b; "${path}_run"
    [[ $rc -eq 20 && "$out" == *newer* && "$out" == *2.6.101* && "$out" == *2.6.100* && "$out" == *"beta branch"* ]] && untouched \
        && ok "$path: a newer database version is refused, nothing changed" || bad "$path newer: $rc $out"
    "${path}_run" --restore-even-if-version-unknown
    [[ $rc -eq 20 ]] && untouched && ok "$path: the override never allows a newer backup" || bad "$path newer+override: $rc $out"
    "mk$path" 2.6.99 0001_a 0099_new; "${path}_run"
    [[ $rc -eq 20 && "$out" == *newer* && "$out" == *0099_new* ]] && untouched && ok "$path: an unknown Core migration is newer" || bad "$path core newer: $rc $out"
    "mk$path" ""; "${path}_run"
    [[ $rc -eq 20 && "$out" == *unreadable* && "$out" == *--restore-even-if-version-unknown* ]] && untouched \
        && ok "$path: no readable version is refused" || bad "$path unknown: $rc $out"
    "${path}_run" --restore-even-if-version-unknown
    [[ $rc -eq 0 && "$out" == *"--update_db"* ]] && restored && ok "$path: the override restores it" || bad "$path override: $rc $out"
done

mktar 2.6.101; run restore --backup="$T/b.tar.gz.enc" --allow-unauthenticated --passphrase-file="$T/pp.wrong"
[[ $rc -ne 0 && $rc -ne 20 && "$out" == *"Decryption refused"* && "$out" != *"Version check"* && "$out" != *newer* ]] && untouched \
    && ok "tar: the passphrase check still comes first" || bad "wrong passphrase: $rc $out"
# The setup wizard's zip restore: the same verdicts from its gate (the in-app dump's form), checked before the first DROP
gate(){ dump "$T/w.sql" app "$1" "${@:3}"; out="$(php -r '
    require $argv[1] . "/setup/setup_functions.php"; require $argv[2] . "/vendor/autoload.php";
    $g = setupBackupVersionGate($argv[3], $argv[2], $argv[4] === "1"); echo "R:", $g["refusal"], "\nW:", $g["warning"], "\n";' "$ROOT" "$A" "$T/w.sql" "$2" 2>&1)"; }
gate 2.6.100 0 0001_a 0002_b; [[ "$out" == $'R:\nW:' ]] && ok "wizard: same version goes on" || bad "wizard same: $out"
gate 2.6.99 0 0001_a; [[ "$out" == R:$'\n'W:*older*"php update_cli.php --update_db"* ]] && ok "wizard: an older backup goes on with the update command" || bad "wizard older: $out"
gate 2.6.101 1 0001_a 0002_b; [[ "$out" == R:*newer*2.6.101*2.6.100*"beta branch"* ]] && ok "wizard: a newer backup is refused, override or not" || bad "wizard newer: $out"
gate "" 0; [[ "$out" == R:*"cannot be compared"* ]] && ok "wizard: no readable version is refused" || bad "wizard unknown: $out"
gate "" 1; [[ "$out" == R:$'\n'W:*"--update_db"* ]] && ok "wizard: the checkbox restores it" || bad "wizard override: $out"
at(){ grep -n -m1 -F -- "$1" "$ROOT/setup/index.php" | cut -d: -f1; }
p="$(at 'backup passphrase is missing or wrong')"; g="$(at 'setupBackupVersionGate(')"; u="$(at 'extractUploadsZipWithValidationReport($')"; d="$(at 'SET FOREIGN_KEY_CHECKS = 0')"
[[ -n "$p" && -n "$g" && -n "$u" && -n "$d" && "$p" -lt "$g" && "$g" -lt "$u" && "$g" -lt "$d" ]] && grep -q 'name="restore_even_if_version_unknown"' "$ROOT/setup/index.php" \
    && ok "wizard: passphrase, then version, before uploads are unpacked and before the first DROP; the form has the checkbox" || bad "wizard order $p/$g/$u/$d"

# Older code on a newer database: the update (command line and Update page both go through updatePreflight) is refused with both versions
newer(){ php -r 'require $argv[1] . "/includes/db_privileges.php"; echo updateNewerDatabaseProblem($argv[3], $argv[2]);' "$ROOT" "$A" "$1" 2>&1; }
out="$(newer 2.6.101)"; [[ "$out" == *newer*2.6.101*2.6.100* ]] && ok "update: a newer database is refused, naming both versions" || bad "update newer: $out"
[[ -z "$(newer 2.6.100)" && -z "$(newer 2.6.99)" ]] && ok "update: an equal or older database goes on" || bad "update same/older refused"
grep -q 'updateNewerDatabaseProblem(.*\$dir)) !==' "$ROOT/includes/db_privileges.php" && grep -q 'updatePreflight(' "$ROOT/scripts/update_cli.php" && grep -q 'updatePreflight(' "$ROOT/admin/post/update.php" \
    && ok "update: update_cli.php and the Update page call the preflight" || bad "update wiring"

for s in restore restore_admin_zip install; do
    bash "$ROOT/deploy/$s.sh" --help 2>&1 | grep -q -- --restore-even-if-version-unknown && ok "$s.sh --help documents the override" || bad "$s help"
done

# install.sh --restore-from: the override is passed through, and a refusal says what state the new server is in
for kind in zip tar.gz.enc; do
    rm -f "$A/config.php"
    case "$kind" in zip) s=restore_admin_zip ;; *) s=restore ;; esac
    printf '#!/bin/bash\nprintf "%%s\\n" "$@" > "%s/argv"\nexit 20\n' "$T" > "$D/$s.sh"; chmod +x "$D/$s.sh"; : > "$T/in.$kind"
    out="$(bash -c 'source "$1/install_fn.sh"; set +e +x; sudo(){ :; }; install_fix_config_perms(){ :; }
        APP_DIR="$2"; SCRIPT_DIR="$1"; DB_NAME=newdb; DOMAIN=x.example.com; DB_PASSWORD=x; RESTORE_FROM="$3"
        parse_args --restore-even-if-version-unknown; run_app_restore' _ "$D" "$A" "$T/in.$kind" 2>&1)"; rc=$?
    [[ $rc -ne 0 && "$out" == *"nothing from the backup was imported"* && "$out" == *"empty database 'newdb'"* && "$out" == *"git clone --branch beta"* && "$out" != *"Restore complete"* ]] \
        && grep -qx -- --restore-even-if-version-unknown "$T/argv" && ok "install.sh ($kind): refusal explains the server's state; override passed through" || bad "install $kind: $rc $out"
done
exit $fail
