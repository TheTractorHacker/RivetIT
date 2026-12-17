# Agent updates and rollout

How a new version of the endpoint agent reaches devices: what a ring is, what the rollout percentage is, and why a device may not be offered an update you published. For administrators.

## In one minute

A release is offered to devices in two steps that people often mix up. The **ring** (pilot or stable) only decides who is allowed to see the release. The **rollout percentage** then decides which of those devices are offered it.

Each device falls into a fixed bucket from 0 to 99, worked out from the device id and the version. The device is offered the release when its bucket is below the percentage. The bucket never changes, so raising the percentage only adds devices. A release at 0 percent is offered to nobody; at 100 it is offered to everybody eligible.

Publishing a pilot release at the default 10 percent therefore reaches only about one pilot device in ten.

## How it works

![A flow chart: a device checks in, and the server checks its ring, operating system and architecture, version and minimum version, earlier failure and rollout bucket; if all pass, a signed update offer is sent](diagrams/agent-update-rollout.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | src/Rmm/Admin/RmmAdmin.php, uploadBinary (rivet-core); src/Rmm/Binaries/BinaryStore.php, publishRelease (hosted releases get min_version 0.0.0); scripts/endpoint_agent_publish.php; admin/settings_endpoint_agent.php (Min version only in the manual form) |
| 2 | src/Rmm/Checkin/CheckinService.php, function handle (calls manifestFor only when the updates switch is on) |
| 3 | CheckinService, handle; src/Rmm/Http/DeviceApi.php, update (featureOff updates); src/Rmm/Update/UpdateService.php, manifestFor (no https Service URL, no hosted offer) |
| 4 | UpdateService, offeredRelease (the rings list); CheckinService (a policy ring replaces the device ring) |
| 5, 6, 7 | UpdateService, offeredRelease (operating system, architecture, version_compare, min_version, failedVersions) |
| 8 | UpdateService, function inRollout |
| 9, 10 | UpdateService, offeredRelease (highest version) and manifestFor |
| 11 | UpdateService, manifestFor and src/Rmm/Crypto/Signer.php |
| 12, 13 | src/Rmm/Http/DeviceApi.php, function update; UpdateService, recordResult, hostedBinaryFor; agent side: endpoint-agent/internal/update/update.go in rivet-core rc82 (Validate, Download, SelfTest, probation, rollback) |

</details>

### The same flow as text

1. **You:** Publish a release: ring and rollout percent (a minimum version can be set only on a manual release) → go to step 2.
2. **Agent:** Device checks in and RivetIT works out what it may be offered → go to step 3.
3. **RivetIT:** Agent updates switch is on, and a hosted release has an https Service URL? → yes: go to step 4; no: go to step 9.
4. **RivetIT:** Ring: pilot device sees pilot and stable releases, stable device only stable → eligible: go to step 5; no: go to step 9.
5. **RivetIT:** Same operating system and architecture, and release is active? → yes: go to step 6; no: go to step 9.
6. **RivetIT:** Newer than the running version, and running version at least the minimum? → yes: go to step 7; no: go to step 9.
7. **RivetIT:** This device has not reported this version as failed? → yes: go to step 8; no: go to step 9.
8. **RivetIT:** Bucket crc32(device id | version) mod 100 is below the rollout percent? → yes: go to step 10; no: go to step 9.
9. **RivetIT:** Nothing offered this time; the device stays on its version
10. **RivetIT:** Highest passing version wins; reply carries a signed update offer → go to step 11.
11. **RivetIT:** Manifest signed with the instance key over the package checksum (security check) → go to step 12.
12. **Agent:** Downloads from an allowed https host, checks size, checksum and signature, test-starts the new file (security check) → go to step 13.
13. **Agent:** Rolls back if the new version does not check in within the probation time; next check-in reports ok, failed or rolled back

## Details

### The rules, in the order the server applies them

For one device at check-in, every active release is tested in turn and the highest version that passes all tests is offered.

0. **Switch and URL.** Nothing is offered unless the **Agent updates** switch is on (otherwise the check-in has no update block and the update endpoint answers 503 `feature_disabled`). A hosted release is dropped silently when the Service URL is not https.
1. **Ring.** A pilot device is eligible for pilot and stable releases. A stable device is eligible for stable releases only. The ring comes from the enrollment token or the **Add device** form. In this beta no screen changes one device's ring afterwards (the handler `set_ring` exists, but nothing calls it). A policy with **Update ring** changes the ring used at check-in to decide the offer, but the download route re-checks the ring stored on the device, so a device that is stable by enrollment and pilot by policy can be offered a pilot-only release and then be refused the download. Give pilot devices the **Pilot** ring when you enroll them.
2. **Platform.** A release is for one operating system and one architecture. A Windows x64 release never reaches ARM64 or Linux devices.
3. **Version.** The release must be newer than the running version. It is skipped when the device runs a version older than the release's **Min version**; an intermediate release must come first. Only the manual release form sets a minimum version. Releases created from a hosted binary (drop zone, **Offer as update**, upload, publish script, GitHub, Build) have minimum 0.0.0 and accept any older version.
4. **Earlier failure.** A version the device reported as failed or rolled back is skipped for that device. The **Devices** table on the **Overview** tab shows a red line under the agent version ("Update to 0.9.7 failed", with the reason when the agent gave one) and a **Clear failed updates** button on that device's row. The button asks for confirmation and forgets that device's failed versions, so it is offered them again at its next check-in if its ring and the rollout allow it. Offering the same build again (**Offer as update**, **Publish** or **Publish release**) clears this for every device of that operating system. A failure whose text says wrong platform is not remembered. The last 20 failed versions are kept per device.
5. **Bucket.** `crc32(device id | version) % 100` must be below the rollout percentage. 0 or less offers nobody; 100 or more offers everybody. Because the version is part of the input, the same device lands in a different bucket for the next version.

The ring does not move a device into the rollout and the percentage is not a share of the ring.

### Agent binaries: one card per version

On the **Agent updates** tab the agent binaries are grouped by version. Each version has one card with a chip per build ("Windows x64 9.7 MiB", "Linux arm64 8.7 MiB"), a **Current**, **Available** or **Inactive** badge, and an expand arrow that shows the SHA-256 and upload time of each build. The buttons act on every build of that version:

- **Make current** makes the version the one new installers use.
- **Offer as update** creates a release for each build, with the ring and rollout percent you pick once on the card (default 10 percent).
- **Deactivate** stops every build of the version being used for installers and updates; the files are kept. **Reactivate** brings back the inactive builds.

Only the current version, anything newer and the one before it are shown; older versions sit under **Older versions**. A line above the cards counts the enrolled devices by agent version ("5 devices: 0.9.6 (3), 0.9.7 (2)"), leaving out retired and revoked devices. To act on one file only, for example one bad arm64 build, open **Advanced: per build**, the older table with a Platform column.

### Why one device is not offered an update

Open the asset's page and look at the RMM panel. When the device is online and managed, an **Agent update** line says what it would be offered or why it is not offered the newest agent: wrong ring, running below the release's minimum version, the version marked failed for this device, or outside the rollout. This is the same set of rules as above, evaluated for that one device, including its bucket and the release's percentage.

For those four reasons the line also shows a **Push 0.9.7 now** button. It offers that version to this device at its next check-in whatever its ring and the rollout percent say. It does not change the release, so other devices are unaffected. The button does not appear when the device is up to date or the reason is something a push cannot override (for example a different operating system or architecture). Both the line and the button need a RivetCore version that has them; on an older one the line stays hidden.

### Worked example (example data)

A pilot device with id 4 and a release 0.9.7 at 10 percent: the device's bucket for `4|0.9.7` is 98, which is not below 10, so it is offered nothing. Raise the release to 100 and it is offered the update at its next check-in.

### Defaults to know

- The drop-zone Publish (which has no percent box and uses 10 when a ring is chosen), the per-version **Offer as update** card, the single-file upload and the manual release form default to 10 percent. The Linux file upload, the GitHub release and the Build sliders default to 100. **Offer as update** with no ring selected creates no release.
- Using a ring name while publishing creates a release for that ring; a release is unique by version, ring, architecture and operating system. You can later edit only its percentage and its active flag.
- A hosted release is only offered when the Service URL is an https address.
- A manually added release (an https URL on the Service URL host) is offered with the SHA-256 the administrator typed. That is the value RivetIT signs; it cannot verify a package it does not host.

### Safety

- The offer is signed with the instance key over the package's checksum. The server also checks size and checksum before it streams a hosted file, and refuses a file whose first bytes do not match the device's operating system.
- Per device, an update download is limited to 60 requests per 60 seconds, and to 10 downloads per hour of one version and architecture. Both limits are Redis counters; without Redis they are not applied. Only the release currently offered to a device can be downloaded by it.
- The agent accepts only an https address without credentials on an allowed update host, checks size, checksum and signature, test-starts the new file, and rolls back if it does not check in within the probation time (default 10 minutes, up to 3 start attempts).
- Rotating the instance signing key makes agents reject new jobs until each device is enrolled again; update manifests are signed with the same key.
- Release signing by the release owner (an offline signature and key rollover messages) is relayed by the server but cannot be created by it.

### Do not confuse with patch rings

Patching has its own **rings**, which are delays in days added to automatic approval of operating system updates (seeded as pilot 0, broad 7 and last 14 days; you can add more). They have nothing to do with agent update rings or the rollout percentage. See [Patching](../53-patching-software-logs-and-hypervisors.md).

### Undo and what can go wrong

- A device keeps being skipped after a failed update: find the red failed line on its row in the **Devices** table and press **Clear failed updates**, or use **Push now** on the asset page to send it the version once.
- To stop a bad release, untick **Active** on its row or set its percentage to 0. Devices that already installed it keep it; a newer release is needed to move them on.
- The usual mistake is a pilot release left at 10 percent, then wondering why the test device is not updating.
- The reference chapter for every setting is [Agent updates tab](../reference/08-endpoints-and-rmm-a.md#agent-updates-and-rings-the-rollout-percentage). The task page is [Publish the agent programs](../56-administration-endpoint-agent.md#publish-the-agent-programs).

## Related guides

- [Endpoint agent lifecycle](15-endpoint-agent-lifecycle.md)
- [Administration: Endpoint agent](../56-administration-endpoint-agent.md)
- [Installing the agent and the Agent Fleet](../51-endpoint-agent-installing-and-fleet.md)
- [Build host for the agent](../operators/11-agent-build-host.md)
