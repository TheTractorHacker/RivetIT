# Running RivetIT: install, upgrade, back up, recover

For the person who runs the server: installing, hardening, upgrading and rolling back, backups and disaster recovery, keys, the command-line tools and every configuration option.

| Page | What it covers |
|---|---|
| [Install with Docker Compose](01-install-docker.md) | Docker Compose starts two containers: one that runs the web server, PHP, a small Redis and the scheduler loops, and one that runs the database. |
| [Install on a server (bare metal)](02-install-baremetal.md) | `deploy/install.sh` turns a fresh Ubuntu or Debian machine into a RivetIT server in one run. |
| [Server hardening and web routes](03-hardening-and-web-routes.md) | Hardening means closing doors that a normal install leaves open: limiting what PHP may do, keeping the database reachable only from the machine itself, banning addresses that guess passwords, allowing only the network ports you need, and installing security up |
| [Upgrade and roll back](04-upgrade-and-rollback.md) | An update has three parts: new code, new database structure, and a reload so the server uses the new code. |
| [Backup formats](05-backup-formats.md) | RivetIT can make two different backups. |
| [Disaster recovery and the restore drill](06-disaster-recovery-and-drill.md) | A backup on the same disk as the server is lost with the server, so RivetIT can copy each encrypted archive to another place. |
| [Keys and escrow](07-keys-and-escrow.md) | RivetIT seals stored secrets with keys in a key file outside the web folder. |
| [CLI reference](08-cli-reference.md) | RivetIT ships two folders of tools. |
| [Configuration and environment reference](09-config-and-env-reference.md) | RivetIT is configured in three places. |
| [Monitoring Redis and cron](10-monitoring-redis-and-cron.md) | Three things keep a RivetIT server doing its background work: the web process answers, Redis (if used) is up, and cron fires the scheduled scripts. |
| [Agent build host](11-agent-build-host.md) | The endpoint agent is the small program installed on managed computers. |
| [Stress and soak testing (72 hours, agent swarm)](12-stress-and-soak-testing.md) | A stress test shows what happens when many devices talk to your server at once. |
---

This page is generated from the pages in this folder by `tools/build-section-indexes.py` (12 pages). Do not edit it by hand.
