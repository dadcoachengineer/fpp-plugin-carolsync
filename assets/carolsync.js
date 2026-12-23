// CarolSync FPP plugin pages. Each page includes this (carolsync_asset_tags); it acts only where it finds
// its own root element. Everything shown comes from /api/plugin/fpp-plugin-carolsync/ and is
// written with textContent, never as HTML.
(function () {
  'use strict';

  var API = '/api/plugin/fpp-plugin-carolsync/';
  var POLL_MS = 1000;

  // Every request here runs FPP's whole PHP API. On a single-core board that is a real share of the
  // only core, so there the page waits longer between requests, and longer again when replies are slow:
  // the next status request waits ten times as long as the last one took, the preview four times.
  // Elsewhere it asks again a set time after each reply. (Read when a page starts: this script
  // runs before the page's markup is there.)
  function oneCore() {
    var root = document.querySelector('.cs[data-cpu-cores]');
    return !!root && Number(root.getAttribute('data-cpu-cores')) === 1;
  }

  function nextDelay(base, took, factor, cap) { return Math.min(cap, Math.max(base, factor * took)); }
  var GLYPHS = { not_set_up: '○', unreachable: '✕', token_rejected: '✕', degraded: '!', idle: '–', live: '●' };
  var LEVEL_GLYPHS = { error: '✕', warning: '!', info: 'i' };
  var LEVEL_CLASS = { error: 'text-bg-danger', warning: 'text-bg-warning', info: 'text-bg-info' };
  var VOICE_TEXT = { low: 'low', high: 'high', any: 'any (sings with all)', all: 'all (no split)' };

  function $(id) { return document.getElementById(id); }

  function setText(id, text) {
    var el = typeof id === 'string' ? $(id) : id;
    if (el) el.textContent = text == null ? '' : String(text);
  }

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = String(text);
    return e;
  }

  function ApiError(message, data) { this.message = message; this.data = data || {}; }

  function request(method, path, body) {
    var opts = { method: method, headers: { Accept: 'application/json' }, credentials: 'same-origin' };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    return fetch(API + path, opts).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) throw new ApiError(data.error || 'FPP answered HTTP ' + res.status, data);
        return data;
      });
    });
  }

  // A refusal because FPP was opened under a name CarolSync does not trust yet: say so once, with
  // a link to approve it from FPP's own IP address.
  function showUntrusted(err) {
    var box = $('cs-untrusted');
    if (!box || !err || !err.data || err.data.code !== 'untrusted_host') return false;
    setText('cs-untrusted-title', 'FPP was opened as ' + err.data.host + ', which CarolSync does not trust yet.');
    var link = $('cs-untrusted-link');
    link.hidden = !err.data.approve_url;
    if (err.data.approve_url) link.href = err.data.approve_url;
    box.hidden = false;
    return true;
  }

  // Where to get CarolSync itself (lib CAROLSYNC_SETUP_URL), from the page's root element.
  function setupUrl() {
    var root = document.querySelector('.cs[data-setup-url]');
    return root ? root.getAttribute('data-setup-url') : '';
  }

  function extLink(href, text) {
    var a = el('a', null, text);
    if (/^https:\/\//.test(href || '')) a.href = href;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    return a;
  }

  function fmtMs(ms) { return ms == null ? '-' : Math.round(ms).toLocaleString('en-US') + ' ms'; }
  function fmtPct(p) { return p == null ? '-' : (Math.round(p * 10) / 10) + '%'; }
  function fmtS(s) { return s == null ? '-' : (Math.round(s * 10) / 10).toFixed(1) + ' s'; }
  function fmtUptime(s) {
    if (s == null) return '-';
    var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
    return h ? h + ' h ' + m + ' min' : m ? m + ' min' : Math.round(s) + ' s';
  }

  function showState(state) {
    $('cs-state').setAttribute('data-state', state.key);
    setText('cs-glyph', GLYPHS[state.key] || '?');
    setText('cs-label', state.label);
    setText('cs-headline', state.headline);
    setText('cs-body', state.body);
    var link = $('cs-state-link');
    if (link) {
      link.hidden = !state.link;
      if (state.link) {
        if (/^https:\/\//.test(state.link.href || '')) link.href = state.link.href;
        link.textContent = state.link.text;
      }
    }
  }

  // ---- status page ----

  function renderHealth(items) {
    var body = $('cs-health');
    body.replaceChildren();
    (items || []).forEach(function (h) {
      var tr = el('tr');
      tr.setAttribute('data-level', h.level);
      var icon = el('td', 'cs-col-icon');
      var glyph = el('span', 'cs-level ' + (LEVEL_CLASS[h.level] || 'text-bg-secondary'), LEVEL_GLYPHS[h.level] || '?');
      glyph.setAttribute('role', 'img');
      glyph.setAttribute('aria-label', h.level);
      icon.appendChild(glyph);
      tr.appendChild(icon);
      tr.appendChild(el('td', null, h.message));
      var fix = el('td', 'cs-muted', h.fix);
      if (h.link) { fix.appendChild(document.createTextNode(' ')); fix.appendChild(extLink(h.link.href, h.link.text)); }
      tr.appendChild(fix);
      body.appendChild(tr);
    });
    var any = items && items.length;
    $('cs-health-wrap').hidden = !any;
    $('cs-health-ok').hidden = !!any;
  }

  // Rows kept across polls and updated in place, so assistive technology does not lose its place
  // every second.
  var rows = new Map();

  function propRow(name) {
    var tr = el('tr');
    var voice = el('td');
    var now = el('td');
    var mouth = el('td', 'cs-mono');
    tr.appendChild(el('th', null, name));
    tr.firstChild.setAttribute('scope', 'row');
    tr.appendChild(voice);
    tr.appendChild(now);
    tr.appendChild(mouth);
    return { tr: tr, voice: voice, now: now, mouth: mouth };
  }

  function renderProps(props) {
    var body = $('cs-props');
    var seen = new Set();
    props.forEach(function (p) {
      var r = rows.get(p.name);
      if (!r) { r = propRow(p.name); rows.set(p.name, r); }
      seen.add(p.name);
      var open = typeof p.openness === 'number' ? Math.max(0, Math.min(1, p.openness)) : 0;
      setText(r.voice, p.voice ? VOICE_TEXT[p.voice] || p.voice : '-');
      var nowText = !p.lit ? 'dark' : p.singing === true ? 'singing' : p.singing === false ? 'waiting' : '-';
      r.now.replaceChildren(nowText === '-' ? document.createTextNode('-') : el('span', 'badge cs-now cs-now-' + nowText, nowText));
      setText(r.mouth, p.shape ? p.shape + ' ' + Math.round(open * 100) + '%' : '-');
      body.appendChild(r.tr);                  // appends new rows and keeps the sidecar's order
    });
    rows.forEach(function (r, name) {
      if (!seen.has(name)) { r.tr.remove(); rows.delete(name); }
    });
  }

  // ---- face preview: each prop's real pixels, drawn where its nodes sit in the xLights model ----

  var FACES_MS = 200;
  var PREVIEW_KEY = 'carolsync.preview';
  var TILE_PX = window.matchMedia('(max-width: 640px)').matches ? 112 : 140;
  var UNLIT = getComputedStyle(document.documentElement).getPropertyValue('--bs-gray-800').trim() || 'gray';
  var tiles = new Map();
  var layout = { props: null, loading: false };

  function faceTile(name, g) {
    var fig = el('figure', 'cs-face');
    var canvas = el('canvas');
    canvas.setAttribute('role', 'img');
    canvas.setAttribute('aria-label', name);
    fig.appendChild(canvas);
    fig.appendChild(el('figcaption', null, name));
    var cell = TILE_PX / Math.max(g.w, g.h, 1), dpr = window.devicePixelRatio || 1;
    var t = { fig: fig, canvas: canvas, g: g, cell: cell, r: Math.max(1, Math.min(cell * 0.42, 6)),
              w: Math.max(1, Math.round(g.w * cell)), h: Math.max(1, Math.round(g.h * cell)) };
    canvas.width = Math.round(t.w * dpr);
    canvas.height = Math.round(t.h * dpr);
    canvas.style.width = t.w + 'px';
    canvas.style.height = t.h + 'px';
    t.ctx = canvas.getContext('2d');
    t.ctx.scale(dpr, dpr);
    return t;
  }

  function bytesOf(b64) {
    var s = atob(b64), out = new Uint8Array(s.length);
    for (var i = 0; i < s.length; i++) out[i] = s.charCodeAt(i);
    return out;
  }

  function drawTile(t, b64, lit) {
    var buf = b64 ? bytesOf(b64) : null, ctx = t.ctx;
    t.fig.classList.toggle('cs-face-dark', !lit);
    ctx.clearRect(0, 0, t.w, t.h);
    t.g.pts.forEach(function (p) {
      var o = (p[0] - 1) * 3;
      var on = buf && o + 2 < buf.length && (buf[o] || buf[o + 1] || buf[o + 2]);
      ctx.fillStyle = on ? 'rgb(' + buf[o] + ',' + buf[o + 1] + ',' + buf[o + 2] + ')' : UNLIT;
      ctx.shadowColor = ctx.fillStyle;
      ctx.shadowBlur = on ? t.r * 1.5 : 0;
      ctx.beginPath();
      ctx.arc((p[2] + 0.5) * t.cell, (p[1] + 0.5) * t.cell, t.r, 0, 2 * Math.PI);
      ctx.fill();
    });
  }

  function loadLayout() {
    layout.loading = true;
    return request('GET', 'layout').then(function (d) {
      layout.props = d.props || {};
      var note = $('cs-faces-note');
      note.hidden = d.supported;
      if (!d.supported) note.textContent = 'Update CarolSync to 0.3.1 or later to see each prop as it looks in your show.';
      var box = $('cs-faces');
      tiles.clear();
      box.replaceChildren();
      Object.keys(layout.props).forEach(function (name) {
        var g = layout.props[name];
        if (!g) return;
        var t = faceTile(name, g);
        tiles.set(name, t);
        box.appendChild(t.fig);
      });
    }).catch(function () { layout.props = null; })
      .then(function () { layout.loading = false; });
  }

  function renderFaces(f) {
    tiles.forEach(function (t, name) { drawTile(t, f.px[name], f.lit[name]); });
  }

  // The preview is the page's heaviest part (five requests a second), so it can be turned off, and it
  // starts off on a single-core board. The choice is kept in this browser.
  function previewWanted() {
    var v = null;
    try { v = localStorage.getItem(PREVIEW_KEY); } catch (e) { /* private mode: no storage */ }
    return v === 'on' ? true : v === 'off' ? false : !oneCore();
  }

  function startFaces() {
    var timer = null, on = previewWanted(), button = $('cs-faces-toggle'), pace = oneCore() ? 4 : 0;
    function show() {
      $('cs-faces').hidden = !on;
      button.textContent = on ? 'Hide preview' : 'Show preview';
      button.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    function tick() {
      timer = null;
      if (!on) return;
      if (document.visibilityState === 'hidden' || $('cs-props-section').hidden) {
        timer = setTimeout(tick, 1000);
        return;
      }
      var started = Date.now();
      var next = layout.props === null && !layout.loading ? loadLayout() : Promise.resolve();
      next.then(function () { return tiles.size ? request('GET', 'faces').then(renderFaces) : null; })
        .catch(function (e) { if (e.data && e.data.code === 'untrusted_host') return; })
        .then(function () {
          if (!timer && on) timer = setTimeout(tick, tiles.size ? nextDelay(FACES_MS, Date.now() - started, pace, 5000) : 2000);
        });
    }
    button.addEventListener('click', function () {
      on = !on;
      try { localStorage.setItem(PREVIEW_KEY, on ? 'on' : 'off'); } catch (e) { /* not kept */ }
      show();
      if (on && !timer) tick();
      if (!on && timer) { clearTimeout(timer); timer = null; }
    });
    $('cs-refresh').addEventListener('click', function () { layout.props = null; });
    show();
    tick();
  }

  function renderAbout(sc) {
    var dl = $('cs-about');
    var pairs = [
      ['Sidecar', sc.version || '-'],
      ['Mode', sc.mode || '-'],
      ['Uptime', fmtUptime(sc.uptime_s)],
      ['Now playing', sc.now_playing || '-'],
      ['Gate', sc.gate_open == null ? '-' : (sc.gate_open ? 'open' : 'closed') +
        (sc.gate_playlists && sc.gate_playlists.length ? ' · ' + sc.gate_playlists.join(', ') : '')],
      ['Analysis on time', fmtPct(sc.hit_pct)],
      ['Analysis backlog', fmtS(sc.backlog_s)],
      ['FPP write, p95', sc.write_ms_p95 == null ? '-' : sc.write_ms_p95 + ' ms'],
      ['FPP write errors', sc.fpp_errors == null ? '-' : sc.fpp_errors],
      ['Relocks', sc.relocks == null ? '-' : sc.relocks]
    ];
    var frag = document.createDocumentFragment();
    pairs.forEach(function (p) { frag.appendChild(el('dt', null, p[0])); frag.appendChild(el('dd', null, p[1])); });
    dl.replaceChildren(frag);
  }

  // want: the value to send next; latest: the last value asked for, until every change is sent;
  // saveAfter: Save pressed, to send once the changes before it are in.
  var current = { sync: null, editing: false, sending: false, want: null, latest: null, saveAfter: false, wroteAt: 0 };

  function renderStatus(view) {
    $('cs-untrusted').hidden = true;
    showState(view.state);
    renderHealth(view.health);
    setText('cs-updated', 'Updated ' + new Date().toLocaleTimeString());
    var sc = view.sidecar;
    $('cs-about-section').hidden = !sc;
    if (sc) renderAbout(sc);
    $('cs-props-section').hidden = !(view.props && view.props.length);
    if (view.props) renderProps(view.props);
    setText('cs-singers', sc && sc.singers ? 'leading now: ' + sc.singers : '');
    var sync = view.sync;
    $('cs-sync-section').hidden = !sync;
    current.sync = sync || null;
    if (sync) renderSync(sync);
  }

  // The same card as CarolSync's own web page: the running value, what config.yaml says, Save.
  function syncMs(ms) { return ms == null ? '-' : Math.round(ms) + ' ms'; }     // as CarolSync's page shows it

  function renderSync(sync) {
    var ms = sync.face_offset_ms, conf = sync.config_face_offset_ms;
    if (!current.editing) {
      setText('cs-offset', syncMs(ms));
      if (ms != null) $('cs-sync-range').value = ms;
      if (document.activeElement !== $('cs-sync-input')) $('cs-sync-input').value = ms == null ? '' : ms;
    }
    if (sync.max_ms != null) { $('cs-sync-range').max = sync.max_ms; $('cs-sync-input').max = sync.max_ms; }
    setText('cs-offset-source', sync.source === 'web' ? '(set here)' : '(from config.yaml)');
    var differs = ms != null && conf != null && ms !== conf;
    var note = $('cs-sync-note');
    note.textContent = !differs ? 'Same as config.yaml.'
      : 'Not saved: config.yaml says ' + syncMs(conf) + ', and a restart goes back to it.' +
        (sync.can_save ? '' : ' To keep this value, set face_offset_ms: ' + ms + ' under sync: in config.yaml.');
    note.className = 'cs-small ' + (differs ? 'cs-sync-note-unsaved' : 'cs-muted');
    $('cs-sync-save').hidden = !differs || !sync.can_save;
    setText('cs-sync-save', 'Save ' + syncMs(ms) + ' to config.yaml');
    $('cs-sync-reset').hidden = !differs;
    setText('cs-sync-reset', 'Back to config.yaml (' + syncMs(conf) + ')');
  }

  // Every change counts: taps made while a change is on its way add up, and the newest value is sent
  // as soon as that one is in. One request at a time, in order; Save goes after the changes before it.
  function pumpSync() {
    if (current.sending) return;
    var op;
    if (current.want != null) {
      op = ['PUT', 'sync', { face_offset_ms: current.want }];
      current.want = null;
    } else if (current.saveAfter) {
      current.saveAfter = false;
      op = ['POST', 'sync-save', {}];
    } else {
      current.latest = null;
      current.editing = false;
      return;
    }
    current.sending = true;
    setText('cs-sync-error', '');
    request(op[0], op[1], op[2])
      .then(function (view) {
        if (current.want == null && !current.saveAfter) { current.editing = false; renderStatus(view); }
      })
      .catch(function (e) {
        current.want = null; current.latest = null; current.saveAfter = false; current.editing = false;
        if (!showUntrusted(e)) setText('cs-sync-error', e.message);
      })
      .then(function () { current.sending = false; current.wroteAt = Date.now(); pumpSync(); });
  }

  function setOffset(ms) {
    current.want = current.latest = ms;
    current.editing = true;
    setText('cs-offset', syncMs(ms));
    $('cs-sync-range').value = ms;
    if (document.activeElement !== $('cs-sync-input')) $('cs-sync-input').value = ms;
    pumpSync();
  }

  // What a nudge adds to: the value last asked for, if it isn't in yet.
  function offsetNow() {
    return current.latest != null ? current.latest : current.sync ? current.sync.face_offset_ms : null;
  }

  function clampOffset(v) {
    var s = current.sync || {};
    return Math.max(s.min_ms || 0, Math.min(s.max_ms == null ? 10000 : s.max_ms, Math.round(v)));
  }

  function startStatus() {
    document.querySelectorAll('#cs-sync-section [data-step]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var now = offsetNow();
        if (now == null) return;
        setOffset(clampOffset(now + Number(btn.getAttribute('data-step'))));
      });
    });
    var range = $('cs-sync-range');
    range.addEventListener('input', function () { current.editing = true; setText('cs-offset', syncMs(Number(range.value))); });
    range.addEventListener('change', function () { setOffset(clampOffset(Number(range.value))); });     // on release
    // Dragged back to where it started: no change event, so stop holding the display here.
    ['pointerup', 'blur'].forEach(function (ev) {
      range.addEventListener(ev, function () {
        setTimeout(function () { if (current.want == null && !current.sending) current.editing = false; }, 0);
      });
    });
    $('cs-sync-input').addEventListener('change', function (e) {
      var v = Number(e.target.value);
      if (e.target.value === '' || !isFinite(v)) { setText('cs-sync-error', 'Enter a number of milliseconds.'); return; }
      e.target.value = clampOffset(v);
      setOffset(clampOffset(v));
    });
    $('cs-sync-reset').addEventListener('click', function () {
      if (current.sync && current.sync.config_face_offset_ms != null) setOffset(current.sync.config_face_offset_ms);
    });
    $('cs-sync-save').addEventListener('click', function () { current.saveAfter = true; pumpSync(); });

    request('GET', 'setup').then(function (s) {
      var link = $('cs-open-ui');
      if (s.address) { link.href = s.address + '/'; link.hidden = false; }
    }).catch(function () { /* the status poll reports refusals */ });

    var timer = null, stopped = false, slow = oneCore(), base = slow ? 2 * POLL_MS : POLL_MS;
    function tick() {
      timer = null;
      if (stopped || document.visibilityState === 'hidden') return;
      var started = Date.now();
      request('GET', 'status')
        .then(function (view) {
          // asked before a sync change landed: its offset is older than the one on screen
          if (started < current.wroteAt && current.sync) view.sync = current.sync;
          renderStatus(view);
        })
        .catch(function (e) {
          if (showUntrusted(e)) { stopped = true; return; }
          showState({ key: 'unreachable', label: 'No answer', headline: 'FPP did not answer.', body: e.message });
        })
        .then(function () {
          if (!timer && !stopped) timer = setTimeout(tick, slow ? nextDelay(base, Date.now() - started, 10, 10000) : base);
        });
    }
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible' && !timer) tick();
    });
    $('cs-refresh').addEventListener('click', function () {
      if (timer) { clearTimeout(timer); timer = null; }
      stopped = false;
      tick();
    });
    tick();
    startFaces();
  }

  // ---- setup page ----

  var saved = { address: '', tokenSaved: false, hostPrivate: false };

  function loadDebug() {
    request('GET', 'debug')
      .then(function (d) { setText('cs-debug', d.text); })
      .catch(function (e) { setText('cs-debug', showUntrusted(e) ? '' : 'Could not load: ' + e.message); });
  }

  function result(text, ok) {
    var r = $('cs-result');
    r.textContent = text || '';
    r.setAttribute('data-ok', ok === true ? '1' : ok === false ? '0' : '');
  }

  function describe(view) {
    var k = view.state.key;
    if (k === 'live' || k === 'idle' || k === 'degraded') {
      return ['Connected to CarolSync ' + ((view.sidecar && view.sidecar.version) || '') + ' · ' + view.state.label, true];
    }
    return [view.state.label + ': ' + view.state.body, false];
  }

  function dirty() {
    var a = $('cs-address').value.trim(), t = $('cs-token').value;
    $('cs-save').disabled = !(t !== '' || (a !== '' && a !== saved.address));
  }

  function renderNames(s) {
    var list = $('cs-names');
    list.replaceChildren();
    s.trusted_hosts.forEach(function (name) {
      var li = el('li', 'list-group-item cs-name');
      li.appendChild(el('span', null, name));
      var rm = el('button', 'btn btn-sm btn-link text-danger', 'Remove');
      rm.type = 'button';
      rm.setAttribute('aria-label', 'Remove ' + name);
      rm.addEventListener('click', function () {
        request('POST', 'untrust', { host: name }).then(applySetup).catch(namesError);
      });
      li.appendChild(rm);
      list.appendChild(li);
    });
    list.hidden = !s.trusted_hosts.length;
    $('cs-add-name-row').hidden = !s.host_private;
    $('cs-names-locked').hidden = s.host_private;
  }

  function namesError(e) { setText('cs-names-error', e.message); }

  function applySetup(s) {
    saved = { address: s.address || '', tokenSaved: s.token_saved, hostPrivate: s.host_private };
    if (s.address && !$('cs-address').value) $('cs-address').value = s.address;
    $('cs-token-saved').hidden = !s.token_saved;
    $('cs-forget').hidden = !s.token_saved;
    setText('cs-names-error', '');
    renderNames(s);
    var want = new URLSearchParams(location.search).get('trust');
    var box = $('cs-approve');
    box.hidden = !(want && s.host_private && s.trusted_hosts.indexOf(want.toLowerCase()) < 0);
    setText('cs-approve-name', want || '');
    dirty();
  }

  // ---- Connect: find CarolSync, ask it, and wait for Allow there ----

  var PAIR_POLL_MS = 2000;
  var pairTimer = null;
  var pairRun = 0;              // bumped by each new Connect: answers for an older one are dropped
  var pairCancelled = false;    // Cancel pressed: late answers are dropped, except "allowed" (#19)

  function pairError(e) {
    if (!showUntrusted(e)) setText('cs-pair-error', e.message);
  }

  function stopPairing() {
    clearTimeout(pairTimer);
    pairTimer = null;
    $('cs-pairing').hidden = true;
    $('cs-find').disabled = false;
    $('cs-pair-typed').disabled = false;
    document.querySelectorAll('#cs-found button').forEach(function (b) { b.disabled = false; });
  }

  function pollPairing() {
    var run = pairRun;
    request('POST', 'pair-poll', {}).then(function (r) {
      if (run !== pairRun) return;
      // Allowed even though Cancel was pressed meanwhile: the connection is already saved, so say so.
      if (r.status === 'allowed') {
        pairCancelled = false;
        stopPairing();
        $('cs-found').replaceChildren();
        setText('cs-find-status', '');
        $('cs-paired').hidden = false;
        result('Connected to ' + r.address + '.', true);
        return request('GET', 'setup').then(applySetup).then(loadDebug).catch(pairError);
      }
      if (pairCancelled) return;
      if (r.status === 'denied' || r.status === 'expired') {
        stopPairing();
        setText('cs-pair-error', r.status === 'denied' ? 'CarolSync said no. Press Connect to ask again.'
          : 'The code expired. Press Connect to get a new one.');
        return;
      }
      setText('cs-pair-wait', r.status === 'error' ? 'Still waiting (' + r.error + ')…' : 'Waiting for you to allow it…');
      pairTimer = setTimeout(pollPairing, PAIR_POLL_MS);
    }).catch(function (e) { if (run !== pairRun || pairCancelled) return; stopPairing(); pairError(e); });
  }

  function connect(address) {
    setText('cs-pair-error', '');
    $('cs-paired').hidden = true;
    $('cs-find').disabled = true;
    $('cs-pair-typed').disabled = true;
    document.querySelectorAll('#cs-found button').forEach(function (b) { b.disabled = true; });
    var run = ++pairRun;
    pairCancelled = false;
    request('POST', 'pair', { address: address }).then(function (r) {
      if (run !== pairRun || pairCancelled) return;
      setText('cs-pair-code', r.code);
      var link = $('cs-pair-link');
      link.href = r.address + '/';
      link.textContent = 'CarolSync (' + r.address + ')';
      setText('cs-pair-wait', 'Waiting for you to allow it…');
      $('cs-pairing').hidden = false;
      pairTimer = setTimeout(pollPairing, PAIR_POLL_MS);
    }).catch(function (e) { if (run !== pairRun || pairCancelled) return; stopPairing(); pairError(e); });
  }

  function renderFound(r) {
    var list = $('cs-found');
    list.replaceChildren();
    r.found.forEach(function (s) {
      var li = el('li', 'list-group-item cs-found-item');
      var text = el('div');
      text.appendChild(el('strong', null, s.name || s.address));
      text.appendChild(el('div', 'cs-help', s.address + (s.version ? ' · version ' + s.version : '')));
      li.appendChild(text);
      if (s.setup) {
        li.appendChild(el('span', 'cs-help', 'Not set up yet: open ' + s.address + ' to finish its setup first.'));
      } else if (r.connected === s.address) {
        li.appendChild(el('span', 'badge bg-success', 'Connected'));
      } else {
        var b = el('button', 'btn btn-sm btn-success', 'Connect');
        b.type = 'button';
        b.addEventListener('click', function () { connect(s.address); });
        li.appendChild(b);
      }
      list.appendChild(li);
    });
    if (!r.found.length) {
      var box = $('cs-find-status');
      setText(box, (r.networks.length
        ? 'No CarolSync found on ' + r.networks.map(function (ip) { return ip.replace(/\.\d+$/, '.0/24'); }).join(', ')
          + '. Type its address below'
        : 'This FPP has no local network address to look on. Type the address below') + ', or ');
      box.appendChild(extLink(setupUrl(), 'set CarolSync up'));
      box.appendChild(document.createTextNode(' if you haven\'t yet.'));
    } else {
      setText('cs-find-status', r.found.length === 1 ? 'Found 1.' : 'Found ' + r.found.length + '.');
    }
  }

  function startConnect() {
    $('cs-find').addEventListener('click', function () {
      $('cs-find').disabled = true;
      setText('cs-pair-error', '');
      setText('cs-find-status', 'Looking on your network…');
      request('POST', 'find', {}).then(renderFound)
        .catch(function (e) { setText('cs-find-status', ''); pairError(e); })
        .then(function () { if (!pairTimer) $('cs-find').disabled = false; });
    });
    $('cs-pair-typed').addEventListener('click', function () { connect($('cs-pair-address').value); });
    $('cs-pair-address').addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); connect($('cs-pair-address').value); }
    });
    $('cs-pair-cancel').addEventListener('click', function () {
      pairCancelled = true;
      stopPairing();
      request('POST', 'pair-cancel', {}).catch(function () {});
    });
  }

  function startSetup() {
    startConnect();
    request('GET', 'setup').then(applySetup).catch(function (e) {
      if (!showUntrusted(e)) setText('cs-form-error', e.message);
    });
    request('GET', 'status').then(function (v) { var d = describe(v); result(d[0], d[1]); }).catch(function () {});
    loadDebug();

    $('cs-address').addEventListener('input', dirty);
    $('cs-token').addEventListener('input', dirty);

    $('cs-form').addEventListener('submit', function (ev) {
      ev.preventDefault();
      var save = ev.submitter && ev.submitter.id === 'cs-save';
      var buttons = [$('cs-test'), $('cs-save')];
      buttons.forEach(function (b) { b.disabled = true; });
      setText('cs-form-error', '');
      result(save ? 'Saving…' : 'Testing…');
      request('POST', save ? 'save' : 'test', { address: $('cs-address').value, token: $('cs-token').value })
        .then(function (view) {
          var d = describe(view);
          result((save ? 'Saved. ' : 'Test: ') + d[0], d[1]);
          if (save) {
            $('cs-token').value = '';
            $('cs-address').value = '';
            return request('GET', 'setup').then(applySetup).then(loadDebug);
          }
        })
        .catch(function (e) { result(''); if (!showUntrusted(e)) setText('cs-form-error', e.message); })
        .then(function () { $('cs-test').disabled = false; dirty(); });
    });

    $('cs-forget').addEventListener('click', function () {
      request('POST', 'forget', {})
        .then(function (view) { var d = describe(view); result(d[0], d[1]); return request('GET', 'setup'); })
        .then(applySetup).then(loadDebug)
        .catch(function (e) { setText('cs-form-error', e.message); });
    });

    $('cs-add-name-btn').addEventListener('click', function () {
      request('POST', 'trust', { host: $('cs-add-name').value })
        .then(function (s) { $('cs-add-name').value = ''; applySetup(s); })
        .catch(namesError);
    });

    $('cs-approve-btn').addEventListener('click', function () {
      request('POST', 'trust', { host: $('cs-approve-name').textContent })
        .then(function (s) {
          applySetup(s);
          result('Approved. CarolSync now answers when FPP is opened as ' + s.trusted_hosts[s.trusted_hosts.length - 1] + '.', true);
        })
        .catch(namesError);
    });

    $('cs-copy-debug').addEventListener('click', function () {
      var text = $('cs-debug').textContent;
      var done = function (label) { setText('cs-copy-label', label); setTimeout(function () { setText('cs-copy-label', 'Copy'); }, 2500); };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(function () { done('Copied'); }, function () { selectDebug(); done('Press Ctrl+C'); });
      } else {
        selectDebug();
        done('Selected: press Ctrl+C');
      }
    });
  }

  // FPP is usually plain http, where the clipboard API is off: select the text for Ctrl/Cmd+C instead.
  function selectDebug() {
    var range = document.createRange();
    range.selectNodeContents($('cs-debug'));
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
  }

  function start() {
    if ($('cs-status')) startStatus();
    if ($('cs-setup')) startSetup();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
