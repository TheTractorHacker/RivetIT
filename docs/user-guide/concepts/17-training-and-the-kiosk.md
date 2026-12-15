# Training and the kiosk

How an employee takes training on a shared iPad or PC without an account, how their identity is checked, and how the finished record is protected. For administrators and trainers.

## In one minute

A training kiosk is a browser on an iPad or PC that an administrator has set up once. Employees do not sign in with a RivetIT account. They find their name and type a personal 6-digit training PIN.

The device itself is trusted through a secret link that is stored on it as a cookie, and the PIN says who is at the screen. Finishing a course needs the PIN again, plus a finger signature if the course asks for one. For an online-only course the completion is then saved as a record with a certificate number (for a blended course the signature covers the online part and the record follows once the class or evaluation is recorded), and every record event is chained so later tampering shows up in a nightly check. The QR code printed on a certificate opens a separate public page that anyone can use without signing in; it shows only the name, course, dates, certificate number and status (see "Checking a certificate from its QR code" below).

## How it works

![A flow chart: a device is set up and holds a protected token, an employee finds their name and enters a PIN with lockouts, works through lessons and a quiz, signs with the PIN again, and the record is saved into a hash chain that is verified daily](diagrams/training-and-kiosk.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | agent/training_device_setup.php; src/Training/Kiosk/Device/DeviceEnrollment.php |
| 2, 3, 4 | kiosk/index.php; src/Training/Kiosk/Core/KioskAuth.php (cookie names, device checks); src/Training/Kiosk/Device/DeviceLifecycle.php |
| 5 | src/Training/Kiosk/Api (name search); src/Training/Kiosk/Core/RateLimiter.php; setting config_training_kiosk_search_per_min |
| 6, 7 | src/Training/Kiosk/Pin/PinService.php, PinCaps.php, PinHasher.php; src/Training/Kiosk/Core/KioskSettings.php |
| 8 | src/Training/Kiosk/Core/KioskAuth.php, startSession; KioskSettings (idle and maximum) |
| 9 | src/Training/Kiosk/Learn/RunService.php, AttemptService.php, LessonCredit.php |
| 10 | src/Training/Kiosk/Learn/AttestService.php, PinGate.php, SignatureService.php |
| 11 | src/Training/Records/CertIssuer.php; src/Training/Core/Ledger.php |
| 12 | kiosk/certificate.php; src/Training/Records/PublicVerify.php |
| 13 | cron/training_kiosk_cron.php; cron/training_cron.php; src/Training/Core/LedgerVerifier.php |

</details>

### The same flow as text

1. **You:** Set up a device (Training kiosk level 3); its start link is shown once → go to step 2.
2. **Browser:** Kiosk page keeps the link's token in a protected device cookie → go to step 3.
3. **RivetIT:** Device still valid: not revoked, not expired, asset unchanged? (security check) → no: go to step 4; yes: go to step 5.
4. **RivetIT:** Screen says this device is not set up for training
5. **Employee:** Finds their name (searches are rate limited) and types their PIN → go to step 6.
6. **RivetIT:** Not paused, in cooldown or locked, and PIN matches its stored hash? (security check) → paused or locked: go to step 14; wrong PIN: go to step 7; yes: go to step 8.
7. **RivetIT:** Wrong PIN counted; 5 wrong lock for 15 min, the 10th wrong PIN locks until an admin unlocks → try again (until locked): go to step 5.
8. **RivetIT:** Starts a kiosk session: signed out when idle (3 min) or after 60 min → go to step 9.
9. **Employee:** Works through assigned lessons and quiz; reading time and grading are counted by the server → go to step 10.
10. **RivetIT:** Sign to finish: PIN typed again, plus a finger signature if the course needs it (security check) → yes: go to step 11; no: go to step 15.
11. **Database:** Online-only course: completion record and certificate number saved. Blended course: online part saved, record follows after the class or evaluation. Event added to the hash chain (stored data) → go to step 12; go to step 13.
12. **Employee:** Receipt shown (pending for a blended course); assignment closes when complete; certificate can be checked by its public link
13. **Cron:** Cron jobs (installed by default): every 10 min end stale sessions and expire temporary devices; daily the record chain is verified
14. **RivetIT:** Paused, device cooldown or lock: stopped before any try is charged; wait or ask an admin
15. **RivetIT:** Wrong PIN or too little ink: not signed; try again → try again: go to step 10.

### Checking a certificate from its QR code

The QR code on a training certificate opens a public page that answers with the certificate's status. This is the flow behind it.

![A flow chart: someone scans the QR code, the public page checks the request type, the rate limit, the module and page switches and the code format, looks the record up by the hash of the code, re-checks its fingerprint and then shows only the name, course, dates, number and status](diagrams/public-certificate-check.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1, 2, 10, 11, 13 to 15 | verify/index.php; src/Training/Records/PublicVerify.php |
| 3, 12 | src/Training/Certificates/VerifyThrottle.php (hit, clientKey) |
| 4, 6, 13 | verify/index.php (module switch query); src/Training/Automation/AutomationSettings.php, function loadVerify |
| 5, 14 | src/Training/Upstream/CertTokens.php, function wellFormed |
| 7, 8, 15 | src/Training/Upstream/RecordsGateway.php, functions verify and integrity; src/Training/Records/PublicVerify.php, function lookup; verify/index.php |
| 9 | src/Training/Compliance/PairRules.php, function certStatus |

</details>

### The same flow as text (certificate check)

The check is public: it needs no account. Only name, course, dates, certificate number and status can ever be shown.

1. **You:** Scan the QR code; the browser opens /verify/ with the code, no sign-in → go to step 2.
2. **RivetIT:** Is it a plain page request (GET or HEAD)? (security check) → yes: go to step 3; no: go to step 11.
3. **RivetIT:** Under the limit: 240 a minute overall, 20 a minute per visitor? Checked before any database query (security check) → yes: go to step 4; no: go to step 12.
4. **Database:** Is the Training module on? → yes: go to step 5; no: go to step 13.
5. **RivetIT:** Is the code exactly 24 allowed characters? No record is looked up if not (security check) → yes: go to step 6; no: go to step 14.
6. **Database:** Is Answer certificate checks switched on? → yes: go to step 7; no: go to step 13.
7. **Database:** Look up the record by the hash of the code (the code itself is not stored) (stored data) → found: go to step 8; no record: go to step 14.
8. **RivetIT:** Do this certificate's own rows (token, completion and void, if any) still match their stored fingerprints, and are none missing? (security check) → yes: go to step 9; no: go to step 15.
9. **RivetIT:** Work out the status from dates, whether it was voided and whether a newer course version requires retraining → go to step 10.
10. **RivetIT:** Shows Valid, Expiring soon, Expired or Revoked with name, course, dates and number only
11. **RivetIT:** Refused with 405 (method not allowed)
12. **RivetIT:** Try again shortly (429, with a wait time)
13. **RivetIT:** Not available (503): checks or Training off, a database or lookup error, or the Training code missing
14. **RivetIT:** Not found (404): no details shown (also when the record is not for a training course)
15. **RivetIT:** Not available (503); administrators are alerted once a day

*Note: The page starts no session, sets no cookie and runs no JavaScript*

## Details

### Before you start

- Training must be switched on, and the person who sets up devices needs the **Training kiosk** permission at level 3.
- `config.php` must define the settings encryption key. Every PIN hash, setup code, setup slip and kiosk CSRF check is derived from it, so rotating that key invalidates every training PIN and setup code. Device cookies stay valid, because device and session tokens are random values stored as a plain sha256 hash.
- The kiosk works only over https (its cookies use the `__Secure-` prefix, are limited to the /kiosk/ path, and the device cookie lives about 400 days). If a device cookie is cleared, the device needs a new start URL.
- Two cron jobs must be scheduled: `cron/training_kiosk_cron.php` every 10 minutes and `cron/training_cron.php` daily (deploy/install.sh installs both, the daily one at 05:15). The installer also schedules `cron/training_worker.php` (every 10 minutes for Odoo, and daily at 05:40); its daily run clears the old check-page throttle files. They close stale sessions, revoke expired temporary devices, finish expired quiz attempts, clear expired setup codes, sync Odoo PINs and run the nightly chain check. Without them the nightly check never runs and temporary devices expire only when next used. Both use a Redis lock that is skipped if Redis is down.
- The kiosk's own rate limits are kept in the database and do not need Redis. The kiosk answers 404, as if it were off, when the 2.6.93 and 2.6.94 database updates are missing.
- The web server must deny `/kiosk/includes/`. The deployment templates do this (see [Hardening and web routes](../operators/03-hardening-and-web-routes.md)).

### Device setup

- A device is usually an asset (Tablet, Phone, Mobile Phone, Laptop or Desktop) but can be unlisted, and any device can be temporary (up to 30 days).
- The start URL shown after setup is the `/kiosk/?d=<token>` form (Windows kiosk mode needs a plain URL). The server answers it with a redirect to `/kiosk/#d=<token>`. Only the `#d=` form never reaches a server; the `?d=` form reaches the web server and its access log, and the app writes a deprecation line to the PHP error log for each use. Keep the nginx rule that drops the query string from the log, from the deployment templates. See docs/KIOSK_LOG_HYGIENE.md.
- The cookie is `Secure`, `HttpOnly` and `SameSite=Strict`. The kiosk expires any RivetIT staff-session cookies it finds, and device setup ends with a sign-out, so no staff session stays on a kiosk.
- A device stops working at once when it is revoked, its temporary time ends, its asset is archived or retyped, or a personal device's assignment changes.
- Setup choices (on the device, by setup code, by start link, or an MDM **fleet link** with up to 5000 uses and up to 90 days of life) are in [Kiosks, devices, PINs and fleet links](../45-kiosks-devices-pins-and-fleet-links.md). Fleet tablets wait for approval unless the link is set to auto-match and the serial number matches exactly one asset of the link's department. A serial that is already enrolled is refused with 409 `fleet_already_enrolled`.

### PINs

- A PIN is exactly 6 digits. Repeats, runs (123456), repeated pairs and triples, a list of 100 common PINs and the previous PIN are refused.
- PINs are stored as keyed hashes tied to the person, never as the PIN itself. Checking a person who has no PIN costs the same time as a wrong PIN: every PIN check takes at least 800 ms, PIN sign-ins for one person run one at a time (a parallel try answers "busy"), and a setup-code try against a person with no live slip is not charged.
- A person receives a PIN through a printed **setup slip** with an 8-digit code. Slip codes last 7 days by default; device setup codes (10 characters) last 3 days. At most 96 slips at once.
- Lockouts (defaults): 5 wrong PINs lock the person for 15 minutes, and 5 more (the 10th wrong PIN) lock until an administrator unlocks them. If you raise the hard limit above twice the soft limit, the soft lock doubles each time. One device is paused for 10 minutes after 15 wrong PINs in 10 minutes, and sign-in on all devices pauses for 10 minutes after 40. Slower guessing has 24-hour caps. A trainer re-entering their PIN during a session (exit, finalize, evaluate, hand-off) is exempt from the device cooldown and system pause; signing in as a trainer is not. A paused system, a cooldown or an existing lock stops the check before a try is charged.
- Setup-code guessing is capped: more than 10 misses in 10 minutes pauses all device enrollment for 30 minutes.
- Odoo time-clock PINs are off by default. See [PIN lockouts](../reference/07-training.md#pin-lockouts), [Device and system caps](../reference/07-training.md#device-and-system-caps) and [Odoo PIN sign-in](../reference/07-training.md#odoo-pin-sign-in). To unlock someone: [Unlock a PIN or clear a cooldown](../45-kiosks-devices-pins-and-fleet-links.md#unlock-a-pin-or-clear-a-cooldown).

### Sessions

A learner is signed out after 180 seconds without touching the screen (a warning comes 30 seconds earlier, and the server adds 30 seconds of grace) and after 60 minutes in total. Trainers get 300 seconds and 240 minutes. Progress is saved. The kiosk cron job (every 10 minutes) also closes sessions that were left open. See [Session timers](../reference/07-training.md#session-timers).

### Learning and the record

- The server counts reading time for each lesson and grades quizzes, so the browser cannot report a pass. A must-pass quiz that runs out of tries locks the course run until a trainer (at the kiosk, with their PIN) or an agent gives 1 to 5 extra tries or closes the run; a reason of 5 to 255 characters is required.
- Signing to finish needs the PIN again. A finger signature is accepted only as a 1200 by 400 image with enough ink, and the server stores its own re-encoded copy with a checksum.
- For an online-only course, a completion gets a certificate number of the form `LMS-<year>-<six digits>` and, for training courses, a public verify token. Only a hash of the token is stored. For a blended course (a class session or hands-on evaluation not yet recorded) signing attests the online part only: the receipt says pending, and the record, certificate number and closed assignment follow when the other parts are recorded.
- Every record event is appended to a hash chain inside the same database transaction. `cron/training_cron.php` verifies the chain once a day (a deeper check that re-hashes media files on Sundays) and notifies administrators once when it finds a break. An administrator can also run `php scripts/training_ledger_verify.php` from the shell. See [Records, sessions, certificates and reports](../44-records-sessions-certificates-and-reports.md#the-records-ledger).

### The public certificate check

- **Address and code.** The QR code opens `/verify/?t=<code>` on your RivetIT address. The code is 24 characters (letters, digits, `-` and `_`) derived from the server's settings key plus a random value per certificate. Only a hash of it is stored, so the page finds a record by hashing what it was given. Only certificates for training courses carry a code; an acknowledgment of a signed document has none.
- **What it shows.** Name, course, issue date, expiry date (or "No expiry"), the certificate number (labelled "Record no." for an external card), an "External card recorded" tag when it applies, and the status. A revoked certificate shows no expiry date. The page also shows the company name and logo and a time stamp of the check. It never shows scores, signatures, department, email address or the signatory.
- **Statuses.** Valid; Expiring soon (the expiry is within the **"Due soon" window (days)**, default 30); Expired; Revoked (the record was voided, or a newer course version requires retraining). A certificate replaced by a renewal is not a separate status on this page. The page also answers Not found, Try again shortly and Not available.
- **No session, no cookies, no JavaScript.** The page does not load the sign-in or session code and sets no cookie. Its security headers allow only its own stylesheet and images, forbid framing, ask search engines not to index it and tell browsers not to cache or send a referrer. Everything shown is escaped. A language link switches between English and Spanish. Spanish is chosen when the link has `lang=es`, or when Spanish is the first language the browser lists; otherwise English.
- **Rate limits.** 240 checks a minute for all visitors together and 20 a minute for each visitor, counted per clock minute and before any database query; over the limit the page answers 429 with a wait time. Unknown codes count too. The visitor is the connecting address when it is public. Behind a proxy (the connecting address is private, loopback or a listed proxy) it is the `CF-Connecting-IP` header, then the last `X-Forwarded-For` entry. If neither is valid, the per-visitor limit is skipped and only the 240-a-minute cap applies. The overall cap is checked first, and a visitor over their own 20 does not use up the shared budget. An IPv6 visitor is counted by its /64 network. The counters are small files in the server's temporary folder, not Redis. If that folder cannot be used the limit is skipped (the throttle fails open) and one line is written to the error log: the limit protects the server from load, the unguessable code protects the data.
- **If a record fails its fingerprint check.** Only this certificate's own rows (code record, completion and void record if any) are re-hashed, and a missing row also counts as a failure. The page answers "Not available" (503) instead of a status (it does the same if the settings or record lookup fails or the Training code is missing; a code for a non-training record gives Not found), and each administrator gets one notification a day pointing to **Verify now** under the records ledger in Training settings.
- **Switches.** **Answer certificate checks (the QR code on certificates)** under **Certificates** in Training settings turns the page off for every printed QR code; turning Training off does the same. See [Public certificate check](../reference/07-training.md#public-certificate-check) and [Records, sessions, certificates and reports](../44-records-sessions-certificates-and-reports.md#the-public-certificate-check). After the settings encryption key is rotated, codes already printed still verify (the page looks up the stored hash), but a reprint cannot rebuild the code, so no QR code is printed on it.

### What can go wrong

- "This device is not set up for training": revoked, expired or asset changed. Use **New start URL** or set the device up again.
- Everyone is locked out at shift start: the caps count honest typos too; raise the all-devices cap.
- An iPad enrolled in Safari instead of the Home Screen app does not share cookies with it.
- Start links shown only once: if nobody copied it, issue a new one.
- A scanned QR code says "Not available": the certificate check is switched off, Training is off, or a record failed its fingerprint check. "Not found" means the code was cut off or unknown.

## Related guides

- [Kiosks, devices, PINs and fleet links](../45-kiosks-devices-pins-and-fleet-links.md)
- [The learner and trainer experience](../46-the-learner-and-trainer-experience.md)
- [Training administration and Odoo](../47-training-administration-and-odoo.md)
- [Training settings reference](../reference/07-training.md)
- [The audit log and the hash chain](06-audit-log-and-chain.md)
