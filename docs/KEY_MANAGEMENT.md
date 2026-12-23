# Key management (RivetCore\Crypto, ADR-011)

RivetIT seals stored secrets (mail and API passwords, webhook secrets, OAuth tokens, two-factor seeds, the vault key) with one envelope from RivetCore:
`v3:<kid>:base64(nonce || tag || ciphertext)`, AES-256-GCM, the record's context bound in as authenticated data. Older values (`ENC2:`, `ENC:`, cleartext) stay
readable forever and move to v3 lazily and with a tool. Nothing changes on an existing install until an administrator creates the key file.

## The pieces

| Piece | Where | Notes |
|---|---|---|
| Key file | `/etc/rivetit/keys.json` (`$config_keyfile` in `config.php` overrides; `''` disables) | `root:www-data`, mode `0640`, outside the web root. Holds every key by id (`kid`). |
| Legacy key | `$config_settings_enc_key` in `config.php` | Stays. It becomes kid `k1`, opens `ENC2:`/`ENC:` values, and still derives other keys (training PINs, media tokens, audit chain). The backup fingerprint is unchanged. |
| Stage flags | `$config_crypto_v3_settings`, `$config_crypto_v3_totp` (optional) | Default: on when a key file exists. `false` switches a stage off again: new writes use the older form, v3 values stay readable. |
| Vault flag | Setting `config_vault_v3_enabled` | Default **off**. Never changed by an update. |
| Scripts | `scripts/keys_cli.php`, `scripts/rewrap_cli.php`, `scripts/vault_v3_cli.php` | Nothing prints key material. |
| Panel | Administration > Security > Encryption keys | Kids, fingerprints, age, values per key, rewrap status; rewrap, add key, make active, retire (admin only, CSRF, audited). The web server cannot write the key file, so add/activate/retire there need the CLI unless you give it write access to the directory. |

Contexts are frozen (changing one makes data unreadable): settings family `settings|generic`, vault key `settings|settings.vault_canonical_key`,
TOTP seed `totp|user:<id>`, instance data-key wrap `vault`, credential fields `credential:<id>:<username|password|otp>`, version snapshots
`credential:version-<version_id>:<previous_username|previous_password>`. The settings family shares one context because its ~90 call sites do not pass
the column; binding each column is a follow-up that needs them to.

## Upgrade an existing install (the manual step)

1. Deploy the release and run the database update (`php scripts/update_cli.php --update_db`). This widens the encrypted columns and adds the vault columns; it does not change any value. **Dump the database first.**
2. Create the key file (on the server): `sudo /usr/local/lib/rivetit/deploy/keys.sh --app-dir=<app folder> generate`. It prints the path; no application code runs as root. The legacy key becomes `k1`; nothing is lost. From now on new writes are v3 and settings are moved lazily as they are read.
3. **Save a copy of the key file off the server now**, apart from the database dump and the backup passphrase. Without it, v3 secrets in a restored dump do not open.
4. Move everything at once (optional, it is also lazy): `php scripts/rewrap_cli.php --dry-run`, then `php scripts/rewrap_cli.php` (repeats until a pass changes nothing; resumable; one audit row per column). `php scripts/keys_cli.php status --inventory` shows the result.

Rolling back after step 2: set `$config_crypto_v3_settings = false;` in `config.php` (new writes are `ENC2:` again). v3 values already written are only readable by this release or later, so a downgrade of the code needs them moved back first or a restore from the pre-upgrade dump.

## Rotation

`keys.sh add-key` (new active key) -> `rewrap_cli.php --dry-run` -> `rewrap_cli.php` until 0 rewrapped -> save the new file off the server -> keep a copy of the old key file as long as the oldest backup you keep (an old database dump still needs the old key) -> `keys.sh retire <kid>` (refused while any value still uses it). The panel warns when the active key is 12 months old.

### The key tool

`sudo /usr/local/lib/rivetit/deploy/keys.sh --app-dir=<app folder> <status|generate|add-key|set-active|retire|restore-key>` (from the root-owned copy of the tools, see [Running the server tools as root](DEPLOYMENT.md#running-the-server-tools-as-root)).

* Root-owned code computes the new file. The app is only asked, as the web server's user, which stored secrets it can open, before and after, with the file and with a copy of it. If something it could open no longer opens, the previous file is put back.
* Before each change the old file is copied to `/var/backups/rivetit/keys/<one folder per key file>/` (root only; the newest 5 are kept, and for every removed key the newest copy that holds it) and the path is shown. These copies hold key material.
* `retire` asks you to type the key id, and never removes the key the vault's data key is on.
* The key file's folder must belong to root and be writable by no one else. If it is not, run `keys.sh ... secure-folder` once (the folder has to hold the key file): it locks the folder and writes the key file anew with the same keys, without changing or following anything else in it. The key panel then shows the keys, hides its change buttons and shows the server command instead. A fresh install already has the folder this way.
* If several sites on the server share one key file, only the site named with `--app-dir` is checked. Check each before retiring a key.

## Repairing a removed key

**How you notice:** Administration > Security > Encryption keys shows a red message naming the key, the administrator gets the alert "Stored secrets cannot be opened: a key is missing" after the nightly run, and `sudo -u www-data php scripts/keys_cli.php status --inventory` (in the app folder) lists the values under a key that the file does not hold.

If the page says the key file **cannot be used**, no key is missing: give the file back its owner (`root`), group (the web server's) and mode `0640`, in a folder the web server can enter.

**Keep every older copy of the key file, and do not retire or add keys until the missing one is back.** It is in one of these: your copy off the server; `/var/backups/rivetit/keys/<folder>/`, where the key tool copies the file before every change (`key-file-path.txt` in the folder says which file it belongs to); `/etc/rivetit/keys.json.bak-<n>`, which the key panel and `keys_cli.php` write; or `keys.json.pre-restore-<time>`, which a restore writes. To see which copies hold key `k1`: `sudo sh -c 'grep -rl "\"k1\"" /var/backups/rivetit/keys /etc/rivetit/keys.json.*'`

**Put it back** with the key tool, giving the id from the message and the copy:

```bash
sudo /usr/local/lib/rivetit/deploy/keys.sh --app-dir=<app folder> restore-key k1 --from=/root/keys-copy.json
```

Before anything is written, the key from the copy has to open a value sealed with that id; the app does that check as the web server's user. If no stored value uses the id, add `--fingerprint=<16 hex>` (the in-app backup's manifest lists the fingerprints under `keyring`) and the key is added only if it matches. If the missing key is the active one, restore it first. Running the command again says there is nothing to do.

Then reload Administration > Security (the message is gone), run `rewrap_cli.php --dry-run` as the web server's user (it must report 0 failed), and save the key file off the server again.

An old database dump still needs the key it was written with: after retiring a key, keep a copy of the old key file as long as your oldest backup.

## Credential vault v3 (flag off by default)

Order: key file -> `rewrap_cli.php` -> `vault_v3_cli.php prepare` (data key, wrapped by the key file; needs the canonical vault key) -> `rewrap_cli.php --vault --dry-run` -> `rewrap_cli.php --vault` -> `vault_v3_cli.php enable`.
With the flag on: credential fields are v3; each user's wrap becomes `vw3:` (Argon2id) at their next password login (only when their legacy key equals the canonical key); a password change rewraps the data key; a session holds both the data key and the legacy key; writes are converted to v3 right after they are saved; the mobile token wraps the data key (`api_tokens.token_enc_dek`); share links keep their own per-link key in the URL fragment. API keys keep their legacy wrap and take the data key from the instance wrap. Users.user_outlook tokens and the unifi sync still use the legacy key. Retiring the legacy key is a later step. Tokens issued before the flag was switched on have no data key and must sign in again to read v3 fields.

## Backup and recovery

The in-app zip manifest keeps `settings_enc_key_fingerprint` (formula `rivetit-settings-key-fingerprint|v1|`) and adds `keyring` (kid => fingerprint) and `keyring_active`; the key file is never in an archive. Escrow `keys.json` separately. Restore: `deploy/restore.sh --key-file=<offline copy>` or `deploy/restore_admin_zip.sh --key-file=<offline copy>` installs it (0640) after the import; `--key-file-dest` changes the target. The nightly restore drill checks that the key file here holds every key the backup names and opens a v3 sample secret.
