{{-- Ready texts for a member on the free plan (App\Support\SampleTexts): one tap fills the empty text box above them.
     Once there is a text of their own they step aside, so a tap never replaces it. --}}
@props(['texts'])
<div class="vs-samples" id="sampleTexts" data-samples="{{ json_encode($texts, JSON_UNESCAPED_UNICODE) }}">
  <span>{{ __('ui.demo_invite.samples') }}</span>
  @foreach(app()->getLocale() === 'ar' ? ['ar', 'en'] : ['en', 'ar'] as $language)
    <button type="button" class="vs-sample" data-sample="{{ $language }}">{{ __('ui.demo_invite.sample_'.$language) }}</button>
  @endforeach
</div>
@once
  <style>
    .vs-samples { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .6rem; padding: .1rem 1.2rem 1rem; }
    .vs-samples[hidden] { display: none; }
    .vs-samples span { color: var(--muted); font-size: .9rem; line-height: 1.6; }
    .vs-sample {
      min-height: 38px; padding: 0 1rem; border: 1px solid color-mix(in oklab, var(--a) 32%, var(--line)); border-radius: 999px;
      background: color-mix(in oklab, var(--a) 7%, var(--surface)); color: var(--accent-text, var(--a)); font: inherit; font-size: .9rem; font-weight: 700; cursor: pointer;
      transition: background-color .15s ease, border-color .15s ease;
    }
    .vs-sample:hover { border-color: var(--a); background: color-mix(in oklab, var(--a) 13%, var(--surface)); }
    .vs-sample:focus-visible { outline: 2px solid var(--a); outline-offset: 2px; }
    @media (max-width: 640px) {
      .vs-samples { padding-inline: .9rem; }
      .vs-samples span { flex: 1 1 100%; font-size: .85rem; }
      .vs-sample { min-height: 42px; font-size: .88rem; }
    }
  </style>
@endonce
