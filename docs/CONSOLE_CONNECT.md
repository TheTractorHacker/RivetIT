# Rivet Console: the Connect button without a second sign-in

The **Rivet Console** is an optional Windows desktop app (the `rivetconsole://` protocol, project
[rivet-console](https://github.com/TheTractorHacker/rivet-console)). With it installed on a technician's PC, **Connect** on an asset or device opens
the MeshCentral session in the app with no second MeshCentral login, the way a commercial remote tool does. It is **off by default**: until an
administrator switches it on, nothing about the console is shown, sent or stored, and the stock MeshCentral launch behaves exactly as before.

Everything that decides anything lives in RivetCore (1.0.0-rc.82): the single-use launch code, the public redeem and events routes, the
audit rows, the settings validation and the per-session report. RivetIT adds the settings card, the two public routes, the Connect buttons and
this page. It adds **no new permission**: who may connect, the department limits, step-up and the audit trail are those of the MeshCentral
launch (`rmm.remote.launch`, plus `rmm.remote.manage` and the remote-tools switch for terminal and files).

## How it works (one paragraph)

A technician clicks Connect. The page asks the server for a launch with `console=1`. Core runs every normal check, then mints a **single-use
code** (valid 60 seconds, stored only as a hash) and returns `rivetconsole://connect?v=1&origin=<your public https address>&code=<code>`. The
page opens that link (the console starts) and also shows **Open Rivet Console**, **Download Rivet Console**, **Open in browser instead** (the
stock MeshCentral link) and **Try again** (a new code; an old one is never reused). The console POSTs the code to
`<origin>/api/v1/endpoint_console/redeem`, gets the MeshCentral sign-in for that technician and that device, and later reports session start
and end to `/api/v1/endpoint_console/events`. The code is never in the download link, a log, the audit text or the database in clear.

## Admin setup

1. **MeshCentral** must already work with the RivetIT launch (the MeshCentral setup on Administration > Endpoint agent). The console needs an
   **https** MeshCentral address; an `http://` one is refused (409 `not_configured`, audited). Mesh accounts, device groups and rights are
   created by an operator in MeshCentral; RivetIT does not create them (a technician needs an existing Mesh account matching the account
   template; contractors and portal users get none).
2. **Install the Rivet Console** on technician PCs (Windows). Download it from the rivet-console releases page, or host the installer yourself
   and put its address in *Download link*.
3. **Settings:** Administration > Endpoint agent > Remote tab > **Rivet Console** card (administrators only; saving is audited):
   * **Offer the Rivet Console on the Connect button** (`remote_console`, Core's switch, default off).
   * **Public address of this site** (`console_public_url`): the `https://host[:port]` that technician PCs can reach this site at. Bare origin
     only: no path, query, user name or fragment (Core shows its own error text). It is **never** taken from the request's Host header. Until it
     is set, console launches are refused and the card says so.
   * **Download link** (`console_download_url`, this edition's own setting): https only, no query, fragment or user name, never a launch code;
     empty means `https://github.com/TheTractorHacker/rivet-console/releases/latest`.
4. Turn the switch on. Technicians who reload the page now see the console behaviour on Connect; everyone else is unchanged.
5. Turning the switch off restores today's behaviour for everyone at once. Changing the MeshCentral address later means technicians approve
   the new address once in the console.

Direct mode (the console signing in to MeshCentral without a RivetIT launch) is **off** by default and is set per PC by an administrator through
a Windows policy. Real enforcement is on the MeshCentral side: give technicians' Mesh accounts no usable password so that a RivetIT launch is the
only way in. A "notify" client policy is a banner shown to the technician; it does not notify the person at the device. An "approve" policy is
currently a refusal.

## Switching it off

With the switch off the two routes answer `404` (JSON, `no-store`) from a state-file check, before any module is built. **Accepted loss:** a console
session already running when the switch is turned off cannot send its end-of-session report (`/events` is closed too), so that one session has a
start record in the audit log and no end record. Redeems of unused codes also fail from that moment; a technician simply uses **Open in browser
instead** or switches it back on.

## Deploying

Install the new package **before** the database update: run `composer install --no-dev` so that `rivet/rivet-core` 1.0.0-rc.82 is on disk, then
Administration > Updates (or `scripts/update_cli.php --update_db`). DB step 2.6.251 runs Core migration 0058 and does not advance if the package is
not installed yet (it retries). `deploy/update.sh` / `update_cli.php` already runs composer first.

## Where Connect is wired

The asset page's RMM panel (Remote button), the endpoint device page (Remote session) and the Remote tab's Mesh card (Desktop, Terminal, Files).
The older per-link Connect dropdown for third-party RMM integrations (and the legacy asset page that uses it) is unchanged: it keeps the stock tab-opening launch and never uses the console.

## Web server and network

The two routes are plain API paths, so the shared routes file already serves them (`location /api/v1/` -> `api/v1/index.php`); **no new nginx
location is needed**, and nothing in `deploy/` changes. Check these on the server (do not rely on defaults):

* **TLS and the proxy.** The routes answer `403 tls_required` unless the request is https, or arrives from a proxy on this host or a private
  network that sets `X-Forwarded-Proto: https` (the rule the agent API uses). A TLS-terminating nginx on the same host that passes
  `fastcgi_param HTTPS on` (or a front proxy on a private address that sets `X-Forwarded-Proto https`) is enough. A forged
  `X-Forwarded-Proto` from a public address does not count.
* **Pass the scheme.** In the vhost that serves the site, tell PHP the scheme the client used, for example `fastcgi_param HTTPS $https if_not_empty;` plus
  `fastcgi_param HTTP_X_FORWARDED_PROTO $scheme;` (or `proxy_set_header X-Forwarded-Proto $scheme;` on a front proxy). Use `$scheme`, never a fixed
  `https`, so a request that really arrived over plain http is still refused.
* **Client address and rate limits** are per address (Core: 20 redeems a minute; RivetIT adds a ceiling of 60 requests a minute per address, an IPv6 /64 counting as one, over both routes including `/events`; over either, `429` with `Retry-After`). Set Administration > Security >
  *Network path* (proxy hops / Cloudflare) so the address is the technician's, not the proxy's; otherwise every technician shares one budget.
* **Never log the request body.** It is a credential. nginx does not log bodies by default; make sure no `log_format` of yours uses
  `$request_body`, and that no WAF or APM agent captures bodies for `/api/v1/endpoint_console/`.
* **No CORS** is sent for these routes (the caller is a desktop app, not a page).
* **Firewall.** Technician PCs must reach `console_public_url` (443) and the MeshCentral server. Nothing else is needed; no inbound port to
  the PC.
* If you restrict the API to some networks, remember the console calls from the technician's PC, which may be off the office network.

## Troubleshooting

| Symptom | Likely cause |
|---|---|
| Connect shows "The Rivet Console is not configured..." | `console_public_url` is empty, or the MeshCentral address is not https. |
| Nothing opens, panel stays | The console is not installed (use **Download Rivet Console**), or the browser blocked the protocol prompt (use **Open Rivet Console**, which is a fresh click). |
| Console says "link expired or already used" | The code is single use and lasts 60 seconds. Use **Try again**. |
| `403 tls_required` in the console log | The request reached PHP as plain http. Fix the proxy header or `fastcgi_param HTTPS on` (see above). |
| `429 rate_limited` for every technician | The client address is the proxy's: set the Network path setting. |
| Connect works but the console cannot sign in | The technician has no matching Mesh account, or the MeshCentral login key changed. The stock "Open in browser instead" shows the same MeshCentral side. |
| Page shows nothing about the console | The switch is off (or the page was loaded before it was switched on: reload). |

## Verified and not verified

Verified on a scratch install (real RivetCore rc.82, scratch MariaDB, `php -S`, stand-in MeshCentral health endpoint, curl as the fake console):
settings validation and audit, switch off equals the old answer and page markup, mint, redeem once, second redeem refused, method / content type /
bad JSON / no-store / no CORS, rate limit (with Redis), the TLS rule through a local proxy header on a production-like server, no code in any
table, log or page, and the browser script's behaviour (a fake DOM under node). See `tests/console_connect_live.php` and
`tests/console_launch_js_test.js`.

**UNVERIFIED** (needs a real Windows PC and a real MeshCentral over https):
* the real Rivet Console app opening from the link and signing in; the Windows protocol-handler prompt in Chrome, Edge and Firefox (Firefox may
  show its own "cannot open this address" page when the app is not installed);
* a full redeem over a real TLS terminator with an https MeshCentral (the scratch run used a plain-http stand-in with the lab switch
  `EA_ALLOW_INSECURE_HTTP`);
* the events route with a real console report (only the 401 and bearer paths were exercised);
* browser user-activation timing across browsers (the launch call normally returns well inside the short window; the **Open Rivet Console**
  button is the guaranteed fresh click).
