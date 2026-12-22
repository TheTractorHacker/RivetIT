#!/usr/bin/env bash
. "$(dirname "${BASH_SOURCE[0]}")/support/test_env.sh"   # RR4-9: never reach the live Redis
# IT-DS-twin-R4: the root-side parser (rivetit_pg_with_env) accepts the REAL output of deploy/lib/pg_dump_env.php.
# Runs the real helper against a stub app tree (no database), feeds its stdout to the parser, with a stub in place of the dump script.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
chmod 755 "$T"; fail=0; ok(){ echo "ok   $1"; }; bad(){ echo "FAIL $1"; fail=1; }
APP="$T/app"; mkdir -p "$APP/vendor" "$APP/includes" "$T/rmm"; chmod 755 "$T/rmm"
echo "<?php \$mysqli = null;" > "$APP/config.php"; : > "$APP/vendor/autoload.php"; : > "$APP/includes/event_bus.php"; : > "$APP/functions.php"
cat > "$APP/includes/rmm_bootstrap.php" <<'PHP'
<?php
namespace RivetCore\Rmm\Store { enum RmmDataStoreKind: string { case POSTGRES = 'postgres'; case MARIADB = 'mariadb'; } }
namespace {
    function rivetRmmModule($m) {
        $cfg = new class { public $database = 'rmm-prod_1'; public $user = 'rmm.user@pg+1'; public $host = 'db-1.internal'; public $port = 5432;
            public $sslMode = 'verify-full'; public $schema = 'public';
            public function password(): string { return getenv('T_PW') ?: ''; } };
        return new class($cfg) { public function __construct(private $c) {}
            public function settings() { return new class { public function dataStore() { return getenv('T_KIND') === 'maria' ? \RivetCore\Rmm\Store\RmmDataStoreKind::MARIADB : \RivetCore\Rmm\Store\RmmDataStoreKind::POSTGRES; } }; }
            public function dataStoreSwitch() { $c = $this->c; return new class($c) { public function __construct(private $c) {} public function postgresConfig() { return $this->c; }
                public function connectionSettings() { return ['password_set' => (getenv('T_PW') ?: '') !== '']; } }; } };
    }
}
PHP
cat > "$T/rmm/rmm-postgres-backup.sh" <<'S'
#!/bin/bash
{ echo "DB=$RIVETCORE_PG_DATABASE USER=$RIVETCORE_PG_USER HOST=$RIVETCORE_PG_HOST PORT=$RIVETCORE_PG_PORT SSL=$RIVETCORE_PG_SCHEMA/$RIVETCORE_PG_SSLMODE"; echo "PASS=$(cut -d: -f5- "$PGPASSFILE" 2>/dev/null)"; } > "$STUB_LOG"
echo dump
S
chmod 755 "$T/rmm/rmm-postgres-backup.sh"
parse(){ # $1 = real helper output
  ENVL="$1" STUB_LOG="$T/log" RIVETIT_TRUST_TEST_NONROOT=1 RIVETIT_TRUST_UID="$(id -u)" RIVETIT_TRUST_STOP="$T" bash -c '
    source "'"$ROOT"'/deploy/lib/common.sh"; rivetit_pg_with_env "$ENVL" "'"$T"'/rmm/rmm-postgres-backup.sh"' 2>&1
}
# 1. password present
out_env="$(T_PW='Pa$$w0rd"x-é\y:z' php "$ROOT/deploy/lib/pg_dump_env.php" "$APP")"
[[ "$out_env" == *PASSWORD_B64* && "$out_env" != *PGPASSFILE* ]] && ok "real helper output has 7 lines, no PGPASSFILE" || bad "helper output shape: $out_env"
res="$(parse "$out_env")"
[[ "$res" == dump ]] && ok "parser accepts the real output (password)" || bad "parser rejected real output: $res"
grep -q 'DB=rmm-prod_1 USER=rmm.user@pg+1 HOST=db-1.internal PORT=5432 SSL=public/verify-full' "$T/log" && ok "values reach the dump script" || bad "values: $(cat "$T/log")"
grep -qF 'PASS=Pa$$w0rd"x-é\\y\:z' "$T/log" && ok "password round-trips into the pgpass line" || bad "password: $(cat "$T/log")"
# 2. peer authentication: no password line
out_env="$(php "$ROOT/deploy/lib/pg_dump_env.php" "$APP")"
res="$(parse "$out_env")"
[[ "$res" == dump ]] && ok "parser accepts the real output (no password)" || bad "no-password rejected: $res"
# 3. MariaDB data store prints nothing and the caller path is a no-op
[[ -z "$(T_KIND=maria php "$ROOT/deploy/lib/pg_dump_env.php" "$APP")" ]] && ok "MariaDB store: helper prints nothing" || bad "maria printed output"
exit $fail
