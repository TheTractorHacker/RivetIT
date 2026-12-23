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
2. Create the key file (as root; this runs application code as root, so do it only if you trust the current state of the app folder. A safer tool is being prepared): `sudo php scripts/keys_cli.php generate` then `sudo chown root:www-data /etc/rivetit/keys.json && sudo chmod 0640 /etc/rivetit/keys.json`. The legacy key becomes `k1`; nothing is lost. From now on new writes are v3 and settings are moved lazily as they are read.
3. **Back the key file up offline now**, apart from the database dump and the backup passphrase. Without it, v3 secrets in a restored dump do not open.
4. Move everything at once (optional, it is also lazy): `php scripts/rewrap_cli.php --dry-run`, then `php scripts/rewrap_cli.php` (repeats until a pass changes nothing; resumable; one audit row per column). `php scripts/keys_cli.php status --inventory` shows the result.

Rolling back after step 2: set `$config_crypto_v3_settings = false;` in `config.php` (new writes are `ENC2:` again). v3 values already written are only readable by this release or later, so a downgrade of the code needs them moved back first or a restore from the pre-upgrade dump.

## Rotation

`keys_cli.php add-key` (new active key) -> `rewrap_cli.php --dry-run` -> `rewrap_cli.php` until 0 rewrapped -> take a fresh offline copy -> keep a copy of the old key file as long as the oldest backup you keep (an old database dump still needs the old key) -> `keys_cli.php retire <kid>` (refused while any value still uses it). The panel warns when the active key is 12 months old. The key admin keeps `keys.json.bak-N` copies for undo; they hold key material, delete them after confirming.

## Repairing a removed key

**How you notice:** Administration > Security > Encryption keys shows a red message naming the key, the administrator gets the alert "Stored secrets cannot be opened: a key is missing" after the nightly run, and `sudo -u www-data php scripts/keys_cli.php status --inventory` (in the app folder) lists the values under a key that the file does not hold.

If the page says the key file **cannot be used**, no key is missing: give the file back its owner (`root`), group (the web server's) and mode `0640`, in a folder the web server can enter.

**Keep every older copy of the key file.** The key is in one of these: your copy off the server; `/etc/rivetit/keys.json.bak-<n>`, which the key panel and `keys_cli.php` write before every change; `keys.json.pre-restore-<time>`, which a restore writes. To see which copy holds key `k1`: `sudo sh -c 'grep -l "\"k1\"" /etc/rivetit/keys.json.*'`

**Put the key back** (on the server, as root). Change the values on the first line: the key file, the older copy, the key id from the message, the app folder and the web server's user. Before anything is written, the key from the copy has to open a value sealed with that id (the app does that check as the web server's user; nothing from the app folder runs as root). If no stored value uses the id, add the key's fingerprint as a sixth value: the script adds the key only if it matches (the in-app backup's manifest lists the fingerprints under `keyring`).

<!-- repair-script -->
```bash
sudo python3 -I - /etc/rivetit/keys.json /root/keys-copy.json k1 /var/www/rivetit www-data <<'REPAIR'
import base64, hashlib, json, os, subprocess, sys, tempfile, time
now, old, kid, app, web = sys.argv[1:6]
want = sys.argv[6] if len(sys.argv) > 6 else None

def read(path):
    try:
        with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW), 'rb') as f:
            data = f.read(65536)
        return data, json.loads(data)
    except (OSError, ValueError) as e:
        sys.exit('%s cannot be read as a key file (%s). Nothing was changed.' % (path, e))

data, ring = read(now)
source = read(old)[1]
if kid in ring['keys']:
    print('Key %s is already in the key file. Nothing to do.' % kid)
    sys.exit(0)
if kid not in source['keys']:
    sys.exit('Key %s is not in %s. Nothing was changed.' % (kid, old))
entry = source['keys'][kid]
text = (entry['key'] if isinstance(entry, dict) else entry).strip()
raw = base64.b64decode(text[7:]) if text.startswith('base64:') else bytes.fromhex(text)

probe = ['php', os.path.join(app, 'scripts', 'key_probe.php'), kid]
if os.geteuid() == 0:
    probe = ['runuser', '-u', web, '--'] + probe
r = subprocess.run(probe, input=raw.hex().encode(), stdout=subprocess.PIPE, start_new_session=True,
                   env={'PATH': os.environ.get('PATH', '/usr/bin:/bin'), 'LANG': 'C'}, cwd='/', timeout=300)
answer = r.stdout.decode('ascii', 'replace').split()
if r.returncode != 0 or len(answer) != 4 or answer[0] != 'TRIED':
    sys.exit('The app could not check the key. Nothing was changed.')
tried, opened = int(answer[1]), int(answer[3])
if tried and not opened:
    sys.exit('This is not the key: it opens none of the %d values sealed with %s. Try another copy. Nothing was changed.' % (tried, kid))
if not tried:
    mine = hashlib.sha256(b'rivetit-settings-key-fingerprint|v1|' + raw.hex().encode()).hexdigest()[:16]
    if want != mine:
        sys.exit('No stored value uses %s, so the key cannot be tried. Give its fingerprint as the sixth value; this copy has %s. Nothing was changed.' % (kid, mine))

ring['keys'][kid] = entry
info = os.stat(now)
bfd, kept = tempfile.mkstemp(prefix=os.path.basename(now) + '.before-repair-' + time.strftime('%Y%m%d-%H%M%S-'), dir=os.path.dirname(now))
with os.fdopen(bfd, 'wb') as f:
    f.write(data)
fd, tmp = tempfile.mkstemp(dir=os.path.dirname(now))
with os.fdopen(fd, 'w') as f:
    if os.geteuid() == 0:
        os.fchown(f.fileno(), info.st_uid, info.st_gid)
    os.fchmod(f.fileno(), 0o640)
    f.write(json.dumps(ring, indent=4) + '\n')
    f.flush()
    os.fsync(f.fileno())
os.rename(tmp, now)
print('Key %s is back (it opened %d of %d values tried). The file as it was: %s' % (kid, opened, tried, kept))
REPAIR
```

An old database dump still needs the key it was written with: after retiring a key, keep a copy of the old key file as long as your oldest backup.

Then reload Administration > Security: the message is gone. Run `php scripts/rewrap_cli.php --dry-run` as the web server's user: it must report 0 failed. Then run the rewrap until it moves nothing, and only then retire a key. Save the key file off the server again, and delete the `.before-repair-...` file.

## Credential vault v3 (flag off by default)

Order: key file -> `rewrap_cli.php` -> `vault_v3_cli.php prepare` (data key, wrapped by the key file; needs the canonical vault key) -> `rewrap_cli.php --vault --dry-run` -> `rewrap_cli.php --vault` -> `vault_v3_cli.php enable`.
With the flag on: credential fields are v3; each user's wrap becomes `vw3:` (Argon2id) at their next password login (only when their legacy key equals the canonical key); a password change rewraps the data key; a session holds both the data key and the legacy key; writes are converted to v3 right after they are saved; the mobile token wraps the data key (`api_tokens.token_enc_dek`); share links keep their own per-link key in the URL fragment. API keys keep their legacy wrap and take the data key from the instance wrap. Users.user_outlook tokens and the unifi sync still use the legacy key. Retiring the legacy key is a later step. Tokens issued before the flag was switched on have no data key and must sign in again to read v3 fields.

## Backup and recovery

The in-app zip manifest keeps `settings_enc_key_fingerprint` (formula `rivetit-settings-key-fingerprint|v1|`) and adds `keyring` (kid => fingerprint) and `keyring_active`; the key file is never in an archive. Escrow `keys.json` separately. Restore: `deploy/restore.sh --key-file=<offline copy>` or `deploy/restore_admin_zip.sh --key-file=<offline copy>` installs it (0640) after the import; `--key-file-dest` changes the target. The nightly restore drill checks that the key file here holds every key the backup names and opens a v3 sample secret.
