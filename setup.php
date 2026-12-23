<?php require_once __DIR__ . '/lib/carolsync.php'; echo carolsync_asset_tags(__DIR__); ?>
<div class="cs" id="cs-setup" data-setup-url="<?= htmlspecialchars(CAROLSYNC_SETUP_URL, ENT_QUOTES) ?>">
  <nav class="cs-toolbar" aria-label="CarolSync setup actions">
    <button type="submit" form="cs-form" class="btn btn-sm btn-outline-secondary cs-tool" id="cs-test" formnovalidate>
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M9 3h6"/><path d="M10 3v6L4.5 18.5A1.7 1.7 0 0 0 6 21h12a1.7 1.7 0 0 0 1.5-2.5L14 9V3"/></svg>Test
    </button>
    <button type="submit" form="cs-form" class="btn btn-sm btn-success cs-tool" id="cs-save" disabled>
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8"/><path d="M7 3v5h8"/></svg>Save
    </button>
    <a class="btn btn-sm btn-outline-secondary cs-tool" href="plugin.php?plugin=fpp-plugin-carolsync&amp;page=status.php">
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg>Status
    </a>
    <span class="cs-toolbar-end" id="cs-result" role="status"></span>
  </nav>

  <div class="alert alert-warning cs-untrusted" id="cs-untrusted" role="alert" hidden>
    <strong id="cs-untrusted-title"></strong>
    <span>So that other websites cannot use this page, approve this name once from FPP opened by its IP address.</span>
    <a id="cs-untrusted-link" href="#">Approve it now</a>
  </div>

  <div class="alert alert-info cs-untrusted" id="cs-approve" role="region" aria-label="Approve a name" hidden>
    <span>Let CarolSync answer when FPP is opened as <strong id="cs-approve-name"></strong>?</span>
    <button type="button" class="btn btn-sm btn-success" id="cs-approve-btn">Approve</button>
  </div>

  <section class="cs-section" id="cs-connect" aria-labelledby="cs-h-connect">
    <h3 class="cs-h" id="cs-h-connect">Connect to CarolSync</h3>
    <p class="cs-help">CarolSync runs on another computer on your network, not on FPP. If it isn't set up yet,
      start with <a href="<?= htmlspecialchars(CAROLSYNC_SETUP_URL, ENT_QUOTES) ?>" target="_blank" rel="noopener noreferrer">its
      setup instructions</a>. Then find it here and connect with a code: nothing to copy and paste.</p>
    <div class="cs-row cs-row-tight">
      <button type="button" class="btn btn-outline-secondary" id="cs-find">
        <svg class="cs-icon" aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>Find CarolSync
      </button>
      <span class="cs-help cs-inline-status" id="cs-find-status" role="status"></span>
    </div>
    <ul class="list-group cs-found" id="cs-found"></ul>
    <div class="cs-row cs-row-tight">
      <label class="cs-label" for="cs-pair-address">Or type its address</label>
      <div class="cs-field cs-field-inline">
        <input type="text" class="form-control" id="cs-pair-address" autocomplete="off" spellcheck="false" placeholder="http://192.0.2.5:8020">
        <button type="button" class="btn btn-outline-secondary" id="cs-pair-typed">Connect</button>
      </div>
    </div>
    <div class="alert alert-info cs-pairing" id="cs-pairing" role="status" hidden>
      <div class="cs-pair-code-box">
        <span class="cs-help">Your code</span>
        <strong class="cs-pair-code" id="cs-pair-code"></strong>
      </div>
      <div>
        <p class="mb-1">Open <a id="cs-pair-link" target="_blank" rel="noopener noreferrer"></a>, type this code where
          it says this FPP wants to connect, and press <strong>Allow</strong>.</p>
        <p class="cs-help mb-0"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
          <span id="cs-pair-wait">Waiting for you to allow it…</span>
          <button type="button" class="btn btn-link btn-sm cs-inline" id="cs-pair-cancel">Cancel</button></p>
      </div>
    </div>
    <div class="alert alert-success" id="cs-paired" role="status" hidden>
      Connected. <a href="plugin.php?plugin=fpp-plugin-carolsync&amp;page=status.php">See your props sing</a>.
    </div>
    <p class="text-danger cs-small" id="cs-pair-error" role="alert"></p>
  </section>

  <form id="cs-form" class="cs-section" novalidate>
    <h3 class="cs-h">Or connect with an access code</h3>
    <div class="cs-row">
      <label class="cs-label" for="cs-address">CarolSync address</label>
      <div class="cs-field">
        <input type="text" class="form-control" id="cs-address" name="address" autocomplete="off" spellcheck="false"
               placeholder="http://gpu-host.local:8020" aria-describedby="cs-address-help">
        <p class="cs-help" id="cs-address-help">Where you open the CarolSync web UI. The sidecar must listen where FPP can
          reach it: <code>server.host: 0.0.0.0</code> in config.yaml.</p>
      </div>
    </div>
    <div class="cs-row">
      <label class="cs-label" for="cs-token">Access code</label>
      <div class="cs-field">
        <input type="password" class="form-control" id="cs-token" name="token" autocomplete="off" spellcheck="false"
               aria-describedby="cs-token-help">
        <p class="cs-help" id="cs-token-help"><span id="cs-token-saved" hidden>A key is saved; leave this empty to keep it.
          </span>CarolSync's access code (on the Sign-in card of its web page, or
          <code>CAROLSYNC_TOKEN</code> in its .env). It stays on this FPP and is never shown again; a new address always
          needs it typed again.</p>
        <button type="button" class="btn btn-link btn-sm cs-inline" id="cs-forget" hidden>Forget the saved token</button>
      </div>
    </div>
    <p class="text-danger cs-small" id="cs-form-error" role="alert"></p>
  </form>

  <section class="cs-section" aria-labelledby="cs-h-names">
    <h3 class="cs-h" id="cs-h-names">Trusted names</h3>
    <p class="cs-help">CarolSync always answers when FPP is opened by its IP address, a one-word name (<code>fpp</code>) or
      a local name (<code>.local</code>, <code>.lan</code>, <code>.home.arpa</code>). Add any other name you use, such as
      your own domain. Names can be added only while FPP is opened by its IP or a local name.</p>
    <ul class="list-group cs-names" id="cs-names"></ul>
    <div class="cs-row cs-row-tight" id="cs-add-name-row">
      <label class="cs-label" for="cs-add-name">Add a name</label>
      <div class="cs-field cs-field-inline">
        <input type="text" class="form-control" id="cs-add-name" autocomplete="off" spellcheck="false" placeholder="fpp.example.com">
        <button type="button" class="btn btn-outline-secondary" id="cs-add-name-btn">Add</button>
      </div>
    </div>
    <p class="cs-help" id="cs-names-locked" hidden>Open FPP by its IP address or a .local name to change this list.</p>
    <p class="text-danger cs-small" id="cs-names-error" role="alert"></p>
  </section>

  <section class="cs-section" aria-labelledby="cs-h-trouble">
    <h3 class="cs-h" id="cs-h-trouble">Troubleshooting</h3>
    <div class="table-responsive">
      <table class="table table-sm cs-table">
        <thead><tr><th scope="col">If you see</th><th scope="col">Try</th></tr></thead>
        <tbody>
          <tr><td>Unreachable</td><td>Check the address, and that <code>server.host</code> is not <code>127.0.0.1</code>.</td></tr>
          <tr><td>Token rejected</td><td>CarolSync was set up again, this FPP was removed under Connected apps, or its access code changed. Use <strong>Connect to CarolSync</strong> above, then Allow in CarolSync.</td></tr>
          <tr><td>Connected, but faces are dark</td><td>Usually the gate: the playing playlist is not in <code>gate.playlists</code>.</td></tr>
          <tr><td>Every prop sings every part</td><td>Tag props <code>voice: low</code> or <code>voice: high</code> in config.yaml.</td></tr>
        </tbody>
      </table>
    </div>
  </section>

  <section class="cs-section" aria-labelledby="cs-h-debug">
    <h3 class="cs-h" id="cs-h-debug">Debug information
      <button type="button" class="btn btn-sm btn-outline-secondary cs-tool cs-h-action" id="cs-copy-debug">
        <svg aria-hidden="true" viewBox="0 0 24 24"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1"/></svg><span id="cs-copy-label">Copy</span>
      </button>
    </h3>
    <pre class="cs-debug" id="cs-debug">Loading…</pre>
    <p class="cs-help">Versions and checks for a bug report, with the token masked. Nothing is sent anywhere.</p>
  </section>
</div>
