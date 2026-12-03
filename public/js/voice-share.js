/*
 * "Share this voice": the panel a member opens from History's ⋯ in the studio, or the free demo's
 * result (resources/views/components/voice-share.blade.php has its look and words). It makes the
 * voice's link (VoiceShareController::store) and offers the ways to send it:
 *   - a phone's browser: the phone's own share sheet with the link, and Copy link;
 *   - a computer: the link in a box, with Copy;
 *   - the Listen apps: Copy link (their share sheet takes files only, for now);
 *   - "Send the audio file", where the member may download it: the apps' share sheet, or a
 *     browser that can share files;
 *   - "Stop sharing", once the voice has a link from before.
 * A sheet from the bottom on phones (window.ListenSheet), a small panel by the button elsewhere.
 *
 *   ListenShare.open({ anchor, kind: 'audio'|'demo', id, text, meta, file: { url, fileName } | null })
 */
(function () {
  'use strict';

  var cfg = { store: '', stop: '', sent: '', csrf: '', i18n: {} };
  var current = null;
  var FILE_LIMIT = 25 * 1024 * 1024;
  var MIME = { mp3: 'audio/mpeg', wav: 'audio/wav', m4a: 'audio/mp4', ogg: 'audio/ogg', flac: 'audio/flac', aac: 'audio/aac' };

  var ICON = {
    share: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12"/><path d="m7 8 5-5 5 5"/><path d="M5 13v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6"/></svg>',
    link: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 14a5 5 0 0 0 7.1 0l3-3a5 5 0 0 0-7.1-7.1l-1 1"/><path d="M14 10a5 5 0 0 0-7.1 0l-3 3a5 5 0 0 0 7.1 7.1l1-1"/></svg>',
    file: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13v3"/><path d="M12 11v7"/><path d="M15 13v3"/></svg>',
    stop: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 14a5 5 0 0 0 7.1 0l3-3a5 5 0 0 0-7.1-7.1l-1 1"/><path d="M14 10a5 5 0 0 0-7.1 0l-3 3a5 5 0 0 0 7.1 7.1l1-1"/><path d="m4 4 16 16"/></svg>',
    wave: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h2l2-6 4 12 3-9 2 3h5"/></svg>',
    retry: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/></svg>',
    close: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>',
    check: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg>'
  };

  function t(key) { return (cfg.i18n && cfg.i18n[key]) || key; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function isPhone() { return window.ListenSheet ? window.ListenSheet.isPhone() : Boolean(window.matchMedia && window.matchMedia('(max-width: 640px)').matches); }
  function calm() { return Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); }
  function inApp() { return Boolean(document.querySelector('meta[name="listen-in-app"]')) || Boolean(window.ListenApp && typeof window.ListenApp.shareFile === 'function'); }
  function appFiles() { return Boolean(window.ListenApp && typeof window.ListenApp.shareFile === 'function'); }
  function canShareLink() { return !inApp() && typeof navigator.share === 'function'; }
  function canShareFiles() {
    if (inApp() || typeof navigator.share !== 'function' || typeof navigator.canShare !== 'function' || typeof File !== 'function') return false;
    try { return navigator.canShare({ files: [new File([''], 'a.mp3', { type: 'audio/mpeg' })] }); } catch (e) { return false; }
  }
  function extOf(path) { var m = /\.([a-z0-9]{2,4})(?:[?#]|$)/i.exec(String(path || '')); return m ? m[1].toLowerCase() : ''; }

  // ── A small note at the bottom of the screen ──
  var toastEl = null, toastTimer = 0;
  function toast(text, ok) {
    if (window.ListenApp && typeof window.ListenApp.toast === 'function' && inApp()) { window.ListenApp.toast(text); return; }
    if (!toastEl) {
      toastEl = document.createElement('div');
      toastEl.className = 'shr-toast';
      toastEl.setAttribute('role', 'status');
      toastEl.setAttribute('aria-live', 'polite');
      document.body.appendChild(toastEl);
    }
    toastEl.innerHTML = (ok ? ICON.check : '') + '<span>' + esc(text) + '</span>';
    toastEl.classList.add('is-in');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.classList.remove('is-in'); }, 2600);
  }

  // ── Copying, with the old way where the clipboard is refused ──
  function copy(text) {
    var fallback = function () {
      var area = document.createElement('textarea');
      area.value = text;
      area.setAttribute('readonly', '');
      area.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;';
      document.body.appendChild(area);
      area.select();
      area.setSelectionRange(0, text.length);
      var done = false;
      try { done = document.execCommand('copy'); } catch (e) {}
      area.remove();
      return done ? Promise.resolve() : Promise.reject(new Error('copy'));
    };
    try {
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function' && window.isSecureContext) {
        return navigator.clipboard.writeText(text).catch(fallback);
      }
    } catch (e) {}
    return fallback();
  }

  function post(url, body) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': cfg.csrf },
      body: JSON.stringify(body)
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) { return { status: res.status, data: data || {} }; });
    });
  }

  // How the member sent the link (copy, sheet, file), for the site's own counts. Never in the way.
  function sent(p, how) {
    if (!cfg.sent || !p || !p.kind || !p.id) return;
    try { post(cfg.sent, { kind: p.kind, id: p.id, how: how }).catch(function () {}); } catch (e) {}
  }

  // ── The panel ──
  function close(instant) {
    var p = current;
    if (!p) return;
    current = null;
    p.closed = true;
    if (p.abort) try { p.abort.abort(); } catch (e) {}
    if (p.sheet) { p.sheet.close(Boolean(instant), 'done'); }
    else {
      document.removeEventListener('pointerdown', p.onDown, true);
      document.removeEventListener('keydown', p.onKey, true);
      window.removeEventListener('resize', p.onMove);
      window.removeEventListener('scroll', p.onMove, true);
      var gone = function () { p.el.remove(); };
      if (instant || calm()) gone();
      else { p.el.classList.remove('is-in'); setTimeout(gone, 180); }
    }
    if (p.anchor && p.anchor.isConnected && !instant) { try { p.anchor.focus({ preventScroll: true }); } catch (e) {} }
  }

  function place(p) {
    if (p.sheet || !p.anchor || !p.anchor.isConnected) return;
    var a = p.anchor.getBoundingClientRect();
    var el = p.el, w = el.offsetWidth, h = el.offsetHeight, gap = 8, edge = 12;
    var rtl = el.dir === 'rtl';
    var left = rtl ? a.left : a.right - w;
    left = Math.max(edge, Math.min(left, window.innerWidth - w - edge));
    var top = a.bottom + gap, up = false;
    if (top + h > window.innerHeight - edge && a.top - gap - h > edge) { top = a.top - gap - h; up = true; }
    if (top + h > window.innerHeight - edge && !up) top = Math.max(edge, window.innerHeight - edge - h);
    el.style.left = Math.round(left) + 'px';
    el.style.top = Math.round(top) + 'px';
    el.style.transformOrigin = (up ? 'bottom ' : 'top ') + (rtl ? 'left' : 'right');
  }

  function render(p, html) {
    p.body.innerHTML = html;
    place(p);
    var first = p.body.querySelector('.shr-go, [data-shr="copy"]') || p.body.querySelector('button:not([disabled])');
    if (first && p.wantFocus) { try { first.focus({ preventScroll: true }); } catch (e) {} }
  }

  function wait(p) {
    render(p, '<div class="shr-wait"><span class="shr-spin" aria-hidden="true"></span><span>' + esc(t('loading')) + '</span></div>');
  }

  function fail(p, message, retry) {
    render(p, '<div class="shr-fail"><p>' + esc(message) + '</p>'
      + (retry ? '<button type="button" class="shr-item" data-shr="retry">' + ICON.retry + '<span>' + esc(t('try_again')) + '</span></button>' : '') + '</div>');
  }

  function ready(p) {
    var d = p.link;
    var html = '';
    if (d.played) html += '<div class="shr-stat">' + ICON.wave + '<span>' + esc(d.played) + '</span></div>';
    if (canShareLink()) {
      html += '<button type="button" class="shr-go" data-shr="share">' + ICON.share + '<span>' + esc(t('share_link')) + '</span></button>';
      html += '<button type="button" class="shr-item" data-shr="copy">' + ICON.link + '<span>' + esc(t('copy_link')) + '</span></button>';
    } else if (inApp() || isPhone()) {
      html += '<button type="button" class="shr-go" data-shr="copy">' + ICON.link + '<span>' + esc(t('copy_link')) + '</span></button>';
    } else {
      html += '<div class="shr-field"><input type="text" readonly dir="ltr" aria-label="' + esc(t('link_label')) + '" value="' + esc(d.url) + '">'
        + '<button type="button" data-shr="copy">' + esc(t('copy')) + '</button></div>';
    }
    if (p.file && (appFiles() || p.fileShare)) {
      html += '<button type="button" class="shr-item" data-shr="file"' + (p.fileShare && !p.blob ? ' disabled aria-busy="true"' : '') + '>' + ICON.file + '<span>' + esc(t('send_file')) + '</span></button>';
    }
    if (p.existed) html += '<hr><button type="button" class="shr-item is-danger" data-shr="stop">' + ICON.stop + '<span>' + esc(t('stop')) + '</span></button>';
    html += '<p class="shr-note">' + esc(d.note) + ' ' + esc(d.until) + '</p>';
    render(p, html);
    var field = p.body.querySelector('.shr-field input');
    if (field) field.addEventListener('focus', function () { field.select(); });
  }

  function load(p) {
    wait(p);
    post(cfg.store, { kind: p.kind, id: p.id }).then(function (r) {
      if (p.closed) return;
      if (r.status === 200 && r.data.ok && r.data.url) {
        p.link = r.data;
        p.existed = Boolean(r.data.existed);
        ready(p);
        return;
      }
      if (r.status === 401 || r.status === 419) fail(p, t('signed_out'), false);
      else if (r.status === 429) fail(p, t('busy'), true);
      else if (r.status === 404 || r.status === 410) fail(p, r.data.message || t('missing'), false);
      else fail(p, t('failed'), true);
    }, function () { if (!p.closed) fail(p, t('failed'), true); });
  }

  // The file, read ahead where a browser shares files (the share must start from the tap itself).
  function fetchFile(p) {
    if (!p.file || !canShareFiles()) return;
    p.fileShare = true;
    p.abort = typeof AbortController === 'function' ? new AbortController() : null;
    fetch(p.file.url, { credentials: 'same-origin', signal: p.abort ? p.abort.signal : undefined }).then(function (res) {
      if (!res.ok) throw new Error('file');
      var size = Number(res.headers.get('Content-Length') || 0);
      if (size > FILE_LIMIT) throw new Error('large');
      return res.blob();
    }).then(function (blob) {
      if (p.closed) return;
      if (blob.size > FILE_LIMIT) throw new Error('large');
      var file = new File([blob], p.file.fileName, { type: p.file.mimeType });
      if (!navigator.canShare({ files: [file] })) throw new Error('type');
      p.blob = file;
      var btn = p.body.querySelector('[data-shr="file"]');
      if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
    }).catch(function () {
      if (p.closed) return;
      p.fileShare = false;
      var btn = p.body.querySelector('[data-shr="file"]');
      if (btn) btn.remove();
    });
  }

  function act(p, what, button) {
    var d = p.link || {};
    if (what === 'retry') { load(p); return; }
    if (what === 'copy') {
      copy(d.url).then(function () { sent(p, 'copy'); toast(t('copied'), true); close(false); }, function () {
        toast(t('copy_failed'));
        var field = p.body.querySelector('.shr-field input');
        if (field) { field.focus(); field.select(); }
      });
      return;
    }
    if (what === 'share') {
      var go = null;
      try { go = navigator.share({ title: t('share_text'), text: t('share_text'), url: d.url }); } catch (e) { go = Promise.reject(e); }
      Promise.resolve(go).then(function () { sent(p, 'sheet'); close(false); }, function (e) {
        if (e && e.name === 'AbortError') return;
        // The phone would not open its sheet: the link is copied instead.
        copy(d.url).then(function () { sent(p, 'copy'); toast(t('copied'), true); close(false); }, function () { toast(t('copy_failed')); });
      });
      return;
    }
    if (what === 'file') {
      if (appFiles()) {
        Promise.resolve(window.ListenApp.shareFile({ url: p.file.url, fileName: p.file.fileName, mimeType: p.file.mimeType })).then(function () { sent(p, 'file'); close(false); }, function (e) {
          if (e && /cancel/i.test(String(e.code || '') + ' ' + String(e.message || e))) return;
          toast(t('file_failed'));
        });
        return;
      }
      if (!p.blob) return;
      var shared = null;
      try { shared = navigator.share({ files: [p.blob], title: t('share_text') }); } catch (e) { shared = Promise.reject(e); }
      Promise.resolve(shared).then(function () { sent(p, 'file'); close(false); }, function (e) { if (!e || e.name !== 'AbortError') toast(t('file_failed')); });
      return;
    }
    if (what === 'stop') {
      button.disabled = true;
      post(cfg.stop, { kind: p.kind, id: p.id }).then(function (r) {
        if (r.status === 200 && r.data.ok) { toast(r.data.message || t('stopped'), true); close(false); return; }
        button.disabled = false;
        toast(r.status === 401 || r.status === 419 ? t('signed_out') : t('failed'));
      }, function () { button.disabled = false; toast(t('failed')); });
    }
  }

  function open(opts) {
    if (!cfg.store || !opts || !opts.kind || !opts.id) return;
    if (current && current.anchor === opts.anchor && !current.sheet) { close(false); return; }
    close(true);

    var file = null;
    if (opts.file && opts.file.url) {
      var url = new URL(opts.file.url, location.href).href;
      var ext = extOf(opts.file.fileName) || extOf(url) || 'mp3';
      var name = opts.file.fileName || 'listen-voice';
      if (!extOf(name)) name += '.' + ext;
      file = { url: url, fileName: name, mimeType: MIME[ext] || 'audio/mpeg' };
    }

    var p = { kind: opts.kind, id: Number(opts.id), anchor: opts.anchor || null, file: file, closed: false, wantFocus: true };
    var el = document.createElement('div');
    el.className = 'shr';
    el.dir = document.documentElement.dir || 'ltr';
    var card = '<div class="shr-card"><i>' + ICON.wave + '</i><div><b dir="auto">' + esc(opts.text || t('title')) + '</b>'
      + (opts.meta ? '<span>' + String(opts.meta).split(' · ').map(function (part) { return '<bdi>' + esc(part) + '</bdi>'; }).join(' · ') + '</span>' : '') + '</div></div>';
    var phone = isPhone() && window.ListenSheet;
    el.innerHTML = (phone ? '' : '<div class="shr-head"><b id="shrTitle">' + esc(t('title')) + '</b><button type="button" class="shr-x" data-shr="close" aria-label="' + esc(t('close')) + '">' + ICON.close + '</button></div>')
      + card + '<div class="shr-body" aria-live="polite"></div>';
    p.el = el;
    p.body = el.querySelector('.shr-body');
    current = p;

    el.addEventListener('click', function (e) {
      var b = e.target.closest('[data-shr]');
      if (!b || b.disabled) return;
      var what = b.getAttribute('data-shr');
      if (what === 'close') { close(false); return; }
      act(p, what, b);
    });

    if (phone) {
      el.classList.add('is-sheet');
      p.sheet = window.ListenSheet.open({
        content: el,
        title: t('title'),
        label: t('title'),
        returnFocus: p.anchor,
        onClose: function () { if (current === p) { current = null; p.closed = true; if (p.abort) try { p.abort.abort(); } catch (e) {} } }
      });
    } else {
      el.classList.add('is-pop');
      el.setAttribute('role', 'dialog');
      el.setAttribute('aria-labelledby', 'shrTitle');
      document.body.appendChild(el);
      p.onDown = function (e) { if (!el.contains(e.target) && !(p.anchor && p.anchor.contains(e.target))) close(true); };
      p.onKey = function (e) {
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(false); return; }
        if (e.key !== 'Tab') return;
        var items = Array.prototype.filter.call(el.querySelectorAll('button, input'), function (n) { return !n.disabled; });
        if (!items.length) return;
        var at = items.indexOf(document.activeElement);
        e.preventDefault();
        items[(at + (e.shiftKey ? -1 : 1) + items.length) % items.length].focus();
      };
      p.onMove = function () { place(p); };
      document.addEventListener('pointerdown', p.onDown, true);
      document.addEventListener('keydown', p.onKey, true);
      window.addEventListener('resize', p.onMove);
      window.addEventListener('scroll', p.onMove, true);
      place(p);
      requestAnimationFrame(function () { requestAnimationFrame(function () { el.classList.add('is-in'); }); });
    }

    fetchFile(p);
    load(p);
  }

  window.ListenShare = {
    setup: function (c) { cfg = Object.assign(cfg, c || {}); },
    open: open,
    close: function () { close(false); },
    available: function () { return Boolean(cfg.store); }
  };
})();
