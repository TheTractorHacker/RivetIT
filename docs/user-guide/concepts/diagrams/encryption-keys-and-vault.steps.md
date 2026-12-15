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
