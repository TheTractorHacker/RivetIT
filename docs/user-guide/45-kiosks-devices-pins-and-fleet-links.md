# Training: Kiosks, Devices, PINs and Fleet Links

Employees take their training on a **training device**: an iPad or a PC that opens straight into the learning app. People find their name, enter a PIN and work through their courses. This guide is for the people who set those devices up and look after them: how to enrol a device, how to give people a PIN, what to do when a PIN or a device locks, and how to roll out dozens of tablets from a mobile device manager (MDM) with a **fleet link**. What the learner sees is in [The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md).

| | |
|---|---|
| **Where to find it** | Agent side: sidebar → **Training** → **Devices & PINs** (tabs **Devices**, **People & PINs**, **Setup guide**), with buttons **Fleet links**, **Get setup codes** and **Set up a device**. Learner side: the address `/kiosk/` on a set-up device. |
| **Who can use it** | Permission **Training kiosk**. **Read** (1): see devices and PIN status. **Modify** (2): also **Unlock** a PIN, **Issue setup slips**, **Clear cooldown** and **Clear pause**. **Full** (3): also set up, re-issue, change the end time of, switch the mode of, revoke and remove devices, and use **Get setup codes** and **Fleet links**. Picking a device from Assets also needs the **Assets** permission (Read); without it you can still set up a device as "not in Assets". Employees need no RivetIT login at a kiosk, only a training PIN. |
| **Turn it on** | **Administration → Settings → Modules → Show Training (LMS)**. The timers, PIN lockout rules and code lifetimes are IT-only settings under **Administration → Settings → Training → Kiosk & sign-in** ([Training administration and Odoo](47-training-administration-and-odoo.md)). |

## What it's for

- Give people on the shop floor, in the warehouse or at a front desk a way to do required training **without a computer account**.
- Prove who did the training: the person signs with a PIN, and the record keeps that evidence ([Records](44-records-sessions-certificates-and-reports.md)).
- Handle shared iPads, personal devices, borrowed devices that stop working by themselves, and whole fleets pushed from an MDM.

## Ways to reach training

| Way in | What the employee does |
|---|---|
| **Training kiosk** | Opens `/kiosk/` on a set-up iPad or PC, finds their name (or, on a personal device, goes straight to their PIN) and enters their training PIN. |
| **Department Portal** | Signs in to the portal, opens the **Training** tab and clicks **Start training**. The same app opens already signed in: no device to set up, no name search, no PIN to open it. The PIN is still asked when they sign. |

Portal sessions do not appear on **Devices & PINs**, and an administrator's portal preview cannot start training. Only people on the training roster can start. See [The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md).

## A quick tour

### Devices

![The Devices tab with six device cards, a banner about tablets waiting for approval, and call-outs on Fleet links, Get setup codes, Set up a device, a revoked device's tick box and Remove selected](images/training-delivery/39-devices.png)

*Figure 1 — Training → Devices & PINs → Devices, with a revoked device ticked for removal.*

1. **Fleet links** (Full). See [Fleet links](#fleet-links-for-mdm-rollouts).
2. **Get setup codes** (Full). Prints codes so you can set up several devices without signing in to RivetIT on each. See [Set up several devices with setup codes](#set-up-several-devices-with-setup-codes).
3. **Set up a device** (Full). You do this on the iPad or PC itself.
4. The tick box on a revoked device (Full). Only revoked devices have one.
5. **Remove selected** takes the ticked revoked devices off the list.

The amber banner appears when tablets are waiting for approval from a fleet link; **Review** opens the Fleet links page. A banner also appears if sign-in has been paused system-wide.

Each card shows the device name, what it is (**Not in Assets · device #N**, or the asset type, name and serial), a status chip (**Active**, **Revoked**, **Temporary**, **Expired**), then **Mode** or **Personal**, **Last seen**, **Browser**, **Signed in now**, who **Enrolled** it and when, and its default **Department**. A device linked to an asset that your MDM integration knows about also shows an **MDM** chip with its state and battery.

Three kinds of device look different:

![A personal device card showing Personal with the owner's name](images/training-delivery/40-device-personal.png)

*Figure 2 — A **personal** device: its asset is assigned to one person, so it opens straight at that person's PIN.*

![A temporary device card with the Temporary badge and its expiry time](images/training-delivery/41-device-temporary.png)

*Figure 3 — A **temporary** device shows **Temporary · expires …**, amber with the minutes left in the last hour. **Change end time** and **End now** replace **Set end time**.*

![A shared device that is in Assets, showing its asset type, name and serial](images/training-delivery/42-device-shared-asset.png)

*Figure 4 — A **shared** device that is in Assets. **Make shared** appears on devices that follow an asset's assignment.*

## Common tasks

### Set up a training device

Do this on the device, as an agent with Training kiosk **Full**.

1. On the iPad or PC, open `/kiosk/`. A device that is not set up shows **This device is not set up for training**. Choose **Set up this device (admin)** and sign in to RivetIT. (Or go to **Training → Devices & PINs → Set up a device** on that device.)
2. Under **1. Which device is this?** choose **It's in Assets** and pick the asset, or **This device isn't in Assets** and type a name. Only tablets, phones, laptops and desktops that are not archived can be picked.
3. Under **2. Name it and choose how long**, set the **Device name** (people see it at the bottom of the sign-in screen), the **Default department** (used for group sessions started on this device) and **How long?**: **Keep until I remove it**, or **Temporary**.
4. Click **Use this device for training**.
5. For a Windows kiosk-mode PC, click **Copy** to copy the **Start URL**. It is shown only once. Then click **Open training on this device**. This signs you out of RivetIT and opens the name search.

![The Set up this device for training page with the asset list, the name and department fields and the Use this device button](images/training-delivery/48-device-setup.png)

*Figure 5 — Set up this device for training. (1) A device that is in Assets. (2) One that isn't. (3) The asset list. (4) Name. (5) Default department. (6) How long. (7) The button.*

For a borrowed or one-off device, choose **This device isn't in Assets** and give it a name. A temporary device stops working by itself:

![The setup page with This device isn't in Assets chosen and Temporary selected, showing the end-time choices](images/training-delivery/49-device-setup-unlisted.png)

*Figure 6 — An unlisted device, set to be temporary. The choices are the end of today, 4, 8 or 24 hours, or a date and time up to 30 days away.*

How a device behaves:

- A device assigned to one person (its asset is assigned to an eligible person) is **personal** and opens straight to that person's PIN, with **Not {name}?** to go to the name search.
- An unassigned asset, or any device that is not in Assets, is **shared**: people search for their name.
- If a personal device's asset is later unassigned or reassigned, the device stops working until it gets a **New start URL**.
- "Until the end of today" needs at least 5 minutes left in the day. A device set up with a setup code must stay set up for at least 15 minutes.

On an iPad, enrol inside the Home Screen app, because Safari and the app keep separate cookies. The iPad and Windows instructions are also on the **Setup guide** tab and in the section [iPads and Windows PCs](#ipads-and-windows-pcs). Keep the start URL private: anyone who has it can set up a copy of that device. If it leaks, use **New start URL** (the old one stops working at once) or **Revoke**.

![A browser that has not been set up, with Set up this device (admin) and Enter a setup code](images/training-delivery/54-kiosk-not-set-up.png)

*Figure 7 — A browser that has not been set up. Nothing about people is shown until a device is enrolled. (1) **Set up this device (admin)** is for an agent signed in on the device. (2) **Enter a setup code** takes a code from a printed slip.*

### Change a device between Personal and Shared

A device that is in Assets starts out following the asset's assignment. On its card (Full):

- **Make shared** switches the device to name search for everyone, whoever the asset is assigned to. The mode then reads **Shared (set to ignore the asset's assignment)**.
- **Follow the asset instead** puts it back to following the asset. It may become personal again, or stay shared if nobody eligible is assigned right now.

Each button asks you to confirm. A device that is not in Assets is always shared, so it has neither button.

### Set an end time, replace the start URL or revoke a device

- **Set end time** makes a permanent device temporary, and **Change end time** moves a temporary one. A preview shows when it will stop, and a time earlier than the current one is flagged (the button then reads **Shorten it**). **End now** stops a temporary device at once.
- When time is up, the device stops working by itself and shows "This device's training time is over". The cleanup runs on the device's next request, or within 10 minutes through the kiosk cron job. To use it again, set it up again on the device.
- **New start URL** replaces the secret in the URL. Use it if the URL leaked, or if you set the device up elsewhere. The old URL stops working at once and anyone signed in is signed out.
- **Revoke** stops the device at once. It asks for a reason, and anyone signed in is signed out.

![The Set end time form opened on a device card with a choice of end and a preview of when it stops](images/training-delivery/43-device-set-end-time.png)

*Figure 8 — **Set end time** on a card. Nothing changes until you click **Save**.*

![The Revoke form opened on a device card asking for a reason](images/training-delivery/44-device-revoke.png)

*Figure 9 — **Revoke** asks why.*

### Remove revoked devices from the list

A revoked device stays on the Devices tab, dimmed, with the date and reason. When you no longer need to see it, tick the box on each revoked card (Full), then click **Remove selected** and confirm **Remove**. This only hides the cards. It does not delete the device's history or touch any training record. A device whose temporary time has run out shows **Remove now** instead.

### Set up several devices with setup codes

**Get setup codes** (Full) is for a fleet: you issue the codes from your desk, and nobody has to sign in to RivetIT on the devices.

1. Go to **Training → Devices & PINs** and click **Get setup codes**.
2. Under **Pick devices already in Assets**, search and tick tablets, phones, laptops and desktops. This list needs the Assets permission (Read).
3. Under **Add devices that aren't in Assets**, type one name per line (1). For a fleet, type a prefix such as `iPad` and a **Count** under **Quick-fill**, then click **Add "Name 1..N"** to fill in `iPad 1` to `iPad 12`. A batch holds up to 40 devices.
4. Choose the **Default department** (2) and **How long**: **Keep until I remove it**, or **Temporary**. The choice applies to the whole batch.
5. Click **Get setup codes** (3). If a ticked asset already has a device, a **Replace already-enrolled assets** box appears.
6. The next page prints one slip per device with a 10-character code (for example `K7M2P-9TQ4X`) and a use-by date. Print, then click **Done - clear these slips**. Unprinted slips expire after ten minutes.

![The Get setup codes page with call-outs on the device names box, the default department and the Get setup codes button](images/training-delivery/50-device-bulk-codes.png)

*Figure 10 — Get setup codes. Nothing is issued until you click the button.*

On each device, open `/kiosk/`, tap **Enter a setup code**, and type the code. The device is set up at once. A code works once and is valid for the number of days set under **Setup slips & codes** (3 by default). Handle slips like keys: anyone holding a live code can set up that device.

## PINs

![The People and PINs tab filtered to Executive Office with call-outs on search, department, Show, Issue setup slips and Unlock](images/training-delivery/45-people-and-pins.png)

*Figure 11 — People & PINs. (1) Search. (2) Department. (3) **Show**: **Everyone**, **Needs a setup slip**, **Locked** or **Odoo link blocked**. (4) **Issue setup slips**. (5) **Unlock** on a locked person.*

The columns are **Name**, **Source** (**Training** PIN, or Odoo when that integration is on), **Training PIN** (**Set**, **Not set** or **Slip issued**), **Failed** tries, **Locked**, **Blocked**, **Last sign-in** and **Trainer**. A person who is also a trainer is marked **Trainer**; this column is about their learner PIN, because a trainer PIN is a separate PIN ([The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md#trainers-and-hands-on-evaluations)). A banner at the top says whether **Odoo-PIN sign-in** is on; it is off by default, so everyone uses training PINs.

### Give people a training PIN

1. **Training → Devices & PINs → People & PINs.**
2. Tick the people, then click **Issue setup slips** (Modify). Use the department filter to find a whole crew.
3. Print the slips. Each shows the person's name, an 8-digit one-time setup code and a use-by date.
4. Click **Done - clear these slips** when printed. Unprinted slips expire after ten minutes in any case.
5. On the kiosk the person taps their name, chooses **I have a setup code**, types the code, then picks a 6-digit PIN twice. Obvious PINs such as 123456, repeated digits and the previous PIN are refused.

A slip lets anyone become that person, so print it only for the person who will hand it out, and keep it private. A PIN setup code works for 7 days by default.

### Unlock a PIN or clear a cooldown

![The Unlock form opened on a locked person asking for a reason](images/training-delivery/46-pin-unlock.png)

*Figure 12 — **Unlock** asks for a reason.*

- Five wrong PINs lock that PIN for 15 minutes (the time doubles each time it repeats). Ten lock it until an agent unlocks it: row → **Unlock**, with a reason (Modify).
- Too many wrong PINs on one device pauses that device for a while. **Clear cooldown** on its card, or **Clear pause** when sign-in is paused everywhere (Modify), lift it, again with a reason.
- Unlocking someone who is also an active trainer needs Training level Full or an administrator. That unlocks their learner PIN. A locked trainer PIN is cleared by setting a new one.

## Fleet links for MDM rollouts

If you manage iPads or Android tablets with an MDM (Jamf, Intune, ManageEngine and so on), a **fleet link** lets you deploy the kiosk to a whole department with **one shared URL**. It needs Training kiosk **Full**.

![The Fleet links page with tablets waiting for approval, the New fleet link form and the list of links](images/training-delivery/51-fleet-links.png)

*Figure 13 — Training → Devices & PINs → Fleet links. (1) **Waiting for approval**. (2) **Approve**. (3) The **New fleet link** form. (4) The links, with how many devices each has used.*

A fleet link is:

- **Scoped** to one department. Tablets that use it are enrolled for that department, and serials are matched only to that department's Assets.
- **Time-limited**: it works for 7, 30 (the default), 60 or 90 days.
- **Capped** by **Most devices** (25 by default). Each new tablet counts as one use.
- **Revocable and rotatable.** **Revoke** stops new tablets only; tablets that already enrolled keep working (revoke those on the Devices tab). **Rotate** revokes the link and gives you a new one with the same settings.

The link itself is stored only as a hash, so it is shown **once**, when you create or rotate it.

### Create a fleet link

1. Open **Fleet links** and fill in the **New fleet link** form: a **Name**, the **Department**, and **New devices**:
   - **Require approval** (the default): every tablet waits until an admin approves it.
   - **Auto-enroll** when the serial already matches an active Asset of this department. Everything else waits.
2. Choose **Link works for** and **Most devices**, then click **Create fleet link**.
3. In the green panel that appears, copy the link now. Pick your MDM from the list so the serial-number macro is filled in (**Apple Configurator / generic**: `%SerialNumber%`, **Jamf Pro**: `$SERIALNUMBER`, **Intune**: `{{serialnumber}}`, **ManageEngine**: `%serialnumber%`, or type your own). The **MDM URL template** is what you paste into the MDM. Check the macro name in your MDM's documentation before a large push.
4. For an iPad, set the **Home Screen icon name** and click **Download .mobileconfig**: an unsigned managed Web Clip that opens the link full screen, cannot be removed by the user and carries the kiosk icon. Pushing it again updates the profile instead of adding a second one.

![The once-only panel after creating a fleet link, with the plain link, the MDM choice, the URL template, the download buttons and the list of tablets to pick](images/training-delivery/53-fleet-link-created.png)

*Figure 14 — The panel shown once after **Create fleet link**. (1) The plain link. (2) Your MDM. (3) The URL template. (4) The Apple profile. (5) **Per-device URLs and profiles**. (6) The tablets of this department that can be picked.*

**New in 26.10: per-device URLs and profiles.** If your MDM cannot fill in a serial macro, click **Per-device URLs and profiles**. It lists the department's tablets (any tablet, phone, laptop or desktop asset with a usable serial). Tick the ones you want and download either a **CSV** (device name, serial, type, start URL) or **a .mobileconfig per iPad (ZIP)**, one Web Clip per tablet with its own serial in the URL, up to 300 per ZIP. Each download is audited.

### Approve tablets

With **Require approval**, a tablet that opens the link lands as **pending**. It shows "Waiting for approval", gets no training data, and nobody can sign in until you approve it.

1. Open **Fleet links**. The **Waiting for approval** card lists each tablet with its **Serial**, **Why it waits**, **Department** and when it asked.
2. Click **Approve**, optionally rename it and **Bind to an Asset** of that department, then click **Approve** again. Or click **Reject** to stop its token.

![The approve form opened under a waiting tablet, with a name and an asset to bind](images/training-delivery/52-fleet-approve.png)

*Figure 15 — Approving a tablet whose serial matched an Asset. The approval screen binds that asset and names the device after it.*

Why a tablet waits:

| Note | Meaning |
|---|---|
| Matched an Asset - needs your approval | The serial matches one Asset; approve to bind it. |
| The link had no serial number | The MDM did not send one. |
| No active Asset in this department has that serial | Approve it as an unlisted device, or bind an Asset by hand. |
| More than one Asset has that serial | Pick the right one when approving. |
| That serial belongs to an Asset in another department | Check the link's department. |
| The matching Asset already has a training device | Revoke the old device first. |

With **Auto-enroll**, a tablet whose serial matches exactly one active, non-archived device Asset of the link's department that has no training device yet is enrolled at once, named after the asset and, if the asset is assigned to an eligible person, personal. A serial must be 3 to 64 letters, digits, `.`, `_` or `-`. A serial that already has a pending or active device is refused until an admin revokes it, so knowing a serial never takes over a working tablet.

**UNVERIFIED LIVE.** The screens above use example data and a mock device. Enrolling a real iPad through an MDM was not tested in this guide's demo; check the macro and the Web Clip with one device before pushing to the fleet.

## iPads and Windows PCs

**iPad**

1. Update to iPadOS 16.4 or later (older iPads cannot play YouTube and Vimeo lessons safely).
2. In Safari open `https://<your site>/kiosk/`, tap **Share → Add to Home Screen**, then open the new **Training** icon. The kiosk declares its Apple touch icon, so the icon is the site's.
3. Inside that app tap **Set up this device (admin)**, sign in, pick the asset and tap **Use this device for training**. Enrol inside the Home Screen app.
4. Tap **Open training on this device**. You are signed out and the iPad shows the name search (or the owner's PIN on a personal iPad).
5. Settings → Display & Brightness → **Auto-Lock: Never** while it sits on its charger. Optionally turn on **Guided Access** and triple-click the top button in the Training app to lock the iPad to it.
6. If the iPad was set up in Safari by mistake or its cookies were cleared, open the start URL again, or use **New start URL**.

**Windows PC (Edge kiosk mode)**

1. Set up the PC in Edge: open `/kiosk/`, **Set up this device (admin)**, pick the PC's asset, and copy the start URL before you click **Open training**.
2. Run Edge in public-browsing kiosk mode with the start URL: `msedge --kiosk "<start URL>" --edge-kiosk-type=public-browsing`, or Settings → Accounts → Other users → **Set up a kiosk** with Edge and the start URL.
3. Public browsing clears cookies between sessions; the start URL re-adopts the device each time, so it keeps working.
4. Power & sleep: **Screen and sleep: Never** while plugged in, and keep Windows Update restarts out of shift hours.

![The Setup guide tab with iPad and Windows PC instructions](images/training-delivery/47-setup-guide.png)

*Figure 16 — The **Setup guide** tab carries the same steps, so you can send people there.*

## Reference

| Setting (Administration → Settings → Training → Kiosk & sign-in) | Default |
|---|---|
| Learner idle sign-out | 180 seconds |
| Trainer idle sign-out | 300 seconds |
| Group check-in idle sign-out | 1200 seconds |
| Learner session limit | 60 minutes |
| Trainer session limit | 240 minutes |
| Wrong PINs before a soft lock | 5 |
| First soft lock | 15 minutes (doubles on repeats) |
| Wrong PINs before a hard lock | 10 |
| A PIN setup code works for | 7 days |
| A device setup code works for | 3 days |
| Odoo (time clock) PIN sign-in | Off |

Device and system caps (wrong PINs per device in 10 minutes, across all devices, per device in 24 hours, and so on) are on the same page. Training at Full can see them on **Training → Training settings** but only administrators change them.

## Tips and good practice

- Put one device where people already wait: the break room, the dock office. Name it by place.
- Use temporary devices for borrowed iPads so they cannot be forgotten.
- Hand slips out in person, and tell people they can ask a supervisor for a new one.
- Revoke a lost device at once. Remove it from the list later.
- For many iPads, use a fleet link (with an MDM) or **Get setup codes** (without one) rather than signing in to RivetIT on each device.
- Do not share PINs. The signature at the end of a course is the evidence, so a shared PIN weakens every record.
- Never change the server's settings key casually: every PIN, setup code and slip is derived from it, and everyone would need a new slip.

## Related guides

- [Training: The Learner and Trainer Experience](46-the-learner-and-trainer-experience.md)
- [Training: Records, Sessions, Certificates and Reports](44-records-sessions-certificates-and-reports.md)
- [Training: Administration and Odoo](47-training-administration-and-odoo.md)
- [Assets](32-assets.md)
- [Intune, MDM, UniFi, Backups and Third-party RMM](55-intune-mdm-unifi-backups-and-third-party-rmm.md)
