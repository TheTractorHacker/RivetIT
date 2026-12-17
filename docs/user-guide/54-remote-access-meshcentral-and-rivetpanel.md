# Remote access: MeshCentral and RivetPanel

Two different things get people connected to a device. **Remote access** lets a technician open the screen, a terminal or the files of a managed device from its page, through your own **MeshCentral** server. **RivetPanel** goes the other way: it is a small desktop helper that lets a person at a PC open a ticket and chat with a technician. Both are optional and off until an administrator sets them up.

| | |
|---|---|
| **Where to find it** | Remote access: the **Remote** tab and **Launch remote session** on a device page; setup under **Administration > Settings > Endpoint agent > Remote and Mesh** and the wizard **Remote access (MeshCentral) setup**. RivetPanel: a department's workspace, **Support > RivetPanel** (`Departments > (department) > RivetPanel`). |
| **Who can use it** | Remote sessions need **RMM remote connect** and **RMM devices** (Read). Services, processes, file download and the Mesh terminal and files views are for administrators, or for roles with **RMM scripts** (Full) and **RMM remote connect** when an administrator ticks "Level 3 script users with remote access may use the remote tools"; sending a file to a device and the settings are administrator-only. RivetPanel's page needs **Tickets, assets & docs** (Read); switching the service on and creating tokens are for administrators. |
| **Turn it on** | Remote: complete the five-step wizard. Rivet Console (optional): an administrator switches it on in the **Rivet Console** card of the same tab. RivetPanel: an administrator switches **RivetPanel service** on (it is off by default). |

> **Example data, not a live connection.** The demo has no MeshCentral server and no RivetPanel helper. The Mesh address is a made-up `.example` name, the keys are invented, the "mapped" devices point at invented node ids, and nothing here can open a real session. Every live step is **UNVERIFIED LIVE**. The **Rivet Console** needs a Windows PC with the app installed and a reachable public address, so its section below is written from the code and is **not verified** here.

## What it's for

- Take over a screen to help someone, or open a terminal or file browser on a server, from one click in RivetIT, with no shared administrator password.
- Let employees raise tickets and chat from their own PC without opening a browser.
- Optionally, open the session in the **Rivet Console** desktop app from the same **Connect** button, with no second MeshCentral sign-in.
- Keep a record: every remote session and tool action is written to the audit log with the technician's name.

## A quick tour

### The setup wizard

![The MeshCentral setup wizard with five steps](images/endpoints/54-01-mesh-wizard.png)

*Figure 1 — Remote access (MeshCentral) setup.*

The wizard walks through five steps, each with a green tick when done:

1. **Connect your MeshCentral server**: turn remote access on, enter the **MeshCentral address** (must start with `https://`), an optional **Domain**, and the **Login-token key**, a long secret from your MeshCentral server that lets RivetIT sign a technician in without a password. It is stored encrypted and never shown again. **Save and test connection** or **Save only**.
2. **Create the device group and paste its address**: in MeshCentral press **Add Device Group**, choose "Manage using a software agent", then **Add Agent**, Windows 64-bit, and paste the download address (or the group id alone). It is hidden after saving like an invitation key.
3. **Tell the installer how to trust the server**: for a publicly trusted certificate nothing is needed; for MeshCentral's own certificate use **Read it from the server** and save the pin.
4. **Tick "Also install the MeshCentral agent (after the device is approved)"** in the installer. RivetIT then pushes the Mesh agent from your own server once the device is linked and approved. This also works for a device marked **Managed by another RMM**: the tick is an explicit request, so the Mesh agent is installed even though scripts, patches and software deployment stay off for that device. (Before 26.10.91 such a device waited at "Mesh agent: waiting for approval" for ever; it now gets the agent at its next check-in.)
5. **Test Remote on an enrolled device**: the wizard lists how many devices are enrolled, how many report the Mesh agent and how many are connected so Remote works, with a **Try Remote on** list.

A **Troubleshooting** section covers the common failure, "Remote opens MeshCentral's home page instead of the device".

### The administration card

![The Remote and Mesh tab with remote tools, file transfer and the MeshCentral card](images/endpoints/54-02-admin-remote-tab.png)

*Figure 2 — Administration > Endpoint agent > Remote and Mesh.*

- **Remote tools**: **Allow the remote tools (services, processes, terminal and files)**, and "Level 3 script users with remote access may use the remote tools". A terminal is a shell on the device, so stopping, restarting or disabling a service and ending a process ask for explicit confirmation. A counter shows how many devices announced the service manager, process manager and log collection (older agents do not).
- **File transfer**: copy one file from a device to the server so a technician can download it, or let an administrator send one file to a device. It is off until you turn it on and name **Folders that may be used** (per platform, full paths at least two levels deep; a whole drive, `/etc`, `/root` or `/home` is refused). Limits: largest file (default 50 MB), how long a transfer is kept (24 hours), space for stored transfers (1 GB). A fixed **Never transferable** list (password databases, private keys, certificates, the agent's own files) always wins.
- **Rivet Console**: see below.
- **MeshCentral remote access**: **Enable remote sessions through MeshCentral**, **MeshCentral address**, **Domain**, **MeshCentral account** (a template; use `{user_id}` or `{username}` for one account per technician), **Session policy** (**Unattended**, **Attended (user consent)**, **Both**), **Token lifetime (s)**, and options for hiding parts of the MeshCentral interface (31 shows only the remote screen).

### The Rivet Console card

![The Rivet Console card with its switch, public address and download link](images/endpoints/54-05-rivet-console-card.png)

*Figure 3 — The Rivet Console card (Administration > Endpoint agent > Remote and Mesh). Here the switch is on and no public address is set yet, so the card warns that launches are refused.*

The **Rivet Console** is an optional Windows app (it registers the `rivetconsole://` link type). With it installed on a technician's PC, **Connect** opens the MeshCentral session inside the app instead of a browser tab, and the technician does not sign in to MeshCentral a second time. It is **off by default**; while it is off nothing about it is shown or sent. The card has:

- **Offer the Rivet Console on the Connect button** (`remote_console`): the switch.
- **Public address of this site** (`console_public_url`): the `https://` address technician PCs use to reach RivetIT, with no path or user name. The app redeems its one-time link there, so the address is never taken from the browser request. Until it is set, launches are refused and the card says so.
- **Download link** (`console_download_url`): where **Download Rivet Console** points. `https://` only; leave it empty to use the project's releases page. The default is the `rivet-console` repository's latest release (`https://github.com/TheTractorHacker/rivet-console/releases/latest`). The repository was renamed from `rivet-mesh`; a link saved before the rename still works, because GitHub redirects it, and is accepted without a message.
- **Save Rivet Console settings**: this card has its own Save button. Saving is audited.

The card adds no new permission: who may connect, the department limits and the audit log are the same as for the MeshCentral launch. MeshCentral itself must already work with an `https://` address, and the technician needs an existing MeshCentral account; RivetIT does not create them. The technical notes are in `docs/CONSOLE_CONNECT.md` in the repository. **Not verified:** the app was not installed or run for this guide.

### On a device

![The device Remote tab](images/endpoints/54-03-device-remote-tab.png)

*Figure 4 — A device's Remote tab: MeshCentral actions plus services, processes and files.*

The **Remote** tab shows **Remote access (MeshCentral)** (opens in a new tab), **Install MeshCentral agent** (push), and the **Services**, **Processes** and **Files** tools, each of which says when the device's agent did not announce it. With the Rivet Console switched on, the **Desktop**, **Terminal** and **Files** buttons open the app too. Every action is queued as a signed job the agent verifies. In the demo no agent announced these tools, so the panels explain why they are unavailable.

### RivetPanel

![The RivetPanel page of a department](images/endpoints/54-04-rivetpanel.png)

*Figure 5 — RivetPanel for the Production department.*

The page has the installation-wide **RivetPanel service** switch (off by default; every department shares it), the per-department switch **Allow client-level devices to open tickets**, a form to mint an **enrollment token** (**Number of PCs**, optional **Contact**, **Label**, **Expires in (hours, max 72)**), and the **Outstanding tokens** and enrolled devices lists. A token's plaintext is shown once with ready-to-copy install commands for Windows (silent installer or a Tactical RMM deploy script) and Linux/macOS.

## Common tasks

### Open a remote session

1. Open the device (asset page), check it is **Online** and that it shows a mapped Mesh node.
2. Press **Launch remote session** (or **Remote access** on the **Remote** tab). RivetIT signs a one-time Mesh login token for your technician account and opens MeshCentral in a new tab.
3. Press MeshCentral's own **Connect** button once. The session is recorded under your name.

If the device is not mapped yet, an administrator maps it with **Map Mesh node** (or the Mesh agent reports it itself after you push the Mesh agent).

### Connect with the Rivet Console

1. An administrator completes the MeshCentral setup, then switches the **Rivet Console** card on and sets the **Public address of this site**.
2. Install the Rivet Console on your Windows PC (the card's **Download link**).
3. Press **Connect** on **RMM Assets**, on the asset page's RMM panel, or the device page's **Remote** tab. RivetIT makes a single-use link valid for 60 seconds and opens the app. Beside the button you get **Open Rivet Console**, **Download Rivet Console**, **Open in browser instead** (the normal MeshCentral tab) and **Try again** (a new link; an old one is never reused).
4. If the 60 seconds pass, press **Try again**.

The older **Connect** menu for devices linked through a third-party RMM keeps opening its normal tab and never uses the console. Switching the card off restores the old behaviour for everyone at once. **Not verified** with a real Windows PC.

### Set remote access up

1. Open **Administration > Endpoint agent**, press **Remote access (MeshCentral) setup** and follow steps 1 to 3.
2. Create an installer with **Also install the MeshCentral agent (after the device is approved)** ticked and run it on one test PC.
3. Approve the device. Wait a few minutes; the Mesh agent installs and the wizard's step 5 turns green.

### Give a department RivetPanel

1. An administrator opens the department, **RivetPanel**, and switches the **RivetPanel service** on.
2. Mint a token: one PC for a person (optionally tied to a **Contact**), or a **fleet token** (up to 500 PCs, client-level only, 72 hours at most) for mass deployment by your RMM.
3. Give the person the token or run the install command. The helper enrolls and receives its own device credential, shown once.
4. Decide whether client-level devices (no contact) may create tickets. A device tied to a contact sees that contact's tickets; a client-level device sees only tickets it created, and only if the switch is on.

## Reference

### What RivetPanel can reach

A device credential grants only: who it is, the department's ticket categories, listing and creating tickets, and reading and posting chat on those tickets. It never reads another department's data, is not linked to an asset, and does not count towards the agent device limit.

### Remote tool permissions

| Tool | Who |
|---|---|
| Launch a remote session | **RMM remote connect** |
| Services, processes, download from device, Mesh terminal and files | Administrator, or **RMM scripts** Full + **RMM remote connect** when enabled |
| Send a file to a device, change settings | Administrator only |

## Tips and good practice

- Use one Mesh account per technician (`{user_id}` in the account template) so rights can differ.
- Pin a private certificate; skip the pin for a public one that renews.
- Keep file-transfer folders narrow.
- Try the Rivet Console on one technician's PC first; **Open in browser instead** is always there as a fallback.
- Prefer **Attended** or **Both** where people work at the machine.
- Mint RivetPanel tokens per department and revoke the ones you no longer need.

## Related guides

- [Installing the agent and the Agent Fleet](51-endpoint-agent-installing-and-fleet.md)
- [Administration: Endpoint agent](56-administration-endpoint-agent.md)
- [Managed devices: overview and alerts](50-managed-devices-overview-and-alerts.md)
