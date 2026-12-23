<?php require_once __DIR__ . '/lib/carolsync.php'; echo carolsync_asset_tags(__DIR__); ?>
<div class="cs" id="cs-status" data-setup-url="<?= htmlspecialchars(CAROLSYNC_SETUP_URL, ENT_QUOTES) ?>"
  data-cpu-cores="<?= carolsync_cpu_cores() ?>">
  <nav class="cs-toolbar" aria-label="CarolSync actions">
    <button type="button" class="btn btn-sm btn-outline-secondary cs-tool" id="cs-refresh">
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M21 12a9 9 0 1 1-2.6-6.4"/><path d="M21 4v5h-5"/></svg>Refresh
    </button>
    <a class="btn btn-sm btn-outline-secondary cs-tool" href="plugin.php?plugin=fpp-plugin-carolsync&amp;page=setup.php">
      <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>Setup
    </a>
    <a class="btn btn-sm btn-outline-secondary cs-tool" id="cs-open-ui" href="#" target="_blank" rel="noopener" hidden>
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M14 4h6v6"/><path d="M20 4l-9 9"/><path d="M19 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/></svg>CarolSync web UI
    </a>
    <span class="cs-toolbar-end cs-muted" id="cs-updated" aria-live="off"></span>
  </nav>

  <div class="alert alert-warning cs-untrusted" id="cs-untrusted" role="alert" hidden>
    <strong id="cs-untrusted-title"></strong>
    <span>So that other websites cannot use this page, approve this name once from FPP opened by its IP address.</span>
    <a id="cs-untrusted-link" href="#">Approve it now</a>
  </div>

  <header class="cs-hero" id="cs-hero">
    <span class="badge cs-state" id="cs-state" data-state="checking">
      <span class="cs-glyph" id="cs-glyph" aria-hidden="true">…</span><span id="cs-label">Checking</span>
    </span>
    <h2 class="cs-headline" id="cs-headline">Checking the sidecar…</h2>
    <p class="cs-muted" id="cs-body"></p>
    <a id="cs-state-link" target="_blank" rel="noopener noreferrer" hidden></a>
  </header>

  <section class="cs-section" aria-labelledby="cs-h-health">
    <h3 class="cs-h" id="cs-h-health">Health</h3>
    <p class="cs-ok" id="cs-health-ok" hidden>
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg>Nothing needs attention.
    </p>
    <div class="table-responsive" id="cs-health-wrap" hidden>
      <table class="table table-sm align-middle cs-table">
        <thead><tr><th scope="col" class="cs-col-icon"><span class="visually-hidden">Level</span></th><th scope="col">Message</th><th scope="col">How to fix</th></tr></thead>
        <tbody id="cs-health"></tbody>
      </table>
    </div>
  </section>

  <section class="cs-section" id="cs-props-section" aria-labelledby="cs-h-props" hidden>
    <h3 class="cs-h" id="cs-h-props">Props <span class="cs-muted cs-h-note" id="cs-singers"></span>
      <button type="button" class="btn btn-sm btn-outline-secondary cs-h-action" id="cs-faces-toggle" aria-pressed="false">Show preview</button></h3>
    <div class="cs-faces" id="cs-faces" aria-label="Each prop as it looks in your show" hidden></div>
    <p class="cs-muted cs-small" id="cs-faces-note" hidden></p>
    <div class="table-responsive">
      <table class="table table-sm align-middle cs-table">
        <thead><tr><th scope="col">Prop</th><th scope="col">Voice</th><th scope="col">Now</th><th scope="col">Mouth</th></tr></thead>
        <tbody id="cs-props"></tbody>
      </table>
    </div>
  </section>

  <section class="cs-section" id="cs-sync-section" aria-labelledby="cs-h-sync" hidden>
    <h3 class="cs-h" id="cs-h-sync">Sync</h3>
    <p class="cs-offset-now"><output id="cs-offset" for="cs-sync-range" aria-live="polite">-</output>
      <span class="cs-muted cs-small" id="cs-offset-source"></span></p>
    <input type="range" class="form-range cs-sync-range" id="cs-sync-range" min="0" max="10000" step="10"
      aria-label="Face offset in milliseconds">
    <div class="cs-sync btn-group" role="group" aria-label="Nudge face offset">
      <button type="button" class="btn btn-outline-secondary" data-step="-100">-100</button>
      <button type="button" class="btn btn-outline-secondary" data-step="-10">-10</button>
      <input type="number" class="form-control cs-sync-input" id="cs-sync-input" min="0" max="10000" step="10"
        aria-label="Face offset in milliseconds">
      <button type="button" class="btn btn-outline-secondary" data-step="10">+10</button>
      <button type="button" class="btn btn-outline-secondary" data-step="100">+100</button>
    </div>
    <p class="cs-muted cs-small">Mouths move before the sound: add. After the sound: subtract. Applies at once.</p>
    <p class="cs-small" id="cs-sync-note"></p>
    <p class="cs-sync-actions">
      <button type="button" class="btn btn-primary btn-sm" id="cs-sync-save" hidden></button>
      <button type="button" class="btn btn-link btn-sm" id="cs-sync-reset" hidden></button>
    </p>
    <p class="text-danger cs-small" id="cs-sync-error" role="alert"></p>
  </section>

  <section class="cs-section" id="cs-about-section" aria-labelledby="cs-h-about" hidden>
    <h3 class="cs-h" id="cs-h-about">About</h3>
    <dl class="cs-about" id="cs-about"></dl>
  </section>
</div>
