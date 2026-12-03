{{-- "Share this voice" (public/js/voice-share.js): the panel's look and words, once per page. The
     studio's History and the free demo open it. --}}
<style>
  .shr { display: grid; gap: 4px; color: var(--text); }
  .shr.is-pop {
    position: fixed; z-index: 1300; width: min(340px, calc(100vw - 24px)); padding: 8px; border: 1px solid var(--line); border-radius: 14px;
    background: var(--surface); box-shadow: 0 18px 48px -12px rgba(17, 15, 26, .32);
    opacity: 0; transform: translateY(-4px) scale(.98); transition: opacity .16s ease, transform .18s cubic-bezier(.2, .8, .2, 1);
  }
  .shr.is-pop.is-in { opacity: 1; transform: none; }
  html[data-theme="dark"] .shr.is-pop { box-shadow: 0 22px 56px -12px rgba(0, 0, 0, .7); }
  .shr-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 2px 2px 4px .6rem; }
  [dir="rtl"] .shr-head { padding: 2px .6rem 4px 2px; }
  .shr-head b { font-size: .95rem; font-weight: 700; }
  .shr-x { display: grid; place-items: center; width: 32px; height: 32px; padding: 0; border: 0; border-radius: 999px; background: transparent; color: var(--muted); cursor: pointer; }
  .shr-x svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; }
  @media (hover: hover) { .shr-x:hover { background: var(--surface2); color: var(--text); } }
  .shr-card { display: flex; align-items: center; gap: .7rem; margin: 0 .3rem .5rem; padding: .7rem .8rem; border: 1px solid var(--line); border-radius: 14px; background: var(--surface2); min-width: 0; }
  .shr-card i { flex: none; display: grid; place-items: center; width: 38px; height: 38px; border-radius: 50%; background: color-mix(in oklab, var(--brand-accent, #7659FA) 14%, transparent); color: var(--brand-accent, #7659FA); }
  .shr svg { fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
  .shr-card i svg { width: 18px; height: 18px; }
  .shr-card div { min-width: 0; display: grid; gap: 2px; }
  .shr-card b { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: .93rem; }
  .shr-card span { overflow: hidden; color: var(--muted); font-size: .8rem; white-space: nowrap; text-overflow: ellipsis; }
  .shr-body { display: grid; gap: 4px; min-height: 52px; }
  .shr-go { display: flex; align-items: center; justify-content: center; gap: .55rem; margin: 0 .3rem .35rem; min-height: 50px; border: 0; border-radius: var(--btn-radius, 999px);
    background: var(--brand-accent, #7659FA); color: #fff; font: inherit; font-size: 1rem; font-weight: 600; cursor: pointer; box-shadow: var(--lift, none); transition: background-color .16s ease, transform .16s ease; }
  .shr-go svg { width: 19px; height: 19px; }
  @media (hover: hover) { .shr-go:hover { background: #6247EE; } }
  .shr-go:active { transform: scale(.98); }
  .shr-item { display: flex; align-items: center; gap: .65rem; width: 100%; min-height: 44px; padding: 0 .8rem; border: 0; border-radius: 9px; background: transparent; color: var(--text);
    font: inherit; font-size: .93rem; text-align: start; cursor: pointer; }
  .shr-item svg { flex: none; width: 18px; height: 18px; }
  .shr-item[disabled] { opacity: .45; cursor: default; }
  .shr-item[aria-busy="true"]::after { content: ""; width: 14px; height: 14px; margin-inline-start: auto; border-radius: 50%; border: 2px solid var(--line); border-top-color: var(--brand-accent, #7659FA); animation: shr-spin .8s linear infinite; }
  @media (hover: hover) { .shr-item:not([disabled]):hover { background: var(--surface2); } }
  .shr-item.is-danger { color: var(--danger); }
  .shr hr { margin: 4px 2px; border: 0; border-top: 1px solid var(--line); }
  .shr-field { display: flex; align-items: center; gap: 6px; margin: 0 .3rem .4rem; padding: 4px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface2); }
  [dir="rtl"] .shr-field { flex-direction: row-reverse; }
  .shr-field input { flex: 1; min-width: 0; padding: 0 .5rem; border: 0; background: transparent; color: var(--text); font: 500 .86rem var(--font-mono, monospace); text-overflow: ellipsis; outline: 0; }
  .shr-field button { flex: none; min-height: 36px; padding: 0 1rem; border: 0; border-radius: 9px; background: var(--brand-accent, #7659FA); color: #fff; font: inherit; font-size: .86rem; font-weight: 600; cursor: pointer; }
  @media (hover: hover) { .shr-field button:hover { background: #6247EE; } }
  .shr-note { margin: .45rem .8rem .2rem; color: var(--muted); font-size: .8rem; line-height: 1.55; }
  .shr-stat { display: flex; align-items: center; gap: .4rem; margin: -.15rem .8rem .45rem; color: var(--ok, #16a34a); font-size: .82rem; font-weight: 600; }
  .shr-stat svg { width: 15px; height: 15px; stroke-width: 2.2; }
  .shr-wait { display: flex; align-items: center; justify-content: center; gap: .6rem; min-height: 52px; color: var(--muted); font-size: .9rem; }
  .shr-spin { width: 18px; height: 18px; border-radius: 50%; border: 2px solid var(--line); border-top-color: var(--brand-accent, #7659FA); animation: shr-spin .8s linear infinite; }
  @keyframes shr-spin { to { transform: rotate(360deg); } }
  .shr-fail { display: grid; gap: 4px; }
  .shr-fail p { margin: .2rem .8rem .3rem; color: var(--text); font-size: .9rem; line-height: 1.55; }
  .shr button:focus-visible, .shr input:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 2px; }
  .shr.is-sheet .shr-item { min-height: 50px; font-size: 1rem; }
  .shr.is-sheet .shr-card { margin-top: 0; }
  .shr-toast { position: fixed; left: 50%; bottom: calc(24px + env(safe-area-inset-bottom, 0px)); z-index: 1400; display: flex; align-items: center; gap: .5rem; max-width: calc(100vw - 32px);
    padding: .7rem 1.1rem; border-radius: 999px; background: #17171d; color: #fff; font-size: .92rem; font-weight: 600; box-shadow: 0 12px 32px rgba(0, 0, 0, .35);
    opacity: 0; transform: translate(-50%, 12px); transition: opacity .2s ease, transform .2s ease; pointer-events: none; }
  .shr-toast.is-in { opacity: 1; transform: translate(-50%, 0); }
  .shr-toast svg { width: 16px; height: 16px; fill: none; stroke: #7ee2a8; stroke-width: 2.6; stroke-linecap: round; stroke-linejoin: round; }
  /* The demo's result: "Share" at the end of the player's top line, after the thumbs. */
  .demo-share { display: inline-flex; flex: none; align-items: center; gap: .4rem; min-height: 34px; padding: 0 .85rem; border: 1px solid var(--line); border-radius: 999px;
    background: transparent; color: var(--text); font: inherit; font-size: .84rem; font-weight: 600; cursor: pointer; transition: border-color .18s ease, background-color .18s ease; }
  .demo-share[hidden] { display: none; }
  .demo-share svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
  @media (hover: hover) { .demo-share:hover { border-color: color-mix(in oklab, var(--brand-accent, #7659FA) 45%, var(--line)); } }
  .demo-share:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 3px; }
  .demo-rating-head .rt-slot:not(.is-shown) + .demo-share { margin-inline-start: auto; }
  @media (max-width: 640px) {
    .demo-share { width: 40px; height: 40px; padding: 0; justify-content: center; }
    .demo-share span { display: none; }
    .demo-share svg { width: 18px; height: 18px; }
  }
  @media (prefers-reduced-motion: reduce) {
    .shr.is-pop, .shr-toast, .shr-go { transition: none; }
    .shr-spin, .shr-item[aria-busy="true"]::after { animation-duration: 2s; }
  }
</style>
<script src="{{ asset('js/voice-share.js') }}?v={{ filemtime(public_path('js/voice-share.js')) }}"></script>
@php
  $shareWords = [];
  foreach (['title', 'share_link', 'copy_link', 'copy', 'copied', 'copy_failed', 'send_file', 'file_failed', 'stop', 'stopped', 'loading', 'failed', 'try_again', 'missing', 'signed_out', 'busy', 'share_text', 'close', 'link_label'] as $shareKey) {
    $shareWords[$shareKey] = __('ui.share.'.$shareKey);
  }
@endphp
<script>
  window.ListenShare && window.ListenShare.setup({
    store: @json(\App\Services\Sharing\VoiceShares::ready() ? route('voice-shares.store') : ''),
    stop: @json(route('voice-shares.stop')),
    sent: @json(\App\Services\Sharing\VoiceShares::statsReady() ? route('voice-shares.sent') : ''),
    csrf: @json(csrf_token()),
    i18n: @json($shareWords)
  });
</script>
