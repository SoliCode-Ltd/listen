{{-- A shared voice's page (VoiceShareController::show): the link card's picture come alive. The voice
     plays here; when it ends, an offer to make one's own. A link that no longer works shows the same
     page saying so. Never in search results, never kept by Cloudflare. --}}
@php
  $arabic = app()->getLocale() === 'ar';
  // The wave's shape: the same for a link every time it opens, different from link to link.
  $seed = crc32((string) ($voice['token'] ?? 'gone'));
  $bars = [];
  for ($i = 0; $i < 56; $i++) {
    $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
    $shape = sin($i / 55 * M_PI);
    $bars[] = (int) round(10 + (18 + 26 * $shape) * (0.45 + ($seed % 1000) / 1000 * 0.55));
  }
  $nodes = [[-2.4, 125], [-0.55, 125], [2.45, 160]];
  $icons = [
    'play' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8.5 5.2v13.6L19.5 12z" fill="currentColor"/></svg>',
    'pause' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6.5" y="5" width="4" height="14" rx="1.3" fill="currentColor"/><rect x="13.5" y="5" width="4" height="14" rx="1.3" fill="currentColor"/></svg>',
    'replay' => '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/></svg>',
  ];
@endphp
@include('components.page-head', ['pageTitle' => $shareSeo['title'], 'page' => 'share', 'shareSeo' => $shareSeo])
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <style>
    :root {
      --s2-bg: radial-gradient(320px 320px at 50% 34%, rgba(118,89,250,.6), rgba(118,89,250,.12) 60%, transparent 80%), radial-gradient(700px 400px at 50% 120%, #2a1a6e, transparent 70%), #0c0a16;
      --s2-line: rgba(169,156,255,.16); --s2-fg: #fff; --s2-muted: #b7b0d6; --s2-ring: rgba(169,156,255,.32); --s2-ring2: rgba(169,156,255,.16);
      --s2-bar: rgba(255,255,255,.18); --s2-bar-on: #b9acff; --s2-chip: rgba(255,255,255,.08);
    }
    html[data-theme="light"] {
      --s2-bg: radial-gradient(320px 320px at 50% 34%, rgba(118,89,250,.22), rgba(118,89,250,.05) 60%, transparent 80%), linear-gradient(180deg,#fbfaff,#f1eeff);
      --s2-line: rgba(118,89,250,.16); --s2-fg: #14102b; --s2-muted: #5d5878; --s2-ring: rgba(118,89,250,.30); --s2-ring2: rgba(118,89,250,.16);
      --s2-bar: rgba(118,89,250,.22); --s2-bar-on: #7659FA; --s2-chip: #fff;
    }
    main.s2 { display: grid; justify-items: center; gap: 2.4rem; padding: 1.1rem max(16px, env(safe-area-inset-right, 0px)) 3.2rem max(16px, env(safe-area-inset-left, 0px)); }
    .s2-hero { position: relative; width: 100%; max-width: 640px; overflow: hidden; display: grid; justify-items: center; gap: 1rem; padding: 1.4rem 1.25rem 1.3rem; border-radius: 28px; isolation: isolate;
      background: var(--s2-bg); border: 1px solid var(--s2-line); color: var(--s2-fg); }
    .s2-eyebrow { display: inline-flex; align-items: center; gap: .45rem; padding: .35rem .8rem; border-radius: 999px; background: var(--s2-chip); border: 1px solid var(--s2-line); color: var(--s2-muted); font-size: .8rem; font-weight: 600; }
    .s2-eyebrow::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: #7659FA; box-shadow: 0 0 0 3px rgba(118,89,250,.22); }
    .s2-stage { position: relative; width: 260px; max-width: 100%; height: 230px; display: grid; place-items: center; }
    .s2-stage .ring { position: absolute; left: 50%; top: 50%; border-radius: 50%; transform: translate(-50%, -50%); pointer-events: none; }
    .s2-stage .r1 { width: 196px; height: 196px; border: 1.5px solid var(--s2-ring); transition: box-shadow .4s ease; }
    .s2-stage .r2 { width: 250px; height: 250px; border: 1.5px dashed var(--s2-ring2); }
    .s2-stage .r3 { width: 320px; height: 320px; border: 1.5px dashed var(--s2-ring2); opacity: .7; }
    .is-playing .s2-stage .r1 { box-shadow: 0 0 0 10px rgba(118,89,250,.10), 0 0 0 22px rgba(118,89,250,.06); animation: s2-breathe 2.4s ease-in-out infinite; }
    @keyframes s2-breathe { 50% { box-shadow: 0 0 0 14px rgba(118,89,250,.12), 0 0 0 30px rgba(118,89,250,.05); } }
    .is-playing .s2-stage .r2 { animation: s2-turn 40s linear infinite; }
    @keyframes s2-turn { to { transform: translate(-50%, -50%) rotate(360deg); } }
    .s2-stage .node { position: absolute; width: 9px; height: 9px; border-radius: 50%; background: #7659FA; box-shadow: 0 0 0 4px var(--s2-ring2); pointer-events: none; }
    .s2-face { position: relative; z-index: 1; width: 150px; height: 150px; border-radius: 50%; object-fit: cover; border: 5px solid #fff; background: #2A2160;
      box-shadow: 0 0 0 4px #7659FA, 0 0 50px 8px rgba(118,89,250,.55), 0 14px 30px rgba(20,10,60,.3); }
    .s2-orb { display: grid; place-items: center; border: 0; color: #fff; background: radial-gradient(circle at 34% 28%, #efe9ff 0%, #b7a6ff 18%, #8a6eff 42%, #6343f0 70%, #3f1fc4 100%); box-shadow: 0 0 0 4px rgba(118,89,250,.55), 0 0 50px 8px rgba(118,89,250,.55); }
    .s2-orb svg { width: 56px; height: 56px; }
    .s2-orb.is-gone { filter: grayscale(.55); opacity: .85; }
    .s2-play { position: absolute; z-index: 2; left: calc(50% + 34px); top: calc(50% + 30px); display: grid; place-items: center; width: 76px; height: 76px; padding: 0; border-radius: 50%; border: 5px solid #fff; background: #7659FA; color: #fff;
      box-shadow: 0 12px 30px rgba(76,45,235,.5); cursor: pointer; transition: transform .18s cubic-bezier(.2,.8,.2,1), background-color .18s ease; -webkit-tap-highlight-color: transparent; }
    [dir=rtl] .s2-play { left: auto; right: calc(50% + 34px); }
    .s2-play svg { width: 30px; height: 30px; }
    .s2-play:active { transform: scale(.94); }
    @media (hover: hover) { .s2-play:hover { background: #6247EE; } }
    .s2-play:focus-visible { outline: 3px solid #b9acff; outline-offset: 3px; }
    .s2-play.is-loading::after { content: ""; position: absolute; inset: -9px; border-radius: 50%; border: 3px solid transparent; border-top-color: #b9acff; animation: s2-spin .8s linear infinite; }
    @keyframes s2-spin { to { transform: rotate(360deg); } }
    .s2-name { display: grid; justify-items: center; gap: .15rem; text-align: center; }
    .s2-name b { font-size: 1.6rem; line-height: 1.2; }
    .s2-name span { color: var(--s2-muted); font-size: .95rem; }
    .s2-wave { width: 100%; display: grid; gap: .35rem; }
    .s2-bars { position: relative; height: 54px; cursor: pointer; touch-action: none; border-radius: 8px; outline: 0; }
    .s2-bars:focus-visible { box-shadow: 0 0 0 2px #b9acff; }
    .s2-bars > div { position: absolute; inset: 0; display: flex; align-items: center; justify-content: space-between; pointer-events: none; }
    .s2-bars i { flex: none; width: 4px; border-radius: 3px; background: var(--s2-bar); }
    .s2-bars .fg i { background: var(--s2-bar-on); }
    .s2-bars .fg { clip-path: inset(0 calc(100% - var(--p, 0%)) 0 0); }
    [dir=rtl] .s2-bars .fg { clip-path: inset(0 0 0 calc(100% - var(--p, 0%))); }
    .s2-time { display: flex; justify-content: space-between; color: var(--s2-muted); font-size: .8rem; font-variant-numeric: tabular-nums; }
    .s2-err[hidden], .s2-end[hidden] { display: none; }
    .s2-err { margin: 0; color: #ffb4c0; font-size: .86rem; text-align: center; }
    html[data-theme="light"] .s2-err { color: #b3261e; }
    .s2-end { width: 100%; display: grid; justify-items: center; gap: .55rem; padding: 1rem; border-radius: 20px; background: var(--s2-chip); border: 1px solid var(--s2-line); text-align: center; }
    .s2-end b { font-size: 1.1rem; }
    .s2-end p { margin: 0; color: var(--s2-muted); font-size: .9rem; line-height: 1.55; }
    .s2-end.is-in { animation: s2-rise .35s cubic-bezier(.2,.8,.2,1); }
    @keyframes s2-rise { from { opacity: 0; transform: translateY(8px); } }
    .s2-btn { display: inline-flex; align-items: center; justify-content: center; gap: .5rem; min-height: 52px; padding: 0 1.6rem; border-radius: 999px; background: #7659FA; color: #fff; font-weight: 700; text-decoration: none; box-shadow: 0 10px 26px rgba(76,45,235,.45); transition: background-color .18s ease; }
    @media (hover: hover) { .s2-btn:hover { background: #6247EE; color: #fff; } }
    .s2-btn:focus-visible { outline: 3px solid #b9acff; outline-offset: 3px; }
    .s2-end .s2-btn { width: 100%; }
    .s2-report { display: inline-flex; align-items: center; gap: .35rem; min-height: 32px; color: var(--s2-muted); font-size: .78rem; text-decoration: none; opacity: .85; }
    .s2-report:hover { opacity: 1; color: var(--s2-fg); }
    .s2-report svg { width: 13px; height: 13px; fill: none; stroke: currentColor; stroke-width: 2.2; stroke-linecap: round; stroke-linejoin: round; }
    .s2-cta { width: 100%; max-width: 640px; display: grid; justify-items: center; gap: .85rem; text-align: center; }
    .s2-cta h2 { margin: 0; font-size: clamp(1.45rem, 4.6vw, 2rem); line-height: 1.25; text-wrap: balance; }
    .s2-cta p { margin: 0; max-width: 40ch; color: var(--muted); line-height: 1.65; }
    .s2-more { width: 100%; max-width: 640px; display: grid; gap: .8rem; }
    .s2-more header { display: flex; justify-content: space-between; align-items: baseline; gap: 1rem; }
    .s2-more header b { font-size: 1.05rem; }
    .s2-more header a { color: var(--accent-text, #7659FA); font-weight: 600; font-size: .9rem; text-decoration: none; }
    .s2-more ul { margin: 0; padding: 0; list-style: none; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .6rem; }
    .s2-more button { width: 100%; display: grid; justify-items: center; gap: .35rem; padding: .8rem .3rem; border: 1px solid var(--line); border-radius: 18px; background: var(--surface); color: var(--text); font: inherit; text-align: center; cursor: pointer;
      transition: border-color .18s ease, transform .18s cubic-bezier(.2,.8,.2,1); -webkit-tap-highlight-color: transparent; }
    @media (hover: hover) { .s2-more button:hover { border-color: color-mix(in oklab, #7659FA 45%, var(--line)); } }
    .s2-more button:active { transform: scale(.97); }
    .s2-more button:focus-visible { outline: 2px solid #7659FA; outline-offset: 2px; }
    .s2-more button.is-on { border-color: #7659FA; }
    .s2-more .av { position: relative; }
    .s2-more img { display: block; width: 56px; height: 56px; border-radius: 50%; object-fit: cover; }
    .s2-more .av i { position: absolute; inset-inline-end: -4px; bottom: -2px; display: grid; place-items: center; width: 24px; height: 24px; border-radius: 50%; background: #7659FA; border: 2px solid var(--surface); color: #fff; }
    .s2-more .av i svg { width: 11px; height: 11px; }
    .s2-more b { max-width: 100%; overflow: hidden; font-size: .88rem; white-space: nowrap; text-overflow: ellipsis; }
    .s2-more small { max-width: 100%; overflow: hidden; color: var(--muted); font-size: .75rem; white-space: nowrap; text-overflow: ellipsis; }
    .s2-gone { display: grid; justify-items: center; gap: .5rem; padding: .4rem 0 .6rem; text-align: center; }
    .s2-gone h1 { margin: 0; font-size: 1.2rem; }
    .s2-gone p { margin: 0; color: var(--s2-muted); font-size: .92rem; }
    /* When the voice ends, the other voices come first, then the offer. */
    main.s2.is-ended .s2-more { order: 1; }
    main.s2.is-ended .s2-cta { order: 2; }
    @media (max-width: 520px) {
      .s2-bars i:nth-child(even) { display: none; }
      .s2-more ul { gap: .45rem; }
      .s2-more button { padding: .7rem .2rem; border-radius: 16px; }
      .s2-more img { width: 48px; height: 48px; }
      .s2-cta .s2-btn { width: 100%; }
    }
    @media (max-width: 360px) { .s2-more ul { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (min-width: 900px) { .s2-hero { padding: 2rem 2.5rem 1.6rem; } .s2-stage { width: 300px; height: 260px; } main.s2 { padding-top: 2rem; } }
    @media (prefers-reduced-motion: reduce) {
      .is-playing .s2-stage .r1, .is-playing .s2-stage .r2, .s2-end.is-in, .s2-play.is-loading::after { animation: none; }
      .s2-play, .s2-more button, .s2-stage .r1 { transition: none; }
    }
  </style>
</head>
<body>
  @include('components.header')

  <main class="s2" id="sharePage">
    @if($voice)
      <section class="s2-hero" id="shareHero" aria-labelledby="shareName">
        <span class="s2-eyebrow">{{ __('ui.share.eyebrow') }}</span>
        <div class="s2-stage">
          <div class="ring r3"></div><div class="ring r2"></div><div class="ring r1"></div>
          @foreach($nodes as [$a, $r])
            <span class="node" style="left:calc(50% - 4.5px + {{ round(cos($a) * $r) }}px);top:calc(50% - 4.5px + {{ round(sin($a) * $r) }}px)"></span>
          @endforeach
          @if($voice['avatar'])
            <img class="s2-face" src="{{ $voice['avatar'] }}" alt="" width="150" height="150" decoding="async">
          @else
            <div class="s2-face s2-orb" aria-hidden="true"><svg viewBox="0 0 64 64"><g fill="#fff"><rect x="8" y="26" width="6" height="12" rx="3"/><rect x="19" y="16" width="6" height="32" rx="3"/><rect x="30" y="8" width="6" height="48" rx="3"/><rect x="41" y="18" width="6" height="28" rx="3"/><rect x="52" y="25" width="6" height="14" rx="3"/></g></svg></div>
          @endif
          <button type="button" class="s2-play" id="sharePlay" aria-label="{{ __('ui.share.play') }}">{!! $icons['play'] !!}</button>
        </div>
        <div class="s2-name">
          <b id="shareName">{{ $voice['name'] }}</b>
          @if($voice['meta'] !== '')<span>{{ $voice['meta'] }}</span>@endif
        </div>
        <div class="s2-wave">
          <div class="s2-bars" id="shareBars" role="slider" tabindex="0" aria-label="{{ __('ui.share.seek') }}" aria-valuemin="0" aria-valuemax="{{ max(1, $voice['seconds']) }}" aria-valuenow="0" aria-valuetext="0:00">
            <div class="bg">@foreach($bars as $h)<i style="height:{{ $h }}px"></i>@endforeach</div>
            <div class="fg" aria-hidden="true">@foreach($bars as $h)<i style="height:{{ $h }}px"></i>@endforeach</div>
          </div>
          <div class="s2-time"><bdi dir="ltr" id="shareNow">0:00</bdi><bdi dir="ltr" id="shareTotal">{{ $voice['duration'] ?? '' }}</bdi></div>
        </div>
        <p class="s2-err" id="shareErr" role="alert" hidden>{{ __('ui.share.audio_failed') }}</p>
        <div class="s2-end" id="shareEnd" hidden>
          <b>{{ __('ui.share.end_q') }}</b>
          <p>{{ __('ui.share.end_p') }}</p>
          <a class="s2-btn" href="{{ $ctaUrl }}">{{ $memberCta ? __('ui.share.cta_btn_member') : __('ui.share.end_btn') }}</a>
        </div>
        <a class="s2-report" href="{{ $reportUrl }}" rel="nofollow"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V4"/><path d="M5 4h11l-2 4 2 4H5"/></svg>{{ __('ui.share.report') }}</a>
        {{-- "initialized": the site's own player (components/scripts) leaves it alone; this page draws its own. --}}
        <audio id="shareAudio" class="initialized" preload="metadata" src="{{ $voice['audio'] }}"></audio>
      </section>
    @else
      <section class="s2-hero" aria-labelledby="shareGone">
        <div class="s2-stage" style="height:200px">
          <div class="ring r3"></div><div class="ring r2"></div><div class="ring r1"></div>
          @foreach($nodes as [$a, $r])
            <span class="node" style="left:calc(50% - 4.5px + {{ round(cos($a) * $r) }}px);top:calc(50% - 4.5px + {{ round(sin($a) * $r) }}px)"></span>
          @endforeach
          <div class="s2-face s2-orb is-gone" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" style="width:34px;height:34px"><path d="M11 5 6 9H3v6h3l5 4z"/><path d="m22 9-6 6"/><path d="m16 9 6 6"/></svg></div>
        </div>
        <div class="s2-gone">
          <h1 id="shareGone">{{ __('ui.share.gone_title') }}</h1>
          <p>{{ __('ui.share.gone_text') }}</p>
        </div>
      </section>
    @endif

    <section class="s2-cta" aria-labelledby="shareCtaTitle">
      <h2 id="shareCtaTitle">{{ __('ui.share.cta_title') }}</h2>
      <p>{{ __('ui.share.cta_text') }}</p>
      <a class="s2-btn" href="{{ $ctaUrl }}">{{ $memberCta ? __('ui.share.cta_btn_member') : __('ui.share.cta_btn') }}</a>
    </section>

    @if(count($moreVoices) > 0)
      <section class="s2-more" aria-labelledby="shareMoreTitle">
        <header><b id="shareMoreTitle">{{ __('ui.share.more') }}</b><a href="{{ route('samples') }}">{{ __('ui.share.all') }}</a></header>
        <ul>
          @foreach($moreVoices as $more)
            <li>
              <button type="button" data-more-audio="{{ $more['audio'] }}" aria-pressed="false" aria-label="{{ __('ui.share.play') }}: {{ $more['name'] }}">
                <span class="av"><img src="{{ $more['avatar'] }}" alt="" width="56" height="56" loading="lazy" decoding="async"><i data-more-icon>{!! $icons['play'] !!}</i></span>
                <b>{{ $more['name'] }}</b>
                <small>{{ $more['meta'] }}</small>
              </button>
            </li>
          @endforeach
        </ul>
      </section>
    @endif
  </main>

  @include('components.footer')
  @include('components.scripts')
  <script>
  (function () {
    var page = document.getElementById('sharePage');
    var icons = @json($icons);
    var words = @json(['play' => __('ui.share.play'), 'pause' => __('ui.share.pause'), 'replay' => __('ui.share.replay')]);
    var calm = function () { return Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); };
    var others = [];
    var stopOthers = function (keep) { others.forEach(function (o) { if (o !== keep) o.pause(); }); };
    var clock = function (s) { s = Math.max(0, Math.floor(s || 0)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); };

    // ── The shared voice ──
    var audio = document.getElementById('shareAudio');
    if (audio) {
      var hero = document.getElementById('shareHero');
      var btn = document.getElementById('sharePlay');
      var bars = document.getElementById('shareBars');
      var now = document.getElementById('shareNow');
      var total = document.getElementById('shareTotal');
      var end = document.getElementById('shareEnd');
      var err = document.getElementById('shareErr');
      var known = {{ (int) ($voice['seconds'] ?? 0) }};
      var playedUrl = @json($voice['played'] ?? '');
      var told = false, heard = 0, lastT = null, failed = false, frame = 0;
      var rtl = document.documentElement.dir === 'rtl';
      others.push(audio);

      var length = function () { return isFinite(audio.duration) && audio.duration > 0 ? audio.duration : known; };
      var setButton = function (state) {
        btn.innerHTML = icons[state];
        btn.setAttribute('aria-label', words[state]);
      };
      var paint = function () {
        var d = length();
        var t = audio.ended ? d : audio.currentTime;
        var p = d > 0 ? Math.min(100, Math.max(0, t / d * 100)) : 0;
        bars.style.setProperty('--p', p.toFixed(2) + '%');
        now.textContent = clock(audio.ended || t >= d - 0.05 ? Math.round(d) : t);
        bars.setAttribute('aria-valuenow', String(Math.round(t)));
        bars.setAttribute('aria-valuetext', clock(t) + ' / ' + clock(d));
      };
      var loop = function () { paint(); if (!audio.paused) frame = requestAnimationFrame(loop); };
      var tell = function () {
        if (told) return;
        told = true;
        try {
          var token = document.querySelector('meta[name="csrf-token"]');
          fetch(playedUrl, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'X-CSRF-TOKEN': token ? token.content : '', 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } }).catch(function () {});
        } catch (e) {}
      };

      btn.addEventListener('click', function () {
        if (failed) { failed = false; err.hidden = true; audio.load(); }
        if (audio.paused || audio.ended) {
          // At the end (played out, or sought there while paused, which browsers don't count as ended): from the start.
          if (audio.ended || audio.currentTime >= length() - 0.1) audio.currentTime = 0;
          btn.classList.add('is-loading');
          var go = audio.play();
          if (go && go.catch) go.catch(function (e) { btn.classList.remove('is-loading'); if (e && e.name !== 'AbortError') { failed = true; err.hidden = false; setButton('play'); } });
        } else {
          audio.pause();
        }
      });
      audio.addEventListener('play', function () {
        stopOthers(audio);
        hero.classList.add('is-playing');
        page.classList.remove('is-ended');
        end.hidden = true;
        setButton('pause');
        cancelAnimationFrame(frame);
        frame = requestAnimationFrame(loop);
      });
      audio.addEventListener('playing', function () { btn.classList.remove('is-loading'); });
      audio.addEventListener('waiting', function () { if (!audio.paused) btn.classList.add('is-loading'); });
      audio.addEventListener('pause', function () {
        hero.classList.remove('is-playing');
        btn.classList.remove('is-loading');
        if (!audio.ended) setButton('play');
        paint();
      });
      audio.addEventListener('ended', function () {
        hero.classList.remove('is-playing');
        setButton('replay');
        paint();
        tell();
        end.hidden = false;
        end.classList.remove('is-in');
        if (!calm()) { void end.offsetWidth; end.classList.add('is-in'); }
        page.classList.add('is-ended');
      });
      // A real play: three seconds heard, or the end.
      audio.addEventListener('timeupdate', function () {
        var t = audio.currentTime;
        if (lastT !== null && !audio.paused && t > lastT && t - lastT < 1.5) heard += t - lastT;
        lastT = t;
        if (heard >= 3) tell();
      });
      audio.addEventListener('seeking', function () { lastT = null; });
      // Rounded as the card and the page's title round it (3.6 seconds reads 0:04 everywhere).
      var metadata = function () { if (isFinite(audio.duration) && audio.duration > 0) { total.textContent = clock(Math.round(audio.duration)); bars.setAttribute('aria-valuemax', String(Math.round(audio.duration))); } paint(); };
      audio.addEventListener('loadedmetadata', metadata);
      audio.addEventListener('durationchange', metadata);
      if (audio.readyState >= 1) metadata();
      audio.addEventListener('error', function () {
        if (!audio.getAttribute('src')) return;
        failed = true;
        btn.classList.remove('is-loading');
        err.hidden = false;
        setButton('play');
      });

      // Seeking: a tap or a drag on the wave, or the arrow keys.
      var seekTo = function (fraction) {
        var d = length();
        if (!(d > 0)) return;
        fraction = Math.min(1, Math.max(0, fraction));
        try { audio.currentTime = fraction * d; } catch (e) {}
        if (audio.ended || fraction < 1) { end.hidden = !(audio.ended); }
        if (!audio.paused || audio.currentTime < d) { if (btn.getAttribute('aria-label') === words.replay) setButton('play'); }
        paint();
      };
      var fromPointer = function (e) {
        var r = bars.getBoundingClientRect();
        var x = (e.clientX - r.left) / r.width;
        return rtl ? 1 - x : x;
      };
      var dragging = false;
      bars.addEventListener('pointerdown', function (e) {
        dragging = true;
        try { bars.setPointerCapture(e.pointerId); } catch (x) {}
        seekTo(fromPointer(e));
      });
      bars.addEventListener('pointermove', function (e) { if (dragging) seekTo(fromPointer(e)); });
      var stopDrag = function () { dragging = false; };
      bars.addEventListener('pointerup', stopDrag);
      bars.addEventListener('pointercancel', stopDrag);
      bars.addEventListener('keydown', function (e) {
        var d = length();
        if (!(d > 0)) return;
        var step = 5 / d;
        var at = audio.currentTime / d;
        var forward = rtl ? 'ArrowLeft' : 'ArrowRight';
        var back = rtl ? 'ArrowRight' : 'ArrowLeft';
        if (e.key === forward || e.key === 'ArrowUp') { e.preventDefault(); seekTo(at + step); }
        else if (e.key === back || e.key === 'ArrowDown') { e.preventDefault(); seekTo(at - step); }
        else if (e.key === 'Home') { e.preventDefault(); seekTo(0); }
        else if (e.key === 'End') { e.preventDefault(); seekTo(1); }
        else if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); btn.click(); }
      });
      paint();
    }

    // ── More voices: one plays at a time, the shared one included ──
    document.querySelectorAll('[data-more-audio]').forEach(function (button) {
      var clip = null;
      var icon = button.querySelector('[data-more-icon]');
      var show = function (on) {
        button.classList.toggle('is-on', on);
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        icon.innerHTML = on ? icons.pause : icons.play;
      };
      button.addEventListener('click', function () {
        if (!clip) {
          clip = new Audio(button.getAttribute('data-more-audio'));
          clip.preload = 'auto';
          others.push(clip);
          clip.addEventListener('play', function () { stopOthers(clip); show(true); });
          clip.addEventListener('pause', function () { show(false); });
          clip.addEventListener('ended', function () { show(false); clip.currentTime = 0; });
          clip.addEventListener('error', function () { show(false); });
        }
        if (clip.paused) { var go = clip.play(); if (go && go.catch) go.catch(function () { show(false); }); }
        else clip.pause();
      });
    });
  })();
  </script>
</body>
</html>
