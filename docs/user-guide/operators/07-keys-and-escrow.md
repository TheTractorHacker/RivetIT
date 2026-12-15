# Keys and escrow

Where the key file lives, how to create, rotate and back up keys, and what to do when one is missing. For the person who runs the server.

## In one minute

RivetIT seals stored secrets with keys in a key file outside the web folder. Backups never contain that file. If you lose it and have no copy, the secrets sealed with it cannot be opened again. Make one offline copy the day the file is created and refresh it after every key change. Background: [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md).

## Before you start

- Shell access to the server as root (or as the key file owner).
- A database dump taken first.
- Somewhere to keep an offline copy that is not the server, not the backup bucket and not next to the backup passphrase.

## Where the key file is

RivetIT looks in this order and uses the first that applies:

1. `$config_keyfile` in `config.php` (an empty string switches the file off).
2. The `RIVETIT_KEYFILE` constant or environment variable.
3. `/etc/rivetit/keys.json`.

Standard: owner root, group web server (`www-data`), mode 0640, outside the web root. Where the key file does not exist, RivetIT uses `$config_settings_enc_key` from `config.php` as key `k1`. A key file that exists but cannot be used is an error and is never replaced by the legacy key. `php scripts/keys_cli.php status` shows the source, path, mode, key ids, fingerprints and ages; it never prints key material.

## Create the key file (existing install)

1. Deploy the release and run `php scripts/update_cli.php --update_db`. This runs the database update and the RivetCore migrations (not verified: that it changes no stored value).
2. As root: `sudo php scripts/keys_cli.php generate`. The legacy key becomes `k1`, so nothing stored is lost. It refuses to overwrite an existing file. `--path=` picks another location; `--fresh` starts from a new random key instead (read the warning it prints first).
3. `sudo chown root:www-data /etc/rivetit/keys.json && sudo chmod 0640 /etc/rivetit/keys.json`.
4. Copy the file offline now (see Escrow).
5. Optional, to move everything at once: `php scripts/rewrap_cli.php --dry-run`, then `php scripts/rewrap_cli.php`. Otherwise values move when read.

New installs: the setup wizard and `setup_cli.php` try to create the file themselves and tell you how to do it by hand if they cannot.

Check: `php scripts/keys_cli.php status --inventory` lists stored values by format. Administration > Settings > Security > Encryption keys shows the same.

Undo (before moving values): set `$config_crypto_v3_settings = false;` in `config.php`; new writes use the older `ENC2:` form again, and v3 values already written stay readable by this release or later.

## Rotate the key

1. `sudo php scripts/keys_cli.php add-key` (new random key, active at once; `--no-activate` adds it without activating, and `set-active <kid>` activates later).
2. `php scripts/rewrap_cli.php --dry-run`, then `php scripts/rewrap_cli.php`. Repeat until it reports 0 rewrapped (the command itself loops up to 5 passes; the panel does 20 seconds of work per click). Exit status 0 is clean, 1 means failures or conflicts remain, 2 means refused. It is resumable and writes one audit entry per column.
3. Take a fresh offline copy.
4. Keep the old key for one backup cycle, so older backups still open.
5. `sudo php scripts/keys_cli.php retire <old kid>`. It is refused while any stored value still uses that key and it cannot retire the active key. `--force` retires anyway and leaves those values unreadable until the key is restored from your offline copy. The panel never forces.
6. Take another offline copy.

The panel warns when the active key is 12 months old. The panel can run the rewrap and, only when the web server may write the key file (normally it may not), add, activate and retire keys.

Undo: every change copies the previous file to `keys.json.bak-N`. They hold key material; delete them once you have confirmed the change and refreshed the offline copy. `status` warns while they exist.

## Escrow: what to keep and where

| Item | Why | Notes |
|---|---|---|
| The key file (`keys.json`) | Opens v3 sealed secrets | Never in a backup archive. Refresh after every change. |
| The `$config_settings_enc_key` line from `config.php` | Opens older values (including the company copy of the vault master key while it is still in the `ENC2:` form), and derives other keys including the audit chain key | `deploy/backup.sh` writes it to a `.settings-key` file next to each archive (mode 0600). Move that off the server. The in-app zip keeps it only inside its passphrase-encrypted manifest. |
| The backup passphrase | Opens the archives and the manifest | Never inside what it protects. |

Keep the key file apart from the backups and from the passphrase: two copies in two places. Test the escrow by having someone else fetch the file. Write the fingerprint (`php scripts/keys_cli.php fingerprint`) beside the copy so a wrong copy is noticed early.

## Restore with a missing key

What a backup records: the manifest names the key ids and fingerprints (the in-app zip) and a fingerprint of the settings key (both tools). If the restore drill is enabled and scheduled (`restore_drill.php` cron job), it compares the key file with the key ids and fingerprints named in the backup manifest (in-app zips) and warns about any that are missing.

1. Restore as in [Backup, update, jobs and server](../93-backup-update-jobs-and-server.md) with `deploy/restore.sh` or `deploy/restore_admin_zip.sh`, adding `--key-file=<offline copy>`. It checks the file with the app's own loader, keeps any different file already in place as `<dest>.pre-restore-<time>`, and installs the copy at `/etc/rivetit/keys.json` mode 0640 (`--key-file-dest=` changes the target).
2. Without `--key-file` the script warns that v3 secrets stay unreadable. You can still put the file back later by hand.
3. The settings key comes from the `.settings-key` file next to the archive (or `--settings-key-file=`), checked against the manifest fingerprint, or from the in-app zip's encrypted manifest.
4. Check: open a stored credential, then `php scripts/keys_cli.php status --inventory`.

## What is lost if the keys are lost

- Key file lost, no copy: every value sealed `v3:` with it cannot be opened. That means mail and API passwords, webhook secrets, single sign-on secrets, integration tokens and two-factor seeds (those people see "Two-factor authentication is unavailable for this account" until reset). You re-enter the secrets. The database is otherwise intact.
- Settings key (`config.php`) lost: older `ENC2:`/`ENC:` values, keys derived from it (training PINs, media tokens) and the audit chain check (shows "Key missing" or "Key changed") are affected.
- Credential vault: with the default vault the credentials are locked by the master key, and each user's personal copy opens with their password. The key file does not lock them. The company copy of the master key is sealed like other settings secrets (by the key file once it exists, otherwise by the settings key), so losing either key can cost you that copy; people who can still sign in with a password keep their own. With vault v3 on, the data key has a copy wrapped by the key file plus one per user wrapped by their password.
- Not verified: what exactly happens to each rare secret column when its key is gone; the code reports "failed" per value and does not delete them.

## Vault v3: switch on from the server

Order: key file, `rewrap_cli.php`, `vault_v3_cli.php prepare`, `rewrap_cli.php --vault --dry-run`, `rewrap_cli.php --vault`, `vault_v3_cli.php enable`. `prepare` needs the company copy of the vault master key established (Administration > Settings > Security > Vault Encryption). `disable` switches it off again; v3 fields already written stay readable by sessions that hold the data key. `status` shows counts. Dump the database first. The flag never changes during an update. Mobile app and API tokens issued before the switch must sign in again.

## What can go wrong

| Message or symptom | Cause | Fix |
|---|---|---|
| "A key file already exists" | `generate` never overwrites | Use `add-key` to rotate |
| "The directory of the key file is not writable by this user" | You ran as the web user | Run as root |
| "N stored value(s) still use key" | Rewrap not finished | Repeat rewrap until 0, then retire |
| "key file unusable" in the panel | Damaged or wrong file | Restore the offline copy |
| Secrets unreadable after a restore | Key file or settings key not put back | `--key-file`, `--settings-key-file` |

## Related guides

- [Encryption keys and the credential vault](../concepts/05-encryption-keys-and-the-vault.md)
- [The audit log and the hash chain](../concepts/06-audit-log-and-chain.md)
- [Backup, update, jobs and server](../93-backup-update-jobs-and-server.md)
- [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md#vault-key-and-encryption-keys)
- [Vault and encryption-key panels reference](../reference/04-users-roles-and-security-a.md#vault-and-encryption-key-panels-actions-no-fields)
