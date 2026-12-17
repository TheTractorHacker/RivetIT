# Configuration and environment reference

Every value you can set in `config.php`, and every `RIVETIT_*` environment variable the code reads, with its default, what it does and the risk. For the person who runs the server.

## In one minute

RivetIT is configured in three places. Most settings live in the database and are changed on screen; they are covered in the [settings reference](../reference/README.md). A small number of server-level values live in `config.php`, a file the installer writes next to the application. A third group are environment variables, mostly read by the deploy scripts. Changing any of them can lock you out of your own secrets or open a hole, so change one at a time, keep a copy of the old value, and never put a real secret in a place that is shared. The variables whose names contain `TEST` exist for the test suite. Do not set them on a real server.

## Before you start

- Shell access, and a backup (see [Backup formats](05-backup-formats.md)). `config.php` is not in any backup. Keep an offline copy.
- PHP workers (PHP-FPM) and cron get almost no environment. A variable you export in your shell is not seen by the web application. Redis settings therefore have their own file (below). For other variables the code reads, check that your service manager passes them to the workers. How to pass them is not verified here.

## config.php

The installer (`setup/index.php` or `scripts/setup_cli.php`) writes this file. Its permissions and the secrets inside it are described in [Keys and escrow](07-keys-and-escrow.md). After editing, reload PHP-FPM so a cached copy is not used.

### Written by the installer

| Setting | Default | Effect | Risk |
|---|---|---|---|
| `$dbhost`, `$dbusername`, `$dbpassword`, `$database` | from setup | Database connection, opened in the same file (`$mysqli`). | A wrong value takes the site down. The password is in clear text; keep the file private. |
| `$config_base_url` | from setup (no `https://`) | The site address used in emails, links and passkeys. | Wrong value breaks links and passkey sign-in. |
| `$config_https_only` | `TRUE` | Marks cookies secure and sets the HTTPS scheme for generated links. | Setting it false sends the vault cookie without the secure flag and shows a notice. |
| `$installation_id` | random 32 characters | Identifies this install in backups. | Do not change. |
| `$config_settings_enc_key` | random 64 hex characters | The legacy key that seals stored secrets (SMTP, RMM, webhooks, TOTP seeds). It stays as key `k1` once a key file exists. | Losing it makes those secrets unreadable. It is never inside an archive. Keep an offline copy. |
| `$config_app_name` | empty | Empty means the product name. | None. |
| `$config_enable_setup` | `0` after setup | The setup wizard runs only while this is not 0. | Setting it to 1 re-opens setup on an installed site. Do not. |
| `$repo_branch` | `production` (CLI setup) or `master` (web wizard) | Legacy. The Update page now uses the **Release channel** setting, not this value. | Ignored: the Update page and `update_cli.php` use the **Release channel** branch (Production or Beta). |

### Optional

| Setting | Default | Effect | Risk |
|---|---|---|---|
| `$config_keyfile` | not set | Path of the core key file. An empty string switches the file off. Order of lookup: this, then `RIVETIT_KEYFILE`, then `/etc/rivetit/keys.json`. | Pointing at a wrong or unreadable file is an error, never silently replaced by the legacy key. |
| `$config_crypto_v3_settings` | on when a key file exists | `false` makes new writes use the older `ENC2:` form. Values already in the v3 form stay readable. | Used only to roll back. |
| `$config_crypto_v3_totp` | same as the settings stage | The same switch for authenticator seeds. | As above. |
| `CONST_GET_IP_METHOD` | not set | Legacy way to find the client address. Used only while **Local reverse proxies** (Administration, Security, Network path) is unset. | A wrong method records the proxy's address or a forged one. Prefer the screen or `set_network_cli.php`. |
| `$config_drill_db_host`, `$config_drill_db_user`, `$config_drill_db_pass`, `$config_drill_db_socket` | not set | Drill database account, taking priority over the values saved on the Backups page. | The password sits in clear text in the file. |
| `define('RMM_STATE_DIR', '<path>')` | `backups/rmm-state` | Where the endpoint module's on/off state file lives. An empty string switches the fast path off. | If you change it, also set `RMM_GATE_STATE_DIR` to the same path in the web server environment (nginx `fastcgi_param` or Apache `SetEnv`), because the gate cannot read `config.php`. |
| `EA_BINARY_DIR`, `EA_TRANSFER_DIR`, `EA_BINARY_MAX_BYTES` | `backups/endpoint-agent`, `backups/endpoint-transfer`, built-in limit | Where agent files and file transfers are stored, and the size limit of an agent file. | Keep the folders outside public web paths. |
| `EA_ALLOW_INSECURE_HTTP` | off | Test aid for loopback servers. | Never on a production server. |
| `EA_ALLOW_NON_WINDOWS` | off | `true` forces Linux devices to be allowed to enrol, whatever the Administration, Endpoint agent switch says (that switch is on by default). | Linux devices then cannot be switched off from the screen. |
| `RIVETIT_GRAPH_BASE_URL`, `RIVETIT_GRAPH_AUTHORITY_URL` | Microsoft's public endpoints | Constants. Move Microsoft Graph and sign-in to a sovereign cloud, for example a government cloud. | A wrong address sends tokens to the wrong place. |
| `RIVETIT_MDM_BASE_URL`, `RIVETIT_MDM_ACCOUNTS_URL` | from the data centre chosen on screen | Constants, for a local mock only. | Not for production. |
| `RIVETIT_SLACK_API_BASE`, `RIVETIT_TEAMS_OPENID_URL`, `RIVETIT_TEAMS_TOKEN_URL` | Slack, Bot Framework and Microsoft public endpoints | Constants, for tests only (the code says never the UI). | Not for production. |
| `RIVETIT_MDM_ALLOW_HTTP_LOOPBACK`, `RIVETIT_QMS_TEST_LOOPBACK`, `RIVETIT_CHAT_ALLOW_LOCAL_HTTP` | off (`true` turns them on) | Constants that allow plain http to a loopback mock server. | Test only. |
| Brand constants (for example `APP_NAME`, `APP_REPO_URL`) | built in | Defining one in `config.php` before the application loads wins over the environment and the default. | See the `RIVETIT_APP_*` table below. |

## Environment variables read by the application

| Variable | Default | Effect | Risk |
|---|---|---|---|
| `RIVETIT_REDIS_HOST`, `_PORT`, `_DB`, `_USERNAME`, `_PASSWORD` | `127.0.0.1`, `6380`, `0`, none, none | Where Redis is. Each is decided on its own: environment (or the file below) first, then the value saved on the Redis page, then the default. | A password here is visible to anyone who can read the process environment. Prefer the file. |
| `RIVETIT_REDIS_TLS`, `_TLS_VERIFY`, `_TLS_CA_FILE`, `_TLS_CERT_FILE`, `_TLS_KEY_FILE` | off, verify on, none | TLS to Redis. | Turning verification off allows interception. |
| `RIVETIT_REDIS_ENV_FILE` | `/etc/rivetit/redis.env` | Path of the file of `KEY=VALUE` lines for the variables above (comments and optional quotes allowed). Workers cannot see your shell environment, so this file is how all of them get the same values. | The file may hold the Redis password; keep it private. |
| `RIVETIT_KEYFILE` | `/etc/rivetit/keys.json` (after `$config_keyfile`) | Path of the core key file. `setup_cli.php` also takes it. | See [Keys and escrow](07-keys-and-escrow.md). |
| `RIVETIT_RL_LOCAL_DIR` | system temp, `/var/tmp`, `/dev/shm` | Base folder for the local rate-limit slot files (the code calls the override a test aid). | Needs a folder only the web account can use. |
| `RIVETIT_WEBHOOK_ALLOW_PRIVATE` | unset | `1` lets webhook delivery reach private and loopback addresses. | Allows requests into your internal network. Test rigs only. The supported way is the allowed internal networks list on the Webhooks page. |
| `RIVETIT_API_CORS_ORIGINS` | none | Comma-separated list of exact origins (`https://host[:port]`) allowed to read the REST API from a browser, besides the site's own origin. | A wide list lets other sites read API responses with your users' tokens. |
| `RIVETIT_MCP_ENABLED` | unset | `0` is a hard off switch for Remote MCP that no setting can undo. | Use it to shut MCP off from the server. |
| `RIVETIT_MCP_ISSUER`, `RIVETIT_MCP_AUDIENCE` | from the Remote MCP page | Override the sign-in issuer and audience. The page then shows "Set by the server". | A wrong issuer rejects every agent sign-in. |
| `RIVETIT_CHAT_DEBUG` | unset | Adds exception details to one chat error log line. | Log noise. |
| `RIVETIT_CIMD_TEST_CA_FILE`, `RIVETIT_PANEL_TEST_UPLOADS_DIR` | unset | Test aids. | Never on a real server. |
| `RIVETIT_DB_PASSWORD`, `RIVETIT_ADMIN_PASSWORD` | unset | Read by `setup_cli.php` instead of `--password` and `--user-password`. The older `ITFLOW_DB_PASSWORD` and `ITFLOW_ADMIN_PASSWORD` still work and are deprecated. | Unset them after install. |

### Product name and links

`includes/branding.php` reads an environment variable `RIVETIT_<NAME>` for each product constant: `APP_NAME` (`RivetIT`), `APP_SHORT_DESCRIPTION`, `APP_DESCRIPTION`, `APP_TAGLINE`, `APP_REPO_URL`, `APP_REPO_PUBLIC` (default `1`), `APP_SOURCE_URL`, `APP_WEBSITE_URL`, `APP_DOCS_URL`, `APP_SUPPORT_URL`, `APP_CHANGELOG_URL`, `APP_RELEASES_URL`, `APP_UPDATE_REMOTE` (`origin`), `APP_UPSTREAM_NAME`, `APP_UPSTREAM_URL`, `APP_LICENSE`, `APP_LOGO_URL`, `APP_LOGO_DARK_URL`, `APP_LOGO_MARK_URL`, `APP_FAVICON_URL`. An empty value means the built-in default. The Docker setup passes six of them through (see [Install with Docker Compose](01-install-docker.md)). Risk: `APP_UPDATE_REMOTE` names the git remote the updater fetches from; point it only at a repository you trust.

## Environment variables read by the deploy scripts

Set these in the environment of the command, the systemd unit or its drop-in. Root scripts ignore anything else from the web account.

| Variable | Default | Used by | Effect and risk |
|---|---|---|---|
| `RIVETIT_BACKUP_DUMP_CHECK_TIMEOUT` | `1800` (seconds) | `backup.sh`, `update.sh` | Time limit of the dump check. Too low ends every run in exit 6; update.sh then stops. |
| `RIVETIT_RESTORE_SCRATCH_DEFAULTS` | unset | restore tools | A root-owned MySQL defaults file naming an isolated server for the test import. Unset: a private temporary server is started. The server must hold no schemas of its own and must not be the target. |
| `RIVETIT_RESTORE_SKIP_TEST_IMPORT` | `0` | restore tools | `1` skips the test import, like `--skip-test-import`. A dump that fails in the server is then found only on the real import. |
| `RIVETIT_RESTORE_TMPDIR` | `TMPDIR`, else `/var/tmp` | restore tools | Folder for the temporary server; needs free space for the dump. |
| `RIVETIT_RESTORE_TEMP_USER` | `rivetit-restore` | restore tools | Unprivileged account that runs the temporary server. It is refused if it is root, the web user, or owns the live data or application folder. |
| `RIVETIT_RESTORE_TEMP_START_TIMEOUT` | `180` (s) | restore tools | Wait for the temporary server's socket. |
| `RIVETIT_RESTORE_STATEMENT_TIMEOUT` | `900` (s) | restore tools | Per-statement limit during import (MariaDB). Raise for a huge table. |
| `RIVETIT_RESTORE_TEST_IMPORT_TIMEOUT` | `7200` (s) | restore tools | Overall limit of the test import. |
| `RIVETIT_RESTORE_IMPORT_TIMEOUT` | `14400` (s) | restore tools | Overall limit of the real import. |
| `RIVETIT_RESTORE_ALLOW_PRIVILEGED` | `0` | restore tools | `1` lets a restore run as a database account that is not confined to the target schema, and also allows a dump with another account's definer. Weakens a protection; use only knowingly. |
| `RIVETIT_TRUSTED_DIR` | `/usr/local/lib/rivetit` | `update.sh`, installers | Location of the root-owned tooling copy. |
| `RIVETIT_UNIT_DIR` | `/etc/systemd/system` | `update.sh`, installers | Where systemd units are written and repaired. |
| `RIVETIT_ALLOW_UNTRUSTED_TOOLING` | unset | root scripts | `1` allows running from a tree the web account can write, with a warning. This removes the main protection of root tooling. The shipped units never set it. |
| `RIVETIT_WITH_BUILD_HOST` | unset | `install.sh` | `1` or `0` answers the build host question. |
| `RIVETIT_BH_SOURCE_DIR` | unset | `setup-build-host.sh` | Reads the three pinned files from a folder instead of GitHub; the checksum check still applies. |
| `RIVETIT_SCHEMA_VERSION` | n/a | `db.sql` | A marker line in `db.sql` that records the schema version of the base file. Not a variable you set. |

The following exist only so tests can run as a normal user, and are honoured only together with `RIVETIT_TRUST_TEST_NONROOT=1`: `RIVETIT_TRUST_UID`, `RIVETIT_TRUST_STOP`, `RIVETIT_TEST_AS_ROOT`, `RIVETIT_STAGE_ROOT`, `RIVETIT_WEB_USER_FILE`, `RIVETIT_RMM_DIR`, `RIVETIT_SUDOERS_FILE`, `RIVETIT_SUDOERS_DIR`, `RIVETIT_USER_GROUPS`, `RIVETIT_BOOTSTRAP_ROOT_UID`, `RIVETIT_CRONMGR_SBIN`, `RIVETIT_CRONMGR_ETC`, `RIVETIT_CRONMGR_SUDOERS`, `RIVETIT_RMM_URL_ALLOWLIST`, `RIVETIT_PHP_POOL_FILE`, `RIVETIT_PUBLISH_TEST_HOOK`, `RIVETIT_RCHECK_STALE_DAYS`, `RIVETIT_BOOTSTRAP_REEXEC_TRUST_UID`. Internal flags set by the scripts themselves, not by you: `RIVETIT_BOOTSTRAPPED`, `RIVETIT_BOOTSTRAP_CLONE`, `RIVETIT_TOOLING_BOOTSTRAP`, `RIVETIT_KEY_IN`, `RIVETIT_INTEGRITY_KEY`, `RIVETIT_AE_FORMAT`, `RIVETIT_LAST_FAIL`, `RIVETIT_REFUSAL_LOG`, `RIVETIT_PINNED_SQL_MODE`, `RIVETIT_RESTORE_TEMP_AUTH`, `RIVETIT_REPORT_HEADLESS`. Other names with `TEST` or `RT<number>` in them belong to the test suite.

## Docker values

`DB_*`, `APP_PORT`, `DOCKER_UID`, `DOCKER_GID`, `APP_BASE_URL`, `RESTORE_FROM`, `RESTORE_PASSPHRASE_FILE` and `RIVETIT_CONTAINER_PREFIX` belong to Docker Compose and are listed with their defaults in [Install with Docker Compose](01-install-docker.md#details).

## Settings that live in the database

The backup and recovery settings (passphrase, schedule, drill account, tolerance, stale hours, alert email) are on the Backups page: [Maintenance settings reference](../reference/10-operations-and-maintenance.md). Redis and the API rate limit: same chapter, section Redis. Everything else on screen: [Settings reference](../reference/README.md). The RivetDocs switch and address (database update 2.6.256) are also saved in the database, not in `config.php`: see [RivetDocs](../reference/01-general-and-appearance.md#rivetdocs).

## What can go wrong

| Symptom | Cause and fix |
|---|---|
| Stored secrets read as empty after editing `config.php` | `$config_settings_enc_key` or the key file path was changed. Put the old value back. |
| Redis variable ignored | The worker does not see your shell. Put it in `/etc/rivetit/redis.env`. |
| Passkeys or emails show the wrong address | `$config_base_url` is wrong. |
| A page says "Run the database update first" after an upgrade | The code is newer than the database. Run `php scripts/update_cli.php --update_db` (or `update.sh`); RivetCore rc.83 and database 2.6.255 to 2.6.257 need `composer install` first. |
| Endpoint gate answers wrongly after moving `RMM_STATE_DIR` | `RMM_GATE_STATE_DIR` was not set to the same path in the web server environment. |

## Related guides

- [Keys and escrow](07-keys-and-escrow.md)
- [CLI reference](08-cli-reference.md)
- [Backup formats](05-backup-formats.md)
- [Monitoring Redis and cron](10-monitoring-redis-and-cron.md)
- [Settings reference](../reference/README.md)
- [Maintenance settings reference](../reference/10-operations-and-maintenance.md)
