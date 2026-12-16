# CarolSync for FPP

An [FPP](https://github.com/FalconChristmas/fpp) plugin for [CarolSync](https://github.com/dadcoachengineer/carolsync),
which lip-syncs singing-face props to the vocals of a live radio stream. The plugin shows what the
CarolSync sidecar is doing from inside FPP and passes the live sync control through. It does not drive
the faces: the sidecar, on another machine with a GPU, still writes the pixel overlays.

FPP plays CarolSync's audio through the [After Hours Music](https://github.com/jcrossbdn/fpp-after-hours)
plugin, so install that too. This plugin reads After Hours' settings to check that it plays CarolSync's
stream first, and never changes them.

Status: draft. Not yet listed in FPP's Plugin Manager.

## Pages

- **Status/Control > CarolSync**: the state (Live, Idle, Degraded, Unreachable, Token rejected, Not
  set up), a Health list with the fix for each problem (including whether FPP's After Hours Music
  plugin will play CarolSync's stream), each prop as it looks in your show (its
  real pixels on its xLights model, five times a second), each prop's voice and whether it is
  singing now, the sync offset, and an About table. The Sync section works like CarolSync's own Sync
  card: a slider, -100 / -10 / +10 / +100 ms or a typed value, applied at once, and **Save** to keep
  the value in CarolSync's config.yaml (with a CarolSync newer than 0.4.1; older ones say which line
  to set instead).
- **Content Setup > CarolSync**: Connect (find CarolSync on your network and connect with a code),
  or type its address and access code by hand; trusted names, troubleshooting, and debug information
  to paste into a bug report.

Colors follow FPP's light or dark theme.

## Install

Until it is in FPP's plugin list, install it from this URL:

`https://raw.githubusercontent.com/dadcoachengineer/fpp-plugin-carolsync/main/pluginInfo.json`

- **FPP 10:** FPP takes a pasted plugin URL only at the Developer interface level. Set Status/Control >
  FPP Settings > UI > **User Interface Level** to **Developer**. Then open Content Setup > Plugin
  Manager and paste the URL into the search box: CarolSync appears, marked as loaded from a URL.
  Press **Install** and confirm. The plugin keeps working if you set the level back afterwards.
- **FPP 9:** open Content Setup > Plugin Manager, paste the URL into the search box, press
  **Get Plugin Info**, then **Install**.

Needs FPP 9 or later and a CarolSync sidecar that FPP can reach (`server.host: 0.0.0.0` in its
`config.yaml`; its setup wizard sets that). The prop previews, each prop's voice and Connect need a
CarolSync newer than 0.3.0.

## Connect

1. In FPP, open Content Setup > CarolSync and press **Find CarolSync**. The plugin asks every
   address on FPP's own local networks (each /24) for CarolSync on port 8020. If yours runs elsewhere,
   type its address instead.
2. Press **Connect**. The plugin shows a 4-digit code.
3. Open CarolSync's web page. At the top it says this FPP wants to connect: type the code and press
   **Allow**.

The plugin then has its own key, which you can remove from CarolSync's Connected apps at any time.
That key reaches only what the plugin shows (status, the face preview and the sync offset, which it
can also save), not CarolSync's other settings.

## Security

FPP's web UI and `/api` have no login by default and answer any website, so the plugin defends
itself:

- The browser only calls the plugin's routes under `/api/plugin/fpp-plugin-carolsync/`. The plugin
  calls the sidecar with the token as a Bearer header. The token is never sent back to a browser.
- The address, token and trusted names are in `plugindata/fpp-plugin-carolsync/connection.json`
  (mode 0600); a connection waiting for Allow is in `pairing.json` beside it, also 0600, and is
  gone after 5 minutes. FPP's file and config APIs do not serve that folder, and FPP's generic plugin settings
  route cannot change it. A new address always needs the token typed again, so a changed address
  can never receive the old one.
- Every route refuses a browser `Origin` other than FPP's own; writes accept JSON only.
- To stop DNS rebinding (a public website whose name is pointed at your FPP), routes answer only when
  FPP is opened by an IP address, a one-word name (`fpp`), a local name (`.local`, `.lan`, `.home`,
  `.home.arpa`, `.internal`, `.localdomain`) or a name you trusted. If you open FPP under your own
  domain, the page shows a link to approve that name once from FPP's IP address. Names can only be
  added from an IP or local name, so a website cannot approve itself.

Anyone who can open your FPP can still change the address and the sync offset (and save it), as they
can change everything else in FPP.

## Development

```
php tests/run.php
```

No FPP or network needed: the sidecar is a fake HTTP function.

## Help

Questions, setups and ideas: [CarolSync Discussions](https://github.com/dadcoachengineer/carolsync/discussions).
Something broken in the plugin: [open an issue](https://github.com/dadcoachengineer/fpp-plugin-carolsync/issues).

## License

MIT. See [LICENSE](LICENSE).
