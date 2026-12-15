# Stress and soak testing (72 hours, agent swarm)

How to load-test a RivetIT server with hundreds of pretend devices for hours or days, and what to watch while you do. For the person who runs the server. This is a test tool, not for production use.

## In one minute

A stress test shows what happens when many devices talk to your server at once. A soak test does the same for a long time (here, 72 hours) to find slow leaks and queues that only grow after days. RivetIT ships a script, `deploy/stress/agent_swarm.sh`, that starts many small Docker containers on one machine. Each container runs the real Linux agent and counts as its own device, with its own hostname and machine ID. You run the script on a separate small machine, never on the server you are measuring. The aim is to learn where your server starts to struggle before real devices do. The result is a number you decide, not a pass or fail: this test has no built-in pass criteria.

## How it works

![Flow of a swarm test: set up the server and a test VM, start containers in batches, sample for 72 hours, then clean up](../concepts/diagrams/stress-swarm-test.png)

### The same flow as text

1. **You:** On the server: create a test department and a fleet token for many machines → go to step 2.
2. **You:** On a separate VM: install Docker, copy the Linux agent and the script → go to step 3.
3. **Swarm script:** plan: print the container ceiling for this VM → go to step 4.
4. **Swarm script:** up: refuse a non-https server, an empty token file or an agent that does not run on this host (security check) → go to step 5.
5. **Swarm script:** Copy token owner-only; give each container its own hostname and machine-id (stored data) → go to step 6.
6. **Swarm script:** Start containers in batches; each enrolls with the token; a failed enrollment is retried after a random wait → go to step 7.
7. **RivetIT:** Devices appear in Agent Fleet and check in (outside service) → go to step 8.
8. **You:** Fleet healthy at this size? → yes: add more with up --count: go to step 6; no: go to step 12; enough: go to step 9.
9. **Swarm script:** sample: append one CSV row per interval for the whole test (start it with the first batch), with an optional web probe → go to step 10.
10. **You:** Watch the server for 72 hours and compare with the CSV → go to step 11.
11. **Swarm script:** down: remove containers and the stored token copy (devices stay enrolled) → go to step 13.
12. **You:** Stop adding devices and investigate the server
13. **You:** Retire or revoke the test devices on the server, then revoke the token

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | deploy/stress/agent_swarm.sh (header comment); includes/rmm_add_device_ui.php, Advanced section of Add device |
| 3 | deploy/stress/agent_swarm.sh, function cmd_plan |
| 4 | deploy/stress/agent_swarm.sh, function cmd_up (checks at the top) |
| 5 | deploy/stress/agent_swarm.sh, function cmd_up (token copy, entrypoint script) |
| 6 | deploy/stress/agent_swarm.sh, function cmd_up (docker run loop, enroll retry in the entrypoint) |
| 9 | deploy/stress/agent_swarm.sh, function cmd_sample |
| 11 | deploy/stress/agent_swarm.sh, function cmd_down |
| 13 | 51-endpoint-agent-installing-and-fleet.md (Rotate, Revoke, Retire); 56-administration-endpoint-agent.md (Enrollment tokens) |

</details>

## Before you start

- A RivetIT server with the Endpoints module on and **Allow Linux devices to enroll** on (Administration > Endpoint agent > Overview; on by default). If it is off, new Linux devices are refused. Make a department only for this test, so the devices can be found together.
- A separate small Linux VM with Docker, `curl` and `nproc`, and a login that can write `/var/lib/rivet-swarm` (the script falls back to `~/.rivet-swarm`). Do not use the server under test.
- The Linux x64 agent program file (`rivetit-agent-linux-amd64`) on the VM, marked executable. Get it from the download route of the Linux install command, or from the build host or release files. The files are published under **Administration > Settings > Endpoint agent > Agent updates** and listed on **Add device** under **Hosted on this server**.
- A server address that starts with `https://`. The script refuses anything else.
- A role that may create enrollment tokens for the test department, or an administrator. Reading the **Performance and capacity** card needs an administrator.

## Steps

1. **Make the token.** In **Managed devices > Devices > Add device**, choose the test department, open **Advanced: how long the token works, how many machines**, set **Machines it may enroll** above the number of devices you plan (the field accepts 1 to 5000) and **Token lifetime (hours)** longer than your ramp-up (it cannot exceed **Longest enrollment token life**, see [Endpoint agent settings](../reference/08-endpoints-and-rmm-a.md)). Choose **Linux** and press **Create install command**, then copy the token out of the command at once. It is shown once, and each press creates a new token. Add device starts at 24 hours and 1 machine, so raise both; the longest allowed life is 72 hours by default (up to 720), which limits your ramp-up time. Save the token alone in a file on the VM, for example `fleet.token`.
2. **Check the VM ceiling.** Run `deploy/stress/agent_swarm.sh plan`. It prints the number of containers this VM can carry, limited by RAM, CPU and process IDs, and says to start at 10 percent of it.
3. **Start a small batch.**

   ```bash
   deploy/stress/agent_swarm.sh up --server https://rivetit.example.com --token-file ./fleet.token --agent ./rivetit-agent-linux-amd64 --count 25
   deploy/stress/agent_swarm.sh status
   ```

   Check that **Agent Fleet** shows the devices online.
4. **Ramp up.** Run `up --count N` again to add more (new containers are numbered after the existing ones). Go in steps, for example 100, then more. Note the size at which check-in time, PHP-FPM workers or MariaDB threads start to hurt. The **Performance and capacity** card on the Agent Fleet page ([Installing the agent and fleet](../51-endpoint-agent-installing-and-fleet.md)) is the place to read capacity advice.
5. **Soak.** Run the sampler under `nohup` or `tmux` for the whole test. It can start with your first batch and run in parallel with the ramp-up:

   ```bash
   nohup deploy/stress/agent_swarm.sh sample --out swarm.csv --interval 60 --probe https://rivetit.example.com/ &
   ```

   On the server, also watch PHP-FPM status, MariaDB `Threads_running` and its slow log, and disk growth of the metric history tables.
6. **Optional chaos.** Restart a batch of containers with `docker restart`, stop the server for a few minutes and watch the devices reconnect, or publish an agent update to the pilot ring. By default the swarm agents run with updates switched off; add `--allow-self-update` to `up` to let them take updates.
7. **Finish.** Run `deploy/stress/agent_swarm.sh down`. Then, on the server, on the server retire or revoke each test device (**Administration > Endpoint agent > Overview > Devices**, or the device's asset **Manage** menu > **Retire device** / **Revoke device**). Remove the linked assets if you want them gone (they go to Asset Trash). Then revoke the token in **Administration > Settings > Endpoint agent > Security and policy > Enrollment tokens > Revoke**.

## What is measured

`sample` appends one row to the CSV every interval (default 60 seconds). It is safe to stop and restart: it appends. The columns are:

| Column | Meaning |
|---|---|
| `time_utc` | When the row was taken. |
| `containers`, `running`, `restarting` | Swarm containers in total, running, and restarting. |
| `agent_cpu_pct`, `agent_mem_mib` | CPU and memory used by all swarm containers together. |
| `host_load1`, `host_mem_avail_mib`, `host_swap_used_mib` | Load, free memory and swap on the load-generator VM. |
| `probe_http`, `probe_ms` | HTTP status and time in milliseconds of one request to the `--probe` address (10 second limit). On failure `probe_http` is `000` and `probe_ms` is the time until curl gave up (about 10000 on a timeout, near 0 on a refused connection). The probe skips TLS certificate checks. Empty without `--probe`. |

The CSV measures the load generator and one web request. It does not measure the server's internals: those you read on the server itself (step 5).

## How to check it worked

- `status` shows all containers running, few or none restarting, and the enrolled count rising. `status` counts containers and, for the first 200 running ones, whether the enroll marker file exists. It does not prove check-ins reached the server; use Agent Fleet for that.
- Agent Fleet shows the same number of devices online.
- `swarm.csv` gains a row every interval.

## How to undo

`down` removes every swarm container and the stored copy of the token on the VM. It leaves the copied agent and entrypoint in the shared directory. The devices stay enrolled on the server and keep checking in until you retire or revoke them there. Revoking the token does not revoke devices that already enrolled. Do both (step 13).

## Details

- **Limits.** `plan` assumes about 25 MB and 3 percent of a core per container, and keeps 20 percent of free RAM for the system. Each container is capped at 40 MB, 0.10 CPU and 64 processes by default (variables `SWARM_MEM_MB`, `SWARM_CPUS`, `SWARM_PIDS`). Containers start in batches of 20, 3 seconds apart (`--batch`, `--delay`). The script's own estimate is roughly 250 devices for 4 vCPU and 8 GB, and 500 for 8 vCPU and 16 GB.
- **Names and settings.** `SWARM_PREFIX` (default `rivet-swarm`) names the containers and their label; `SWARM_IMAGE` (default `alpine:3.20`) is the image. `--ca` passes a CA file for a server with a private certificate.
- **Security.** The token copy on the VM is owner-only and shared read-only with the containers, which run as root and can read it. The `sample` probe uses `curl -k`, so it does not check the server certificate. The token is a credential: use a short lifetime, keep the VM private, and revoke the token afterwards. Never point the swarm at a production server you cannot afford to load.
- **What goes wrong.** A failed enrollment, for any reason (server unreachable, token expired or used up, certificate not trusted), is retried forever after a random wait of 20 to 59 seconds. Containers that cannot enroll show as "not enrolled yet" in `status`. At the start, `up` only checks that `agent version` runs on this host; a wrong-architecture file that still runs (for example under emulation) passes.
- **Not verified.** Enrollment and check-ins through the swarm have not been run against a live server according to the repository notes; only the container, identity, retry and sampling parts. The documented 72-hour pass criteria do not exist; decide your own limits (for example, probe time and fleet-online count) before you start. The agent options the script passes (`enroll -server -token-file -state-dir -ca -department swarm`, `run -state-dir -no-update`, `version`) are taken from the script and are not verified against the agent source; this includes that updates are off by default and what `-department swarm` does (the token's department is fixed on the server). The 250 and 500 device figures are the script's own estimate, not a measurement; the PID figure in `plan` is `pid_max` divided by 40.

## Related guides

- [CLI reference](08-cli-reference.md#stressagent_swarmsh)
- [Monitoring Redis and cron](10-monitoring-redis-and-cron.md)
- [Agent build host](11-agent-build-host.md)
- [Installing the agent and fleet](../51-endpoint-agent-installing-and-fleet.md)
- [Administration: endpoint agent](../56-administration-endpoint-agent.md)
- [Endpoints and RMM settings reference](../reference/08-endpoints-and-rmm-a.md)
