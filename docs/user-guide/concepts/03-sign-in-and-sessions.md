# Sign-in and sessions

How RivetIT decides who you are when you sign in, what slows down someone who is guessing, and how long you stay signed in. This chapter is for administrators and anyone who has to explain why a sign-in was refused. The employee portal and guest links are in [Employee portal and guest links](04-portal-and-guest-access.md).

## In one minute

You sign in with an email and password, a passkey, or your company's single sign-on. RivetIT checks that the address is not being used to guess passwords, checks the password, and then asks for a second proof (a 6-digit code or a recovery code) when your account has one. Only then does it start a session, which is the "you are signed in" state kept in a cookie in your browser.

A session ends on its own after a period of inactivity and after a maximum length, whichever comes first. It also ends when you sign out, when you sign it out from the Active sessions list, or when an administrator changes your password or disables or archives your account. Every failed attempt is counted; when a limit is reached, further attempts are refused for a while.

## How it works

![A flow chart of a password sign-in: the address block, the sign-in limits, the password check, the choice between staff and department login, the two-factor step, and the start of the session](diagrams/sign-in.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2 | login.php (address lockout near the top; rivetLoginAddressFailures and rivetLoginAddressRelief in includes/redis_guards.php) |
| 3 | login.php (429 answer, one log row per address per 10 minutes) |
| 4 | includes/redis_guards.php, function rivetLoginThrottle (30 per address, 10 per account and address, 60 password failures per account, all in 5 minutes) |
| 5, 6 | login.php (password_verify, secDummyPasswordVerify in includes/security_policy.php) |
| 7, 8 | login.php (role choice step, pending login lasts 120 seconds) |
| 9 | login.php, includes/security_policy.php (secRememberMeMaySkipMfa) |
| 10 | login.php (TOTP and recovery code), plugins/totp/totp.php (verifyOnce), includes/security_policy.php (secRecoveryCodeConsume), includes/redis_guards.php (rivetWebMfaGate, budget 10) |
| 11 | includes/security_sessions.php (secSessionStart, secSessionRegister) |
| 12, 14 | includes/security_policy.php (secMfaEnforcementState, secMfaGate) |
| 15 | login.php (portal MFA step: 300 seconds, 5 attempts) |
| 16 | login.php (portalCompleteLogin) |

</details>

### The same flow as text

Passkeys and company single sign-on skip the password step and are described under Details.

1. **You:** Open the sign-in page and send your email and password → go to step 2.
2. **RivetIT:** Has this exact address failed 15 times in 10 minutes, or has its whole IPv6 /64 failed 60 times? (security check) → yes: go to step 3; no: go to step 4.
3. **RivetIT:** Refused with a 'blocked, try again later' answer (no wait time); the block is logged
4. **Redis and Database:** Too many tries for this address, this account or this pair in 5 minutes? (security check) → yes: go to step 3; no: go to step 5.
5. **RivetIT:** Check the password. An unknown email costs the same time as a known one. (security check) → wrong: go to step 6; right: go to step 7.
6. **RivetIT:** "Incorrect username or password." The failure is logged
7. **RivetIT:** Staff account, department login, or both? → both: go to step 8; staff: go to step 9; department: go to step 15.
8. **You:** Both: choose Log in as Agent or Log in as Department → agent: go to step 9; department: go to step 15.
9. **RivetIT:** Staff with two-factor: is a trusted-device cookie allowed to stand in? (security check) → no: go to step 10; yes, or no two-factor: go to step 11.
10. **You:** Type the 6-digit code or a recovery code (2 minutes without an attempt ends the step); 10 wrong codes in 5 minutes lock the account (security check) → code accepted: go to step 11.
11. **RivetIT:** Start the session: new session id, idle and maximum-length clocks, Active sessions row → go to step 12.
12. **RivetIT:** Required two-factor, not set up, grace over? (security check) → no: go to step 13; yes: go to step 14.
13. **RivetIT:** You land on your start page
14. **RivetIT:** Only your own account pages (where you set up two-factor) open until it is done; everything else redirects there
15. **You:** Department login with two-factor: 6-digit code, 5 tries within 5 minutes (security check) → code accepted, or none set: go to step 16.
16. **RivetIT:** Department portal opens

## Details

### Limits on guessing

| Limit | Value | Notes |
|---|---|---|
| Address block | 15 failed sign-ins from one address in 10 minutes. For an IPv6 client the failures of the whole /64 are also added up and that network is blocked at 60. | Applies to sign-in attempts (POST) only, so the page itself always opens. An address that has signed in to that same account before is let through to the account's own limits. |
| Per address | 30 password attempts in 5 minutes | The second-factor step does not spend this budget. |
| Per account and address | 10 attempts in 5 minutes | Stops a guesser at its own address without locking the real user out. |
| Per account, passwords | 60 failures in 5 minutes | Guards against guessing spread over many addresses. |
| Per account, second factor | 10 wrong codes in 5 minutes | Web and mobile counted together. Recovery codes share this budget. |
| Second-factor step lifetime | The code step expires after 2 minutes (staff) or 5 minutes (department) without a code attempt. Each wrong code restarts that window. Department steps also end after 5 wrong codes. | The account-wide limit of 10 wrong codes in 5 minutes applies to both. After expiry you sign in again. |

Counts come from the sign-in log in the database, so they still hold when Redis is off. The faster per-address counters use Redis and fall back to a local counter when it is down; that counter is per web process, so with several PHP workers or hosts it is weaker than with Redis. The throttle (per address, pair, account, second factor) answers 429 with "Too many sign-in attempts. Please wait a few minutes and try again." and a `Retry-After` header. The address lockout answers 429 with "Your IP address has been blocked due to repeated failed login attempts. Please try again later." and no `Retry-After`. The wrong-password message is the same for an unknown email and a known one, and takes the same time.

The mobile app and API sign-in have their own, tighter limits. In 5 minutes: 5 failures per account-and-address pair, 25 per address. An address not recognised for the account is refused once the account has 25 failures in total. An address that some account has signed in from may collect 100. Failures beyond the 4th also add a delay of up to 1.5 seconds.

Passkey sign-in is not covered by the address lockout, the throttle or the second-factor limit. A bad passkey assertion only writes a "Login Failed" row in the log.

### Second factor, recovery codes and passkeys

- **Authenticator code.** A 6-digit time-based code. The code for the step before and the step after the current 30-second one is also accepted, and a code can be used only once.
- **Recovery codes.** Ten single-use codes, each 10 characters shown as `xxxxx-xxxxx`. Only a hash is stored. Making a new set cancels the old ones. Using one writes an audit entry and emails the account owner (when mail is set up). The sign-in screen shows how many are left only when 3 or fewer remain.
- **Who must have a second factor.** The policy **Who must use two-factor** is *Nobody*, *Administrators* or *All agents*, with a grace period (**Grace period**, 0 to 90 days, default 7). Logins whose sign-in method is not a local password (department logins using Entra, OpenID Connect or Odoo) are exempt. Staff who use company SSO are not exempt: the same rule, grace period and code step apply to them. The per-user "require two-factor" flag has no grace period, so a person with the flag and no authenticator is sent to set one up at once. See the [sign-in policy settings](../reference/04-users-roles-and-security-a.md#sign-in-policy-form) and [Who must use two-factor](../reference/04-users-roles-and-security-a.md#who-must-use-two-factor).
- **Passkeys.** The **Sign in with a Passkey** button needs no email and no password. The browser picks the passkey; RivetIT checks the signature, that the passkey is for this site, and that the device confirmed the person (user verification is required). It signs staff in without asking for a code. Passkeys are set up under **Account → Security** (see [Your account](../02-your-account.md)). The "who must use two-factor" rule counts only an authenticator app, not a passkey, so a required person with only a passkey is still sent to set up an authenticator app after sign-in.
- **Login key.** When [Login key](../reference/04-users-roles-and-security-a.md#login-key) is on, staff sign-in is hidden: without the key a correct staff password looks exactly like a wrong one, and the passkey button is refused too. Department logins are not affected and still work at the bare URL. After signing out, a short-lived cookie (15 minutes) lets you reach the page again without the key in the address.

### Trusted device ("Stay signed in")

Ticking **Stay signed in** (or **Remember Me** on the code step) gives the browser a long-lived cookie. RivetIT stores only a hash of it.

- At the next sign-in the cookie replaces the second-factor code for that person, unless they are an administrator or have access to the credential vault. For those two groups it never replaces the code unless **Allow remember-me to skip two-factor** is on (off by default). See [Allow remember-me to skip two-factor](../reference/04-users-roles-and-security-a.md#allow-remember-me-to-skip-two-factor).
- It also restores a session silently after an idle or maximum-length sign-out, for anyone it is allowed for, including people who have no second factor. Because of that, a trusted device can keep you signed in longer than **Maximum session length**.
- Lifetime is **2FA Remember Me Expire**, at least 30 days ([2FA Remember Me Expire](../reference/04-users-roles-and-security-a.md#2fa-remember-me-expire)). The silent session restore replaces the cookie value each time, so a copied cookie restores a session only once. The cookie checked at password sign-in is not replaced and keeps standing in for the code until it expires or is deleted.
- Signing out and a password change delete the trusted-device token. A session signed out from the Active sessions list loses its token when that browser next makes a request. To cut all trusted devices at once use the revoke remember-me tokens button or change the password.

### Sessions

| Setting | Default | Range | Reference |
|---|---|---|---|
| **Idle timeout** | 480 minutes (8 hours) | 5 to 129600 | [Idle timeout](../reference/04-users-roles-and-security-a.md#idle-timeout) |
| **Maximum session length** | 20160 minutes (14 days) | 60 to 129600 (90 days) | [Maximum session length](../reference/04-users-roles-and-security-a.md#maximum-session-length) |

Whichever limit is reached first ends the session. Background requests (a page that only polls, an event stream) do not count as activity. The session cookie is HttpOnly, Secure when **HTTPS only** is set in the settings, and SameSite Lax, and its life equals the maximum length. Each sign-in is listed as a row on **Account → Security**, with address, browser and last seen. You can sign out one row or all of them. A signed-out session is refused at its next request and the person sees the reason ("signed out after a period of inactivity", "reached its maximum length" or "signed out from another place"). Rows are removed after 30 quiet days.

When staff change their own password every session is signed out, this browser included, and every remember-me token is deleted, so you sign in again. A department contact who changes their password keeps the current session and loses the others. An administrator reset signs out all of them.

Staff sign-ins by company SSO and passkey do not start the idle and maximum-length clocks or the Active sessions row at sign-in; they are created on the first request.

### Company single sign-on (Microsoft Entra, OpenID Connect, Odoo)

These are for department (portal) logins. Staff can use OpenID Connect only when **Let agents sign in with company SSO** is on, no login key is required, an administrator has linked their account to the provider identity, and their role is not an administrator role.

- Each sign-in starts at RivetIT, goes to the provider, and returns with a one-time code. OpenID Connect and Odoo transactions are valid for 5 minutes, single use, and use PKCE. Microsoft Entra uses a single-use state and nonce but has no 5-minute limit and no PKCE.
- OpenID Connect: the account is found by the provider's issuer and subject, never by email, except that **Link logins on first sign-in by email** may link a blank login once, and only when the provider says the email is verified (unless that requirement is switched off).
- Microsoft Entra: the account is found by tenant ID plus object ID. The login's tenant ID must be set by an administrator; the first sign-in from that tenant whose sign-in name equals the login's email binds the object ID. Accounts from personal Microsoft accounts are refused.
- Odoo: the Odoo employee ID is matched to a linked login.
- Staff who have a local second factor still enter their code after company SSO. Department logins that use SSO have no code step here, because the provider does it.
- Microsoft Entra portal sign-ins log only successes; failed Entra attempts and their reasons are not logged. OpenID Connect and Odoo failures are logged, at most 10 per address per 5 minutes.
- Starting an SSO sign-in is limited to 20 per address per minute (OpenID Connect).

Settings are on the Identity provider page ([Identity provider](../reference/04-users-roles-and-security-a.md#identity-provider) and [OpenID Connect switches](../reference/04-users-roles-and-security-a.md#openid-connect-switches)). Set-up steps are in the [sign-in security and single sign-on guide](../81-sign-in-security-and-single-sign-on.md).

### What goes wrong

- "Incorrect username or password." is the only answer for a wrong password, an unknown email, a disabled or archived account, a switched-off portal and a missing login key. Check the sign-in log (**Login** entries) to see which.
- A password reset or sign-in cleanup that seems not to run: the Active sessions purge (30 quiet days), remember-me token cleanup, shared-item cleanup and the wiping of password reset links all run in the scheduled job (cron, every 5 minutes) and only when cron is enabled.
- A whole office is waiting: many people behind one address can spend the per-address budget on names nobody has used from there before. People who signed in from that address within 30 days are let through to their own limits.
- A person is stuck on "Two-factor authentication is unavailable for this account": the stored second-factor seed cannot be read. An administrator must reset their two-factor ([Require MFA and reset it](../80-users-roles-and-department-logins.md#require-mfa-and-reset-it)).
- Signed out earlier than expected: check **Idle timeout** and **Maximum session length**; the shorter wins.

### Who can change it

Only administrators (a role with Admin access) can change the sign-in policy, session limits, login key and identity provider settings. People manage their own passkeys, authenticator app, recovery codes and Active sessions.

## Related guides

- [Employee portal and guest links](04-portal-and-guest-access.md)
- [Sign-in security and single sign-on](../81-sign-in-security-and-single-sign-on.md)
- [Your account](../02-your-account.md)
- [Users, roles and department logins](../80-users-roles-and-department-logins.md)
- [Users, roles and security settings reference](../reference/04-users-roles-and-security-a.md)
