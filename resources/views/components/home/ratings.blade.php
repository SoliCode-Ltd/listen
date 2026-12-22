{{-- The home page's last section, "What members say": the real average and count of members'
     ratings of Listen and the comments the owner chose, sliding slowly in two rows
     (App\Support\Ratings\ListenRatings::home). Nothing here until the owner switches it on and
     there are enough ratings and comments. --}}
@php
  $lrHome = rescue(fn () => \App\Support\Ratings\ListenRatings::home(app()->getLocale()), null, false);
@endphp
@if($lrHome)
@php
  $lrRtl = app()->getLocale() === 'ar';
  $lrAverage = number_format($lrHome['average'], 1, '.', '');
  $lrCount = number_format($lrHome['count']);
  $lrPercent = max(0, min(100, round($lrHome['average'] / 5 * 100, 1)));
  $lrHalf = (int) ceil(count($lrHome['comments']) / 2);
  $lrRows = [array_slice($lrHome['comments'], 0, $lrHalf), array_slice($lrHome['comments'], $lrHalf)];
  $lrStar = 'M12 2.6l2.9 5.9 6.5.9-4.7 4.6 1.1 6.5L12 17.4l-5.8 3.1 1.1-6.5L2.6 9.4l6.5-.9z';
@endphp
<section class="hr" aria-labelledby="homeRatingsTitle" dir="{{ $lrRtl ? 'rtl' : 'ltr' }}">
  <div class="hr-head">
    <h2 id="homeRatingsTitle">{{ __('ui.listen_rating.home_title') }}</h2>
    <p>{{ __('ui.listen_rating.home_sub') }}</p>
    <div class="hr-score" role="img" aria-label="{{ __('ui.listen_rating.home_score', ['average' => $lrAverage, 'count' => $lrCount]) }}">
      <strong dir="ltr">{{ $lrAverage }}</strong>
      <span class="hr-stars" style="--hr-fill: {{ $lrPercent }}%" aria-hidden="true">
        <span>@for($i = 0; $i < 5; $i++)<svg viewBox="0 0 24 24"><path d="{{ $lrStar }}"/></svg>@endfor</span>
        <span class="hr-stars-on">@for($i = 0; $i < 5; $i++)<svg viewBox="0 0 24 24"><path d="{{ $lrStar }}"/></svg>@endfor</span>
      </span>
      <i aria-hidden="true"></i>
      <small>{{ trans_choice('ui.listen_rating.home_from', $lrHome['count'], ['count' => $lrCount]) }}</small>
    </div>
  </div>
  <div class="hr-rows" data-hr-rows>
    @foreach($lrRows as $r => $row)
      @continue($row === [])
      {{-- The cards twice over: the row slides by half its width and starts again unseen. The
           second copy is not read out. --}}
      <div class="hr-track {{ $r === 1 ? 'is-back' : '' }}" style="--hr-n: {{ count($row) }}">
        @foreach([0, 1, 2, 3] as $copy)
          @foreach($row as $c)
            <article class="hr-card" @if($copy > 0) aria-hidden="true" @endif>
              <span class="hr-card-stars" aria-label="{{ __('ui.listen_rating.star', ['n' => $c['stars']]) }}">@for($i = 1; $i <= 5; $i++)<svg viewBox="0 0 24 24" class="{{ $i <= $c['stars'] ? 'is-on' : '' }}" aria-hidden="true"><path d="{{ $lrStar }}"/></svg>@endfor</span>
              <p dir="{{ $c['dir'] }}">{{ $c['text'] }}</p>
              <footer><b><bdi>{{ $c['name'] }}</bdi></b>@if($c['plan'] !== '') <span aria-hidden="true">·</span> {{ __('ui.listen_rating.home_plan', ['plan' => $c['plan']]) }}@endif</footer>
            </article>
          @endforeach
        @endforeach
      </div>
    @endforeach
  </div>
</section>
<style>
  .hr { --hr-star: #F5A80B; padding: 84px 0 96px; overflow: hidden; }
  .hr-head { display: grid; justify-items: center; gap: 18px; max-width: 760px; margin: 0 auto 38px; padding: 0 24px; text-align: center; }
  .hr-head h2 { margin: 0; font-size: clamp(1.7rem, 3vw, 2.4rem); font-weight: 800; letter-spacing: -.01em; line-height: 1.25; color: var(--text); }
  .hr-head p { margin: -8px 0 0; color: var(--muted); font-size: 1.06rem; line-height: 1.6; }
  .hr-score { display: inline-flex; align-items: center; gap: 14px; padding: 12px 22px; border: 1px solid var(--line); border-radius: 999px; background: var(--surface); box-shadow: var(--card-shadow, none); }
  .hr-score strong { font-size: 1.85rem; font-weight: 800; line-height: 1; color: var(--text); }
  .hr-score i { width: 1px; height: 22px; background: var(--line); }
  .hr-score small { color: var(--muted); font-size: .9rem; white-space: nowrap; }
  .hr-stars { position: relative; display: inline-flex; direction: ltr; }
  .hr-stars > span { display: flex; gap: 2px; }
  .hr-stars svg { width: 20px; height: 20px; flex: none; fill: color-mix(in oklab, var(--muted) 35%, transparent); }
  .hr-stars-on { position: absolute; inset: 0; width: var(--hr-fill, 0%); overflow: hidden; }
  .hr-stars-on svg { fill: var(--hr-star); }
  /* Two rows that slide slowly in opposite ways and fade at the screen's edges; they pause under
     the pointer or a finger. */
  .hr-rows { display: grid; gap: 18px; justify-items: start; direction: ltr;
    -webkit-mask-image: linear-gradient(90deg, transparent, #000 9%, #000 91%, transparent); mask-image: linear-gradient(90deg, transparent, #000 9%, #000 91%, transparent); }
  .hr-track { display: flex; gap: 18px; width: max-content; animation: hr-slide calc(var(--hr-n, 4) * 12s) linear infinite; will-change: transform; }
  .hr-track.is-back { animation-direction: reverse; animation-duration: calc(var(--hr-n, 4) * 14s); }
  .hr-rows:hover .hr-track, .hr-rows.is-held .hr-track { animation-play-state: paused; }
  @keyframes hr-slide { to { transform: translateX(-50%); } }
  .hr-card { display: grid; align-content: start; gap: 12px; width: 340px; flex: none; padding: 22px; border: 1px solid var(--line); border-radius: 16px; background: var(--surface); box-shadow: var(--card-shadow, none); }
  .hr-card-stars { display: flex; gap: 2px; direction: ltr; }
  .hr-card-stars svg { width: 16px; height: 16px; fill: color-mix(in oklab, var(--muted) 35%, transparent); }
  .hr-card-stars svg.is-on { fill: var(--hr-star); }
  .hr-card p { margin: 0; color: var(--text); font-size: .97rem; line-height: 1.7; text-align: start; overflow-wrap: anywhere; }
  .hr-card footer { color: var(--muted); font-size: .85rem; text-align: start; }
  [dir="rtl"] .hr-card { direction: rtl; }
  .hr-card footer b { color: var(--text); font-weight: 600; }
  @media (max-width: 640px) {
    .hr { padding: 56px 0 64px; }
    .hr-head { margin-bottom: 28px; padding: 0 16px; }
    .hr-score { gap: 10px; padding: 10px 16px; }
    .hr-score strong { font-size: 1.6rem; }
    .hr-stars svg { width: 18px; height: 18px; }
    .hr-card { width: 280px; padding: 18px; }
    .hr-rows { gap: 14px; }
    .hr-track { gap: 14px; }
  }
  /* Motion switched off on the device: the cards stand still and are moved by hand. */
  @media (prefers-reduced-motion: reduce) {
    .hr-track { animation: none; }
    .hr-rows { overflow-x: auto; -webkit-mask-image: none; mask-image: none; padding: 0 16px; }
  }
</style>
<script>
  // A finger on the rows holds them still while it is there.
  (function () {
    var rows = document.querySelector('[data-hr-rows]');
    if (!rows) return;
    var held = function (on) { return function () { rows.classList.toggle('is-held', on); }; };
    rows.addEventListener('touchstart', held(true), { passive: true });
    rows.addEventListener('touchend', held(false));
    rows.addEventListener('touchcancel', held(false));
  })();
</script>
@endif
