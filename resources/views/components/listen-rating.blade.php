{{-- "How is Listen so far?": a member's stars for Listen itself (App\Support\Ratings\ListenRatings),
     asked once in the studio a moment after they finish listening to a voice. On a phone and in the
     apps it is the same sheet from the foot of the screen as the studio's lists (ListenSheet); on a
     wide screen a small card in the corner. Nothing here unless this member may still be asked. --}}
@php
  $lrUser = auth()->user();
  // Came by the owner's direct link (/dashboard/rate): the question opens at once.
  $lrLink = $lrUser !== null && session(\App\Http\Controllers\ListenRatingController::OPEN) === true
      && rescue(fn (): bool => \App\Support\Ratings\ListenRatings::linkOpens($lrUser), false, false);
  $lrMaybe = $lrLink || ($lrUser !== null && \App\Support\Ratings\ListenRatings::asks() && rescue(function () use ($lrUser): bool {
      $row = \App\Models\ListenRating::query()->where('user_id', $lrUser->id)->first(['stars', 'asked_times']);

      return $row === null || ($row->stars === null && $row->asked_times < \App\Support\Ratings\ListenRatings::ASK_TIMES);
  }, false, false));
@endphp
@if($lrMaybe)
@php
  $lrCfg = [
      'ask' => route('listen-rating.ask'),
      'save' => route('listen-rating.store'),
      'words' => __('ui.listen_rating.words'),
      'moreGood' => __('ui.listen_rating.more_good'),
      'moreBad' => __('ui.listen_rating.more_bad'),
      'failed' => __('ui.listen_rating.failed'),
      'label' => __('ui.listen_rating.question'),
      'open' => $lrLink,
  ];
@endphp
<div class="lr-panel" id="listenRatingPanel" hidden dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
  <button type="button" class="lr-x" data-lr-close aria-label="{{ __('ui.listen_rating.close') }}">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
  </button>
  <div class="lr-ask">
    <h2 class="lr-q" id="listenRatingTitle">{{ __('ui.listen_rating.question') }}</h2>
    <p class="lr-sub" data-lr-sub>{{ __('ui.listen_rating.sub') }}</p>
    <div class="lr-stars" role="radiogroup" aria-labelledby="listenRatingTitle">
      @for($i = 1; $i <= 5; $i++)
        <button type="button" class="lr-star" role="radio" aria-checked="false" data-lr-star="{{ $i }}" aria-label="{{ __('ui.listen_rating.star', ['n' => $i]) }}" tabindex="{{ $i === 1 ? 0 : -1 }}">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.6l2.9 5.9 6.5.9-4.7 4.6 1.1 6.5L12 17.4l-5.8 3.1 1.1-6.5L2.6 9.4l6.5-.9z"/></svg>
        </button>
      @endfor
    </div>
    <p class="lr-word" data-lr-word aria-live="polite"></p>
    <button type="button" class="lr-later" data-lr-close data-lr-later>{{ __('ui.listen_rating.later') }}</button>
    <div class="lr-more" data-lr-more>
      <div>
        <div class="lr-more-in">
          <label class="lr-label" for="listenRatingComment" data-lr-label>{{ __('ui.listen_rating.more_good') }}</label>
          <textarea id="listenRatingComment" class="lr-text" rows="3" maxlength="500" dir="auto" placeholder="{{ __('ui.listen_rating.placeholder') }}"></textarea>
          <p class="lr-note">{{ __('ui.listen_rating.may_show') }}</p>
          <p class="lr-err" data-lr-err role="alert" hidden></p>
          <button type="button" class="lr-send" data-lr-send>{{ __('ui.listen_rating.send') }}</button>
        </div>
      </div>
    </div>
  </div>
  <div class="lr-thanks" data-lr-thanks aria-hidden="true">
    <span class="lr-ok"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>
    <strong>{{ __('ui.listen_rating.thanks') }}</strong>
    <span>{{ __('ui.listen_rating.saved') }}</span>
  </div>
</div>

<style>
  .lr-panel { --lr-ease: cubic-bezier(.2, .8, .2, 1); --lr-star: #F5A80B; position: relative; color: var(--text); text-align: start; }
  /* A wide screen: a card in the corner that rises into place; the page behind stays in use. */
  .lr-panel.is-card {
    position: fixed; z-index: 9990; inset-block-end: 24px; inset-inline-end: 24px; width: min(372px, calc(100vw - 32px));
    padding: 22px 22px 20px; border: 1px solid var(--line); border-radius: 18px; background: var(--surface);
    box-shadow: 0 24px 60px -18px rgb(0 0 0 / .45), 0 2px 6px rgb(0 0 0 / .08);
    opacity: 0; transform: translateY(18px) scale(.985); transition: opacity .2s ease, transform .2s ease;
  }
  .lr-panel.is-card.is-in { opacity: 1; transform: none; transition: opacity .32s ease, transform .42s var(--lr-ease); }
  /* A phone: inside the sheet from the foot of the screen (ListenSheet). */
  .ls-sheet .lr-panel { padding: 4px 10px 6px; }
  .lr-x { position: absolute; inset-block-start: 12px; inset-inline-end: 12px; display: grid; place-items: center; width: 32px; height: 32px; padding: 0; border: 0; border-radius: 999px; background: transparent; color: var(--muted); cursor: pointer; transition: background-color .16s ease, color .16s ease; }
  .ls-sheet .lr-x { display: none; }
  .lr-x svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; }
  @media (hover: hover) { .lr-x:hover { background: var(--surface2); color: var(--text); } }
  .lr-q { margin: 0; padding-inline-end: 34px; font-size: 1.06rem; font-weight: 700; line-height: 1.45; color: var(--text); }
  .ls-sheet .lr-q { padding-inline-end: 0; }
  .lr-sub { margin: 6px 0 0; color: var(--muted); font-size: .86rem; line-height: 1.6; }
  .lr-stars { display: flex; justify-content: center; gap: 6px; margin: 16px 0 2px; direction: ltr; }
  .lr-star { display: grid; place-items: center; width: 46px; height: 46px; padding: 0; border: 0; border-radius: 12px; background: transparent; cursor: pointer; -webkit-tap-highlight-color: transparent; }
  .lr-star svg { width: 36px; height: 36px; fill: transparent; stroke: color-mix(in oklab, var(--muted) 80%, transparent); stroke-width: 1.5; stroke-linejoin: round; transition: fill .18s ease, stroke .18s ease, transform .22s var(--lr-ease); }
  .lr-star.is-lit svg { fill: var(--lr-star); stroke: var(--lr-star); }
  .lr-star.is-pop svg { transform: scale(1.24); }
  .lr-star:active svg { transform: scale(.9); }
  .lr-star:focus-visible, .lr-x:focus-visible, .lr-later:focus-visible, .lr-send:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 2px; }
  .lr-word { min-height: 1.5em; margin: 0; text-align: center; color: var(--lr-star); font-size: .88rem; font-weight: 600; opacity: 0; transition: opacity .2s ease; }
  .lr-word.is-on { opacity: 1; }
  .lr-later { display: block; margin: 2px auto 0; padding: 8px 14px; border: 0; border-radius: 999px; background: transparent; color: var(--muted); font: inherit; font-size: .86rem; font-weight: 500; cursor: pointer; transition: color .16s ease, opacity .2s ease; }
  @media (hover: hover) { .lr-later:hover { color: var(--text); } }
  /* The second step opens in place: the height eases open and its fields rise in a moment later. */
  .lr-more { display: grid; grid-template-rows: 0fr; transition: grid-template-rows .36s var(--lr-ease); }
  .lr-more > div { min-height: 0; overflow: hidden; }
  .lr-more-in { padding-top: 10px; opacity: 0; transform: translateY(10px); transition: opacity .26s ease .08s, transform .3s var(--lr-ease) .08s; }
  .lr-panel.is-rated .lr-more { grid-template-rows: 1fr; }
  .lr-panel.is-rated .lr-more-in { opacity: 1; transform: none; }
  .lr-panel.is-rated .lr-later, .lr-panel.is-rated .lr-sub { display: none; }
  .lr-label { display: block; margin-bottom: 6px; font-size: .86rem; font-weight: 600; color: var(--text); }
  .lr-text { display: block; width: 100%; min-height: 78px; padding: 10px 12px; border: 1px solid var(--line-strong, var(--line)); border-radius: 12px; background: var(--surface2); color: var(--text); font: inherit; font-size: 16px; line-height: 1.5; resize: none; transition: border-color .16s ease, box-shadow .16s ease; }
  .lr-text:focus { outline: 0; border-color: var(--brand-accent, #7659FA); box-shadow: 0 0 0 3px color-mix(in oklab, var(--brand-accent, #7659FA) 18%, transparent); }
  .lr-note { margin: 6px 0 0; color: var(--muted); font-size: .76rem; line-height: 1.55; }
  .lr-err { margin: 8px 0 0; color: var(--danger); font-size: .84rem; font-weight: 600; }
  .lr-send { display: block; width: 100%; min-height: 48px; margin-top: 12px; border: 0; border-radius: 999px; background: var(--brand-accent, #7659FA); color: #fff; font: inherit; font-size: .96rem; font-weight: 600; cursor: pointer; transition: transform .14s ease, opacity .16s ease, background-color .16s ease; }
  .lr-send:active { transform: scale(.975); }
  .lr-send[disabled] { opacity: .65; cursor: default; }
  /* "Thank you": over the panel, the tick drawing itself. */
  .lr-thanks { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; gap: 6px; border-radius: inherit; background: var(--surface); text-align: center; opacity: 0; visibility: hidden; transition: opacity .24s ease, visibility 0s linear .24s; }
  .lr-thanks strong { font-size: 1.06rem; color: var(--text); }
  .lr-thanks span:last-child { color: var(--muted); font-size: .88rem; }
  .lr-panel.is-done .lr-thanks { opacity: 1; visibility: visible; transition: opacity .24s ease, visibility 0s; }
  .lr-ok { display: grid; place-items: center; width: 54px; height: 54px; margin-bottom: 6px; border-radius: 999px; background: color-mix(in oklab, var(--ok, #32c58d) 16%, transparent); transform: scale(.6); transition: transform .34s cubic-bezier(.2, 1.4, .4, 1) .05s; }
  .lr-ok svg { width: 26px; height: 26px; fill: none; stroke: var(--ok, #32c58d); stroke-width: 2.6; stroke-linecap: round; stroke-linejoin: round; }
  .lr-ok path { stroke-dasharray: 24; stroke-dashoffset: 24; transition: stroke-dashoffset .32s ease .2s; }
  .lr-panel.is-done .lr-ok { transform: none; }
  .lr-panel.is-done .lr-ok path { stroke-dashoffset: 0; }
  @media (prefers-reduced-motion: reduce) {
    .lr-panel, .lr-panel.is-card, .lr-panel.is-card.is-in, .lr-star svg, .lr-more, .lr-more-in, .lr-thanks, .lr-ok, .lr-ok path, .lr-word { transition: none; }
    .lr-ok path { stroke-dashoffset: 0; }
  }
</style>

<script>
(function () {
  var panel = document.getElementById('listenRatingPanel');
  if (!panel) return;
  var cfg = @json($lrCfg);
  var stars = Array.prototype.slice.call(panel.querySelectorAll('[data-lr-star]'));
  var word = panel.querySelector('[data-lr-word]');
  var label = panel.querySelector('[data-lr-label]');
  var text = document.getElementById('listenRatingComment');
  var send = panel.querySelector('[data-lr-send]');
  var err = panel.querySelector('[data-lr-err]');
  var chosen = 0, open = false, sheet = null, tries = 0, asking = false, shown = false, timer = 0;

  function token() { var m = document.querySelector('meta[name="csrf-token"]'); return (m && m.getAttribute('content')) || ''; }
  function post(url, body) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token() }, body: JSON.stringify(body || {}) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, data: d }; }); });
  }
  function phone() { return Boolean(window.ListenSheet && window.ListenSheet.isPhone()); }

  function paint(n, pop) {
    stars.forEach(function (s, i) {
      var lit = i < n;
      if (pop && lit) {
        window.setTimeout(function () { s.classList.add('is-lit', 'is-pop'); window.setTimeout(function () { s.classList.remove('is-pop'); }, 200); }, i * 55);
      } else {
        s.classList.toggle('is-lit', lit);
      }
      if (!lit) s.classList.remove('is-lit');
    });
  }
  function say(n) {
    word.textContent = n ? (cfg.words[n] || '') : '';
    word.classList.toggle('is-on', Boolean(n));
  }

  function choose(n) {
    chosen = n;
    stars.forEach(function (s, i) { s.setAttribute('aria-checked', i + 1 === n ? 'true' : 'false'); s.tabIndex = i + 1 === n ? 0 : -1; });
    paint(n, true);
    say(n);
    label.textContent = n >= 4 ? cfg.moreGood : cfg.moreBad;
    err.hidden = true;
    // The stars are kept at once: a member who closes the sheet now has still rated.
    post(cfg.save, { stars: n }).then(function (r) {
      if (!r.ok || !r.data.ok) { err.textContent = (r.data && r.data.message) || cfg.failed; err.hidden = false; }
    }).catch(function () { err.textContent = cfg.failed; err.hidden = false; });
    window.setTimeout(function () { panel.classList.add('is-rated'); }, 320);
  }

  function close() {
    if (!open) return;
    open = false;
    window.clearTimeout(timer);
    document.removeEventListener('keydown', onKey, true);
    // The sheet slides away with a still copy of the panel; the panel itself goes back hidden.
    if (sheet) { var s = sheet; sheet = null; s.close(false, 'done'); panel.hidden = true; return; }
    panel.classList.remove('is-in');
    window.setTimeout(function () { panel.hidden = true; panel.classList.remove('is-card'); }, 220);
  }
  function onKey(e) { if (e.key === 'Escape' && !sheet) { e.preventDefault(); close(); } }

  function show() {
    if (open || shown) return;
    open = true; shown = true;
    panel.hidden = false;
    if (phone()) {
      sheet = window.ListenSheet.open({ content: panel, label: cfg.label, onClose: function () { sheet = null; open = false; panel.hidden = true; } });
      // The phone's keyboard must not cover the comment: the sheet rides above it.
      var vv = window.visualViewport;
      if (vv && sheet && sheet.el) {
        var el = sheet.el, lift = function () { el.style.bottom = Math.max(0, window.innerHeight - vv.height - vv.offsetTop) + 'px'; };
        vv.addEventListener('resize', lift); vv.addEventListener('scroll', lift);
      }
    } else {
      panel.classList.add('is-card');
      panel.setAttribute('role', 'dialog');
      panel.setAttribute('aria-labelledby', 'listenRatingTitle');
      // Two frames, so the card is drawn in its starting place before it rises.
      requestAnimationFrame(function () { requestAnimationFrame(function () { panel.classList.add('is-in'); }); });
      document.addEventListener('keydown', onKey, true);
    }
  }

  stars.forEach(function (s, i) {
    s.addEventListener('click', function () { choose(i + 1); });
    s.addEventListener('mouseenter', function () { if (!chosen) { paint(i + 1, false); say(i + 1); } });
    s.addEventListener('keydown', function (e) {
      var d = e.key === 'ArrowRight' || e.key === 'ArrowUp' ? 1 : (e.key === 'ArrowLeft' || e.key === 'ArrowDown' ? -1 : 0);
      if (!d) return;
      e.preventDefault();
      var next = Math.min(5, Math.max(1, (chosen || i + 1) + d));
      stars[next - 1].focus();
      choose(next);
    });
  });
  panel.querySelector('.lr-stars').addEventListener('mouseleave', function () { if (!chosen) { paint(0, false); say(0); } });
  Array.prototype.forEach.call(panel.querySelectorAll('[data-lr-close]'), function (b) { b.addEventListener('click', close); });

  send.addEventListener('click', function () {
    if (!chosen || send.disabled) return;
    send.disabled = true;
    err.hidden = true;
    post(cfg.save, { stars: chosen, comment: text.value }).then(function (r) {
      if (!r.ok || !r.data.ok) { throw new Error((r.data && r.data.message) || cfg.failed); }
      panel.classList.add('is-done');
      panel.querySelector('[data-lr-thanks]').setAttribute('aria-hidden', 'false');
      timer = window.setTimeout(close, 2000);
    }).catch(function (e) { send.disabled = false; err.textContent = (e && e.message) || cfg.failed; err.hidden = false; });
  });

  // A moment after the member finishes listening to a voice, never while one is being made or
  // another sheet or dialog is open: the server says whether this is the time (and counts it).
  // Only a sheet or dialog that is really on screen counts: the studio's pickers (voice, dialect,
  // emotion) stay in the page after they close, folded inside a hidden box, and a member who had
  // opened one was never asked.
  function onScreen(el) { return el.getClientRects().length > 0; }
  function busy() {
    return Array.prototype.some.call(document.querySelectorAll('.ls-sheet, dialog[open], [aria-modal="true"]:not([hidden])'), onScreen) || Boolean(document.activeElement && /^(TEXTAREA|INPUT)$/.test(document.activeElement.tagName));
  }
  function maybe() {
    if (shown || asking || tries >= 2 || busy()) return;
    asking = true; tries += 1;
    post(cfg.ask, {}).then(function (r) { asking = false; if (r.ok && r.data.ask && !busy()) show(); }).catch(function () { asking = false; });
  }
  document.addEventListener('ended', function (e) {
    if (!e.target || e.target.tagName !== 'AUDIO') return;
    window.setTimeout(maybe, 1800);
  }, true);
  // Came by the owner's direct link: open at once, without asking the server (that would count as an asking).
  if (cfg.open) { window.setTimeout(show, 700); }
  // For the site's own checks and the admin's preview: shows the sheet without asking the server.
  window.ListenRatingPrompt = { show: show, close: close };
})();
</script>
@endif
