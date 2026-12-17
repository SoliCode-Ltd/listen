{{-- "Did this sound right?" on a voice the member made (public/js/voice-rating.js): its look and its
     words, once per page. The studio and the free demo draw it where their voices play. --}}
<style>
  /* The question and two thumbs: one design wherever a voice plays (the studio's player, History, the demo). */
  .rt-row { display: flex; align-items: center; justify-content: space-between; gap: .75rem; min-width: 0; }
  .rt-msg { min-width: 0; overflow: hidden; color: var(--muted); font-size: .88rem; line-height: 1.5; white-space: nowrap; text-overflow: ellipsis; transition: opacity .14s ease, color .14s ease; }
  .rt-msg.is-swap { opacity: 0; }
  .rt-msg.is-done { color: var(--text); font-weight: 600; }
  .rt-msg.is-err { color: color-mix(in oklab, var(--danger) 85%, var(--text)); font-weight: 600; text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }
  .rt-btns { display: flex; flex: none; gap: .4rem; }
  .rt-b {
    display: grid; place-items: center; width: 34px; height: 34px; padding: 0; border: 1px solid var(--line); border-radius: 999px;
    background: transparent; color: var(--muted); cursor: pointer;
    transition: background-color .18s ease, border-color .18s ease, color .18s ease, transform .18s cubic-bezier(.2, .8, .2, 1);
  }
  .rt-b svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
  .rt-b:active { transform: scale(.92); }
  .rt-b:focus-visible, .rt-chip:focus-visible, .rt-send:focus-visible, .rt-msg:focus-visible, .rt-pop-x:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 3px; }
  @media (hover: hover) { .rt-b:not(.is-on):hover { border-color: color-mix(in oklab, var(--brand-accent, #7659FA) 45%, var(--line)); color: var(--text); } }
  .rt-b.is-up.is-on { border-color: var(--brand-accent, #7659FA); background: var(--brand-accent, #7659FA); color: #fff; }
  .rt-b.is-down.is-on { border-color: var(--danger); background: var(--danger); color: #fff; }
  .rt-b.is-pop { animation: rt-pop .32s cubic-bezier(.3, 1.4, .5, 1); }
  @keyframes rt-pop { 40% { transform: scale(1.12); } }

  /* The players: the thumbs at the end of the top line, once the voice has been heard. */
  .output-dock-head .rt-slot { display: flex; flex: 0 1 auto; min-width: 0; margin-inline-start: auto; opacity: 0; visibility: hidden; transform: translateY(2px); transition: opacity .25s ease, transform .25s ease, visibility 0s linear .25s; }
  .output-dock-head .rt-slot.is-shown { opacity: 1; visibility: visible; transform: none; transition: opacity .25s ease, transform .25s ease, visibility 0s; }
  /* Never narrower than its two thumbs: squeezed below that, the second one fell outside the card. */
  .output-dock-head .rt-slot:not(:empty) { min-width: calc(2 * 34px + .4rem); }
  .output-dock-head .rt-slot .rt-msg { font-size: .8rem; }
  .output-dock-head .rt-slot .rt-row { gap: .6rem; }
  .demo-rating-head { display: flex; align-items: center; gap: .35rem .9rem; min-width: 0; margin-bottom: .6rem; }
  /* The title gives way on the narrowest phones (it goes onto two lines), so the thumbs and Share stay whole. */
  .demo-rating-head .panel-title { margin-bottom: 0 !important; min-width: 0; flex: 0 1 auto; }
  @media (max-width: 640px) {
    /* One size for a finger, in the studio, History and the demo alike. */
    .rt-b { width: 40px; height: 40px; }
    .rt-b svg { width: 18px; height: 18px; }
    .output-dock-head .rt-slot:not(:empty) { min-width: calc(2 * 40px + .4rem); }
    /* No room for the question beside the player's title: the thumbs alone, the thank-you in their place for a moment. */
    .output-dock-head .rt-slot .rt-msg { display: none; }
    .output-dock-head .rt-slot.has-msg .rt-msg { display: block; }
  }

  /* "What was off?": a small panel over the page (a sheet from the bottom on phones). */
  .rt-pop-backdrop { position: fixed; inset: 0; z-index: 1200; background: transparent; }
  .rt-pop-backdrop.is-sheet { background: rgba(17, 15, 26, .38); opacity: 0; transition: opacity .18s ease; }
  .rt-pop-backdrop.is-sheet.is-open { opacity: 1; }
  .rt-pop {
    position: fixed; z-index: 1201; width: min(340px, calc(100vw - 24px)); padding: 14px 14px 12px; border: 1px solid var(--line); border-radius: 16px;
    background: var(--surface); color: var(--text); box-shadow: 0 18px 48px -12px rgba(17, 15, 26, .32);
    display: flex; flex-direction: column; gap: 10px;
    opacity: 0; transform: translateY(-4px) scale(.98); transform-origin: top right; transition: opacity .16s ease, transform .18s cubic-bezier(.2, .8, .2, 1);
  }
  .rt-pop[dir="rtl"] { transform-origin: top left; }
  .rt-pop.is-above { transform-origin: bottom right; transform: translateY(4px) scale(.98); }
  .rt-pop.is-above[dir="rtl"] { transform-origin: bottom left; }
  .rt-pop.is-open { opacity: 1; transform: none; }
  html[data-theme="dark"] .rt-pop { box-shadow: 0 22px 56px -12px rgba(0, 0, 0, .7); }
  .rt-pop.is-sheet {
    inset: auto 0 0 0; width: auto; padding: 16px max(16px, env(safe-area-inset-left)) calc(16px + env(safe-area-inset-bottom)) max(16px, env(safe-area-inset-right));
    border-radius: 20px 20px 0 0; border-bottom: 0; transform: translateY(100%); transition: transform .26s cubic-bezier(.2, .8, .2, 1), opacity .2s ease;
  }
  .rt-pop.is-sheet.is-open { transform: none; }
  .rt-pop.is-sheet { touch-action: pan-x; }
  .rt-pop.is-sheet .rt-note { touch-action: auto; }
  .rt-pop-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
  .rt-pop-head b { font-size: .95rem; font-weight: 700; }
  .rt-pop-x { display: grid; place-items: center; width: 30px; height: 30px; padding: 0; border: 0; border-radius: 999px; background: transparent; color: var(--muted); cursor: pointer; }
  .rt-pop-x svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; }
  @media (hover: hover) { .rt-pop-x:hover { background: var(--surface2); color: var(--text); } }
  .rt-chips { display: flex; flex-wrap: wrap; gap: 6px; }
  .rt-chip { min-height: 34px; padding: 0 12px; border: 1px solid var(--line); border-radius: 999px; background: transparent; color: var(--text); font: inherit; font-size: .84rem; cursor: pointer; transition: background-color .16s ease, border-color .16s ease, color .16s ease; }
  @media (hover: hover) { .rt-chip:not(.is-on):hover { background: var(--surface2); } }
  .rt-chip.is-on { border-color: var(--brand-accent, #7659FA); background: color-mix(in oklab, var(--brand-accent, #7659FA) 12%, transparent); color: var(--accent-text, var(--brand-accent, #7659FA)); font-weight: 600; }
  .rt-pop.is-sheet .rt-chip { flex: 1 1 calc(50% - 6px); min-height: 42px; }
  .rt-note { width: 100%; min-height: 64px; padding: 9px 11px; border: 1px solid var(--line); border-radius: 10px; background: var(--surface); color: var(--text); font: inherit; font-size: .86rem; line-height: 1.5; resize: none; }
  .rt-note:focus { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 1px; border-color: transparent; }
  .rt-pop-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
  .rt-count { color: var(--muted); font-size: .74rem; direction: ltr; }
  .rt-send { height: 36px; padding: 0 16px; border: 0; border-radius: 10px; background: var(--brand-accent, #7659FA); color: #fff; font: inherit; font-size: .86rem; font-weight: 600; cursor: pointer; transition: opacity .16s ease; }
  .rt-send:disabled { opacity: .4; cursor: default; }
  @media (prefers-reduced-motion: reduce) {
    .rt-b, .rt-msg, .rt-chip, .rt-pop, .rt-pop.is-sheet, .rt-pop-backdrop, .output-dock-head .rt-slot { transition: none; }
    .rt-b.is-pop, .rt-b:active { animation: none; transform: none; }
  }
</style>
<script src="{{ asset('js/voice-rating.js') }}?v={{ filemtime(public_path('js/voice-rating.js')) }}"></script>
@php
  $ratingWords = [
    'question' => __('ui.rating.question'),
    'up' => __('ui.rating.up'),
    'down' => __('ui.rating.down'),
    'thanks' => __('ui.rating.thanks'),
    'what_off' => __('ui.rating.what_off'),
    'reason_wrong_dialect' => __('ui.rating.reasons.wrong_dialect'),
    'reason_mispronounced' => __('ui.rating.reasons.mispronounced'),
    'reason_robotic' => __('ui.rating.reasons.robotic'),
    'reason_other' => __('ui.rating.reasons.other'),
    'note_placeholder' => __('ui.rating.note_placeholder'),
    'note_label' => __('ui.rating.note_label'),
    'send' => __('ui.rating.send'),
    'sent' => __('ui.rating.sent'),
    'save_failed' => __('ui.rating.save_failed'),
    'close' => __('ui.rating.close'),
  ];
@endphp
<script>
  window.ListenRating && window.ListenRating.setup({ url: @json(route('voice-ratings.store')), csrf: @json(csrf_token()), i18n: @json($ratingWords) });
</script>
