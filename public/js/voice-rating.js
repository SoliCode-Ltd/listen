/*
 * "Did this sound right?" on a voice the member made: the player that opens once a voice is made,
 * its card in History, and the free demo's player. One rating per voice (App\Services\Ratings\VoiceRatings);
 * the same voice shown in two places always shows the same rating.
 *
 *   ListenRating.setup({ url, csrf, i18n })        once, with the page's words
 *   ListenRating.mount(slot, { kind, id, rating }) the question and the two thumbs, drawn into slot
 *   ListenRating.reveal(slot) / hide(slot)         the player's thumbs, once the voice has been heard
 *   ListenRating.onChange = (key, rating) => {}    the page keeps its own copy of the voice up to date
 *
 * How it behaves:
 *  - The line always reads the question; a thank-you shows for a moment after a tap, then fades back.
 *  - Thumbs down is saved at once, and "What was off?" opens in a small panel over the page (a sheet
 *    on phones), so nothing on the page moves. Its reason and note are sent together with "Send";
 *    closing it keeps the thumbs down without a reason.
 *  - Only the other thumb changes a rating. The filled thumbs down, tapped again, opens the panel
 *    with what the member said; thumbs down given again after thumbs up brings it back.
 *  - One request at a time per voice: taps made meanwhile are kept, and only the last is sent.
 *    The server's answer is what every copy of the voice then shows.
 *  - If saving fails, the thumbs go back to what was saved and the line says so until tapped.
 */
(function () {
  'use strict';

  const REASONS = ['wrong_dialect', 'mispronounced', 'robotic', 'other'];
  const NOTE_MAX = 200;
  const THANKS_MS = 1800;
  let config = { url: '', csrf: '', i18n: {} };
  const widgets = new Map();   // key -> Set of widgets
  const saved = new Map();     // key -> { value, reason, note } as the server has it
  const shown = new Map();     // key -> what the member last chose (shown while it is saved)
  const busy = new Map();      // key -> a request is on its way
  const queued = new Map();    // key -> the latest choice made meanwhile
  let panel = null;            // the open "What was off?" panel

  const t = (k) => (config.i18n && config.i18n[k]) || k;
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const reduced = () => window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const phone = () => window.matchMedia && window.matchMedia('(max-width: 640px)').matches;
  // A rating as the page keeps it. last_reason / last_note: what the member said with their last
  // thumbs down, still known after they changed to thumbs up, so a thumbs down again brings it back.
  const clean = (r) => {
    if (!r || (r.value !== 'up' && r.value !== 'down')) return null;
    const down = r.value === 'down';
    return {
      value: r.value,
      reason: down ? (r.reason || null) : null,
      note: down ? (r.note || null) : null,
      last_reason: down ? (r.reason || null) : (r.last_reason || null),
      last_note: down ? (r.note || null) : (r.last_note || null),
    };
  };

  const UP = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 11v9H4v-9h3zm0 0 4-7c1.2 0 2 .9 2 2v3h5a2 2 0 0 1 2 2.3l-1.2 7A2 2 0 0 1 16.8 20H7"/></svg>';
  const DOWN = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 13V4h3v9h-3zm0 0-4 7c-1.2 0-2-.9-2-2v-3H6a2 2 0 0 1-2-2.3l1.2-7A2 2 0 0 1 7.2 4H17"/></svg>';
  const CLOSE = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';

  function csrf() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return (meta && meta.getAttribute('content')) || config.csrf || '';
  }

  async function post(body) {
    const doFetch = typeof window.listenFetchWithFreshCsrf === 'function' ? window.listenFetchWithFreshCsrf : fetch;
    const response = await doFetch(config.url, {
      method: 'POST',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() },
      body: JSON.stringify(body),
      credentials: 'same-origin',
    });
    const data = await response.json().catch(() => null);
    if (!response.ok || !data || data.ok !== true) throw new Error('save failed');
    return clean(data.rating);
  }

  // ── Saving: one request at a time per voice; the last choice wins ──────────

  function choose(key, kind, id, choice, message) {
    shown.set(key, choice);
    each(key, (w) => { w.retry = null; w.paint(); });
    if (message) each(key, (w) => w.say(message));
    if (busy.get(key)) { queued.set(key, { kind, id, choice }); return; }
    send(key, kind, id, choice);
  }

  function send(key, kind, id, choice) {
    busy.set(key, true);
    const body = { kind: kind, id: id, value: choice ? choice.value : null, reason: choice ? choice.reason : null, note: choice ? choice.note : null };
    post(body).then((answer) => {
      saved.set(key, answer);
      busy.set(key, false);
      const next = queued.get(key);
      queued.delete(key);
      if (next) { send(key, next.kind, next.id, next.choice); return; }
      shown.set(key, answer);
      each(key, (w) => w.paint());
      if (window.ListenRating.onChange) window.ListenRating.onChange(key, answer);
    }).catch(() => {
      busy.set(key, false);
      const next = queued.get(key);
      queued.delete(key);
      const wanted = next ? next.choice : choice;
      shown.set(key, saved.get(key) || null);
      each(key, (w) => {
        w.retry = () => choose(key, kind, id, wanted, 'thanks');
        w.paint();
        w.say('error');
      });
    });
  }

  function each(key, fn) {
    const set = widgets.get(key);
    if (!set) return;
    set.forEach((w) => { if (w.slot.isConnected) fn(w); else set.delete(w); });
  }

  // ── One rating, drawn in a slot ────────────────────────────────────────────

  function Widget(slot, opts) {
    this.slot = slot;
    this.kind = opts.kind;
    this.id = Number(opts.id);
    this.key = this.kind + ':' + this.id;
    this.retry = null;
    this.timer = null;
    if (!saved.has(this.key)) {
      saved.set(this.key, clean(opts.rating));
      shown.set(this.key, clean(opts.rating));
    }
    slot.innerHTML = '<div class="rt-row">'
      + '<span class="rt-msg" role="status" aria-live="polite">' + esc(t('question')) + '</span>'
      + '<span class="rt-btns" role="group" aria-label="' + esc(t('question')) + '">'
      + '<button type="button" class="rt-b is-up" data-rt-up aria-pressed="false" aria-label="' + esc(t('up')) + '" title="' + esc(t('up')) + '">' + UP + '</button>'
      + '<button type="button" class="rt-b is-down" data-rt-down aria-pressed="false" aria-haspopup="dialog" aria-label="' + esc(t('down')) + '" title="' + esc(t('down')) + '">' + DOWN + '</button>'
      + '</span></div>';
    this.msg = slot.querySelector('.rt-msg');
    this.up = slot.querySelector('[data-rt-up]');
    this.down = slot.querySelector('[data-rt-down]');
    this.up.addEventListener('click', () => this.tap('up'));
    this.down.addEventListener('click', () => this.tap('down'));
    this.msg.addEventListener('click', () => { if (this.retry) this.retry(); });
    this.msg.addEventListener('keydown', (e) => { if (this.retry && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); this.retry(); } });
    this.paint(true);
  }

  Widget.prototype.tap = function (which) {
    const now = shown.get(this.key);
    if (now && now.value === which) {
      // The filled thumbs down again: what the member said, to read or change. Thumbs up: nothing to do.
      if (which === 'down') openPanel(this);
      return;
    }
    const lastReason = now ? now.last_reason : null;
    const lastNote = now ? now.last_note : null;
    if (which === 'up') {
      closePanel(false);
      choose(this.key, this.kind, this.id, { value: 'up', reason: null, note: null, last_reason: lastReason, last_note: lastNote }, 'thanks');
      return;
    }
    // Thumbs down: saved at once, with what they said the last time they gave it.
    choose(this.key, this.kind, this.id, { value: 'down', reason: lastReason, note: lastNote, last_reason: lastReason, last_note: lastNote }, 'question');
    openPanel(this);
  };

  Widget.prototype.paint = function (quiet) {
    const v = shown.get(this.key);
    const value = v ? v.value : null;
    [[this.up, 'up'], [this.down, 'down']].forEach(([btn, kind]) => {
      const on = value === kind;
      if (!quiet && on && btn.getAttribute('aria-pressed') !== 'true' && !reduced()) {
        btn.classList.remove('is-pop'); void btn.offsetWidth; btn.classList.add('is-pop');
      }
      btn.classList.toggle('is-on', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  };

  // The line: the question, a moment's thank-you, or an error that stays until tapped.
  Widget.prototype.say = function (what) {
    clearTimeout(this.timer);
    const text = { question: t('question'), thanks: t('thanks'), sent: t('sent'), error: t('save_failed') }[what] || t('question');
    const msg = this.msg;
    const apply = () => {
      msg.textContent = text;
      msg.classList.toggle('is-done', what === 'thanks' || what === 'sent');
      msg.classList.toggle('is-err', what === 'error');
      msg.setAttribute('role', what === 'error' ? 'button' : 'status');
      msg.tabIndex = what === 'error' ? 0 : -1;
      msg.classList.remove('is-swap');
      this.slot.classList.toggle('has-msg', what !== 'question');
    };
    if (msg.textContent !== text && !reduced()) { msg.classList.add('is-swap'); setTimeout(apply, 140); } else apply();
    if (what === 'thanks' || what === 'sent') this.timer = setTimeout(() => this.say('question'), THANKS_MS);
  };

  // ── "What was off?": a small panel over the page, a sheet on phones ────────

  function openPanel(widget) {
    closePanel(false);
    const current = shown.get(widget.key) || {};
    let reason = current.reason || null;
    const sheet = phone();
    const el = document.createElement('div');
    el.className = 'rt-pop' + (sheet ? ' is-sheet' : '');
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-labelledby', 'rtPopTitle');
    el.dir = document.documentElement.dir || 'ltr';
    el.innerHTML = '<div class="rt-pop-head"><b id="rtPopTitle">' + esc(t('what_off')) + '</b>'
      + '<button type="button" class="rt-pop-x" data-rt-close aria-label="' + esc(t('close')) + '" title="' + esc(t('close')) + '">' + CLOSE + '</button></div>'
      + '<div class="rt-chips" role="radiogroup" aria-labelledby="rtPopTitle">'
      + REASONS.map((r) => '<button type="button" class="rt-chip" role="radio" aria-checked="false" data-rt-reason="' + r + '">' + esc(t('reason_' + r)) + '</button>').join('')
      + '</div>'
      + '<textarea class="rt-note" rows="2" maxlength="' + NOTE_MAX + '" dir="auto" aria-label="' + esc(t('note_label')) + '" placeholder="' + esc(t('note_placeholder')) + '"></textarea>'
      + '<div class="rt-pop-foot"><span class="rt-count" aria-hidden="true">0/' + NOTE_MAX + '</span>'
      + '<button type="button" class="rt-send" data-rt-send disabled>' + esc(t('send')) + '</button></div>';
    const backdrop = document.createElement('div');
    backdrop.className = 'rt-pop-backdrop' + (sheet ? ' is-sheet' : '');
    document.body.appendChild(backdrop);
    document.body.appendChild(el);

    const chips = Array.from(el.querySelectorAll('.rt-chip'));
    const note = el.querySelector('.rt-note');
    const sendBtn = el.querySelector('[data-rt-send]');
    const count = el.querySelector('.rt-count');
    note.value = current.note || '';
    const refresh = () => {
      chips.forEach((c) => {
        const on = c.dataset.rtReason === reason;
        c.classList.toggle('is-on', on);
        c.setAttribute('aria-checked', on ? 'true' : 'false');
        c.tabIndex = on || (!reason && c === chips[0]) ? 0 : -1;
      });
      count.textContent = note.value.length + '/' + NOTE_MAX;
      const changed = reason !== (current.reason || null) || note.value.trim() !== (current.note || '');
      sendBtn.disabled = !changed || (!reason && note.value.trim() === '');
    };
    chips.forEach((chip, i) => {
      chip.addEventListener('click', () => { reason = reason === chip.dataset.rtReason ? null : chip.dataset.rtReason; refresh(); });
      chip.addEventListener('keydown', (e) => {
        const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
        if (!step) return;
        e.preventDefault();
        const rtl = el.dir === 'rtl' && (e.key === 'ArrowRight' || e.key === 'ArrowLeft');
        const next = chips[(i + (rtl ? -step : step) + chips.length) % chips.length];
        next.focus();
        reason = next.dataset.rtReason;
        refresh();
      });
    });
    note.addEventListener('input', refresh);
    note.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); if (!sendBtn.disabled) sendBtn.click(); } });
    sendBtn.addEventListener('click', () => {
      const text = note.value.trim().slice(0, NOTE_MAX);
      closePanel(true);
      choose(widget.key, widget.kind, widget.id, { value: 'down', reason: reason, note: text || null, last_reason: reason, last_note: text || null }, 'sent');
    });
    el.querySelector('[data-rt-close]').addEventListener('click', () => closePanel(true));
    backdrop.addEventListener('click', () => closePanel(true));
    refresh();

    // On a phone the sheet goes down with a swipe, or springs back when the swipe was short.
    if (sheet) {
      let startY = null, moved = 0;
      el.addEventListener('pointerdown', (e) => { if (e.target.closest('textarea')) return; startY = e.clientY; moved = 0; });
      el.addEventListener('pointermove', (e) => {
        if (startY === null) return;
        moved = Math.max(0, e.clientY - startY);
        if (moved < 6) return;
        el.dataset.dragged = '1';
        el.style.transition = 'none';
        el.style.transform = 'translateY(' + moved + 'px)';
      });
      const end = () => {
        if (startY === null) return;
        startY = null;
        el.style.transition = '';
        if (moved > 80) { closePanel(true); return; }
        if (moved > 0) { el.style.transform = ''; delete el.dataset.dragged; }
      };
      el.addEventListener('pointerup', end);
      el.addEventListener('pointercancel', end);
    }

    panel = { el, backdrop, widget, onKey: null, onMove: null };
    panel.onKey = (e) => { if (e.key === 'Escape') { e.preventDefault(); closePanel(true); } else if (e.key === 'Tab') trap(e, el); };
    panel.onMove = () => place(el, widget.down);
    document.addEventListener('keydown', panel.onKey, true);
    window.addEventListener('resize', panel.onMove);
    window.addEventListener('scroll', panel.onMove, true);
    place(el, widget.down);
    requestAnimationFrame(() => { el.classList.add('is-open'); backdrop.classList.add('is-open'); });
    (chips.find((c) => c.dataset.rtReason === reason) || chips[0]).focus({ preventScroll: true });
  }

  function trap(e, el) {
    const items = Array.from(el.querySelectorAll('button:not([disabled]), textarea')).filter((n) => n.tabIndex !== -1);
    if (!items.length) return;
    const first = items[0], last = items[items.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  }

  // Under the thumb, or above it when there is no room; inside the screen; right-to-left too.
  function place(el, anchor) {
    if (el.classList.contains('is-sheet')) return;
    const a = anchor.getBoundingClientRect();
    const w = el.offsetWidth, h = el.offsetHeight, gap = 10, edge = 12;
    const rtl = el.dir === 'rtl';
    let left = rtl ? a.left : a.right - w;
    left = Math.max(edge, Math.min(left, window.innerWidth - w - edge));
    let top = a.bottom + gap;
    let below = true;
    if (top + h > window.innerHeight - edge && a.top - gap - h > edge) { top = a.top - gap - h; below = false; }
    el.style.left = Math.round(left) + 'px';
    el.style.top = Math.round(top) + 'px';
    el.classList.toggle('is-above', !below);
  }

  function closePanel(returnFocus) {
    if (!panel) return;
    const { el, backdrop, widget, onKey, onMove } = panel;
    panel = null;
    document.removeEventListener('keydown', onKey, true);
    window.removeEventListener('resize', onMove);
    window.removeEventListener('scroll', onMove, true);
    if (el.dataset.dragged) el.style.transform = '';
    el.classList.remove('is-open');
    backdrop.classList.remove('is-open');
    // Removed once it has slid away (the sheet takes longer than the small panel), or at once without motion.
    let gone = false;
    const remove = () => { if (!gone) { gone = true; el.remove(); backdrop.remove(); } };
    if (reduced()) remove();
    else {
      el.addEventListener('transitionend', (e) => { if (e.target === el && e.propertyName === 'transform') remove(); });
      setTimeout(remove, 320);
    }
    if (returnFocus && widget.down.isConnected) widget.down.focus({ preventScroll: true });
  }

  window.ListenRating = {
    setup(options) {
      config = Object.assign({ url: '', csrf: '', i18n: {} }, options || {});
    },
    mount(slot, opts) {
      if (!slot || !opts || !opts.id) return null;
      if (panel && panel.widget.slot === slot) closePanel(false);
      const w = new Widget(slot, opts);
      if (!widgets.has(w.key)) widgets.set(w.key, new Set());
      widgets.get(w.key).add(w);
      return w;
    },
    reveal(slot) { if (slot) slot.classList.add('is-shown'); },
    hide(slot) {
      if (!slot) return;
      slot.classList.remove('is-shown');
      if (panel && panel.widget.slot === slot) closePanel(false);
    },
    state(kind, id) { return shown.get(kind + ':' + Number(id)) || null; },
    onChange: null,
  };
})();
