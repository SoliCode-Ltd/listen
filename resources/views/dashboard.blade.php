@include('components.page-head', ['pageTitle' => __('ui.seo.dashboard_title'), 'page' => 'dashboard'])
  @if(($freeMember ?? false) && ! auth()->user()->is_admin)
    {!! rescue(fn (): string => \App\Support\SeoHelper::freeArrivalForAds(auth()->user()), '') !!}
  @endif
  <link rel="stylesheet" href="{{ asset('css/voice-studio.css') }}?v={{ filemtime(public_path('css/voice-studio.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/usage.css') }}?v={{ filemtime(public_path('css/usage.css')) }}">
  @if(($voiceCloningVisible ?? false) || ($voiceCloningUpgrade ?? false))
    <link rel="stylesheet" href="{{ asset('css/voice-cloning.css') }}?v={{ filemtime(public_path('css/voice-cloning.css')) }}">
  @endif
  @if($voiceDesign ?? null)
    <link rel="stylesheet" href="{{ asset('css/voice-design.css') }}?v={{ filemtime(public_path('css/voice-design.css')) }}">
  @endif
  @if(($dubStudio ?? null) || ($transcribe ?? null) || ($freeMember ?? false) || ($voiceCloningUpgrade ?? false))
    <link rel="stylesheet" href="{{ asset('css/dub-studio.css') }}?v={{ filemtime(public_path('css/dub-studio.css')) }}">
  @endif
  @if($demoAgent ?? null)
    @foreach(['agents', 'demo-agent'] as $sheet)
      <link rel="stylesheet" href="{{ asset('css/'.$sheet.'.css') }}?v={{ filemtime(public_path('css/'.$sheet.'.css')) }}">
    @endforeach
  @endif
  @if($inviteFriends ?? null)
    <link rel="stylesheet" href="{{ asset('css/referral.css') }}?v={{ filemtime(public_path('css/referral.css')) }}">
  @endif
  @if($transcribe ?? null)
    <link rel="stylesheet" href="{{ asset('css/transcribe.css') }}?v={{ filemtime(public_path('css/transcribe.css')) }}">
  @endif
  <style>
    /* Background orbs */
    .bg-orb {
      position: fixed;
      z-index: -1;
      pointer-events: none;
      border-radius: 999px;
      filter: blur(60px);
      opacity: .18;
      animation: float 12s ease-in-out infinite;
    }

    /* Voice cloning's section: public/css/voice-cloning.css. Two of its players' rules stay here, and
       the studio's voice list flashes the cloned voice just picked. */
    .vc-playback.is-ready { display: flex; flex-wrap: wrap; }
    .vc-playback .custom-audio-notice:not(:empty) { flex-basis: 100%; text-align: center; }
    #voice_key.vc-speaker-picked {
      border-color: color-mix(in oklab, var(--a) 55%, var(--line));
      box-shadow: 0 0 0 3px color-mix(in oklab, var(--a) 22%, transparent);
    }
    .bg-orb.a {
      width: 22rem;
      height: 22rem;
      background: color-mix(in oklab, var(--a) 60%, transparent);
      left: -6rem;
      top: 12vh;
    }
    .bg-orb.b {
      width: 26rem;
      height: 26rem;
      background: color-mix(in oklab, var(--b) 55%, transparent);
      right: -6rem;
      bottom: 6vh;
      animation-delay: -4s;
    }
    @keyframes float {
      0%, 100% { transform: translateY(0) scale(1); }
      50% { transform: translateY(-18px) scale(1.03); }
    }
    @keyframes spin {
      0% { transform: rotate(0deg); }
      100% { transform: rotate(360deg); }
    }

    .main-content {
      padding: 1.5rem 0 3rem;
    }
    .dashboard-layout {
      display: grid;
      grid-template-columns: 220px minmax(0, 1fr);
      gap: 1.75rem;
      align-items: start;
    }
    .dashboard-content {
      min-width: 0;
    }
    .dashboard-panel {
      scroll-margin-top: calc(65px + 1rem); /* a link to a section shows its title, under the site's header */
      display: none;
    }
    .dashboard-panel.active {
      display: block;
    }
    .dashboard-panel + .dashboard-panel, #commandCenterSection, .reveal.dashboard-menu {
      margin-top: 1.5rem;
    }
    .dashboard-panel-grid {
      display: grid;
      grid-template-columns: minmax(0, 1fr);
      gap: 1rem;
    }
    /* Section menu: a plain card, an icon per section, a solid mark on the open one. */
    /* The menu column runs the full height of the page, its divider from the header to the footer. */
    .dashboard-menu {
      position: relative;
      align-self: stretch;
      padding-inline-end: 1rem;
    }
    .dashboard-menu::after {
      content: '';
      position: absolute;
      /* The page's top padding and the menu's own top margin: up to the header. */
      top: -3.5rem;
      bottom: -2rem;
      inset-inline-end: 0;
      width: 1px;
      background: var(--line);
    }
    .dashboard-menu-list {
      position: sticky;
      top: 5.5rem;
      display: grid;
      gap: 2px;
    }
    .dashboard-menu-link {
      position: relative;
      display: flex;
      align-items: center;
      gap: .7rem;
      min-height: 42px;
      padding: .55rem .75rem;
      border-radius: 10px;
      color: var(--muted);
      text-decoration: none;
      font-size: .92rem;
      font-weight: 600;
      line-height: 1.3;
      transition: background-color .15s ease, color .15s ease;
    }
    .dashboard-menu-link svg {
      flex: none;
      width: 18px;
      height: 18px;
      fill: none;
      stroke: currentColor;
      stroke-width: 1.8;
      stroke-linecap: round;
      stroke-linejoin: round;
    }
    .dashboard-menu-link:hover {
      color: var(--text);
      background: var(--surface2);
    }
    .dashboard-menu-link.active {
      color: var(--a);
      background: color-mix(in oklab, var(--a) 9%, var(--surface));
      font-weight: 700;
    }
    .dashboard-menu-link.active::before {
      content: '';
      position: absolute;
      inset-inline-start: -1px;
      top: 10px;
      bottom: 10px;
      width: 3px;
      border-radius: 0 3px 3px 0;
      background: var(--a);
    }
    html[dir="rtl"] .dashboard-menu-link.active::before { border-radius: 3px 0 0 3px; }
    .dashboard-menu-link:focus-visible {
      outline: 2px solid var(--a);
      outline-offset: 1px;
    }
    .hero-grid {
      display: grid;
      grid-template-columns: minmax(0, 1fr);
      gap: 1.5rem;
    }
    .page-card {
      background: color-mix(in oklab, var(--surface) 50%, transparent);
      backdrop-filter: blur(28px);
      -webkit-backdrop-filter: blur(28px);
      border: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
      border-radius: 1.5rem;
      padding: clamp(1.5rem, 3vw, 2.25rem);
      box-shadow: 0 12px 40px rgba(0, 0, 0, .06), inset 0 1px 1px rgba(255,255,255,.03);
      position: relative;
      transition: all .3s ease;
    }
    .page-card:hover {
      border-color: color-mix(in oklab, var(--a) 25%, var(--line));
      box-shadow: 0 16px 50px rgba(0, 0, 0, .1), inset 0 1px 1px rgba(255,255,255,.05);
    }
    .page-card h1 {
      margin: 0 0 1.2rem;
      font-size: 1.65rem;
      font-weight: 800;
      letter-spacing: -.03em;
    }
    .page-card h1:first-child {
      margin-top: 0;
    }
    .page-card h2 {
      margin: 0 0 .6rem;
      font-size: 1.25rem;
      letter-spacing: -.01em;
    }
    .page-card    .meter {
      margin-top: 1.25rem;
      padding: 1.15rem;
      border-radius: 1rem;
      border: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
      background: color-mix(in oklab, var(--surface) 40%, transparent);
      box-shadow: 0 4px 16px rgba(0,0,0,0.03), inset 0 1px 1px rgba(255,255,255,.03);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      transition: all 0.3s cubic-bezier(.4, 0, .2, 1);
    }
    .meter:hover {
      border-color: color-mix(in oklab, var(--b) 30%, var(--line));
      transform: translateY(-2px);
      box-shadow: 0 8px 24px rgba(0,0,0,0.08), inset 0 1px 1px rgba(255,255,255,.05);
    }
    .meter-header {
      margin-bottom: .75rem;
    }
    .meter-header small {
      color: var(--muted);
      font-weight: 500;
    }
    .meter-track {
      display: flex;
      align-items: stretch;
      justify-content: flex-start;
      height: 10px;
      border-radius: var(--radius-full);
      background: color-mix(in oklab, var(--line) 30%, transparent);
      box-shadow: inset 0 2px 4px rgba(0,0,0,0.1);
      overflow: hidden;
      border: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
    }
    html[dir="rtl"] .meter-track {
      direction: rtl;
    }
    .meter-fill {
      height: 100%;
      background: linear-gradient(90deg, var(--a), var(--b));
      transition: width .4s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .meter-fill.requests {
      background: linear-gradient(90deg, var(--b), var(--a));
    }
    html[dir="rtl"] .meter-fill {
      background: linear-gradient(270deg, var(--a), var(--b));
    }
    html[dir="rtl"] .meter-fill.requests {
      background: linear-gradient(270deg, var(--b), var(--a));
    }

    .kpis {
      margin-top: 1.25rem;
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 1rem;
    }
    .kpi {
      border-radius: 1rem;
      padding: 1.15rem;
      border: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
      background: color-mix(in oklab, var(--surface) 40%, transparent);
      box-shadow: 0 4px 16px rgba(0,0,0,0.03), inset 0 1px 1px rgba(255,255,255,.03);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      transition: all 0.3s cubic-bezier(.4, 0, .2, 1);
    }
    .kpi small {
      color: var(--muted);
      font-size: .85rem;
      font-weight: 500;
    }
    .kpi b {
      display: block;
      font-size: 1.35rem;
      margin-top: .3rem;
      font-weight: 800;
    }

    .mini {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 1rem;
    }
    .mini .box {
      border-radius: 1rem;
      padding: 1.15rem;
      border: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
      background: color-mix(in oklab, var(--surface) 40%, transparent);
      box-shadow: 0 4px 16px rgba(0,0,0,0.03), inset 0 1px 1px rgba(255,255,255,.03);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      transition: all 0.3s cubic-bezier(.4, 0, .2, 1);
    }
    .kpi:hover, .mini .box:hover {
      border-color: color-mix(in oklab, var(--a) 30%, var(--line));
      transform: translateY(-3px);
      box-shadow: 0 12px 24px rgba(0,0,0,0.08), inset 0 1px 1px rgba(255,255,255,.05);
    }
    .mini .box small {
      color: var(--muted);
      font-weight: 500;
      font-size: .85rem;
    }
    .mini .box b {
      display: block;
      margin-top: .3rem;
      font-size: 1.35rem;
      font-weight: 800;
    }

    .main-grid {
      display: grid;
      grid-template-columns: minmax(0, 1.22fr) minmax(320px, .78fr);
      gap: 1rem;
      margin-top: 1.5rem;
    }
    .form-grid {
      display: grid;
      gap: .75rem;
    }
    .dashboard-generate-btn {
      justify-self: center;
      min-width: 200px;
      display: inline-flex;
      align-items: center;
      margin-top: 1.5rem;
      justify-content: center;
      gap: .6rem;
      padding: .95rem 2rem;
      border-radius: 10px;
      border: none;
      background: linear-gradient(135deg, var(--a), var(--b));
      color: #fff;
      font-size: 1rem;
      font-weight: 700;
      font-family: var(--font-body);
      cursor: pointer;
      transition: all .3s cubic-bezier(.4, 0, .2, 1);
      box-shadow: 0 4px 18px color-mix(in oklab, var(--a) 30%, transparent);
      position: relative;
      overflow: hidden;
    }
    .dashboard-generate-btn::after {
      content: "";
      position: absolute;
      inset: 0;
      background: linear-gradient(135deg, var(--b), var(--a));
      opacity: 0;
      transition: opacity .35s;
    }
    .dashboard-generate-btn:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 32px color-mix(in oklab, var(--a) 45%, transparent);
    }
    .dashboard-generate-btn:hover::after {
      opacity: 1;
    }
    .dashboard-generate-btn span {
      position: relative;
      z-index: 1;
      display: inline-flex;
      align-items: center;
      gap: .5rem;
    }
    .dashboard-generate-btn svg {
      width: 18px;
      height: 18px;
      fill: currentColor;
      position: relative;
      z-index: 1;
    }
    .dashboard-generate-btn:disabled {
      opacity: .6;
      cursor: not-allowed;
      transform: none;
    }
    html[dir="rtl"] .dashboard-generate-btn {
      font-family: var(--font-body-ar);
    }
    #formMessage {
      justify-self: center;
    }
    .two-col {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: .7rem;
    }
    .perf-panel {
      margin-top: .6rem;
      padding: 1.4rem;
      border-radius: 1.1rem;
      border: 1px solid color-mix(in oklab, var(--a) 25%, var(--line));
      /* background:
        radial-gradient(circle at 100% 0%, color-mix(in oklab, var(--a) 10%, transparent), transparent 35%),
        color-mix(in oklab, var(--surface) 84%, transparent); */
    }
    .perf-panel .perf-header {
      display: flex;
      align-items: center;
      gap: .4rem;
      font-size: .95rem;
      font-weight: 700;
      color: color-mix(in oklab, var(--a) 55%, var(--text));
      margin-bottom: 1rem;
    }
    .perf-panel .perf-header svg {
      width: 16px;
      height: 16px;
      stroke: currentColor;
      fill: none;
      stroke-width: 2;
    }
    .perf-section {
      padding: .85rem 1rem;
      border-radius: .85rem;
      /* background: color-mix(in oklab, var(--surface2) 30%, var(--surface)); */
      /* border: 1px solid color-mix(in oklab, var(--a) 12%, var(--line)); */
    }
    .perf-section+.perf-section {
      /* margin-top: .6rem; */
    }
    .perf-row-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: .6rem;
      margin-top: .6rem;
    }
    .perf-row-2 .perf-section + .perf-section {
      margin-top: 0;
    }
    .perf-section-label {
      display: flex;
      align-items: center;
      gap: .35rem;
      font-size: .82rem;
      font-weight: 700;
      color: color-mix(in oklab, var(--a) 45%, var(--text));
      margin-bottom: .5rem;
    }
    .slider-value {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: 1.8em;
      padding: .1rem .4rem;
      margin-inline-start: .25rem;
      border-radius: var(--radius-full);
      background: linear-gradient(135deg, color-mix(in oklab, var(--a) 20%, transparent), color-mix(in oklab, var(--b) 20%, transparent));
      color: var(--text);
      font-size: .78rem;
      font-weight: 700;
      font-variant-numeric: tabular-nums;
      white-space: nowrap;
    }
    .slider-wrap {
      position: relative;
      padding: .35rem 0 .2rem;
    }
    .slider-wrap input[type="range"] {
      -webkit-appearance: none;
      appearance: none;
      width: 100%;
      height: 6px;
      border-radius: var(--radius-full);
      background: linear-gradient(
        90deg,
        color-mix(in oklab, var(--a) 35%, var(--line)),
        color-mix(in oklab, var(--b) 25%, var(--line))
      );
      outline: none;
      cursor: pointer;
      transition: background .2s;
    }
    .slider-wrap input[type="range"]::-webkit-slider-thumb {
      -webkit-appearance: none;
      appearance: none;
      width: 20px;
      height: 20px;
      border-radius: 50%;
      background: linear-gradient(135deg, var(--a), var(--b));
      cursor: pointer;
      border: 3px solid var(--surface);
      box-shadow:
        0 0 0 1px color-mix(in oklab, var(--a) 30%, transparent),
        0 2px 8px rgba(0,0,0,.25);
      transition: transform .15s, box-shadow .15s;
    }
    .slider-wrap input[type="range"]::-webkit-slider-thumb:hover {
      transform: scale(1.15);
      box-shadow:
        0 0 0 1px color-mix(in oklab, var(--a) 50%, transparent),
        0 4px 14px rgba(0,0,0,.3);
    }
    .slider-wrap input[type="range"]:active::-webkit-slider-thumb {
      transform: scale(1.2);
    }
    .slider-wrap input[type="range"]::-moz-range-thumb {
      width: 20px;
      height: 20px;
      border-radius: 50%;
      background: linear-gradient(135deg, var(--a), var(--b));
      cursor: pointer;
      border: 3px solid var(--surface);
      box-shadow:
        0 0 0 1px color-mix(in oklab, var(--a) 30%, transparent),
        0 2px 8px rgba(0,0,0,.25);
    }
    .slider-wrap input[type="range"]::-moz-range-track {
      height: 6px;
      border-radius: var(--radius-full);
      background: linear-gradient(
        90deg,
        color-mix(in oklab, var(--a) 35%, var(--line)),
        color-mix(in oklab, var(--b) 25%, var(--line))
      );
      border: none;
    }
    .premium-badge {
      font-size: 0.65rem;
      background: linear-gradient(135deg, var(--a), var(--b));
      color: white;
      padding: 0.15rem 0.45rem;
      border-radius: var(--radius-full);
      font-weight: 700;
      letter-spacing: 0.05em;
      margin-inline-start: 0.35rem;
      white-space: nowrap;
    }
    .s-card {
      border-radius: var(--radius-lg);
      border: 1px solid color-mix(in oklab, var(--a) 15%, var(--line));
      background: color-mix(in oklab, var(--surface) 80%, transparent);
      margin-top: .6rem;
    }
    .output-panel {
      min-height: 120px;
      margin-top: 1rem;
    }
    .output-panel .panel-title {
      display: flex;
      align-items: center;
      gap: .4rem;
      font-size: .82rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .04em;
      color: var(--muted);
      margin-bottom: .6rem;
    }
    .output-panel .panel-title svg {
      width: 14px;
      height: 14px;
      stroke: currentColor;
      fill: none;
      stroke-width: 2;
    }
    .output-panel audio {
      width: 100%;
      height: 34px;
    }
    .output-panel .audio-meta {
      margin-top: .45rem;
      font-size: .8rem;
      color: var(--muted);
      line-height: 1.45;
    }
    .output-placeholder {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: .5rem;
      padding: 1.5rem;
      text-align: center;
      color: var(--muted);
      font-size: .85rem;
      opacity: .6;
    }
    .output-placeholder svg {
      width: 32px;
      height: 32px;
      stroke: currentColor;
      fill: none;
      stroke-width: 1.5;
      opacity: .5;
    }
    html[dir="rtl"] .output-panel .panel-title {
      letter-spacing: 0;
    }
    label {
      display: block;
      font-size: .95rem;
      color: color-mix(in oklab, var(--text) 86%, var(--muted));
      margin-bottom: .35rem;
    }
    .control-pair label {
      margin-bottom: .4rem;
      font-size: .8rem;
      font-weight: 700;
      color: color-mix(in oklab, var(--text) 80%, var(--muted));
      text-transform: uppercase;
      letter-spacing: .04em;
    }
    html[dir="rtl"] .control-pair label {
      letter-spacing: 0;
      text-transform: none;
    }
    input, select, textarea {
      width: 100%;
      padding: .85rem;
      border-radius: var(--radius);
      border: 1px solid color-mix(in oklab, var(--line) 80%, transparent);
      background: color-mix(in oklab, var(--surface) 60%, transparent);
      color: var(--text);
      font-size: .95rem;
      transition: all .2s ease;
    }
    input:hover, select:hover, textarea:hover {
      border-color: color-mix(in oklab, var(--b) 45%, var(--line));
      background: color-mix(in oklab, var(--surface) 85%, transparent);
    }
    input:not([type="range"]):not([type="checkbox"]):not([type="radio"]):focus, select:focus, textarea:focus {
      outline: none;
      border-color: var(--brand-accent);
      box-shadow: 0 0 0 4px var(--brand-accent-glow);
      background: var(--surface);
    }
    .editor-panel input:not([type="range"]):not([type="checkbox"]):not([type="radio"]),
    .editor-panel textarea {
      border-radius: .85rem;
      border: 1px solid color-mix(in oklab, var(--line) 80%, transparent);
      background: color-mix(in oklab, var(--surface2) 40%, transparent);
      color: var(--text);
      font-family: var(--font-body);
      transition: all .25s ease;
    }
    .editor-panel input:not([type="range"]):not([type="checkbox"]):not([type="radio"]) {
      font-size: .98rem;
      line-height: 1.5;
      padding: .95rem 1rem;
    }
    .editor-panel textarea {
      min-height: 180px;
      padding: 1rem;
      font-size: 1rem;
      line-height: 1.7;
      resize: vertical;
    }
    .perf-section textarea {
      font-family: var(--font-body);
    }
    input[dir="auto"], textarea[dir="auto"] {
      unicode-bidi: plaintext;
      text-align: start;
    }
    html[dir="rtl"] .editor-panel input:not([type="range"]):not([type="checkbox"]):not([type="radio"]),
    html[dir="rtl"] .editor-panel textarea {
      font-family: var(--font-body);
    }
    html[dir="rtl"] .perf-section textarea {
      font-family: var(--font-body);
    }
    html[lang="ar"] input[name="title"] {
      direction: rtl;
      text-align: right;
    }
    html[lang="ar"] input[name="title"]::placeholder,
    html[lang="ar"] textarea[name="content"]::placeholder {
      direction: rtl;
      text-align: right;
    }
    input:focus, select:focus, textarea:focus {
      outline: none;
      border-color: var(--a);
      box-shadow: 0 0 0 3px var(--brand-accent-glow);
    }
    .queue-card select,
    .perf-section select {
      padding: .85rem 1.1rem;
      padding-inline-end: 2.8rem;
      border-radius: .75rem;
      border: 1px solid var(--line);
      background-color: color-mix(in oklab, var(--surface2) 50%, var(--surface));
      color: var(--text);
      font-size: .9rem;
      font-family: var(--font-body);
      line-height: 1.35;
      cursor: pointer;
      appearance: none;
      -webkit-appearance: none;
      -moz-appearance: none;
      background-image: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%239fb0d4' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e");
      background-repeat: no-repeat;
      background-size: 1.05em;
      background-position: calc(100% - .9rem) center;
      transition: border-color .25s, box-shadow .25s, background-color .2s;
    }
    .queue-card select:hover,
    .perf-section select:hover {
      border-color: color-mix(in oklab, var(--b) 35%, var(--line));
      background-color: color-mix(in oklab, var(--surface2) 65%, var(--surface));
    }
    .char-counter {
      display: flex;
      justify-content: flex-end;
      align-items: center;
      gap: .25rem;
      margin-top: .4rem;
      padding: .25rem .5rem;
      font-size: .8rem;
      color: var(--muted);

    }
    /* Generate button in the editor's bottom bar */
    .vs-editor-foot .dashboard-generate-btn { margin: 0; min-width: 0; padding: .75rem 1.4rem; }
    .vs-main .editor-panel { margin: 0; }
    .char-counter.warning {
      color: var(--warning, #f59e0b);
    }
    .char-counter.danger {
      color: var(--danger);
      font-weight: 600;
    }
    html[data-theme="light"] .queue-card select,
    html[data-theme="light"] .perf-section select {
      background-image: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%235b6c89' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e");
    }
    html[dir="rtl"] .queue-card select,
    html[dir="rtl"] .perf-section select {
      background-position: .9rem center;
      padding-inline-start: 1.1rem;
      padding-inline-end: 2.8rem;
      font-family: var(--font-body-ar);
    }

    .note {
      padding: .75rem;
      border-radius: var(--radius);
      border: 1px solid color-mix(in oklab, var(--ok) 55%, var(--line));
      background: color-mix(in oklab, var(--ok) 14%, var(--surface));
      color: color-mix(in oklab, var(--ok) 80%, var(--text));
      margin: .5rem 0 .8rem;
      font-size: .9rem;
    }
    .error {
      padding: .75rem;
      border-radius: var(--radius);
      border: 1px solid color-mix(in oklab, var(--danger) 55%, var(--line));
      background: color-mix(in oklab, var(--danger) 13%, var(--surface));
      color: color-mix(in oklab, var(--danger) 80%, var(--text));
      margin: .5rem 0 .8rem;
      font-size: .9rem;
    }

     .table-card {
       margin-top: 1.5rem;
     }
     .table-header {
       display: flex;
       align-items: center;
       justify-content: space-between;
       gap: 1rem;
       margin-bottom: 1rem;
       flex-wrap: wrap;
     }
     .table-header h2 {
       margin: 0;
     }
     .jobs-count {
       font-size: .85rem;
       color: var(--muted);
     }
     table {
       width: 100%;
       border-collapse: collapse;
       font-size: .9rem;
     }
    th, td {
      padding: 1.1rem .85rem;
      border-bottom: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
      /* The reading side: left in English, right in Arabic. */
      text-align: start;
      vertical-align: middle;
    }
    th {
      color: color-mix(in oklab, var(--text) 70%, var(--muted));
      font-weight: 800;
      text-transform: uppercase;
      font-size: .8rem;
      letter-spacing: .05em;
    }
    .status {
      display: inline-block;
      padding: .25rem .5rem;
      border-radius: var(--radius-full);
      font-size: .75rem;
      border: 1px solid var(--line);
    }
    .status.queued { background: color-mix(in oklab, var(--a) 12%, var(--surface)); }
    .status.processing { background: color-mix(in oklab, var(--a) 12%, var(--surface)); }
    .status.done { background: color-mix(in oklab, var(--ok) 12%, var(--surface)); }
    .status.failed { background: color-mix(in oklab, var(--danger) 12%, var(--surface)); }
    table audio {
      max-width: 230px;
      width: 230px;
      height: 32px;
    }

    .sidebar-info p {
      margin: 0 0 .45rem;
      font-size: .9rem;
      color: var(--muted);
    }
    .info-list {
      display: flex;
      flex-direction: column;
      gap: 0;
      margin-bottom: 1.25rem;
      background: color-mix(in oklab, var(--surface2) 30%, var(--surface));
      border: 1px solid var(--line);
      border-radius: var(--radius);
      padding: 0 .85rem;
    }
    .info-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: .8rem 0;
      border-bottom: 1px dashed color-mix(in oklab, var(--line) 60%, transparent);
      font-size: .95rem;
    }
    .info-row:last-child {
      border-bottom: none;
    }
    .info-label {
      color: var(--muted);
    }
    .info-value {
      color: var(--text);
      font-weight: 600;
      text-align: right;
    }
    .sidebar-info hr {
      border: 0;
      border-top: 1px solid var(--line);
      margin: 1.25rem 0;
    }
    .sidebar-actions {
      display: flex;
      gap: .55rem;
      flex-wrap: wrap;
      margin-top: .85rem;
    }
    .sidebar-actions .btn {
      flex: 1;
      text-align: center;
      justify-content: center;
    }
    .mini-message {
      margin-top: .65rem;
    }
    .key-copy-hint {
      margin-bottom: 0;
      font-size: .85rem;
      color: var(--muted);
    }

    .dashboard-shell {
      position: relative;
    }
    .hero-grid,
    .main-grid {
      gap: 1rem;
      align-items: stretch;
    }
    .page-card {
      position: relative;
      overflow: visible;
      border-radius: calc(var(--radius-lg) + .2rem);
    }
    .command-card {
      /* Padding inherited uniformly from .page-card */
    }
    .command-card .summary-block {
      margin-top: 1.5rem;
    }
    .command-card .summary-block h1 {
      margin: 0 0 1rem;
      font-size: 1.4rem;
    }
    .meter {
      margin-top: 1rem;
      padding: 1rem;
      border-radius: 1rem;
      border: 1px solid color-mix(in oklab, var(--line) 60%, transparent);
      background: color-mix(in oklab, var(--surface) 50%, transparent);
      box-shadow: 0 4px 16px rgba(0,0,0,0.05);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      transition: all 0.25s ease;
    }
    .meter:hover {
      border-color: color-mix(in oklab, var(--b) 30%, var(--line));
    }
    .meter-header {
      margin-bottom: .65rem;
    }
    .kpis,
    .mini {
      gap: .8rem;
      margin-top: 1rem;
    }
    .mini {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
    .kpi,
    .mini .box {
      border-radius: 1rem;
      padding: 1rem;
      border: 1px solid color-mix(in oklab, var(--line) 60%, transparent);
      background: color-mix(in oklab, var(--surface) 50%, transparent);
      box-shadow: 0 4px 16px rgba(0,0,0,0.05);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      transition: all 0.25s ease;
    }
    .kpi:hover, .mini .box:hover {
      border-color: color-mix(in oklab, var(--a) 30%, var(--line));
      transform: translateY(-2px);
      box-shadow: 0 8px 24px rgba(0,0,0,0.1);
    }
    .kpi b,
    .mini .box b {
      font-size: 1.35rem;
    }
    .queue-card {
      /* Padding inherited uniformly from .page-card */
    }
    .form-grid > div {
      position: relative;
    }
    .form-grid > button,
    .form-grid > #formMessage {
      position: relative;
    }
    .editor-panel {
      padding: 1rem;
      /* border-radius: 1.1rem;
      border: 1px solid color-mix(in oklab, var(--line) 75%, var(--a) 25%);
      background: color-mix(in oklab, var(--surface) 82%, transparent); */
    }
    .control-pair > div {
      padding: .95rem;
      border-radius: 1rem;
}
    /* Duplicate studio-panel definitions removed since we consolidated into perf-panel above */
    .plan-card {
      position: sticky;
      top: 5.5rem;
    }
    .dashboard-panel .plan-card {
      position: static;
      top: auto;
    }
    .info-list {
      border-radius: 1.05rem;
      padding: 0 1rem;
      /* background:
        radial-gradient(circle at 100% 0%, color-mix(in oklab, var(--b) 10%, transparent), transparent 34%),
        color-mix(in oklab, var(--surface) 84%, transparent);
      border-color: color-mix(in oklab, var(--line) 74%, var(--b) 26%); */
    }
    .jobs-shell {
      /* Padding inherited uniformly from .page-card */
    }
    .table-header {
      margin-bottom: 1.1rem;
    }
    .table-header h1:first-child {
      margin-top: 0;
    }
    table {
      border-collapse: separate;
      border-spacing: 0;
    }
    thead th {
      position: sticky;
      top: 0;
      background: color-mix(in oklab, var(--surface2) 92%, transparent);
      backdrop-filter: blur(8px);
    }
    tbody tr {
      background: color-mix(in oklab, var(--surface) 40%, transparent);
      transition: background .2s ease;
    }
    tbody tr:hover td {
      background: color-mix(in oklab, var(--surface2) 48%, transparent);
    }
    th:first-child, td:first-child {
      border-inline-start: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
    }
    th:last-child, td:last-child {
      border-inline-end: 1px solid color-mix(in oklab, var(--line) 40%, transparent);
    }
    thead th:first-child {
      border-top-inline-start-radius: 1rem;
    }
    thead th:last-child {
      border-top-inline-end-radius: 1rem;
    }

    .pagination {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: .4rem;
      margin-top: 1.25rem;
      flex-wrap: wrap;
    }
    .pagination-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: 2.2rem;
      height: 2.2rem;
      padding: 0 .5rem;
      border-radius: 10px;
      border: 1px solid var(--line);
      background: var(--surface);
      color: var(--muted);
      font-size: .85rem;
      font-weight: 600;
      cursor: pointer;
      transition: all .2s ease;
    }
    .pagination-btn:hover:not(:disabled) {
      color: var(--text);
      border-color: color-mix(in oklab, var(--a) 40%, var(--line));
    }
    .pagination-btn:disabled {
      opacity: .4;
      cursor: not-allowed;
    }
    .pagination-btn.active {
      background: linear-gradient(135deg, var(--a), var(--b));
      border-color: transparent;
      color: #fff;
    }
    .jobs-older[hidden] { display: none; }
    .jobs-older .pagination-btn { padding: 0 1rem; }
    .job-delete-btn {
      min-width: auto;
      height: 1.95rem;
      padding: 0 .7rem;
      font-size: .8rem;
      color: color-mix(in oklab, var(--danger) 85%, var(--text));
      border-color: color-mix(in oklab, var(--danger) 35%, var(--line));
      background: color-mix(in oklab, var(--danger) 8%, var(--surface));
    }
    .job-delete-btn:hover:not(:disabled) {
      color: color-mix(in oklab, var(--danger) 92%, var(--text));
      border-color: color-mix(in oklab, var(--danger) 55%, var(--line));
      background: color-mix(in oklab, var(--danger) 12%, var(--surface));
    }
    .job-actions {
      display: flex;
      align-items: center;
      gap: .45rem;
      flex-wrap: wrap;
    }
    .history-source-badge {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      margin-inline-start: .45rem;
      padding: .12rem .5rem;
      border-radius: 999px;
      border: 1px solid color-mix(in oklab, var(--b) 35%, var(--line));
      background: color-mix(in oklab, var(--b) 12%, var(--surface));
      color: color-mix(in oklab, var(--b) 78%, var(--text));
      font-size: .68rem;
      font-weight: 700;
      letter-spacing: .02em;
      white-space: nowrap;
      vertical-align: middle;
    }
    .job-actions-muted {
      color: var(--muted);
      font-size: .78rem;
      font-weight: 600;
    }
    .job-reuse-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: auto;
      height: 1.95rem;
      padding: 0 .7rem;
      border-radius: 10px;
      border: 1px solid color-mix(in oklab, var(--a) 28%, var(--line));
      background: color-mix(in oklab, var(--a) 10%, var(--surface));
      color: color-mix(in oklab, var(--a) 76%, var(--text));
      font-size: .8rem;
      font-weight: 700;
      text-decoration: none;
      transition: all .2s ease;
    }
    .job-reuse-btn:hover {
      color: var(--text);
      border-color: color-mix(in oklab, var(--a) 48%, var(--line));
      background: color-mix(in oklab, var(--a) 14%, var(--surface));
    }
    .pagination-info {
      font-size: .82rem;
      color: var(--muted);
      padding: 0 .5rem;
    }

    .reveal {
      opacity: 0;
      transform: translateY(12px);
      transition: opacity .5s ease, transform .5s ease;
    }
    .reveal.show {
      opacity: 1;
      transform: translateY(0);
    }

    @keyframes rowSlideIn {
      from { opacity: 0; transform: translateY(-15px); }
      to { opacity: 1; transform: translateY(0); }
    }
    @keyframes rowHighlight {
      0% { background-color: color-mix(in oklab, var(--a) 20%, transparent); }
      100% { background-color: transparent; }
    }
    .new-job-row {
      animation: rowSlideIn 1.3s cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }
    .new-job-row td {
      animation: rowHighlight 3.5s ease-out forwards;
    }

    /* ===== History: one row per voice, grouped by day ===== */
    /* Columns: number, play, words, speaker, language, length, time, thumbs, download, more. Narrower
       screens fold speaker, language, length and time into the grey line under the words. */
    .hx-tools { display: flex; align-items: center; gap: .6rem; margin: 0 0 .9rem; }
    .hx-search { position: relative; flex: 1 1 auto; min-width: 0; display: flex; align-items: center; gap: .5rem; height: 44px; padding-inline: .8rem;
      border: 1px solid var(--line); border-radius: 12px; background: var(--surface); color: var(--muted); transition: border-color .15s ease, box-shadow .15s ease; }
    .hx-search:focus-within { border-color: color-mix(in oklab, var(--a) 55%, var(--line)); box-shadow: 0 0 0 3px color-mix(in oklab, var(--a) 16%, transparent); }
    .hx-search svg { flex: none; width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; }
    .hx-search input { flex: 1 1 auto; min-width: 0; height: 100%; padding: 0; border: 0; outline: 0; background: transparent; color: var(--text); font: inherit; font-size: .95rem; box-shadow: none; }
    .hx-search input::-webkit-search-cancel-button { display: none; }
    #hxSearch, #hxSearch:focus, #hxSearch:focus-visible { -webkit-appearance: none; appearance: none; width: auto; min-width: 0; height: 100%; min-height: 0; margin: 0; padding: 0; border: 0; border-radius: 0; outline: 0; background: transparent; box-shadow: none; }
    .hx-search-x { flex: none; display: grid; place-items: center; width: 30px; height: 30px; padding: 0; border: 0; border-radius: 8px; background: transparent; color: var(--muted); cursor: pointer; }
    .hx-search-x[hidden] { display: none; }
    @media (hover: hover) { .hx-search-x:hover { background: var(--surface2); color: var(--text); } }

    .hx-list { --hx-ease: cubic-bezier(.2, .8, .2, 1); margin: 0; padding: 0; list-style: none; border: 1px solid var(--line); border-radius: 16px; background: var(--surface); transition: opacity .12s ease; }
    .hx-list.is-swapping { opacity: 0; }
    .hx-group { padding: .7rem 1.1rem .35rem; border-top: 1px solid var(--line); color: var(--muted); font-size: .76rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
    html[dir="rtl"] .hx-group { letter-spacing: 0; text-transform: none; font-size: .82rem; }
    .hx-group:first-child { border-top: 0; }
    .hx-card { position: relative; display: grid; align-items: center; column-gap: .85rem; row-gap: 0; min-width: 0; min-height: 60px; padding: .55rem 1.1rem;
      grid-template-columns: 52px 36px minmax(0, 1fr) minmax(70px, 120px) 90px 52px 76px 78px 34px 34px;
      transition: background-color .12s ease; }
    .hx-card[hidden] { display: none; }
    .hx-card + .hx-card::before { content: ""; position: absolute; inset-inline: 1.1rem; top: 0; border-top: 1px solid color-mix(in oklab, var(--line) 70%, transparent); }
    @media (hover: hover) { .hx-card:hover { background: var(--surface2); } }
    .hx-card:focus-within { background: var(--surface2); }
    .hx-card.is-open { background: color-mix(in oklab, var(--a) 7%, var(--surface)); }
    .hx-card.new-job-row { animation: hxArrive .24s var(--hx-ease) both, hxFresh 1.2s ease-out .24s both; }
    @keyframes hxArrive { from { opacity: 0; transform: translateY(-6px); } }
    @keyframes hxFresh { from { background: color-mix(in oklab, var(--a) 12%, var(--surface)); } }
    .hx-card.is-leaving { opacity: 0; transition: opacity .14s ease; }

    .hx-num { display: grid; place-items: center; height: 24px; min-width: 0; padding: 0 .3rem; border-radius: 999px; overflow: hidden;
      background: color-mix(in oklab, var(--a) 14%, var(--surface)); color: var(--accent-text, var(--brand-accent));
      font-size: 12px; font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1; white-space: nowrap; }
    .hx-play { display: grid; place-items: center; width: 36px; height: 36px; padding: 0; border: 0; border-radius: 50%; cursor: pointer;
      background: color-mix(in oklab, var(--a) 12%, var(--surface)); color: var(--accent-text, var(--brand-accent));
      transition: background-color .18s ease, color .18s ease, transform .18s var(--hx-ease); }
    .hx-play svg { width: 16px; height: 16px; fill: currentColor; }
    .hx-play:active { transform: scale(.94); }
    .hx-play:focus-visible, .hx-ic:focus-visible, .hx-retry:focus-visible, .hx-search-x:focus-visible { outline: 2px solid var(--brand-accent); outline-offset: 2px; }
    @media (hover: hover) { button.hx-play:hover { background: color-mix(in oklab, var(--a) 20%, var(--surface)); } }
    .hx-card.is-open .hx-play, .hx-card.is-playing .hx-play { background: var(--brand-accent); color: #fff; }
    .hx-play.is-making { cursor: default; background: transparent; border: 1.5px dashed color-mix(in oklab, var(--a) 40%, var(--line)); }
    .hx-play.is-failed { cursor: default; background: color-mix(in oklab, var(--danger) 12%, var(--surface)); color: var(--danger); font-weight: 800; font-size: 1rem; }
    .hx-spin { width: 16px; height: 16px; border-radius: 50%; border: 2px solid color-mix(in oklab, var(--a) 25%, transparent); border-top-color: var(--brand-accent); animation: hxSpin .9s linear infinite; }
    @keyframes hxSpin { to { transform: rotate(360deg); } }
    .hx-card.is-ready .hx-play { animation: hxReady .18s var(--hx-ease); }
    @keyframes hxReady { from { opacity: .4; transform: scale(.9); } }

    .hx-main { display: grid; gap: .15rem; min-width: 0; }
    .hx-list .hx-title { margin: 0; min-width: 0; overflow: hidden; color: var(--text); font-family: inherit; font-size: .95rem; font-weight: 600; line-height: 1.5;
      letter-spacing: 0; text-align: start; text-overflow: ellipsis; white-space: nowrap; }
    html[dir="ltr"] .hx-title, html:not([dir]) .hx-title { text-align: left; }
    html[dir="rtl"] .hx-title { text-align: right; }
    .hx-title .history-source-badge { vertical-align: 1px; }
    .hx-meta, .hx-state { display: none; margin: 0; min-width: 0; overflow: hidden; color: var(--muted); font-size: .84rem; line-height: 1.45; text-overflow: ellipsis; white-space: nowrap; }
    .hx-state { display: block; }
    .hx-state.is-failed { color: var(--danger); }
    .hx-c { min-width: 0; overflow: hidden; color: var(--muted); font-size: .88rem; text-overflow: ellipsis; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .hx-c.hx-who { color: var(--text); font-size: .9rem; font-weight: 500; }
    .hx-arrow { display: inline-block; }
    html[dir="rtl"] .hx-arrow { transform: scaleX(-1); }

    .hx-ic { display: grid; place-items: center; width: 34px; height: 34px; padding: 0; border: 0; border-radius: 9px; background: transparent; color: var(--muted);
      opacity: .6; cursor: pointer; transition: opacity .12s ease, background-color .12s ease, color .12s ease; }
    .hx-ic svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
    .hx-ic.hx-more svg { fill: currentColor; stroke: none; }
    .hx-card:hover .hx-ic, .hx-card:focus-within .hx-ic, .hx-ic[aria-expanded="true"] { opacity: 1; color: var(--text); }
    @media (hover: hover) { .hx-ic:hover { background: color-mix(in oklab, var(--text) 8%, transparent); } }
    .hx-ic:disabled { opacity: .35; cursor: default; }
    .hx-download { display: grid; place-items: center; min-width: 0; }
    .hx-tools[hidden] { display: none; }
    .hx-download > .custom-audio-menu { display: grid; place-items: center; width: 34px; height: 34px; margin: 0; padding: 0; border: 0; border-radius: 9px; background: transparent;
      color: var(--muted); opacity: .6; box-shadow: none; cursor: pointer; transition: opacity .12s ease, background-color .12s ease, color .12s ease; }
    .hx-download > .custom-audio-menu svg { width: 18px; height: 18px; }
    .hx-card:hover .hx-download > .custom-audio-menu, .hx-card:focus-within .hx-download > .custom-audio-menu { opacity: 1; color: var(--text); }
    @media (hover: hover) { .hx-download > .custom-audio-menu:hover { background: color-mix(in oklab, var(--text) 8%, transparent); transform: none; } }
    .hx-download > .custom-audio-menu:disabled { opacity: .35; }
    .hx-is-delete { color: var(--danger) !important; }
    .hx-rc { grid-column: span 2; justify-self: start; min-width: 0; }
    .hx-retry { display: inline-flex; align-items: center; gap: .4rem; height: 32px; padding: 0 .75rem; border: 1px solid color-mix(in oklab, var(--a) 35%, var(--line)); border-radius: 9px;
      color: var(--accent-text, var(--brand-accent)); font-size: .85rem; font-weight: 600; text-decoration: none; white-space: nowrap; transition: background-color .12s ease; }
    .hx-retry svg { flex: none; width: 15px; height: 15px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
    @media (hover: hover) { .hx-retry:hover { background: color-mix(in oklab, var(--a) 9%, transparent); } }

    /* The thumbs in a row: the two buttons alone, without the question beside them. */
    .hx-rating .rt-row { justify-content: flex-start; gap: 0; }
    .hx-rating .rt-msg:not(.is-err) { display: none; }
    .hx-rating .rt-msg.is-err { font-size: .78rem; white-space: normal; }
    /* The thumbs themselves look exactly as on the studio's player and the demo's (components/voice-rating). */
    .hx-rating-open { display: none; }

    /* The studio's own player opens under the words of the row that plays; the row's button plays it. */
    .hx-open { grid-column: 3 / -1; display: grid; grid-template-rows: 0fr; min-width: 0; transition: grid-template-rows .2s var(--hx-ease); }
    .hx-open-in { display: flex; align-items: center; gap: .6rem; min-height: 0; min-width: 0; overflow: hidden; visibility: hidden; opacity: 0;
      transition: opacity .12s ease, visibility 0s linear .2s; }
    .hx-card.is-open .hx-open { grid-template-rows: 1fr; transition-duration: .22s; }
    .hx-card.is-open .hx-open-in { visibility: visible; opacity: 1; transition: opacity .16s ease .06s, visibility 0s; }
    .hx-card.is-open .hx-open-in > * { margin-block: .45rem .2rem; }
    .hx-player { flex: 1 1 auto; min-width: 0; max-width: 560px; }
    .hx-player .custom-audio-wrapper { width: 100%; min-width: 0; max-width: none; gap: .65rem; padding: .3rem .9rem; border: 0; border-radius: 14px;
      background: var(--surface); box-shadow: 0 1px 2px rgb(0 0 0 / .06); backdrop-filter: none; -webkit-backdrop-filter: none; }
    .hx-player .custom-audio-wrapper:hover { transform: none; box-shadow: 0 1px 2px rgb(0 0 0 / .06); }
    .hx-player .custom-audio-play { display: none !important; }
    .hx-player .custom-audio-progress-container { flex: 1 1 60px; min-width: 60px; height: 34px; }
    .hx-player .custom-audio-track { height: 28px; border-radius: 0; box-shadow: none; background: color-mix(in oklab, var(--muted) 42%, transparent);
      -webkit-mask: var(--hx-wave) 0 50% / 96px 28px repeat-x; mask: var(--hx-wave) 0 50% / 96px 28px repeat-x; }
    .hx-player .custom-audio-progress { border-radius: 0; }
    .hx-player .custom-audio-thumb { opacity: 0; }
    .hx-player .custom-audio-notice:empty { display: none; }
    .hx-list { --hx-wave: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='96' height='28'%3E%3Cg fill='%23000'%3E%3Crect x='1' y='10' width='3' height='8' rx='1.5'/%3E%3Crect x='7' y='6' width='3' height='16' rx='1.5'/%3E%3Crect x='13' y='11' width='3' height='6' rx='1.5'/%3E%3Crect x='19' y='3' width='3' height='22' rx='1.5'/%3E%3Crect x='25' y='8' width='3' height='12' rx='1.5'/%3E%3Crect x='31' y='12' width='3' height='4' rx='1.5'/%3E%3Crect x='37' y='5' width='3' height='18' rx='1.5'/%3E%3Crect x='43' y='9' width='3' height='10' rx='1.5'/%3E%3Crect x='49' y='1' width='3' height='26' rx='1.5'/%3E%3Crect x='55' y='7' width='3' height='14' rx='1.5'/%3E%3Crect x='61' y='11' width='3' height='6' rx='1.5'/%3E%3Crect x='67' y='4' width='3' height='20' rx='1.5'/%3E%3Crect x='73' y='9' width='3' height='10' rx='1.5'/%3E%3Crect x='79' y='12' width='3' height='4' rx='1.5'/%3E%3Crect x='85' y='6' width='3' height='16' rx='1.5'/%3E%3Crect x='91' y='10' width='3' height='8' rx='1.5'/%3E%3C/g%3E%3C/svg%3E"); }
    .hx-empty { padding: 2rem 1rem; color: var(--muted); text-align: center; line-height: 1.7; }
    .hx-empty button { margin-top: .6rem; }
    .hx-plans .pi-card, .pi-card.vc-plans { margin: 0; }
    .hx-plans:not([hidden]) + .hx-list { display: none; }

    /* The ⋯ menu and the delete question: a small card from its button; a sheet from the bottom on phones. */
    .hx-menu { position: fixed; z-index: 1300; min-width: 220px; max-width: min(320px, calc(100vw - 24px)); padding: 6px; border: 1px solid var(--line); border-radius: 12px;
      background: var(--surface); color: var(--text); box-shadow: 0 14px 36px rgb(0 0 0 / .18); opacity: 0; transform: translateY(-4px) scale(.98);
      transition: opacity .12s ease, transform .12s ease; }
    .hx-menu.is-up { transform: translateY(4px) scale(.98); }
    .hx-menu.is-in { opacity: 1; transform: none; transition: opacity .16s ease, transform .18s var(--hx-ease, cubic-bezier(.2, .8, .2, 1)); }
    .hx-menu-item { display: flex; align-items: center; gap: .65rem; width: 100%; min-height: 40px; padding: 0 .7rem; border: 0; border-radius: 8px; background: transparent;
      color: var(--text); font: inherit; font-size: .93rem; font-weight: 500; text-align: start; text-decoration: none; cursor: pointer; justify-content: flex-start; box-shadow: none; }
    .hx-menu-item svg { flex: none; width: 17px; height: 17px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
    /* No hover on a touch screen: a finger's last place would light the row that slides in under it. */
    @media (hover: hover) { .hx-menu-item:hover { background: var(--surface2); } }
    .hx-menu-item:focus-visible { background: var(--surface2); outline: 0; }
    .hx-menu-item.is-danger { color: var(--danger); }
    .hx-menu hr { margin: 4px 2px; border: 0; border-top: 1px solid var(--line); }
    .hx-menu-title { padding: .1rem .8rem .5rem; color: var(--muted); font-size: .8rem; font-weight: 700; }
    .hx-menu-body { transition: opacity .12s ease; }
    .hx-menu-body.is-swap { opacity: 0; }
    .hx-ask { display: grid; gap: .8rem; padding: .55rem .6rem .35rem; }
    .hx-ask p { margin: 0; color: var(--muted); font-size: .9rem; line-height: 1.5; }
    .hx-ask p b { display: block; margin-bottom: .1rem; color: var(--text); font-size: .95rem; }
    .hx-ask-btns { display: flex; justify-content: flex-end; gap: .5rem; }
    .hx-ask-btns button { min-height: 36px; padding: 0 .95rem; border: 1px solid var(--line); border-radius: 9px; background: transparent; color: var(--text); font: inherit; font-size: .88rem; font-weight: 600; cursor: pointer; }
    .hx-ask-btns .is-go { border-color: var(--danger); background: var(--danger); color: #fff; }
    .hx-ask-btns button:focus-visible { outline: 2px solid var(--brand-accent); outline-offset: 2px; }
    .hx-ask-btns button:disabled { opacity: .6; cursor: default; }
    .hx-backdrop { position: fixed; inset: 0; z-index: 1299; background: rgb(0 0 0 / .4); opacity: 0; transition: opacity .2s ease; }
    .hx-backdrop.is-in { opacity: 1; }
    .hx-menu.is-sheet { inset: auto 0 0 0; max-width: none; min-width: 0; padding: 6px 10px calc(14px + env(safe-area-inset-bottom, 0px)); border-width: 1px 0 0; border-radius: 18px 18px 0 0;
      box-shadow: 0 -12px 32px rgb(0 0 0 / .2); opacity: 1; transform: translateY(100%); transition: transform .22s ease; touch-action: none; }
    .hx-menu.is-sheet.is-in { transform: none; transition: transform .26s var(--hx-ease, cubic-bezier(.2, .8, .2, 1)); }
    .hx-menu.is-sheet.is-dragging { transition: none; }
    .hx-menu.is-sheet::before { content: ""; display: block; width: 40px; height: 4px; margin: 4px auto 8px; border-radius: 2px; background: color-mix(in oklab, var(--muted) 45%, transparent); }
    .hx-menu.is-sheet .hx-menu-item { min-height: 50px; padding: 0 .8rem; font-size: 1rem; }
    .hx-menu.is-sheet .hx-ask-btns button { flex: 1 1 0; min-height: 46px; }
    .hx-toast { position: fixed; z-index: 1301; inset-inline: 0; bottom: calc(18px + env(safe-area-inset-bottom, 0px)); width: max-content; max-width: calc(100vw - 32px); margin-inline: auto;
      padding: .65rem 1rem; border-radius: 12px; background: var(--text); color: var(--bg, #fff); font-size: .9rem; font-weight: 600; box-shadow: 0 10px 28px rgb(0 0 0 / .22);
      opacity: 0; transform: translateY(8px); transition: opacity .16s ease, transform .16s ease; pointer-events: none; }
    .hx-toast.is-in { opacity: 1; transform: none; transition: opacity .2s ease, transform .2s var(--hx-ease, cubic-bezier(.2, .8, .2, 1)); }

    /* Tablets: the words take two lines; the details go under them. */
    @media (max-width: 1100px) {
      .hx-card { grid-template-columns: 52px 40px minmax(0, 1fr) 78px 40px 40px; min-height: 66px; padding: .6rem 1rem; }
      .hx-card > .hx-c { display: none; }
      .hx-meta { display: block; }
      .hx-play { width: 40px; height: 40px; }
      .hx-ic, .hx-download > .custom-audio-menu { width: 40px; height: 40px; }
      .hx-card + .hx-card::before { inset-inline: 1rem; }
      .hx-group { padding-inline: 1rem; }
      .hx-player { max-width: none; }
    }
    /* Phones: the thumbs beside the open player (a given one shows on its row), download in ⋯. */
    @media (max-width: 640px) {
      #recentVoicesSection .jobs-shell { padding: .35rem 0 0; border: 0; border-radius: 0; background: transparent; box-shadow: none; backdrop-filter: none; -webkit-backdrop-filter: none; }
      #recentVoicesSection .jobs-shell::before, #recentVoicesSection .jobs-shell::after { display: none; }
      #recentVoicesSection .table-header { padding-inline: .15rem; }
      .hx-card { grid-template-columns: 42px 40px minmax(0, 1fr) auto 40px; column-gap: .5rem; padding: .6rem .75rem; }
      .hx-num { font-size: 11px; padding: 0 .2rem; }
      .hx-card > .hx-download, .hx-m-lang { display: none; }
      .hx-card > .hx-rating .rt-b:not(.is-on) { display: none; }
      .hx-card.is-open > .hx-rating { visibility: hidden; }
      .hx-rating-open { display: block; flex: none; }
      .hx-rc { grid-column: auto; justify-self: end; }
      .hx-retry { width: 40px; height: 40px; padding: 0; justify-content: center; border-radius: 50%; }
      .hx-retry span { display: none; }
      .hx-open { grid-column: 1 / -1; }
      .hx-card + .hx-card::before { inset-inline: .75rem; }
      .hx-group { padding-inline: .75rem; }
    }
    @media (prefers-reduced-motion: reduce) {
      .hx-spin { animation: none; }
      .hx-card.new-job-row, .hx-card.is-ready .hx-play { animation: none; }
      .hx-open, .hx-open-in, .hx-menu, .hx-menu.is-sheet, .hx-menu.is-sheet.is-in, .hx-toast, .hx-list, .hx-card.is-leaving { transition: opacity .08s linear, visibility 0s !important; transform: none !important; }
    }

    .s-card {
      background: color-mix(in oklab, var(--surface) 72%, transparent);
      backdrop-filter: blur(18px);
      -webkit-backdrop-filter: blur(18px);
      border: 1px solid color-mix(in oklab, var(--line) 65%, transparent);
      border-radius: 1.15rem;
      padding: 1.25rem;
      position: relative;
      overflow: hidden;
      box-shadow: 0 8px 32px rgba(0, 0, 0, .18);
      transition: border-color .25s, box-shadow .25s;
    }
    .s-card:hover {
      border-color: color-mix(in oklab, var(--a) 30%, var(--line));
    }
    .output-panel {
      min-height: 120px;
      margin-top: 1.5rem;
      padding: 1.5rem;
      background: color-mix(in oklab, var(--surface2) 30%, var(--surface));
      border-radius: 1.25rem;
    }
    .output-panel .panel-title {
      display: flex;
      align-items: center;
      gap: .5rem;
      font-size: .95rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .04em;
      color: var(--muted);
      margin-bottom: .6rem;
    }
    .output-panel .panel-title svg {
      width: 14px;
      height: 14px;
      stroke: currentColor;
      fill: none;
      stroke-width: 2;
    }
    .output-panel .custom-audio-wrapper {
      max-width: 100%;
      padding: .75rem 1rem;
      border-radius: 2rem;
      margin: 1rem 0;
      background: color-mix(in oklab, var(--surface) 80%, transparent);
    }
    .output-panel .custom-audio-time {
      font-size: .85rem;
    }
    .output-panel .audio-meta {
      margin-top: .75rem;
      font-size: .85rem;
      color: color-mix(in oklab, var(--text) 70%, var(--muted));
      line-height: 1.5;
      font-weight: 500;
    }
    .output-placeholder {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: .5rem;
      padding: 1.5rem;
      text-align: center;
      color: var(--muted);
      font-size: .85rem;
      opacity: .6;
    }
    .output-placeholder svg {
      width: 32px;
      height: 32px;
      stroke: currentColor;
      fill: none;
      stroke-width: 1.5;
      opacity: .5;
    }
    html[dir="rtl"] .output-panel .panel-title {
      letter-spacing: 0;
    }

    @media (max-width: 980px) {
      .dashboard-layout,
      .hero-grid,
      .kpis,
      .two-col,
      .mini {
        grid-template-columns: 1fr;
      }
      .dashboard-menu,
      html[dir="rtl"] .dashboard-menu {
        position: static;
        min-height: 0;
        padding: 0 0 .9rem;
        border-inline-end: 0;
        border-bottom: 1px solid var(--line);
      }
      .dashboard-menu::after { display: none; }
      .dashboard-menu-list {
        position: static;
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
      .dashboard-menu-link {
        min-width: 0;
      }
      .dashboard-menu-link span {
        min-width: 0;
        overflow-wrap: anywhere;
      }
      .plan-card {
        position: static;
      }
      .dashboard-content,
      .page-card {
        min-width: 0;
        overflow-wrap: anywhere;
      }
    }
    @media (max-width: 640px) {
      .main-content {
        padding: 1rem 0 2rem;
      }
      .page-card {
        padding: 1rem;
      }
      .page-card h1 {
        font-size: 1.3rem;
      }
      .dashboard-layout {
        gap: 1rem;
      }
      .dashboard-menu {
        min-width: 0;
      }
      .reveal.dashboard-menu {
        margin-top: 0;
      }
      /* Phones: the sections wrap onto a second line rather than run off the screen. */
      .dashboard-menu-list {
        display: flex;
        flex-wrap: wrap;
        gap: .45rem;
      }
      .dashboard-menu-list::-webkit-scrollbar {
        display: none;
      }
      .dashboard-menu {
        min-height: 0;
        padding: 0;
        border: 0;
        background: transparent;
      }
      .dashboard-menu-link {
        flex: 0 0 auto;
        min-height: 38px;
        padding: .45rem .85rem;
        border: 1px solid var(--line);
        border-radius: var(--radius-full, 999px);
        background: var(--surface);
        font-size: .86rem;
        white-space: nowrap;
        scroll-snap-align: start;
      }
      .dashboard-menu-link svg { width: 16px; height: 16px; }
      .dashboard-menu-link.active::before {
        display: none;
      }
      .dashboard-menu-link span {
        overflow-wrap: normal;
      }
      .dashboard-menu-link.active {
        border-color: var(--a);
        background: color-mix(in oklab, var(--a) 9%, var(--surface));
      }
      .perf-panel {
        padding: 1rem .75rem;
      }
      .perf-section {
        padding: .6rem .35rem;
      }
      .perf-row-2 {
        grid-template-columns: minmax(0, 1fr);
        gap: 0;
      }
      .control-pair > div,
      .editor-panel {
        padding: .85rem;
      }
      .dashboard-generate-btn {
        width: 100%;
        min-width: 0;
      }
      #formMessage {
        width: 100%;
      }
      .meter-header {
        align-items: flex-start;
        flex-direction: column;
        gap: .2rem;
      }
      audio {
        width: 180px;
        max-width: 180px;
      }
      th, td {
        white-space: nowrap;
      }
      .sidebar-actions .btn {
        flex: 1 1 100%;
        justify-content: center;
      }
      .pagination {
        justify-content: flex-start;
      }
    }
  </style>
  <script>
    (() => {
      const saved = localStorage.getItem('listen_theme');
      document.documentElement.setAttribute('data-theme', saved || document.documentElement.getAttribute('data-theme') || 'dark');
    })();
  </script>
  <style>
    .plan-offer { margin: 1rem 0 1.5rem; }
    .plan-offer-head { margin-bottom: 1rem; }
    .plan-offer-head h2 { margin: 0 0 .3rem; font-size: 1.25rem; }
    .plan-offer-head p { margin: 0; color: var(--muted); font-size: .92rem; line-height: 1.6; }
    .plan-offer-more { display: flex; justify-content: center; margin-top: 1rem; }
    .plan-offer-all { display: inline-flex; align-items: center; gap: .45rem; padding: .7rem 1.4rem; border: 1px solid var(--brand-accent); border-radius: 999px; font-size: .95rem; font-weight: 700; color: var(--brand-accent); text-decoration: none; }
    .plan-offer-all:hover { background: color-mix(in oklab, var(--brand-accent) 10%, transparent); }
    .plan-showcase-note { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; margin-bottom: 1rem; padding: .9rem 1rem; border: 1px solid var(--brand-accent); border-radius: var(--radius, 12px); background: color-mix(in oklab, var(--brand-accent) 8%, transparent); }
    .plan-showcase-note p { margin: 0; font-weight: 600; }
    /* The free characters' notices (components/free-note): under the counter and the button, the full width of the text's foot. */
    .vs-editor-foot .free-note { flex: 1 1 100%; order: 3; }
    .vs-editor-foot:has(#freeUsedUp:not([hidden])) .editor-counters { display: none; }
    .vs-editor-foot .char-counter.is-free.danger .char-counter-text b { color: var(--text); }
    .vs-editor-foot .char-counter.is-free.danger .char-counter-track span { background: var(--warning, #f59e0b); }
    .vs-editor-foot [hidden] { display: none !important; }
    #formMessage.is-free, #formMessage:has(#handOverNote) { justify-self: stretch; }
    /* On phones the free voice's counter, button and card share one even margin. */
    @media (max-width: 720px) { html .vs-editor-foot.vs-editor-foot:has(.is-free) { padding-inline: 1rem; } }
    .char-counter-over { display: inline-block; margin-inline: .4rem; padding: .05rem .5rem; border-radius: 999px; background: color-mix(in oklab, #F0B04A 18%, var(--surface)); color: #F0B04A; font-size: .78rem; font-weight: 700; }
    html[data-theme="light"] .char-counter-over { background: #FFF4E0; color: #9A5B00; }
    /* Waiting for a shorter text: a plain button, not a faded purple one. */
    .dashboard-generate-btn.is-off, .dashboard-generate-btn.is-off:hover { transform: none; box-shadow: none; cursor: default; background: color-mix(in oklab, var(--text) 9%, var(--surface)); color: var(--muted); }
    .dashboard-generate-btn.is-off::after { display: none; }
    /* What the free voice's own address answers (busy, a daily limit, a word it cannot read): the same look, in amber. */
    #formMessage.is-free .error, #formMessage.is-free .note { display: flex; align-items: center; gap: .75rem; margin: .75rem 0; padding: .7rem .8rem; border-radius: 14px; border: 1px solid color-mix(in oklab, #F0B04A 45%, var(--line)); background: color-mix(in oklab, #F0B04A 9%, var(--surface)); color: var(--text); line-height: 1.6; }
    #formMessage.is-free .error::before, #formMessage.is-free .note::before { content: "!"; flex: none; display: grid; place-items: center; width: 28px; height: 28px; border-radius: 9px; background: color-mix(in oklab, #F0B04A 24%, var(--surface)); color: #F0B04A; font-weight: 800; }
    html[data-theme="light"] #formMessage.is-free .error::before, html[data-theme="light"] #formMessage.is-free .note::before { color: #9A5B00; }
    .plan-offer-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 1rem; }
    .plan-offer-card { display: flex; flex-direction: column; padding: 1.25rem; border: 1px solid var(--line); border-radius: var(--radius-lg, 16px); background: var(--surface); }
    .plan-offer-card.is-highlighted { border-color: var(--brand-accent); box-shadow: 0 8px 28px color-mix(in oklab, var(--brand-accent) 18%, transparent); }
    .plan-offer-card h3 { margin: 0; font-size: 1.15rem; }
    .plan-offer-desc { margin: .3rem 0 0; color: var(--muted); font-size: .85rem; line-height: 1.5; }
    .plan-offer-price { display: flex; align-items: baseline; gap: .35rem; margin: .9rem 0 .7rem; }
    .plan-offer-price strong { font-size: 1.9rem; font-weight: 800; line-height: 1; unicode-bidi: isolate; }
    .plan-offer-price span { color: var(--muted); font-size: .9rem; }
    .plan-offer-quota { align-self: flex-start; padding: .35rem .7rem; border: 1px solid var(--line); border-radius: 999px; font-size: .8rem; font-weight: 600; margin-bottom: .8rem; }
    .plan-offer-lines { list-style: none; margin: 0 0 1.1rem; padding: 0; flex: 1; }
    .plan-offer-lines li { display: flex; justify-content: space-between; gap: .75rem; padding: .45rem 0; border-bottom: 1px solid color-mix(in oklab, var(--line) 55%, transparent); font-size: .88rem; }
    .plan-offer-lines li:last-child { border-bottom: 0; }
    .plan-offer-lines span { color: var(--muted); }
    .plan-offer-btn { display: flex; justify-content: center; padding: .75rem 1rem; border-radius: var(--radius, 12px); background: linear-gradient(135deg, var(--a, var(--brand-accent)), var(--b, var(--brand-accent))); color: #fff; font-weight: 700; text-decoration: none; }
    .plan-offer-btn:hover { filter: brightness(1.06); }
    .meter-ends { display: block; margin-top: .3rem; color: var(--muted); }
    /* ---------- Overview: credits card, month tiles, voice status ---------- */
    .usage-hero {
      display: grid;
      grid-template-columns: 1fr auto;
      gap: 1.5rem;
      align-items: center;
      padding: 1.4rem 1.5rem;
      margin-top: 1.2rem;
      border-radius: 20px;
      border: 1px solid color-mix(in oklab, var(--a, #6A45F2) 22%, var(--line));
      background: var(--surface);
    }
    .usage-hero-head { display: flex; align-items: center; gap: .7rem; }
    .usage-hero-coin { font-size: 2.3rem; }
    .usage-hero-label { display: block; font-size: .95rem; font-weight: 700; color: var(--text); }
    .usage-hero-plan { display: block; font-size: .86rem; color: var(--muted); }
    .usage-hero-value { display: flex; align-items: baseline; flex-wrap: wrap; gap: .55rem; margin: .9rem 0 .7rem; }
    .usage-hero-value strong { font-size: clamp(2rem, 4vw, 2.7rem); line-height: 1; font-weight: 800; letter-spacing: -.02em; font-variant-numeric: tabular-nums; color: var(--text); }
    .usage-hero-value span { color: var(--muted); font-size: 1rem; }
    .usage-hero .meter-track { height: 10px; }
    /* Repeats the big number, so it is kept for screen readers only. */
    .usage-hero-caption { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
    .usage-hero-chips { display: flex; flex-wrap: wrap; gap: .45rem; margin-top: .8rem; }
    .usage-hero-chips:empty { display: none; }
    .usage-chip {
      display: inline-flex; align-items: center; gap: .4rem;
      padding: .32rem .7rem; border-radius: 999px;
      background: color-mix(in oklab, var(--surface2) 70%, var(--surface));
      border: 1px solid color-mix(in oklab, var(--line) 80%, transparent);
      font-size: .88rem; color: var(--text);
    }
    .usage-chip svg { width: 14px; height: 14px; fill: none; stroke: var(--a, #6A45F2); stroke-width: 2; stroke-linecap: round; }
    button.usage-chip { font: inherit; font-size: .88rem; cursor: pointer; }
    .usage-chip[hidden] { display: none; }
    /* Where the credits went: the Usage page. */
    .usage-chip-link { color: var(--accent-text, var(--a)); font-weight: 700; text-decoration: none; transition: border-color .18s ease, background .18s ease; }
    .usage-chip-link:hover { border-color: color-mix(in oklab, var(--a) 45%, var(--line)); background: color-mix(in oklab, var(--a) 7%, var(--surface)); }
    html[dir="rtl"] .usage-chip-link svg { transform: scaleX(-1); }
    .usage-tiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .9rem; margin-top: .9rem; }
    .usage-tile {
      display: flex; flex-direction: column; gap: .45rem;
      padding: 1.05rem 1.15rem; border-radius: 16px;
      border: 1px solid color-mix(in oklab, var(--line) 85%, transparent);
      background: var(--surface);
    }
    .usage-tile-head { display: flex; align-items: center; gap: .55rem; }
    .usage-tile-head small { font-size: .92rem; font-weight: 600; color: var(--muted); }
    .usage-tile-icon {
      display: inline-grid; place-items: center; width: 30px; height: 30px; border-radius: 9px;
      background: color-mix(in oklab, var(--a, #6A45F2) 12%, var(--surface));
    }
    .usage-tile-icon svg { width: 16px; height: 16px; fill: none; stroke: var(--a, #6A45F2); stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
    .usage-tile-icon.gold { background: color-mix(in oklab, #8B6CFF 12%, var(--surface)); }
    .usage-tile-icon.gold .credit-icon { font-size: 1.05rem; }
    .usage-tile > b { font-size: 1.65rem; font-weight: 800; line-height: 1.1; font-variant-numeric: tabular-nums; color: var(--text); }
    .usage-tile .meter-track { height: 6px; }
    .usage-tile-foot { color: var(--muted); font-size: .87rem; line-height: 1.45; }
    .usage-health {
      display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .8rem;
      margin-top: .9rem; padding: .85rem 1.15rem; border-radius: 16px;
      border: 1px solid color-mix(in oklab, var(--line) 85%, transparent);
      background: color-mix(in oklab, var(--surface2) 40%, var(--surface));
    }
    .usage-health-title { font-size: .95rem; font-weight: 700; color: var(--text); }
    .usage-health-row { display: flex; flex-wrap: wrap; gap: 1.4rem; }
    .usage-health-item { display: inline-flex; align-items: center; gap: .45rem; }
    .usage-health-item small { color: var(--muted); font-size: .9rem; }
    .usage-health-item b { font-variant-numeric: tabular-nums; color: var(--text); }
    .usage-health .dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
    .usage-health .dot.processing { background: #f59e0b; box-shadow: 0 0 0 3px color-mix(in oklab, #f59e0b 22%, transparent); }
    .usage-health .dot.done { background: #22c55e; box-shadow: 0 0 0 3px color-mix(in oklab, #22c55e 22%, transparent); }
    .usage-health .dot.failed { background: #ef4444; box-shadow: 0 0 0 3px color-mix(in oklab, #ef4444 22%, transparent); }
    @media (max-width: 760px) {
      .usage-hero { grid-template-columns: 1fr; }
      .usage-tiles { grid-template-columns: 1fr; }
      .usage-health-row { flex-wrap: nowrap; gap: .9rem; }
      .usage-health-item { gap: .35rem; }
      .usage-health-item small { font-size: .84rem; }
    }
    /* Text box footer: characters, and the credits left that drop live as the text grows */
    .editor-counters { display: flex; align-items: center; flex-wrap: wrap; gap: 1rem; }
    .vs-editor-foot .char-counter {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: .35rem;
      min-width: 8.5rem;
      margin: 0;
      padding: 0;
    }
    .char-counter-text { font-size: .88rem; color: var(--muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
    .char-counter-text b { color: var(--text); font-weight: 700; font-size: 1rem; }
    .char-counter-sep { margin: 0 .2rem; opacity: .6; }
    .char-counter-track { height: 4px; border-radius: 999px; background: color-mix(in oklab, var(--line) 80%, transparent); overflow: hidden; }
    .char-counter-track span { display: block; height: 100%; width: 0; border-radius: inherit; background: linear-gradient(90deg, var(--a, #6A45F2), var(--b, #8B5CF6)); transition: width .2s ease, background .2s ease; }
    .char-counter.warning .char-counter-track span { background: var(--warning, #f59e0b); }
    .char-counter.danger .char-counter-track span { background: var(--danger, #ef4444); }
    .char-counter.danger .char-counter-text b { color: var(--danger, #ef4444); }
    .credit-live {
      display: inline-flex;
      align-items: center;
      gap: .6rem;
      padding: .45rem .95rem .45rem .55rem;
      border-radius: 14px;
      border: 1px solid color-mix(in oklab, #8B6CFF 30%, var(--line));
      background: color-mix(in oklab, #8B6CFF 6%, var(--surface));
      transition: border-color .2s ease, background .2s ease;
    }
    html[dir="rtl"] .credit-live { padding: .45rem .55rem .45rem .95rem; }
    .credit-live .credit-icon { font-size: 1.65rem; margin-block: -.15rem; }
    .credit-live-text { display: flex; flex-direction: column; line-height: 1.15; }
    .credit-live-label { font-size: .78rem; color: var(--muted); letter-spacing: .01em; }
    .credit-live-value { font-size: 1.12rem; font-weight: 800; color: var(--text); font-variant-numeric: tabular-nums; }
    @media (max-width: 560px) {
      .editor-counters { gap: .75rem; }
      .vs-editor-foot .char-counter, .credit-live { flex: 1 1 100%; }
    }
    .credit-live.is-spending { border-color: color-mix(in oklab, var(--a, #6A45F2) 40%, var(--line)); }
    .credit-live.is-short { border-color: color-mix(in oklab, var(--danger, #ef4444) 55%, var(--line)); background: color-mix(in oklab, var(--danger, #ef4444) 8%, var(--surface)); }
    .credit-live.is-short .credit-live-value { color: var(--danger, #ef4444); }
    /* Extra credits left (App\Services\Billing\ExtraCredits), or a transfer for them under review. */
    .credit-live-tag { align-self: center; padding: 3px 9px; border-radius: 999px; font-size: .74rem; font-weight: 600; white-space: nowrap; font-variant-numeric: tabular-nums; background: color-mix(in oklab, #3FCB8B 16%, var(--surface)); color: #3FCB8B; }
    html[data-theme="light"] .credit-live-tag { background: #E9F6EF; color: #12804F; }
    .credit-live-tag.is-pending { background: color-mix(in oklab, #F0B04A 18%, var(--surface)); color: #F0B04A; }
    html[data-theme="light"] .credit-live-tag.is-pending { background: #FFF4E0; color: #9A5B00; }
    .credit-live-tag[hidden] { display: none; }
    .credit-live-add { margin-inline-start: auto; align-self: center; min-height: 34px; padding: 0 .85rem; border: 1px solid var(--brand-accent, #7659FA); border-radius: 999px; background: var(--brand-accent, #7659FA); color: #fff; font: inherit; font-size: .82rem; font-weight: 700; white-space: nowrap; cursor: pointer; transition: background-color .15s ease; }
    .credit-live-add:hover { background: var(--brand-hover, #5B3DF5); }
    .credit-live-add:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 2px; }
    .credit-live-add[hidden] { display: none; }
    /* ── App frame: the menu and its help links stay in view; no website footer. ── */
    .dashboard-shell { padding-bottom: 3rem !important; }
    .dashboard-menu-inner { position: sticky; top: 5.5rem; z-index: 1; }
    .dashboard-layout > .app-switch.is-top { display: none; }
    /* The menu over the content beside it, so the Studio | Agents panel opens on top. */
    .dashboard-menu { z-index: 4; }
    @media (max-width: 980px) {
      .dashboard-menu .app-switch { max-width: 320px; }
    }
    .dashboard-menu-inner .dashboard-menu-list { position: static; }
    .dm-short { display: none; }
    .dashboard-menu-foot {
      display: flex;
      flex-direction: column;
      gap: .35rem;
      margin-top: 1.25rem;
      padding-top: 1rem;
      border-top: 1px solid var(--line);
    }
    .dashboard-help {
      display: flex;
      align-items: center;
      gap: .7rem;
      min-height: 40px;
      padding: .45rem .75rem;
      border-radius: 10px;
      color: var(--muted);
      font-size: .9rem;
      font-weight: 600;
      text-decoration: none;
    }
    .dashboard-help:hover { color: var(--text); background: var(--surface2); }
    .dashboard-help svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
    .dashboard-legal { display: flex; flex-wrap: wrap; gap: .25rem 1rem; padding: .2rem .75rem; }
    .dashboard-legal a { display: inline-flex; align-items: center; min-height: 24px; color: var(--muted); font-size: .8rem; text-decoration: none; }
    .dashboard-legal a:hover { color: var(--text); text-decoration: underline; }
    .dashboard-menu-link.active { color: var(--accent-text); }
    /* The menu's divider runs to the bottom of the window, however short the open section is. */
    @media (min-width: 981px) {
      .dashboard-layout { min-height: calc(100vh - 9.25rem); }
    }

    /* The gauge: how much of this month is used, as a ring beside the minutes left. */
    #commandCenterSection .usage-hero { grid-template-columns: auto minmax(0, 1fr) auto; gap: 1.6rem; }
    .usage-ring {
      --p: 0;
      position: relative;
      flex: none;
      width: 136px;
      height: 136px;
    }
    .usage-ring::before {
      content: "";
      position: absolute;
      inset: 17px;
      border-radius: 50%;
      background: radial-gradient(circle at 50% 35%, color-mix(in oklab, var(--a) 10%, var(--surface)), var(--surface) 70%);
      box-shadow: inset 0 0 0 1px color-mix(in oklab, var(--a) 10%, var(--line));
    }
    /* Visible overflow, so the arc's soft glow is never cut off at the square edge. */
    .usage-ring svg { position: relative; display: block; width: 100%; height: 100%; overflow: visible; transform: rotate(-90deg); }
    .usage-ring-track { fill: none; stroke: color-mix(in oklab, var(--a) 13%, var(--line)); stroke-width: 9; }
    .usage-ring-arc {
      fill: none;
      stroke: url(#usageRingGradient);
      stroke-width: 9;
      stroke-linecap: round;
      stroke-dasharray: calc(var(--p) * 1px) 200px;
      /* A rounded end draws a dot at 0%: nothing shows until something is used. */
      opacity: clamp(0, calc(var(--p) * 4), 1);
      filter: drop-shadow(0 2px 6px color-mix(in oklab, var(--a) 45%, transparent));
      transition: stroke-dasharray .7s cubic-bezier(.22, .61, .36, 1), stroke .3s ease;
    }
    .usage-ring.is-high .usage-ring-arc { stroke: #F59E0B; filter: none; }
    .usage-ring.is-low .usage-ring-arc { stroke: #EF4444; filter: none; }
    .usage-ring-inner {
      position: absolute;
      inset: 0;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      line-height: 1.1;
    }
    .usage-ring-inner b { font-size: 1.7rem; font-weight: 800; letter-spacing: -.02em; font-variant-numeric: tabular-nums; color: var(--text); }
    .usage-ring-inner span { margin-top: .15rem; font-size: .78rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
    html[dir="rtl"] .usage-ring-inner span { letter-spacing: 0; text-transform: none; font-size: .85rem; }
    /* Mixed with the text colour: darker on light, lighter on dark, readable on both. */
    .usage-ring.is-high .usage-ring-inner b { color: color-mix(in oklab, #F59E0B 62%, var(--text)); }
    .usage-ring.is-low .usage-ring-inner b { color: color-mix(in oklab, #EF4444 72%, var(--text)); }
    @media (prefers-reduced-motion: reduce) {
      .usage-ring-arc { transition: none; }
    }
    @media (max-width: 760px) {
      #commandCenterSection .usage-hero { grid-template-columns: auto minmax(0, 1fr); gap: 1.1rem 1.25rem; }
      #commandCenterSection .usage-hero-cta { grid-column: 1 / -1; }
      .usage-ring { width: 112px; height: 112px; }
      .usage-ring::before { inset: 14px; }
      .usage-ring-inner b { font-size: 1.4rem; }
    }
    .usage-bar, .usage-bar-note { display: none; }

    /* One meter: minutes left, the credits behind them, and a way back to the studio. */
    .usage-hero-head { display: flex; align-items: baseline; flex-wrap: wrap; gap: .25rem .6rem; }
    .usage-hero-label { display: inline; font-size: .95rem; }
    .usage-hero-plan {
      display: inline-flex;
      padding: .12rem .55rem;
      border-radius: 999px;
      background: color-mix(in oklab, var(--a) 10%, transparent);
      color: var(--accent-text);
      font-size: .78rem;
      font-weight: 700;
    }
    .usage-chip .credit-icon { font-size: 1.05rem; }
    .usage-chip b { font-variant-numeric: tabular-nums; }
    .usage-hero-cta {
      display: inline-flex;
      align-items: center;
      gap: .5rem;
      min-height: 46px;
      padding: 0 1.2rem;
      border-radius: var(--btn-radius);
      background: var(--brand-accent);
      color: #fff;
      font-weight: 700;
      font-size: .95rem;
      text-decoration: none;
      white-space: nowrap;
      transition: background-color .2s ease;
    }
    .usage-hero-cta:hover { background: var(--brand-hover); }
    .usage-hero-cta:focus-visible { outline: 2px solid var(--brand-accent); outline-offset: 3px; }
    .usage-hero-cta svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; }
    @media (max-width: 760px) {
      .usage-hero-cta { justify-self: stretch; justify-content: center; }
    }

    /* Phones: the overview reads top to bottom from the start edge, as the agents' call time does
       (css/agents.css). The minutes left lead, a bar shows the month used in place of the ring, the
       facts are rows with a name and a value, the month's three numbers share one card as rows, and
       the voices' states are three numbers side by side. No card inside a card. */
    @media (max-width: 640px) {
      #commandCenterSection .command-card { padding: 0; border: 0; border-radius: 0; background: none; box-shadow: none; backdrop-filter: none; -webkit-backdrop-filter: none; }
      #commandCenterSection .command-card > h1 { padding-top: .7rem; }
      #commandCenterSection .usage-hero { display: block; padding: 1.2rem 1.15rem 1.15rem; text-align: start; }
      #commandCenterSection .usage-ring { display: none; }
      #commandCenterSection .usage-hero-head { flex-direction: column; align-items: flex-start; gap: .5rem; }
      #commandCenterSection .usage-hero-label { font-size: .95rem; line-height: 1.5; }
      #commandCenterSection .usage-hero-value { justify-content: flex-start; gap: .55rem; margin: 1rem 0 0; }
      #commandCenterSection .usage-hero-value strong { font-size: 2.2rem; }
      #commandCenterSection .usage-hero-value span { font-size: .9rem; font-weight: 700; color: var(--text); }
      .usage-bar { display: block; height: 8px; margin-top: 1rem; border-radius: 999px; background: color-mix(in oklab, var(--a) 13%, var(--line)); overflow: hidden; }
      .usage-bar i { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #A28FFF, #5B3FE6); transition: width .5s ease; }
      html[dir="rtl"] .usage-bar i { background: linear-gradient(270deg, #A28FFF, #5B3FE6); }
      .usage-bar.is-high i { background: #F59E0B; }
      .usage-bar.is-low i { background: #EF4444; }
      .usage-bar-note { display: block; margin: .6rem 0 0; color: var(--muted); font-size: .8rem; line-height: 1.6; }
      .usage-bar-note b { color: var(--text); font-variant-numeric: tabular-nums; }
      #commandCenterSection .usage-hero-chips { display: block; margin: 1.1rem 0 .5rem; }
      #commandCenterSection .usage-chip { display: flex; width: 100%; min-height: 48px; gap: .6rem; padding: .55rem 0; border: 0; border-top: 1px solid color-mix(in oklab, var(--line) 80%, transparent); border-radius: 0;
        background: none; color: var(--muted); font-size: .88rem; line-height: 1.5; }
      #commandCenterSection .usage-chip[hidden] { display: none; }
      #commandCenterSection .usage-chip-t { display: contents; }
      #commandCenterSection .usage-chip-k { order: 1; }
      #commandCenterSection .usage-chip-k::first-letter { text-transform: uppercase; }
      #commandCenterSection .usage-chip-v { order: 2; margin-inline-start: auto; color: var(--text); font-weight: 700; text-align: end; font-variant-numeric: tabular-nums; }
      #commandCenterSection .usage-chip .credit-icon { order: 0; font-size: 1.05rem; }
      #commandCenterSection .usage-chip-link { color: var(--accent-text, var(--a)); font-weight: 700; }
      #commandCenterSection .usage-chip-link svg { width: 18px; height: 18px; margin-inline-start: auto; }
      #commandCenterSection .usage-hero-cta { display: flex; width: 100%; min-height: 44px; margin-top: .7rem; font-size: .95rem; }

      #commandCenterSection .usage-tiles { display: block; margin-top: .9rem; padding: .2rem 1.15rem; border-radius: 16px; border: 1px solid color-mix(in oklab, var(--line) 85%, transparent); background: var(--surface); }
      #commandCenterSection .usage-tile { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: .3rem .8rem; padding: .95rem 0; border: 0; border-radius: 0; background: none;
        border-bottom: 1px solid color-mix(in oklab, var(--line) 80%, transparent); }
      #commandCenterSection .usage-tile:last-child { border-bottom: 0; }
      #commandCenterSection .usage-tile-head small { font-size: .88rem; color: var(--text); }
      #commandCenterSection .usage-tile > b { font-size: 1.15rem; text-align: end; }
      #commandCenterSection .usage-tile .meter-track, #commandCenterSection .usage-tile-foot { grid-column: 1 / -1; }
      #commandCenterSection .usage-tile-foot { font-size: .8rem; }

      #commandCenterSection .usage-health { display: block; padding: 1rem 1.15rem 1.05rem; }
      #commandCenterSection .usage-health-title { display: block; font-size: 1rem; }
      #commandCenterSection .usage-health-row { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .6rem; margin-top: .8rem; }
      #commandCenterSection .usage-health-item { display: flex; flex-wrap: wrap; align-items: center; gap: .3rem .45rem; min-width: 0; }
      #commandCenterSection .usage-health-item b { order: -1; flex: 0 0 100%; font-size: 1.15rem; font-weight: 800; line-height: 1.1; }
      #commandCenterSection .usage-health-item small { flex: 1 1 0; min-width: 0; font-size: .8rem; line-height: 1.4; }
    }

    /* ── Studio ── */
    /* The voice's name: one slim line under the text, optional. */
    .vs-name-row {
      display: flex;
      align-items: center;
      gap: .75rem;
      padding: .6rem 1.2rem;
      border-top: 1px solid color-mix(in oklab, var(--line) 70%, transparent);
    }
    .vs-name-row label { flex: none; margin: 0; font-size: .85rem; font-weight: 600; color: var(--muted); white-space: nowrap; }
    #generateVoiceSection .vs-name-row input {
      flex: 1 1 auto;
      min-width: 0;
      width: auto;
      /* No fixed height: with one, Chrome cuts Arabic letters below the line and marks above it. */
      height: auto;
      min-height: 40px;
      margin: 0;
      padding: .15rem .8rem;
      border: 1px solid color-mix(in oklab, var(--line) 90%, transparent);
      border-radius: 10px;
      background: var(--surface);
      color: var(--text);
      font: inherit;
      font-size: .92rem;
      /* Tall enough that Arabic letters below the line and marks above it are not clipped. */
      line-height: 2;
      box-shadow: none;
    }
    #generateVoiceSection .vs-name-row input:focus { outline: none; border-color: var(--a); box-shadow: 0 0 0 3px color-mix(in oklab, var(--a) 18%, transparent); }
    @media (max-width: 420px) {
      .vs-name-row { flex-direction: column; align-items: stretch; gap: .4rem; }
      #generateVoiceSection .vs-name-row input { width: 100%; }
    }
    /* What the text will cost, before generating. */
    .char-counter-est { font-size: .78rem; color: var(--muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
    .char-counter-est:empty { display: none; }


    /* Before the first voice: one quiet line, not an empty box. */
    #generatedOutputPlaceholder.output-empty { min-height: 0; padding: .9rem 1.1rem; border-style: dashed; background: transparent; }
    #generatedOutputPlaceholder .output-placeholder { flex-direction: row; padding: 0; opacity: .85; }
    #generatedOutputPlaceholder .output-placeholder svg { width: 20px; height: 20px; }
    /* The ready voice: a player docked at the bottom of the screen while the studio is open. */
    #generatedAudioWrap.output-dock {
      position: sticky;
      bottom: 1rem;
      z-index: 40;
      min-height: 0;
      padding: .9rem 1.2rem 1rem;
      border-color: color-mix(in oklab, var(--a) 35%, var(--line));
      background: color-mix(in oklab, var(--surface) 94%, transparent);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      box-shadow: 0 18px 40px -18px rgba(15, 12, 40, .35);
    }
    /* One line, its parts centred on it: the thumbs have no text to sit on a baseline with. */
    .output-dock-head { display: flex; align-items: center; gap: .35rem .9rem; min-width: 0; margin-bottom: .5rem; }
    #generatedAudioWrap.output-dock .panel-title { flex: none; margin: 0; font-size: .8rem; color: var(--accent-text); }
    /* The line about the voice gives way first (cut with "…"), so the two thumbs after it always fit. */
    #generatedAudioWrap.output-dock .audio-meta { flex: 0 1000 auto; min-width: 0; margin: 0; overflow: hidden; font-size: .8rem; text-overflow: ellipsis; white-space: nowrap; }
    #generatedAudioWrap.output-dock .custom-audio-wrapper { margin: 0; padding: .45rem .8rem; }
    @media (max-width: 640px) {
      #generatedAudioWrap.output-dock { padding: .65rem .75rem .75rem; border-radius: 1rem; }
      .audio-meta-more { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    }

    /* Phones: the sections in a row of tabs held under the header, as on the agents page: the
       full names, the current one underlined, and the row slides sideways when they don't fit
       (faded at the edge where more wait). */
    @media (max-width: 640px) {
      .dashboard-menu,
      html[dir="rtl"] .dashboard-menu {
        position: sticky !important;
        top: 65px;
        z-index: 30;
        min-width: 0;
        margin: 0 !important;
        padding: 0 !important;
        border: 0;
        border-bottom: 1px solid var(--line);
        border-radius: 0;
        background: color-mix(in srgb, var(--bg) 92%, transparent);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        transform: none !important;
        opacity: 1 !important;
      }
      .dashboard-menu-inner { position: static; }
      .dashboard-menu .dashboard-menu-list {
        display: flex !important;
        flex-wrap: nowrap;
        gap: .15rem !important;
        padding: 0;
        overflow-x: auto;
        overscroll-behavior-x: contain;
        scrollbar-width: none;
        -webkit-overflow-scrolling: touch;
      }
      .dashboard-menu .dashboard-menu-list::-webkit-scrollbar { display: none; }
      .dashboard-menu .dashboard-menu-list.tabs-more-left { -webkit-mask-image: linear-gradient(to right, transparent, #000 44px); mask-image: linear-gradient(to right, transparent, #000 44px); }
      .dashboard-menu .dashboard-menu-list.tabs-more-right { -webkit-mask-image: linear-gradient(to left, transparent, #000 44px); mask-image: linear-gradient(to left, transparent, #000 44px); }
      .dashboard-menu .dashboard-menu-list.tabs-more-left.tabs-more-right { -webkit-mask-image: linear-gradient(to right, transparent, #000 44px, #000 calc(100% - 44px), transparent); mask-image: linear-gradient(to right, transparent, #000 44px, #000 calc(100% - 44px), transparent); }
      .dashboard-menu .dashboard-menu-link {
        position: relative;
        flex: 0 0 auto;
        flex-direction: row;
        align-items: center;
        min-width: 0;
        min-height: 50px;
        padding: .5rem .95rem;
        border: 0;
        border-radius: 0;
        background: none;
        color: var(--muted);
        font-size: .93rem;
        font-weight: 700;
        white-space: nowrap;
        transition: color .2s ease;
      }
      .dashboard-menu .dashboard-menu-link svg { display: none; }
      .dashboard-menu .dashboard-menu-link::after { content: ""; position: absolute; inset-inline: .7rem; bottom: 0; height: 2px; border-radius: 2px 2px 0 0; background: transparent; transition: background .2s ease; }
      .dashboard-menu .dashboard-menu-link.active::before { display: none; }
      .dashboard-menu .dashboard-menu-link:hover { background: none; color: var(--text); }
      .dashboard-menu .dashboard-menu-link.active { background: none; color: var(--text); }
      .dashboard-menu .dashboard-menu-link.active::after { background: var(--a); }
      .dashboard-menu .dashboard-menu-link:focus-visible { outline: 3px solid color-mix(in oklab, var(--a) 35%, transparent); outline-offset: -3px; border-radius: 10px; }
      .dashboard-menu .dm-label { display: inline; min-width: 0; overflow: visible; overflow-wrap: normal; }
      .dashboard-menu .dm-short { display: none; }
      .dashboard-menu-foot { display: none; }
      .dashboard-menu .app-switch { display: none; }
      .dashboard-layout > .app-switch.is-top { display: block; width: 100%; margin: 0; }
      /* One section at a time: it starts right under the row of tabs (and is scrolled to below it). */
      .dashboard-panel, #commandCenterSection { margin-top: 0 !important; }
      [data-dashboard-section] { scroll-margin-top: calc(65px + 51px + .75rem); }
    }
    @media (max-width: 640px) and (prefers-reduced-motion: reduce) {
      .dashboard-menu .dashboard-menu-link, .dashboard-menu .dashboard-menu-link::after { transition: none; }
    }
  </style>
  {{-- Phones: one type scale for the whole studio. Last, so it wins where another sheet sets a size. --}}
  <link rel="stylesheet" href="{{ asset('css/studio-phone.css') }}?v={{ filemtime(public_path('css/studio-phone.css')) }}">
  @if($demoAgent ?? null)
    <link rel="stylesheet" href="{{ asset('css/agents-phone.css') }}?v={{ filemtime(public_path('css/agents-phone.css')) }}">
  @endif
</head>
<body>
  @php
    $planNameBySlug = static function (?string $slug, ?string $fallback = null): string {
      return match ((string) $slug) {
        'free' => __('ui.pricing.plan_name_free'),
        'starter' => __('ui.pricing.plan_name_starter'),
        'creator' => __('ui.pricing.plan_name_creator'),
        'pro' => __('ui.pricing.plan_name_pro'),
        'studio_max' => __('ui.pricing.plan_name_studio_max'),
        'business' => __('ui.pricing.plan_name_business'),
        default => (string) ($fallback ?: '-'),
      };
    };
    $statusLabelByKey = static function (?string $status): string {
      return match (strtolower((string) $status)) {
        'queued' => __('ui.dashboard.status_queued'),
        'processing' => __('ui.dashboard.status_processing'),
        'done' => __('ui.dashboard.status_done'),
        'failed' => __('ui.dashboard.status_failed'),
        default => strtoupper((string) $status),
      };
    };
    $languageLabelByCode = static function (?string $code): string {
      return match ((string) $code) {
        'ar' => __('ui.dashboard.arabic'),
        'en' => __('ui.dashboard.english'),
        default => \App\Support\SpeechLanguages::isValid($code) ? \App\Support\SpeechLanguages::name($code, app()->getLocale() === 'ar') : (string) ($code ?: '-'),
      };
    };
    $processingPriorityLabel = static function (?string $value): string {
      return strtolower((string) $value) === 'high'
        ? __('ui.dashboard.priority_high')
        : __('ui.dashboard.priority_standard');
    };
    $cleanSpeakerLabel = static function (?string $value): string {
      return ltrim(trim((string) $value), '+');
    };
    $formatTierLabel = static function (?string $label): string {
      $text = trim((string) $label);
      if ($text !== '' && preg_match('/[A-Za-z0-9+]/', $text) && !preg_match('/[\x{0600}-\x{06FF}]/u', $text)) {
        return "\u{2066}{$text}\u{2069}";
      }
      return $text;
    };
    $activePlanDisplayName = $activePlan
      ? ($activePlan->getLocalizedName(app()->getLocale()) ?: $planNameBySlug($activePlan->slug, $activePlan->name))
      : __('ui.dashboard.free_plan');
    $packMode = ($usageSnapshot['mode'] ?? 'monthly') === 'pack';
    $packEndsOn = !empty($usageSnapshot['pack_expires_at'])
      ? \Illuminate\Support\Carbon::parse($usageSnapshot['pack_expires_at'])->locale(app()->getLocale())->translatedFormat('j F Y')
      : null;
    $speakerDisplayLabel = static function (?string $voiceName) use ($voiceNameMap, $cleanSpeakerLabel): string {
      $entry = $voiceNameMap[$voiceName] ?? null;
      if (! $entry) return $cleanSpeakerLabel(__('ui.dashboard.default_speaker'));
      $label = app()->getLocale() === 'ar'
        ? ($entry['label_ar'] ?? $entry['label'] ?? __('ui.dashboard.default_speaker'))
        : ($entry['label'] ?? __('ui.dashboard.default_speaker'));
      return $cleanSpeakerLabel($label);
    };
  @endphp
  @include('components.header')

  <!-- Background Orbs -->
  <div class="bg-orb a"></div>
  <div class="bg-orb b"></div>

  <main class="main-content dashboard-shell" style="max-width: 1880px; padding: 2rem clamp(.75rem, 1.8vw, 1.75rem); margin: 0 auto; min-height: 80vh;">
    <div class="dashboard-layout">
      @php
        // Members with credits or free characters open straight into the studio; without any, on the
        // overview, where the plans to choose from are (in the phone apps, which show none, in the studio).
        $dashboardStartSection = empty($demoInvite) && ! (($freeMember ?? false) && \App\Support\InApp\InApp::hidesPlans())
          && (!empty($packOffer) || (!empty($usageSnapshot['no_free_chars']) && (int) ($usageSnapshot['plan_chars'] ?? 0) <= 0))
          ? 'commandCenterSection'
          : 'generateVoiceSection';
      @endphp
      @php $appSwitch = \App\Support\Agents\AgentAccess::openTo(auth()->user()); @endphp
      {{-- Phones: Studio | Agents at the top of the page (the menu is the row of tabs under it). --}}
      @if($appSwitch)
        <x-app-switch current="studio" class="is-top" />
      @endif
      <aside class="reveal dashboard-menu">
        <div class="dashboard-menu-inner">
        {{-- Studio | Agents, at the top of the menu. --}}
        @if($appSwitch)
          <x-app-switch current="studio" class="is-side" />
        @endif
        <nav class="dashboard-menu-list" aria-label="{{ __('ui.dashboard.menu_panel') }}">
          <a class="dashboard-menu-link {{ $dashboardStartSection === 'generateVoiceSection' ? 'active' : '' }}" href="#generateVoiceSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 10v4M8 7v10M12 4v16M16 7v10M20 10v4"/></svg>
            <span class="dm-label">{{ __('ui.dashboard.generate_new_voice') }}</span>
            <span class="dm-short">{{ __('ui.dashboard.tab_create') }}</span>
          </a>
          @if($dubStudio ?? null)
          <a class="dashboard-menu-link" href="#dubVideoSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="13" height="12" rx="2.5"/><path d="M16 10.5l5-3v9l-5-3"/></svg>
            <span class="dm-label">{{ __('ui.dub.nav') }}</span>
            <span class="dm-short">{{ __('ui.dub.nav_short') }}</span>
          </a>
          @endif
          @if($transcribe ?? null)
          <a class="dashboard-menu-link" href="#transcribeSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10v4M6.5 7v10M10 9v6"/><path d="M14 8h7M14 12h7M14 16h5"/></svg>
            <span class="dm-label">{{ __('transcribe.page.nav') }}</span>
            <span class="dm-short">{{ __('transcribe.page.nav_short') }}</span>
          </a>
          @endif
          @if($voiceDesign ?? null)
          <a class="dashboard-menu-link" href="#voiceDesignSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5l1.7 4.6 4.8 1.7-4.8 1.7L12 16.1l-1.7-4.6-4.8-1.7 4.8-1.7z"/><path d="M18.5 15.5l.7 1.8 1.8.7-1.8.7-.7 1.8-.7-1.8-1.8-.7 1.8-.7z"/></svg>
            <span class="dm-label">{{ __('voice_design.nav') }}</span>
            <span class="dm-short">{{ __('voice_design.nav_short') }}</span>
          </a>
          @endif
          @if(($voiceCloningVisible ?? false) || ($voiceCloningUpgrade ?? false))
          <a class="dashboard-menu-link" href="#voiceCloningSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.8 20a6.4 6.4 0 0 1 12.4 0M17.5 9.5a3 3 0 0 1 0 5M20 7a6.5 6.5 0 0 1 0 10"/></svg>
            <span class="dm-label">{{ __('ui.nav.voice_cloning') }}</span>
            <span class="dm-short">{{ __('ui.dashboard.tab_cloning') }}</span>
          </a>
          @endif
          @if($demoAgent ?? null)
          <a class="dashboard-menu-link" href="#voiceAgentSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4.5h3.2l1.5 4-2 1.5a11 11 0 0 0 5.3 5.3l1.5-2 4 1.5V18a2 2 0 0 1-2.2 2A15.8 15.8 0 0 1 3 6.7A2 2 0 0 1 5 4.5z"/><path d="M15 4.5a5 5 0 0 1 4.5 4.5"/></svg>
            <span class="dm-label">{{ __('agents.demo.tab') }}</span>
            <span class="dm-short">{{ __('agents.demo.tab') }}</span>
          </a>
          @endif
          {{-- What was made, after the ways to make it. --}}
          <a class="dashboard-menu-link" href="#recentVoicesSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3.5 12a8.5 8.5 0 1 0 2.6-6.1M3.5 4v4.5H8"/><path d="M12 7.8V12l3 2"/></svg>
            <span class="dm-label">{{ __('ui.dashboard.recent_voices') }}</span>
            <span class="dm-short">{{ __('ui.dashboard.tab_history') }}</span>
          </a>
          <a class="dashboard-menu-link {{ $dashboardStartSection === 'commandCenterSection' ? 'active' : '' }}" href="#commandCenterSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="3.5" width="7" height="7" rx="1.6"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.6"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.6"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.6"/></svg>
            <span class="dm-label">{{ __('ui.dashboard.command_center') }}</span>
            <span class="dm-short">{{ __('ui.dashboard.tab_overview') }}</span>
          </a>
          <a class="dashboard-menu-link" href="#planDefaultsSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5.5" width="18" height="13" rx="2.2"/><path d="M3 10h18M7 14.5h4"/></svg>
            <span class="dm-label">{{ __('ui.dashboard.plan_and_defaults') }}</span>
            <span class="dm-short">{{ __('ui.dashboard.tab_plan') }}</span>
          </a>
          @if(!empty($developerApi))
          <a class="dashboard-menu-link" href="#developerApiSection" data-dashboard-nav>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 9l-4 3 4 3M16 9l4 3-4 3M14 5l-4 14"/></svg>
            <span class="dm-label">{{ __('developers.dashboard.menu') }}</span>
            <span class="dm-short">{{ __('developers.dashboard.menu_short') }}</span>
          </a>
          @endif
        </nav>
        {{-- Help and the legal pages, here instead of a website footer. --}}
        <div class="dashboard-menu-foot">
          <a class="dashboard-help" href="{{ route('contact') }}">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 0 1 4.8.9c0 1.7-2.4 2.2-2.4 3.6M12 17h.01"/></svg>
            {{ __('ui.dashboard.help_link') }}
          </a>
          <div class="dashboard-legal">
            <a href="{{ route('developers') }}">{{ __('developers.footer_link') }}</a>
            <a href="{{ route('legal.privacy') }}">{{ __('ui.footer.privacy') }}</a>
            <a href="{{ route('legal.terms') }}">{{ __('ui.footer.terms') }}</a>
          </div>
        </div>
        </div>
      </aside>

      <div class="dashboard-content">
        {{-- What the member is told as the page opens, above whichever section it opens on. --}}
        @if(session('ok') || session('error') || $errors->any() || !empty($verifyEmail) || session('verify_email_notice'))
          <div class="dashboard-messages">
            @if(session('ok'))<div class="note">{{ session('ok') }}</div>@endif
            @if(session('error'))<div class="error">{{ session('error') }}</div>@endif
            @if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
            {{-- Everything free waits for a confirmed email: what to do, with a button for a new link. --}}
            @include('components.verify-email-notice', ['verifyEmail' => $verifyEmail ?? null, 'verifyEmailTitle' => empty($demoInvite) ? __('ui.verify_email.studio_notice_title') : __('ui.demo_invite.confirm_title'), 'verifyEmailPlain' => empty($demoInvite) && (int) ($usageSnapshot['remaining_chars'] ?? 0) < \App\Support\Credits::PER_SECOND])
          </div>
        @endif
    <section id="commandCenterSection" class="dashboard-panel {{ $dashboardStartSection === 'commandCenterSection' ? 'active' : '' }}" data-dashboard-section>
      <div class="hero-grid">
        <article class="page-card reveal command-card">
          <h1>
            <span class="grad-text">{{ __('ui.dashboard.command_center') }}</span>
            {{-- With no credits this month and no way to any here, there is no month to speak of. --}}
            @php $inAppNoCredits = \App\Support\InApp\InApp::hidesPlans() && empty($demoInvite) && (int) ($usageSnapshot['remaining_chars'] ?? 0) < \App\Support\Credits::PER_SECOND; @endphp
            @php $freeAllUsed = $inAppNoCredits && ($freeMember ?? false) && ! empty($usageSnapshot['no_free_chars']); @endphp
            @unless($freeAllUsed)
              <span style="display:block; font-size:1rem; color:var(--muted); margin-top:.3rem; font-weight:500; letter-spacing:0;">{{ __('ui.dashboard.command_center_subtitle') }}</span>
            @endunless
          </h1>

          {{-- Inside the Listen app nothing is offered for sale: a member out of credits, with no free characters left either, is told so, and that is all. --}}
          @if($freeAllUsed)
            <x-free-note id="inAppNoCredits" :title="__('ui.demo_invite.used_up')" :text="__('ui.demo_invite.used_up_next')" />
          @elseif($inAppNoCredits)
            <div class="note" id="inAppNoCredits">{{ \App\Support\InApp\InApp::noCreditsLine(auth()->id()) }}</div>
          @endif
          {{-- Free characters are left: the way to use them comes before the plans. --}}
          @if(!empty($demoInvite))
            <x-demo-invite :invite="$demoInvite" />
          @endif
          @if(!empty($packOffer) && ! \App\Support\InApp\InApp::hidesPlans())
            @php
              $offer = $packOffer;
              // With ":count" where the credits left go: the page fills it in again after each voice.
              $offerBody = match (true) {
                $offer['state'] === 'has_pack' => __('ui.pack.offer_has_pack_body', ['date' => $packEndsOn]),
                ! empty($demoInvite) => __('ui.demo_invite.plans_body'),
                $offer['state'] === 'no_chars' => __('ui.pack.offer_no_chars_body_plans'),
                \App\Support\FreeAllowance::freePlanGivesMonthlyChars() => __('ui.pack.offer_free_chars_body_plans'),
                default => __('ui.pack.offer_gift_left_body'),
              };
            @endphp
            <section class="plan-offer plan-offer--{{ $offer['state'] }}" id="packOffer">
              <div class="plan-offer-head">
                <h2>{{ $offer['state'] === 'has_pack' ? __('ui.pack.offer_has_pack_title') : __('ui.pack.offer_choose_title') }}</h2>
                <p @if($offer['state'] === 'has_pack') data-credits-pack="{{ $offerBody }}" @elseif(str_contains($offerBody, ':count')) data-credits-line="{{ $offerBody }}" @endif>{{ str_replace(':count', number_format((int) $usageSnapshot['remaining_chars']), $offerBody) }}</p>
              </div>
              <div class="plan-offer-grid">
                @foreach($offer['options'] as $option)
                  <article class="plan-offer-card {{ $loop->first || $option['featured'] ? 'is-highlighted' : '' }}">
                    <h3>{{ $option['name'] }}</h3>
                    @if($option['description'] !== '')
                      <p class="plan-offer-desc">{{ $option['description'] }}</p>
                    @endif
                    <div class="plan-offer-price">
                      <strong dir="ltr">{{ $option['price'] }}</strong>
                      <span>{{ $option['period'] }}</span>
                    </div>
                    <div class="plan-offer-quota">{{ $option['headline'] }}</div>
                    <ul class="plan-offer-lines">
                      @foreach($option['lines'] as $line)
                        <li><span>{{ $line['label'] }}</span><b>{{ $line['value'] }}</b></li>
                      @endforeach
                    </ul>
                    <a class="plan-offer-btn" href="{{ $option['url'] }}">{{ $option['cta'] }}</a>
                  </article>
                @endforeach
              </div>
              <div class="plan-offer-more">
                <a class="plan-offer-all" href="{{ route('pricing') }}">{{ __('ui.pack.offer_see_all') }} <span aria-hidden="true">{{ app()->getLocale() === 'ar' ? '←' : '→' }}</span></a>
              </div>
            </section>
          @endif

          @php
            $freeNoChars = !empty($usageSnapshot['no_free_chars']) && (int) ($usageSnapshot['plan_chars'] ?? 0) <= 0;
            $remainingChars = (int) ($usageSnapshot['remaining_chars'] ?? max(0, (int) $planChars - (int) $usage->total_chars));
            $remainingRequests = $requestsUnlimited
              ? null
              : max(0, (int) $planRequests - (int) $usage->total_requests);
          @endphp

          @php
            $creditsUsedPercent = (int) ($usageSnapshot['chars_percent'] ?? $usageCharsPercent);
            $minutesLimit = (int) ($usageSnapshot['minutes_limit'] ?? 0);
            $minutesUsed = ((int) ($usageSnapshot['seconds_used'] ?? 0)) / 60;
          @endphp

          @php
            $minutesLeft = \App\Support\Credits::minutesFor($remainingChars);
            $minutesTotal = \App\Support\Credits::minutesFor((int) $planChars);
            // Gift credits on a plan that gives none each month: told in credits, as a gift is often under a minute ("0 of 1 minutes").
            $inCredits = ! $packMode && ($minutesTotal < 1 || ! empty($usageSnapshot['no_free_chars']));
          @endphp
          @php
            $ringPercent = max(0, min(100, (int) $creditsUsedPercent));
            // The ring turns amber when most of the month is used, and red when almost none is left.
            $ringState = $ringPercent >= 95 ? 'is-low' : ($ringPercent >= 80 ? 'is-high' : '');
          @endphp
          {{-- One gauge: how much of this month is used, beside the minutes and credits left. --}}
          <div class="usage-hero" @if($freeNoChars) style="display:none" @endif>
            <div class="usage-ring {{ $ringState }}" id="usageCreditsRing" style="--p: {{ $ringPercent }}" role="img" aria-label="{{ __('ui.dashboard.credits_used_percent', ['percent' => $ringPercent]) }}">
              <svg viewBox="0 0 120 120" aria-hidden="true">
                <defs>
                  <linearGradient id="usageRingGradient" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stop-color="#A28FFF"/>
                    <stop offset="1" stop-color="#5B3FE6"/>
                  </linearGradient>
                </defs>
                <circle class="usage-ring-track" cx="60" cy="60" r="52"/>
                <circle class="usage-ring-arc" cx="60" cy="60" r="52" pathLength="100"/>
              </svg>
              <div class="usage-ring-inner">
                <b id="usageCreditsPercent">{{ $ringPercent }}%</b>
                <span>{{ __('ui.dashboard.used_short') }}</span>
              </div>
            </div>
            <div class="usage-hero-main">
              <div class="usage-hero-head">
                <span class="usage-hero-label">{{ $packMode ? __('ui.pack.meter_label') : __('ui.dashboard.'.($inCredits ? 'credits_left_label' : 'minutes_left_label')) }}</span>
                @unless($packMode)
                  <span class="usage-hero-plan">{{ $activePlanDisplayName }}</span>
                @endunless
              </div>
              <div class="usage-hero-value">
                @if($inCredits)
                  <strong id="usageCreditsLeft">{{ number_format($remainingChars) }}</strong>
                  <span>{{ __('ui.dashboard.credits_left_of', ['total' => number_format((int) $planChars)]) }}</span>
                @else
                  <strong id="usageMinutesLeft">{{ number_format($minutesLeft) }}</strong>
                  <span id="usageMinutesTotal">{{ __('ui.dashboard.minutes_left_of', ['total' => number_format($minutesTotal)]) }}</span>
                @endif
              </div>
              {{-- Phones: the month used as a bar under the number, in place of the ring. --}}
              <div class="usage-bar {{ $ringState }}" id="usageBar" aria-hidden="true"><i style="width: {{ $ringPercent }}%"></i></div>
              <p class="usage-bar-note" aria-hidden="true"><b id="usageBarPercent">{{ $ringPercent }}%</b> {{ __('ui.dashboard.used_short') }}</p>
              <small class="usage-hero-caption" id="usageCharsText">{{ __('ui.dashboard.chars_remaining_of_total', ['remaining' => number_format($remainingChars), 'total' => number_format($planChars)]) }}</small>
              <div class="usage-hero-chips">
                @unless($inCredits)
                <span class="usage-chip" title="{{ __('ui.pricing.credits_hint') }}"><x-credit-icon /><span class="usage-chip-t"><b class="usage-chip-v" id="usageCreditsLeft">{{ number_format($remainingChars) }}</b> <span class="usage-chip-k">{{ __('ui.dashboard.credits_left_suffix') }}</span></span></span>
                @endunless
                @php $creditUse ??= \App\Support\CreditUsage::for(auth()->user()); @endphp
                {{-- Nothing used yet: it waits without its link, and comes with the first voice. --}}
                <a class="usage-chip usage-chip-link" @if(\App\Support\CreditUsage::hasUse($creditUse)) href="#usage-breakdown" @else hidden @endif data-usage-jump>{{ __('usage.where') }}<svg viewBox="0 0 24 24" aria-hidden="true" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"/></svg></a>
                @if ($packMode && $packEndsOn)
                  <span class="usage-chip">{!! str_replace('@@', '<span class="usage-chip-v">'.e($packEndsOn).'</span>', e(__('ui.pack.meter_ends', ['date' => '@@']))) !!}</span>
                @endif
                @if (($giftChars ?? 0) > 0)
                  <span class="usage-chip gift-chars-note" data-gift-chars="{{ (int) $giftChars }}">🎁 {{ __('ui.dashboard.gift_chars_note', ['count' => number_format((int) $giftChars)]) }}</span>
                @endif
                @php $usageExtraLeft = (int) ($usageSnapshot['extra_chars'] ?? 0); @endphp
                <span class="usage-chip" id="usageExtraChip" title="{{ __('ui.extra_credits.usage_note') }}" @if($usageExtraLeft <= 0) hidden @endif><span class="usage-chip-t"><b class="usage-chip-v" id="usageExtraLeft">{{ number_format($usageExtraLeft) }}</b> <span class="usage-chip-k">{{ __('ui.extra_credits.left') }}</span></span></span>
                @if(! $packMode && ($canBuyExtraCredits ?? false))
                  <button type="button" class="usage-chip usage-chip-link" data-extra-credits-open><svg viewBox="0 0 24 24" aria-hidden="true" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>{{ __('ui.extra_credits.open') }}</button>
                @endif
              </div>
            </div>
            <a class="usage-hero-cta" href="#generateVoiceSection" data-dashboard-go="generateVoiceSection">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 10v4M8 7v10M12 4v16M16 7v10M20 10v4"/></svg>
              {{ __('ui.dashboard.generate_new_voice') }}
            </a>
          </div>

          {{-- This month at a glance --}}
          <div class="usage-tiles" @if(!empty($usageSnapshot['no_free_chars'])) style="display:none" @endif>
            <div class="usage-tile">
              <div class="usage-tile-head">
                <span class="usage-tile-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h3l2-6 4 12 2-6h5"/></svg></span>
                <small>{{ __('ui.dashboard.requests_usage') }}</small>
              </div>
              <b id="kpiRequests">{{ number_format($usage->total_requests) }}</b>
              @unless($requestsUnlimited)
                <div class="meter-track"><div class="meter-fill requests" id="usageRequestsMeter" style="width:{{ max(0, 100 - $usageRequestsPercent) }}%"></div></div>
              @endunless
              <small class="usage-tile-foot" id="usageRequestsText">
                @if ($requestsUnlimited)
                  {{ __('ui.dashboard.used_requests_of_unlimited', ['used' => number_format($usage->total_requests)]) }}
                @else
                  {{ __('ui.dashboard.requests_remaining_of_total', ['remaining' => number_format($remainingRequests), 'total' => number_format($planRequests)]) }}
                @endif
              </small>
              @if((int) ($usageSnapshot['daily_requests_limit'] ?? 0) > 0)
                <small class="usage-tile-foot" id="usageTodayText">{{ __('ui.pack.today_requests', ['used' => number_format((int) $usageSnapshot['daily_requests_used']), 'limit' => number_format((int) $usageSnapshot['daily_requests_limit'])]) }}</small>
              @endif
            </div>
            <div class="usage-tile" @if($freeNoChars) style="display:none" @endif>
              <div class="usage-tile-head">
                <span class="usage-tile-icon gold"><x-credit-icon /></span>
                <small>{{ __('ui.dashboard.credits_used_month') }}</small>
              </div>
              <b id="kpiChars">{{ number_format((int) ($usageSnapshot['total_chars'] ?? $usage->total_chars)) }}</b>
              <small class="usage-tile-foot">{{ __('ui.pricing.credits_hint') }}</small>
            </div>
            <div class="usage-tile">
              <div class="usage-tile-head">
                <span class="usage-tile-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg></span>
                <small>{{ __('ui.dashboard.total_jobs') }}</small>
              </div>
              <b id="kpiTotal">{{ number_format($stats['total']) }}</b>
              <small class="usage-tile-foot">{{ __('ui.dashboard.total_jobs_hint') }}</small>
            </div>
          </div>

          {{-- Voices being made, done and failed --}}
          <div class="usage-health" @if($freeNoChars) style="display:none" @endif>
            <span class="usage-health-title">{{ __('ui.dashboard.system_health') }}</span>
            <div class="usage-health-row">
              <div class="usage-health-item"><i class="dot processing" aria-hidden="true"></i><small>{{ __('ui.dashboard.processing') }}</small><b id="statProcessing">{{ $stats['processing'] }}</b></div>
              <div class="usage-health-item"><i class="dot done" aria-hidden="true"></i><small>{{ __('ui.dashboard.done') }}</small><b id="statDone">{{ $stats['done'] }}</b></div>
              <div class="usage-health-item"><i class="dot failed" aria-hidden="true"></i><small>{{ __('ui.dashboard.failed') }}</small><b id="statFailed">{{ $stats['failed'] }}</b></div>
            </div>
          </div>

        </article>
        {{-- Where the credits went this period: studio audio, agent calls and the rest (the same credits). --}}
        @php $usageBox = \App\Support\CreditUsage::box(auth()->user(), $creditUse ?? null); @endphp
        <div class="us-place" data-usage-box><x-usage.breakdown :usage="$usageBox['usage']" :agents-open="$usageBox['agentsOpen']" :per-minute="$usageBox['perMinute']" /></div>
        <x-usage.opener />
      </div>
    </section>

    @php
      // No credits and nothing free left. On the website the studio's one button leads to the plans; in the
      // apps, where nothing is sold, a member on the free plan is told so and has no button that only refuses.
      $freeUsedUp = ($planShowcase ?? false) && empty($demoInvite) && ($freeMember ?? false);
      $choosePlan = ($planShowcase ?? false) && empty($demoInvite) && ! \App\Support\InApp\InApp::hidesPlans();
      $noVoiceNow = $choosePlan || $freeUsedUp;
      // Free voices are heard where they are made and not listed: History says so, with the way to the plans.
      $freeHistory = ($freeMember ?? false) && (!empty($demoInvite) || $noVoiceNow);
      $noJobsYet = $freeHistory ? __('ui.demo_invite.history_empty') : __('ui.dashboard.no_jobs_yet');
    @endphp
    <section id="generateVoiceSection" class="dashboard-panel {{ $dashboardStartSection === 'generateVoiceSection' ? 'active' : '' }}" data-dashboard-section>
      <article class="page-card reveal queue-card" id="queueCardSection">
        <h1><span class="grad-text">{{ __('ui.dashboard.generate_new_voice') }}</span></h1>
        @if(!empty($demoInvite))
          <x-demo-invite :invite="$demoInvite" :here="true" />
        @elseif(($planShowcase ?? false) && ! $noVoiceNow)
          <div class="plan-showcase-note">
            <p>{{ \App\Support\InApp\InApp::noCreditsLine(auth()->id()) }}</p>
          </div>
        @endif
        @php
          $prefillValue = fn (string $key, mixed $default = null) => old($key, data_get($reusePreset ?? [], $key, $default));
          $prefillTranslate = (string) old('translate', data_get($reusePreset ?? [], 'translate') ? '1' : '0');
          $prefillDialogue = (string) old('is_dialogue', data_get($reusePreset ?? [], 'is_dialogue') ? '1' : '0');
          // "Keep my words exactly": from the voice being reused; otherwise the page remembers the member's last choice.
          $prefillKeepWords = filter_var(old(\App\Support\KeepWords::KEY, data_get($reusePreset ?? [], \App\Support\KeepWords::KEY, false)), FILTER_VALIDATE_BOOLEAN);
          // The studio starts in the page's language (English on the English site),
          // unless a reused voice or a form sent back says otherwise.
          $startLanguage = (string) $prefillValue('target_language', app()->getLocale() === 'ar' ? 'ar' : 'en');
        @endphp
        @if($reusePreset && empty($handOver))
          <div class="note">{{ __('ui.dashboard.reusing_settings_notice', ['number' => $reusePreset['display_number'] ?? $reusePreset['job_id']]) }}@if($reusePreset['plan_left_out'] ?? false) {{ __('ui.dashboard.reusing_settings_plan_note') }}@endif</div>
        @endif

        <form id="voiceForm" method="POST" action="{{ route('dashboard.queue') }}" class="vs-layout">
          @csrf
          <div class="vs-main">
            {{-- One column (tablets and phones): the voice library sits below, so say which voice is chosen here. --}}
            <button type="button" class="vs-voice-jump" id="voiceJump" hidden>
              <span class="vs-voice-jump-face" id="voiceJumpFace" aria-hidden="true"></span>
              <span class="vs-voice-jump-text">
                <small>{{ __('ui.dashboard.voice_jump_label') }}</small>
                <strong id="voiceJumpName"></strong>
              </span>
              <span class="vs-voice-jump-change">{{ __('ui.dashboard.voice_jump_change') }}</span>
            </button>

            <div class="vs-editor-card">
              <x-voice-studio.setbar :lock="$featureLocks['studio'] ?? null" :styles="$studioPerformanceStyles ?? []" :emotions="$studioEmotions ?? []">
                <div>
                  <label class="vs-field-label" for="target_language">{{ __('ui.dashboard.voice_language') }}</label>
                  <select name="target_language" id="target_language">
                    <option value="ar" {{ $startLanguage === 'ar' ? 'selected' : '' }}>{{ __('ui.dashboard.arabic') }}</option>
                    <option value="en" {{ $startLanguage === 'en' ? 'selected' : '' }}>{{ __('ui.dashboard.english') }}</option>
                  </select>
                </div>
              </x-voice-studio.setbar>
              @if($featureLocks['studio']['quiet'] ?? false)
                <x-voice-studio.plan-line :url="$featureLocks['studio']['url']" :higher="$featureLocks['studio']['higher']" />
              @endif
              <p class="vs-lang-note" id="languageNote" role="status" data-pattern="{{ __('ui.dashboard.language_follows_text', ['translate' => __('ui.dashboard.translate_before_speaking')]) }}" data-pattern-few="{{ __('ui.dashboard.language_follows_few_words', ['translate' => __('ui.dashboard.translate_before_speaking')]) }}" hidden></p>
              {{-- "Keep my words exactly" (components/voice-studio/keep-words): under the dialect. --}}
              @unless($featureLocks['studio'] ?? null)
                <x-voice-studio.keep-words :checked="$prefillKeepWords" />
              @endunless
              <div class="tag-editor" id="tagEditor" data-vs-editor>
                <div class="tag-editor-backdrop" id="tagEditorBackdrop" data-vs-backdrop aria-hidden="true" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'auto' }}"></div>
                <textarea name="content" id="contentTextarea" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'auto' }}" rows="8" required placeholder="{{ __('ui.dashboard.paste_text') }}" aria-label="{{ __('ui.dashboard.text_box_label') }}">{{ $prefillValue('content') }}</textarea>
              </div>
              @if(($freeMember ?? false) && ! $noVoiceNow)
                <x-voice-studio.samples :texts="\App\Support\SampleTexts::for($planTier)" />
              @endif
              {{-- Left empty, the history names the voice from its first words. A free voice is not listed there, so it needs none. --}}
              <div class="vs-name-row" @if(!empty($demoInvite)) style="display:none" @endif>
                <label for="voiceTitle">{{ __('ui.dashboard.title_optional') }}</label>
                <input name="title" id="voiceTitle" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'auto' }}" value="{{ $prefillValue('title') }}" placeholder="{{ __('ui.dashboard.notification_summary') }}" maxlength="255" />
              </div>
              <div class="vs-editor-foot">
            <div class="editor-counters">
              <div class="char-counter {{ empty($demoInvite) ? '' : 'is-free' }}" id="charCounter" @if($noVoiceNow) hidden @endif>
                <div class="char-counter-text"><b id="charCount">0</b><span class="char-counter-sep">/</span><span id="charLimit">{{ number_format($maxCharsPerRequest) }}</span> <span class="char-counter-unit">{{ empty($demoInvite) ? __('ui.dashboard.characters') : __('ui.demo_invite.unit') }}</span>@if(!empty($demoInvite))<span class="char-counter-over" id="freeOver" dir="ltr" hidden></span>@endif</div>
                <div class="char-counter-track" aria-hidden="true"><span id="charCounterFill"></span></div>
                <span class="char-counter-est" id="audioEstimate" aria-live="polite"></span>
              </div>
              {{-- No credits, but free characters: the counter above counts those, and "0 credits" would only confuse. --}}
              @if(empty($demoInvite) && ! $noVoiceNow)
              <div class="credit-live" id="creditLive" data-remaining="{{ (int) ($usageSnapshot['remaining_chars'] ?? 0) }}" title="{{ __('ui.pricing.credits_hint') }}" aria-live="polite">
                <x-credit-icon />
                <div class="credit-live-text">
                  <span class="credit-live-label" id="creditLiveLabel">{{ __('ui.dashboard.credits_left_label') }}</span>
                  <strong class="credit-live-value" id="creditLiveValue">{{ number_format((int) ($usageSnapshot['remaining_chars'] ?? 0)) }}</strong>
                </div>
                @php
                  $extraLeft = (int) ($usageSnapshot['extra_chars'] ?? 0);
                  $extraPending = $extraLeft <= 0 && \App\Services\Billing\ExtraCredits::ready()
                    && \App\Models\ManualPaymentRequest::query()->extraCredits()->where('user_id', auth()->id())->where('status', \App\Models\ManualPaymentRequest::STATUS_PENDING)->exists();
                @endphp
                <span class="credit-live-tag" id="creditExtraTag" @if($extraLeft <= 0) hidden @endif>{{ __('ui.extra_credits.extra_tag', ['count' => number_format($extraLeft)]) }}</span>
                <span class="credit-live-tag is-pending" id="creditPendingTag" @unless($extraPending) hidden @endunless>{{ __('ui.extra_credits.pending_tag') }}</span>
                {{-- Out of credits, or not enough for this text: the way to add more is beside the balance.
                     Never a popup by itself; the dialog opens when the member asks for it or for a voice. --}}
                @if($canBuyExtraCredits ?? false)
                  <button type="button" class="credit-live-add" id="creditAddBtn" data-extra-credits-open @if((int) ($usageSnapshot['remaining_chars'] ?? 0) > 0 || $extraPending) hidden @endif>{{ __('ui.extra_credits.open') }}</button>
                @endif
              </div>
              @endif
            </div>
                {{-- The notices of a member on the free characters. The ways to the plans are the website's; in the
                     apps the words stand alone (lang/*/in_app.php), with the Android app's own "Upgrade" once all is used. --}}
                @php $sellsHere = ! \App\Support\InApp\InApp::hidesPlans(); @endphp
                {{-- Gift credits waited for the free characters to be used: they come next, or make the text that is too
                     long to be free (App\Support\StudioHandOver). --}}
                @php
                  $creditsWait = ! empty($demoInvite) ? (int) ($usageSnapshot['remaining_chars'] ?? 0) : 0;
                  $creditsWait = $creditsWait >= \App\Support\Credits::PER_SECOND ? $creditsWait : 0;
                @endphp
                @if($creditsWait)
                  <x-free-note id="freeOrCredits" :title="__('ui.demo_invite.too_long')" :text="__('ui.demo_invite.used_up_credits', ['count' => number_format($creditsWait)])" hidden>
                    <button type="button" class="free-note-go is-main" data-use-credits>{{ __('ui.demo_invite.use_credits') }}</button>
                  </x-free-note>
                @endif
                @if(!empty($demoInvite))
                  <x-free-note id="freeTooLong" icon="cut" :title="__('ui.demo_invite.too_long')" :text="__('ui.demo_invite.too_long_text')" hidden>
                    @if($sellsHere)<a class="free-note-go" href="{{ route('pricing') }}">{{ __('ui.demo_invite.too_long_plans') }}</a>@endif
                  </x-free-note>
                @endif
                @if(!empty($demoInvite) || $noVoiceNow)
                  @php $saysUsedUp = $freeUsedUp || ! $noVoiceNow; @endphp
                  <x-free-note id="freeUsedUp" :title="$saysUsedUp ? __('ui.demo_invite.used_up') : null" :text="$creditsWait ? __('ui.demo_invite.used_up_credits', ['count' => number_format($creditsWait)]) : ($saysUsedUp ? __('ui.demo_invite.used_up_next') : __('ui.pack.showcase_note'))" :hidden="! $noVoiceNow">
                    @if($creditsWait)
                      <button type="button" class="free-note-go is-main" id="useCreditsBtn" data-use-credits>{{ __('ui.demo_invite.use_credits') }}</button>
                    @elseif($sellsHere)
                      <a class="free-note-go is-main" id="choosePlanBtn" href="{{ route('pricing') }}">{{ __('ui.demo_invite.choose_plan') }}</a>
                    @elseif(\App\Support\InApp\InApp::offersUpgradeOnWeb())
                      <a class="free-note-go is-main" href="{{ route('app.upgrade', ['plan' => $upgradePlanSlug ?? 'starter']) }}" data-app-upgrade data-no-prefetch>{{ __('app.plan.upgrade') }}</a>
                    @endif
                  </x-free-note>
                @endif
                <button class="dashboard-generate-btn" id="generateBtn" type="submit" @if($noVoiceNow) hidden @endif>
            <span>
              <svg viewBox="0 0 24 24"><polygon points="5 3 19 12 5 21 5 3"/></svg>
              {{ empty($demoInvite) ? __('ui.dashboard.generate_voice_now') : __('ui.demo_invite.generate_button') }}
            </span>
          </button>
              </div>
            </div>
            <div id="formMessage" role="status" @if(!empty($demoInvite)) class="is-free" @endif>
              @if(!empty($handOver) && ! $noVoiceNow)
                {{-- Opened again for the free characters, or for the credits: why, and that all is as it was. --}}
                @php
                  $handedTo = $demoInvite ? 'free' : 'credits';
                  $handedNote = __('ui.demo_invite.to_'.$handedTo.'_text').(($reusePreset['plan_left_out'] ?? false) ? ' '.__($demoInvite ? 'ui.demo_invite.to_free_voice' : 'ui.dashboard.reusing_settings_plan_note') : '');
                @endphp
                <x-free-note id="handOverNote" :title="__('ui.demo_invite.to_'.$handedTo)" :text="$handedNote" style="margin: .75rem 0" />
              @endif
            </div>
          </div>

          <aside class="vs-side">
            {{-- The «النطق» panel's words, or null while it is off for this member: read once, for the panel and for the line under a finished voice. --}}
            @php $studioPronunciations = \App\Support\Pronunciations::panel(auth()->id()); @endphp
            <x-voice-studio.panel :tags-lock="$featureLocks['studio'] ?? null" :pronunciations="$studioPronunciations">
              @if(($quietLocks = collect($featureLocks)->where('quiet', true))->isNotEmpty())
                <x-voice-studio.plan-line class="is-card" :url="$quietLocks->first()['url']" :higher="$quietLocks->contains('higher', true)" />
              @endif
              @if(\App\Support\AudioEffects::available())
                <x-voice-studio.locked :lock="$featureLocks['effects'] ?? null">
                  <div class="vs-field vs-effect-field">
                    <x-voice-studio.choice-field name="audio_effect" :label="__('ui.dashboard.audio_effect')" :options="\App\Support\AudioEffects::options()" :default-label="__('ui.dashboard.audio_effect_none')" :selected="$prefillValue('audio_effect')" />
                  </div>
                </x-voice-studio.locked>
              @endif
              <x-voice-studio.locked :lock="$featureLocks['dialogue'] ?? null" class="vs-locked-card">
                <x-voice-studio.dialogue :on="$prefillDialogue === '1' && ! ($featureLocks['dialogue'] ?? null)" :preset="$reusePreset ?? []" />
              </x-voice-studio.locked>
              <x-voice-studio.locked :lock="$featureLocks['studio'] ?? null">
                <x-voice-studio.speed-pitch :speed="$prefillValue('speed', '1.0')" :pitch="$prefillValue('pitch', '0')" />
              </x-voice-studio.locked>
              <div class="s-card vs-field">
                <label class="compact-toggle-row" for="translateToggle">
                  <div class="txt">
                    <div class="t-title">🌐 {{ __('ui.dashboard.translate_before_speaking') }}</div>
                    <div class="t-desc" id="translateHint">{{ __('ui.dashboard.translate_enabled_hint') }}</div>
                  </div>
                  <div class="toggle-switch" aria-label="{{ __('ui.dashboard.translate_before_speaking') }}">
                    <input type="checkbox" id="translateToggle" {{ $prefillTranslate === '1' ? 'checked' : '' }}>
                    <span class="toggle-slider"></span>
                  </div>
                </label>
                <input type="hidden" name="translate" id="translateSelect" value="{{ $prefillTranslate }}">
              </div>
            </x-voice-studio.panel>
          </aside>
        </form>

        {{-- Once a voice is ready its player stays at the bottom of the screen while you work. --}}
        <div class="s-card output-panel output-dock" id="generatedAudioWrap" style="display:none;" role="region" aria-label="{{ __('ui.dashboard.output_title') }}">
          <div class="output-dock-head">
            <div class="panel-title">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>
              {{ __('ui.dashboard.output_title') }}
            </div>
            <div class="audio-meta" id="generatedAudioMeta" role="status"></div>
            <div class="rt-slot" id="generatedAudioRating"></div>
            @if(!empty($demoInvite))
              {{-- "Share": a link anyone can open to hear this voice (public/js/voice-share.js). A plan's voices have it in History. --}}
              <button type="button" class="demo-share" id="freeShare" hidden aria-label="{{ __('ui.share.title') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7 8l5-5 5 5M5 13v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6"/></svg>
                <span>{{ __('ui.share.menu') }}</span>
              </button>
            @endif
          </div>
          <audio id="generatedPreviewAudio" controls preload="none" @if(!empty($demoInvite) && ! $sellsHere) data-download-disabled="1" @endif></audio>
          @if(!empty($demoInvite) && $sellsHere)
            {{-- A free voice has just been made: the plan offer running now, if any (App\Support\DemoOffer). --}}
            {{-- The offer itself stands out in the line (<b>): the texts are ours, the offer's words are escaped. --}}
            @php $offerText = fn (string $html) => new \Illuminate\Support\HtmlString($html); @endphp
            @if(!empty($demoOffer))
              <x-free-note id="freeOffer" icon="tag" class="is-dock" :title="__('ui.demo.offer_title')" :text="$offerText(__('ui.demo.offer_text', ['offer' => '<b>'.e($demoOffer['offer']).'</b>']).($demoOffer['ends'] ? ' '.e(__('ui.demo.offer_ends', ['date' => $demoOffer['ends']])) : ''))" hidden>
                <a class="free-note-go is-main" href="{{ $demoOffer['url'] }}">{{ __('ui.demo.offer_button') }}</a>
              </x-free-note>
            @endif
            {{-- Downloading needs a plan: pressing it says so here, in the offer's place. --}}
            <x-free-note id="freeDownload" icon="download" class="is-dock" tabindex="-1" data-replaces="freeOffer" :title="__('ui.demo.download_title')" :text="empty($demoOffer) ? __('ui.demo.download_text') : $offerText(__('ui.demo.download_text_offer', ['offer' => e($demoOffer['offer'])]))" hidden>
              <a class="free-note-go is-main" href="{{ \App\Support\DemoOffer::checkoutUrl($upgradePlanSlug ?? 'starter') }}">{{ __('ui.demo.download_button') }}</a>
            </x-free-note>
          @endif
          {{-- A word said wrong? Opens the «النطق» panel on the text. Only while the panel is on for this member; the studio script shows it. --}}
          @if($studioPronunciations)
            <button type="button" class="vs-pron-fix" data-vs-pron-fix hidden>{{ __('ui.dashboard.pron.fix') }}</button>
          @endif
        </div>

        <div class="s-card output-panel output-empty reveal show" id="generatedOutputPlaceholder">
          <div class="output-placeholder">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>
            {{ __('ui.dashboard.instant_preview') }}
          </div>
        </div>
      </article>
    </section>

    {{-- Dub a video: its own section, with what each dub took from the plan. --}}
    @if($voiceDesign ?? null)
      <x-voice-design.dashboard-section :studio="$voiceDesign" />
    @endif

    @if($dubStudio ?? null)
      <x-dub.dashboard-section :dub="$dubStudio" :account="$dubAccount" />
    @endif

    {{-- Speech to text, with this month's minutes and every transcript. --}}
    @if($transcribe ?? null)
      <x-transcribe.dashboard-section :account="$transcribe" />
    @endif

    {{-- On the free plan: a live call with a sample business's agent. --}}
    @if($demoAgent ?? null)
      <x-agents.sample-call :call="$demoAgent" />
    @endif

    <section id="planDefaultsSection" class="dashboard-panel" data-dashboard-section>
      <article class="page-card reveal sidebar-info plan-card">
        <h1><span class="grad-text">{{ __('ui.dashboard.plan_and_defaults') }}</span></h1>

        @php
          $onPaidPlan = (int) ($activePlan?->price_cents ?? 0) > 0 && !$packMode;
          $charsValue = match (true) {
            $packMode => __('ui.pack.meter_text', ['remaining' => number_format((int) $usageSnapshot['remaining_chars']), 'total' => number_format((int) $usageSnapshot['plan_chars'])]),
            default => number_format((int) $planChars).' '.__('ui.pricing.characters_per_month'),
          };
        @endphp
        <div class="info-list">
          <div class="info-row"><span class="info-label">{{ __('ui.dashboard.current_plan') }}</span><span class="info-value"><span class="status done">{{ $activePlanDisplayName }}</span></span></div>
          @if(!empty($demoInvite))
            <div class="info-row"><span class="info-label">{{ __('ui.demo_invite.left') }}</span><span class="info-value" dir="ltr" data-free-left>{{ number_format($demoInvite['left']) }}</span></div>
          @elseif(($freeMember ?? false) && ! $packMode && ! empty($usageSnapshot['no_free_chars']))
            {{-- Nothing comes each month: the gift credits that are left, or no free characters. --}}
            @php $giftLeft = (int) ($usageSnapshot['remaining_chars'] ?? 0); @endphp
            @if($giftLeft >= \App\Support\Credits::PER_SECOND)
              <div class="info-row"><span class="info-label">{{ __('ui.dashboard.credits_left_label') }}</span><span class="info-value" dir="ltr" data-credits-line=":count">{{ number_format($giftLeft) }}</span></div>
            @else
              <div class="info-row"><span class="info-label">{{ __('ui.demo_invite.left') }}</span><span class="info-value" dir="ltr">0</span></div>
            @endif
          @else
            <div class="info-row"><span class="info-label">{{ __('ui.pack.chars_label') }}</span><span class="info-value" @if($packMode) data-credits-pack="{{ __('ui.pack.meter_text') }}" data-pack-total="{{ (int) $usageSnapshot['plan_chars'] }}" @endif>{{ $charsValue }}</span></div>
          @endif
          @if(($freeCharsLeft ?? 0) > 0)
            <div class="info-row"><span class="info-label">{{ __('ui.demo_invite.left') }}</span><span class="info-value" dir="ltr" data-free-left>{{ number_format($freeCharsLeft) }}</span></div>
          @endif
          @if($packMode && $packEndsOn)
            <div class="info-row"><span class="info-label">{{ __('ui.pack.ends_label') }}</span><span class="info-value">{{ $packEndsOn }}</span></div>
          @endif
          @foreach($planLines as $line)
            <div class="info-row"><span class="info-label">{{ $line['label'] }}</span><span class="info-value">{{ $line['value'] }}</span></div>
          @endforeach
        </div>

        <div class="info-list">
          <div class="info-row"><span class="info-label">{{ __('ui.dashboard.arabic_default') }}</span><span class="info-value">{{ app()->getLocale() === 'ar' ? (($voiceNameMap[$defaultVoiceAr] ?? [])['label_ar'] ?? ($voiceNameMap[$defaultVoiceAr] ?? [])['label'] ?? __('ui.dashboard.default')) : (($voiceNameMap[$defaultVoiceAr] ?? [])['label'] ?? __('ui.dashboard.default')) }}</span></div>
          <div class="info-row"><span class="info-label">{{ __('ui.dashboard.english_default') }}</span><span class="info-value">{{ app()->getLocale() === 'ar' ? (($voiceNameMap[$defaultVoiceEn] ?? [])['label_ar'] ?? ($voiceNameMap[$defaultVoiceEn] ?? [])['label'] ?? __('ui.dashboard.default')) : (($voiceNameMap[$defaultVoiceEn] ?? [])['label'] ?? __('ui.dashboard.default')) }}</span></div>
        </div>

        {{-- The browser extension is for computers: its key is not shown inside the phone app. --}}
        @unless(\App\Support\InApp\InApp::hidesPlans())
        <div class="info-list">
          <div class="info-row">
            <span class="info-label">{{ __('ui.dashboard.extension_api_key') }}</span>
            <span class="info-value">
              @if($extensionApiState['has_api_key'])
                <span dir="ltr" id="extensionKeyValue">{{ $extensionApiState['masked_key'] }}</span>
              @else
                {{ __('ui.dashboard.extension_key_not_created') }}
              @endif
            </span>
          </div>
          <div class="info-row">
            <span class="info-label">{{ __('ui.dashboard.extension_key_created') }}</span>
            <span class="info-value">
              {{ $extensionApiState['has_api_key'] ? ($extensionApiState['api_key_created_human'] ?? __('ui.dashboard.just_now')) : '-' }}
            </span>
          </div>
          @if($extensionApiState['has_api_key'])
            {{-- Only the key's last characters are kept, so it can be copied only on the extension page, right after it is made. --}}
            <p class="mini-message key-copy-hint">{{ __('ui.dashboard.extension_key_copy_hint', ['button' => __('ui.dashboard.manage_extension_key')]) }}</p>
          @endif
        </div>

        @endunless
        @inapp
          <div class="sidebar-actions">
            <a class="btn btn-primary" href="{{ route('app.plan') }}" data-in-app-plan>{{ __('app.plan.title') }}</a>
          </div>
        @else
        <div class="sidebar-actions">
          {{-- Off a paid plan both would open the same page. --}}
          @if($onPaidPlan)
            <a class="btn" href="{{ route('pricing') }}">{{ __('ui.dashboard.pricing_and_plans') }}</a>
          @endif
          <a class="btn btn-primary" href="{{ $onPaidPlan ? route('billing.page') : route('pricing') }}">{{ $onPaidPlan ? __('ui.dashboard.upgrade_plan') : __('ui.pack.offer_choose_title') }}</a>
        </div>
        <div class="sidebar-actions" style="margin-top: .6rem;">
          @if($onPaidPlan)
            <a class="btn" href="{{ route('manage-subscription.page') }}">{{ __('ui.dashboard.manage_subscription') }}</a>
          @endif
          <a class="btn" href="{{ route('browsers-extension.page') }}#api-management">
            {{ __('ui.dashboard.manage_extension_key') }}
          </a>
        </div>
        @endinapp
      </article>
    </section>

    @if(!empty($developerApi))
      @include('developers._dashboard-section')
    @endif

    <section id="recentVoicesSection" class="dashboard-panel" data-dashboard-section>
      <div class="page-card table-card reveal jobs-shell">
        <div class="table-header">
          <h1><span class="grad-text">{{ __('ui.dashboard.recent_voices') }}</span></h1>
          <span class="jobs-count" id="jobsCount"></span>
        </div>
        {{-- What happened in the history (a delete that failed), where the member is, and read out. --}}
        <div id="jobsMessage" aria-live="polite"></div>
        {{-- A search over the voices listed: their words, who speaks them and their language. --}}
        <div class="hx-tools" id="hxTools" @if($jobs->isEmpty()) hidden @endif>
          <div class="hx-search" role="search">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input type="search" id="hxSearch" autocomplete="off" spellcheck="false" enterkeyhint="search" dir="auto" placeholder="{{ __('ui.dashboard.history_search') }}" aria-label="{{ __('ui.dashboard.history_search') }}" aria-controls="jobsTableBody">
            <button type="button" class="hx-search-x" id="hxSearchClear" hidden aria-label="{{ __('ui.dashboard.history_clear_search') }}" title="{{ __('ui.dashboard.history_clear_search') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
          </div>
        </div>
        {{-- One row per voice, the newest first, under the day it was made: its number, a play button, its
             words, who speaks it, its language, length and time, the thumbs, download and ⋯. The row that
             plays opens the studio's own player under its words. The page draws ten at a time
             (renderJobsPage); the rows here are what it starts from, the first ten whole and the rest as
             their data only, so a long history stays light. --}}
        @if($freeHistory && ! \App\Support\InApp\InApp::hidesPlans())
          <div class="hx-plans" id="historyPlans" @if($jobs->isNotEmpty()) hidden @endif>
            <x-plan-invite :title="__('ui.demo_invite.history_empty')" :text="__('ui.demo_invite.history_plans')" :url="route('pricing')">
              <svg viewBox="0 0 24 24"><path d="M3.5 12a8.5 8.5 0 1 0 2.6-6.1L3.5 8.4M3.500 4v4.400h4.400M12 7.500V12l3 2"/></svg>
            </x-plan-invite>
          </div>
        @endif
        <ul class="hx-list" id="jobsTableBody">
              @forelse($jobs as $job)
                @php
                  $hxWhole = $loop->index < 10;
                  $hxTranslated = $job->translate && $job->source_language && $job->source_language !== $job->target_language;
                  $hxTitle = $job->textItem?->title ?: \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $job->input_text)), 110, '…');
                  $hxSpeaker = $job->dialogueNames() ?? $speakerDisplayLabel($job->voice_name);
                  $hxLanguage = ($hxTranslated ? $languageLabelByCode($job->source_language).' → ' : '').$languageLabelByCode($job->target_language);
                  $hxSeconds = (int) round((float) ($job->duration_seconds ?? 0));
                  $hxLength = $hxSeconds > 0 ? intdiv($hxSeconds, 60).':'.str_pad((string) ($hxSeconds % 60), 2, '0', STR_PAD_LEFT) : '';
                  $hxTime = $job->created_at?->format('H:i') ?? '';
                  $hxCanReuse = $job->hasReusableSettings();
                @endphp
                <li class="hx-card" data-job-id="{{ $job->id }}" @unless($hxWhole) hidden @endunless data-job-data="{{ json_encode([
                  'id' => $job->id,
                  'row_key' => 'audio:'.$job->id,
                  'display_number' => $job->displayNumber(),
                  'title' => $job->textItem?->title,
                  'text_excerpt' => \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $job->input_text)), 42, ''),
                  'text_preview' => \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $job->input_text)), 110, '…'),
                  'status' => $job->status,
                  'source_language' => $job->source_language,
                  'target_language' => $job->target_language,
                  'voice_label' => $hxSpeaker,
                  'voice_tier' => \App\Support\VoiceTier::label((string) ($job->voice_tier ?: \App\Support\VoiceTier::STANDARD)),
                  'translate' => $job->translate,
                  'duration_seconds' => $job->duration_seconds,
                  'audio_url' => $job->audio_path ? \App\Support\AudioUrl::fromPath($job->audio_path) : null,
                  'error_message' => \App\Support\GenerationMessage::forDisplay($job->error_message),
                  'created_human' => $job->created_at?->diffForHumans(),
                  'created_at_ts' => $job->created_at?->getTimestamp(),
                  'can_reuse_settings' => $hxCanReuse,
                  'reuse_url' => $hxCanReuse ? route('dashboard', ['reuse' => $job->displayNumber()]).'#generateVoiceSection' : null,
                  'is_demo_history' => false,
                  'rating' => $jobRatings[$job->id] ?? null,
                ]) }}">
                  @if($hxWhole)
                  <span class="hx-num">#{{ $job->displayNumber() }}</span>
                    @if($job->audio_path)
                  <button type="button" class="hx-play" data-hx-play aria-label="{{ __('ui.dashboard.history_play') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l10.5-6.5z"/></svg></button>
                    @elseif($job->status === 'failed')
                  <span class="hx-play is-failed" aria-hidden="true">!</span>
                    @else
                  <span class="hx-play is-making" aria-hidden="true"><span class="hx-spin"></span></span>
                    @endif
                  <div class="hx-main">
                    <h2 class="hx-title" dir="auto">{{ $hxTitle !== '' ? $hxTitle : __('ui.dashboard.preview') }}</h2>
                    <p class="hx-meta"><span>{{ $hxSpeaker }}</span><span class="hx-m-lang"> · {{ $hxLanguage }}</span>@if($hxLength !== '') · <bdi dir="ltr">{{ $hxLength }}</bdi>@endif · <bdi dir="ltr">{{ $hxTime }}</bdi></p>
                    @if(! $job->audio_path && $job->status === 'failed')
                    <p class="hx-state is-failed" dir="auto">{{ \App\Support\GenerationMessage::forDisplay($job->error_message) ?: __('ui.dashboard.generation_failed') }}</p>
                    @elseif(! $job->audio_path)
                    <p class="hx-state is-making">{{ __('ui.dashboard.history_making') }}</p>
                    @endif
                  </div>
                  <span class="hx-c hx-who">{{ $hxSpeaker }}</span>
                  <span class="hx-c">{{ $hxLanguage }}</span>
                  <span class="hx-c"><bdi dir="ltr">{{ $hxLength }}</bdi></span>
                  <span class="hx-c"><bdi dir="ltr">{{ $hxTime }}</bdi></span>
                    @if($job->audio_path)
                  <div class="hx-rating" data-rating-slot></div>
                  <span class="hx-download" data-hx-download></span>
                  <button type="button" class="hx-ic hx-more" data-hx-more aria-haspopup="menu" aria-expanded="false" aria-label="{{ __('ui.dashboard.history_more') }}" title="{{ __('ui.dashboard.history_more') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg></button>
                  <div class="hx-open">
                    <div class="hx-open-in">
                  <div class="hx-player">
                      <audio
                        controls
                        preload="none"
                        src="{{ \App\Support\AudioUrl::fromPath($job->audio_path) }}"
                        data-download-language="{{ $job->target_language }}"
                        data-download-text="{{ \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $job->input_text)), 42, '') }}"
                        data-download-speaker="{{ $hxSpeaker }}"
                        data-download-quality="{{ \App\Support\VoiceTier::label((string) ($job->voice_tier ?: \App\Support\VoiceTier::STANDARD)) }}"
                      ></audio>
                  </div>
                      <div class="hx-rating hx-rating-open" data-rating-slot></div>
                    </div>
                  </div>
                    @else
                      @if($job->status === 'failed')
                  <div class="hx-rc">
                        @if($hxCanReuse)
                    <a class="job-reuse-btn hx-retry" href="{{ route('dashboard', ['reuse' => $job->displayNumber()]) }}#generateVoiceSection" title="{{ __('ui.dashboard.history_try_again') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 0 1 13.7-5.7L20 8.5M20 4v4.500h-4.500M20 12a8 8 0 0 1-13.7 5.7L4 15.500M4 20v-4.500h4.500"/></svg><span>{{ __('ui.dashboard.history_try_again') }}</span></a>
                        @endif
                  </div>
                  <button type="button" class="hx-ic hx-is-delete job-delete-btn" data-action="delete-job" data-job-source="audio" data-job-id="{{ $job->id }}" aria-label="{{ __('ui.dashboard.delete') }}" title="{{ __('ui.dashboard.delete') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg></button>
                      @endif
                    @endif
                  @endif
                </li>
              @empty
                <li id="jobsEmptyRow" class="hx-empty">{{ $noJobsYet }}</li>
              @endforelse
        </ul>
        <div class="pagination" id="jobsPagination"></div>
        {{-- The newest 500 voices are listed; older ones come a page at a time. --}}
        <div class="pagination jobs-older" id="jobsOlder" @if(! ($olderJobsBefore ?? null)) hidden @endif>
          <button type="button" class="pagination-btn" id="jobsOlderBtn">{{ __('ui.dashboard.show_older_voices') }}</button>
        </div>
      </div>
    </section>

    @if(($voiceCloningVisible ?? false) || ($voiceCloningUpgrade ?? false))
    @php
      $vcStudioOpen = ($voiceCloningPlanEnabled ?? false)
          && ($voiceCloningEnabledGlobally ?? false)
          && ($voiceCloningMaxVoices ?? 0) > 0;
      $vcCanCreate = $vcStudioOpen && ($voiceCloningCount ?? 0) < ($voiceCloningMaxVoices ?? 0);
      $vcAtLimit = $vcStudioOpen
          && ($voiceCloningCount ?? 0) > 0
          && ($voiceCloningCount ?? 0) >= ($voiceCloningMaxVoices ?? 0);
    @endphp
    <section id="voiceCloningSection" class="dashboard-panel" data-dashboard-section>
      <article class="page-card reveal vc-shell">
        <header class="vc-intro">
          <div class="vc-intro-text">
            <h1><span class="grad-text">{{ __('ui.voice_cloning.page_title') }}</span></h1>
            <p>{{ __('ui.voice_cloning.page_subtitle') }}</p>
            @if($vcStudioOpen)
            <p class="vc-count-note" id="vcDeletedNote" aria-live="polite" @if(($voiceCloningDeletedNote ?? '') === '') hidden @endif>{{ $voiceCloningDeletedNote ?? '' }}</p>
            @endif
          </div>
          @if($vcStudioOpen)
          <div class="vc-meta">
            <x-quota-meter class="vc-count" :left="$voiceCloningMaxVoices - $voiceCloningCount" :max="$voiceCloningMaxVoices"
              :value="__('ui.voice_cloning.voices_left')" :caption="__('ui.voice_cloning.voices_left_caption')" />
          </div>
          @endif
        </header>

        @if($voiceCloningUpgrade ?? false)
          {{-- What it does is said above: here only that it needs a plan, and the way to the plans. --}}
          <x-plan-invite class="vc-plans" :title="__('ui.voice_cloning.upgrade_title')" :url="route(($freeMember ?? false) ? 'pricing' : 'billing.page')" strong>
            <svg viewBox="0 0 24 24"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.5 11.5a6.500 6.500 0 0 0 13 0M12 18v3M9 21h6"/></svg>
          </x-plan-invite>
        @else
        <div id="vcAlerts"></div>

        @if(!($voiceCloningEnabledGlobally ?? false))
          <section class="vc-disabled-banner">
            <p>{{ __('ui.voice_cloning.feature_disabled') }}</p>
          </section>
        @else
          @if(!($voiceCloningPlanEnabled ?? false))
            <section class="vc-disabled-banner">
              <p>{{ __('ui.voice_cloning.plan_disabled') }}</p>
            </section>
          @endif


          @if($vcStudioOpen)
            {{-- The studio: the form beside a stage whose orb listens while either recorder records. --}}
            <section class="vc-create-panel" id="vcCreatePanel" @if(! $vcCanCreate) style="display:none" @endif>
              <div class="vc-form-card">
                <h2 id="vcCreateTitle">{{ __('ui.voice_cloning.create_title') }}</h2>

                <div class="vc-reconsent-banner" id="vcReconsentBanner" hidden>
                  <div>
                    <strong id="vcReconsentTitle"></strong>
                    <p>{{ __('ui.voice_cloning.replace_consent_hint') }}</p>
                  </div>
                  <button type="button" class="btn btn-ghost" id="vcReconsentCancel">{{ __('ui.voice_cloning.cancel') }}</button>
                </div>


                <div class="vc-steps" role="tablist">
                  <button type="button" class="vc-step active" id="vcStepSample" data-vc-step="1">
                    <span class="vc-step-index">1</span>
                    <span>{{ __('ui.voice_cloning.step_sample') }}</span>
                  </button>
                  <button type="button" class="vc-step" id="vcStepConsent" data-vc-step="2">
                    <span class="vc-step-index">2</span>
                    <span>{{ __('ui.voice_cloning.step_consent') }}</span>
                  </button>
                </div>

                <form id="vcCreateForm" enctype="multipart/form-data" novalidate>
                  @csrf
                  <input type="hidden" name="source_type" id="vcSourceType" value="upload">
                  <input type="hidden" name="audio_duration" id="vcAudioDuration" value="0">
                  <input type="hidden" name="consent_duration" id="vcConsentDuration" value="0">

                  <div class="vc-step-panel" data-vc-step-panel="1">
                    <div class="vc-field-grid">
                      <div class="vc-form-group">
                        <label for="vcName">{{ __('ui.voice_cloning.voice_name_label') }}</label>
                        <input type="text" id="vcName" name="name" minlength="2" maxlength="50" placeholder="{{ __('ui.voice_cloning.voice_name_placeholder') }}">
                      </div>
                      <div class="vc-form-group">
                        <label id="vcLanguageLabel">{{ __('ui.voice_cloning.language_label') }}</label>
                        <div class="vc-language-value" role="text" aria-labelledby="vcLanguageLabel">{{ app()->getLocale() === 'ar' ? __('ui.voice_cloning.language_ar') : __('ui.voice_cloning.language_en') }}</div>
                        <input type="hidden" name="language_code" id="vcLanguage" value="{{ app()->getLocale() === 'ar' ? 'ar-XA' : 'en-US' }}">
                      </div>
                    </div>

                    <div class="vc-tabs">
                      <button type="button" class="vc-tab active" data-tab="upload">{{ __('ui.voice_cloning.upload_tab') }}</button>
                      <button type="button" class="vc-tab" data-tab="recording">{{ __('ui.voice_cloning.record_tab') }}</button>
                    </div>

                    <div class="vc-tab-panel" id="vcUploadPanel">
                      <div class="vc-upload-zone" id="vcUploadZone">
                        <input type="file" name="audio_file" id="vcFileInput" accept=".wav,.mp3,.m4a,.mp4,.ogg,.webm,.flac,audio/*" aria-label="{{ __('ui.voice_cloning.upload_label') }}">
                        <svg class="vc-upload-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15.5V4.5M7.5 9 12 4.5 16.5 9"/><path d="M4.5 14.5v3a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-3"/></svg>
                        <p>{{ __('ui.voice_cloning.upload_hint') }}</p>
                        <p class="formats">{{ __('ui.voice_cloning.upload_formats') }} &middot; {{ __('ui.voice_cloning.upload_max_size', ['size' => $voiceCloningMaxUploadMb]) }}</p>
                      </div>
                      <div class="vc-file-info" id="vcFileInfo" style="display:none">
                        <span id="vcFileName"></span>
                        <button type="button" class="remove" id="vcFileRemove" aria-label="{{ __('ui.voice_cloning.remove_file') }}">&times;</button>
                      </div>
                      <p class="vc-range" id="vcSampleRange">{{ __('ui.voice_cloning.duration_range', ['min' => $voiceCloningMinDuration, 'max' => $voiceCloningMaxDuration]) }}</p>
                    </div>

                    <div class="vc-tab-panel" id="vcRecordPanel" style="display:none">
                      <div class="vc-recorder" id="vcRecorder">
                        <button type="button" class="rec-btn" id="vcRecBtn" aria-label="{{ __('ui.voice_cloning.record_start') }}">
                          <span class="inner"></span>
                        </button>
                        <div class="vc-bars" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
                        <div class="vc-timer" id="vcTimer">00:00</div>
                        <p class="hint" id="vcRecHint">{{ __('ui.voice_cloning.record_start') }}</p>
                        <p class="hint vc-hint-note">{{ __('ui.voice_cloning.min_duration_note', ['min' => $voiceCloningMinDuration, 'max' => $voiceCloningMaxDuration]) }}</p>
                        <div class="vc-playback" id="vcRecPlayback" hidden>
                          <audio class="vc-preview-audio" id="vcRecPreview" controls preload="none" hidden aria-label="{{ __('ui.voice_cloning.listen_back') }}"></audio>
                        </div>
                        <div class="rec-actions" id="vcRecActions" style="display:none">
                          <button type="button" class="btn btn-ghost" id="vcRecRetry">{{ __('ui.voice_cloning.record_retry') }}</button>
                        </div>
                      </div>
                    </div>

                    <button type="button" class="btn btn-primary vc-next-btn" id="vcNextStep">{{ __('ui.voice_cloning.next_step') }}</button>
                  </div>

                  <div class="vc-step-panel" data-vc-step-panel="2" hidden>
                    @php
                      $vcConsentLocale = app()->getLocale() === 'ar' ? 'ar-XA' : 'en-US';
                      $vcConsentText = $voiceCloningConsentScripts[$vcConsentLocale] ?? '';
                    @endphp
                    <div class="vc-form-group vc-consent-language">
                      <label for="vcConsentLanguage">{{ __('ui.voice_cloning.consent_language_label') }}</label>
                      <div class="vc-segmented" role="radiogroup" aria-label="{{ __('ui.voice_cloning.consent_language_label') }}">
                        @if($vcConsentLocale === 'ar-XA')
                          <button type="button" class="vc-segment active" data-consent-lang="ar-XA" role="radio" aria-checked="true">العربية</button>
                        @else
                          <button type="button" class="vc-segment active" data-consent-lang="en-US" role="radio" aria-checked="true">English</button>
                        @endif
                      </div>
                      <input type="hidden" name="consent_language" id="vcConsentLanguage" value="{{ $vcConsentLocale }}">
                      <p class="hint">{{ __('ui.voice_cloning.consent_language_hint') }}</p>
                    </div>

                    <div class="vc-script">
                      <div class="vc-script-toolbar">
                        <h3>{{ __('ui.voice_cloning.consent_title') }}</h3>
                        <button type="button" class="vc-copy" id="vcCopyConsent">{{ __('ui.voice_cloning.consent_copy') }}</button>
                      </div>
                      <p id="vcConsentScript" dir="{{ $vcConsentLocale === 'ar-XA' ? 'rtl' : 'ltr' }}">{{ $vcConsentText }}</p>
                      <p class="hint">{{ __('ui.voice_cloning.consent_script_hint') }}</p>
                      <ul class="vc-consent-tips">
                        <li>{{ __('ui.voice_cloning.consent_tip_1') }}</li>
                        <li>{{ __('ui.voice_cloning.consent_tip_latin') }}</li>
                        <li>{{ __('ui.voice_cloning.consent_tip_2') }}</li>
                        <li>{{ __('ui.voice_cloning.consent_tip_3') }}</li>
                      </ul>
                    </div>

                    <div class="vc-consent-block">
                      <label>{{ __('ui.voice_cloning.consent_record_label') }}</label>
                      <div class="vc-recorder" id="vcConsentRecorder">
                        <button type="button" class="rec-btn" id="vcConsentRecBtn" aria-label="{{ __('ui.voice_cloning.consent_record_label') }}">
                          <span class="inner"></span>
                        </button>
                        <div class="vc-bars" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
                        <div class="vc-timer" id="vcConsentTimer">00:00</div>
                        <p class="hint" id="vcConsentRecHint">{{ __('ui.voice_cloning.record_start') }}</p>
                        <div class="vc-playback" id="vcConsentPlayback" hidden>
                          <audio class="vc-preview-audio" id="vcConsentPreview" controls preload="none" hidden aria-label="{{ __('ui.voice_cloning.listen_back') }}"></audio>
                        </div>
                        <div class="rec-actions" id="vcConsentRecActions" style="display:none">
                          <button type="button" class="btn btn-ghost" id="vcConsentRecRetry">{{ __('ui.voice_cloning.record_retry') }}</button>
                        </div>
                      </div>
                    </div>

                    <p class="vc-or">{{ __('ui.voice_cloning.consent_or') }}</p>
                    <div class="vc-form-group">
                      <label for="vcConsentFileInput">{{ __('ui.voice_cloning.consent_upload_label') }}</label>
                      <div class="vc-upload-zone" id="vcConsentUploadZone">
                        <input type="file" name="consent_audio" id="vcConsentFileInput" accept=".wav,.mp3,.m4a,.mp4,.ogg,.webm,.flac,audio/*">
                        <svg class="vc-upload-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15.5V4.5M7.5 9 12 4.5 16.5 9"/><path d="M4.5 14.5v3a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-3"/></svg>
                        <p>{{ __('ui.voice_cloning.upload_hint') }}</p>
                      </div>
                      <div class="vc-file-info" id="vcConsentFileInfo" style="display:none">
                        <span id="vcConsentFileName"></span>
                        <button type="button" class="remove" id="vcConsentFileRemove" aria-label="{{ __('ui.voice_cloning.remove_file') }}">&times;</button>
                      </div>
                    </div>

                    <div class="vc-consent">
                      <input type="checkbox" id="vcConsent" name="consent_confirmed" value="1" required>
                      <label for="vcConsent">{{ __('ui.voice_cloning.consent_label') }}</label>
                    </div>

                    <div class="vc-privacy">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                      {{ __('ui.voice_cloning.privacy_note') }}
                    </div>

                    <div class="vc-actions-row">
                      <button type="button" class="btn btn-ghost" id="vcBackStep">{{ __('ui.voice_cloning.back_step') }}</button>
                      <button type="submit" class="btn btn-primary" id="vcSubmitBtn">
                        <span id="vcSubmitText">{{ __('ui.voice_cloning.submit_button') }}</span>
                        <span id="vcSubmitLoading" style="display:none">{{ __('ui.voice_cloning.submitting') }}</span>
                      </button>
                    </div>
                  </div>
                </form>
              </div>

              @php
                // A cloned voice saying what it is, in the page's language (scripts/support/voice_cloning_examples.php),
                // played by the orb's button once its clip exists.
                $vcExampleLanguage = app()->getLocale() === 'ar' ? 'ar' : 'en';
                $vcExample = is_file(public_path('audio/voice-cloning/examples/'.$vcExampleLanguage.'.mp3'))
                    ? ['name' => __('ui.voice_cloning.example_name'), 'url' => \App\Support\VersionedAsset::url('audio/voice-cloning/examples/'.$vcExampleLanguage.'.mp3')]
                    : null;
              @endphp
              <aside class="vc-stage" data-vc-stage data-vs-cast>
                <div class="vc-stage-art">
                  <div class="vc-stage-orb-wrap">
                    <x-orb name="creator" class="vc-stage-orb is-live" />
                    @if($vcExample)
                      <button type="button" class="vc-orb-play" data-vc-example="{{ $vcExample['url'] }}" data-vc-example-name="{{ $vcExample['name'] }}" aria-pressed="false" aria-label="{{ __('ui.voice_cloning.examples_play') }}">
                        <span class="vc-play-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l10.5-6.5z"/></svg></span>
                        <span class="vc-pause-icon" aria-hidden="true"><i></i><i></i></span>
                      </button>
                    @endif
                  </div>
                </div>
                <p class="vc-stage-state">
                  <span class="is-idle">{{ __('ui.voice_cloning.stage_idle', ['min' => $voiceCloningMinDuration, 'max' => $voiceCloningMaxDuration]) }}</span>
                  <span class="is-consent">{{ __('ui.voice_cloning.stage_consent') }}</span>
                  <span class="is-recording">{{ __('ui.voice_cloning.stage_recording') }}</span>
                  @if($vcExample)
                    <span class="is-playing" data-vc-example-now data-template="{{ __('ui.voice_cloning.example_playing', ['name' => ':name']) }}"></span>
                  @endif
                </p>
                <div class="vc-guidelines" id="vcGuidelines">
                  <h4>{{ __('ui.voice_cloning.guidelines_title') }}</h4>
                  <ul>
                    <li>{{ __('ui.voice_cloning.guideline_1', ['min' => $voiceCloningMinDuration, 'max' => $voiceCloningMaxDuration]) }}</li>
                    <li>{{ __('ui.voice_cloning.guideline_2') }}</li>
                    <li>{{ __('ui.voice_cloning.guideline_3') }}</li>
                    <li>{{ __('ui.voice_cloning.guideline_4') }}</li>
                    <li>{{ __('ui.voice_cloning.guideline_5') }}</li>
                  </ul>
                </div>

              </aside>
            </section>
            <div class="vc-notice" id="vcLimitNotice" @if(! $vcAtLimit) style="display:none" @endif>
              <p>{{ __('ui.voice_cloning.limit_reached', ['max' => $voiceCloningMaxVoices]) }}</p>
              @unless(\App\Support\InApp\InApp::hidesPlans())
              <a class="btn btn-primary" href="{{ route('billing.page') }}">{{ __('ui.voice_cloning.upgrade_cta') }}</a>
              @endunless
            </div><!-- /vcLimitNotice -->
          @endif

          {{-- The voices made: each ready in the studio's voice list. --}}
          <h2 id="vcVoicesTitle" class="vc-library-title" @if(($voiceCloningList?->count() ?? 0) === 0) style="display:none;" @endif>{{ __('ui.voice_cloning.your_voices_title') }}</h2>
          <section class="vc-grid" id="vcVoiceGrid" style="{{ ($voiceCloningList?->count() ?? 0) > 0 ? '' : 'display:none;' }}">
            @foreach($voiceCloningList as $voice)
              @php
                $vcInitialProgress = \App\Services\VoiceCloningService::progressPercent(
                    (string) $voice->status,
                    \App\Services\VoiceCloningService::elapsedSeconds($voice->attemptStartedAt()),
                );
                $vcLanguageLabel = match ((string) $voice->language_code) {
                    'ar-XA' => __('ui.voice_cloning.language_ar'),
                    'en-US' => __('ui.voice_cloning.language_en_us'),
                    'en-GB' => __('ui.voice_cloning.language_en_gb'),
                    'en-AU' => __('ui.voice_cloning.language_en_au'),
                    default => (string) $voice->language_code,
                };
                $vcCreatedLabel = $voice->created_at
                    ? $voice->created_at->locale(app()->getLocale() === 'ar' ? 'ar' : 'en')->isoFormat('D MMM YYYY')
                    : '';
              @endphp
                <article class="vc-card" data-voice-id="{{ $voice->id }}" data-voice-name="{{ $voice->name }}" data-language-code="{{ $voice->language_code }}" data-status="{{ $voice->status }}" data-created-ts="{{ $voice->created_at?->getTimestamp() }}" data-started-ts="{{ $voice->attemptStartedAt()?->getTimestamp() }}" data-failure-reason="{{ $voice->isFailed() ? \App\Services\VoiceCloningService::publicFailureMessage($voice) : '' }}">
                  <span class="vc-card-avatar" aria-hidden="true"></span>
                  <div class="vc-card-header">
                    <h3 class="vc-card-name">{{ $voice->name }}</h3>
                    <span class="vc-status {{ $voice->status }}" role="status">
                      @if($voice->isProcessing())<span class="dot"></span>@endif
                      {{ \App\Services\VoiceCloningService::statusLabel($voice) }}
                    </span>
                  </div>
                  <div class="vc-card-meta">
                    <span>{{ __('ui.voice_cloning.created_on') }} {{ $vcCreatedLabel }}</span>
                    <span>{{ $vcLanguageLabel }} &middot; {{ $voice->source_type === 'recording' ? __('ui.voice_cloning.record_tab') : __('ui.voice_cloning.upload_tab') }}</span>
                  </div>
                    @if($voice->isFailed())
                    <div class="vc-alert error vc-failure-hint">{{ \App\Services\VoiceCloningService::publicFailureMessage($voice) }}</div>
                    @if(auth()->user()?->is_admin === true)
                      @php $vcDetail = \App\Services\VoiceCloningService::studioFailureDetail($voice); @endphp
                      @if($vcDetail !== '')
                        <details class="vc-tech-detail">
                          <summary>{{ __('ui.voice_cloning.technical_details') }}</summary>
                          <code dir="ltr">{{ $vcDetail }}</code>
                        </details>
                      @endif
                    @endif
                  @endif
                  @if($voice->isProcessing())
                    <div class="vc-processing-hint">{{ __('ui.voice_cloning.processing_hint') }}</div>
                  @endif
                  <div class="vc-progress {{ $voice->isProcessing() ? '' : 'is-hidden' }}" data-vc-progress>
                    <div class="vc-progress-track">
                      <div class="vc-progress-fill" data-vc-progress-fill style="width: {{ $vcInitialProgress }}%"></div>
                    </div>
                    <div class="vc-progress-meta">
                      <span data-vc-progress-status>{{ \App\Services\VoiceCloningService::statusLabel($voice) }}</span>
                      <span data-vc-progress-percent>{{ $vcInitialProgress }}%</span>
                    </div>
                    <div class="vc-progress-delay" data-vc-progress-delay></div>
                  </div>
                  <div class="vc-card-actions">
                    @if(\App\Services\VoiceCloningService::canRetry($voice))
                      <button type="button" class="btn btn-primary vc-retry-btn" data-voice-id="{{ $voice->id }}">{{ __('ui.voice_cloning.retry_button') }}</button>
                    @endif
                    @if(\App\Services\VoiceCloningService::canReplaceConsent($voice))
                      <button type="button" class="btn btn-primary vc-reconsent-btn" data-voice-id="{{ $voice->id }}">{{ __('ui.voice_cloning.replace_consent_button') }}</button>
                    @endif
                    @if($voice->isReady())
                      <a href="{{ route('dashboard', ['cloned_voice' => $voice->id]) }}#generateVoiceSection" class="btn btn-primary" data-vc-action="use">{{ __('ui.voice_cloning.use_in_generator') }}</a>
                    @endif
                    @if(\App\Services\VoiceCloningService::canUserDelete($voice))
                      <button
                        type="button"
                        class="btn btn-ghost vc-delete-btn"
                        data-voice-id="{{ $voice->id }}"
                        data-confirm="{{ __('ui.voice_cloning.delete_confirm') }}"
                        title="{{ __('ui.voice_cloning.delete_voice') }}"
                      >
                        {{ __('ui.voice_cloning.delete_voice') }}
                      </button>
                    @endif
                  </div>
                </article>
            @endforeach
          </section>
          @if($vcStudioOpen)
            <section class="vc-empty" id="vcEmptyState" @if(($voiceCloningList?->count() ?? 0) > 0) style="display:none" @endif>
              <h3>{{ __('ui.voice_cloning.empty_title') }}</h3>
              <p>{{ __('ui.voice_cloning.empty_subtitle') }}</p>
              <button type="button" class="btn btn-primary" onclick="document.getElementById('vcCreatePanel')?.scrollIntoView({behavior:'smooth', block:'start'})">{{ __('ui.voice_cloning.create_first') }}</button>
            </section>
          @endif
        @endif
        @endif
      </article>
    </section>
    @endif
      </div>
    </div>
  </main>

  {{-- Inside the Android app extra credits are added in the phone's browser: a small popup leads there. --}}
  @include(($extraCreditsInApp ?? false) ? 'components.extra-credits-app' : 'components.extra-credits-dialog')
  @include('components.scripts')
  @php
    $dashboardI18n = [
      'any' => __('ui.dashboard.any'),
      'no_speakers' => __('ui.dashboard.no_speakers'),
      'translate_enabled_hint' => __('ui.dashboard.translate_enabled_hint'),
      'translate_disabled_hint' => __('ui.dashboard.translate_disabled_hint'),
      'chars' => __('ui.dashboard.chars'),
      'requests' => __('ui.dashboard.requests'),
      'unlimited' => __('ui.dashboard.unlimited'),
      'status_queued' => __('ui.dashboard.status_queued'),
      'status_processing' => __('ui.dashboard.status_processing'),
      'status_done' => __('ui.dashboard.status_done'),
      'status_failed' => __('ui.dashboard.status_failed'),
      'default_speaker' => __('ui.dashboard.default_speaker'),
      'standard' => __('ui.dashboard.standard'),
      'priority_high' => __('ui.dashboard.priority_high'),
      'priority_standard' => __('ui.dashboard.priority_standard'),
      'preview' => __('ui.dashboard.preview'),
      'yes' => __('ui.dashboard.yes'),
      'no' => __('ui.dashboard.no'),
      'just_now' => __('ui.dashboard.just_now'),
      'generation_failed' => __('ui.dashboard.generation_failed'),
      'processing_ellipsis' => __('ui.dashboard.processing_ellipsis'),
      'delete' => __('ui.dashboard.delete'),
      'no_jobs_yet' => $noJobsYet,
      'showing_range' => __('ui.dashboard.showing_range'),
      'voices' => __('ui.dashboard.voices'),
      'prev' => __('ui.dashboard.prev'),
      'next' => __('ui.dashboard.next'),
      'older_voices_failed' => __('ui.dashboard.older_voices_failed'),
      'reuse_settings' => __('ui.dashboard.reuse_settings'),
      'history_download' => __('ui.dashboard.history_download'),
      'history_use_again' => __('ui.dashboard.history_use_again'),
      'history_try_again' => __('ui.dashboard.history_try_again'),
      'history_making' => __('ui.dashboard.history_making'),
      'history_today' => __('ui.dashboard.history_today'),
      'history_yesterday' => __('ui.dashboard.history_yesterday'),
      'history_this_week' => __('ui.dashboard.history_this_week'),
      'history_this_month' => __('ui.dashboard.history_this_month'),
      'history_search' => __('ui.dashboard.history_search'),
      'history_found' => __('ui.dashboard.history_found'),
      'history_no_results' => __('ui.dashboard.history_no_results'),
      'history_clear_search' => __('ui.dashboard.history_clear_search'),
      'history_more' => __('ui.dashboard.history_more'),
      'share' => __('ui.share.menu'),
      'history_use_settings' => __('ui.dashboard.history_use_settings'),
      'history_delete_title' => __('ui.dashboard.history_delete_title'),
      'history_delete_text' => __('ui.dashboard.history_delete_text'),
      'history_deleted' => __('ui.dashboard.history_deleted'),
      'history_cancel' => __('ui.dashboard.history_cancel'),
      'history_play' => __('ui.dashboard.history_play'),
      'history_pause' => __('ui.dashboard.history_pause'),
      'history_locale' => str_replace('_', '-', app()->getLocale()),
      'language_ar' => __('ui.dashboard.arabic'),
      'language_en' => __('ui.dashboard.english'),
      'confirm_delete' => __('ui.dashboard.confirm_delete'),
      'unable_delete_voice' => __('ui.dashboard.unable_delete_voice'),
      'voice_generation_failed' => __('ui.dashboard.voice_generation_failed'),
      'server_overload' => __('ui.dashboard.server_overload'),
      'generate_voice_now' => empty($demoInvite) ? __('ui.dashboard.generate_voice_now') : __('ui.demo_invite.generate_button'),
      'generating' => __('ui.dashboard.generating'),
      'voice_generated_success' => __('ui.dashboard.voice_generated_success'),
      'instant_preview' => __('ui.dashboard.instant_preview'),
      'generated_audio_ready' => __('ui.dashboard.generated_audio_ready'),
      'generated_audio_charged' => __('ui.dashboard.generated_audio_charged'),
      'speaker_prefix' => __('ui.dashboard.speaker_prefix'),
      'performance_style_required' => __('ui.backend.performance_style_required'),
      'emotion_required' => __('ui.backend.emotion_required'),
      'chars_remaining_of_total' => __('ui.dashboard.chars_remaining_of_total'),
      'requests_remaining_of_total' => __('ui.dashboard.requests_remaining_of_total'),
      'used_requests_of_unlimited' => __('ui.dashboard.used_requests_of_unlimited'),
      'ready_in_seconds' => __('ui.dashboard.ready_in_seconds'),
      'preparing_next' => __('ui.dashboard.preparing_next'),
      'demo_paid_tag' => app()->getLocale() === 'ar' ? 'مجاني' : 'Free',
      'voice_may_still_be_finishing' => __('ui.dashboard.voice_may_still_be_finishing'),
      'page_expired' => __('ui.dashboard.page_expired'),
      'reload_page' => __('ui.dashboard.reload_page'),
    ];
  @endphp
  <x-voice-rating />
  <x-voice-share />
  @includeWhen($inviteFriends ?? false, 'referral.popup')
  @include('components.listen-rating')
  <script src="{{ asset('js/dialogue-mode.js') }}?v={{ filemtime(public_path('js/dialogue-mode.js')) }}"></script>
  @if($freeMember ?? false)<script src="{{ asset('js/demo-device.js') }}?v={{ filemtime(public_path('js/demo-device.js')) }}"></script>@endif

  <script src="{{ asset('js/audio-estimate.js') }}?v={{ filemtime(public_path('js/audio-estimate.js')) }}"></script>
  <script>
    window.ListenAudioEstimate?.configure(@json(\App\Support\UsageEstimator::clientConfig()));
    const voiceCatalog = @json($voiceCatalog);
    const clonedVoices = @json(($voiceCloningVisible ?? false) ? ($clonedVoices ?? []) : []);
    const clonedVoiceGroupLabel = @json(($voiceCloningVisible ?? false) ? __('ui.voice_cloning.cloned_voice_group') : '');
    const clonedVoiceBadge = @json(($voiceCloningVisible ?? false) ? __('ui.voice_cloning.cloned_voice_label') : '');
    // The member's designed voices (Voice Design), above every other voice.
    const designedVoices = @json($designedVoices ?? []);
    const designedVoiceGroupLabel = @json(__('voice_design.group_label'));
    const designedVoiceBadge = @json(__('voice_design.badge'));
    @php
      $clonedVoiceSpeaks = [];
      foreach (['ar-XA' => 'language_ar', 'en-US' => 'language_en_us', 'en-GB' => 'language_en_gb', 'en-AU' => 'language_en_au'] as $code => $languageKey) {
          $clonedVoiceSpeaks[$code] = __('ui.dashboard.library.speaks', ['language' => __('ui.voice_cloning.'.$languageKey)]);
      }
    @endphp
    // The line under a cloned voice's name in the library, as a designed voice has one.
    const clonedVoiceSpeaks = @json($clonedVoiceSpeaks);
    const oldVoice = @json($prefillValue('voice_key'));
    const speechLanguageNames = @json(collect(\App\Support\SpeechLanguages::options(app()->getLocale() === 'ar'))->mapWithKeys(fn ($row) => [$row['value'] => $row['label']]));
    const defaultVoiceKeyByLanguage = {
      ar: String(@json((string) ($voiceNameMap[$defaultVoiceAr]['key'] ?? '')) || '').trim(),
      en: String(@json((string) ($voiceNameMap[$defaultVoiceEn]['key'] ?? '')) || '').trim(),
    };
    const initialStudioValueByField = {
      performanceStyle: String(@json($prefillValue('performance_style')) || '').trim(),
      emotion: String(@json($prefillValue('emotion')) || '').trim(),
      dialect: String(@json($prefillValue('dialect')) || '').trim(),
      // A reused voice made with the dialect on "Auto" keeps "Auto".
      dialectAuto: @json((bool) data_get($reusePreset ?? [], 'dialect_auto')),
    };
    const studioDefaultsByLanguage = @json($studioDefaultsByLanguage ?? []);
    const studioDialectsByLanguageRaw = @json($studioDialectsByLanguage ?? []);
    let initialStudioValuesApplied = false;
    const queueUrl = '{{ route('dashboard.queue') }}';
    const deleteJobBaseUrl = '{{ route('dashboard.jobs.destroy', ['job' => '__JOB_ID__']) }}'.replace('/__JOB_ID__', '');
    const deleteDemoJobBaseUrl = '{{ route('dashboard.demo-jobs.destroy', ['generation' => '__GEN_ID__']) }}'.replace('/__GEN_ID__', '');
    const jobStatusUrlTemplate = '{{ route('dashboard.jobs.show', ['job' => '__JOB_ID__']) }}';
    const latestJobsUrl = '{{ route('dashboard.jobs.latest') }}';
    const olderJobsUrl = '{{ route('dashboard.jobs.older') }}';
    const csrfTokenUrl = '{{ route('dashboard.csrf-token') }}';
    // Renewed by listenFetchWithFreshCsrf when the page's token has expired.
    let csrfToken = '{{ csrf_token() }}';

    const voiceForm = document.getElementById('voiceForm');
    const formMessage = document.getElementById('formMessage');
    const jobsMessage = document.getElementById('jobsMessage');
    const generateBtn = document.getElementById('generateBtn');
    const targetLanguage = document.getElementById('target_language');
    const voiceSelect = document.getElementById('voice_key');
    const contentInput = document.getElementById('contentTextarea');
    const charCounter = document.getElementById('charCounter');
    const charCountEl = document.getElementById('charCount');
    let maxCharsPerRequest = {{ $maxCharsPerRequest }};
    const translateSelect = document.getElementById('translateSelect');
    const translateToggle = document.getElementById('translateToggle');
    // "Keep my words exactly" (App\Support\KeepWords), under the settings on the text box.
    const keepWordsRow = document.getElementById('keepWordsRow');
    const keepWordsToggle = document.getElementById('keepWordsToggle');
    const keepWordsInput = document.getElementById('keepWordsInput');
    const keepWordsHint = document.getElementById('keepWordsHint');
    const keepWordsText = @json(__('ui.dashboard.keep_words'));
    const keepWordsStoreKey = 'listen.studio.keepWords';
    const translateHint = document.getElementById('translateHint');
    const jobsTableBody = document.getElementById('jobsTableBody');
    const usageCharsText = document.getElementById('usageCharsText');
    const usageRequestsText = document.getElementById('usageRequestsText');
    const usageRequestsMeter = document.getElementById('usageRequestsMeter');
    const kpiRequests = document.getElementById('kpiRequests');
    const kpiChars = document.getElementById('kpiChars');
    const kpiTotal = document.getElementById('kpiTotal');
    const statProcessing = document.getElementById('statProcessing');
    const statDone = document.getElementById('statDone');
    const statFailed = document.getElementById('statFailed');
    const jobsCount = document.getElementById('jobsCount');
    const jobsPagination = document.getElementById('jobsPagination');
    const dashboardNavLinks = Array.from(document.querySelectorAll('[data-dashboard-nav]'));
    const dashboardSections = Array.from(document.querySelectorAll('[data-dashboard-section]'));
    const validDashboardSectionIds = dashboardSections.map(function(section) { return section.id; });
    const generatedAudioWrap = document.getElementById('generatedAudioWrap');
    const generatedOutputPlaceholder = document.getElementById('generatedOutputPlaceholder');
    const generatedPreviewAudio = document.getElementById('generatedPreviewAudio');
    const generatedAudioMeta = document.getElementById('generatedAudioMeta');
    const demoHistoryJobs = @json($demoHistoryJobs ?? []);
    const i18n = @json($dashboardI18n);
    const pageLocale = document.documentElement.lang || 'en';

    let preferredTranslateLanguage = normalizeLanguage(targetLanguage?.value);
    let translateLanguageChosen = false;
    const preferredVoiceKeyByLanguage = { ar: '', en: '' };
    // The dialect chosen in each language, as its voice: both come back when the language does.
    const dialectByLanguage = {};
    let dialectsShownFor = '';
    const dialectSelect = document.getElementById('dialect');
    const performanceStyleSelect = document.getElementById('performance_style');
    const emotionSelect = document.getElementById('emotion');
    let feedbackScrollFrame = null;
    let allJobs = [];
    // The voice whose "being made" note the form shows, cleared once it is ready.
    let beingMadeNoteJobId = 0;

    // Cooldown state for rate limiting with good UX
    let cooldownEndTime = 0;
    let cooldownIntervalId = null;
    const COOLDOWN_SECONDS = 5; // Seconds to wait between generations
    // One Generate request at a time: a double click or a second Enter never sends (or charges) twice.
    let generateInFlight = false;

    function renderGenerateButtonContent(label, loading = false) {
      if (!generateBtn) return;
      const icon = loading
        ? '<svg viewBox="0 0 24 24" width="18" height="18" style="animation:spin .8s linear infinite;fill:currentColor"><path d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2zm0 18a8 8 0 1 1 8-8 8 8 0 0 1-8 8z" opacity=".3"/><path d="M20 12h2A10 10 0 0 0 12 2v2a8 8 0 0 1 8 8z"/></svg>'
        : '<svg viewBox="0 0 24 24"><polygon points="5 3 19 12 5 21 5 3"/></svg>';
      generateBtn.innerHTML = `<span>${icon}${escapeHtml(label)}</span>`;
    }

    // Cooldown UI functions for smooth rate limiting
    function getRemainingCooldown() {
      return Math.max(0, Math.ceil((cooldownEndTime - Date.now()) / 1000));
    }

    function startCooldownCountdown(seconds) {
      if (cooldownIntervalId) clearInterval(cooldownIntervalId);
      cooldownEndTime = Date.now() + (seconds * 1000);
      generateBtn.disabled = true;
      updateCooldownDisplay();
      cooldownIntervalId = setInterval(() => {
        const remaining = getRemainingCooldown();
        if (remaining <= 0) {
          clearInterval(cooldownIntervalId);
          cooldownIntervalId = null;
          cooldownEndTime = 0;
          generateBtn.disabled = false;
          renderGenerateButtonContent(i18n.generate_voice_now);
        } else {
          updateCooldownDisplay();
        }
      }, 1000);
    }

    function updateCooldownDisplay() {
      const remaining = getRemainingCooldown();
      const text = (i18n.ready_in_seconds || 'Ready in :seconds...').replace(':seconds', remaining);
      const icon = '<svg viewBox="0 0 24 24" width="18" height="18" style="opacity:0.5"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 15v-4H7l5-7v4h4l-5 7z" fill="currentColor"/></svg>';
      if (generateBtn) generateBtn.innerHTML = `<span>${icon}${escapeHtml(text)}</span>`;
    }

    const autoDialectLabel = '{{ __("ui.dashboard.dialect_auto") }}';
    const dialectsByLanguage = {
      ar: [{ value: '', label: autoDialectLabel }],
      en: [{ value: '', label: autoDialectLabel }],
    };
    ['ar', 'en'].forEach((langCode) => {
      const rows = Array.isArray(studioDialectsByLanguageRaw?.[langCode]) ? studioDialectsByLanguageRaw[langCode] : [];
      rows.forEach((row) => {
        const value = String(row?.value || '').trim();
        if (!value) return;
        const localizedLabel = pageLocale === 'ar'
          ? String(row?.label_ar || row?.label || value).trim()
          : String(row?.label || row?.label_ar || value).trim();
        dialectsByLanguage[langCode].push({ value, label: localizedLabel || value, region: String(row?.region || '') });
      });
    });

    function renderDialectOptions() {
      if (!dialectSelect || !targetLanguage) return;
      const lang = normalizeLanguage(targetLanguage.value);
      if (dialectsShownFor) dialectByLanguage[dialectsShownFor] = dialectSelect.value;
      dialectsShownFor = lang;
      const dialects = dialectsByLanguage[lang] || [{ value: '', label: autoDialectLabel }];
      // Only Arabic and English have dialects and accents to choose.
      const dialectField = dialectSelect.closest('[data-vs-dialect-field]');
      if (dialectField) dialectField.hidden = !dialectsByLanguage[lang];
      dialectSelect.innerHTML = '';
      for (const d of dialects) {
        const opt = document.createElement('option');
        opt.value = d.value;
        opt.textContent = d.label;
        dialectSelect.appendChild(opt);
      }
      setSelectValueIfAvailable(dialectSelect, dialectByLanguage[lang]);
    }



    function setSelectValueIfAvailable(selectEl, value) {
      const normalized = String(value || '').trim();
      if (!selectEl || !normalized) return false;
      const hasOption = Array.from(selectEl.options || []).some((opt) => String(opt.value || '') === normalized);
      if (!hasOption) return false;
      selectEl.value = normalized;
      return true;
    }

    function applyStudioDefaults() {
      let keepAutoDialect = false;
      if (!initialStudioValuesApplied) {
        setSelectValueIfAvailable(performanceStyleSelect, initialStudioValueByField.performanceStyle);
        setSelectValueIfAvailable(emotionSelect, initialStudioValueByField.emotion);
        setSelectValueIfAvailable(dialectSelect, initialStudioValueByField.dialect);
        keepAutoDialect = initialStudioValueByField.dialectAuto;
        initialStudioValuesApplied = true;
      }

      const lang = normalizeLanguage(targetLanguage?.value || 'ar');
      const defaults = studioDefaultsByLanguage?.[lang] || {};

      // Style and emotion stay on "Default" until the member picks one;
      // the server fills in the site defaults for the language.
      if (dialectSelect && !keepAutoDialect && !(lang in dialectByLanguage) && !String(dialectSelect.value || '').trim()) {
        setSelectValueIfAvailable(dialectSelect, defaults.dialect || '');
      }
      syncKeepWords();
    }

    // Whether the chosen dialect would change the wording of this voice: an Arabic dialect always
    // can; an English accent only with the member's own or designed voice; in a dialogue each
    // speaker may have a dialect of their own. On "Auto" the words are never changed, and a
    // text translated before speaking is not the member's own words.
    function keepWordsApplies() {
      if (isTranslateEnabled()) return false;
      const lang = normalizeLanguage(targetLanguage?.value);
      const dialect = String(dialectSelect?.value || '').trim();
      if (document.getElementById('dialogueToggle')?.checked) {
        const speakerDialect = Array.from(document.querySelectorAll('[data-dialogue-dialect]'))
          .some((select) => !select.disabled && String(select.value || '').trim() !== '');
        return lang === 'ar' && (dialect !== '' || speakerDialect);
      }
      if (dialect === '') return false;
      const voice = String(voiceSelect?.value || '');
      const ownVoice = (designedVoices || []).some((v) => v.key === voice) || (clonedVoices || []).some((v) => v.key === voice);
      return lang === 'ar' || ownVoice;
    }

    // The switch shows only where it does something, and is sent only while it shows.
    function syncKeepWords() {
      if (!keepWordsRow || !keepWordsToggle || !keepWordsInput) return;
      const applies = keepWordsApplies();
      keepWordsRow.hidden = !applies;
      keepWordsRow.classList.toggle('is-on', keepWordsToggle.checked);
      keepWordsInput.value = applies && keepWordsToggle.checked ? '1' : '0';
      // A designed voice keeps its own accent, whatever the dialect.
      const designed = !document.getElementById('dialogueToggle')?.checked
        && (designedVoices || []).some((v) => v.key === String(voiceSelect?.value || ''));
      const hint = !keepWordsToggle.checked ? keepWordsText.off : (designed ? keepWordsText.on_designed : keepWordsText.on);
      if (keepWordsHint && keepWordsHint.textContent !== hint) keepWordsHint.textContent = hint;
    }
    let jobsCurrentPage = 1;
    const jobsPerPage = 10;

    // 0-9 with commas in both languages, as the server writes numbers (number_format).
    function formatNumber(value) {
      return new Intl.NumberFormat('en-US').format(Number(value || 0));
    }

    function normalizeLanguage(value) {
      const code = String(value || '').toLowerCase();
      return Object.prototype.hasOwnProperty.call(speechLanguageNames, code) ? code : 'ar';
    }

    // Arabic and English have their own speakers; the other languages are
    // read by the English premium speakers.
    function voiceLanguageOf(value) {
      const code = normalizeLanguage(value);
      return code === 'ar' || code === 'en' ? code : 'en';
    }

    // Languages written in Latin letters cannot be told apart by their letters.
    const latinLanguages = ['en', 'es', 'fr', 'de', 'it', 'pt', 'tr', 'nl', 'pl', 'id', 'vi'];
    const scriptLanguages = [
      ['ar', /[\u0600-\u06FF\u0750-\u077F]/u], ['ru', /[\u0400-\u04FF]/u], ['hi', /[\u0900-\u097F]/u],
      ['bn', /[\u0980-\u09FF]/u], ['ja', /[\u3040-\u30FF]/u], ['ko', /[\uAC00-\uD7AF\u1100-\u11FF]/u],
      ['th', /[\u0E00-\u0E7F]/u], ['ta', /[\u0B80-\u0BFF]/u], ['te', /[\u0C00-\u0C7F]/u],
      ['gu', /[\u0A80-\u0AFF]/u], ['kn', /[\u0C80-\u0CFF]/u], ['ml', /[\u0D00-\u0D7F]/u],
    ];

    function oppositeLanguage(value) {
      return normalizeLanguage(value) === 'ar' ? 'en' : 'ar';
    }

    function detectSourceLanguage(value) {
      const text = String(value || '');
      for (const [code, pattern] of scriptLanguages) {
        if (pattern.test(text)) return code;
      }
      return 'en';
    }

    // True when the text is (or may be) written in this language.
    function textFitsLanguage(source, lang) {
      return source === lang || (source === 'en' && latinLanguages.includes(lang));
    }

    function languageLabel(code) {
      const normalized = String(code || '').toLowerCase();
      if (normalized === 'ar') return i18n.language_ar;
      if (normalized === 'en') return i18n.language_en;
      return speechLanguageNames[normalized] || code || '-';
    }

    function statusLabel(status) {
      const normalized = String(status || '').toLowerCase();
      if (normalized === 'queued') return i18n.status_queued;
      if (normalized === 'processing') return i18n.status_processing;
      if (normalized === 'done') return i18n.status_done;
      if (normalized === 'failed') return i18n.status_failed;
      return String(status || '').toUpperCase();
    }

    function isTranslateEnabled() {
      return String(translateSelect?.value || '1') === '1';
    }

    function rememberCurrentVoiceSelection(language = normalizeLanguage(targetLanguage?.value)) {
      const selectedVoiceKey = String(voiceSelect?.value || '').trim();
      if (!selectedVoiceKey) return;
      preferredVoiceKeyByLanguage[normalizeLanguage(language)] = selectedVoiceKey;
    }

    // The member's own voice speaks every language, so it stays chosen when the language changes.
    function keepOwnVoice(language) {
      const selectedVoiceKey = String(voiceSelect?.value || '').trim();
      if (/^(cloned|designed)_/.test(selectedVoiceKey)) preferredVoiceKeyByLanguage[normalizeLanguage(language)] = selectedVoiceKey;
    }

    function cleanSpeakerLabel(value) {
      return String(value || '')
        .replace(/^\++\s*/, '')
        .replace(/\b[a-z]{2}-[A-Z]{2}\b/g, '')
        .replace(/\s{2,}/g, ' ')
        .trim();
    }

    function voiceDisplayLabel(voice) {
      const label = pageLocale === 'ar' && voice.label_ar ? voice.label_ar : voice.label;
      return cleanSpeakerLabel(label);
    }

    function formatTierLabel(value) {
      const text = String(value || '').trim();
      if (!text) return '';
      return `\u2066${text}\u2069`;
    }

    function sortVoices(list) {
      const tierRank = { standard: 1, hd: 2 };
      return [...list].sort((a, b) => {
        const aRank = tierRank[String(a?.tier || 'standard')] ?? 99;
        const bRank = tierRank[String(b?.tier || 'standard')] ?? 99;
        if (aRank !== bRank) return aRank - bRank;

        const byLabel = String(a?.label || '').localeCompare(String(b?.label || ''), undefined, { sensitivity: 'base' });
        if (byLabel !== 0) return byLabel;

        return String(a?.key || '').localeCompare(String(b?.key || ''), undefined, { sensitivity: 'base' });
      });
    }

    function escapeHtml(value) {
      return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    function escapeCss(value) {
      if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
        return CSS.escape(String(value ?? ''));
      }
      return String(value ?? '').replace(/[^a-zA-Z0-9_-]/g, '\\$&');
    }

    function showFormMessage(type, message) {
      if (!formMessage) return;
      beingMadeNoteJobId = 0;
      if (!message) { formMessage.innerHTML = ''; return; }
      const cls = type === 'error' ? 'error' : 'note';
      formMessage.innerHTML = `<div class="${cls}">${escapeHtml(message)}</div>`;
      scrollFeedbackIntoView(formMessage);
    }

    // A page left open long holds an expired form token, and every request then fails
    // with 419. listenFetchWithFreshCsrf(url, options) sends a request with the page's
    // token and, on a 419, gets a fresh token from the server, puts it in the page and
    // sends the request once more; a 419 that comes back again is the caller's to show
    // (showPageExpired offers a reload). Generate and history delete use it, and so can
    // the page's other forms. A form's own _token field is renewed too, as the server
    // reads it before the header.
    function withCsrfToken(options) {
      const headers = new Headers(options.headers || {});
      headers.set('X-CSRF-TOKEN', csrfToken);
      if (options.body instanceof FormData && options.body.has('_token')) options.body.set('_token', csrfToken);
      return { ...options, headers };
    }

    async function renewCsrfToken() {
      try {
        const response = await fetch(csrfTokenUrl, {
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store',
        });
        const data = response.ok ? await response.json().catch(() => null) : null;
        const token = String(data?.token || '');
        if (!token) return false;
        csrfToken = token;
        document.querySelectorAll('input[name="_token"]').forEach((input) => { input.value = token; });
        document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
        return true;
      } catch (error) {
        return false;
      }
    }

    async function listenFetchWithFreshCsrf(url, options = {}) {
      const response = await fetch(url, withCsrfToken(options));
      if (response.status !== 419 || !(await renewCsrfToken())) return response;
      return fetch(url, withCsrfToken(options));
    }
    window.listenFetchWithFreshCsrf = listenFetchWithFreshCsrf;

    // Still expired with a fresh token asked for (signed out meanwhile): only a reload helps.
    function showPageExpired(target) {
      if (!target) return;
      if (target === formMessage) beingMadeNoteJobId = 0;
      target.innerHTML = `<div class="error">${escapeHtml(i18n.page_expired)} <button type="button" class="pagination-btn" data-action="reload-page">${escapeHtml(i18n.reload_page)}</button></div>`;
      scrollFeedbackIntoView(target);
    }

    // The text being written is kept for the reloaded page (this tab only).
    const studioDraftKey = 'listen_studio_draft';
    function keepStudioDraft() {
      try {
        const content = String(contentInput?.value || '');
        if (content.trim()) {
          sessionStorage.setItem(studioDraftKey, JSON.stringify({ content, title: String(document.getElementById('voiceTitle')?.value || '') }));
        }
      } catch (error) {}
    }
    document.addEventListener('click', function(event) {
      if (!event.target.closest('[data-action="reload-page"]')) return;
      keepStudioDraft();
      window.location.reload();
    });

    // The history's own messages: the form's are hidden while the history is shown.
    function showJobsMessage(type, message) {
      if (!jobsMessage) return;
      if (!message) { jobsMessage.innerHTML = ''; return; }
      const cls = type === 'error' ? 'error' : 'note';
      jobsMessage.innerHTML = `<div class="${cls}">${escapeHtml(message)}</div>`;
      scrollFeedbackIntoView(jobsMessage);
    }

    function scrollFeedbackIntoView(element) {
      if (!element) return;
      if (feedbackScrollFrame) {
        cancelAnimationFrame(feedbackScrollFrame);
      }
      feedbackScrollFrame = requestAnimationFrame(() => {
        feedbackScrollFrame = null;
        if (!element.getClientRects().length) return; // in a section that is not open
        const rect = element.getBoundingClientRect();
        const top = 108;
        // The player and the phone apps' own bar float over the foot of the page: it stays clear of them too.
        const bottom = ['.app-tabs', '#generatedAudioWrap'].reduce((limit, selector) => {
          const height = document.querySelector(selector)?.getBoundingClientRect().height || 0;
          return height > 0 ? limit - height - 16 : limit;
        }, window.innerHeight - 12);
        if (rect.top >= top && rect.bottom <= bottom) return;
        const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        window.scrollBy({
          top: rect.top < top ? rect.top - top : Math.min(rect.bottom - bottom, rect.top - top),
          behavior: reduceMotion ? 'auto' : 'smooth',
        });
      });
    }

    function hideGeneratedPreview() {
      if (generatedPreviewAudio) {
        generatedPreviewAudio.pause();
        generatedPreviewAudio.removeAttribute('src');
        delete generatedPreviewAudio.dataset.downloadLanguage;
        delete generatedPreviewAudio.dataset.downloadText;
        delete generatedPreviewAudio.dataset.downloadSpeaker;
        delete generatedPreviewAudio.dataset.downloadQuality;
        generatedPreviewAudio.load();
      }
      if (generatedAudioMeta) generatedAudioMeta.textContent = '';
      if (generatedAudioWrap) generatedAudioWrap.style.display = 'none';
      const ratingHead = document.getElementById('generatedAudioRating');
      if (ratingHead) { window.ListenRating?.hide(ratingHead); ratingHead.innerHTML = ''; }
      if (generatedOutputPlaceholder) generatedOutputPlaceholder.style.display = '';
    }

    // "Did this sound right?" on the voice just made: its thumbs come once it has been heard
    // (a few seconds of it, or to its end), and follow its card in History (public/js/voice-rating.js).
    const dockRating = document.getElementById('generatedAudioRating');
    let dockRatingHeard = null;
    function mountDockRating(job) {
      if (!window.ListenRating || !dockRating) return;
      window.ListenRating.hide(dockRating);
      if (dockRatingHeard) generatedPreviewAudio.removeEventListener('timeupdate', dockRatingHeard);
      if (dockRatingHeard) generatedPreviewAudio.removeEventListener('ended', dockRatingHeard);
      dockRatingHeard = null;
      const id = Number(job?.id || 0);
      if (!id || (isDemoHistoryJob(job) && !job.just_made)) { dockRating.innerHTML = ''; return; }
      window.ListenRating.mount(dockRating, { kind: isDemoHistoryJob(job) ? 'demo' : 'audio', id: id, rating: job?.rating || null });
      dockRatingHeard = function(event) {
        if (event.type !== 'ended' && generatedPreviewAudio.currentTime < 3) return;
        generatedPreviewAudio.removeEventListener('timeupdate', dockRatingHeard);
        generatedPreviewAudio.removeEventListener('ended', dockRatingHeard);
        dockRatingHeard = null;
        window.ListenRating.reveal(dockRating);
      };
      generatedPreviewAudio.addEventListener('timeupdate', dockRatingHeard);
      generatedPreviewAudio.addEventListener('ended', dockRatingHeard);
    }

    function showGeneratedPreview(job) {
      if (!generatedPreviewAudio || !generatedAudioWrap || !generatedOutputPlaceholder) return;
      const audioUrl = String(job?.audio_url || '').trim();
      if (!audioUrl) {
        hideGeneratedPreview();
        return;
      }

      const voiceLabel = cleanSpeakerLabel(String(job?.voice_label || i18n.default_speaker));
      const voiceTier = String(job?.voice_tier || i18n.standard).trim();

      generatedOutputPlaceholder.style.display = 'none';
      generatedAudioWrap.style.display = 'block';
      generatedPreviewAudio.dataset.downloadLanguage = String(job?.target_language || '');
      generatedPreviewAudio.dataset.downloadText = String(job?.text_excerpt || job?.title || '').slice(0, 42);
      generatedPreviewAudio.dataset.downloadSpeaker = voiceLabel;
      generatedPreviewAudio.dataset.downloadQuality = voiceTier;
      // A free voice is downloaded with a plan: pressing Download says so (components/scripts).
      const freeDownload = document.getElementById('freeDownload');
      if (freeDownload) freeDownload.hidden = true;
      const freeOffer = document.getElementById('freeOffer');
      if (freeOffer) freeOffer.hidden = !job?.just_made;
      if (typeof shareFreeVoice === 'function') shareFreeVoice(job);
      if (freeDownload && job?.just_made) generatedPreviewAudio.dataset.downloadNotice = 'freeDownload';
      else delete generatedPreviewAudio.dataset.downloadNotice;
      generatedPreviewAudio.src = audioUrl;
      generatedPreviewAudio.load();
      mountDockRating(job);
      generatedPreviewAudio.addEventListener('canplaythrough', function autoPlayHandler() {
        generatedPreviewAudio.removeEventListener('canplaythrough', autoPlayHandler);
        generatedPreviewAudio.play().catch(() => {});
      });

      if (generatedAudioMeta) {
        const meta = [];
        if (voiceTier) meta.push(formatTierLabel(voiceTier));
        // The real length and what it cost, beside the estimate shown before.
        const seconds = Number(job?.duration_seconds || 0);
        if (seconds > 0) {
          meta.push(formatQuotaText(i18n.generated_audio_charged, {
            duration: Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0'),
            credits: formatNumber(seconds * {{ \App\Support\Credits::PER_SECOND }}),
          }));
        }
        meta.push(i18n.generated_audio_ready);
        // A free voice has nothing to say here but the speaker's name, which is all phones have room for (.audio-meta-more).
        const more = document.createElement('span');
        if (job?.is_demo_history) more.className = 'audio-meta-more';
        more.textContent = ' - ' + meta.join(' - ');
        generatedAudioMeta.replaceChildren(`${i18n.speaker_prefix} ${voiceLabel}`, more);
      }
      // The finished voice says so when its sound environment could not be added.
      if (job?.note) showFormMessage('note', String(job.note));
    }

    // Phones: the row of tabs slides until the open section's tab is in the middle.
    function showActiveTab(glide) {
      const tab = dashboardNavLinks.find(function(link) { return link.classList.contains('active'); });
      const row = tab?.parentElement;
      if (row && row.scrollWidth > row.clientWidth + 1) {
        const rowBox = row.getBoundingClientRect();
        const tabBox = tab.getBoundingClientRect();
        const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        row.scrollBy({ left: (tabBox.left + tabBox.width / 2) - (rowBox.left + rowBox.width / 2), behavior: glide && !calm ? 'smooth' : 'auto' });
      }
      menuEdges();
    }

    // opening: the page is only being opened. The row is put in place at once, and again when the
    // page's font has arrived: the tabs change width then, and a glide still under way ended beside
    // the tab. Not once the member has touched the row.
    function setActiveDashboardSection(sectionId, opening = false) {
      // A live call belongs to its section: leaving it hangs up, so no agent is left talking unseen.
      if (window.__agOnCall && sectionId !== 'voiceAgentSection') document.querySelector('#voiceAgentSection [data-ag-call]')?.click();
      dashboardNavLinks.forEach(function(link) {
        const targetId = String(link.getAttribute('href') || '').replace(/^#/, '');
        link.classList.toggle('active', targetId === sectionId);
      });
      dashboardSections.forEach(function(section) {
        section.classList.toggle('active', section.id === sectionId);
      });
      showActiveTab(!opening);
      if (opening && document.fonts?.ready) {
        let touched = false;
        ['pointerdown', 'wheel', 'keydown'].forEach(function(type) {
          window.addEventListener(type, function() { touched = true; }, { once: true, passive: true });
        });
        document.fonts.ready.then(function() { if (!touched) showActiveTab(false); });
      }
    }

    // Phones: the row of tabs fades at whichever edge has more tabs behind it.
    function menuEdges() {
      const list = document.querySelector('.dashboard-menu-list');
      if (!list) return;
      const box = list.getBoundingClientRect();
      let left = false, right = false;
      Array.from(list.children).forEach(function(item) {
        const r = item.getBoundingClientRect();
        if (!r.width) return;
        if (r.left < box.left - 4) left = true;
        if (r.right > box.right + 4) right = true;
      });
      list.classList.toggle('tabs-more-left', left);
      list.classList.toggle('tabs-more-right', right);
    }
    (function() {
      const list = document.querySelector('.dashboard-menu-list');
      if (!list) return;
      let frame = 0;
      const later = function() { if (!frame) frame = requestAnimationFrame(function() { frame = 0; menuEdges(); }); };
      list.addEventListener('scroll', later, { passive: true });
      window.addEventListener('resize', later);
      window.addEventListener('load', later);
    })();

    // Phones: a section chosen from the row starts just under it, not wherever the last one was scrolled to.
    function showSectionTop(sectionId) {
      const menu = document.querySelector('.dashboard-menu');
      const section = document.getElementById(sectionId);
      if (!menu || !section || getComputedStyle(menu).position !== 'sticky') return;
      const menuTop = parseFloat(getComputedStyle(menu).top) || 0;
      if (menu.getBoundingClientRect().top > menuTop + 1) return; // the row isn't held yet: the section is already in view under it
      const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      const to = window.scrollY + section.getBoundingClientRect().top - menuTop - menu.offsetHeight - 12;
      window.scrollTo({ top: Math.max(0, to), behavior: calm ? 'auto' : 'smooth' });
    }

    // The names the demo page gave its parts: links made while there was one still open the right section.
    const oldSectionNames = { 'voice-agent': 'voiceAgentSection', 'voice-design': 'voiceDesignSection', 'speech-to-text': 'transcribeSection', 'dub': 'dubVideoSection' };
    function sectionInAddress() {
      const name = String(window.location.hash || '').replace(/^#/, '');
      return oldSectionNames[name] || name;
    }

    function syncSectionFromHash(scroll = false) {
      const hashSectionId = sectionInAddress();
      if (!validDashboardSectionIds.includes(hashSectionId)) {
        return false;
      }

      setActiveDashboardSection(hashSectionId);

      if (window.localStorage) {
        window.localStorage.setItem('dashboard_active_section', hashSectionId);
      }

      if (scroll) {
        const section = document.getElementById(hashSectionId);
        section?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }

      return true;
    }

    function renderVoiceOptions() {
      const lang = normalizeLanguage(targetLanguage?.value || 'ar');
      const voiceLang = voiceLanguageOf(lang);
      const raw = Array.isArray(voiceCatalog?.[voiceLang]) ? voiceCatalog[voiceLang] : [];
      const voices = sortVoices(raw);
      const remembered = String(preferredVoiceKeyByLanguage[lang] || '').trim();
      const defaultVoiceKey = String(defaultVoiceKeyByLanguage?.[voiceLang] || '').trim();
      const current = String(remembered || defaultVoiceKey || '').trim();
      if (!voiceSelect) return;
      voiceSelect.innerHTML = '';

      // The member's designed voices come first, then their cloned ones, whatever
      // the language: each speaks the script it is given.
      if ((designedVoices || []).length > 0) {
        const group = document.createElement('optgroup');
        group.label = designedVoiceGroupLabel;
        for (const dv of designedVoices) {
          const opt = document.createElement('option');
          opt.value = dv.key;
          opt.textContent = `${dv.name} (${designedVoiceBadge})`;
          // Played, pictured and labelled in the voice library like the stock speakers.
          if (dv.preview) opt.dataset.preview = dv.preview;
          if (dv.avatar) opt.dataset.avatar = dv.avatar;
          if (dv.tag) opt.dataset.dialect = dv.tag;
          group.appendChild(opt);
        }
        voiceSelect.appendChild(group);
      }

      const matchingCloned = clonedVoices || [];
      if (matchingCloned.length > 0) {
        const group = document.createElement('optgroup');
        group.label = clonedVoiceGroupLabel;
        for (const cv of matchingCloned) {
          const opt = document.createElement('option');
          opt.value = cv.key;
          opt.textContent = `${cv.name} (${clonedVoiceBadge})`;
          if (clonedVoiceSpeaks[cv.language_code]) opt.dataset.dialect = clonedVoiceSpeaks[cv.language_code];
          group.appendChild(opt);
        }
        voiceSelect.appendChild(group);
      }

      if (!voices.length && !matchingCloned.length && !(designedVoices || []).length) {
        voiceSelect.innerHTML = '<option value="">' + i18n.no_speakers + '</option>';
        preferredVoiceKeyByLanguage[lang] = '';
        return;
      }

      // Built-in voices
      if (voices.length) {
        const builtInGroup = document.createElement('optgroup');
        builtInGroup.label = pageLocale === 'ar' ? 'الأصوات المتاحة' : 'Available Voices';
        for (const voice of voices) {
          const option = document.createElement('option');
          option.value = voice.key;
          option.textContent = voiceDisplayLabel(voice);
          option.dataset.avatar = voice.avatar || '';
          builtInGroup.appendChild(option);
        }
        voiceSelect.appendChild(builtInGroup);
      }

      // Select appropriate default
      const allKeys = [...(designedVoices || []).map(d => d.key), ...matchingCloned.map(c => c.key), ...voices.map(v => v.key)];
      if (allKeys.includes(current)) voiceSelect.value = current;
      else voiceSelect.value = allKeys[0] || '';
      preferredVoiceKeyByLanguage[lang] = String(voiceSelect.value || '').trim();
    }

    // What is said: tags such as [whispering] or <ضحكة> are directions, not words.
    function saidIn(value) {
      return String(window.ListenDialogue?.words(value) ?? value).replace(/<[^<>\n]{1,40}>|\[[^\[\]\n]{1,40}\]/g, ' ');
    }
    // Its language; none ('') while there is no word yet (a number, an emoji, only a tag): what is chosen stays.
    function textLanguage(value) {
      const said = saidIn(value);
      return /\p{L}/u.test(said) ? detectSourceLanguage(said) : '';
    }
    // Whether the studio speaks it on this plan; without translation the voice follows the text only then.
    function speaksLanguage(language) {
      const option = Array.from(targetLanguage?.options || []).find((opt) => opt.value === language);
      return Boolean(option) && !option.disabled;
    }

    // Without translation the voices follow the text as it comes, so nothing changes any more when the
    // button is pressed: at once for a ready or pasted text, at a pause while typing. An English word
    // or two may open an Arabic text, so for those it waits until the box is left.
    let followTextTimer = 0;
    const languageNote = document.getElementById('languageNote');
    function followText() {
      clearTimeout(followTextTimer);
      if (languageNote) languageNote.hidden = true;
      if (!syncLanguageToCurrentTextWhenTranslationOff()) return;
      dialogueMode?.settle();
      refreshCreditLive();
    }
    contentInput?.addEventListener('input', function(event) {
      clearTimeout(followTextTimer);
      if (languageNote && !contentInput.value.trim()) languageNote.hidden = true;
      const typing = /^(insertText|insertCompositionText|insertLineBreak|insertReplacementText|delete|history)/.test(String(event.inputType || ''));
      if (!typing) { followText(); return; }
      followTextTimer = setTimeout(function() {
        const words = String(contentInput.value || '').match(/\p{L}{2,}/gu) || [];
        if (words.length >= 3 || textLanguage(contentInput.value) === 'ar') followText();
      }, 600);
    });
    // Left by a press on something else, such as Generate: the page moves only once the press is over,
    // or the button would slip away from under it.
    let pressing = false;
    document.addEventListener('mousedown', function() { pressing = true; }, true);
    ['mouseup', 'dragend'].forEach((type) => document.addEventListener(type, function() { pressing = false; }, true));
    contentInput?.addEventListener('change', function() {
      clearTimeout(followTextTimer);
      if (!pressing) { followText(); return; }
      document.addEventListener('mouseup', () => setTimeout(followText, 0), { capture: true, once: true });
    });
    // Another language chosen for a text that will not be translated: said here, before the button is pressed.
    function noteOtherLanguage() {
      clearTimeout(followTextTimer); // their choice stands until they write again
      if (!languageNote) return;
      const text = String(contentInput?.value || '').trim();
      const written = textLanguage(text);
      const chosen = normalizeLanguage(targetLanguage?.value);
      languageNote.hidden = !written || isTranslateEnabled() || textFitsLanguage(written, chosen) || !speaksLanguage(written);
      if (!languageNote.hidden) {
        // A few Arabic words in an English text are enough for an Arabic voice: said as it is.
        const letters = saidIn(text).match(/\p{L}/gu) || [];
        const few = letters.filter((letter) => detectSourceLanguage(letter) === written).length * 2 < letters.length;
        languageNote.textContent = languageNote.dataset[few ? 'patternFew' : 'pattern'].replaceAll(':written', languageLabel(written)).replaceAll(':chosen', languageLabel(chosen));
      }
    }

    function syncLanguageToCurrentTextWhenTranslationOff(fallbackLanguage = null) {
      if (!targetLanguage || !contentInput || isTranslateEnabled()) return false;
      const text = String(contentInput.value || '').trim();
      if (!text) {
        const fallback = fallbackLanguage ? normalizeLanguage(fallbackLanguage) : null;
        if (!fallback || !['ar', 'en'].includes(normalizeLanguage(targetLanguage.value))) return false;
        const currentLanguage = normalizeLanguage(targetLanguage.value);
        if (currentLanguage === fallback) return false;
        rememberCurrentVoiceSelection(currentLanguage);
        keepOwnVoice(fallback);
        targetLanguage.value = fallback;
        renderVoiceOptions();
        renderDialectOptions();
        applyStudioDefaults();
        return true;
      }
      const sourceLanguage = textLanguage(text);
      const currentLanguage = normalizeLanguage(targetLanguage.value);
      // Without translation the voice reads the text as written: follow its language
      // when the plan can speak it.
      if (!sourceLanguage || textFitsLanguage(sourceLanguage, currentLanguage) || !speaksLanguage(sourceLanguage)) return false;
      rememberCurrentVoiceSelection(currentLanguage);
      keepOwnVoice(sourceLanguage);
      targetLanguage.value = sourceLanguage;
      renderVoiceOptions();
      renderDialectOptions();
      applyStudioDefaults();
      return true;
    }

    function restorePreferredTranslationLanguage() {
      if (!targetLanguage || !isTranslateEnabled()) return false;
      const currentLanguage = normalizeLanguage(targetLanguage.value);
      let desiredLanguage = normalizeLanguage(preferredTranslateLanguage);
      // No language chosen yet: never the one the text is already in.
      if (!translateLanguageChosen && desiredLanguage === textLanguage(contentInput?.value || '')) desiredLanguage = oppositeLanguage(desiredLanguage);
      if (currentLanguage === desiredLanguage) return false;
      rememberCurrentVoiceSelection(currentLanguage);
      keepOwnVoice(desiredLanguage);
      targetLanguage.value = desiredLanguage;
      renderVoiceOptions();
      renderDialectOptions();
      applyStudioDefaults();
      return true;
    }

    function updateTranslateHint() {
      if (!translateSelect || !translateHint) return;
      translateHint.textContent = translateSelect.value === '1'
        ? i18n.translate_enabled_hint
        : i18n.translate_disabled_hint;
    }

    function formatQuotaText(template, replacements) {
      let text = String(template || '');
      Object.entries(replacements || {}).forEach(function(entry) {
        const [key, value] = entry;
        text = text.replace(':' + key, String(value));
      });

      return text;
    }

    function remainingQuota(total, used) {
      return Math.max(0, Number(total || 0) - Number(used || 0));
    }

    function meterWidthFromUsedPercent(percent) {
      return `${Math.max(0, 100 - Number(percent || 0))}%`;
    }

    // The credits left drop live as the text grows, by what this voice will
    // cost: 15 credits a second of audio, the length estimated as the server
    // estimates and reserves it (js/audio-estimate.js), from the text, the
    // voice's tier and the pace. The real audio length decides the final charge.
    let creditLiveShown = null;
    let onEstimate = null; // what else follows the price of the text (the free characters' notices)
    // A dialogue and a voice of the member's own are always premium, whatever the plan's voices are.
    function alwaysPremium() {
      const key = String(voiceSelect?.value || '');
      return document.getElementById('dialogueSelect')?.value === '1'
        || [...clonedVoices, ...designedVoices].some(function (entry) { return String(entry.key) === key; });
    }
    function estimateTier() {
      if (alwaysPremium()) return 'hd';
      const key = String(voiceSelect?.value || '');
      const list = voiceCatalog?.[voiceLanguageOf(normalizeLanguage(targetLanguage?.value || 'ar'))];
      const voice = (Array.isArray(list) ? list : []).find(function (v) { return String(v?.key) === key; });

      return String(voice?.tier || 'standard');
    }
    function estimateCreditsFor(text) {
      if (!window.ListenAudioEstimate) return 0;
      const tier = estimateTier();
      const field = function (id) { return String(document.getElementById(id)?.value || ''); };

      // A standard voice is always read at the normal pace and plainly.
      return window.ListenAudioEstimate.credits(text, tier === 'hd' ? {
        tier: tier,
        speed: Number(field('speed') || 1),
        performance_style: field('performance_style'),
        emotion: field('emotion'),
        dialect: field('dialect'),
        style_prompt: field('style_prompt'),
      } : { tier: tier });
    }
    function refreshCreditLive() {
      const box = document.getElementById('creditLive');
      const valueEl = document.getElementById('creditLiveValue');
      const labelEl = document.getElementById('creditLiveLabel');
      const input = document.getElementById('contentTextarea');
      const cost = estimateCreditsFor(input ? input.value : '');
      const estimateEl = document.getElementById('audioEstimate');
      if (estimateEl) {
        // 15 credits buy a second of audio (900 a minute).
        const seconds = Math.round(cost / ({{ \App\Support\Credits::PER_MINUTE }} / 60));
        estimateEl.textContent = cost <= 0 ? '' : formatQuotaText(@json(empty($demoInvite) ? __('ui.dashboard.estimate_line') : __('ui.demo_invite.estimate')), {
          duration: Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0'),
          credits: formatNumber(cost),
        });
      }
      onEstimate?.();
      if (!box || !valueEl || !labelEl) return;
      const remaining = Number(box.dataset.remaining || 0);
      const after = remaining - cost;
      box.classList.toggle('is-spending', cost > 0 && after >= 0);
      box.classList.toggle('is-short', cost > 0 && after < 0);
      // "Add credits" beside the balance while there are none, or not enough for this text.
      const addCredits = document.getElementById('creditAddBtn');
      if (addCredits) {
        const waiting = document.getElementById('creditPendingTag');
        addCredits.hidden = !(remaining <= 0 || (cost > 0 && after < 0)) || Boolean(waiting && !waiting.hidden);
      }
      labelEl.textContent = cost <= 0
        ? @json(__('ui.dashboard.credits_left_label'))
        : (after < 0 ? @json(__('ui.dashboard.credits_not_enough')) : @json(__('ui.dashboard.credits_after_this_voice')));
      const target = Math.max(0, after);
      const from = creditLiveShown === null ? target : creditLiveShown;
      creditLiveShown = target;
      if (from === target || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        valueEl.textContent = formatNumber(target);
        return;
      }
      const started = performance.now();
      const step = function (now) {
        const t = Math.min(1, (now - started) / 260);
        const eased = 1 - Math.pow(1 - t, 3);
        if (creditLiveShown !== target) return;
        valueEl.textContent = formatNumber(Math.round(from + (target - from) * eased));
        if (t < 1) requestAnimationFrame(step);
      };
      requestAnimationFrame(step);
    }

    function updateUsagePanel(usage) {
      if (!usage || typeof usage !== 'object') return;
      const requestsUnlimited = Boolean(usage.requests_unlimited);
      if (usageCharsText) usageCharsText.textContent = formatQuotaText(i18n.chars_remaining_of_total, {
        remaining: formatNumber(remainingQuota(usage.plan_chars, usage.total_chars)),
        total: formatNumber(usage.plan_chars),
      });
      if (usageRequestsText) usageRequestsText.textContent = requestsUnlimited
        ? formatQuotaText(i18n.used_requests_of_unlimited, { used: formatNumber(usage.total_requests) })
        : formatQuotaText(i18n.requests_remaining_of_total, {
          remaining: formatNumber(remainingQuota(usage.plan_requests, usage.total_requests)),
          total: formatNumber(usage.plan_requests),
        });
      const minutesText = document.getElementById('usageMinutesText');
      if (minutesText && Number(usage.minutes_limit) > 0) {
        minutesText.textContent = formatQuotaText(@json(__('ui.dashboard.voice_minutes_used')), {
          used: (Number(usage.seconds_used || 0) / 60).toFixed(1),
          total: formatNumber(usage.minutes_limit),
        });
      }
      // The credits left beside the text box.
      const creditLive = document.getElementById('creditLive');
      if (creditLive && usage.remaining_chars !== undefined) {
        creditLive.dataset.remaining = String(usage.remaining_chars);
        refreshCreditLive();
      }
      const creditsLeftEl = document.getElementById('usageCreditsLeft');
      if (creditsLeftEl && usage.remaining_chars !== undefined) creditsLeftEl.textContent = formatNumber(usage.remaining_chars);
      // The gift's number wherever else it is told: beside the plans, and in Plan and settings.
      if (usage.remaining_chars !== undefined) {
        document.querySelectorAll('[data-credits-line]').forEach((el) => { el.textContent = formatQuotaText(el.dataset.creditsLine, { count: formatNumber(usage.remaining_chars) }); });
      }
      // A pack's own lines tell the pack's credits only: once it is used up, 0, and never what a gift has left.
      document.querySelectorAll('[data-credits-pack]').forEach((el) => {
        const left = formatNumber(usage.mode === 'pack' ? usage.remaining_chars : 0);
        el.textContent = formatQuotaText(el.dataset.creditsPack, {
          count: left,
          remaining: left,
          total: formatNumber(el.dataset.packTotal),
        });
      });
      // Extra credits still left, beside the credits and on the month's chips.
      if (usage.extra_chars !== undefined) {
        const extra = Math.max(0, Number(usage.extra_chars) || 0);
        const tag = document.getElementById('creditExtraTag');
        if (tag) {
          tag.hidden = extra <= 0;
          tag.textContent = formatQuotaText(@json(__('ui.extra_credits.extra_tag')), { count: formatNumber(extra) });
        }
        const pendingTag = document.getElementById('creditPendingTag');
        if (pendingTag && extra > 0) pendingTag.hidden = true;
        const chip = document.getElementById('usageExtraChip');
        if (chip) chip.hidden = extra <= 0;
        const chipValue = document.getElementById('usageExtraLeft');
        if (chipValue) chipValue.textContent = formatNumber(extra);
      }
      const minutesLeftEl = document.getElementById('usageMinutesLeft');
      if (minutesLeftEl && usage.remaining_chars !== undefined) {
        minutesLeftEl.textContent = formatNumber(Math.floor(Math.max(0, Number(usage.remaining_chars) || 0) / {{ \App\Support\Credits::PER_MINUTE }}));
      }
      const ring = document.getElementById('usageCreditsRing');
      const ringPercent = document.getElementById('usageCreditsPercent');
      if (ring && usage.chars_percent !== undefined) {
        const p = Math.max(0, Math.min(100, Math.round(Number(usage.chars_percent) || 0)));
        ring.style.setProperty('--p', p);
        ring.classList.toggle('is-high', p >= 80 && p < 95);
        ring.classList.toggle('is-low', p >= 95);
        ring.setAttribute('aria-label', formatQuotaText(@json(__('ui.dashboard.credits_used_percent')), { percent: p }));
        if (ringPercent) ringPercent.textContent = p + '%';
        // The same on phones, where a bar stands in for the ring.
        const bar = document.getElementById('usageBar');
        if (bar) {
          bar.classList.toggle('is-high', p >= 80 && p < 95);
          bar.classList.toggle('is-low', p >= 95);
          if (bar.firstElementChild) bar.firstElementChild.style.width = p + '%';
        }
        const barPercent = document.getElementById('usageBarPercent');
        if (barPercent) barPercent.textContent = p + '%';
      }
      if (usageRequestsMeter) usageRequestsMeter.style.width = meterWidthFromUsedPercent(usage.requests_percent);
      if (kpiRequests) kpiRequests.textContent = formatNumber(usage.total_requests);
      if (kpiChars) kpiChars.textContent = formatNumber(usage.total_chars);
      const todayText = document.getElementById('usageTodayText');
      if (todayText && Number(usage.daily_requests_limit) > 0) {
        todayText.textContent = formatQuotaText(@json(__('ui.pack.today_requests')), {
          used: formatNumber(usage.daily_requests_used),
          limit: formatNumber(usage.daily_requests_limit),
        });
      }
      refreshUsageBox();
    }

    // "Credit usage" is read from what was charged, so it comes from the server again after each voice, as
    // the page would show it; the last one asked for counts. Open or closed, it stays as it is.
    let usageBoxAsked = 0;
    let usageBoxTimer = 0;
    function refreshUsageBox() {
      const place = document.querySelector('[data-usage-box]');
      if (!place) return;
      const asked = ++usageBoxAsked;
      clearTimeout(usageBoxTimer);
      usageBoxTimer = setTimeout(async function () {
        let data = null;
        try {
          const response = await fetch(@json(route('dashboard.usage-breakdown')), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            cache: 'no-store',
          });
          data = response.ok ? await response.json() : null;
        } catch (error) {
          // No connection for a moment: the next voice asks again.
        }
        if (asked === usageBoxAsked && typeof data?.html === 'string') showUsageBox(place, data.html);
      }, 200);
    }

    function showUsageBox(place, html) {
      const holder = document.createElement('template');
      holder.innerHTML = html;
      const next = holder.content.querySelector('#usage-breakdown');
      const now = document.getElementById('usage-breakdown');
      const jump = document.querySelector('[data-usage-jump]');
      if (jump) {
        // Nothing used after all (the first voice failed, and its credits came back): no box, and no link to it.
        if (next) jump.setAttribute('href', '#usage-breakdown'); else jump.removeAttribute('href');
        jump.hidden = !next;
      }
      if (!next || !now) {
        place.replaceChildren(...(next ? [next] : []));
        return;
      }
      const items = now.querySelector('.us-items');
      const summary = items?.querySelector('summary');
      const scrolled = now.querySelector('.us-table-wrap')?.scrollTop || 0;
      const focused = Boolean(summary) && document.activeElement === summary;
      if (items?.open) next.querySelector('.us-items')?.setAttribute('open', '');
      now.classList.add('is-fresh');
      now.replaceChildren(...next.childNodes);
      const wrap = now.querySelector('.us-table-wrap');
      if (wrap && items?.open) wrap.style.animation = 'none';
      if (wrap) wrap.scrollTop = scrolled;
      if (focused) now.querySelector('.us-items > summary')?.focus({ preventScroll: true });
    }

    function updateStats(stats) {
      if (!stats || typeof stats !== 'object') return;
      if (statProcessing) statProcessing.textContent = formatNumber(stats.processing);
      if (statDone) statDone.textContent = formatNumber(stats.done);
      if (statFailed) statFailed.textContent = formatNumber(stats.failed);
      if (kpiTotal) kpiTotal.textContent = formatNumber(stats.total);
    }

    function isDemoHistoryJob(job) {
      return Boolean(job?.is_demo_history);
    }

    function resolveJobKey(job) {
      const explicit = String(job?.row_key || '').trim();
      if (explicit) return explicit;
      const rawId = String(job?.id ?? '').trim();
      if (!rawId) return '';
      return (isDemoHistoryJob(job) ? 'demo:' : 'audio:') + rawId;
    }

    function normalizeJob(job) {
      if (!job || typeof job !== 'object') return null;
      const normalized = { ...job };
      normalized.is_demo_history = isDemoHistoryJob(normalized);
      normalized.row_key = resolveJobKey(normalized);
      if (!String(normalized.status || '').trim()) {
        normalized.status = 'done';
      }
      return normalized;
    }

    function sortAllJobsByNewest() {
      allJobs.sort(function(a, b) {
        const aTs = Number(a?.created_at_ts || 0);
        const bTs = Number(b?.created_at_ts || 0);
        if (aTs !== bTs) return bTs - aTs;

        const aId = Number(String(a?.id ?? '').replace(/[^\d]/g, '') || 0);
        const bId = Number(String(b?.id ?? '').replace(/[^\d]/g, '') || 0);
        return bId - aId;
      });
    }

    // ── History: one row per voice ─────────────────────────────────────────────
    const HX_ICON = {
      play: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l10.5-6.5z"/></svg>',
      pause: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5h3.5v14H7zM13.5 5H17v14h-3.5z"/></svg>',
      more: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg>',
      bin: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>',
      retry: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 0 1 13.7-5.7L20 8.5M20 4v4.500h-4.500M20 12a8 8 0 0 1-13.7 5.7L4 15.500M4 20v-4.500h4.500"/></svg>',
      sliders: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/></svg>',
      download: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>',
      share: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7 8l5-5 5 5M5 13v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6"/></svg>',
    };
    const hxLocale = String(i18n.history_locale || 'en') + '-u-nu-latn';
    const hxCalm = () => Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    const hxPhone = () => Boolean(window.matchMedia && window.matchMedia('(max-width: 640px)').matches);
    let hxQuery = '';
    let hxSearchTimer = null;
    let hxMenu = null;
    const hxTools = document.getElementById('hxTools');
    const hxSearch = document.getElementById('hxSearch');
    const hxSearchClear = document.getElementById('hxSearchClear');

    function hxFormat(date, options) {
      try { return new Intl.DateTimeFormat(hxLocale, options).format(date); } catch (e) { return ''; }
    }

    // The day a voice was made, as the list groups it: today, yesterday, the last seven days, this month, then by month.
    function hxGroupOf(ts) {
      if (!ts) return { key: '', label: '' };
      const made = new Date(ts * 1000);
      const now = new Date();
      const dayOf = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
      const days = Math.round((dayOf(now) - dayOf(made)) / 86400000);
      if (days <= 0) return { key: 'today', label: i18n.history_today };
      if (days === 1) return { key: 'yesterday', label: i18n.history_yesterday };
      if (days < 7) return { key: 'week', label: i18n.history_this_week };
      if (made.getFullYear() === now.getFullYear() && made.getMonth() === now.getMonth()) return { key: 'month', label: i18n.history_this_month };
      return { key: 'm' + made.getFullYear() + '-' + made.getMonth(), label: hxFormat(made, { month: 'long', year: 'numeric' }) };
    }

    // Its time on a 24-hour clock today and yesterday, its date before that; the whole date and time on hover.
    function hxWhen(job, groupKey) {
      const ts = Number(job?.created_at_ts || 0);
      if (!ts) return { short: String(job?.created_human || i18n.just_now), full: '', iso: '' };
      const made = new Date(ts * 1000);
      const time = hxFormat(made, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
      const short = groupKey === 'today' || groupKey === 'yesterday' ? time : hxFormat(made, { day: 'numeric', month: 'short' });
      const full = hxFormat(made, { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
      return { short: short || time, full: full, iso: made.toISOString() };
    }

    function hxLength(job) {
      const seconds = Math.round(Number(job?.duration_seconds || 0));
      return seconds > 0 ? Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0') : '';
    }

    // Search: any case, Arabic with or without its marks and its several alefs.
    function hxFold(value) {
      return String(value || '').toLowerCase().normalize('NFKD')
        .replace(/[̀-ͯؐ-ًؚ-ٰٟـ]/g, '')
        .replace(/[آأإٱ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي')
        .replace(/\s+/g, ' ').trim();
    }

    function hxMatches(job, words) {
      const haystack = hxFold([
        job?.title, job?.text_preview, job?.text_excerpt,
        cleanSpeakerLabel(job?.voice_label || ''),
        languageLabel(job?.source_language), languageLabel(job?.target_language),
        '#' + String(job?.display_number ?? ''),
      ].join(' '));
      return words.every((word) => haystack.includes(word));
    }

    function hxVisibleJobs() {
      const words = hxFold(hxQuery).split(' ').filter(Boolean);
      return words.length ? allJobs.filter((job) => hxMatches(job, words)) : allJobs;
    }

    function renderJobRow(job, preloadAudio = false, groupKey = '') {
      const isDemoHistory = isDemoHistoryJob(job);
      const jobKey = resolveJobKey(job);
      const status = String(job?.status || 'processing').toLowerCase();
      const statusClass = ['queued', 'processing', 'done', 'failed'].includes(status) ? status : 'processing';
      const sourceLanguageCode = String(job?.source_language || '-');
      const targetLanguageCode = String(job?.target_language || '-');
      const sourceLanguage = escapeHtml(languageLabel(sourceLanguageCode));
      const targetLanguageValue = escapeHtml(languageLabel(targetLanguageCode));
      const voiceLabelValue = cleanSpeakerLabel(job?.voice_label || i18n.default_speaker);
      const voiceLabel = escapeHtml(voiceLabelValue);
      const voiceTierValue = String(job?.voice_tier || i18n.standard).trim();
      const voiceTier = escapeHtml(voiceTierValue);
      const textExcerpt = escapeHtml(job?.text_excerpt || job?.title || i18n.preview);
      const errorMessage = escapeHtml(job?.error_message || i18n.generation_failed);
      const audioUrl = job?.audio_url ? escapeHtml(job.audio_url) : '';
      const displayNumber = escapeHtml(String(job?.display_number ?? job?.id ?? 0));
      const when = hxWhen(job, groupKey);
      const length = hxLength(job);

      // The words of the voice lead the row: its title, else the start of its text.
      const preview = String(job?.title || job?.text_preview || job?.text_excerpt || '').trim();
      const cardTitle = (preview ? escapeHtml(preview) : escapeHtml(i18n.preview))
        + (isDemoHistory ? ' <span class="history-source-badge">' + escapeHtml(i18n.demo_paid_tag) + '</span>' : '');
      const translated = Boolean(job?.translate) && sourceLanguageCode !== '-' && sourceLanguageCode !== targetLanguageCode;
      const languageLine = (translated ? sourceLanguage + ' <span class="hx-arrow" aria-hidden="true">→</span> ' : '') + targetLanguageValue;
      const timeTag = '<time' + (when.iso ? ' datetime="' + escapeHtml(when.iso) + '" title="' + escapeHtml(when.full) + '"' : '') + '><bdi dir="ltr">' + escapeHtml(when.short) + '</bdi></time>';

      let play = '<span class="hx-play is-making" aria-hidden="true"><span class="hx-spin"></span></span>';
      let state = '<p class="hx-state is-making">' + escapeHtml(i18n.history_making) + '</p>';
      if (audioUrl) {
        play = '<button type="button" class="hx-play" data-hx-play aria-label="' + escapeHtml(i18n.history_play) + '">' + HX_ICON.play + '</button>';
        state = '';
      } else if (statusClass === 'failed') {
        play = '<span class="hx-play is-failed" aria-hidden="true">!</span>';
        state = '<p class="hx-state is-failed" dir="auto">' + errorMessage + '</p>';
      }

      // "Did this sound right?": on every voice that plays, not on one being made or one that failed.
      const rateable = audioUrl && statusClass !== 'failed' && statusClass !== 'processing' && statusClass !== 'queued';
      const deleteSource = isDemoHistory ? 'demo' : 'audio';
      let actions = '';
      if (audioUrl) {
        // The player's own download button is moved here once the player is built (placeHistoryDownloads).
        actions = (rateable ? '<div class="hx-rating" data-rating-slot></div>' : '<span></span>')
          + '<span class="hx-download" data-hx-download></span>'
          + '<button type="button" class="hx-ic hx-more" data-hx-more aria-haspopup="menu" aria-expanded="false" aria-label="' + escapeHtml(i18n.history_more) + '" title="' + escapeHtml(i18n.history_more) + '">' + HX_ICON.more + '</button>'
          + '<div class="hx-open"><div class="hx-open-in">'
          + '<div class="hx-player">' + '<audio controls preload="' + (preloadAudio ? 'auto' : 'none') + '" src="' + audioUrl + '" data-download-language="' + escapeHtml(targetLanguageCode) + '" data-download-text="' + textExcerpt + '" data-download-speaker="' + voiceLabel + '" data-download-quality="' + voiceTier + '"></audio>' + '</div>'
          + (rateable ? '<div class="hx-rating hx-rating-open" data-rating-slot></div>' : '')
          + '</div></div>';
      } else if (statusClass === 'failed') {
        // "Try again" fills the studio with this voice's settings; it never makes the voice by itself.
        const retry = job?.can_reuse_settings && job?.reuse_url
          ? '<a class="job-reuse-btn hx-retry" href="' + escapeHtml(job.reuse_url) + '" title="' + escapeHtml(i18n.history_try_again) + '">' + HX_ICON.retry + '<span>' + escapeHtml(i18n.history_try_again) + '</span></a>'
          : '';
        actions = '<div class="hx-rc">' + retry + '</div>'
          + '<button type="button" class="hx-ic hx-is-delete job-delete-btn" data-action="delete-job" data-job-source="' + deleteSource + '" data-job-id="' + Number(job?.id || 0) + '" aria-label="' + escapeHtml(i18n.delete) + '" title="' + escapeHtml(i18n.delete) + '">' + HX_ICON.bin + '</button>';
      }

      return '<li class="hx-card" data-job-status="' + statusClass + '" data-job-key="' + escapeHtml(jobKey) + '" data-job-id="' + escapeHtml(String(job?.id ?? '')) + '" data-job-data="' + escapeHtml(JSON.stringify(job)) + '">' +
        '<span class="hx-num">#' + displayNumber + '</span>' +
        play +
        '<div class="hx-main"><h2 class="hx-title" dir="auto">' + cardTitle + '</h2>' +
          '<p class="hx-meta"><span>' + voiceLabel + '</span><span class="hx-m-lang"> · ' + languageLine + '</span>' + (length ? ' · <bdi dir="ltr">' + length + '</bdi>' : '') + ' · ' + timeTag + '</p>' +
          state +
        '</div>' +
        '<span class="hx-c hx-who" title="' + voiceLabel + '">' + voiceLabel + '</span>' +
        '<span class="hx-c">' + languageLine + '</span>' +
        '<span class="hx-c"><bdi dir="ltr">' + length + '</bdi></span>' +
        '<span class="hx-c">' + timeTag + '</span>' +
        actions +
      '</li>';
    }

    // The player builds its own small download button; in a row it sits with the other actions, as an
    // icon. It is the same button, so the file types, the busy state and the app's "save or share" all
    // work as they do anywhere else.
    function placeHistoryDownloads() {
      if (!jobsTableBody) return;
      jobsTableBody.querySelectorAll('.hx-card').forEach(function(card) {
        const slot = card.querySelector('[data-hx-download]');
        if (!slot || slot.firstElementChild) return;
        const button = card.querySelector('.hx-player .custom-audio-menu');
        if (!button) return;
        slot.appendChild(button);
      });
      // The length of each voice is known already: it shows before the file is fetched.
      jobsTableBody.querySelectorAll('.hx-card[data-job-data]').forEach(function(card) {
        const end = card.querySelector('.hx-player .custom-audio-time.end');
        if (!end || end.textContent !== '0:00') return;
        let seconds = 0;
        try { seconds = Math.round(Number(JSON.parse(card.getAttribute('data-job-data'))?.duration_seconds || 0)); } catch (e) {}
        if (seconds > 0) end.textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
      });
    }

    function loadJobsFromTable() {
      const rows = jobsTableBody.querySelectorAll('[data-job-data]');
      const mergedJobs = [];
      rows.forEach(function(row) {
        try {
          const data = JSON.parse(row.getAttribute('data-job-data'));
          const normalized = normalizeJob(data);
          if (normalized && normalized.id !== undefined && normalized.id !== null) {
            mergedJobs.push(normalized);
          }
        } catch (e) {}
      });

      if (Array.isArray(demoHistoryJobs)) {
        demoHistoryJobs.forEach(function(job) {
          const normalized = normalizeJob(job);
          if (!normalized || normalized.id === undefined || normalized.id === null) return;
          normalized.is_demo_history = true;
          normalized.row_key = resolveJobKey(normalized);
          mergedJobs.push(normalized);
        });
      }

      const uniqueJobs = new Map();
      mergedJobs.forEach(function(job) {
        const key = resolveJobKey(job);
        if (!key || uniqueJobs.has(key)) return;
        uniqueJobs.set(key, job);
      });
      allJobs = Array.from(uniqueJobs.values());
      sortAllJobsByNewest();
    }

    function renderJobsPage() {
      if (!jobsTableBody) return;
      const listed = hxVisibleJobs();
      const totalLoaded = listed.length;
      const totalPages = Math.ceil(totalLoaded / jobsPerPage) || 1;
      if (jobsCurrentPage > totalPages) jobsCurrentPage = totalPages;
      const start = (jobsCurrentPage - 1) * jobsPerPage;
      const end = start + jobsPerPage;
      const pageJobs = listed.slice(start, end);

      closeHxMenu(false, true);
      // The voice that is playing goes on playing through a redraw (a search, a voice that finished).
      const openRow = jobsTableBody.querySelector('.hx-card.is-open');
      if (openRow) openRow.remove();

      jobsTableBody.innerHTML = '';
      const historyPlans = document.getElementById('historyPlans');
      if (historyPlans) historyPlans.hidden = allJobs.length > 0;
      if (allJobs.length === 0) {
        jobsTableBody.innerHTML = '<li id="jobsEmptyRow" class="hx-empty">' + escapeHtml(i18n.no_jobs_yet) + '</li>';
      } else if (pageJobs.length === 0) {
        jobsTableBody.innerHTML = '<li class="hx-empty">' + escapeHtml(i18n.history_no_results) + '<br><button type="button" class="btn" data-hx-clear>' + escapeHtml(i18n.history_clear_search) + '</button></li>';
      } else {
        // The newest finished voice loads ahead, so it plays at once; the others wait for a click.
        const newestReady = allJobs.find((job) => String(job?.status || '') === 'done' && job?.audio_url);
        const newestReadyKey = newestReady ? resolveJobKey(newestReady) : '';
        let lastGroup = null;
        pageJobs.forEach(function(job) {
          const group = hxGroupOf(Number(job?.created_at_ts || 0));
          if (group.label && group.key !== lastGroup) {
            jobsTableBody.insertAdjacentHTML('beforeend', '<li class="hx-group">' + escapeHtml(group.label) + '</li>');
          }
          lastGroup = group.key;
          jobsTableBody.insertAdjacentHTML('beforeend', renderJobRow(job, resolveJobKey(job) === newestReadyKey, group.key));
        });
      }

      if (openRow) {
        const key = openRow.getAttribute('data-job-key') || '';
        const fresh = key ? jobsTableBody.querySelector('.hx-card[data-job-key="' + escapeCss(key) + '"]') : null;
        const job = allJobs.find((j) => resolveJobKey(j) === key);
        const oldAudio = openRow.querySelector('audio');
        if (fresh && job && job.audio_url && oldAudio && oldAudio.getAttribute('src') === String(job.audio_url)) {
          openRow.setAttribute('data-job-data', fresh.getAttribute('data-job-data'));
          fresh.replaceWith(openRow);
        } else if (oldAudio) {
          oldAudio.pause();
        }
      }

      if (jobsCount) {
        if (allJobs.length === 0) {
          jobsCount.textContent = ''; // the list itself says that nothing is there
        } else if (hxQuery.trim()) {
          jobsCount.textContent = i18n.history_found.replace(':count', formatNumber(totalLoaded)).replace(':total', formatNumber(allJobs.length));
        } else {
          const showingFrom = start + 1;
          const showingTo = Math.min(end, totalLoaded);
          jobsCount.textContent = i18n.showing_range
            .replace(':from', String(showingFrom))
            .replace(':to', String(showingTo))
            .replace(':total', formatNumber(totalLoaded))
            .replace(':label', i18n.voices);
        }
      }
      if (hxTools) hxTools.hidden = allJobs.length === 0 && !hxQuery;
      renderPagination(totalPages);
      if (window.initCustomAudioPlayers) window.initCustomAudioPlayers();
      placeHistoryDownloads();
      mountHistoryRatings();
    }

    function mountHistoryRatings() {
      if (!jobsTableBody || !window.ListenRating) return;
      jobsTableBody.querySelectorAll('.hx-card [data-rating-slot]').forEach(function(slot) {
        if (slot.firstElementChild) return;
        let job = null;
        try { job = JSON.parse(slot.closest('.hx-card').getAttribute('data-job-data')); } catch (e) {}
        if (!job || !job.id) return;
        window.ListenRating.mount(slot, { kind: isDemoHistoryJob(job) ? 'demo' : 'audio', id: Number(job.id), rating: job.rating || null });
      });
    }

    // The row's play button plays the studio's player that opens under its words; one row is open at a time.
    function hxShowPlaying(row, playing) {
      row.classList.toggle('is-playing', playing);
      const button = row.querySelector('[data-hx-play]');
      if (!button) return;
      button.innerHTML = playing ? HX_ICON.pause : HX_ICON.play;
      button.setAttribute('aria-label', playing ? i18n.history_pause : i18n.history_play);
    }

    function hxOpenRow(row) {
      jobsTableBody.querySelectorAll('.hx-card.is-open').forEach(function(other) {
        if (other === row) return;
        other.classList.remove('is-open');
        hxShowPlaying(other, false);
      });
      row.classList.add('is-open');
    }

    ['play', 'pause', 'ended', 'error'].forEach(function(type) {
      jobsTableBody?.addEventListener(type, function(e) {
        const audio = e.target;
        if (!(audio instanceof HTMLMediaElement)) return;
        const row = audio.closest('.hx-card');
        if (!row) return;
        if (type === 'play') hxOpenRow(row);
        hxShowPlaying(row, type === 'play');
      }, true);
    });

    // ── Search ──

    function hxApplySearch(value, focus) {
      hxQuery = String(value || '');
      if (hxSearch && hxSearch.value !== hxQuery) hxSearch.value = hxQuery;
      if (hxSearchClear) hxSearchClear.hidden = hxQuery === '';
      jobsCurrentPage = 1;
      const redraw = () => { renderJobsPage(); jobsTableBody.classList.remove('is-swapping'); };
      if (hxCalm()) redraw();
      else { jobsTableBody.classList.add('is-swapping'); setTimeout(redraw, 120); }
      if (focus && hxSearch) hxSearch.focus({ preventScroll: true });
    }

    hxSearch?.addEventListener('input', function() {
      if (hxSearchClear) hxSearchClear.hidden = hxSearch.value === '';
      clearTimeout(hxSearchTimer);
      hxSearchTimer = setTimeout(function() { hxApplySearch(hxSearch.value, false); }, 160);
    });
    hxSearch?.addEventListener('keydown', function(e) {
      if (e.key === 'Escape' && hxSearch.value) { e.preventDefault(); clearTimeout(hxSearchTimer); hxApplySearch('', true); }
    });
    hxSearchClear?.addEventListener('click', function() { clearTimeout(hxSearchTimer); hxApplySearch('', true); });

    // ── The ⋯ menu, and the question before a voice is deleted ──

    function hxPlaceMenu(m) {
      if (m.sheet || !m.btn.isConnected) return;
      const a = m.btn.getBoundingClientRect();
      const el = m.el;
      const w = el.offsetWidth, h = el.offsetHeight, gap = 6, edge = 12;
      const rtl = el.dir === 'rtl';
      let left = rtl ? a.left : a.right - w;
      left = Math.max(edge, Math.min(left, window.innerWidth - w - edge));
      let top = a.bottom + gap;
      let up = false;
      if (top + h > window.innerHeight - edge && a.top - gap - h > edge) { top = a.top - gap - h; up = true; }
      el.style.left = Math.round(left) + 'px';
      el.style.top = Math.round(top) + 'px';
      el.style.transformOrigin = (up ? 'bottom ' : 'top ') + (rtl ? 'left' : 'right');
      el.classList.toggle('is-up', up);
    }

    function hxMenuItems(m) {
      let html = '';
      if (m.job.can_reuse_settings && m.job.reuse_url) {
        html += '<a class="hx-menu-item job-reuse-btn" role="menuitem" href="' + escapeHtml(m.job.reuse_url) + '">' + HX_ICON.sliders + '<span>' + escapeHtml(i18n.history_use_settings) + '</span></a>';
      }
      // "Share": a link to a voice that plays (public/js/voice-share.js).
      if (hxShareable(m.job)) {
        html += '<button type="button" class="hx-menu-item" role="menuitem" data-hx-m="share">' + HX_ICON.share + '<span>' + escapeHtml(i18n.share) + '</span></button>';
      }
      const download = m.row.querySelector('[data-hx-download] .custom-audio-menu');
      if (m.sheet && download) {
        html += '<button type="button" class="hx-menu-item" role="menuitem" data-hx-m="download"' + (download.disabled ? ' disabled' : '') + '>' + HX_ICON.download + '<span>' + escapeHtml(i18n.history_download) + '</span></button>';
      }
      if (html) html += '<hr>';
      html += '<button type="button" class="hx-menu-item is-danger" role="menuitem" data-hx-m="delete">' + HX_ICON.bin + '<span>' + escapeHtml(i18n.delete) + '</span></button>';
      return html;
    }

    function hxShareable(job) {
      const status = String(job?.status || '').toLowerCase();
      return Boolean(window.ListenShare && window.ListenShare.available() && job?.audio_url && Number(job?.id) > 0 && (status === 'done' || status === 'completed'));
    }

    function hxOpenShare(m) {
      const job = m.job;
      const download = m.row.querySelector('[data-hx-download] .custom-audio-menu');
      const seconds = Number(job?.duration_seconds || 0);
      const length = seconds > 0 ? Math.floor(seconds / 60) + ':' + String(Math.round(seconds) % 60).padStart(2, '0') : '';
      const anchor = m.btn;
      closeHxMenu(false, true);
      window.ListenShare.open({
        anchor: anchor,
        kind: isDemoHistoryJob(job) ? 'demo' : 'audio',
        id: Number(job.id),
        text: String(job?.title || job?.text_preview || ''),
        meta: [String(job?.voice_label || ''), length].filter(Boolean).join(' · '),
        // The file too, where the member may download it.
        file: download && !download.disabled ? { url: job.audio_url, fileName: 'listen-voice-' + String(job?.display_number || job.id) } : null,
      });
    }

    function hxMenuAsk() {
      return '<div class="hx-ask"><p><b id="hxAskTitle">' + escapeHtml(i18n.history_delete_title) + '</b><span id="hxAskText">' + escapeHtml(i18n.history_delete_text) + '</span></p>'
        + '<div class="hx-ask-btns"><button type="button" data-hx-m="cancel">' + escapeHtml(i18n.history_cancel) + '</button>'
        + '<button type="button" class="is-go" data-hx-m="confirm">' + escapeHtml(i18n.delete) + '</button></div></div>';
    }

    // The file types, in the same sheet as the ⋯ menu, its heading as the player's own list has it.
    function hxMenuFormats(m) {
      const choice = m.formats;
      let html = '<div class="hx-menu-title" id="hxFormatsTitle">' + escapeHtml(choice.title) + '</div>';
      choice.formats.forEach(function(f) {
        html += '<button type="button" class="hx-menu-item" role="menuitem" data-hx-m="format" data-format="' + escapeHtml(f.key) + '"><span dir="ltr">' + escapeHtml(f.label) + '</span></button>';
      });
      return html;
    }

    function hxMenuShow(m, what, animate) {
      const fill = function() {
        // A sheet grows or shrinks smoothly to what it now holds, its top edge never jumping.
        const from = m.sheet && animate ? m.el.offsetHeight : 0;
        m.what = what;
        m.body.innerHTML = what === 'ask' ? hxMenuAsk() : (what === 'formats' ? hxMenuFormats(m) : hxMenuItems(m));
        if (what === 'ask') {
          m.el.setAttribute('role', 'alertdialog');
          m.el.setAttribute('aria-labelledby', 'hxAskTitle');
          m.el.setAttribute('aria-describedby', 'hxAskText');
        } else if (what === 'formats') {
          m.el.setAttribute('role', 'menu');
          m.el.removeAttribute('aria-label');
          m.el.setAttribute('aria-labelledby', 'hxFormatsTitle');
          m.el.removeAttribute('aria-describedby');
        } else {
          m.el.setAttribute('role', 'menu');
          m.el.setAttribute('aria-label', i18n.history_more);
          m.el.removeAttribute('aria-labelledby');
          m.el.removeAttribute('aria-describedby');
        }
        hxPlaceMenu(m);
        if (from && !hxCalm() && m.el.animate) {
          const to = m.el.offsetHeight;
          if (to !== from) m.el.animate([{ height: from + 'px', overflow: 'hidden' }, { height: to + 'px', overflow: 'hidden' }], { duration: 220, easing: 'cubic-bezier(.2, .8, .2, 1)' });
        }
        m.body.classList.remove('is-swap');
        const first = m.body.querySelector(what === 'ask' ? '[data-hx-m="cancel"]' : '.hx-menu-item:not([disabled])');
        if (first) first.focus({ preventScroll: true });
      };
      if (animate && !hxCalm()) { m.body.classList.add('is-swap'); setTimeout(function() { if (hxMenu === m) fill(); }, 120); }
      else fill();
    }

    function openHxMenu(row, btn, what) {
      if (hxMenu && hxMenu.btn === btn) { closeHxMenu(true); return; }
      closeHxMenu(false, true);
      let job = null;
      try { job = JSON.parse(row.getAttribute('data-job-data')); } catch (e) {}
      if (!job) return;
      const sheet = hxPhone();
      const el = document.createElement('div');
      el.className = 'hx-menu' + (sheet ? ' is-sheet' : '');
      el.dir = document.documentElement.dir || 'ltr';
      el.innerHTML = '<div class="hx-menu-body"></div>';
      let backdrop = null;
      if (sheet) {
        backdrop = document.createElement('div');
        backdrop.className = 'hx-backdrop';
        document.body.appendChild(backdrop);
      }
      document.body.appendChild(el);
      const m = { el, backdrop, btn, row, job, sheet, body: el.firstChild, what: what };
      hxMenu = m;
      btn.setAttribute('aria-expanded', 'true');
      hxMenuShow(m, what, false);

      m.onKey = function(e) {
        if (e.key === 'Escape') { e.preventDefault(); closeHxMenu(true); return; }
        const items = Array.from(el.querySelectorAll(m.what === 'ask' ? '.hx-ask-btns button' : '.hx-menu-item')).filter((n) => !n.disabled);
        if (!items.length) return;
        const at = items.indexOf(document.activeElement);
        if (e.key === 'Tab') {
          e.preventDefault();
          items[(at + (e.shiftKey ? -1 : 1) + items.length) % items.length].focus();
        } else if (m.what !== 'ask' && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
          e.preventDefault();
          items[(at + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
        } else if (m.what === 'ask' && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
          e.preventDefault();
          items[(at + 1) % items.length].focus();
        }
      };
      m.onDown = function(e) { if (!el.contains(e.target) && !btn.contains(e.target)) closeHxMenu(false); };
      m.onMove = function() { hxPlaceMenu(m); };
      document.addEventListener('keydown', m.onKey, true);
      document.addEventListener('pointerdown', m.onDown, true);
      window.addEventListener('resize', m.onMove);
      window.addEventListener('scroll', m.onMove, true);

      el.addEventListener('click', function(e) {
        const item = e.target.closest('[data-hx-m], a.hx-menu-item');
        if (!item || item.disabled) return;
        if (item.matches('a.hx-menu-item')) { closeHxMenu(false, true); handleReuseLink(item, e); return; }
        const action = item.getAttribute('data-hx-m');
        if (action === 'share') { hxOpenShare(m); return; }
        if (action === 'delete') hxMenuShow(m, 'ask', true);
        else if (action === 'cancel') closeHxMenu(true);
        else if (action === 'download') {
          const download = row.querySelector('[data-hx-download] .custom-audio-menu');
          if (!download) { closeHxMenu(false); return; }
          // More than one file type: the list takes the menu's place in the same sheet, as the
          // delete question does.
          const choice = typeof download.listenFormatChoice === 'function' ? download.listenFormatChoice() : null;
          if (choice) { m.formats = choice; hxMenuShow(m, 'formats', true); return; }
          closeHxMenu(false, true);
          download.click();
          // Its list of file types opens where the ⋯ was, not at the hidden button (a phone's opens as a sheet).
          const formats = document.querySelector('.audio-format-menu:not([aria-hidden="true"])');
          if (formats && btn.isConnected && !formats.closest('.ls-sheet')) {
            const a = btn.getBoundingClientRect();
            const w = formats.offsetWidth, h = formats.offsetHeight;
            formats.style.left = Math.max(8, Math.min(a.right - w, window.innerWidth - w - 8)) + 'px';
            formats.style.top = (a.bottom + 6 + h > window.innerHeight - 8 ? Math.max(8, a.top - h - 6) : a.bottom + 6) + 'px';
          }
        } else if (action === 'format') {
          const key = item.getAttribute('data-format');
          const choice = m.formats;
          closeHxMenu(false);
          if (choice && key) choice.pick(key);
        } else if (action === 'confirm') {
          el.querySelectorAll('.hx-ask-btns button').forEach((b) => { b.disabled = true; });
          const source = isDemoHistoryJob(job) ? 'demo' : 'audio';
          deleteJob(job.id, source, null).finally(function() { if (hxMenu === m) closeHxMenu(false); });
        }
      });

      // A sheet goes down with a swipe, or springs back when the swipe was short.
      if (sheet) {
        let startY = null, moved = 0;
        el.addEventListener('pointerdown', function(e) { startY = e.clientY; moved = 0; });
        const onMove = function(e) {
          if (startY === null || hxMenu !== m) return;
          moved = Math.max(0, e.clientY - startY);
          if (moved < 4) return;
          el.classList.add('is-dragging');
          el.style.transform = 'translateY(' + moved + 'px)';
          if (backdrop) backdrop.style.opacity = String(Math.max(0, 1 - moved / 320));
        };
        const onUp = function() {
          if (startY === null) return;
          startY = null;
          el.classList.remove('is-dragging');
          if (backdrop) backdrop.style.opacity = '';
          if (moved > 8) el.addEventListener('click', function(ev) { ev.preventDefault(); ev.stopPropagation(); }, { capture: true, once: true });
          if (moved > 80) { el.style.transform = ''; closeHxMenu(true); }
          else if (moved > 0) {
            el.style.transition = 'transform .18s cubic-bezier(.2, .8, .2, 1)';
            el.style.transform = '';
            setTimeout(function() { el.style.transition = ''; }, 200);
          }
        };
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
        m.offSwipe = function() {
          window.removeEventListener('pointermove', onMove);
          window.removeEventListener('pointerup', onUp);
          window.removeEventListener('pointercancel', onUp);
        };
        backdrop.addEventListener('click', function() { closeHxMenu(true); });
      }

      requestAnimationFrame(function() {
        requestAnimationFrame(function() { el.classList.add('is-in'); if (backdrop) backdrop.classList.add('is-in'); });
      });
    }

    function closeHxMenu(returnFocus, instant) {
      const m = hxMenu;
      if (!m) return;
      hxMenu = null;
      document.removeEventListener('keydown', m.onKey, true);
      document.removeEventListener('pointerdown', m.onDown, true);
      window.removeEventListener('resize', m.onMove);
      window.removeEventListener('scroll', m.onMove, true);
      if (m.offSwipe) m.offSwipe();
      m.btn.setAttribute('aria-expanded', 'false');
      const gone = function() { m.el.remove(); if (m.backdrop) m.backdrop.remove(); };
      if (instant || hxCalm()) gone();
      else {
        m.el.classList.remove('is-in');
        if (m.backdrop) m.backdrop.classList.remove('is-in');
        let done = false;
        const finish = function() { if (!done) { done = true; gone(); } };
        m.el.addEventListener('transitionend', function(e) { if (e.target === m.el && e.propertyName === 'transform') finish(); });
        setTimeout(finish, 300);
      }
      if (returnFocus && m.btn.isConnected) m.btn.focus({ preventScroll: true });
    }

    // A short note at the bottom of the screen ("Voice deleted").
    let hxToastTimer = null;
    function hxToast(text) {
      let toast = document.getElementById('hxToast');
      if (!toast) {
        toast = document.createElement('div');
        toast.id = 'hxToast';
        toast.className = 'hx-toast';
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');
        document.body.appendChild(toast);
      }
      toast.textContent = text;
      requestAnimationFrame(function() { requestAnimationFrame(function() { toast.classList.add('is-in'); }); });
      clearTimeout(hxToastTimer);
      hxToastTimer = setTimeout(function() { toast.classList.remove('is-in'); }, 4000);
    }

    // A deleted row fades, then closes up; its day's heading goes with it when it was the last.
    function hxRemoveRow(row) {
      return new Promise(function(resolve) {
        if (!row || !row.isConnected || hxCalm()) { resolve(); return; }
        row.querySelector('audio')?.pause();
        const prev = row.previousElementSibling;
        const next = row.nextElementSibling;
        const heading = prev && prev.classList.contains('hx-group') && (!next || next.classList.contains('hx-group')) ? prev : null;
        row.classList.add('is-leaving');
        if (heading) { heading.style.transition = 'opacity .14s ease'; heading.style.opacity = '0'; }
        setTimeout(function() {
          [row, heading].filter(Boolean).forEach(function(part) {
            part.style.minHeight = '0';
            part.style.overflow = 'hidden';
            part.style.height = part.offsetHeight + 'px';
            void part.offsetHeight;
            part.style.transition = 'height .2s cubic-bezier(.2, .8, .2, 1), padding .2s cubic-bezier(.2, .8, .2, 1), opacity .14s ease';
            part.style.height = '0px';
            part.style.paddingTop = '0px';
            part.style.paddingBottom = '0px';
          });
          setTimeout(resolve, 210);
        }, 140);
      });
    }

    // A rating, from the player or a card, is kept with its voice: History redraws from allJobs.
    if (window.ListenRating) {
      window.ListenRating.onChange = function(key, rating) {
        const index = allJobs.findIndex(function(job) { return resolveJobKey(job) === key; });
        if (index !== -1) allJobs[index] = { ...allJobs[index], rating: rating };
        const card = jobsTableBody && jobsTableBody.querySelector('[data-job-key="' + escapeCss(key) + '"]');
        if (card && index !== -1) card.setAttribute('data-job-data', JSON.stringify(allJobs[index]));
      };
    }

    function renderPagination(totalPages) {
      if (!jobsPagination) return;
      if (totalPages <= 1) {
        jobsPagination.innerHTML = '';
        return;
      }

      let html = '';
      html += '<button type="button" class="pagination-btn" data-page="prev"' + (jobsCurrentPage === 1 ? ' disabled' : '') + '>' + i18n.prev + '</button>';

      for (let i = 1; i <= totalPages; i++) {
        if (totalPages > 7) {
          if (i === 1 || i === totalPages || (i >= jobsCurrentPage - 1 && i <= jobsCurrentPage + 1)) {
            html += '<button type="button" class="pagination-btn' + (i === jobsCurrentPage ? ' active' : '') + '" data-page="' + i + '">' + i + '</button>';
          } else if (i === jobsCurrentPage - 2 || i === jobsCurrentPage + 2) {
            html += '<span class="pagination-info">...</span>';
          }
        } else {
          html += '<button type="button" class="pagination-btn' + (i === jobsCurrentPage ? ' active' : '') + '" data-page="' + i + '">' + i + '</button>';
        }
      }

      html += '<button type="button" class="pagination-btn" data-page="next"' + (jobsCurrentPage === totalPages ? ' disabled' : '') + '>' + i18n.next + '</button>';
      jobsPagination.innerHTML = html;
    }

    function goToPage(page) {
      const totalPages = Math.ceil(hxVisibleJobs().length / jobsPerPage) || 1;
      if (page === 'prev') page = jobsCurrentPage - 1;
      if (page === 'next') page = jobsCurrentPage + 1;
      page = Number(page);
      if (isNaN(page) || page < 1 || page > totalPages || page === jobsCurrentPage) return;
      jobsCurrentPage = page;
      renderJobsPage();
      // The next ten start at the top of the list, not wherever the last page was left.
      const shell = jobsTableBody?.closest('.jobs-shell');
      if (shell && shell.getBoundingClientRect().top < 0) shell.scrollIntoView({ behavior: 'auto', block: 'start' });
    }

    function upsertJobRow(job) {
      const normalized = normalizeJob(job);
      if (!normalized || !normalized.id) return;
      const emptyRow = document.getElementById('jobsEmptyRow');
      if (emptyRow) emptyRow.remove();

      const incomingKey = resolveJobKey(normalized);
      const existingIndex = allJobs.findIndex(function(j) { return resolveJobKey(j) === incomingKey; });
      let isNew = false;
      let nowReady = false;
      if (existingIndex !== -1) {
        nowReady = isJobRunning(allJobs[existingIndex]) && Boolean(normalized.audio_url);
        allJobs[existingIndex] = normalized;
      } else {
        allJobs.unshift(normalized);
        isNew = true;
      }
      sortAllJobsByNewest();

      // A new voice is shown even when a search would hide it.
      if (isNew && hxQuery) {
        hxQuery = '';
        if (hxSearch) hxSearch.value = '';
        if (hxSearchClear) hxSearchClear.hidden = true;
      }
      jobsCurrentPage = 1;
      renderJobsPage();

      if (nowReady) {
        const readyRow = jobsTableBody.querySelector('[data-job-key="' + escapeCss(incomingKey) + '"]');
        if (readyRow) readyRow.classList.add('is-ready');
      }

      if (isNew) {
        setTimeout(function() {
          const firstRow = jobsTableBody.querySelector('[data-job-key="' + escapeCss(incomingKey) + '"]');
          if (firstRow) {
            firstRow.classList.add('new-job-row');
            firstRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
        }, 10);
      }
    }

    // The page lists the newest voices; "Show older voices" adds the next page of older
    // ones to the history and opens it at the first of them, until there are no more.
    const jobsOlder = document.getElementById('jobsOlder');
    const jobsOlderBtn = document.getElementById('jobsOlderBtn');
    let olderJobsBefore = @json($olderJobsBefore ?? null);

    async function loadOlderJobs() {
      if (!olderJobsBefore || !jobsOlderBtn || jobsOlderBtn.disabled) return;
      jobsOlderBtn.disabled = true;
      let data = null;
      try {
        const response = await fetch(`${olderJobsUrl}?before=${encodeURIComponent(String(olderJobsBefore))}`, {
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store',
        });
        data = response.ok ? await response.json().catch(() => null) : null;
      } catch (error) {
        // No connection: said below, and the button stays to try again.
      }
      jobsOlderBtn.disabled = false;
      if (!Array.isArray(data?.jobs)) {
        showJobsMessage('error', i18n.older_voices_failed);
        return;
      }
      showJobsMessage(null, '');
      if (hxQuery) {
        hxQuery = '';
        if (hxSearch) hxSearch.value = '';
        if (hxSearchClear) hxSearchClear.hidden = true;
      }

      const known = new Set(allJobs.map(resolveJobKey));
      const added = new Set();
      data.jobs.forEach(function(job) {
        const normalized = normalizeJob(job);
        const key = normalized ? resolveJobKey(normalized) : '';
        if (!key || known.has(key)) return;
        known.add(key);
        added.add(key);
        allJobs.push(normalized);
      });
      sortAllJobsByNewest();
      const firstAdded = allJobs.findIndex((job) => added.has(resolveJobKey(job)));
      if (firstAdded !== -1) jobsCurrentPage = Math.floor(firstAdded / jobsPerPage) + 1;
      renderJobsPage();

      olderJobsBefore = data.next_before || null;
      if (jobsOlder) jobsOlder.hidden = !olderJobsBefore;
    }

    // Voices still being made (a long text is made after the reply) are checked on
    // until they finish: every 2 seconds at first, slowing to every 6, for at most
    // 20 minutes, and not while the tab is hidden. A finished one plays in the
    // docked player, as a voice made in the request does.
    const JOB_CHECK_FIRST_MS = 2000;
    const JOB_CHECK_SLOWEST_MS = 6000;
    const JOB_CHECK_FOR_MS = 20 * 60 * 1000;
    const jobChecks = new Map();

    function isJobRunning(job) {
      return ['queued', 'processing'].includes(String(job?.status || '').toLowerCase());
    }

    // options.now checks at once; options.onFinish(job) runs when the checks end (job is null when it never finished).
    function watchJob(jobId, options = {}) {
      const id = Number(jobId || 0);
      if (!id) return;
      const onFinish = typeof options.onFinish === 'function' ? options.onFinish : null;
      const watching = jobChecks.get(id);
      if (watching) {
        if (onFinish) watching.onFinish = onFinish;
        return;
      }
      jobChecks.set(id, {
        delay: JOB_CHECK_FIRST_MS,
        until: Date.now() + JOB_CHECK_FOR_MS,
        timer: null,
        waitingForTab: false,
        onFinish,
      });
      scheduleJobCheck(id, options.now ? 0 : JOB_CHECK_FIRST_MS);
    }

    function scheduleJobCheck(id, delay) {
      const check = jobChecks.get(id);
      if (!check) return;
      clearTimeout(check.timer);
      check.timer = setTimeout(function() { checkJob(id); }, delay);
    }

    // Ends the checks; a voice that finished is shown first.
    function stopWatchingJob(id, finished = null, data = null) {
      const check = jobChecks.get(id);
      if (!check) return;
      clearTimeout(check.timer);
      jobChecks.delete(id);
      if (finished) finishJob(finished, data);
      if (check.onFinish) check.onFinish(finished);
    }

    async function checkJob(id) {
      const check = jobChecks.get(id);
      if (!check) return;
      // A hidden tab waits: the check runs again as soon as the tab is shown.
      if (document.hidden) {
        check.waitingForTab = true;
        return;
      }

      let status = 0;
      let data = null;
      try {
        const response = await fetch(jobStatusUrlTemplate.replace('__JOB_ID__', encodeURIComponent(String(id))), {
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store',
        });
        status = response.status;
        data = response.ok ? await response.json().catch(() => null) : null;
      } catch (error) {
        // No connection for a moment: checked again below.
      }
      if (jobChecks.get(id) !== check) return;

      // Deleted meanwhile, or signed out: there is nothing more to check.
      if ([401, 403, 404].includes(status)) {
        stopWatchingJob(id);
        return;
      }
      const job = data?.job;
      if (job && !isJobRunning(job)) {
        stopWatchingJob(id, job, data);
        return;
      }
      if (Date.now() >= check.until) {
        stopWatchingJob(id);
        return;
      }
      check.delay = Math.min(JOB_CHECK_SLOWEST_MS, Math.round(check.delay * 1.5));
      scheduleJobCheck(id, check.delay);
    }

    // A voice that finished while the page waited is shown as one made in the request is.
    function finishJob(job, data) {
      upsertJobRow(job);
      if (data?.usage) updateUsagePanel(data.usage);
      if (data?.stats) updateStats(data.stats);
      if (String(job.status) === 'done' && job.audio_url) {
        if (beingMadeNoteJobId === Number(job.id)) showFormMessage(null, '');
        showGeneratedPreview(job);
      } else if (String(job.status) === 'failed') {
        showFormMessage('error', job.error_message || i18n.voice_generation_failed);
      }
    }

    document.addEventListener('visibilitychange', function() {
      if (document.hidden) return;
      jobChecks.forEach(function(check, id) {
        if (!check.waitingForTab) return;
        check.waitingForTab = false;
        scheduleJobCheck(id, 0);
      });
    });

    // A Generate whose reply never came (the gateway gave up waiting, or the connection
    // dropped) may still be made, and charged, on the server. The page looks for that
    // voice for a few minutes and shows it when it comes, and the same text is not sent
    // again until it knows: a retry would make and charge it twice.
    const LOST_REPLY_CHECK_FOR_MS = 3 * 60 * 1000;
    const LOST_REPLY_CHECK_EVERY_MS = 3000;
    let lostReplyCheck = null;

    // No reply, or a gateway or proxy that stopped waiting for one (502, 504, 520-524).
    function replyWasLost(status) {
      return status === 0 || status === 502 || status === 504 || (status >= 520 && status <= 524);
    }

    function newestOwnJobId() {
      return allJobs.reduce((newest, job) => (isDemoHistoryJob(job) ? newest : Math.max(newest, Number(job?.id || 0))), 0);
    }

    // The history names a voice by its first 42 characters: enough to tell this text's
    // voice from one made meanwhile elsewhere (the extension, another tab).
    function jobIsForText(job, text) {
      const squeeze = (value) => String(value || '').replace(/\s+/gu, '');
      const excerpt = squeeze(job?.text_excerpt);
      return excerpt !== '' && squeeze(text).startsWith(excerpt);
    }

    function startLostReplyCheck(text, afterJobId) {
      const check = { text, afterJobId, until: Date.now() + LOST_REPLY_CHECK_FOR_MS };
      lostReplyCheck = check;
      showFormMessage('note', i18n.voice_may_still_be_finishing);
      lookForLostReply(check);
    }

    async function lookForLostReply(check) {
      if (lostReplyCheck !== check) return;
      let jobs = [];
      try {
        const response = await fetch(`${latestJobsUrl}?after=${encodeURIComponent(String(check.afterJobId))}`, {
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          cache: 'no-store',
        });
        const data = response.ok ? await response.json().catch(() => null) : null;
        jobs = Array.isArray(data?.jobs) ? data.jobs : [];
      } catch (error) {
        // Still no connection: looked for again below.
      }
      if (lostReplyCheck !== check) return;

      const job = jobs.find((candidate) => jobIsForText(candidate, check.text));
      if (job) {
        upsertJobRow(job);
        // Its note gives way to the voice once it is ready.
        if (formMessage?.textContent === i18n.voice_may_still_be_finishing) beingMadeNoteJobId = Number(job.id);
        // Done, failed or still being made: shown as its reply would have shown it.
        watchJob(job.id, { now: true, onFinish: () => settleLostReplyCheck(check) });
        return;
      }
      if (Date.now() >= check.until) {
        // Nothing came of it: the request never reached the server, so Generate is safe again.
        settleLostReplyCheck(check);
        showFormMessage('error', i18n.server_overload);
        return;
      }
      setTimeout(() => lookForLostReply(check), LOST_REPLY_CHECK_EVERY_MS);
    }

    function settleLostReplyCheck(check) {
      if (lostReplyCheck !== check) return;
      lostReplyCheck = null;
      if (generateBtn && !generateInFlight && getRemainingCooldown() <= 0) {
        generateBtn.disabled = false;
        renderGenerateButtonContent(i18n.generate_voice_now);
      }
    }

    // While the page looks for it, Generate stays off for that text only.
    contentInput?.addEventListener('input', function() {
      if (!lostReplyCheck || !generateBtn || generateInFlight || getRemainingCooldown() > 0) return;
      const sameText = String(contentInput.value || '').trim() === lostReplyCheck.text;
      generateBtn.disabled = sameText;
      renderGenerateButtonContent(sameText ? i18n.generating : i18n.generate_voice_now, sameText);
    });

    async function deleteJob(jobId, source, triggerBtn) {
      const parsedJobId = Number(jobId || 0);
      if (!parsedJobId) return;
      const parsedSource = source === 'demo' ? 'demo' : 'audio';

      // Asked first in the row's own menu ("Delete this voice?"), never in the browser's box.
      if (triggerBtn instanceof HTMLButtonElement) {
        triggerBtn.disabled = true;
      }

      let data = null;
      let replyStatus = 0;
      try {
        const baseUrl = parsedSource === 'demo' ? deleteDemoJobBaseUrl : deleteJobBaseUrl;
        const response = await listenFetchWithFreshCsrf(`${baseUrl}/${parsedJobId}`, {
          method: 'DELETE',
          headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
          },
        });

        replyStatus = response.status;
        if (replyStatus === 419) {
          showPageExpired(jobsMessage);
          return;
        }
        data = await response.json().catch(() => null);
        if (!response.ok || !data || data.ok === false) {
          throw new Error(extractErrorMessage(data, i18n.unable_delete_voice, replyStatus));
        }

        const deletedId = Number(data?.deleted_id || parsedJobId);
        const deletedKey = (parsedSource === 'demo' ? 'demo:' : 'audio:') + deletedId;
        const leaving = jobsTableBody?.querySelector('.hx-card[data-job-key="' + escapeCss(deletedKey) + '"]');
        const rowsBefore = jobsTableBody ? Array.from(jobsTableBody.querySelectorAll('.hx-card')) : [];
        const place = leaving ? rowsBefore.indexOf(leaving) : -1;
        closeHxMenu(false);
        await hxRemoveRow(leaving);
        allJobs = allJobs.filter((job) => !(isDemoHistoryJob(job) === (parsedSource === 'demo') && Number(job?.id || 0) === deletedId));
        if (data?.stats) updateStats(data.stats);
        const totalPages = Math.ceil(hxVisibleJobs().length / jobsPerPage) || 1;
        jobsCurrentPage = Math.min(jobsCurrentPage, totalPages);
        renderJobsPage();
        showJobsMessage(null, '');
        hxToast(i18n.history_deleted);
        // A deleted voice leaves the items in "Credit usage" too.
        if (parsedSource === 'audio') refreshUsageBox();
        // Focus goes to the row that took its place, so the keyboard is not sent back to the top.
        const rowsAfter = jobsTableBody ? jobsTableBody.querySelectorAll('.hx-card') : [];
        const next = place >= 0 && rowsAfter.length ? rowsAfter[Math.min(place, rowsAfter.length - 1)] : null;
        const target = next && next.querySelector('[data-hx-play], [data-hx-more], .job-delete-btn');
        if (target) target.focus({ preventScroll: true });
      } catch (error) {
        showJobsMessage('error', replyStatus ? String(error?.message || i18n.unable_delete_voice) : extractErrorMessage(null, i18n.unable_delete_voice));
      } finally {
        if (triggerBtn instanceof HTMLButtonElement) {
          triggerBtn.disabled = false;
        }
      }
    }

    jobsPagination?.addEventListener('click', function(e) {
      const btn = e.target.closest('.pagination-btn');
      if (!btn || btn.disabled) return;
      goToPage(btn.getAttribute('data-page'));
    });
    jobsOlderBtn?.addEventListener('click', loadOlderJobs);
    // A "use these settings again" link to this same page only opens the studio's form; any other loads it.
    function handleReuseLink(reuseLink, e) {
      if (reuseLink instanceof HTMLAnchorElement) {
        let parsedUrl = null;
        try {
          parsedUrl = new URL(reuseLink.href, window.location.origin);
        } catch (error) {
          parsedUrl = null;
        }

        if (
          parsedUrl
          && parsedUrl.pathname === window.location.pathname
          && parsedUrl.search === window.location.search
        ) {
          const targetId = String(parsedUrl.hash || '').replace(/^#/, '');
          if (validDashboardSectionIds.includes(targetId)) {
            e.preventDefault();
            setActiveDashboardSection(targetId);
            if (window.localStorage) {
              window.localStorage.setItem('dashboard_active_section', targetId);
            }
            if (window.location.hash !== '#' + targetId) {
              history.replaceState(null, '', '#' + targetId);
            }
            const section = document.getElementById(targetId);
            section?.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          return true;
        }
      }
      return false;
    }

    jobsTableBody?.addEventListener('click', function(e) {
      const reuseLink = e.target.closest('.job-reuse-btn');
      if (reuseLink) { handleReuseLink(reuseLink, e); return; }

      const playBtn = e.target.closest('[data-hx-play]');
      if (playBtn) {
        const inner = playBtn.closest('.hx-card')?.querySelector('.hx-player .custom-audio-play');
        if (inner) inner.click();
        return;
      }

      const moreBtn = e.target.closest('[data-hx-more]');
      if (moreBtn) { openHxMenu(moreBtn.closest('.hx-card'), moreBtn, 'menu'); return; }

      if (e.target.closest('[data-hx-clear]')) { hxApplySearch('', true); return; }

      // A voice that failed: its bin asks first, in the same small panel as the ⋯ menu.
      const deleteBtn = e.target.closest('[data-action="delete-job"]');
      if (!deleteBtn || deleteBtn.disabled) return;
      openHxMenu(deleteBtn.closest('.hx-card'), deleteBtn, 'ask');
    });

    // What a refused request tells the member, decided by the reply and never by its
    // wording: a refusal (a 4xx, or ok:false) in the server's own words, even with a
    // number in them such as a 5000-character limit; the "busy" text only for a server
    // error without a message of ours, a reply that is not JSON, or no reply at all.
    function extractErrorMessage(data, fallback = i18n.voice_generation_failed, status = 0) {
      const isJson = Boolean(data) && typeof data === 'object';
      const serverTrouble = !isJson || (status >= 500 && data.ok !== false);
      if (serverTrouble) {
        return i18n.server_overload || fallback;
      }
      let message = null;
      if (data.message) message = String(data.message);
      else if (data.error_message) message = String(data.error_message);
      else {
        const errors = data.errors;
        if (errors && typeof errors === 'object') {
          const keys = Object.keys(errors);
          if (keys.length > 0 && Array.isArray(errors[keys[0]]) && errors[keys[0]][0]) {
            message = String(errors[keys[0]][0]);
          }
        }
      }
      return message || fallback;
    }

    @if($freeMember ?? false)
    // ---------- What is free (App\Support\FreeMember) ----------
    async function askFreeVoice(url, body) {
      const device = (await window.ListenDemoDevice?.headers()) || {};
      const response = await listenFetchWithFreshCsrf(url, {
        method: 'POST',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...device },
        body: body,
      });
      return { status: response.status, data: await response.json().catch(() => null) };
    }

    // Voices and Voice Design's one take come out of the same characters: each reply that says what is left
    // is told to the whole page (public/js/voice-design.js tells and listens too).
    function tellFreeQuota(quota) {
      if (quota) document.dispatchEvent(new CustomEvent('listen:demo-quota', { detail: quota }));
    }
    @endif

    @if($freeMember ?? false)
    // From the free characters to the credits, or back (App\Support\StudioHandOver): the studio opens
    // again for the other, with the text, the voice and every choice as they are. True: it is opening.
    async function handOver(to) {
      if (translateToggle && translateSelect) translateSelect.value = translateToggle.checked ? '1' : '0';
      syncKeepWords();
      dialogueMode?.settle();
      const body = new FormData(voiceForm);
      body.set('to', to);
      try {
        const response = await listenFetchWithFreshCsrf(@json(route('dashboard.hand-over')), {
          method: 'POST',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          body: body,
        });
        // Signed out meanwhile, or expired: only a reload helps.
        if ([401, 419].includes(response.status)) { showPageExpired(formMessage); return false; }
        if (!response.ok) {
          const data = await response.json().catch(() => null);
          showFormMessage('error', response.status === 429 ? i18n.server_overload : extractErrorMessage(data, i18n.server_overload, response.status));
          return false;
        }
      } catch (error) {
        showFormMessage('error', i18n.server_overload);
        return false;
      }
      keepStudioDraft();
      history.replaceState(null, '', @json(route('dashboard')) + '#generateVoiceSection');
      window.location.reload();
      return true;
    }
    @endif

    @if(!empty($demoInvite))
    // ---------- A voice from the free characters (App\Support\DemoInvite) ----------
    const freeText = {{ \Illuminate\Support\Js::from([
      'required' => __('ui.demo.text_required'),
      'title_started' => __('ui.demo_invite.title_started'),
      'confirm_email' => __('ui.demo_invite.confirm_email'),
    ]) }};
    let freeCharsLeft = {{ (int) $demoInvite['left'] }};

    document.addEventListener('listen:demo-quota', (event) => showFreeQuota(event.detail));

    // "Share" beside the thumbs, for the free voice just made.
    var freeShareJob = null; // var: the player can be shown before this line is reached
    function shareFreeVoice(job) {
      freeShareJob = job?.just_made && job.id > 0 ? job : null;
      const button = document.getElementById('freeShare');
      if (button) button.hidden = !(freeShareJob && window.ListenShare?.available());
    }
    document.getElementById('freeShare')?.addEventListener('click', (event) => {
      if (!freeShareJob) return;
      const seconds = isFinite(generatedPreviewAudio.duration) ? Math.round(generatedPreviewAudio.duration) : 0;
      window.ListenShare?.open({
        anchor: event.currentTarget,
        kind: 'demo',
        id: freeShareJob.id,
        text: freeShareJob.text_excerpt,
        meta: [freeShareJob.voice_label, seconds > 0 ? Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0') : ''].filter(Boolean).join(' · '),
        file: null,
      });
    });

    // The invitation to bring a friend (referral/popup, while a campaign runs): a moment after a voice just made
    // has been heard, unless it was closed before; and when the text is too long or nothing is left, where more
    // characters help most. It never covers a voice being heard, a text being written or an open window.
    let inviteWhenHeard = null;
    let inviteWait = 0;
    // Opened by the member, with the gift button: it does not come by itself for the same voice.
    let inviteOpened = false;
    document.getElementById('referralGiftFab')?.addEventListener('click', () => { inviteOpened = true; inviteWhenHeard = null; });
    const onScreen = (el) => (el.checkVisibility ? el.checkVisibility({ opacityProperty: true, visibilityProperty: true }) : el.getClientRects().length > 0);
    const inviteMayOpen = () => !document.hidden && !generateInFlight && generatedPreviewAudio.paused
      && document.getElementById('generateVoiceSection')?.classList.contains('active')
      && !document.activeElement?.matches('textarea, select, input:not([type="range"]):not([type="checkbox"])')
      && !document.querySelector('.vs-voice.is-playing')
      && ![...document.querySelectorAll('dialog[open], [role="dialog"], .ls-sheet')].some(onScreen);
    generatedPreviewAudio?.addEventListener('ended', () => {
      clearInterval(inviteWait);
      let calm = 0;
      inviteWait = setInterval(() => {
        // Asked how Listen is: one question at a time, so the invite is left for the next voice.
        if ([...document.querySelectorAll('.lr-panel')].some(onScreen)) inviteWhenHeard = null;
        if (!inviteWhenHeard) { clearInterval(inviteWait); return; }
        calm = inviteMayOpen() ? calm + 1 : 0;
        if (calm < 5) return;
        const moment = inviteWhenHeard;
        inviteWhenHeard = null;
        inviteFriend(moment);
      }, 1000);
    });
    const invitedFor = {};
    function inviteFriend(moment) {
      if (invitedFor[moment] || typeof window.openReferralPopup !== 'function') return;
      if (window.openReferralPopup(moment === 'post_generation' ? undefined : { force: true }) !== false) invitedFor[moment] = true;
    }

    // What is really left, by the server's count: on the card, in the counter, and in how long a text may be.
    function showFreeQuota(quota) {
      if (!quota || typeof quota !== 'object') return;
      const left = Math.max(0, Number(quota.total_remaining_chars) || 0);
      const limit = Math.max(1, Number(quota.limit_chars) || 1);
      freeCharsLeft = left >= {{ \App\Support\DemoInvite::LEAST_CHARS }} ? left : 0;
      const bonusLeft = Math.max(0, Number(quota.reward_chars_remaining) || 0);
      document.querySelectorAll('[data-reward-badge]').forEach((badge) => {
        badge.hidden = bonusLeft === 0;
        badge.querySelector('[data-reward-left]').textContent = bonusLeft.toLocaleString('en-US');
      });
      document.querySelectorAll('[data-demo-invite]').forEach((card) => {
        card.hidden = freeCharsLeft === 0;
        card.querySelector('[data-free-bar]').style.width = Math.min(100, Math.round((left / limit) * 100)) + '%';
      });
      document.querySelectorAll('[data-free-left]').forEach((el) => { el.textContent = formatNumber(left); });
      if (freeCharsLeft === 0) {
        // Nothing free left: the one button now leads to the plans.
        if (charCounter) charCounter.hidden = true;
        generateBtn.hidden = true;
        document.getElementById('sampleTexts')?.remove();
        showFreeTooLong(false);
        document.getElementById('freeUsedUp').hidden = false;
        return;
      }
      maxCharsPerRequest = Math.min(left, limit);
      const limitEl = document.getElementById('charLimit');
      if (limitEl) limitEl.textContent = formatNumber(maxCharsPerRequest);
      updateCharCounter();
      checkFreeLength();
    }

    // Longer than what is free now: the notice under the counter while it is, and nothing is sent.
    // Credits that wait and are enough for it come before the way to the plans.
    const creditsWait = {{ $creditsWait }};
    const creditsTier = @json($creditsTier); // the voices the credits speak with; the free characters' are premium
    function creditsCover(text) {
      if (!creditsWait || !window.ListenAudioEstimate) return false;
      const cost = creditsTier === 'hd' || alwaysPremium() ? estimateCreditsFor(text) : window.ListenAudioEstimate.credits(text, { tier: creditsTier });
      return cost <= creditsWait;
    }
    function showFreeTooLong(tooLong) {
      const withCredits = tooLong && creditsCover(String(contentInput?.value || ''));
      const say = (id, shown) => { const note = document.getElementById(id); if (note && note.hidden === shown) note.hidden = !shown; };
      say('freeOrCredits', withCredits);
      say('freeTooLong', tooLong && !withCredits);
      generateBtn.classList.toggle('is-off', tooLong);
      generateBtn.setAttribute('aria-disabled', tooLong ? 'true' : 'false');
    }
    // The text in the box has just been read out: what is left is less than it now, which is no mistake
    // of theirs, so nothing is said of its length until they change it or press the button again.
    var freeTextRead = false;
    function checkFreeLength() {
      const over = freeTextRead ? 0 : Array.from(String(contentInput?.value || '').trim()).length - maxCharsPerRequest;
      showFreeTooLong(freeCharsLeft > 0 && over > 0);
      const overEl = document.getElementById('freeOver'); // by how much, beside the count
      overEl.hidden = !(freeCharsLeft > 0 && over > 0);
      overEl.textContent = '+' + formatNumber(Math.max(0, over));
    }

    async function submitFreeVoice() {
      if (getRemainingCooldown() > 0) return;
      if (translateToggle && translateSelect) translateSelect.value = translateToggle.checked ? '1' : '0';
      if (!isTranslateEnabled()) syncLanguageToCurrentTextWhenTranslationOff();
      syncKeepWords();
      dialogueMode?.settle();
      const text = String(contentInput?.value || '').trim();
      if (!text) { showFormMessage('error', freeText.required); contentInput?.focus(); return; }
      freeTextRead = false;
      checkFreeLength();
      if (Array.from(text).length > maxCharsPerRequest) {
        contentInput?.focus();
        if (!creditsCover(text)) inviteFriend('preview_overflow');
        return;
      }
      const body = new FormData(voiceForm);
      ['content', 'title'].forEach((name) => body.delete(name));
      body.set('text', text);
      body.set('voice_tier', 'hd');
      const speakers = body.get('is_dialogue') === '1'
        ? [0, 1].map((i) => String(body.get(`dialogue_speakers[${i}][name]`) || '').trim()).filter(Boolean).join(' + ')
        : '';
      showFormMessage(null, '');
      ['freeDownload', 'freeOffer'].forEach((id) => { const note = document.getElementById(id); if (note) note.hidden = true; });
      generateInFlight = true;
      generateBtn.disabled = true;
      renderGenerateButtonContent(i18n.generating, true);
      let wait = 0;
      let madeVoice = false;
      inviteWhenHeard = null;
      inviteOpened = false;
      try {
        const { status, data } = await askFreeVoice(@json(route('demo.preview')), body);
        freeTextRead = status < 400 && Boolean(data?.ok && data.audio_url);
        tellFreeQuota(data?.quota);
        if (status === 419) { showPageExpired(formMessage); return; }
        if (data?.email_verification_required) {
          showFormMessage('note', freeText.confirm_email);
          return;
        }
        if (status >= 400 || !data?.ok || !data.audio_url) {
          // Too many tries in a row, refused before our own words: the framework's are English only.
          const message = status === 429 && data?.ok === undefined ? i18n.server_overload : extractErrorMessage(data, i18n.voice_generation_failed, status);
          // Refused for its length (some were used elsewhere): the notice under the counter already says so.
          if (freeCharsLeft > 0 && !generateBtn.classList.contains('is-off')) showFormMessage('error', message);
          wait = parseInt(message.match(/(\d+)\s*(second|ثانية|ثواني)/i)?.[1] || '0', 10);
          return;
        }
        showGeneratedPreview({
          id: data.rating_id,
          is_demo_history: true,
          just_made: true,
          audio_url: data.audio_url,
          // A dialogue is named by its two speakers, as in the studio's own voices.
          voice_label: speakers || (@json(app()->getLocale()) === 'ar' && data.voice?.label_ar) || data.voice?.label,
          voice_tier: data.voice_tier_label,
          target_language: data.target_language,
          text_excerpt: text,
        });
        document.querySelectorAll('[data-demo-invite] h2').forEach((title) => { title.textContent = freeText.title_started; });
        madeVoice = true;
        wait = COOLDOWN_SECONDS;
      } catch (error) {
        // No reply at all: never the browser's own words.
        showFormMessage('error', i18n.server_overload);
      } finally {
        generateInFlight = false;
        generateBtn.disabled = false;
        renderGenerateButtonContent(i18n.generate_voice_now);
        if (wait > 0) startCooldownCountdown(wait);
        if (freeCharsLeft === 0) {
          // What comes next is on screen, above the player; the invitation does not cover credits still to use.
          scrollFeedbackIntoView(document.getElementById('freeUsedUp'));
        }
        const moment = freeCharsLeft > 0 ? (madeVoice ? 'post_generation' : null) : (document.getElementById('useCreditsBtn') ? null : 'quota_exhausted');
        if (madeVoice) inviteWhenHeard = inviteOpened ? null : moment;
        else if (moment && !inviteOpened) inviteFriend(moment);
      }
    }

    document.querySelectorAll('[data-use-credits]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      if (!(await handOver('credits'))) button.disabled = false;
    }));
    contentInput?.addEventListener('input', () => { freeTextRead = false; checkFreeLength(); });
    onEstimate = checkFreeLength; // another voice or pace, and the credits may cover the text, or no longer
    checkFreeLength();
    // A new confirmation link reloads the page: the text comes back after it (restoreStudioDraft).
    document.querySelector('.verify-email-form')?.addEventListener('submit', () => {
      try { if (contentInput?.value.trim()) sessionStorage.setItem(studioDraftKey, JSON.stringify({ content: contentInput.value, title: '' })); } catch (error) {}
    });
    @endif

    @if($freeMember ?? false)
    // The true number is asked for as the page opens: another account of theirs may have used some. The
    // device goes with it, so it is noted for every free member, with characters left or not (DemoLinkedAccounts).
    @if(($freeCharsLeft ?? 0) > 0)
    document.addEventListener('listen:demo-quota', (event) => {
      const left = formatNumber(Math.max(0, Number(event.detail?.total_remaining_chars) || 0));
      document.querySelectorAll('[data-free-left]').forEach((el) => { el.textContent = left; });
    });
    @endif
    (async () => {
      try { tellFreeQuota((await askFreeVoice(@json(route('demo.quota')), new FormData())).data?.quota); } catch (error) { /* the voice asks again */ }
    })();
    @endif

    @if(($freeMember ?? false) && ! $noVoiceNow)
    // The ready texts: under an empty box, or while one of them is in it.
    (() => {
      const box = document.getElementById('sampleTexts');
      if (!box || !contentInput) return;
      const texts = JSON.parse(box.dataset.samples || '{}');
      const show = () => {
        const text = contentInput.value.trim();
        box.hidden = text !== '' && !Object.values(texts).includes(text);
      };
      box.querySelectorAll('[data-sample]').forEach((button) => button.addEventListener('click', () => {
        contentInput.value = texts[button.dataset.sample] || '';
        contentInput.dispatchEvent(new Event('input', { bubbles: true }));
      }));
      contentInput.addEventListener('input', show);
      show();
    })();
    @endif

    async function submitVoiceForm(event) {
      event.preventDefault();
      if (!voiceForm || !generateBtn) return;
      if (generateInFlight) return;
      @if(!empty($demoInvite))
      // No credits, but free characters left: the voice is made here with those.
      return freeCharsLeft ? submitFreeVoice() : undefined;
      @endif
      if (@json($noVoiceNow)) return; // the button here is the one to the plans
      // No plan and no characters: the options are shown, generating needs a plan.
      if (@json((bool) ($planShowcase ?? false))) {
        showFormMessage('error', @json(\App\Support\InApp\InApp::hidesPlans() ? \App\Support\InApp\InApp::noCreditsLine(auth()->id()) : __('ui.pack.showcase_note')));
        return;
      }
      // Check if still in cooldown
      const remaining = getRemainingCooldown();
      if (remaining > 0) {
        return; // Silently ignore - button should be disabled anyway
      }
      if (translateToggle && translateSelect) {
        translateSelect.value = translateToggle.checked ? '1' : '0';
      }
      if (!isTranslateEnabled()) {
        syncLanguageToCurrentTextWhenTranslationOff();
      }
      syncKeepWords();
      dialogueMode?.settle();
      const submittedText = String(contentInput?.value || '').trim();
      // Its last reply was lost and the page is still finding out whether it was made:
      // the same text is not sent (and charged) again meanwhile.
      if (lostReplyCheck && lostReplyCheck.text === submittedText) {
        showFormMessage('note', i18n.voice_may_still_be_finishing);
        return;
      }
      showFormMessage(null, '');
      const defaultText = i18n.generate_voice_now;
      generateInFlight = true;
      generateBtn.disabled = true;
      renderGenerateButtonContent(i18n.generating, true);
      const newestJobIdBefore = newestOwnJobId();
      let data = null;
      let replyStatus = 0;
      let wasSuccessful = false;
      try {
        let response = null;
        try {
          response = await listenFetchWithFreshCsrf(queueUrl, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: new FormData(voiceForm),
          });
        } catch (networkError) {
          // No reply at all: looked for below, as after a gateway timeout.
        }
        if (replyWasLost(response ? response.status : 0)) {
          // Not called a failure: the voice may still come, so the page looks for it.
          startLostReplyCheck(submittedText, newestJobIdBefore);
          return;
        }
        replyStatus = response.status;
        if (replyStatus === 419) {
          // Refused before anything was made or charged.
          showPageExpired(formMessage);
          generateBtn.disabled = false;
          renderGenerateButtonContent(defaultText);
          return;
        }
        data = await response.json().catch(() => null);
        if (data?.job) upsertJobRow(data.job);
        if (data?.usage) updateUsagePanel(data.usage);
        if (data?.stats) updateStats(data.stats);
        @if($freeMember ?? false)
        // Not enough credits, but the free characters can make it: the studio opens again for those.
        if (data?.free_characters && await handOver('free')) return;
        @endif
        // The credits ran out: a paid plan is offered extra credits, with the same words
        // under the text once the dialog is closed without buying them.
        if (!response.ok && data?.out_of_credits && window.ListenExtraCredits) {
          const refusal = extractErrorMessage(data, i18n.voice_generation_failed, replyStatus);
          generateBtn.disabled = false;
          renderGenerateButtonContent(defaultText);
          const opened = await window.ListenExtraCredits.open({
            remaining: data.credits?.remaining,
            needed: data.credits?.needed,
            // Closed without buying: the refusal is said under the text, as before.
            onClose: (result) => { if (!result) showFormMessage('error', refusal); },
            onGenerate: () => { if (typeof voiceForm.requestSubmit === 'function') voiceForm.requestSubmit(generateBtn); },
          });
          if (opened) return;
        }
        if (!response.ok || !data || data.ok === false) throw new Error(extractErrorMessage(data, i18n.voice_generation_failed, replyStatus));
        wasSuccessful = true;
        if (data?.job?.audio_url) {
          // The player docks at the bottom of the screen: no jump away from the text.
          showGeneratedPreview(data.job);
        } else if (data?.job && isJobRunning(data.job)) {
          // A long text is made after the reply: the page checks on it and plays it when ready.
          showFormMessage('note', data.message || i18n.status_processing);
          beingMadeNoteJobId = Number(data.job.id);
          watchJob(data.job.id);
        }
        // Start cooldown after successful generation
        startCooldownCountdown(COOLDOWN_SECONDS);
      } catch (error) {
        const message = String(error?.message || i18n.voice_generation_failed);
        showFormMessage('error', message);
        // Check if server returned a rate limit with retry seconds
        const secondsMatch = message.match(/(\d+)\s*(second|ثانية|ثواني)/i);
        if (secondsMatch) {
          startCooldownCountdown(parseInt(secondsMatch[1], 10));
        } else {
          // Re-enable button on other errors
          generateBtn.disabled = false;
          renderGenerateButtonContent(defaultText);
        }
      } finally {
        generateInFlight = false;
      }
    }

    targetLanguage?.addEventListener('change', function() {
      renderVoiceOptions();
      renderDialectOptions();
      applyStudioDefaults();
      refreshCreditLive();
      noteOtherLanguage();
      // Chosen for the translation, or for a text that needs one: the note says to turn it on.
      if (isTranslateEnabled() || (languageNote && !languageNote.hidden)) {
        preferredTranslateLanguage = normalizeLanguage(targetLanguage.value);
        translateLanguageChosen = true;
      }
    });
    voiceSelect?.addEventListener('change', function() {
      rememberCurrentVoiceSelection();
      refreshCreditLive();
    });
    // The voice, its tier, the pace and dialogue mode change how long the text takes.
    document.getElementById('speed')?.addEventListener('input', refreshCreditLive);
    ['performance_style', 'emotion', 'dialect'].forEach(function (id) {
      document.getElementById(id)?.addEventListener('change', refreshCreditLive);
    });
    // After js/dialogue-mode.js has set the dialogue field from its switch.
    document.getElementById('dialogueToggle')?.addEventListener('change', function () { setTimeout(refreshCreditLive, 0); });
    translateToggle?.addEventListener('change', function() {
      if (translateSelect) translateSelect.value = translateToggle.checked ? '1' : '0';
      syncKeepWords();
      if (translateToggle.checked) {
        restorePreferredTranslationLanguage();
      } else {
        preferredTranslateLanguage = normalizeLanguage(targetLanguage?.value);
        translateLanguageChosen = true;
        syncLanguageToCurrentTextWhenTranslationOff(oppositeLanguage(preferredTranslateLanguage));
      }
      dialogueMode?.settle();
      noteOtherLanguage();
      updateTranslateHint();
    });
    // "Keep my words exactly": remembered on this browser; a reused voice keeps what it was made with.
    if (keepWordsToggle) {
      if (!@json((bool) ($reusePreset ?? null))) {
        try { keepWordsToggle.checked = window.localStorage.getItem(keepWordsStoreKey) === '1'; } catch (e) { /* no storage */ }
      }
      keepWordsToggle.addEventListener('change', function () {
        try { window.localStorage.setItem(keepWordsStoreKey, keepWordsToggle.checked ? '1' : '0'); } catch (e) { /* no storage */ }
      });
      // Any change of language, voice, dialect or dialogue decides again whether it shows.
      voiceForm?.addEventListener('change', function () { setTimeout(syncKeepWords, 0); });
      syncKeepWords();
    }
    voiceForm?.addEventListener('submit', submitVoiceForm);
    // Extra credits bought in their dialog: the balance shows them at once.
    window.addEventListener('listen:usage', (event) => updateUsagePanel(event.detail?.usage));
    window.addEventListener('listen:extra-credits-pending', () => {
      const pendingTag = document.getElementById('creditPendingTag');
      const extraTag = document.getElementById('creditExtraTag');
      if (pendingTag && (!extraTag || extraTag.hidden)) pendingTag.hidden = false;
      refreshCreditLive();
    });

    if (oldVoice) {
      preferredVoiceKeyByLanguage[normalizeLanguage(targetLanguage?.value)] = String(oldVoice || '').trim();
    }
    if (translateToggle && translateSelect) {
      translateToggle.checked = translateSelect.value === '1';
    }
    if (!isTranslateEnabled()) {
      preferredTranslateLanguage = oppositeLanguage(normalizeLanguage(targetLanguage?.value));
    }
    renderGenerateButtonContent(i18n.generate_voice_now);
    renderVoiceOptions();
    renderDialectOptions();
    applyStudioDefaults();

    // After "Use in studio" or "Reuse": the studio, with the speaker's card (first in the voice
    // library, js/voice-studio.js) on screen and focused, so it is plain who will speak. The
    // studio's top when the card shows from there, otherwise the card in the middle of the screen.
    function showPickedSpeaker() {
      const section = document.getElementById('generateVoiceSection');
      if (!section) return;
      const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
      const card = section.querySelector('[data-vs-lib-grid] .vs-voice.is-selected');
      if (!card) {
        section.scrollIntoView({ behavior, block: 'start' });
        return;
      }
      card.closest('[data-vs-lib-grid]').scrollTop = 0;
      card.focus({ preventScroll: true });
      const header = document.querySelector('.app-header')?.getBoundingClientRect().height || 0;
      const sectionTop = section.getBoundingClientRect().top + window.scrollY - header - 12;
      const box = card.getBoundingClientRect();
      const cardBottom = box.bottom + window.scrollY;
      const top = cardBottom - sectionTop <= window.innerHeight - header - 24
        ? sectionTop
        : box.top + window.scrollY - header - Math.max(12, (window.innerHeight - header - box.height) / 2);
      window.scrollTo({ top: Math.max(0, top), behavior });
    }

    function clonedVoiceLanguage(languageCode) {
      return String(languageCode || '').toLowerCase().startsWith('en') ? 'en' : 'ar';
    }

    window.openClonedVoiceInGenerator = function(voice) {
      const id = String(voice?.id || '').trim();
      if (!/^\d+$/.test(id) || !voiceSelect || !targetLanguage) return false;
      const key = `cloned_${id}`;
      const name = String(voice?.name || '').trim() || `Voice ${id}`;
      const languageCode = String(voice?.language_code || 'ar-XA');
      const lang = clonedVoiceLanguage(languageCode);
      if (!clonedVoices.some((entry) => String(entry.key) === key)) {
        clonedVoices.push({ id: Number(id), name, language_code: languageCode, key });
      }
      preferredVoiceKeyByLanguage[lang] = key;
      if (normalizeLanguage(targetLanguage.value) !== lang) {
        targetLanguage.value = lang;
        renderDialectOptions();
        applyStudioDefaults();
      }
      renderVoiceOptions();
      if (!setSelectValueIfAvailable(voiceSelect, key)) return false;
      preferredVoiceKeyByLanguage[lang] = key;
      voiceSelect.dispatchEvent(new Event('change', { bubbles: true }));
      voiceSelect.classList.add('vc-speaker-picked');
      setTimeout(() => voiceSelect.classList.remove('vc-speaker-picked'), 2200);
      setActiveDashboardSection('generateVoiceSection');
      if (window.localStorage) {
        window.localStorage.setItem('dashboard_active_section', 'generateVoiceSection');
      }
      const nextUrl = `${window.location.pathname}?cloned_voice=${encodeURIComponent(id)}#generateVoiceSection`;
      if (`${window.location.pathname}${window.location.search}${window.location.hash}` !== nextUrl) {
        history.replaceState(null, '', nextUrl);
      }
      showPickedSpeaker();
      dialogueMode?.settle();
      return true;
    };
    updateTranslateHint();
    loadJobsFromTable();
    renderJobsPage();
    // Voices still being made when the page opened are checked on too: those from the
    // last hour (by the server's clock), as an older one is stuck and the sweep fails it.
    const pageOpenedAtTs = {{ now()->getTimestamp() }};
    allJobs.filter((job) => !isDemoHistoryJob(job) && isJobRunning(job) && pageOpenedAtTs - Number(job.created_at_ts || 0) < 3600)
      .forEach((job) => watchJob(job.id));
    // A text kept by "Reload page" comes back once, into an empty box.
    (function restoreStudioDraft() {
      let draft = null;
      try {
        draft = JSON.parse(sessionStorage.getItem(studioDraftKey) || 'null');
        sessionStorage.removeItem(studioDraftKey);
      } catch (error) {}
      if (!draft?.content || !contentInput || contentInput.value.trim()) return;
      contentInput.value = String(draft.content);
      const titleInput = document.getElementById('voiceTitle');
      if (titleInput && !titleInput.value && draft.title) titleInput.value = String(draft.title);
      @if($freeMember ?? false)
      const readyTexts = document.getElementById('sampleTexts');
      if (readyTexts) readyTexts.hidden = true; // they have a text of their own
      @endif
      @if(!empty($demoInvite)) checkFreeLength(); @endif
    })();

    // Dialogue mode (js/dialogue-mode.js): two speakers, each with a premium voice
    // and their own dialect or accent.
    const dialogueMode = window.ListenDialogue?.init({
      textarea: contentInput,
      language: function () { return normalizeLanguage(targetLanguage?.value || 'ar'); },
      voices: function (lang) {
        return sortVoices((Array.isArray(voiceCatalog?.[lang]) ? voiceCatalog[lang] : []).filter(function (v) { return String(v?.tier || '') === 'hd'; }));
      },
      dialects: function (lang) { return dialectsByLanguage[lang] || []; },
      voiceLabel: voiceDisplayLabel,
      // The voices the member designed or cloned speak in a dialogue too, whatever their language, as in the library.
      own: function () {
        return [
          { label: designedVoiceGroupLabel, voices: designedVoices || [] },
          { label: clonedVoiceGroupLabel, voices: clonedVoices || [] },
        ];
      },
      studioLabel: pageLocale === 'ar' ? 'الأصوات المتاحة' : 'Available Voices',
    });
    targetLanguage?.addEventListener('change', function () { dialogueMode?.refresh(); });
    followText(); // a text the page came back with

    // One column: the chosen voice above the text; a tap scrolls to the library.
    (function () {
      const jump = document.getElementById('voiceJump');
      const select = document.getElementById('voice_key');
      const nameEl = document.getElementById('voiceJumpName');
      const faceEl = document.getElementById('voiceJumpFace');
      if (!jump || !select || !nameEl || !faceEl) return;
      let voices = {};
      try {
        voices = (JSON.parse(document.querySelector('#generateVoiceSection [data-vs-meta]')?.textContent || '{}') || {}).voices || {};
      } catch (e) { /* the button still names the voice */ }
      function refresh() {
        const option = select.options[select.selectedIndex];
        // In a dialogue the two speakers speak, not the voice chosen in the library.
        if (!option || !option.value || dialogueMode?.isOn()) { jump.hidden = true; return; }
        const label = String(option.textContent || '').trim();
        const avatar = String((voices[option.value] || {}).a || option.dataset.avatar || '');
        nameEl.textContent = label;
        faceEl.textContent = '';
        if (avatar) {
          const img = document.createElement('img');
          img.src = avatar;
          img.alt = '';
          img.width = 40;
          img.height = 40;
          faceEl.appendChild(img);
        } else {
          faceEl.textContent = label.charAt(0).toUpperCase();
        }
        jump.hidden = false;
      }
      select.addEventListener('change', refresh);
      document.getElementById('dialogueToggle')?.addEventListener('change', refresh);
      new MutationObserver(refresh).observe(select, { childList: true });
      refresh();
      jump.addEventListener('click', function () {
        const panel = document.querySelector('#generateVoiceSection .vs-panel');
        panel?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
      });
    })();

    // Live character counter
    function updateCharCounter() {
      if (!contentInput || !charCountEl || !charCounter) return;
      // Every character is charged, spaces and line breaks too (as the server counts them).
      const length = Array.from(contentInput.value.trim()).length;
      charCountEl.textContent = formatNumber(length);
      const fill = document.getElementById('charCounterFill');
      if (fill) fill.style.width = Math.min(100, (length / Math.max(1, maxCharsPerRequest)) * 100) + '%';
      refreshCreditLive();
      charCounter.classList.remove('warning', 'danger');
      if (length > maxCharsPerRequest) {
        charCounter.classList.add('danger');
      } else if (length > maxCharsPerRequest * 0.9) {
        charCounter.classList.add('warning');
      }
    }
    if (contentInput) {
      contentInput.addEventListener('input', updateCharCounter);
      updateCharCounter(); // initial count for old('content')
    }
    if (dashboardNavLinks.length) {
      const hashSectionId = sectionInAddress();
      const savedSectionId = String(window.localStorage?.getItem('dashboard_active_section') || '');
      const initialSectionId = validDashboardSectionIds.includes(hashSectionId)
        ? hashSectionId
        : (validDashboardSectionIds.includes(savedSectionId) ? savedSectionId : @json($dashboardStartSection));

      if (initialSectionId) {
        setActiveDashboardSection(initialSectionId, true);
      }

      dashboardNavLinks.forEach(function(link) {
        link.addEventListener('click', function(event) {
          event.preventDefault();
          const targetId = String(link.getAttribute('href') || '').replace(/^#/, '');
          if (!targetId) return;
          setActiveDashboardSection(targetId);
          showSectionTop(targetId);
          if (window.localStorage) {
            window.localStorage.setItem('dashboard_active_section', targetId);
          }
          if (window.location.hash !== '#' + targetId) {
            history.replaceState(null, '', '#' + targetId);
          } else {
            const section = document.getElementById(targetId);
            section?.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
        });
      });
    }

    window.addEventListener('hashchange', function() {
      syncSectionFromHash(true);
    });
    document.querySelectorAll('[data-dashboard-go]').forEach(function(link) {
      link.addEventListener('click', function(event) {
        const menuLink = document.querySelector('.dashboard-menu-link[href="#' + link.getAttribute('data-dashboard-go') + '"]');
        if (!menuLink) return;
        event.preventDefault();
        menuLink.click();
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    });

    // "Use in studio" on a designed voice: the voice picked in the generator, in its language.
    window.openDesignedVoiceInGenerator = function(voice) {
      const id = String(voice?.id || '').trim();
      if (!/^\d+$/.test(id) || !voiceSelect || !targetLanguage) return false;
      const key = `designed_${id}`;
      const lang = String(voice?.language || 'ar') === 'en' ? 'en' : 'ar';
      if (!designedVoices.some((entry) => String(entry.key) === key)) {
        designedVoices.unshift({ id: Number(id), name: String(voice?.name || '').trim() || `Voice ${id}`, language: lang, key, preview: voice?.url || '', avatar: voice?.avatar || '', tag: voice?.tag || '' });
      }
      preferredVoiceKeyByLanguage[lang] = key;
      if (normalizeLanguage(targetLanguage.value) !== lang) {
        targetLanguage.value = lang;
        renderDialectOptions();
        applyStudioDefaults();
      }
      renderVoiceOptions();
      if (!setSelectValueIfAvailable(voiceSelect, key)) return false;
      voiceSelect.dispatchEvent(new Event('change', { bubbles: true }));
      voiceSelect.classList.add('vc-speaker-picked');
      setTimeout(() => voiceSelect.classList.remove('vc-speaker-picked'), 2200);
      setActiveDashboardSection('generateVoiceSection');
      try { window.localStorage.setItem('dashboard_active_section', 'generateVoiceSection'); } catch (e) { /* no storage */ }
      history.replaceState(null, '', `${window.location.pathname}?designed_voice=${encodeURIComponent(id)}#generateVoiceSection`);
      showPickedSpeaker();
      dialogueMode?.settle();
      return true;
    };

    // A voice kept or deleted in the Voice Design section joins or leaves the voice list at once.
    document.addEventListener('listen:designed-voice', function (event) {
      const voice = event.detail || {};
      const key = String(voice.key || '');
      if (!key) return;
      const at = designedVoices.findIndex((entry) => String(entry.key) === key);
      if (voice.removed) {
        if (at >= 0) designedVoices.splice(at, 1);
      } else if (at < 0) {
        designedVoices.unshift({ id: Number(voice.id), name: String(voice.name || ''), language: voice.language === 'en' ? 'en' : 'ar', key, preview: voice.url || '', avatar: voice.avatar || '', tag: voice.tag || '' });
      }
      const picked = String(voiceSelect?.value || '');
      renderVoiceOptions();
      if (picked && voiceSelect) setSelectValueIfAvailable(voiceSelect, picked);
      dialogueMode?.refresh();
    });

    // A cloned voice that is ready, or deleted, without a reload.
    document.addEventListener('listen:cloned-voice', function (event) {
      const voice = event.detail || {};
      const id = String(voice.id || '');
      if (!/^\d+$/.test(id)) return;
      const key = `cloned_${id}`;
      const at = clonedVoices.findIndex((entry) => String(entry.key) === key);
      if (voice.removed ? at < 0 : at >= 0) return;
      if (voice.removed) clonedVoices.splice(at, 1);
      else clonedVoices.unshift({ id: Number(id), name: String(voice.name || '').trim() || `Voice ${id}`, language_code: String(voice.language_code || 'ar-XA'), key });
      const picked = String(voiceSelect?.value || '');
      renderVoiceOptions();
      if (picked && voiceSelect) setSelectValueIfAvailable(voiceSelect, picked);
      dialogueMode?.refresh();
    });

    (function openRequestedDesignedVoice() {
      const id = String(new URLSearchParams(window.location.search).get('designed_voice') || '').trim();
      const match = designedVoices.find((entry) => String(entry.id) === id);
      if (match) window.openDesignedVoiceInGenerator(match);
    })();

    (function openRequestedClonedVoice() {
      const params = new URLSearchParams(window.location.search);
      const id = String(params.get('cloned_voice') || '').trim();
      if (!/^\d+$/.test(id) || typeof window.openClonedVoiceInGenerator !== 'function') return;
      const match = clonedVoices.find((entry) => String(entry.id) === id);
      if (!match) return;
      window.openClonedVoiceInGenerator(match);
    })();
    @if(!empty($handOver))
      // Opened again for the free characters or the credits: what is said of it, by the button, is on screen.
      window.addEventListener('load', function () { setTimeout(function () { scrollFeedbackIntoView(formMessage); }, 60); });
    @elseif($reusePreset)
      // "Reuse" on a past generation: its speaker's card shown too, once the library has drawn it.
      window.addEventListener('load', function () { setTimeout(showPickedSpeaker, 60); });
    @endif
  </script>
  @if(($voiceCloningVisible ?? false) && ($voiceCloningEnabledGlobally ?? false))
  <script>
    (function() {
      'use strict';

      const form = document.getElementById('vcCreateForm');
      const voiceGrid = document.getElementById('vcVoiceGrid');
      const voicesTitle = document.getElementById('vcVoicesTitle');
      const emptyState = document.getElementById('vcEmptyState');
      const countText = document.querySelector('.vc-count');
      const createPanel = document.getElementById('vcCreatePanel');
      const limitNotice = document.getElementById('vcLimitNotice');
      const MIN_DURATION = {{ (int) ($voiceCloningMinDuration ?? 10) }};
      const MAX_DURATION = {{ (int) ($voiceCloningMaxDuration ?? 30) }};
      const MIN_CONSENT = {{ (int) ($voiceCloningMinConsent ?? 3) }};
      const MAX_VOICES = {{ (int) ($voiceCloningMaxVoices ?? 0) }};
      const consentScripts = @json($voiceCloningConsentScripts ?? []);
      const sampleTooShortText = @json(__('ui.voice_cloning.validation.audio_too_short', ['min' => $voiceCloningMinDuration ?? 10]));
      const sampleTooLongText = @json(__('ui.voice_cloning.validation.audio_too_long', ['max' => $voiceCloningMaxDuration ?? 30]));
      const consentMissingText = @json(__('ui.voice_cloning.validation.consent_audio_required'));
      const consentTooShortText = @json(__('ui.voice_cloning.validation.consent_too_short', ['min' => $voiceCloningMinConsent ?? 3]));
      const consentRequiredText = @json(__('ui.voice_cloning.validation.consent_required'));
      const nameRequiredText = @json(__('ui.voice_cloning.validation.name_required'));
      const unreadableFileText = @json(__('ui.voice_cloning.validation.audio_invalid_type'));
      const copyLabel = @json(__('ui.voice_cloning.consent_copy'));
      const copiedLabel = @json(__('ui.voice_cloning.consent_copied'));
      const sampleReadyText = @json(__('ui.voice_cloning.sample_ready'));
      const consentReadyText = @json(__('ui.voice_cloning.consent_ready'));
      const recordStartText = @json(__('ui.voice_cloning.record_start'));
      const recordingText = @json(__('ui.voice_cloning.recording_in_progress'));
      const tooShortRecordText = @json(__('ui.voice_cloning.recording_too_short', ['min' => $voiceCloningMinDuration ?? 10]));
      const tooLongRecordText = @json(__('ui.voice_cloning.recording_too_long', ['max' => $voiceCloningMaxDuration ?? 30]));
      let currentVoiceCount = {{ (int) ($voiceCloningCount ?? 0) }};
      const CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';
      const STORE_URL = '{{ route("voice-cloning.store") }}';
      const STATUS_URL_BASE = '{{ route("voice-cloning.status", ["id" => "__VOICE_ID__"]) }}'.replace('__VOICE_ID__', '');
      const DELETE_URL_BASE = '{{ route("voice-cloning.destroy", ["id" => "__VOICE_ID__"]) }}'.replace('__VOICE_ID__', '');
      const RETRY_URL_TEMPLATE = '{{ route("voice-cloning.retry", ["id" => "__VOICE_ID__"]) }}';
      const CONSENT_URL_TEMPLATE = '{{ route("voice-cloning.consent", ["id" => "__VOICE_ID__"]) }}';
      const reconsentTitleTemplate = @json(__('ui.voice_cloning.replace_consent_title', ['name' => '__NAME__']));
      const reconsentButtonText = @json(__('ui.voice_cloning.replace_consent_button'));
      const reconsentSubmitText = @json(__('ui.voice_cloning.replace_consent_submit'));
      const createSubmitText = @json(__('ui.voice_cloning.submit_button'));
      const getReadyTemplate = @json(__('ui.voice_cloning.get_ready', ['n' => '__N__']));
      const speakNowText = @json(__('ui.voice_cloning.speak_now'));
      const MIC_CONSTRAINTS = {
        audio: {
          channelCount: 1,
          echoCancellation: false,
          noiseSuppression: false,
          autoGainControl: true,
        },
      };
      let reconsentVoiceId = null;

      async function openMicrophone() {
        try {
          return await navigator.mediaDevices.getUserMedia(MIC_CONSTRAINTS);
        } catch (error) {
          if (error?.name === 'NotAllowedError' || error?.name === 'SecurityError') throw error;
          return navigator.mediaDevices.getUserMedia({ audio: true });
        }
      }

      function showPreview(audioId, blob) {
        const audio = document.getElementById(audioId);
        if (!audio) return;
        const playback = audio.closest('.vc-playback');
        if (audio.dataset.url) URL.revokeObjectURL(audio.dataset.url);
        if (!blob) {
          audio.removeAttribute('src');
          audio.dataset.url = '';
          audio.hidden = true;
          playback?.classList.remove('is-ready');
          if (playback) playback.hidden = true;
          return;
        }
        const url = URL.createObjectURL(blob);
        audio.dataset.url = url;
        audio.src = url;
        audio.hidden = false;
        if (playback) {
          playback.hidden = false;
          playback.classList.add('is-ready');
        }
      }
      const retryText = @json(__('ui.voice_cloning.retry_button'));
      const techDetailsText = @json(__('ui.voice_cloning.technical_details'));
      const GENERATOR_URL_BASE = '{{ route("dashboard") }}';
      const pageLocale = String(document.documentElement.lang || '{{ app()->getLocale() }}').toLowerCase();
      const statusLabels = {
        pending: @json(__('ui.voice_cloning.status_pending')),
        validating: @json(__('ui.voice_cloning.status_validating')),
        processing: @json(__('ui.voice_cloning.status_processing')),
        ready: @json(__('ui.voice_cloning.status_ready')),
        failed: @json(__('ui.voice_cloning.status_failed')),
      };
      const sourceTypeLabels = {
        upload: @json(__('ui.voice_cloning.upload_tab')),
        recording: @json(__('ui.voice_cloning.record_tab')),
      };
      const processingHintText = @json(__('ui.voice_cloning.processing_hint'));
      const failedHintText = @json(__('ui.voice_cloning.processing_failed_generic'));
      const useInGeneratorText = @json(__('ui.voice_cloning.use_in_generator'));
      const deleteVoiceText = @json(__('ui.voice_cloning.delete_voice'));
      const deleteConfirmText = @json(__('ui.voice_cloning.delete_confirm'));
      const delayedHintText = @json(__('ui.voice_cloning.processing_delayed'));
      const requestFailedText = @json(__('ui.voice_cloning.request_failed'));
      const networkErrorText = @json(__('ui.voice_cloning.network_error'));
      const deleteFailedText = @json(__('ui.voice_cloning.delete_failed'));
      const languageLabels = {
        'ar-XA': @json(__('ui.voice_cloning.language_ar')),
        'en-US': @json(__('ui.voice_cloning.language_en_us')),
        'en-GB': @json(__('ui.voice_cloning.language_en_gb')),
        'en-AU': @json(__('ui.voice_cloning.language_en_au')),
      };
      const pollers = new Map();

      function scrollAlertIntoView(alert) {
        if (!alert) return;
        alert.style.scrollMarginTop = '6.5rem';
        alert.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
      }

      function showAlert(type, message) {
        if (type !== 'error') return;
        const container = document.getElementById('vcAlerts');
        if (!container || !message) return;
        const text = String(message);
        const current = container.querySelector('.vc-alert');
        if (current && current.textContent === text) {
          scrollAlertIntoView(current);
          return;
        }
        container.replaceChildren();
        const alert = document.createElement('div');
        alert.className = 'vc-alert error';
        alert.setAttribute('role', 'alert');
        alert.textContent = text;
        container.appendChild(alert);
        scrollAlertIntoView(alert);
        setTimeout(() => {
          if (alert.isConnected) alert.remove();
        }, 7000);
      }

      // The reason the server gave, when it gave one: the studio's own `error`, a
      // `message` it wrote (beside ok/success false, such as an expired session,
      // or with form errors) or the form errors. Anything else, such as a server
      // error page, gets the translated fallback.
      function failureText(data, fallback) {
        const ownMessage = data?.ok === false || data?.success === false || data?.errors ? data?.message : '';
        const fieldErrors = Object.values(data?.errors || {}).flat().join(' ');
        return String(data?.error || ownMessage || fieldErrors || '').trim() || fallback;
      }

      function escapeHtml(value) {
        return String(value ?? '')
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;')
          .replace(/"/g, '&quot;')
          .replace(/'/g, '&#039;');
      }

      function escapeSelector(value) {
        const input = String(value ?? '');
        if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
          return CSS.escape(input);
        }
        return input.replace(/[^a-zA-Z0-9_-]/g, '\\$&');
      }

      function updateCountUI() {
        // What is left to make on the plan (a deleted voice keeps its place for a while: vcDeletedNote).
        if (countText && window.ListenQuota) {
          window.ListenQuota(countText, MAX_VOICES - currentVoiceCount, MAX_VOICES);
        }

        const canCreateMore = MAX_VOICES > 0 && currentVoiceCount < MAX_VOICES;
        if (createPanel) {
          createPanel.style.display = canCreateMore ? '' : 'none';
        }
        if (limitNotice) {
          const atLimit = MAX_VOICES > 0 && currentVoiceCount > 0 && currentVoiceCount >= MAX_VOICES;
          limitNotice.style.display = atLimit ? '' : 'none';
        }
      }

      function updateEmptyStateUI() {
        const hasCards = Boolean(voiceGrid && voiceGrid.querySelector('.vc-card'));
        if (voiceGrid) {
          voiceGrid.style.display = hasCards ? '' : 'none';
        }
        if (voicesTitle) {
          voicesTitle.style.display = hasCards ? '' : 'none';
        }
        if (emptyState) {
          emptyState.style.display = hasCards ? 'none' : '';
        }
      }

      function currentDisplayedPercent(card) {
        const node = card?.querySelector('[data-vc-progress-percent]');
        const value = Number(String(node?.textContent || '').replace(/[^\d.]/g, ''));
        return Number.isFinite(value) ? value : 0;
      }

      function statusProgress(status, elapsedSeconds = 0, serverProgress = null, previous = 0) {
        const normalized = String(status || '').toLowerCase();
        if (normalized === 'ready' || normalized === 'failed') return 100;

        const elapsed = Math.max(0, Number(elapsedSeconds) || 0);
        const range = {
          pending: [12, 36],
          validating: [40, 66],
          processing: [70, 96],
        }[normalized] || [8, 90];
        const floor = range[0];
        const cap = range[1];
        let next = Math.min(cap, floor + Math.floor(elapsed / 3));
        const server = Number(serverProgress);
        if (Number.isFinite(server)) {
          next = Math.max(next, Math.min(normalized === 'pending' || normalized === 'validating' || normalized === 'processing' ? cap : 100, server));
        }
        const prior = Number(previous);
        if (Number.isFinite(prior) && prior > 0 && prior < 100) {
          next = Math.max(next, Math.min(cap, prior));
        }
        return Math.max(floor, Math.min(cap, next));
      }

      function ensureProcessingHint(card, visible) {
        let hint = card.querySelector('.vc-processing-hint');
        if (visible) {
          if (!hint) {
            hint = document.createElement('div');
            hint.className = 'vc-processing-hint';
            const actions = card.querySelector('.vc-card-actions');
            card.insertBefore(hint, actions || null);
          }
          hint.textContent = processingHintText;
        } else if (hint) {
          hint.remove();
        }
      }

      function ensureFailureHint(card, visible, message = null) {
        let hint = card.querySelector('.vc-failure-hint');
        if (visible) {
          if (!hint) {
            hint = document.createElement('div');
            hint.className = 'vc-alert error vc-failure-hint';
            const actions = card.querySelector('.vc-card-actions');
            card.insertBefore(hint, actions || null);
          }
          hint.textContent = String(message || failedHintText);
        } else if (hint) {
          hint.remove();
        }
      }

      function ensureTechDetail(card, detail) {
        let box = card.querySelector('.vc-tech-detail');
        const text = String(detail || '').trim();
        if (!text) {
          box?.remove();
          return;
        }
        if (!box) {
          box = document.createElement('details');
          box.className = 'vc-tech-detail';
          const summary = document.createElement('summary');
          summary.textContent = techDetailsText;
          const code = document.createElement('code');
          code.setAttribute('dir', 'ltr');
          box.append(summary, code);
          const hint = card.querySelector('.vc-failure-hint');
          if (hint) hint.after(box);
          else card.insertBefore(box, card.querySelector('.vc-card-actions') || null);
        }
        box.querySelector('code').textContent = text;
      }

      function setRetryButton(card, voiceId, show) {
        const actions = card.querySelector('.vc-card-actions');
        if (!actions) return;
        let button = actions.querySelector('.vc-retry-btn');
        if (!show) {
          button?.remove();
          return;
        }
        if (!button) {
          button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-primary vc-retry-btn';
          button.textContent = retryText;
          actions.insertBefore(button, actions.firstChild || null);
        }
        button.dataset.voiceId = String(voiceId);
        button.disabled = false;
      }

      function setReconsentButton(card, voiceId, show) {
        const actions = card.querySelector('.vc-card-actions');
        if (!actions) return;
        let button = actions.querySelector('.vc-reconsent-btn');
        if (!show) {
          button?.remove();
          return;
        }
        if (!button) {
          button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-primary vc-reconsent-btn';
          button.textContent = reconsentButtonText;
          actions.insertBefore(button, actions.firstChild || null);
        }
        button.dataset.voiceId = String(voiceId);
      }

      function setReconsentMode(voiceId, voiceName) {
        reconsentVoiceId = voiceId ? String(voiceId) : null;
        const active = Boolean(reconsentVoiceId);
        const banner = document.getElementById('vcReconsentBanner');
        const title = document.getElementById('vcReconsentTitle');
        const createTitle = document.getElementById('vcCreateTitle');
        const guidelines = document.getElementById('vcGuidelines');
        const steps = document.querySelector('.vc-steps');
        const backButton = document.getElementById('vcBackStep');
        const submitText = document.getElementById('vcSubmitText');
        if (banner) banner.hidden = !active;
        if (title) title.textContent = active ? reconsentTitleTemplate.replace('__NAME__', String(voiceName || '')) : '';
        if (createTitle) createTitle.hidden = active;
        if (guidelines) guidelines.hidden = active;
        if (steps) steps.hidden = active;
        if (backButton) backButton.hidden = active;
        if (submitText) submitText.textContent = active ? reconsentSubmitText : createSubmitText;
        consentBlob = null;
        showPreview('vcConsentPreview', null);
        setConsentDuration(0);
        const consentTimerEl = document.getElementById('vcConsentTimer');
        if (consentTimerEl) consentTimerEl.textContent = '00:00';
        const consentFile = document.getElementById('vcConsentFileInput');
        if (consentFile) consentFile.value = '';
        const consentCheckbox = document.getElementById('vcConsent');
        if (consentCheckbox) consentCheckbox.checked = false;
        if (active) {
          if (createPanel) createPanel.style.display = '';
          showStep(2);
          createPanel?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } else {
          showStep(1);
          updateCountUI();
        }
      }

      function ensureProgressUI(card) {
        let progress = card.querySelector('[data-vc-progress]');
        if (!progress) {
          progress = document.createElement('div');
          progress.className = 'vc-progress';
          progress.setAttribute('data-vc-progress', '1');
          progress.innerHTML = `
            <div class="vc-progress-track">
              <div class="vc-progress-fill" data-vc-progress-fill></div>
            </div>
            <div class="vc-progress-meta">
              <span data-vc-progress-status></span>
              <span data-vc-progress-percent></span>
            </div>
            <div class="vc-progress-delay" data-vc-progress-delay></div>
          `;
          const actions = card.querySelector('.vc-card-actions');
          card.insertBefore(progress, actions || null);
        }
        return progress;
      }

      function updateProgressUI(card, status, elapsedSeconds, delayed = false, serverProgress = null) {
        const progress = ensureProgressUI(card);
        const normalized = String(status || '').toLowerCase();
        const isProcessing = ['pending', 'validating', 'processing'].includes(normalized);
        if (!isProcessing) {
          progress.classList.add('is-hidden');
          progress.classList.remove('is-delayed');
          return;
        }

        progress.classList.remove('is-hidden');
        progress.classList.toggle('is-delayed', Boolean(delayed));

        const percent = statusProgress(normalized, Number(elapsedSeconds || 0), serverProgress, currentDisplayedPercent(card));
        const fill = progress.querySelector('[data-vc-progress-fill]');
        const statusText = progress.querySelector('[data-vc-progress-status]');
        const percentText = progress.querySelector('[data-vc-progress-percent]');
        const delayText = progress.querySelector('[data-vc-progress-delay]');
        if (fill) fill.style.width = `${percent}%`;
        if (statusText) statusText.textContent = statusLabels[normalized] || normalized.toUpperCase();
        if (percentText) percentText.textContent = `${Math.round(percent)}%`;
        if (delayText) delayText.textContent = delayed ? delayedHintText : '';
      }

      function setUseButton(card, voiceId, show) {
        const actions = card.querySelector('.vc-card-actions');
        if (!actions) return;
        let link = actions.querySelector('[data-vc-action="use"]');

        if (!show) {
          link?.remove();
          return;
        }

        const href = `${GENERATOR_URL_BASE}?cloned_voice=${encodeURIComponent(String(voiceId))}#generateVoiceSection`;
        if (!link) {
          link = document.createElement('a');
          link.className = 'btn btn-primary';
          link.setAttribute('data-vc-action', 'use');
          link.textContent = useInGeneratorText;
          actions.insertBefore(link, actions.firstChild || null);
        }
        link.setAttribute('href', href);
      }

      function setDeleteButton(card, show) {
        const actions = card.querySelector('.vc-card-actions');
        if (!actions) return;
        let button = actions.querySelector('.vc-delete-btn');
        if (!show) {
          button?.remove();
          return;
        }
        if (button) return;
        button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-ghost vc-delete-btn';
        button.dataset.voiceId = String(card.dataset.voiceId || '');
        button.dataset.confirm = deleteConfirmText;
        button.textContent = deleteVoiceText;
        button.title = deleteVoiceText;
        actions.appendChild(button);
      }

      function focusCard(voiceId) {
        if (!voiceGrid || !voiceId) return;
        const card = voiceGrid.querySelector(`.vc-card[data-voice-id="${escapeSelector(String(voiceId))}"]`);
        if (!card) return;
        card.classList.add('vc-card-highlight');
        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(() => card.classList.remove('vc-card-highlight'), 1800);
      }

      function applyStatusToCard(card, payload) {
        if (!card || !payload) return;
        const previousStatus = String(card.dataset.status || '').toLowerCase();
        const status = String(payload.status || previousStatus || 'pending').toLowerCase();
        if (payload.language_code) card.dataset.languageCode = String(payload.language_code);
        if (payload.name) card.dataset.voiceName = String(payload.name);
        card.dataset.status = status;
        if (status === 'failed' && previousStatus && previousStatus !== 'failed') {
          currentVoiceCount = Math.max(0, currentVoiceCount - 1);
          updateCountUI();
        }

        const createdTs = Number(payload.created_at_ts || card.dataset.createdTs || Math.floor(Date.now() / 1000));
        card.dataset.createdTs = String(createdTs);
        // A retry starts a new attempt; progress is measured from that, not from creation.
        const startedTs = Number(payload.started_at_ts || card.dataset.startedTs || createdTs);
        card.dataset.startedTs = String(startedTs);

        const rawElapsed = Number(payload.elapsed_seconds);
        const fallbackElapsed = Math.max(0, Math.floor(Date.now() / 1000) - startedTs);
        const elapsedSeconds = Number.isFinite(rawElapsed) ? Math.max(0, rawElapsed) : fallbackElapsed;
        const serverProgress = Number(payload.progress_percent ?? NaN);
        const failureReason = String(payload.failure_reason || card.dataset.failureReason || '').trim();
        if (failureReason) {
          card.dataset.failureReason = failureReason;
        }
        const isDelayed = Boolean(payload.is_delayed || (['pending', 'validating', 'processing'].includes(status) && elapsedSeconds >= 90));

        const statusBadge = card.querySelector('.vc-status');
        // The server's label: a failure on our side is not called a bad take.
        const statusText = String(payload.status_label || statusLabels[status] || status.toUpperCase());
        // Rewritten only when the status changes, so screen readers hear it once, not on every check.
        if (statusBadge && (statusBadge.textContent.trim() !== statusText || !statusBadge.classList.contains(status))) {
          statusBadge.className = `vc-status ${status}`;
          statusBadge.innerHTML = `${['pending', 'validating', 'processing'].includes(status) ? '<span class="dot"></span>' : ''}${escapeHtml(statusText)}`;
        }

        ensureProcessingHint(card, ['pending', 'validating', 'processing'].includes(status));
        ensureFailureHint(card, status === 'failed', failureReason);
        if (status !== 'failed') ensureTechDetail(card, '');
        else if (payload.failure_detail !== undefined) ensureTechDetail(card, payload.failure_detail);
        updateProgressUI(card, status, elapsedSeconds, isDelayed, serverProgress);
        setUseButton(card, payload.id || card.dataset.voiceId, status === 'ready');
        if (status === 'ready') {
          document.dispatchEvent(new CustomEvent('listen:cloned-voice', {
            detail: { id: payload.id || card.dataset.voiceId, name: card.dataset.voiceName, language_code: card.dataset.languageCode },
          }));
        }
        setDeleteButton(card, true);
        if (status !== 'failed') setRetryButton(card, payload.id || card.dataset.voiceId, false);
        else if (payload.can_retry !== undefined) setRetryButton(card, payload.id || card.dataset.voiceId, Boolean(payload.can_retry));
        if (status !== 'failed') setReconsentButton(card, payload.id || card.dataset.voiceId, false);
        else if (payload.can_replace_consent !== undefined) setReconsentButton(card, payload.id || card.dataset.voiceId, Boolean(payload.can_replace_consent));
      }

      function startPolling(voiceId) {
        const id = String(voiceId || '').trim();
        if (!id || pollers.has(id)) return;

        const run = async () => {
          const card = document.querySelector(`.vc-card[data-voice-id="${escapeSelector(id)}"]`);
          if (!card) {
            stopPolling(id);
            return;
          }
          try {
            const response = await fetch(`${STATUS_URL_BASE}${id}`, {
              headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
            });
            if (!response.ok) {
              if ([401, 403, 404, 419].includes(response.status)) stopPolling(id);
              return;
            }
            const data = await response.json().catch(() => ({}));
            applyStatusToCard(card, data);
            if (String(data?.status || '').toLowerCase() === 'ready' || String(data?.status || '').toLowerCase() === 'failed') {
              stopPolling(id);
            }
          } catch (_error) {
            // Keep polling on transient errors.
          }
        };

        run();
        const timerId = setInterval(run, 4500);
        pollers.set(id, timerId);
      }

      function stopPolling(voiceId) {
        const id = String(voiceId || '').trim();
        if (!id) return;
        const timerId = pollers.get(id);
        if (timerId) {
          clearInterval(timerId);
          pollers.delete(id);
        }
      }

      function buildVoiceCardHtml(voice) {
        const voiceId = String(voice?.id || '').trim();
        const status = String(voice?.status || 'pending').toLowerCase();
        const isProcessing = ['pending', 'validating', 'processing'].includes(status);
        const failureReason = escapeHtml(String(voice?.failure_reason || failedHintText));
        const sourceType = String(voice?.source_type || 'upload').toLowerCase();
        const sourceLabel = sourceTypeLabels[sourceType] || sourceTypeLabels.upload;
        const createdTs = Number(voice?.created_at_ts || Math.floor(Date.now() / 1000));
        // Arabic month names with 0-9, as the cards the server writes.
        const createdLabel = new Date(createdTs * 1000).toLocaleDateString(pageLocale.startsWith('ar') ? 'ar-EG-u-nu-latn' : 'en-US', {
          year: 'numeric',
          month: 'short',
          day: '2-digit',
        });
        const percent = statusProgress(status, 0, Number(voice?.progress_percent ?? NaN));
        const languageCode = String(voice?.language_code || 'ar-XA');
        const languageLabel = languageLabels[languageCode] || languageCode;
        const name = escapeHtml(String(voice?.name || `Voice ${voiceId}`));
        const statusLabel = escapeHtml(String(voice?.status_label || statusLabels[status] || status.toUpperCase()));
        const metaLabel = `${escapeHtml(languageLabel)} &middot; ${escapeHtml(sourceLabel)}`;

        return `
          <article class="vc-card" data-voice-id="${escapeHtml(voiceId)}" data-voice-name="${name}" data-language-code="${escapeHtml(languageCode)}" data-status="${escapeHtml(status)}" data-created-ts="${createdTs}" data-started-ts="${Number(voice?.started_at_ts || createdTs)}" data-failure-reason="${failureReason}">
            <span class="vc-card-avatar" aria-hidden="true"></span>
            <div class="vc-card-header">
              <h3 class="vc-card-name">${name}</h3>
              <span class="vc-status ${escapeHtml(status)}" role="status">${isProcessing ? '<span class="dot"></span>' : ''}${statusLabel}</span>
            </div>
            <div class="vc-card-meta">
              <span>{{ __('ui.voice_cloning.created_on') }} ${escapeHtml(createdLabel)}</span>
              <span>${metaLabel}</span>
            </div>
            ${status === 'failed' ? `<div class="vc-alert error vc-failure-hint">${failureReason}</div>` : ''}
            ${isProcessing ? `<div class="vc-processing-hint">${escapeHtml(processingHintText)}</div>` : ''}
            <div class="vc-progress ${isProcessing ? '' : 'is-hidden'}" data-vc-progress>
              <div class="vc-progress-track">
                <div class="vc-progress-fill" data-vc-progress-fill style="width: ${Math.round(percent)}%"></div>
              </div>
              <div class="vc-progress-meta">
                <span data-vc-progress-status>${statusLabel}</span>
                <span data-vc-progress-percent>${Math.round(percent)}%</span>
              </div>
              <div class="vc-progress-delay" data-vc-progress-delay></div>
            </div>
            <div class="vc-card-actions">
              ${status === 'ready' ? `<a href="${GENERATOR_URL_BASE}?cloned_voice=${encodeURIComponent(voiceId)}#generateVoiceSection" class="btn btn-primary" data-vc-action="use">${escapeHtml(useInGeneratorText)}</a>` : `<button type="button" class="btn btn-ghost vc-delete-btn" data-voice-id="${escapeHtml(voiceId)}" data-confirm="${escapeHtml(deleteConfirmText)}" title="${escapeHtml(deleteVoiceText)}">${escapeHtml(deleteVoiceText)}</button>`}
            </div>
          </article>
        `;
      }

      function upsertVoiceCard(voice) {
        if (!voiceGrid || !voice?.id) return;
        const voiceId = String(voice.id);
        let card = voiceGrid.querySelector(`.vc-card[data-voice-id="${escapeSelector(voiceId)}"]`);
        if (!card) {
          voiceGrid.insertAdjacentHTML('afterbegin', buildVoiceCardHtml(voice));
          card = voiceGrid.querySelector(`.vc-card[data-voice-id="${escapeSelector(voiceId)}"]`);
        }
        if (!card) return;
        applyStatusToCard(card, voice);
      }

      function resetCreateFormUi() {
        form?.reset();
        showPreview('vcRecPreview', null);
        showPreview('vcConsentPreview', null);
        setConsentLanguage(document.getElementById('vcLanguage')?.value || 'ar-XA');
        document.getElementById('vcSourceType').value = 'upload';
        uploadDuration = 0;
        recordDuration = 0;
        uploadMeasureToken += 1;
        consentMeasureToken += 1;
        setAudioDuration(0);
        setConsentDuration(0);
        recordedBlob = null;
        consentBlob = null;

        if (timer) timer.textContent = '00:00';
        if (recHint) {
          recHint.textContent = recordStartText;
          recHint.style.color = '';
        }
        if (recActions) recActions.style.display = 'none';
        recBtn?.classList.remove('recording');
        document.getElementById('vcRecorder')?.classList.remove('live');

        if (fileInput) fileInput.value = '';
        if (fileInfo) fileInfo.style.display = 'none';
        if (uploadZone) uploadZone.style.display = '';
        const sampleRange = document.getElementById('vcSampleRange');
        if (sampleRange) sampleRange.className = 'vc-range';

        const consentTimer = document.getElementById('vcConsentTimer');
        const consentHint = document.getElementById('vcConsentRecHint');
        const consentActions = document.getElementById('vcConsentRecActions');
        const consentFile = document.getElementById('vcConsentFileInput');
        const consentInfo = document.getElementById('vcConsentFileInfo');
        const consentZone = document.getElementById('vcConsentUploadZone');
        if (consentTimer) consentTimer.textContent = '00:00';
        if (consentHint) {
          consentHint.textContent = recordStartText;
          consentHint.style.color = '';
        }
        if (consentActions) consentActions.style.display = 'none';
        document.getElementById('vcConsentRecBtn')?.classList.remove('recording');
        document.getElementById('vcConsentRecorder')?.classList.remove('live');
        if (consentFile) consentFile.value = '';
        if (consentInfo) consentInfo.style.display = 'none';
        if (consentZone) consentZone.style.display = '';

        document.querySelectorAll('.vc-tab').forEach((tab) => tab.classList.remove('active'));
        document.querySelector('.vc-tab[data-tab="upload"]')?.classList.add('active');
        const uploadPanel = document.getElementById('vcUploadPanel');
        const recordPanel = document.getElementById('vcRecordPanel');
        if (uploadPanel) uploadPanel.style.display = '';
        if (recordPanel) recordPanel.style.display = 'none';
        showStep(1);
        syncConsentScript();
      }

      document.querySelectorAll('.vc-tab').forEach((tab) => {
        tab.addEventListener('click', function() {
          document.querySelectorAll('.vc-tab').forEach((t) => t.classList.remove('active'));
          this.classList.add('active');
          const mode = this.dataset.tab || 'upload';
          const sourceType = document.getElementById('vcSourceType');
          const uploadPanel = document.getElementById('vcUploadPanel');
          const recordPanel = document.getElementById('vcRecordPanel');
          if (sourceType) sourceType.value = mode;
          setAudioDuration(mode === 'recording' ? recordDuration : uploadDuration);
          if (uploadPanel) uploadPanel.style.display = mode === 'upload' ? '' : 'none';
          if (recordPanel) recordPanel.style.display = mode === 'recording' ? '' : 'none';
        });
      });

      const uploadZone = document.getElementById('vcUploadZone');
      const fileInput = document.getElementById('vcFileInput');
      const fileInfo = document.getElementById('vcFileInfo');
      const fileName = document.getElementById('vcFileName');
      const fileRemove = document.getElementById('vcFileRemove');

      function setAudioDuration(seconds) {
        const durationEl = document.getElementById('vcAudioDuration');
        if (durationEl) durationEl.value = String(seconds || 0);
      }

      let uploadDuration = 0;
      let recordDuration = 0;
      let uploadMeasureToken = 0;
      let consentMeasureToken = 0;

      // Seconds of audio in a file, or null when the browser cannot read it.
      // Recorder WebM files report Infinity until fully decoded, so decode as a fallback.
      async function measureDuration(file) {
        const fromMedia = await new Promise((resolve) => {
          const audio = new Audio();
          const url = URL.createObjectURL(file);
          let settled = false;
          const done = (value) => {
            if (settled) return;
            settled = true;
            URL.revokeObjectURL(url);
            resolve(value);
          };
          audio.preload = 'metadata';
          audio.addEventListener('loadedmetadata', () => done(audio.duration));
          audio.addEventListener('error', () => done(NaN));
          setTimeout(() => done(NaN), 8000);
          audio.src = url;
        });
        if (Number.isFinite(fromMedia) && fromMedia > 0) return fromMedia;

        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return null;
        let context = null;
        try {
          context = new AudioCtx();
          const raw = await file.arrayBuffer();
          const decoded = await new Promise((resolve, reject) => {
            const pending = context.decodeAudioData(raw, resolve, reject);
            if (pending && typeof pending.then === 'function') pending.then(resolve, reject);
          });
          return Number.isFinite(decoded?.duration) ? decoded.duration : null;
        } catch (_error) {
          return null;
        } finally {
          try { await context?.close?.(); } catch (_error) {}
        }
      }

      async function handleFileSelect(file) {
        if (!file || !fileName || !fileInfo || !uploadZone) return;
        fileName.textContent = `{{ __('ui.voice_cloning.upload_selected') }} ${file.name} (${(file.size / 1024 / 1024).toFixed(1)} MB)`;
        fileInfo.style.display = '';
        uploadZone.style.display = 'none';
        const showingUpload = () => String(document.getElementById('vcSourceType')?.value || 'upload') === 'upload';
        uploadDuration = 0;
        if (showingUpload()) setAudioDuration(0);
        const token = ++uploadMeasureToken;
        const measured = await measureDuration(file);
        if (token !== uploadMeasureToken) return;
        const range = document.getElementById('vcSampleRange');
        if (measured === null) {
          if (range) {
            range.textContent = '';
            range.className = 'vc-range bad';
          }
          showAlert('error', unreadableFileText);
          return;
        }
        const duration = Math.round(measured);
        uploadDuration = duration;
        if (showingUpload()) setAudioDuration(duration);
        if (range) {
          range.textContent = `${duration}s`;
          range.className = duration >= MIN_DURATION && duration <= MAX_DURATION ? 'vc-range ok' : 'vc-range bad';
        }
        if (duration < MIN_DURATION) {
          showAlert('error', sampleTooShortText);
        } else if (duration > MAX_DURATION) {
          showAlert('error', sampleTooLongText);
        }
      }

      if (uploadZone && fileInput && fileInfo) {
        ['dragover', 'dragenter'].forEach((eventName) => {
          uploadZone.addEventListener(eventName, (event) => {
            event.preventDefault();
            uploadZone.classList.add('dragover');
          });
        });
        ['dragleave', 'drop'].forEach((eventName) => {
          uploadZone.addEventListener(eventName, (event) => {
            event.preventDefault();
            uploadZone.classList.remove('dragover');
          });
        });
        uploadZone.addEventListener('drop', (event) => {
          const dropped = event.dataTransfer?.files?.[0];
          if (!dropped) return;
          fileInput.files = event.dataTransfer.files;
          handleFileSelect(dropped);
        });
        fileInput.addEventListener('change', function() {
          if (this.files?.[0]) handleFileSelect(this.files[0]);
        });
      }

      if (fileRemove && fileInput && fileInfo && uploadZone) {
        fileRemove.addEventListener('click', function() {
          fileInput.value = '';
          fileInfo.style.display = 'none';
          uploadZone.style.display = '';
          uploadMeasureToken += 1;
          uploadDuration = 0;
          setAudioDuration(0);
        });
      }

      let mediaRecorder = null;
      let audioChunks = [];
      let recordingStart = 0;
      let timerInterval = null;
      let recordedBlob = null;
      let consentBlob = null;
      let consentRecorder = null;
      let consentChunks = [];
      let consentStarted = 0;
      let consentTimerInterval = null;

      const recBtn = document.getElementById('vcRecBtn');
      const timer = document.getElementById('vcTimer');
      const recHint = document.getElementById('vcRecHint');
      const recActions = document.getElementById('vcRecActions');
      const recRetry = document.getElementById('vcRecRetry');

      function getSupportedMime() {
        const mimes = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];
        for (const mime of mimes) {
          if (MediaRecorder.isTypeSupported(mime)) return mime;
        }
        return '';
      }

      const STOP_TAIL_MS = 700;
      let sampleStopping = false;
      let consentStopping = false;
      let consentCountdownTimer = null;

      // Keep recording briefly after the tap so the last word is not cut off.
      function stopRecording() {
        if (!mediaRecorder || mediaRecorder.state !== 'recording' || sampleStopping) return;
        sampleStopping = true;
        if (recBtn) recBtn.classList.remove('recording');
        const recorder = mediaRecorder;
        setTimeout(() => {
          if (timerInterval) clearInterval(timerInterval);
          if (recorder.state === 'recording') recorder.stop();
          sampleStopping = false;
        }, STOP_TAIL_MS);
      }

      async function startRecording() {
        try {
          const stream = await openMicrophone();
          audioChunks = [];
          mediaRecorder = new MediaRecorder(stream, { mimeType: getSupportedMime() });
          mediaRecorder.ondataavailable = (event) => { if (event.data.size > 0) audioChunks.push(event.data); };
          mediaRecorder.onstop = () => {
            stream.getTracks().forEach((track) => track.stop());
            const recorderMimeType = String(mediaRecorder.mimeType || 'audio/webm').trim() || 'audio/webm';
            recordedBlob = new Blob(audioChunks, { type: recorderMimeType });
            showPreview('vcRecPreview', recordedBlob);
            const duration = Math.round((Date.now() - recordingStart) / 1000);
            recordDuration = duration;
            setAudioDuration(duration);
            document.getElementById('vcRecorder')?.classList.remove('live');
            if (recHint) {
              if (duration < MIN_DURATION) {
                recHint.textContent = tooShortRecordText;
                recHint.style.color = '#dc2626';
              } else if (duration > MAX_DURATION) {
                recHint.textContent = tooLongRecordText;
                recHint.style.color = '#dc2626';
              } else {
                recHint.textContent = `${duration}s · ${sampleReadyText}`;
                recHint.style.color = '#16a34a';
              }
            }
            if (recActions) recActions.style.display = '';
          };

          mediaRecorder.start(250);
          recordingStart = Date.now();
          showPreview('vcRecPreview', null);
          if (recBtn) recBtn.classList.add('recording');
          document.getElementById('vcRecorder')?.classList.add('live');
          if (recHint) {
            recHint.textContent = recordingText;
            recHint.style.color = '';
          }
          if (recActions) recActions.style.display = 'none';

          timerInterval = setInterval(() => {
            const elapsed = Math.round((Date.now() - recordingStart) / 1000);
            const m = String(Math.floor(elapsed / 60)).padStart(2, '0');
            const s = String(elapsed % 60).padStart(2, '0');
            if (timer) timer.textContent = `${m}:${s}`;
            if (elapsed >= MAX_DURATION) stopRecording();
          }, 250);
        } catch (error) {
          if (error?.name === 'NotAllowedError') {
            showAlert('error', '{{ __("ui.voice_cloning.mic_permission_denied") }}');
          } else {
            showAlert('error', '{{ __("ui.voice_cloning.mic_not_available") }}');
          }
        }
      }

      if (recBtn) {
        recBtn.addEventListener('click', async function() {
          if (mediaRecorder && mediaRecorder.state === 'recording') stopRecording();
          else await startRecording();
        });
      }

      if (recRetry) {
        recRetry.addEventListener('click', function() {
          recordedBlob = null;
          showPreview('vcRecPreview', null);
          if (timer) timer.textContent = '00:00';
          if (recHint) {
            recHint.textContent = recordStartText;
            recHint.style.color = '';
          }
          if (recActions) recActions.style.display = 'none';
          if (recBtn) recBtn.classList.remove('recording');
          recordDuration = 0;
          setAudioDuration(0);
        });
      }

      function setConsentDuration(seconds) {
        const durationEl = document.getElementById('vcConsentDuration');
        if (durationEl) durationEl.value = String(seconds || 0);
      }

      function encodeWav(samples, sampleRate) {
        const buffer = new ArrayBuffer(44 + samples.length * 2);
        const view = new DataView(buffer);
        const writeText = (offset, text) => {
          for (let i = 0; i < text.length; i += 1) view.setUint8(offset + i, text.charCodeAt(i));
        };
        writeText(0, 'RIFF');
        view.setUint32(4, 36 + samples.length * 2, true);
        writeText(8, 'WAVE');
        writeText(12, 'fmt ');
        view.setUint32(16, 16, true);
        view.setUint16(20, 1, true);
        view.setUint16(22, 1, true);
        view.setUint32(24, sampleRate, true);
        view.setUint32(28, sampleRate * 2, true);
        view.setUint16(32, 2, true);
        view.setUint16(34, 16, true);
        writeText(36, 'data');
        view.setUint32(40, samples.length * 2, true);
        let offset = 44;
        for (let i = 0; i < samples.length; i += 1) {
          const s = Math.max(-1, Math.min(1, samples[i]));
          view.setInt16(offset, s < 0 ? s * 0x8000 : s * 0x7fff, true);
          offset += 2;
        }
        return new Blob([view], { type: 'audio/wav' });
      }

      // The voice service wants 24 kHz mono 16-bit WAV. Converting here means the server
      // never needs ffmpeg or exec(), which many hosts disable.
      async function toCloningWav(blob) {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        const OfflineCtx = window.OfflineAudioContext || window.webkitOfflineAudioContext;
        if (!blob || !AudioCtx || !OfflineCtx) return blob;
        let context = null;
        try {
          const raw = await blob.arrayBuffer();
          context = new AudioCtx();
          const decoded = await new Promise((resolve, reject) => {
            const pending = context.decodeAudioData(raw.slice(0), resolve, reject);
            if (pending && typeof pending.then === 'function') pending.then(resolve, reject);
          });
          const sampleRate = 24000;
          const length = Math.max(1, Math.ceil(decoded.duration * sampleRate));
          const offline = new OfflineCtx(1, length, sampleRate);
          const source = offline.createBufferSource();
          source.buffer = decoded;
          source.connect(offline.destination);
          source.start(0);
          const rendered = await offline.startRendering();
          return encodeWav(rendered.getChannelData(0), sampleRate);
        } catch (_error) {
          return blob;
        } finally {
          try { await context?.close?.(); } catch (_error) {}
        }
      }

      function wavName(base, blob) {
        return `${base}.${blobExtension(blob)}`;
      }

      function blobExtension(blob) {
        const blobType = String(blob?.type || '').toLowerCase();
        if (blobType.includes('wav')) return 'wav';
        if (blobType.includes('webm')) return 'webm';
        if (blobType.includes('ogg')) return 'ogg';
        if (blobType.includes('flac')) return 'flac';
        if (blobType.includes('mpeg') || blobType.includes('mp3')) return 'mp3';
        const fileExt = String(blob?.name || '').split('.').pop().toLowerCase();
        if (['wav', 'mp3', 'm4a', 'mp4', 'ogg', 'webm', 'flac'].includes(fileExt)) return fileExt;
        return 'mp4';
      }

      function showStep(step) {
        document.querySelectorAll('[data-vc-step-panel]').forEach((panel) => {
          panel.hidden = String(panel.getAttribute('data-vc-step-panel')) !== String(step);
        });
        document.querySelectorAll('.vc-step').forEach((button) => {
          const stepNumber = Number(button.getAttribute('data-vc-step'));
          button.classList.toggle('active', stepNumber === Number(step));
          button.classList.toggle('done', stepNumber < Number(step));
        });
      }

      function setConsentLanguage(language) {
        const value = String(language || '').toLowerCase().startsWith('ar') ? 'ar-XA' : 'en-US';
        const input = document.getElementById('vcConsentLanguage');
        if (input) input.value = value;
        document.querySelectorAll('[data-consent-lang]').forEach((button) => {
          const active = button.getAttribute('data-consent-lang') === value;
          button.classList.toggle('active', active);
          button.setAttribute('aria-checked', active ? 'true' : 'false');
        });
        syncConsentScript();
      }

      function syncConsentScript() {
        const language = document.getElementById('vcConsentLanguage')?.value || 'ar-XA';
        const script = document.getElementById('vcConsentScript');
        if (!script) return;
        script.textContent = consentScripts[language] || consentScripts['en-US'] || '';
        script.dir = String(language).toLowerCase().startsWith('ar') ? 'rtl' : 'ltr';
      }

      document.querySelectorAll('[data-consent-lang]').forEach((button) => {
        button.addEventListener('click', function() {
          const next = button.getAttribute('data-consent-lang');
          if (next === document.getElementById('vcConsentLanguage')?.value) return;
          setConsentLanguage(next);
          if (consentBlob) {
            consentBlob = null;
            showPreview('vcConsentPreview', null);
            setConsentDuration(0);
            if (consentTimer) consentTimer.textContent = '00:00';
            if (consentHint) {
              consentHint.textContent = recordStartText;
              consentHint.style.color = '';
            }
            if (consentActions) consentActions.style.display = 'none';
          }
        });
      });

      function sampleIsReady() {
        const name = String(document.getElementById('vcName')?.value || '').trim();
        if (name.length < 2) {
          showAlert('error', nameRequiredText);
          return false;
        }
        const sourceType = String(document.getElementById('vcSourceType')?.value || 'upload');
        const duration = Number(document.getElementById('vcAudioDuration')?.value || 0);
        const hasFile = sourceType === 'recording' ? Boolean(recordedBlob) : Boolean(fileInput?.files?.[0]);
        if (!hasFile) {
          showAlert('error', sampleTooShortText);
          return false;
        }
        if (duration < MIN_DURATION) {
          showAlert('error', sampleTooShortText);
          return false;
        }
        if (duration > MAX_DURATION) {
          showAlert('error', sampleTooLongText);
          return false;
        }
        return true;
      }

      document.getElementById('vcLanguage')?.addEventListener('change', function() {
        setConsentLanguage(this.value);
      });
      document.getElementById('vcNextStep')?.addEventListener('click', function() {
        if (sampleIsReady()) showStep(2);
      });
      document.getElementById('vcBackStep')?.addEventListener('click', function() {
        showStep(1);
      });
      document.getElementById('vcStepSample')?.addEventListener('click', function() {
        showStep(1);
      });
      document.getElementById('vcStepConsent')?.addEventListener('click', function() {
        if (sampleIsReady()) showStep(2);
      });
      document.getElementById('vcCopyConsent')?.addEventListener('click', async function() {
        const text = document.getElementById('vcConsentScript')?.textContent || '';
        try {
          await navigator.clipboard.writeText(text);
          this.textContent = copiedLabel;
          setTimeout(() => { this.textContent = copyLabel; }, 1400);
        } catch (_error) {
          showAlert('error', copyLabel);
        }
      });

      const consentRecBtn = document.getElementById('vcConsentRecBtn');
      const consentTimer = document.getElementById('vcConsentTimer');
      const consentHint = document.getElementById('vcConsentRecHint');
      const consentActions = document.getElementById('vcConsentRecActions');
      const consentRetry = document.getElementById('vcConsentRecRetry');
      const consentFileInput = document.getElementById('vcConsentFileInput');
      const consentFileInfo = document.getElementById('vcConsentFileInfo');
      const consentFileName = document.getElementById('vcConsentFileName');
      const consentFileRemove = document.getElementById('vcConsentFileRemove');
      const consentUploadZone = document.getElementById('vcConsentUploadZone');

      function markConsentFile(file, duration) {
        consentBlob = null;
        if (consentFileName && consentFileInfo && consentUploadZone) {
          consentFileName.textContent = `${file.name} (${(file.size / 1024 / 1024).toFixed(1)} MB)`;
          consentFileInfo.style.display = '';
          consentUploadZone.style.display = 'none';
        }
        if (duration) setConsentDuration(duration);
      }

      consentFileInput?.addEventListener('change', function() {
        const file = this.files?.[0];
        if (!file) return;
        markConsentFile(file);
        setConsentDuration(0);
        showPreview('vcConsentPreview', file);
        const token = ++consentMeasureToken;
        measureDuration(file).then((measured) => {
          if (token !== consentMeasureToken) return;
          if (measured === null) {
            showAlert('error', unreadableFileText);
            return;
          }
          const duration = Math.round(measured);
          setConsentDuration(duration);
          if (duration < MIN_CONSENT) showAlert('error', consentTooShortText);
          else if (duration > MAX_DURATION) showAlert('error', sampleTooLongText);
        });
      });
      consentFileRemove?.addEventListener('click', function() {
        if (consentFileInput) consentFileInput.value = '';
        showPreview('vcConsentPreview', null);
        if (consentFileInfo) consentFileInfo.style.display = 'none';
        if (consentUploadZone) consentUploadZone.style.display = '';
        consentMeasureToken += 1;
        setConsentDuration(0);
      });

      function stopConsentRecording() {
        if (!consentRecorder || consentRecorder.state !== 'recording' || consentStopping) return;
        consentStopping = true;
        if (consentCountdownTimer) clearInterval(consentCountdownTimer);
        consentRecBtn?.classList.remove('recording');
        const recorder = consentRecorder;
        setTimeout(() => {
          document.getElementById('vcConsentRecorder')?.classList.remove('live', 'countdown');
          if (consentTimerInterval) clearInterval(consentTimerInterval);
          if (recorder.state === 'recording') recorder.stop();
          consentStopping = false;
        }, STOP_TAIL_MS);
      }

      // The recorder is already running during the countdown, so the first
      // word of the consent sentence is never clipped.
      function runConsentCountdown() {
        const box = document.getElementById('vcConsentRecorder');
        let remaining = 3;
        box?.classList.add('countdown');
        const render = () => {
          if (!consentHint) return;
          consentHint.style.color = '';
          consentHint.textContent = remaining > 0
            ? getReadyTemplate.replace('__N__', String(remaining))
            : speakNowText;
          if (remaining <= 0) {
            consentHint.style.color = '#16a34a';
            box?.classList.remove('countdown');
          }
        };
        render();
        if (consentCountdownTimer) clearInterval(consentCountdownTimer);
        consentCountdownTimer = setInterval(() => {
          remaining -= 1;
          render();
          if (remaining <= 0) clearInterval(consentCountdownTimer);
        }, 1000);
      }

      async function startConsentRecording() {
        try {
          const stream = await openMicrophone();
          consentChunks = [];
          consentRecorder = new MediaRecorder(stream, { mimeType: getSupportedMime() });
          consentRecorder.ondataavailable = (event) => { if (event.data.size > 0) consentChunks.push(event.data); };
          consentRecorder.onstop = () => {
            stream.getTracks().forEach((track) => track.stop());
            const recorderMimeType = String(consentRecorder.mimeType || 'audio/webm').trim() || 'audio/webm';
            consentBlob = new Blob(consentChunks, { type: recorderMimeType });
            showPreview('vcConsentPreview', consentBlob);
            if (consentFileInput) consentFileInput.value = '';
            if (consentFileInfo) consentFileInfo.style.display = 'none';
            if (consentUploadZone) consentUploadZone.style.display = '';
            const duration = Math.round((Date.now() - consentStarted) / 1000);
            consentMeasureToken += 1;
            setConsentDuration(duration);
            if (consentHint) {
              if (duration < MIN_CONSENT) {
                consentHint.textContent = consentTooShortText;
                consentHint.style.color = '#dc2626';
              } else if (duration > MAX_DURATION) {
                consentHint.textContent = tooLongRecordText;
                consentHint.style.color = '#dc2626';
              } else {
                consentHint.textContent = `${duration}s · ${consentReadyText}`;
                consentHint.style.color = '#16a34a';
              }
            }
            if (consentActions) consentActions.style.display = '';
          };
          consentRecorder.start(250);
          consentStarted = Date.now();
          consentRecBtn?.classList.add('recording');
          document.getElementById('vcConsentRecorder')?.classList.add('live');
          showPreview('vcConsentPreview', null);
          runConsentCountdown();
          if (consentActions) consentActions.style.display = 'none';
          consentTimerInterval = setInterval(() => {
            const elapsed = Math.round((Date.now() - consentStarted) / 1000);
            const m = String(Math.floor(elapsed / 60)).padStart(2, '0');
            const s = String(elapsed % 60).padStart(2, '0');
            if (consentTimer) consentTimer.textContent = `${m}:${s}`;
            if (elapsed >= MAX_DURATION) stopConsentRecording();
          }, 250);
        } catch (error) {
          showAlert('error', error?.name === 'NotAllowedError'
            ? @json(__('ui.voice_cloning.mic_permission_denied'))
            : @json(__('ui.voice_cloning.mic_not_available')));
        }
      }

      consentRecBtn?.addEventListener('click', async function() {
        if (consentRecorder && consentRecorder.state === 'recording') stopConsentRecording();
        else await startConsentRecording();
      });
      consentRetry?.addEventListener('click', function() {
        consentBlob = null;
        showPreview('vcConsentPreview', null);
        if (consentTimer) consentTimer.textContent = '00:00';
        if (consentHint) {
          consentHint.textContent = recordStartText;
          consentHint.style.color = '';
        }
        if (consentActions) consentActions.style.display = 'none';
        consentRecBtn?.classList.remove('recording');
        setConsentDuration(0);
      });

      syncConsentScript();

      if (form) {
        form.addEventListener('submit', async function(event) {
          event.preventDefault();
          const submitBtn = document.getElementById('vcSubmitBtn');
          const submitText = document.getElementById('vcSubmitText');
          const submitLoading = document.getElementById('vcSubmitLoading');
          if (submitBtn) submitBtn.disabled = true;
          if (submitText) submitText.style.display = 'none';
          if (submitLoading) submitLoading.style.display = '';

          try {
            const formData = new FormData(form);
            const sourceType = String(document.getElementById('vcSourceType')?.value || 'upload');
            formData.set('source_type', sourceType);
            const consentDuration = Number(document.getElementById('vcConsentDuration')?.value || 0);
            const hasConsent = Boolean(consentBlob || consentFileInput?.files?.[0]);
            if (!hasConsent) {
              showAlert('error', consentMissingText);
              showStep(2);
              return;
            }
            if (consentDuration < MIN_CONSENT) {
              showAlert('error', consentTooShortText);
              showStep(2);
              return;
            }
            if (consentDuration > MAX_DURATION) {
              showAlert('error', sampleTooLongText);
              showStep(2);
              return;
            }
            if (!document.getElementById('vcConsent')?.checked) {
              showAlert('error', consentRequiredText);
              showStep(2);
              return;
            }

            if (reconsentVoiceId) {
              const voiceId = reconsentVoiceId;
              const consentOnly = new FormData();
              consentOnly.set('_token', CSRF);
              consentOnly.set('consent_confirmed', '1');
              consentOnly.set('consent_duration', String(consentDuration));
              consentOnly.set('consent_language', document.getElementById('vcConsentLanguage')?.value || 'ar-XA');
              const consentWav = await toCloningWav(consentBlob || consentFileInput?.files?.[0]);
              consentOnly.set('consent_audio', consentWav, wavName('consent', consentWav));
              const response = await fetch(CONSENT_URL_TEMPLATE.replace('__VOICE_ID__', encodeURIComponent(voiceId)), {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
                body: consentOnly,
              });
              const data = await response.json().catch(() => ({}));
              if (response.ok && data?.success && data.voice) {
                const card = voiceGrid?.querySelector(`.vc-card[data-voice-id="${escapeSelector(voiceId)}"]`);
                if (card) {
                  card.dataset.startedTs = String(data.voice.started_at_ts || Math.floor(Date.now() / 1000));
                  card.dataset.failureReason = '';
                  const progressFill = card.querySelector('[data-vc-progress-fill]');
                  const progressPercent = card.querySelector('[data-vc-progress-percent]');
                  if (progressFill) progressFill.style.width = '0%';
                  if (progressPercent) progressPercent.textContent = '0%';
                  currentVoiceCount += 1;
                  card.dataset.status = 'pending';
                  applyStatusToCard(card, data.voice);
                  focusCard(voiceId);
                }
                setReconsentMode(null);
                resetCreateFormUi();
                startPolling(voiceId);
                return;
              }
              showAlert('error', failureText(data, requestFailedText));
              return;
            }

            const sampleSource = sourceType === 'recording'
              ? recordedBlob
              : (document.getElementById('vcFileInput')?.files?.[0] || null);
            if (sampleSource) {
              const sampleWav = await toCloningWav(sampleSource);
              formData.set('audio_file', sampleWav, wavName('sample', sampleWav));
            }
            const consentSource = consentBlob || consentFileInput?.files?.[0] || null;
            if (consentSource) {
              const consentWav = await toCloningWav(consentSource);
              formData.set('consent_audio', consentWav, wavName('consent', consentWav));
            }

            const response = await fetch(STORE_URL, {
              method: 'POST',
              headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
              body: formData,
            });
            const data = await response.json().catch(() => ({}));
            if (response.ok && data?.success) {
              if (data.voice?.id) {
                const exists = Boolean(voiceGrid?.querySelector(`.vc-card[data-voice-id="${escapeSelector(String(data.voice.id))}"]`));
                upsertVoiceCard(data.voice);
                if (!exists) {
                  currentVoiceCount += 1;
                  updateCountUI();
                }
                updateEmptyStateUI();
                focusCard(data.voice.id);
                if (['pending', 'validating', 'processing'].includes(String(data.voice.status || '').toLowerCase())) {
                  startPolling(data.voice.id);
                }
              }
              resetCreateFormUi();
              return;
            }
            showAlert('error', failureText(data, requestFailedText));
          } catch (_error) {
            showAlert('error', networkErrorText);
          } finally {
            if (submitBtn) submitBtn.disabled = false;
            if (submitText) submitText.style.display = '';
            if (submitLoading) submitLoading.style.display = 'none';
          }
        });
      }

      document.getElementById('vcReconsentCancel')?.addEventListener('click', function() {
        setReconsentMode(null);
      });

      voiceGrid?.addEventListener('click', async function(event) {
        const target = event.target;
        const useLink = target instanceof Element ? target.closest('[data-vc-action="use"]') : null;
        if (useLink) {
          event.preventDefault();
          const card = useLink.closest('.vc-card');
          if (card && typeof window.openClonedVoiceInGenerator === 'function') {
            window.openClonedVoiceInGenerator({
              id: card.dataset.voiceId,
              name: card.dataset.voiceName,
              language_code: card.dataset.languageCode,
            });
          }
          return;
        }
        const reconsentButton = target instanceof Element ? target.closest('.vc-reconsent-btn') : null;
        if (reconsentButton) {
          const card = reconsentButton.closest('.vc-card');
          setReconsentMode(reconsentButton.dataset.voiceId, card?.dataset.voiceName || '');
          return;
        }
        const retryButton = target instanceof Element ? target.closest('.vc-retry-btn') : null;
        if (retryButton) {
          const retryId = String(retryButton.dataset.voiceId || '').trim();
          if (!retryId) return;
          retryButton.disabled = true;
          try {
            const response = await fetch(RETRY_URL_TEMPLATE.replace('__VOICE_ID__', encodeURIComponent(retryId)), {
              method: 'POST',
              headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
            });
            const data = await response.json().catch(() => ({}));
            if (response.ok && data?.success && data.voice) {
              const card = retryButton.closest('.vc-card');
              if (card) {
                card.dataset.startedTs = String(data.voice.started_at_ts || Math.floor(Date.now() / 1000));
                card.dataset.failureReason = '';
                const progressFill = card.querySelector('[data-vc-progress-fill]');
                const progressPercent = card.querySelector('[data-vc-progress-percent]');
                if (progressFill) progressFill.style.width = '0%';
                if (progressPercent) progressPercent.textContent = '0%';
                currentVoiceCount += 1;
                updateCountUI();
                card.dataset.status = 'pending';
                applyStatusToCard(card, data.voice);
              }
              startPolling(retryId);
              return;
            }
            retryButton.disabled = false;
            showAlert('error', failureText(data, requestFailedText));
          } catch (_error) {
            retryButton.disabled = false;
            showAlert('error', networkErrorText);
          }
          return;
        }
        const button = target instanceof Element ? target.closest('.vc-delete-btn') : null;
        if (!button) return;
        if (!confirm(button.dataset.confirm || '')) return;
        const voiceId = String(button.dataset.voiceId || '').trim();
        if (!voiceId) return;
        try {
          const response = await fetch(`${DELETE_URL_BASE}${voiceId}`, {
            method: 'DELETE',
            headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
          });
          const data = await response.json().catch(() => ({}));
          if (response.ok && data?.success) {
            stopPolling(voiceId);
            document.dispatchEvent(new CustomEvent('listen:cloned-voice', { detail: { id: voiceId, removed: true } }));
            const card = voiceGrid.querySelector(`.vc-card[data-voice-id="${escapeSelector(voiceId)}"]`);
            if (card) {
              const occupying = String(card.dataset.status || '') !== 'failed';
              card.remove();
              // A finished voice keeps its slot for a while after it is deleted,
              // so the server says how many slots are still in use.
              if (typeof data.slots_in_use === 'number') {
                currentVoiceCount = Math.max(0, data.slots_in_use);
                const note = document.getElementById('vcDeletedNote');
                if (note) {
                  note.textContent = String(data.deleted_voice_note || '');
                  note.hidden = note.textContent === '';
                }
                updateCountUI();
              } else if (occupying) {
                currentVoiceCount = Math.max(0, currentVoiceCount - 1);
                updateCountUI();
              }
              updateEmptyStateUI();
            }
            return;
          }
          showAlert('error', failureText(data, deleteFailedText));
        } catch (_error) {
          showAlert('error', networkErrorText);
        }
      });

      voiceGrid?.querySelectorAll('.vc-card[data-status="pending"], .vc-card[data-status="validating"], .vc-card[data-status="processing"]').forEach((card) => {
        const voiceId = String(card.getAttribute('data-voice-id') || '').trim();
        if (voiceId) startPolling(voiceId);
      });

      setInterval(() => {
        voiceGrid?.querySelectorAll('.vc-card[data-status="pending"], .vc-card[data-status="validating"], .vc-card[data-status="processing"]').forEach((card) => {
          const status = String(card.getAttribute('data-status') || '').toLowerCase();
          const startedTs = Number(card.getAttribute('data-started-ts') || card.getAttribute('data-created-ts') || Math.floor(Date.now() / 1000));
          const elapsedSeconds = Math.max(0, Math.floor(Date.now() / 1000) - startedTs);
          const delayed = elapsedSeconds >= 90;
          updateProgressUI(card, status, elapsedSeconds, delayed);
        });
      }, 1000);

      updateCountUI();
      updateEmptyStateUI();

      document.querySelectorAll('.vc-card').forEach((card) => {
        applyStatusToCard(card, {
          id: card.getAttribute('data-voice-id'),
          status: card.getAttribute('data-status'),
          created_at_ts: Number(card.getAttribute('data-created-ts') || 0),
          started_at_ts: Number(card.getAttribute('data-started-ts') || 0),
        });
      });
    })();
  </script>
  @endif
  <script src="{{ asset('js/voice-studio-icons.js') }}?v={{ filemtime(public_path('js/voice-studio-icons.js')) }}" defer></script>
  @if($dubStudio ?? null)
    <script src="{{ asset('js/dub-studio.js') }}?v={{ filemtime(public_path('js/dub-studio.js')) }}" defer></script>
  @endif
  @if($transcribe ?? null)
    <script src="{{ asset('js/transcribe.js') }}?v={{ filemtime(public_path('js/transcribe.js')) }}" defer></script>
  @endif
  @if(($voiceDesign ?? null) || ($voiceCloningVisible ?? false) || ($demoAgent ?? null))
    @include('components.orb-script')
  @endif
  @if($demoAgent ?? null)
    @php
      // The call's words: the agent's name and voice change with the business picked, so the
      // lines keep :name and their women's forms (agents.js picks and fills them).
      $sampleCall = [
        'mode' => 'demo',
        'csrf' => csrf_token(),
        'agent' => ['name' => $demoAgent['presets'][0]['agent'], 'gender' => $demoAgent['presets'][0]['gender'], 'language' => $demoAgent['presets'][0]['language'],
          'urls' => ['test' => route('demo.agent-call'), 'left' => route('demo.agent-left')]],
        'minSeconds' => $demoAgent['min_seconds'],
        'text' => [
          'states' => (array) trans('agents.talk_states'),
          'start' => __('agents.talk_start'), 'end' => __('agents.talk_end'),
          'mic' => __('agents.talk_mic_blocked'), 'network' => __('agents.network_error'), 'you' => __('agents.talk_you'), 'ended_after' => __('agents.talk_ended_after'),
          'saved_contact' => __('agents.talk_saved_contact'),
          'used_up' => __('agents.demo.used_up'),
        ],
      ];
    @endphp
    <script>window.LISTEN_AGENTS = {{ \Illuminate\Support\Js::from($sampleCall) }};</script>
    <script src="{{ asset('js/agent-call.js') }}?v={{ filemtime(public_path('js/agent-call.js')) }}" defer></script>
    <script src="{{ asset('js/agents.js') }}?v={{ filemtime(public_path('js/agents.js')) }}" defer></script>
  @endif
  @if($voiceCloningVisible ?? false)
    <script src="{{ asset('js/voice-cloning-stage.js') }}?v={{ filemtime(public_path('js/voice-cloning-stage.js')) }}" defer></script>
  @endif
  @if($voiceDesign ?? null)
    <script src="{{ asset('js/voice-design.js') }}?v={{ filemtime(public_path('js/voice-design.js')) }}" defer></script>
  @endif
  <script src="{{ asset('js/voice-studio.js') }}?v={{ filemtime(public_path('js/voice-studio.js')) }}" defer></script>
  <script src="{{ asset('js/glide.js') }}?v={{ filemtime(public_path('js/glide.js')) }}" defer></script>
</body>
</html>
