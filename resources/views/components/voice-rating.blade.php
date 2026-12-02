{{-- "Did this sound right?" on a voice the member made (public/js/voice-rating.js): its look and its
     words, once per page. The studio and the free demo draw it where their voices play. --}}
<style>
  .rt { display: flex; flex-direction: column; gap: 0; }
  .hx-card .rt { padding-top: .7rem; border-top: 1px solid var(--line); }
  /* The demo's player: its title line holds the thumbs, as the studio's does. */
  .demo-rating-head { display: flex; align-items: center; gap: .35rem .9rem; min-width: 0; margin-bottom: .6rem; }
  .demo-rating-head .panel-title { margin-bottom: 0 !important; min-width: 0; }
  .rt-row { display: flex; align-items: center; justify-content: space-between; gap: .75rem; min-width: 0; }
  .rt-msg { min-width: 0; color: var(--muted); font-size: .88rem; line-height: 1.5; transition: opacity .14s ease; }
  .rt-msg.is-swap { opacity: 0; }
  .rt-msg.is-done { color: var(--text); font-weight: 600; }
  .rt-msg.is-err { color: color-mix(in oklab, var(--danger) 85%, var(--text)); font-weight: 600; text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }
  .rt-btns { display: flex; flex: none; gap: .4rem; }
  .rt-b {
    display: grid; place-items: center; width: 44px; height: 44px; padding: 0; border: 1px solid var(--line); border-radius: 999px;
    background: transparent; color: var(--muted); cursor: pointer;
    transition: background-color .18s ease, border-color .18s ease, color .18s ease, transform .18s cubic-bezier(.2, .8, .2, 1);
  }
  .rt-b svg { width: 19px; height: 19px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
  .rt-b:active { transform: scale(.92); }
  .rt-b:focus-visible, .rt-chip:focus-visible, .rt-send:focus-visible, .rt-msg:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 3px; }
  @media (hover: hover) { .rt-b:not(.is-on):hover { border-color: color-mix(in oklab, var(--brand-accent, #7659FA) 45%, var(--line)); color: var(--text); } }
  .rt-b.is-up.is-on { border-color: var(--brand-accent, #7659FA); background: var(--brand-accent, #7659FA); color: #fff; }
  .rt-b.is-down.is-on { border-color: var(--danger); background: var(--danger); color: #fff; }
  .rt-b.is-pop { animation: rt-pop .32s cubic-bezier(.3, 1.4, .5, 1); }
  @keyframes rt-pop { 40% { transform: scale(1.12); } }
  /* What was off: opens and closes smoothly under the thumbs. */
  .rt-more { display: grid; grid-template-rows: 0fr; opacity: 0; visibility: hidden; transition: grid-template-rows .28s cubic-bezier(.2, .8, .2, 1), opacity .2s ease, visibility 0s linear .28s; }
  .rt-more.is-open { grid-template-rows: 1fr; opacity: 1; visibility: visible; transition: grid-template-rows .28s cubic-bezier(.2, .8, .2, 1), opacity .2s ease .06s, visibility 0s; }
  .rt-more.no-anim { transition: none; }
  .rt-more-in { display: flex; flex-direction: column; gap: .55rem; min-height: 0; overflow: hidden; }
  .rt-more.is-open .rt-more-in { padding-top: .65rem; }
  .rt-what { font-size: .86rem; font-weight: 600; color: var(--text); }
  .rt-chips { display: flex; flex-wrap: wrap; gap: .4rem; }
  .rt-chip { min-height: 38px; padding: 0 .85rem; border: 1px solid var(--line); border-radius: 999px; background: transparent; color: var(--text); font: inherit; font-size: .85rem; cursor: pointer; transition: background-color .16s ease, border-color .16s ease, color .16s ease; }
  .rt-chip.is-on { border-color: var(--brand-accent, #7659FA); background: color-mix(in oklab, var(--brand-accent, #7659FA) 12%, transparent); color: var(--accent-text, var(--brand-accent, #7659FA)); font-weight: 600; }
  .rt-note { display: flex; gap: .4rem; }
  .rt-note input { flex: 1; min-width: 0; height: 40px; padding: 0 .8rem; border: 1px solid var(--line); border-radius: 10px; background: var(--surface); color: var(--text); font: inherit; font-size: .85rem; }
  .rt-note input:focus { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 1px; border-color: transparent; }
  .rt-send { height: 40px; padding: 0 1rem; border: 0; border-radius: 10px; background: var(--brand-accent, #7659FA); color: #fff; font: inherit; font-size: .85rem; font-weight: 600; cursor: pointer; transition: opacity .16s ease; }
  .rt-send:disabled { opacity: .45; cursor: default; }
  .rt-count { align-self: flex-end; margin-top: -.25rem; color: var(--muted); font-size: .72rem; direction: ltr; }
  /* The player: the thumbs at the end of its top line, once the voice has been heard. */
  .output-dock-head .rt-slot { display: flex; flex: none; margin-inline-start: auto; opacity: 0; visibility: hidden; transform: translateY(2px); transition: opacity .25s ease, transform .25s ease, visibility 0s linear .25s; }
  .output-dock-head .rt-slot.is-shown { opacity: 1; visibility: visible; transform: none; transition: opacity .25s ease, transform .25s ease, visibility 0s; }
  .output-dock-head .rt-slot .rt-b { width: 36px; height: 36px; }
  .output-dock-head .rt-slot .rt-b svg { width: 17px; height: 17px; }
  .output-dock-head .rt-slot .rt-msg { font-size: .8rem; white-space: nowrap; }
  .output-dock-head .rt-slot .rt-row { gap: .6rem; }
  .rt-dock-more .rt-more.is-open { margin-bottom: .7rem; }
  .rt-flash { display: none; margin: 0; }
  @media (max-width: 640px) {
    .output-dock-head .rt-slot .rt-msg { display: none; }
    .rt-flash { display: block; max-height: 0; overflow: hidden; font-size: .84rem; font-weight: 600; color: var(--text); opacity: 0; }
    .rt-flash.is-on { animation: rt-flash 2.6s ease forwards; }
    .rt-flash.is-err { color: color-mix(in oklab, var(--danger) 85%, var(--text)); text-decoration: underline; cursor: pointer; animation: rt-flash-stay .25s ease forwards; }
    .rt-chip { flex: 1 1 calc(50% - .4rem); }
  }
  @keyframes rt-flash { 0% { max-height: 0; opacity: 0; } 10%, 75% { max-height: 3em; opacity: 1; margin-bottom: .5rem; } 100% { max-height: 0; opacity: 0; margin-bottom: 0; } }
  @keyframes rt-flash-stay { to { max-height: 3em; opacity: 1; margin-bottom: .5rem; } }
  @media (prefers-reduced-motion: reduce) {
    .rt-b, .rt-msg, .rt-more, .rt-more.is-open, .rt-chip, .output-dock-head .rt-slot { transition: none; }
    .rt-b.is-pop, .rt-b:active { animation: none; transform: none; }
    .rt-flash.is-on { animation: none; max-height: 3em; opacity: 1; margin-bottom: .5rem; }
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
  ];
@endphp
<script>
  window.ListenRating && window.ListenRating.setup({ url: @json(route('voice-ratings.store')), csrf: @json(csrf_token()), i18n: @json($ratingWords) });
</script>
