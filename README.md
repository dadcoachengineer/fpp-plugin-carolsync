# CarolSync for FPP

An [FPP](https://github.com/FalconChristmas/fpp) plugin for [CarolSync](https://github.com/dadcoachengineer/carolsync),
which lip-syncs singing-face props to the vocals of a live radio stream. The plugin shows what the
CarolSync sidecar is doing from inside FPP and passes the live sync control through. It does not drive
the faces: the sidecar, on another machine with a GPU, still writes the pixel overlays.

Status: draft. Not yet listed in FPP's Plugin Manager.

## Pages

- **Status/Control > CarolSync**: the state (Live, Idle, Degraded, Unreachable, Token rejected, Not
  set up), a Health list with the fix for each problem, each prop as it looks in your show (its
  real pixels on its xLights model, five times a second), each prop's voice and whether it is
  singing now, the live sync offset (+10 / -10 ms, back to config), and an About table.
- **Content Setup > CarolSync**: the sidecar address and access token (Test, then Save), trusted
  names, troubleshooting, and debug information to paste into a bug report.

Colors follow FPP's light or dark theme.

## Install

Until it is listed: FPP > Content Setup > Plugin Manager, paste
`https://raw.githubusercontent.com/dadcoachengineer/fpp-plugin-carolsync/main/pluginInfo.json`
into the plugin URL field, then **Install**.

Needs FPP 9 or later and a CarolSync sidecar that FPP can reach: `server.host: 0.0.0.0` in its
`config.yaml`, which in turn needs `CAROLSYNC_TOKEN` in its `.env`. The prop previews and each
prop's voice show with CarolSync 0.3.1 or later.

## Security

FPP's web UI and `/api` have no login by default and answer any website, so the plugin defends
itself:

- The browser only calls the plugin's routes under `/api/plugin/fpp-plugin-carolsync/`. The plugin
  calls the sidecar with the token as a Bearer header. The token is never sent back to a browser.
- The address, token and trusted names are in `plugindata/fpp-plugin-carolsync/connection.json`
  (mode 0600). FPP's file and config APIs do not serve that folder, and FPP's generic plugin settings
  route cannot change it. A new address always needs the token typed again, so a changed address
  can never receive the old one.
- Every route refuses a browser `Origin` other than FPP's own; writes accept JSON only.
- To stop DNS rebinding (a public website whose name is pointed at your FPP), routes answer only when
  FPP is opened by an IP address, a one-word name (`fpp`), a local name (`.local`, `.lan`, `.home`,
  `.home.arpa`, `.internal`, `.localdomain`) or a name you trusted. If you open FPP under your own
  domain, the page shows a link to approve that name once from FPP's IP address. Names can only be
  added from an IP or local name, so a website cannot approve itself.

Anyone who can open your FPP can still change the address and the sync offset, as they can change
everything else in FPP.

## Development

```
php tests/run.php
```

No FPP or network needed: the sidecar is a fake HTTP function.

## License

MIT. See [LICENSE](LICENSE).
