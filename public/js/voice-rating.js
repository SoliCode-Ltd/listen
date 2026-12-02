/*
 * "Did this sound right?" on a voice the member made: the player that opens once a voice is made,
 * its card in History, and the free demo's player. One rating per voice (App\Services\Ratings\VoiceRatings);
 * the same voice shown in two places shows the same rating in both.
 *
 *   ListenRating.setup({ url, i18n })              once, with the page's words
 *   ListenRating.mount(root, { kind, id, rating, mode })
 *       root: an element to draw into (mode "card" or "demo"), or { head, more } for the player
 *       (mode "dock": the thumbs in its top line, the rest under it)
 *   ListenRating.reveal(root)                      the player's thumbs, once the voice has been heard
 *   ListenRating.onChange = (key, rating) => {}    the page keeps its own copy of the voice up to date
 *
 * Each tap is shown at once and saved; if saving fails, the thumb goes back and the member can
 * tap the message to try again. A note being written is kept while the page redraws its cards.
 */
(function () {
  'use strict';

  const REASONS = ['wrong_dialect', 'mispronounced', 'robotic', 'other'];
  const NOTE_MAX = 200;
  let config = { url: '', i18n: {} };
  const widgets = new Map();   // key -> Set of widgets
  const states = new Map();    // key -> { value, reason, note } as saved
  const seqs = new Map();      // key -> taps counted
  const drafts = new Map();    // key -> note being written
  let uid = 0;

  const t = (k) => (config.i18n && config.i18n[k]) || k;
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const reduced = () => window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const clean = (r) => (r && (r.value === 'up' || r.value === 'down')) ? { value: r.value, reason: r.reason || null, note: r.note || null } : null;

  const UP = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 11v9H4v-9h3zm0 0 4-7c1.2 0 2 .9 2 2v3h5a2 2 0 0 1 2 2.3l-1.2 7A2 2 0 0 1 16.8 20H7"/></svg>';
  const DOWN = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 13V4h3v9h-3zm0 0-4 7c-1.2 0-2-.9-2-2v-3H6a2 2 0 0 1-2-2.3l1.2-7A2 2 0 0 1 7.2 4H17"/></svg>';

  function csrf() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return (meta && meta.getAttribute('content')) || config.csrf || '';
  }

  async function send(body) {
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

  function Widget(root, opts) {
    this.id = ++uid;
    this.kind = opts.kind;
    this.clip = Number(opts.id);
    this.key = this.kind + ':' + this.clip;
    this.mode = opts.mode || 'card';
    this.head = root.head || root;
    this.moreHost = root.more || root;
    this.view = states.has(this.key) ? states.get(this.key) : clean(opts.rating);
    this.open = false;
    this.message = this.view ? 'thanks' : 'question';
    this.retry = null;
    if (!states.has(this.key)) states.set(this.key, this.view);
    this.build();
    // A note left half-written is still there when the card is drawn again.
    if (drafts.has(this.key) && this.view && this.view.value === 'down') this.setOpen(true, false);
    this.paint(false);
  }

  Widget.prototype.build = function () {
    const w = this.id;
    const head = '<span class="rt-msg" data-rt-msg role="status" aria-live="polite"></span>'
      + '<span class="rt-btns" role="group" aria-label="' + esc(t('question')) + '">'
      + '<button type="button" class="rt-b is-up" data-rt-up aria-pressed="false" aria-label="' + esc(t('up')) + '" title="' + esc(t('up')) + '">' + UP + '</button>'
      + '<button type="button" class="rt-b is-down" data-rt-down aria-pressed="false" aria-label="' + esc(t('down')) + '" title="' + esc(t('down')) + '">' + DOWN + '</button></span>';
    const more = (this.mode === 'dock' ? '<p class="rt-flash" data-rt-flash role="status" aria-live="polite"></p>' : '')
      + '<div class="rt-more" data-rt-more><div class="rt-more-in">'
      + '<b class="rt-what" id="rt-what-' + w + '">' + esc(t('what_off')) + '</b>'
      + '<div class="rt-chips" role="radiogroup" aria-labelledby="rt-what-' + w + '">'
      + REASONS.map((r) => '<button type="button" class="rt-chip" role="radio" aria-checked="false" data-rt-reason="' + r + '">' + esc(t('reason_' + r)) + '</button>').join('')
      + '</div><div class="rt-note"><input type="text" maxlength="' + NOTE_MAX + '" dir="auto" data-rt-note aria-label="' + esc(t('note_label')) + '" placeholder="' + esc(t('note_placeholder')) + '">'
      + '<button type="button" class="rt-send" data-rt-send disabled>' + esc(t('send')) + '</button></div>'
      + '<span class="rt-count" data-rt-count aria-hidden="true">0/' + NOTE_MAX + '</span></div></div>';

    if (this.mode === 'dock') {
      this.head.innerHTML = '<span class="rt-row rt-in-head" data-rt-row>' + head + '</span>';
      this.moreHost.innerHTML = more;
    } else {
      this.head.innerHTML = '<div class="rt" data-rt><div class="rt-row" data-rt-row>' + head + '</div>' + more + '</div>';
    }
    const q = (s) => this.head.querySelector(s) || this.moreHost.querySelector(s);
    this.el = {
      msg: q('[data-rt-msg]'), up: q('[data-rt-up]'), down: q('[data-rt-down]'), flash: q('[data-rt-flash]'),
      more: q('[data-rt-more]'), note: q('[data-rt-note]'), sendBtn: q('[data-rt-send]'), count: q('[data-rt-count]'),
      chips: Array.from((this.moreHost || this.head).querySelectorAll('[data-rt-reason]')),
    };
    const draft = drafts.get(this.key);
    if (draft) this.el.note.value = draft;

    this.el.up.addEventListener('click', () => this.tap('up'));
    this.el.down.addEventListener('click', () => this.tap('down'));
    this.el.chips.forEach((chip) => chip.addEventListener('click', () => this.choose(chip.getAttribute('data-rt-reason'))));
    this.el.chips.forEach((chip, i, all) => chip.addEventListener('keydown', (e) => {
      const step = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1 : e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 0;
      if (!step) return;
      e.preventDefault();
      const rtl = getComputedStyle(chip).direction === 'rtl' && (e.key === 'ArrowRight' || e.key === 'ArrowLeft');
      all[(i + (rtl ? -step : step) + all.length) % all.length].focus();
    }));
    this.el.note.addEventListener('input', () => {
      drafts.set(this.key, this.el.note.value);
      this.paintNote();
    });
    this.el.note.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); this.sendNote(); } });
    this.el.sendBtn.addEventListener('click', () => this.sendNote());
    this.el.msg.addEventListener('click', () => { if (this.retry) this.retry(); });
    this.el.msg.addEventListener('keydown', (e) => { if (this.retry && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); this.retry(); } });
    if (this.el.flash) this.el.flash.addEventListener('click', () => { if (this.retry) this.retry(); });
  };

  Widget.prototype.tap = function (which) {
    const now = this.view ? this.view.value : null;
    const next = now === which ? null : which;
    const view = next === null ? null : { value: next, reason: next === 'down' && now === 'down' ? this.view.reason : null, note: null };
    this.setOpen(next === 'down', true);
    if (next !== 'down') drafts.delete(this.key);
    this.save(view, { value: next }, next === 'up' ? 'thanks' : 'question');
  };

  Widget.prototype.choose = function (reason) {
    if (!this.view || this.view.value !== 'down') return;
    this.save({ value: 'down', reason: reason, note: this.view.note }, { value: 'down', reason: reason }, 'question');
  };

  Widget.prototype.sendNote = function () {
    const note = this.el.note.value.trim().slice(0, NOTE_MAX);
    if (!note || !this.view || this.view.value !== 'down') return;
    const view = { value: 'down', reason: this.view.reason, note: note };
    this.save(view, { value: 'down', reason: this.view.reason, note: note }, 'sent', () => {
      drafts.delete(this.key);
      this.el.note.value = '';
      this.setOpen(false, true);
    });
  };

  // Shown at once; saved; put back, with a way to try again, if it could not be saved.
  Widget.prototype.save = function (view, body, message, onSaved) {
    const before = states.get(this.key) || null;
    const seq = (seqs.get(this.key) || 0) + 1;
    seqs.set(this.key, seq);
    this.retry = null;
    this.view = view;
    this.message = message;
    this.paint(true);
    sync(this.key, this, view, message);
    const payload = Object.assign({ kind: this.kind, id: this.clip, seq: seq, value: null, reason: null, note: null }, body);
    const attempt = () => send(payload).then((saved) => {
      if (seqs.get(this.key) !== seq) return; // a later tap has the last word
      states.set(this.key, saved);
      this.retry = null;
      if (typeof onSaved === 'function') onSaved();
      if (window.ListenRating.onChange) window.ListenRating.onChange(this.key, saved);
      sync(this.key, this, saved, this.message);
    }).catch(() => {
      if (seqs.get(this.key) !== seq) return;
      this.view = before;
      if (!before || before.value !== 'down') this.setOpen(false, true);
      this.message = 'error';
      this.retry = () => {
        this.retry = null;
        this.view = view;
        this.message = message;
        if (view && view.value === 'down' && !onSaved) this.setOpen(true, true);
        this.paint(true);
        sync(this.key, this, view, message);
        attempt();
      };
      this.paint(true);
      sync(this.key, this, before, 'error', this.retry);
    });
    attempt();
  };

  Widget.prototype.setOpen = function (open, animate) {
    this.open = open;
    const more = this.el.more;
    if (!more) return;
    more.classList.toggle('no-anim', !animate || reduced());
    more.classList.toggle('is-open', open);
    more.setAttribute('aria-hidden', open ? 'false' : 'true');
    more.querySelectorAll('button, input').forEach((el) => { el.tabIndex = open ? 0 : -1; });
  };

  Widget.prototype.paintNote = function () {
    const len = this.el.note.value.trim().length;
    this.el.count.textContent = this.el.note.value.length + '/' + NOTE_MAX;
    this.el.sendBtn.disabled = len === 0;
  };

  Widget.prototype.paint = function (animate) {
    const v = this.view ? this.view.value : null;
    this.el.up.classList.toggle('is-on', v === 'up');
    this.el.down.classList.toggle('is-on', v === 'down');
    this.el.up.setAttribute('aria-pressed', v === 'up' ? 'true' : 'false');
    this.el.down.setAttribute('aria-pressed', v === 'down' ? 'true' : 'false');
    if (animate && !reduced()) {
      const pressed = v === 'up' ? this.el.up : v === 'down' ? this.el.down : null;
      if (pressed) { pressed.classList.remove('is-pop'); void pressed.offsetWidth; pressed.classList.add('is-pop'); }
    }
    this.el.chips.forEach((chip) => {
      const on = !!(this.view && this.view.reason === chip.getAttribute('data-rt-reason'));
      chip.classList.toggle('is-on', on);
      chip.setAttribute('aria-checked', on ? 'true' : 'false');
    });
    this.paintNote();

    const text = { question: t('question'), thanks: t('thanks'), sent: t('sent'), error: t('save_failed') }[this.message] || t('question');
    const msg = this.el.msg;
    const apply = () => {
      msg.textContent = text;
      msg.classList.toggle('is-done', this.message === 'thanks' || this.message === 'sent');
      msg.classList.toggle('is-err', this.message === 'error');
      msg.setAttribute('role', this.message === 'error' ? 'button' : 'status');
      msg.tabIndex = this.message === 'error' ? 0 : -1;
      msg.classList.remove('is-swap');
    };
    if (animate && !reduced() && msg.textContent && msg.textContent !== text) {
      msg.classList.add('is-swap');
      setTimeout(apply, 140);
    } else {
      apply();
    }
    // The player on a phone: the thanks has a line of its own, and fades away.
    if (this.el.flash) {
      const flash = this.el.flash;
      if (animate && this.message !== 'question') {
        flash.textContent = text;
        flash.classList.toggle('is-err', this.message === 'error');
        flash.classList.remove('is-on'); void flash.offsetWidth; flash.classList.add('is-on');
      } else if (!animate) {
        flash.classList.remove('is-on');
      }
    }
  };

  // The same voice shown elsewhere on the page (the player and its card) follows.
  function sync(key, from, view, message, retry) {
    (widgets.get(key) || new Set()).forEach((w) => {
      if (w === from || !w.head.isConnected) return;
      w.view = view;
      w.message = message;
      w.retry = retry || null;
      w.setOpen(!!(view && view.value === 'down' && w.open), false);
      w.paint(false);
    });
  }

  window.ListenRating = {
    setup(options) {
      config = Object.assign({ url: '', i18n: {} }, options || {});
    },
    mount(root, opts) {
      if (!root || !opts || !opts.id) return null;
      const w = new Widget(root, opts);
      const key = w.key;
      if (!widgets.has(key)) widgets.set(key, new Set());
      const set = widgets.get(key);
      set.forEach((old) => { if (!old.head.isConnected) set.delete(old); });
      set.add(w);
      return w;
    },
    // The player's thumbs come once the voice has been heard (a few seconds, or to its end).
    reveal(root) {
      const head = root && (root.head || root);
      if (!head) return;
      head.classList.add('is-shown');
    },
    hide(root) {
      const head = root && (root.head || root);
      if (head) head.classList.remove('is-shown');
    },
    state(kind, id) { return states.get(kind + ':' + Number(id)) || null; },
    onChange: null,
  };
})();
