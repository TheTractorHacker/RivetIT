# Screenshots without call-outs

The same pictures as [`../images/`](../images/), with the same folder and file names, but **without the numbered
red call-outs and frames** the user guide draws on top of them. They are meant for reuse outside the guide, for
example on a web site or in slides.

- **One folder per page group** (`service-desk/`, `portal/`, `admin-config/`, ...), files named `NN-slug.png` exactly
  as in `../images/`. A picture in the guide at `images/portal/09-ticket.png` is `images-clean/portal/09-ticket.png`
  here. Every guide picture has a counterpart with the identical name and pixel size, except the two side-by-side composites listed below.
- **Same capture, one step skipped.** They come from the same demo company and the same capture scripts as the
  guide's pictures; the only difference is that the call-out step is skipped. Crops, window sizes and data match.
- **Lossless.** The PNGs are recompressed without changing a pixel (no palette reduction), so they are larger than
  the guide's pictures (several tens of MB in all).
- **All data is invented.** The company is the made-up Summit Ridge Manufacturing; names, addresses, phone numbers,
  serials and keys are fictional.

## What differs from the guide's folder

| Guide picture | Here |
|---|---|
| `getting-started/05-three-scopes.png` (three sidebars side by side, with captions) | the three real sidebars on their own: `05-three-scopes-app-level-sidebar.png`, `05-three-scopes-department-workspace.png`, `05-three-scopes-company-wide.png` |
| `getting-started/04-admin-vs-technician.png` (two sidebars side by side, with captions) | `04-admin-vs-technician-administrator.png` and `04-admin-vs-technician-technician.png` |

Everything else is the same picture minus the call-outs. A few things in both folders are deliberate and are not
call-outs, so they are still present here:

- Billing, accounting and CRM are not part of RivetIT, so the guide's pictures do not show them.
- `admin-config/82-scheduled-jobs-edit.png` shows the application's own schedule dialog on a demo that has no
  scheduled job to edit, so the dialog is reconstructed from the application's markup.
- Rows marked as example data (mail servers, Microsoft/Odoo links, endpoint devices, webhooks, Remote MCP) are
  seeded demo rows, not live connections.
- Real-looking placeholder values are replaced with invented ones, the installation ID on the Telemetry page is
  blanked, and a few forms are filled with illustrative text (nothing is saved).
- Some pictures are crops of one card or pop-up rather than the whole page, as in the guide.
- Times and dates ("2 days ago", early October 2026) come from the demo clock when the picture was taken, so they can
  differ slightly from the guide's pictures.

## Regenerating

```bash
docs/user-guide/tools/build-demo.sh                                    # a fresh demo instance
NODE_PATH=$(npm root -g) node docs/user-guide/tools/run-all.cjs --clean # writes images-clean/ (and copies the installer shots)
docs/user-guide/tools/optimize-images.sh --lossless docs/user-guide/images-clean
```

See [`../tools/README.md`](../tools/README.md) for the requirements.
