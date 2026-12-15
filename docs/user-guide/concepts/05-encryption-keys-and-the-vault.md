# Encryption keys and the credential vault

Where RivetIT keeps its secrets, which keys protect them, and who can read them back. For administrators, and for anyone who has to answer "can an admin read the passwords?".

## In one minute

RivetIT stores two kinds of secret. The first kind is what the system itself needs: mail passwords, API keys, webhook secrets, single sign-on secrets and two-factor seeds. These are sealed with a key held in a key file outside the web folder. The second kind is the credential vault: the logins your team keeps on the Credentials page. By default the vault is locked with a master key that opens when a person signs in with their own password, so a copy of the database alone does not show vault passwords. Two limits apply: a company copy of the master key is also kept on the server (see Details), so a database copy together with the server's key material can open the vault; and a passkey user has a browser cookie and a database copy that open it without a password.

Only scrambled text is stored in the database. The keys are kept elsewhere, and a backup never contains the key file. That is why the key file needs its own safe copy (see [Keys and escrow](../operators/07-keys-and-escrow.md)).

Showing a credential is a controlled act. It needs your password again after a while, is capped per person, and is written to the audit trail without the value.

## How it works

![A flow chart in two halves. Top: a secret is saved, sealed with a key and stored as ciphertext. Bottom: pressing the eye or copy button passes a permission check, a password check, a reveal cap and a vault-unlocked check before the value is shown and logged](diagrams/encryption-keys-and-vault.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 3 | src/Crypto/SettingsCrypto.php (encrypt, seal), src/Crypto/KeyStore.php (key file lookup), src/Crypto/ColumnRegistry.php (which columns) |
| 4, 6 | src/Crypto/VaultV3.php (enabled, sealField, finalizeCredential) |
| 5 | functions.php, functions encryptCredentialEntry and setupFirstUserSpecificKey; includes/vault_key_guard.php |
| 9 | includes/vault_reveal.php, function vaultReveal (role level and vaultUserCanAccessClient) |
| 10 | includes/vault_reveal.php (vaultStepUpDue; VAULT_STEPUP_MAX_FAILURES, VAULT_STEPUP_LOCK_SECONDS), includes/security_policy.php (default vault_stepup_minutes) |
| 11, 15 | includes/vault_reveal.php (vaultRevealCount), includes/vault_page_gate.php (vaultAnnounceRateLimited), includes/security_policy.php (default vault_reveal_limit) |
| 12, 16 | functions.php, function decryptCredentialEntry (returns null when locked); includes/vault_reveal.php (vault_locked answer) |
| 13 | includes/vault_reveal.php (AuditService record vault.credential_revealed) |

</details>

### The same flow as text

Top half: saving. Bottom half: pressing the eye or copy button on a credential. The vault v3 branch applies only after an administrator has switched it on from the server.

1. **You:** Save a secret: a mail or API password, or a credential → go to step 2.
2. **RivetIT:** Settings secret or credential vault field? → settings secret: go to step 3; credential: go to step 4.
3. **RivetIT:** Settings secret: with a key file, seal as v3 with its active key (AES-256-GCM); without one, seal as ENC2 with the config.php key; no key, the save is refused (security check) → go to step 7.
4. **RivetIT:** Credential: is vault v3 switched on? → off: go to step 5; on: go to step 6.
5. **RivetIT:** Off (default): encrypt with the vault master key from your unlocked session (AES-128-CBC) (security check) → go to step 7.
6. **RivetIT:** On: write the credential, then convert it to v3 (data key, AES-256-GCM, tied to credential and field) when the session holds the keys; otherwise it stays in the old format until the rewrap (security check) → go to step 7.
7. **Database:** Only ciphertext is stored; the key never is (stored data) → go to step 8.
8. **You:** Press the eye or copy button on a credential → go to step 9.
9. **RivetIT:** Does your role allow credentials, and your department access? (security check) → no: go to step 14; yes: go to step 10.
10. **RivetIT:** Password typed (or sign-in) in the last 15 minutes? If not, ask again. 5 wrong tries lock it for 5 minutes (security check) → ok: go to step 11.
11. **RivetIT:** Fewer than 30 reveals by you in the last 10 minutes? (security check) → no: go to step 15; yes: go to step 12.
12. **RivetIT:** Is the vault unlocked in this session (opened by your password at sign-in)? (security check) → no: go to step 16; yes: go to step 13.
13. **RivetIT:** Decrypt, write who/what/when to the audit trail (never the value), show it
14. **RivetIT:** Refused: not permitted
15. **RivetIT:** Refused; the first refusal in each 10-minute window is logged and administrators are notified once. Further refusals in that window are only refused
16. **RivetIT:** Vault locked: sign in again with your password

## Details

### The pieces

| Piece | What it is | Where |
|---|---|---|
| Key file | Holds every encryption key by id. One key is active; once the key file exists, new settings values are sealed with it. Without the file they are sealed as `ENC2:` with the `config.php` key, and the save is refused if there is no key at all. | `/etc/rivetit/keys.json` by default (see [Keys and escrow](../operators/07-keys-and-escrow.md)) |
| Legacy settings key | The older key from install time. It becomes key `k1` when the key file is made. It still opens older values and is used to derive other keys, including the audit chain key. | `config.php`, `$config_settings_enc_key` |
| Value format | A sealed value reads `v3:<key id>:...`, AES-256-GCM. It is bound to its kind (settings, a user's two-factor seed, the vault key and a few named contexts) but not to the individual settings column. Credential fields in vault v3 are bound to the credential and the field. Older `ENC2:` and `ENC:` values stay readable and move to v3 later. | the database |
| Vault master key | In the default vault, one key encrypts every credential field (AES-128-CBC). | never stored in the clear |
| Personal copy | The master key locked with each user's password (PBKDF2, 100000 rounds). Opened at password sign-in and held in the session, with the browser cookie key needed to open it. | `users` table |
| Company copy | The "canonical" master key, sealed like other settings secrets: with the active key from the key file once the key file exists (v3), or with the `config.php` settings key while it is still in the older `ENC2:` form. It lets a returning user (for example a restored archived user) get a fresh personal copy at the next password sign-in, and lets a passkey sign-in recover the vault. Anyone holding the database and the key that seals it (key file or `config.php`) can open it. Losing the key file without a copy also loses the company copy. It can only be established from an unlocked vault (**Establish from my session** under Vault Encryption). | `settings` table, set from Administration > Settings > Security > Vault Encryption |

What the key file protects (once it exists): mail and API passwords, webhook and single sign-on secrets, integration tokens, two-factor seeds (tied to the user), the company copy of the vault master key, and other stored secrets. The full list of columns is in the code (see the table above); it is not a setting.

### Vault v3 (off by default)

An optional newer vault format, switched on from the server, never by an update. Credential fields become AES-256-GCM sealed with a data key, tied to the credential and field. A write first uses the old format with the session's master key, then converts the row to v3 when the session holds the keys; otherwise it stays in the old format until the rewrap moves it. The data key is wrapped once by the key file (a recovery copy) and once per user with their password (Argon2id). A user's wrap converts at their next password sign-in, only when their old key equals the company copy. Mobile app and API tokens issued before the switch have no data key; those users must sign in again to read v3 fields. Administration > Settings > Security shows whether it is on. Steps to switch it on: [Keys and escrow](../operators/07-keys-and-escrow.md#vault-v3-switch-on-from-the-server).

### Who can read vault passwords

- Someone who copies only the database cannot, with the default vault: they would need a user's password.
- A signed-in person can, through the reveal path above: permission to the department, a fresh password check, the per-person cap, an unlocked vault, and an audit entry.
- Single sign-on sign-ins leave the vault locked. A passkey sign-in unlocks the vault without a password: the key comes from a passkey-wrapped copy kept for that user (database copy plus a browser cookie valid 90 days, or a bootstrap key stored in the database when one is set) or, failing that, from the company copy sealed on the server. If no company copy has been established and no passkey copy opens, the vault stays locked. A person without a local password is not asked for the step-up password.
- Without the company copy, passkey recovery and the restore of archived users cannot work, and the vault v3 `prepare` step is refused.
- An administrator can display the old master key from the Encryption Key Backup card (Maintenance > Backups) by entering their own password. Each display is logged and notified. Five wrong tries in 15 minutes lock the form. A v3 wrap cannot be shown there; use the key file for recovery.
- The time for the password check counts from the last sign-in (including a restored remember-me session) or the last re-entry, so a restored session counts as a fresh entry; its vault is then still locked.
- Exports count every credential against the cap: an export larger than the room left under the cap is refused whole.

### Limits and settings that change it

| Setting | Default | Range | Reference |
|---|---|---|---|
| **Ask for the password again after (minutes)** | 15 | 0 to 1440 (0 never asks) | [Credential vault list limits](../reference/04-users-roles-and-security-a.md#credential-vault-list-limits) |
| **Reveal limit (per user, per 10 minutes)** | 30 | 1 to 1000 | [Credential vault list limits](../reference/04-users-roles-and-security-a.md#credential-vault-list-limits) |

Both are on the Sign-in policy card. The wrong-password lock on the step-up (5 wrong tries, 5 minutes, per session) is fixed. Key panel buttons are described in [Vault and encryption-key panels](../reference/04-users-roles-and-security-a.md#vault-and-encryption-key-panels-actions-no-fields).

### What goes wrong

- "Credential vault is locked for this session": sign in again with your password. Writes are refused while locked, so nothing is saved under an empty key.
- "Two-factor authentication is unavailable for this account": the stored seed cannot be opened, often because the key file is missing after a restore.
- Secrets unreadable after a restore: the key file or `config.php` key was not put back. See [Keys and escrow](../operators/07-keys-and-escrow.md#restore-with-a-missing-key).
- Key file unusable (damaged or wrong): the Encryption keys panel shows "key file unusable". RivetIT does not quietly fall back to the legacy key; values that only the legacy key can open still work, everything else fails.
- Not verified: the exact layout of the key file and the checks the key loader makes on its permissions are in the RivetCore library, which was not read for this page.

### Who can change it

Administrators only. Key changes from the panel are CSRF-protected and written to the audit trail (`crypto.key_added`, `crypto.key_activated`, `crypto.key_retired`, `crypto.rewrap_requested`).

## Related guides

- [Keys and escrow](../operators/07-keys-and-escrow.md)
- [The audit log and the hash chain](06-audit-log-and-chain.md)
- [Credentials, printers and network drives](../31-credentials-printers-and-network-drives.md)
- [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md#vault-key-and-encryption-keys)
- [Backup, update, jobs and server](../93-backup-update-jobs-and-server.md)
- [Users, roles and security settings reference](../reference/04-users-roles-and-security-a.md)
