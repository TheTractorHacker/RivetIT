# Agent build host

How to set up a machine that builds the endpoint agent (the Windows `.exe` and `.msi` files and, optionally, the Linux files) for RivetIT, from the Administration page, without a compiler on the RivetIT server. For the person who runs the server.

## In one minute

The endpoint agent is the small program installed on managed computers. To publish a new version you need its program files. A build host is a Linux machine with Docker that builds them for you. It only makes outgoing requests to your RivetIT server: it asks every minute whether a build is waiting, builds it, and uploads the files. RivetIT checks every file (checksum, file type, architecture and version) before it stores anything. The build host gets its own token that can only ask for builds and upload their files. The setup script gives Docker access to one dedicated account, because Docker access equals root on that machine; nobody else is added.

## Before you start

- A Linux machine with `apt` (Debian or Ubuntu). It can be the RivetIT server itself or a separate machine.
- Root access (`sudo`).
- An `https` address for RivetIT with a certificate the build host trusts. The script refuses `http://` (it sends the token with every request) unless you pass `--allow-http` for a throwaway test server. With `install.sh`, `--skip-tls` leaves a self-signed certificate and the build host is not installed in that case.
- The build host must reach your RivetIT address over `https`, and `github.com` and `raw.githubusercontent.com` (it downloads three pinned files from the RivetCore repository and later the agent source).
- Database steps up to date. The Endpoint agent page checks that the `endpoint_agent_binaries` table (the table behind **Agent binaries**) and the agent settings columns exist. If they do not, it shows only "Run the database update first (Administration, Updates)" until you run the update, including after an upgrade to a release with new database steps.
- Administrator rights in RivetIT.

## Steps: build on the RivetIT server itself

1. Run the setup script as root from the application folder:

   ```bash
   sudo deploy/setup-build-host.sh
   ```

   It asks once whether to continue. Add `--yes` for no questions. `--check` shows what it would do without changing anything (it still downloads and verifies the three pinned files). Options: `--app-dir=<folder>`, `--site-url=https://rivetit.example.com` (default: the base address saved in the application), `--name=<name>`, `--allowed-refs="main v* agent-v*"`, `--rotate-token`, `--no-register`.

2. What it does, in order:
   - installs `docker.io`, `git`, `curl`, `python3` and the tools it needs if they are missing, and enables Docker;
   - creates the system account `rivetit-build` (no password, no login shell, home `/var/lib/rivetit-build-host`) and puts only it in the `docker` group. It warns if the web account is in that group, which would give the web application root on the machine;
   - downloads `build-host.sh`, `build-host.service` and `build-host.timer` from the RivetCore repository at one fixed commit and stops unless each file matches its stored SHA-256 checksum, then installs them root-owned (script in `/opt/rivetit-build-host`, units in `/etc/systemd/system`);
   - creates the build host in the application through the application's own code and writes its token straight into `/etc/rivetit/build-host.conf` (mode 600, owned by `rivetit-build`). The token is never printed, logged or put on a command line;
   - starts `build-host.timer` and runs a connection check as `rivetit-build`.

3. It ends with a summary of what it did. It is safe to run again at any time: it keeps the existing token unless you pass `--rotate-token`, and brings everything else back to the same state.

You can also let `install.sh` do this: `--with-build-host` installs it, `--no-build-host` skips it without asking, and the variable `RIVETIT_WITH_BUILD_HOST=1` or `0` does the same for unattended runs. A run that asks you interactively defaults to no.

## Steps: build on another machine

1. In RivetIT: Administration, Endpoint agent, tab **Agent updates**, card **Build a new version**, then **Add build host**. Give it a name.
2. The page shows the token once, with the exact configuration and commands to copy. Copy the token now: it is shown once and stored in RivetIT only as a salted hash.
3. On the Linux machine, install Docker and git, get the build script, service and timer from the build host guide linked on that card, and save the configuration the page gives you as `/etc/rivetit/build-host.conf` with mode 600.
4. The configuration holds `SERVER_URL` (your address with `/api/v1/build_host`), the `TOKEN`, the `CORE_REPO` address, `ALLOWED_REFS` (default `main v* agent-v*`: the only branches and tags it will build) and `WORKDIR`. The setup script also sets 2 CPUs, 4 GB of memory, a build time limit of 1500 seconds and a request timeout of 120 seconds.

## Build an agent version

1. Administration, Endpoint agent, tab **Agent updates**, card **Build a new version**, **Build on my build host**.
2. Pick the **Build host**, enter the **New version** (three numbers, for example `1.4.2`, optionally with a short suffix; a version that already exists or is lower than the latest is refused) and the **Source (branch or tag)** the build host allows, then click **Build on this host**.
3. The page shows progress through the stages: getting ready, fetching the source, building the agents for Windows x64, Windows ARM64, Linux x64 and Linux ARM64 (the build job asks for all four targets), building the Windows installer (MSI), checking the files, uploading the files.
4. The result stops at "Built, not published" unless you ticked **Publish it automatically as soon as it is built and verified**. Press **Publish** to store the verified files on the server. Optionally choose whether it becomes the version new installers use, and whether to offer it to enrolled agents as an update on the Pilot or Stable ring at a chosen share. An unpublished verified build is dropped after one day.
5. A job that is claimed but gets no status call within 15 minutes, or a running job with no status for 60 minutes, expires and is not retried (request a new build). A queued job that no build host picks up within 60 minutes also expires. Its files are purged.

A build must deliver `rivetit-agent-windows-amd64.exe`, `rivetit-agent-windows-arm64.exe`, `rivetit-agent-windows-amd64.msi` and `SHA256SUMS`. The Linux binaries (`rivetit-agent-linux-amd64`, `rivetit-agent-linux-arm64`), the two `tar.gz` files and `install-linux.sh` are optional: an older build host sends none of them. If sent, they must match the manifest and `SHA256SUMS` and pass the Linux checks.

A Linux update release (the release that Linux devices are offered as a self-update) is created only by a build host **Publish**. It is stored after both Windows files and the MSI, so a failed publish never leaves Linux devices on a half-published version. The Linux file upload in **Agent binaries** hosts files for the install command but does not create an update release.

The token is kept in plain text in `/etc/rivetit/build-host.conf` (mode 600, owner `rivetit-build`). Anyone who can read that file, or who can run `docker` on the machine, can submit builds and upload files. Running the script from a machine with a different host name creates a second build host, because the default name includes `hostname -s`. The pinned checksums and commit live in `deploy/setup-build-host.sh`, so a RivetIT update that changes them needs the script run again. The build host builds whatever branch or tag matches `ALLOWED_REFS` in the `CORE_REPO` repository, so review the source before you press **Publish**.

## Check it worked

- The setup script prints "connection check passed". The host shows as online on the card within a minute.
- `systemctl status build-host.timer` is active. `journalctl -u build-host.service` shows what the last run did.
- A test build completes and reaches "Built, not published".

## Undo

- Take one host out of use: on the card, **Disable** (its waiting and running builds are cancelled and its token stops working), **New token** (the old token stops at once) or **Delete** (removes the host and its build history).
- Remove the build host from this machine: `sudo deploy/setup-build-host.sh --uninstall`. It stops the timer, disables the host in the application, deletes the units, `/opt/rivetit-build-host`, the configuration file and the `rivetit-build` user. Docker stays installed unless you add `--purge-docker`, which removes only the `docker.io` package; images and containers in `/var/lib/docker` are not deleted.

## What can go wrong

| Message | Meaning |
|---|---|
| "checksum mismatch for ..." | A downloaded file does not match the fixed checksum. Nothing was installed. Do not work around it |
| "the site address is http://" | The application is not set to HTTPS-only (`$config_https_only` is off in `config.php`), so the script derived an `http://` address. Switch HTTPS-only on, or pass `--site-url=https://your-site` |
| "could not read the site address from the app" | Pass `--site-url=` |
| "the app could not be asked about build hosts" | The database update has not been run |
| "cannot read ... build-host.conf" | `/etc/rivetit` cannot be searched by `rivetit-build`. The script tries an ACL; otherwise run the `setfacl` command it prints |
| Connection check failed | The machine cannot reach your address over https, or the token was changed: add `--rotate-token` |
| 401 from the server | The token is wrong, disabled or deleted. Repeated bad tokens are slowed to 20 failures a minute per address |
| 429 | Rate limit. The server allows 600 requests a minute per address and 300 a minute per build host |
| Source refused | The branch or tag is not in `ALLOWED_REFS` |

## Details

- Where it fits: the agent source and build live in the RivetCore repository. The build host fetches that source, builds in Docker, and uploads files to `/api/v1/build_host/` (poll, status, upload, complete). Uploads go in chunks of up to 1 MiB. The server accepts only the named files, and the token opens nothing else.
- Publishing, rings and rollout percentages are explained in [Administration: endpoint agent](../56-administration-endpoint-agent.md) and the settings in [Endpoints and RMM settings reference](../reference/08-endpoints-and-rmm-a.md).
- A GitHub-hosted build and uploading a file by hand are the other ways to publish an agent version; they are on the same card.
- The scheduled job `agent_build_check.php` follows a build started from the card and publishes it when you asked it to; the bare-metal installer schedules it every 5 minutes. The Docker setup does not schedule it.
- Not verified: building and installing on a real Windows computer, and the build host on a non-Debian system. The pinned commit and checksums are in the script header and change with each script update.

## Related guides

- [Install on a server (bare metal)](02-install-baremetal.md)
- [Server hardening and web routes](03-hardening-and-web-routes.md)
- [Upgrade and roll back](04-upgrade-and-rollback.md)
- [Administration: endpoint agent](../56-administration-endpoint-agent.md)
- [Endpoints and RMM settings reference](../reference/08-endpoints-and-rmm-a.md)
- [Endpoint agent: installing and fleet](../51-endpoint-agent-installing-and-fleet.md)
