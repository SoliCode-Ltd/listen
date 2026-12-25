@include('components.page-head', ['pageTitle' => __('ui.seo.home_title'), 'page' => 'home'])
  @php
    $voiceShowcaseCss = public_path('css/voice-showcase.css');
  @endphp
  <link rel="stylesheet" href="{{ asset('css/voice-showcase.css') }}?v={{ is_file($voiceShowcaseCss) ? filemtime($voiceShowcaseCss) : '1' }}">
  <style>
    .bg-orb {
      position: fixed;
      z-index: -1;
      pointer-events: none;
      border-radius: 999px;
      filter: blur(36px);
      opacity: .25;
      animation: float 10s ease-in-out infinite;
      will-change: transform;
    }
    .bg-orb.a {
      display: none;
    }
    .bg-orb.b {
      display: none;
    }

    /* One rhythm between every homepage section: each keeps this much above and below its content,
       so any two sections sit the same distance apart (about 118px on desktops, 78px on phones). */
    :root {
      --landing-section-space: 3.5rem;
      --landing-section-space-mobile: 2.25rem;
    }

    .hero {
      padding: 4rem 0 2.5rem;
    }
    .hero-grid {
      display: grid;
      grid-template-columns: 1.1fr .9fr;
      gap: 1.75rem;
      align-items: center;
    }
    .eyebrow {
      display: inline-block;
      padding: .4rem .85rem;
      border-radius: var(--radius-full);
      border: 1px solid var(--line);
      font-size: .78rem;
      color: var(--muted);
      letter-spacing: .1em;
      text-transform: uppercase;
      margin-bottom: 1rem;
    }
    /* The hero's title and lead share the globe section's type: extra-bold title, regular lead at one size. */
    .hero h1 {
      margin: 0 0 1.1rem;
      /* Sized so "Hear it in any accent." always fits its column on one line at this weight. */
      font-size: clamp(2.4rem, 5vw, 4.4rem);
      font-weight: 800;
      line-height: 1.04;
      letter-spacing: -.035em;
      text-wrap: balance;
    }
    /* Two sentences, two lines: "Type anything." / "Hear it in any accent." */
    .hero h1 .brand-text {
      display: block;
    }
    html[dir="rtl"] .hero h1 {
      font-size: clamp(2.4rem, 6vw, 4.5rem);
      line-height: 1.25;
      letter-spacing: 0;
      text-wrap: balance;
    }
    .lead {
      margin: 0 0 1.5rem;
      color: var(--muted);
      font-size: 1.1rem;
      line-height: 1.6;
      max-width: 52ch;
      text-wrap: pretty;
    }
    .hero .lead {
      margin-bottom: 1.75rem;
      max-width: 40ch;
      font-size: clamp(1.15rem, 1.7vw, 1.5rem);
      font-weight: 400;
      line-height: 1.55;
    }
    .hero-cta {
      display: flex;
      gap: .75rem;
      flex-wrap: wrap;
    }
    .btn-trial {
      border-color: var(--brand-accent);
      color: var(--brand-accent);
      font-weight: 700;
    }

    .hero-art {
      position: relative;
      display: grid;
      place-items: center;
    }
    .hero-art::before {
      display: none;
    }
    .hero-art > img {
      width: min(520px, 100%);
      height: auto;
      filter: drop-shadow(0 16px 28px rgba(0,0,0,.24));
      animation: float 7s ease-in-out infinite;
      position: relative;
      z-index: 1;
    }

    .section {
      padding: var(--landing-section-space) 0;
    }
    .section h2 {
      margin: 0 0 .65rem;
      font-size: clamp(1.6rem, 3.2vw, 2.3rem);
      letter-spacing: -.02em;
      text-align: center;
      text-wrap: balance;
    }
    html[dir="rtl"] .section h2 {
      letter-spacing: 0;
    }
    .section .section-lead {
      margin: 0 auto 2.25rem;
      max-width: 60ch;
      color: var(--muted);
      font-size: 1.05rem;
      line-height: 1.65;
      text-align: center;
      text-wrap: pretty;
    }

    /* ─── Explore: the dialect and feature pages, each a card with its flag or icon ─── */
    .explore .ex-block { max-width: 1080px; margin: 0 auto; }
    .explore .ex-block + .ex-block { margin-top: 2.25rem; }
    .explore .ex-heading {
      display: flex;
      align-items: center;
      gap: .75rem;
      margin: 0 0 .9rem;
      font-size: .8rem;
      font-weight: 700;
      letter-spacing: .08em;
      text-transform: uppercase;
      color: var(--muted);
    }
    html[dir="rtl"] .explore .ex-heading { letter-spacing: 0; font-size: .95rem; text-transform: none; }
    .explore .ex-heading::before, .explore .ex-heading::after { content: ""; flex: 1; height: 1px; background: var(--line); }
    /* Rows that centre their last cards, so an odd count never leaves a hole at the side. */
    .explore .ex-grid {
      --ex-cols: 4;
      --ex-gap: .75rem;
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: var(--ex-gap);
      margin: 0;
      padding: 0;
      list-style: none;
    }
    .explore .ex-grid-uses { --ex-cols: 3; }
    .explore .ex-grid > li {
      display: flex;
      min-width: 0;
      flex: 0 0 calc((100% - (var(--ex-cols) - 1) * var(--ex-gap)) / var(--ex-cols));
    }
    .explore .ex-card {
      display: flex;
      align-items: center;
      gap: .85rem;
      width: 100%;
      padding: 1rem 1.05rem;
      border: 1px solid var(--line);
      border-radius: 16px;
      background: var(--surface);
      color: var(--text);
      text-decoration: none;
      transition: border-color .2s ease, transform .2s ease, box-shadow .2s ease;
    }
    .explore .ex-voice { flex-direction: column; align-items: flex-start; gap: .7rem; position: relative; }
    .explore .ex-voice .ex-arrow { position: absolute; top: 1.05rem; inset-inline-end: 1rem; }
    .explore .ex-flags { display: inline-flex; flex: 0 0 auto; align-items: center; }
    .explore .ex-flags .vs-flag { width: 34px; height: 34px; box-shadow: 0 0 0 2px var(--surface); }
    .explore .ex-flags .vs-flag + .vs-flag { margin-inline-start: -11px; }
    .explore .ex-flags .vs-flag-ar { font-size: 1rem; }
    .explore .ex-icon {
      flex: 0 0 auto;
      display: grid;
      place-items: center;
      width: 40px;
      height: 40px;
      border-radius: 12px;
      color: var(--accent-text);
      background: color-mix(in oklab, var(--a) 11%, var(--surface));
    }
    .explore .ex-icon svg, .explore .ex-arrow {
      fill: none;
      stroke: currentColor;
      stroke-width: 1.8;
      stroke-linecap: round;
      stroke-linejoin: round;
    }
    .explore .ex-icon svg { width: 20px; height: 20px; }
    .explore .ex-text { display: flex; flex: 1; flex-direction: column; gap: .2rem; min-width: 0; width: 100%; }
    .explore .ex-name { font-weight: 700; font-size: .98rem; line-height: 1.35; }
    .explore .ex-line { color: var(--muted); font-size: .86rem; line-height: 1.5; }
    /* The dialect's own line reads from its own side, whatever the page's language. */
    html[dir="ltr"] .explore .ex-line[dir="rtl"] { text-align: left; }
    .explore .ex-arrow {
      flex: 0 0 auto;
      width: 18px;
      height: 18px;
      color: var(--muted);
      opacity: .55;
      transition: transform .2s ease, opacity .2s ease, color .2s ease;
    }
    html[dir="rtl"] .explore .ex-arrow { transform: scaleX(-1); }
    @media (hover: hover) {
      .explore .ex-card:hover {
        border-color: color-mix(in oklab, var(--a) 45%, var(--line));
        box-shadow: var(--card-shadow);
        transform: translateY(-2px);
      }
      .explore .ex-card:hover .ex-arrow { color: var(--accent-text); opacity: 1; transform: translateX(3px); }
      html[dir="rtl"] .explore .ex-card:hover .ex-arrow { transform: scaleX(-1) translateX(3px); }
    }
    .explore .ex-card:focus-visible { outline: 2px solid var(--brand-accent); outline-offset: 2px; }
    @media (prefers-reduced-motion: reduce) {
      .explore .ex-card, .explore .ex-arrow { transition: none; }
      .explore .ex-card:hover { transform: none; }
    }
    @media (max-width: 980px) {
      .explore .ex-grid { --ex-cols: 3; }
      .explore .ex-grid-uses { --ex-cols: 2; }
    }
    @media (max-width: 640px) {
      .explore .ex-grid { --ex-cols: 2; --ex-gap: .6rem; }
      .explore .ex-grid-uses { --ex-cols: 1; }
      .explore .ex-voice { padding: .9rem .85rem; }
      .explore .ex-voice .ex-arrow { top: .95rem; inset-inline-end: .8rem; width: 16px; height: 16px; }
      .explore .ex-flags .vs-flag { width: 30px; height: 30px; }
      .explore .ex-name { font-size: .93rem; }
      .explore .ex-line { font-size: .82rem; }
      /* An odd last dialect takes the whole row, flag beside its words. */
      .explore .ex-grid-voices > li:last-child:nth-child(odd) { flex-basis: 100%; }
      .explore .ex-grid-voices > li:last-child:nth-child(odd) .ex-voice { flex-direction: row; align-items: center; gap: .85rem; }
      .explore .ex-grid-voices > li:last-child:nth-child(odd) .ex-arrow { position: static; }
    }

    /* ─── Listen Anywhere Section ─── */
    .apps-shell {
      position: relative;
      overflow: hidden;
      padding: 0;
    }
    .apps-shell::after {
      content: "";
      position: absolute;
      inset: 0;
      border-radius: inherit;
      background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='60' height='60'%3E%3Ccircle cx='1' cy='1' r='.85' fill='white' fill-opacity='.025'/%3E%3C/svg%3E");
      pointer-events: none;
    }
    .apps-kicker {
      display: inline-flex;
      align-items: center;
      gap: .45rem;
      font-size: .72rem;
      text-transform: uppercase;
      letter-spacing: .1em;
      color: color-mix(in oklab, var(--a) 75%, var(--text));
      border: 1px solid var(--line);
      background: var(--surface2);
      border-radius: var(--radius-full);
      padding: .32rem .75rem;
      margin-bottom: .85rem;
      position: relative;
      z-index: 1;
    }
    .apps-kicker::before {
      content: "";
      width: .42rem;
      height: .42rem;
      border-radius: 50%;
      background: var(--brand-accent);
      box-shadow: none;
    }

    .apps-copy {
      margin: 0 auto;
      text-align: center;
    }
    .apps-copy h2 { margin-bottom: .6rem; }
    .apps-points {
      display: flex;
      flex-wrap: wrap;
      gap: .5rem;
      justify-content: flex-end;
      align-self: start;
      padding-top: .5rem;
    }
    .apps-point {
      display: inline-flex;
      align-items: center;
      gap: .45rem;
      padding: .48rem .8rem;
      border-radius: var(--radius-full);
      border: 1px solid var(--line);
      background: var(--surface2);
      color: var(--muted);
      font-size: .8rem;
      white-space: nowrap;
      backdrop-filter: blur(6px);
      -webkit-backdrop-filter: blur(6px);
    }
    .apps-point::before {
      content: "";
      width: .42rem;
      height: .42rem;
      border-radius: 50%;
      background: var(--brand-accent);
      flex-shrink: 0;
    }
    /* Two app cards */
    .apps-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 1.1rem;
      position: relative;
      z-index: 1;
    }
    .app-card {
      position: relative;
      overflow: hidden;
      border: 1px solid var(--line);
      border-radius: var(--card-radius);
      padding: 1.6rem 1.5rem;
      background: var(--surface);
      box-shadow: var(--card-shadow);
      display: flex;
      flex-direction: column;
      gap: 1rem;
      transition: border-color .2s ease;
    }
    .app-card::before {
      content: "";
      position: absolute;
      inset: 0 0 auto 0;
      height: 1px;
      display: none;
    }
    .app-card:hover {
      border-color: color-mix(in oklab, var(--text) 18%, var(--line));
    }
    .app-card-head {
      display: flex;
      align-items: center;
      gap: .85rem;
    }
    .app-icon {
      width: 2.6rem;
      height: 2.6rem;
      border-radius: .9rem;
      border: 1px solid var(--line);
      background: var(--surface);
      display: grid;
      place-items: center;
      flex-shrink: 0;
      box-shadow: 0 4px 10px rgba(0,0,0,.08);
    }
    /* Icon tiles are the same everywhere: a soft violet square, no border. */
    .app-icon {
      color: var(--accent-text);
      background: color-mix(in oklab, var(--a) 10%, var(--surface));
      border-color: transparent;
      border-radius: .75rem;
      box-shadow: none;
    }
    .app-icon svg {
      width: 1.25rem;
      height: 1.25rem;
      stroke: currentColor;
      stroke-width: 1.8;
      stroke-linecap: round;
      stroke-linejoin: round;
      fill: none;
    }
    .app-icon img {
      width: 1.45rem;
      height: 1.45rem;
      object-fit: contain;
      display: block;
    }
    .app-card h3 {
      margin: 0;
      font-size: 1.15rem;
      font-weight: 700;
    }
    .app-card p {
      margin: 0;
      color: var(--muted);
      font-size: .95rem;
      line-height: 1.6;
      flex: 1;
    }
    .app-card-footer {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: .8rem;
      padding-top: .85rem;
      border-top: 1px solid var(--line);
    }
    .app-tag {
      display: inline-flex;
      align-items: center;
      gap: .35rem;
      padding: .38rem .65rem;
      border-radius: var(--radius-full);
      background: var(--surface2);
      border: 1px solid var(--line);
      color: var(--muted);
      font-size: .74rem;
      font-weight: 600;
      white-space: nowrap;
    }
    .app-link {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: .45rem;
      min-height: 44px;
      padding: 0 1.25rem;
      border-radius: var(--btn-radius);
      background: var(--brand-accent);
      color: #fff;
      font-size: .92rem;
      font-weight: 600;
      text-decoration: none;
      box-shadow: var(--lift);
      transition: background-color .2s ease;
      white-space: nowrap;
    }
    .app-link:hover {
      background: var(--brand-hover);
    }
    .app-link:focus-visible {
      outline: 2px solid var(--brand-accent);
      outline-offset: 3px;
    }

    .premium-grid {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap: 1rem;
    }
    .premium-card {
      display: flex;
      flex-direction: column;
      background: var(--surface);
      border: 1px solid var(--line);
      border-radius: var(--card-radius);
      box-shadow: var(--card-shadow);
      padding: 1.5rem 1.35rem;
    }
    .premium-icon {
      width: 2.6rem;
      height: 2.6rem;
      border-radius: .75rem;
      display: grid;
      place-items: center;
      margin-bottom: 1rem;
      color: var(--accent-text);
      background: color-mix(in oklab, var(--a) 10%, var(--surface));
    }
    .premium-icon svg {
      width: 1.25rem;
      height: 1.25rem;
      fill: none;
      stroke: currentColor;
      stroke-width: 1.8;
      stroke-linecap: round;
      stroke-linejoin: round;
    }
    .premium-card h3 {
      margin: 0 0 .5rem;
      font-size: 1.05rem;
    }
    .premium-card p {
      flex: 1;
      margin: 0 0 1rem;
      color: var(--muted);
      font-size: .93rem;
      line-height: 1.6;
    }
    .premium-metric {
      align-self: flex-start;
      font-size: .82rem;
      font-weight: 700;
      color: var(--accent-text);
    }

    .hero-listen {
      display: inline-flex;
      align-items: center;
      gap: .6rem;
      margin-top: 1.35rem;
      min-height: 44px;
      padding: .35rem .9rem .35rem .4rem;
      border: 0;
      border-radius: var(--radius-full);
      background: transparent;
      color: var(--text);
      font: inherit;
      font-size: .95rem;
      font-weight: 600;
      cursor: pointer;
      transition: background-color .2s ease;
    }
    html[dir="rtl"] .hero-listen {
      padding: .35rem .4rem .35rem .9rem;
    }
    .hero-listen:hover {
      background: color-mix(in oklab, var(--a) 9%, transparent);
    }
    .hero-listen:focus-visible {
      outline: 2px solid var(--brand-accent);
      outline-offset: 2px;
    }
    .hero-listen-icon {
      width: 2.25rem;
      height: 2.25rem;
      border-radius: 50%;
      display: grid;
      place-items: center;
      color: #fff;
      background: var(--brand-accent);
      box-shadow: var(--lift);
    }
    .hero-listen-icon svg {
      width: .95rem;
      height: .95rem;
      fill: currentColor;
    }
    .hero-listen-stop,
    .hero-listen-bars {
      display: none;
    }
    .hero-listen[aria-pressed="true"] .hero-listen-play {
      display: none;
    }
    .hero-listen[aria-pressed="true"] .hero-listen-stop {
      display: block;
    }
    .hero-listen[aria-pressed="true"] .hero-listen-bars {
      display: inline-flex;
    }
    .hero-listen-bars {
      align-items: flex-end;
      gap: 2px;
      height: 14px;
      color: var(--accent-text);
    }
    .hero-listen-bars i {
      width: 3px;
      height: 100%;
      border-radius: 2px;
      background: currentColor;
      animation: heroBars .9s ease-in-out infinite;
    }
    .hero-listen-bars i:nth-child(2) { animation-delay: .15s; }
    .hero-listen-bars i:nth-child(3) { animation-delay: .3s; }
    .hero-listen-bars i:nth-child(4) { animation-delay: .45s; }
    @keyframes heroBars {
      0%, 100% { transform: scaleY(.35); }
      50% { transform: scaleY(1); }
    }
    @media (prefers-reduced-motion: reduce) {
      .hero-listen-bars i { animation: none; }
    }

    /* Where the members are (components/home/reach): the numbers beside a turning globe, straight on the page. */
    /* No clipping: the globe's rings may run a little into the page margin (it stays inside the screen). */
    /* Spaced by what shows, not by boxes: about 56px from the hero's last line (the hero keeps its own 40px below it)
       to the heading, and 48px from the note to the NVIDIA strip, which follows close under it. */
    .reach { padding: 1rem 0 3rem; }
    .reach-panel {
      --reach-glow-a: #a993ff;
      --reach-glow-b: #7659fa;
      --reach-violet: #b9a6ff;
      position: relative;
      display: grid;
      /* The hero's own columns, so the globe sits under the hero's circle of speakers at its exact size: the circle
         is 76% of that column, and so is the globe's sphere. */
      grid-template-columns: 1.1fr .9fr;
      gap: 1.75rem;
      align-items: center;
    }
    html[data-theme="light"] .reach-panel { --reach-glow-a: #8a6dff; --reach-glow-b: #5a3bf0; --reach-violet: #6247ee; }
    .reach-copy { position: relative; z-index: 1; grid-column: 1; grid-row: 1; }
    .reach h2 {
      margin: 0 0 1.25rem;
      font-size: clamp(2.6rem, 4.6vw, 4.3rem);
      font-weight: 800;
      line-height: 1.04;
      letter-spacing: -.035em;
    }
    .reach h2 span { display: block; }
    /* The gradient is painted in the text's own box, so the box hugs the text. */
    .reach .reach-title-glow {
      display: inline-block;
      background: linear-gradient(90deg, var(--reach-glow-a), var(--reach-glow-b));
      -webkit-background-clip: text;
      background-clip: text;
      color: transparent;
      padding-bottom: .08em;
    }
    @media (min-width: 981px) { .reach-title-glow { white-space: nowrap; } }
    html[dir="rtl"] .reach h2 { letter-spacing: 0; line-height: 1.2; }
    html[dir="rtl"] .reach .reach-title-glow { background: linear-gradient(270deg, var(--reach-glow-a), var(--reach-glow-b)); -webkit-background-clip: text; background-clip: text; }
    .reach-lead {
      margin: 0;
      max-width: 34ch;
      color: var(--muted);
      font-size: clamp(1.15rem, 1.7vw, 1.5rem);
      line-height: 1.55;
      text-wrap: pretty;
    }
    .reach-stats {
      position: relative;
      display: grid;
      grid-template-columns: repeat(2, max-content);
      gap: 0 clamp(1.5rem, 3.5vw, 2.75rem);
      margin: clamp(1.75rem, 3.5vw, 2.5rem) 0 0;
      padding: 0 0 clamp(1.5rem, 3vw, 2rem);
      list-style: none;
    }
    /* A line of light under the numbers, glowing from the start of the line. */
    .reach-stats::after {
      content: "";
      position: absolute;
      inset-inline-start: 0;
      bottom: 0;
      width: min(480px, 100%);
      height: 1.5px;
      background: linear-gradient(90deg, var(--reach-glow-b), var(--reach-glow-a) 35%, rgba(118, 89, 250, 0));
      box-shadow: 0 0 12px 0 rgba(118, 89, 250, .45);
    }
    html[dir="rtl"] .reach-stats::after { background: linear-gradient(270deg, var(--reach-glow-b), var(--reach-glow-a) 35%, rgba(118, 89, 250, 0)); }
    .reach-stats li { display: flex; flex-direction: column; gap: .3rem; }
    .reach-stats li + li { padding-inline-start: clamp(1.5rem, 3.5vw, 2.75rem); border-inline-start: 1px solid var(--line); }
    .reach-stats strong {
      font-size: clamp(3rem, 6vw, 5.2rem);
      font-weight: 800;
      line-height: 1;
      letter-spacing: -.035em;
      font-variant-numeric: tabular-nums;
    }
    .reach-stats span { font-size: clamp(1.1rem, 1.7vw, 1.45rem); font-weight: 600; }
    .reach-note {
      margin: 1.4rem 0 0;
      color: var(--muted);
      font-size: 1.06rem;
      font-style: italic;
      line-height: 1.6;
      text-wrap: balance;
    }
    .reach-note span { color: var(--reach-violet); }
    /* The note breaks after its comma, with its second clause on its own line, except on an Arabic desktop page,
       where the whole note fits on one line. */
    .reach-note span { display: block; }
    @media (min-width: 981px) { html[dir="rtl"] .reach-note span { display: inline; } }
    html[dir="rtl"] .reach-note { font-style: normal; }
    /* The globe takes the far half at almost the section's full height, its rings running towards the edge. */
    .reach-globe {
      position: relative;
      grid-column: 2;
      grid-row: 1;
      width: 100%;
      aspect-ratio: 1;
      /* The sphere fills the middle 76% of its square: the empty 12% above and below leave the layout, so the
         section's spacing is measured from the sphere itself. */
      margin-block: -12%;
    }
    .reach-globe canvas {
      position: relative;
      width: 100%;
      height: 100%;
      cursor: grab;
      touch-action: pan-y;
    }
    .reach-globe.is-dragging canvas { cursor: grabbing; }
    /* A light's country, in a small card pinned above it: its flag and its name. The nub keeps pointing at the light
       when the card is held inside the globe's box near an edge. */
    .reach-tip {
      position: absolute;
      z-index: 2;
      /* Parked in the middle of the globe until a light is picked, so it never sticks out of the page. */
      left: 50%;
      top: 50%;
      display: inline-flex;
      align-items: center;
      gap: .55rem;
      padding: .5rem .9rem;
      border-radius: 999px;
      background: rgba(18, 14, 40, .94);
      border: 1px solid rgba(201, 184, 255, .28);
      box-shadow: 0 14px 34px -14px rgba(0, 0, 0, .7);
      color: #fff;
      font-size: .98rem;
      font-weight: 600;
      line-height: 1.1;
      white-space: nowrap;
      pointer-events: none;
      opacity: 0;
      transform: translate(-50%, calc(-100% - 8px)) scale(.92);
      transform-origin: 50% 100%;
      transition: opacity .18s ease, transform .26s cubic-bezier(.16, 1, .3, 1);
    }
    .reach-tip:has(img) { padding-inline-start: .45rem; }
    .reach-tip.is-on { opacity: 1; transform: translate(-50%, calc(-100% - 16px)) scale(1); }
    .reach-tip img { flex: none; width: 22px; height: 22px; border-radius: 50%; box-shadow: 0 0 0 1px rgba(255, 255, 255, .3); }
    .reach-tip::after {
      content: "";
      position: absolute;
      left: calc(50% + var(--reach-tip-nudge, 0px));
      bottom: -6px;
      width: 10px;
      height: 10px;
      background: inherit;
      border-right: 1px solid rgba(201, 184, 255, .28);
      border-bottom: 1px solid rgba(201, 184, 255, .28);
      transform: translateX(-50%) rotate(45deg);
    }
    html[data-theme="light"] .reach-tip {
      background: rgba(255, 255, 255, .97);
      border-color: rgba(118, 89, 250, .22);
      box-shadow: 0 14px 34px -14px rgba(40, 20, 120, .45);
      color: var(--text);
    }
    html[data-theme="light"] .reach-tip::after { border-color: rgba(118, 89, 250, .22); }
    html[data-theme="light"] .reach-tip img { box-shadow: 0 0 0 1px rgba(20, 18, 43, .12); }
    @media (prefers-reduced-motion: reduce) { .reach-tip { transition: none; } }

    .reach.reach-flat .reach-globe { display: none; }
    .reach.reach-flat .reach-copy { max-width: none; }
    /* On phones and small tablets the section is one centred column: heading, text, numbers, line, note, globe. */
    /* Phones and tablets, where the hero goes to one column too: one centred column, the title a step below the hero's. */
    @media (max-width: 980px) {
      .reach-panel { grid-template-columns: 1fr; gap: 0; }
      .reach-copy, .reach-globe { grid-column: 1; grid-row: auto; }
      .reach ~ .inception-strip { margin-top: 48px; padding-top: 0; }
      /* Phones and tablets: the same 56px under the hero; the strip follows the globe's own empty edge. */
      .reach { padding: calc(56px - var(--landing-section-space-mobile)) 0 0; }
      .reach h2 { font-size: clamp(1.95rem, 8.6vw, 2.75rem); margin-bottom: .9rem; }
      .reach-lead { font-size: 1.06rem; }
      .reach-stats { margin-top: 1.6rem; gap: 0 1.75rem; }
      .reach-stats li + li { padding-inline-start: 1.75rem; }
      .reach-stats strong { font-size: clamp(2.5rem, 11vw, 3.2rem); }
      .reach-stats span { font-size: 1.05rem; }
      .reach-note { font-size: .98rem; }
      .reach-panel { min-height: 0; justify-items: center; }
      .reach-copy { max-width: 34rem; margin-inline: auto; text-align: center; }
      .reach-lead, .reach-note { margin-inline: auto; }
      .reach-lead { max-width: 32ch; }
      .reach-stats { justify-content: center; }
      .reach-stats::after, html[dir="rtl"] .reach-stats::after {
        inset-inline: 0;
        width: min(320px, 90%);
        margin-inline: auto;
        background: linear-gradient(90deg, rgba(118, 89, 250, 0), var(--reach-glow-a) 30%, var(--reach-glow-b) 50%, var(--reach-glow-a) 70%, rgba(118, 89, 250, 0));
        transform-origin: center;
      }
      /* The sphere fills 76% of its square, so the bottom 12% is empty: pull the strip up over it, so the space
         under the globe is the strip's own 48px whatever the screen's width. */
      .reach-globe { position: relative; inset: auto; transform: none; justify-self: center; width: 100%; max-width: 460px; aspect-ratio: 1; margin-block: 1rem calc(-.12 * min(100%, 460px)); }
    }

    /* Between 961 and 980px the hero is one column but keeps its desktop space below (40px): 56px in all. */
    @media (min-width: 961px) and (max-width: 980px) { .reach { padding-top: 1rem; } }

    /* What Listen has, in real numbers, each drawn above its figure. With the voice-cloning line under
       it, it is one pair: the section rhythm above the strip and below the line, a small step between. */
    .facts {
      padding: var(--landing-section-space) 0 1rem;
    }
    .facts-grid {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      margin: 0;
      padding: 0;
      list-style: none;
      border: 1px solid var(--line);
      border-radius: var(--card-radius);
      background: var(--surface);
      box-shadow: var(--card-shadow);
      overflow: hidden;
    }
    .fact {
      display: flex;
      flex-direction: column;
      gap: .2rem;
      padding: 1.35rem 1.5rem 1.4rem;
    }
    .fact + .fact {
      border-inline-start: 1px solid var(--line);
    }
    .facts-grid-lead {
      grid-template-columns: repeat(5, minmax(0, 1fr));
    }
    .fact-value {
      margin-top: 1rem;
      font-size: clamp(2.1rem, 3.6vw, 2.9rem);
      font-weight: 600;
      line-height: 1.1;
      letter-spacing: -.03em;
      font-variant-numeric: tabular-nums;
    }
    .fact-label {
      color: var(--muted);
      font-size: 1rem;
      font-weight: 500;
    }

    /* The drawings: one shared inset (the same grey as every player and toggle), one
       entrance when the strip appears. */
    .fact-art {
      position: relative;
      height: 88px;
      border-radius: .75rem;
      background: var(--surface2);
      overflow: hidden;
    }
    /* Always two rows of two, so the longer Latin spellings on the English page fit like the Arabic. */
    .fact-art-dialects {
      display: grid;
      grid-template-columns: repeat(2, max-content);
      align-content: center;
      justify-content: center;
      gap: .45rem .5rem;
      padding: .5rem .6rem;
    }
    .fa-bubble {
      padding: .26rem .7rem .32rem;
      border-radius: 14px 14px 14px 5px;
      background: var(--surface);
      border: 1px solid var(--line);
      color: var(--accent-text);
      font-size: .86rem;
      font-weight: 700;
      line-height: 1.3;
      white-space: nowrap;
      box-shadow: var(--card-shadow);
    }
    /* A loose, staggered cluster, like messages arriving. */
    .fa-bubble:nth-child(odd) { transform: translateY(-4px); }
    .fa-bubble:nth-child(even) { transform: translateY(4px); border-radius: 14px 14px 5px 14px; }
    .fa-bubble:nth-child(2) { background: var(--brand-accent); border-color: transparent; color: #fff; }
    .fact-art-accents { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .55rem; }
    .fa-flags { display: flex; }
    .fa-flags img {
      width: 34px;
      height: 34px;
      border-radius: 50%;
      object-fit: cover;
      box-shadow: 0 0 0 2.5px var(--surface), 0 4px 10px -4px rgba(20, 16, 50, .35);
    }
    .fa-flags img + img { margin-inline-start: -6px; }
    .fa-wave { width: 62%; height: 22px; fill: color-mix(in oklab, var(--a) 55%, var(--surface)); }
    /* A few of the library's speakers, one stepped forward. */
    .fact-art-voices { display: flex; align-items: center; justify-content: center; }
    .fa-faces { display: flex; align-items: center; }
    .fa-faces img {
      width: 38px;
      height: 38px;
      border-radius: 50%;
      object-fit: cover;
      box-shadow: 0 0 0 2.5px var(--surface), 0 4px 10px -4px rgba(20, 16, 50, .35);
    }
    .fa-faces img + img { margin-inline-start: -9px; }
    .fa-faces img.is-on {
      position: relative;
      width: 50px;
      height: 50px;
      box-shadow: 0 0 0 2.5px var(--brand-accent), 0 0 0 5px var(--surface), 0 10px 20px -10px color-mix(in oklab, var(--a) 80%, transparent);
    }
    /* Five fit a column of five; the wider tile shows them all. */
    .fa-faces img:nth-child(n + 6) { display: none; }
    .fact-art-places { display: flex; align-items: center; justify-content: center; gap: .5rem; }
    .fa-tile {
      display: grid;
      place-items: center;
      width: 42px;
      height: 42px;
      border-radius: 12px;
      background: var(--surface);
      border: 1px solid var(--line);
      color: var(--accent-text);
    }
    .fa-tile:nth-child(odd) { transform: translateY(-7px); }
    .fa-tile:nth-child(even) { transform: translateY(7px); }
    .fa-tile.is-on { background: var(--brand-accent); border-color: transparent; color: #fff; box-shadow: 0 10px 20px -10px color-mix(in oklab, var(--a) 80%, transparent); }
    .fa-tile svg { width: 24px; height: 24px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
    /* One greeting, three deliveries: each louder word sits over a bigger voice. */
    .fact-art-styles { display: flex; align-items: flex-end; justify-content: center; gap: 1.1rem; padding-bottom: 1rem; }
    .fa-say { display: flex; flex-direction: column; align-items: center; gap: .35rem; }
    .fa-say-word { line-height: 1.3; white-space: nowrap; }
    .fa-say-1 .fa-say-word { color: var(--muted); font-size: .8rem; font-weight: 400; letter-spacing: .04em; }
    .fa-say-2 .fa-say-word { color: var(--text); font-size: 1.05rem; font-weight: 600; }
    .fa-say-3 .fa-say-word { color: var(--accent-text); font-size: 1.55rem; font-weight: 800; letter-spacing: -.01em; }
    html[dir="rtl"] .fa-say-word { letter-spacing: 0; }
    .fa-say-wave { display: block; height: 18px; width: auto; }
    .fa-say-1 .fa-say-wave { fill: color-mix(in oklab, var(--a) 30%, var(--surface)); }
    .fa-say-2 .fa-say-wave { fill: color-mix(in oklab, var(--a) 55%, var(--surface)); }
    .fa-say-3 .fa-say-wave { fill: var(--brand-accent); }
    @media (prefers-reduced-motion: no-preference) {
      .facts.reveal:not(.show) .fa-bubble,
      .facts.reveal:not(.show) .fa-flags img,
      .facts.reveal:not(.show) .fa-faces img,
      .facts.reveal:not(.show) .fa-tile,
      .facts.reveal:not(.show) .fa-say { opacity: 0; }
      .facts.show .fa-bubble { animation: faPop .5s cubic-bezier(.2, .9, .3, 1.25) both; animation-delay: calc(.15s + var(--i) * 90ms); }
      .facts.show .fa-flags img,
      .facts.show .fa-faces img { animation: faSlide .45s ease-out both; animation-delay: calc(.15s + var(--i) * 60ms); }
      .facts.show .fa-tile,
      .facts.show .fa-say { animation: faPop .45s cubic-bezier(.2, .9, .3, 1.25) both; animation-delay: calc(.15s + var(--i) * 120ms); }
      .facts.show .fa-wave rect,
      .facts.show .fa-say-wave rect { transform-box: fill-box; transform-origin: center; animation: faGrow .6s ease-out both; animation-delay: calc(.2s + var(--i) * 25ms); }
    }
    @keyframes faPop { from { opacity: 0; transform: scale(.7); } }
    @keyframes faSlide { from { opacity: 0; transform: translateX(-10px); } }
    @keyframes faGrow { from { transform: scaleY(.15); } }
    /* Two drawings a row once four would squeeze them. */
    @media (max-width: 1080px) {
      .facts-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
      .fact:nth-child(3) {
        border-inline-start: 0;
      }
      .fact:nth-child(n + 3) {
        border-top: 1px solid var(--line);
      }
      /* With the voices first: they take the top row, then two a row. */
      .facts-grid-lead .fact-lead { grid-column: 1 / -1; }
      .facts-grid-lead .fact:nth-child(3) { border-inline-start: 1px solid var(--line); }
      .facts-grid-lead .fact:nth-child(2n) { border-inline-start: 0; }
      .facts-grid-lead .fact:nth-child(n + 2) { border-top: 1px solid var(--line); }
      .fa-faces img:nth-child(n + 6) { display: block; }
    }
    @media (max-width: 760px) {
      .fact {
        padding: 1rem;
      }
      .fa-bubble { font-size: .78rem; padding: .22rem .55rem .28rem; }
      .fact-art-dialects { gap: .35rem .4rem; padding: .4rem .5rem; }
      .fact-art { height: 80px; }
      .fa-tile { width: 36px; height: 36px; border-radius: 10px; }
      .fa-tile svg { width: 21px; height: 21px; }
      .fact-art-places { gap: .35rem; }
      .fa-flags img { width: 28px; height: 28px; }
      .fa-faces img { width: 34px; height: 34px; }
      .fa-faces img.is-on { width: 44px; height: 44px; }
      .fact-art-styles { gap: .8rem; padding-bottom: .85rem; }
      .fa-say-1 .fa-say-word { font-size: .72rem; }
      .fa-say-2 .fa-say-word { font-size: .92rem; }
      .fa-say-3 .fa-say-word { font-size: 1.3rem; }
    }
    /* Small phones: one flag and one place fewer and tighter greetings, so nothing spills over. */
    @media (max-width: 420px) {
      .fact { padding: .9rem .8rem; }
      .fact-art-dialects { gap: .3rem; padding: .35rem .3rem; }
      .fa-bubble { font-size: .7rem; padding: .18rem .45rem .24rem; }
      .fa-flags img { width: 26px; height: 26px; }
      .fa-flags img + img { margin-inline-start: -8px; }
      .fa-flags img:nth-child(6), .fa-tile:nth-child(4) { display: none; }
      .fa-tile { width: 33px; height: 33px; border-radius: 9px; }
      .fa-tile svg { width: 19px; height: 19px; }
      .fact-art-styles { gap: .45rem; }
      .fa-say-1 .fa-say-word { font-size: .6rem; letter-spacing: 0; }
      .fa-say-2 .fa-say-word { font-size: .78rem; }
      .fa-say-3 .fa-say-word { font-size: 1.02rem; }
      .fa-say-wave { height: 14px; }
    }

    .reveal {
      opacity: 0;
      transform: translateY(16px);
      transition: opacity .5s ease, transform .5s ease;
    }
    .reveal.show {
      opacity: 1;
      transform: translateY(0);
    }

    @keyframes float {
      0%, 100% { transform: translateY(0); }
      50% { transform: translateY(-14px); }
    }

    @media (max-width: 960px) {
      .hero-grid,
      .apps-intro,
      .apps-grid {
        grid-template-columns: 1fr;
      }
      .premium-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
      .hero {
        padding: var(--landing-section-space-mobile) 0;
        text-align: center;
      }
      .hero-grid {
        gap: 1.1rem;
      }
      .hero h1 {
        font-size: clamp(2.05rem, 9.6vw, 3rem);
        margin-bottom: .9rem;
      }
      .lead, .hero .lead {
        margin-bottom: 1.3rem;
        font-size: 1.06rem;
        margin-left: auto;
        margin-right: auto;
      }
      .hero-cta {
        justify-content: center;
      }
      .section {
        padding: var(--landing-section-space-mobile) 0;
      }
      .apps-points {
        justify-content: flex-start;
      }
      .hero-art {
        margin-top: .35rem;
      }
      .hero-art::before {
        width: min(360px, 88%);
        opacity: .38;
      }
      .hero-art > img {
        max-width: min(370px, 92vw);
        animation: none;
      }
    }

    @media (max-width: 640px) {
      .premium-grid {
        grid-template-columns: 1fr;
      }
      .hero {
        padding: 2rem 0 1.5rem;
      }
      .hero-cta {
        flex-direction: column;
        align-items: center;
        gap: .85rem;
      }
      .hero-cta .btn {
        width: min(100%, 260px);
      }
    }

    /* NVIDIA Inception under the hero. It starts below the lowest point the speakers' bubbles reach (the
       bottom speakers' bubbles end about 50px above the hero's edge on desktops; on phones the caption card ends
       at it), so the space above it matches the next section's space below it. The badge stays 30px or more
       (NVIDIA's minimum) and is never recoloured. */
    .inception-strip {
      position: relative;
      width: fit-content;
      max-width: min(1100px, calc(100% - 32px));
      margin: 0 auto;
      padding: 40px 88px;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 44px;
    }
    .inception-strip img {
      display: block;
      flex: none;
      height: 64px;
      width: auto;
    }
    .inception-strip p {
      margin: 0;
      font-size: 1.15rem;
      line-height: 1.6;
      color: var(--muted);
      text-wrap: balance;
    }
    /* The program's name never breaks across two lines. */
    .inception-strip p b { font-weight: 600; color: var(--text); white-space: nowrap; }
    html[dir="rtl"] .inception-strip p { font-size: 1.17rem; line-height: 1.75; }
    /* Right after the reach section the strip follows close under the globe. */
    .reach ~ .inception-strip { padding-top: 0; }
    /* Where the sentence no longer fits on one line beside the badge, it sits on two short lines that hug the
       badge, so the strip stays centred. */
    @media (max-width: 1180px) {
      .inception-strip p { max-width: 31ch; }
    }
    @media (max-width: 960px) {
      .inception-strip {
        width: calc(100% - 32px);
        margin-top: 1.4rem;
        flex-direction: column;
        gap: 20px;
        padding: 36px 20px;
        text-align: center;
      }
      .inception-strip img { height: 54px; }
      .inception-strip p { font-size: 1rem; max-width: 32ch; }
      html[dir="rtl"] .inception-strip p { font-size: 1.04rem; }
      .reach ~ .inception-strip { margin-top: 48px; padding-top: 0; }
    }
    @media (max-width: 640px) {
      .inception-strip { margin-top: 2.1rem; }
      .reach ~ .inception-strip { margin-top: 48px; }
      .reach { padding-top: 1.5rem; } /* phones: 48px under the hero, whose own space below is smaller here */
      /* Arabic fits on two even lines on a phone at this size. */
      html[dir="rtl"] .inception-strip p { font-size: .96rem; max-width: none; }
    }

    /* Voice cloning: one slim line under the facts strip. */
    .clone-announce {
      padding: 1rem 0 var(--landing-section-space);
    }
    /* The closing panel keeps the same distance from the section above it as every other section. */
    .closing-panel {
      margin-top: var(--landing-section-space);
    }
    @media (max-width: 980px) {
      .facts { padding-top: var(--landing-section-space-mobile); }
      .clone-announce { padding-bottom: var(--landing-section-space-mobile); }
      .closing-panel { margin-top: var(--landing-section-space-mobile); }
    }
    .clone-announce-card {
      display: flex;
      align-items: center;
      gap: 1rem;
      padding: .85rem 1rem .85rem .85rem;
      border-radius: var(--card-radius);
      border: 1px solid var(--line);
      background: var(--surface);
      box-shadow: var(--card-shadow);
    }
    html[dir="rtl"] .clone-announce-card {
      padding: .85rem .85rem .85rem 1rem;
    }
    .clone-announce-mark {
      width: 2.5rem;
      height: 2.5rem;
      flex: none;
      border-radius: .75rem;
      display: grid;
      place-items: center;
      color: #fff;
      background: var(--brand-accent);
    }
    .clone-announce-wave {
      width: 1.3rem;
      height: 1.3rem;
      display: block;
    }
    .clone-announce-copy {
      flex: 1;
      min-width: 0;
      display: flex;
      flex-wrap: wrap;
      align-items: baseline;
      column-gap: .55rem;
      row-gap: .1rem;
    }
    .clone-announce-copy h2 {
      margin: 0;
      text-align: start;
      font-size: 1rem;
      font-weight: 700;
      line-height: 1.5;
      letter-spacing: 0;
    }
    .clone-announce-copy p {
      margin: 0;
      color: var(--muted);
      font-size: .95rem;
      line-height: 1.5;
    }
    .clone-announce-link {
      flex: none;
      display: inline-flex;
      align-items: center;
      gap: .4rem;
      min-height: 44px;
      padding: 0 1rem;
      border-radius: var(--btn-radius);
      color: var(--accent-text);
      font-weight: 700;
      font-size: .92rem;
      text-decoration: none;
      white-space: nowrap;
      transition: background-color .2s ease;
    }
    .clone-announce-link:hover {
      background: color-mix(in oklab, var(--a) 10%, transparent);
    }
    .clone-announce-link:focus-visible {
      outline: 2px solid var(--brand-accent);
      outline-offset: 2px;
    }
    .clone-announce-link svg {
      width: 1rem;
      height: 1rem;
      fill: none;
      stroke: currentColor;
      stroke-width: 2.2;
      stroke-linecap: round;
      stroke-linejoin: round;
    }
    html[dir="rtl"] .clone-announce-link svg {
      transform: scaleX(-1);
    }
    /* Phones: the mark beside the title, the sentence across the full width, then a full-width button. */
    @media (max-width: 760px) {
      .clone-announce-card,
      html[dir="rtl"] .clone-announce-card {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr);
        align-items: center;
        gap: .8rem .85rem;
        padding: 1.15rem 1.15rem 1.2rem;
      }
      .clone-announce-copy {
        display: contents;
      }
      .clone-announce-copy h2 {
        font-size: 1.05rem;
        line-height: 1.4;
      }
      .clone-announce-copy p {
        grid-column: 1 / -1;
        font-size: .95rem;
        line-height: 1.65;
      }
      .clone-announce-link {
        grid-column: 1 / -1;
        justify-content: center;
        min-height: 46px;
        border: 1px solid var(--line-strong);
        background: var(--surface);
      }
    }

    .active-caption {
      opacity: 0;
      transform: translateY(-8px);
    }

    .idle-caption {
      opacity: 1;
      transform: translateY(0);
    }

    .idle-caption::after {
      content: '';
      display: inline-block;
      width: 4px;
      height: 1.1em;
      background: var(--brand-accent);
      margin-left: 6px;
      vertical-align: text-bottom;
      animation: blinkCaret 0.9s step-end infinite;
      border-radius: 1px;
      opacity: 1;
      transition: opacity 0.18s ease;
    }

    @keyframes blinkCaret {
      0%, 100% { opacity: 1; }
      50% { opacity: 0; }
    }

    @media (max-width: 980px) {
      .hero-grid {
        grid-template-columns: 1fr;
        text-align: center;
      }
      /* One column from here (a phone's "desktop site" view is 980px wide): the subheading's box centres with its text. */
      .hero .lead {
        margin-inline: auto;
      }
      .hero-cta {
        justify-content: center;
      }
      .hero-art {
        justify-content: center;
      }
      .apps-grid {
        grid-template-columns: 1fr;
      }
      .apps-intro {
        grid-template-columns: 1fr;
        text-align: center;
      }
      /* Phones: the app cards line up with every other section. */
      .apps-shell {
        padding-inline: 0;
      }
      .apps-points {
        justify-content: center;
      }
    }

    /* Below 1200px the circle shows its caption card under it, as on phones (the speech bubbles need
       a wide stage), so no empty room is kept below it for bubbles. */
    @media (min-width: 641px) and (max-width: 1199.98px) {
      .hero-art .vs-art { max-width: min(459px, 100%); }
    }
    @media (max-width: 640px) {
      .hero-art {
        padding-inline: .5rem;
      }
      /* On phones the voice circle sits under the buttons: smaller, so the
         page reaches the voices sooner. */
      .hero-art .vs-art {
        max-width: min(330px, 86vw);
      }
      .bg-orb {
        animation: none;
      }
      .active-caption {
        transform: translate(-50%, -8px);
      }
      .idle-caption {
        transform: translate(-50%, 0);
      }
    }

    /* The agents section's buttons: the .ag-btn rules it uses, copied as they are from css/agents.css
       (the studio's stylesheet, no longer loaded on this page). */
    .ag-btn {
      display: inline-flex; align-items: center; justify-content: center; gap: .5rem;
      min-height: 44px; padding: .62rem 1.15rem; border-radius: 999px;
      border: 1px solid var(--line); background: var(--surface); color: var(--text);
      font: inherit; font-weight: 600; font-size: .95rem; line-height: 1.2; cursor: pointer; text-decoration: none;
      transition: transform .18s var(--ag-ease), background .18s ease, border-color .18s ease, box-shadow .18s ease, opacity .18s ease;
    }
    .ag-btn:hover { border-color: var(--line-strong); }
    .ag-btn:active { transform: scale(.97); }
    .ag-btn:focus-visible { outline: 3px solid var(--ag-soft-2); outline-offset: 2px; }
    .ag-btn[disabled] { opacity: .5; cursor: not-allowed; transform: none; }
    .ag-btn svg { width: 18px; height: 18px; flex: 0 0 auto; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
    .ag-btn-primary { background: var(--a); border-color: var(--a); color: #fff; box-shadow: var(--lift); }
    .ag-btn-primary:hover { background: var(--brand-hover); border-color: var(--brand-hover); }
    .ag-btn-lg { min-height: 54px; padding: .8rem 1.6rem; font-size: 1.02rem; }
  </style>
  <link rel="stylesheet" href="{{ asset('css/agents-landing.css') }}?v={{ filemtime(public_path('css/agents-landing.css')) }}">
</head>
<body>
  <div class="bg-orb a"></div>
  <div class="bg-orb b"></div>

  @include('components.header')

  <main class="container">
    <section class="hero">
      <div class="hero-grid">
        {{-- Shown from the first paint (no fade-in), so the headline and buttons never wait for the scripts. --}}
        <div>
          <h1>{{ __('ui.landing.hero_title_before') }} <span class="brand-text">{{ __('ui.landing.hero_title_highlight') }}</span> {{ __('ui.landing.hero_title_after') }}</h1>
          <p class="lead">{{ __('ui.landing.hero_subtitle') }}</p>
          <div class="hero-cta">
            @guest
              {{-- A new account has free characters in the studio: the first button leads there. --}}
              <a class="btn btn-primary" href="{{ route('register', ['next' => 'studio']) }}">{{ __('ui.landing.create_free_account') }}</a>
              @if(!empty($trialPromo['show']))
                <a class="btn btn-trial" href="{{ route('trial.start') }}">{{ __('ui.landing.trial_button', ['days' => (int) ($trialPromo['days'] ?? 7)]) }}</a>
              @else
                <a class="btn" href="{{ route('samples') }}">{{ __('ui.nav.samples') }}</a>
              @endif
            @else
              <a class="btn btn-primary" href="{{ route('dashboard') }}">{{ __('ui.landing.go_to_dashboard') }}</a>
              @if(!empty($trialPromo['show']))
                <a class="btn btn-trial" href="{{ route('trial.start') }}">{{ __('ui.landing.trial_button', ['days' => (int) ($trialPromo['days'] ?? 7)]) }}</a>
              @else
                <a class="btn" href="{{ route('browsers-extension.page') }}">{{ __('ui.landing.browser_extension') }}</a>
              @endif
            @endguest
          </div>
          {{-- The voices on the right play when pressed; this says so, and plays them all. --}}
          <button type="button" class="hero-listen" data-hero-listen aria-pressed="false">
            <span class="hero-listen-icon" aria-hidden="true">
              <svg class="hero-listen-play" viewBox="0 0 24 24"><path d="M6.4 5.14v13.72a1 1 0 0 0 1.52.85l11.1-6.86a1 1 0 0 0 0-1.7L7.92 4.29A1 1 0 0 0 6.4 5.14z"/></svg>
              <svg class="hero-listen-stop" viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" rx="2.5"/></svg>
            </span>
            <span>{{ __('ui.landing.hero_listen') }}</span>
            <span class="hero-listen-bars" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
          </button>
        </div>

        <aside class="hero-art reveal">
          @include('components.home.hero-art')
        </aside>
      </div>
    </section>

    {{-- Where the members are, right under the hero: the reach of the studio, then the NVIDIA strip under it. --}}
    @if(\App\Support\MemberReach::show())
      @include('components.home.reach')
    @endif

    {{-- NVIDIA Inception, under the hero (and close under the reach section when it shows): NVIDIA's own badge
         (public/images/partners, unchanged but for its empty margin) beside one line. --}}
    <section class="inception-strip" aria-label="{{ __('ui.landing.inception_program') }}">
      <img src="{{ \App\Support\VersionedAsset::url('images/partners/nvidia-inception.svg') }}" alt="{{ __('ui.landing.inception_badge') }}" width="174" height="64" loading="lazy" decoding="async">
      <p>{!! __('ui.landing.inception_line', ['program' => '<b>'.e(__('ui.landing.inception_program')).'</b>']) !!}</p>
    </section>

    {{-- Listen Agents, right under the hero: a voice agent for a business, shown working (while Agents are open to this visitor). --}}
    @php $agentsOpen = \App\Support\Agents\AgentAccess::openTo(auth()->user()); @endphp
    @if($agentsOpen)
      @include('components.home.agents')
    @endif

    @php
      // Real counts, rounded down to the ten so each claim stays true as more are added.
      $factPlaces = (int) (floor(count(array_filter(\App\Support\AudioEffects::ALL, fn ($row) => $row[1] !== 'clean')) / 10) * 10);
      $factDialects = ['value' => \App\Support\DialectCounts::arabic(), 'label' => __('ui.landing.fact_dialects'), 'art' => 'dialects'];
      $factAccents = ['value' => \App\Support\DialectCounts::english(), 'label' => __('ui.landing.fact_accents'), 'art' => 'accents'];
      $facts = [
        // The voices lead, since nothing else on the page counts them.
        ['value' => \App\Support\StudioFacts::roundedDown(\App\Support\StudioFacts::voices()), 'label' => __('ui.landing.fact_voices'), 'art' => 'voices', 'lead' => true],
        // Then the page's own language.
        ...(app()->getLocale() === 'ar' ? [$factDialects, $factAccents] : [$factAccents, $factDialects]),
        ['value' => $factPlaces, 'label' => __('ui.landing.fact_places'), 'art' => 'places'],
        ['value' => (int) (floor(count(\App\Support\StudioChoices::STYLES) / 10) * 10), 'label' => __('ui.landing.fact_styles'), 'art' => 'styles'],
      ];
    @endphp
    <section class="facts reveal" aria-label="{{ __('ui.landing.facts_label') }}">
      <ul class="facts-grid{{ $facts[0]['value'] > 0 ? ' facts-grid-lead' : '' }}">
        @foreach($facts as $fact)
          @if($fact['value'] > 0)
            <li class="fact{{ ! empty($fact['lead']) ? ' fact-lead' : '' }}">
              <x-home.fact-art :kind="$fact['art']" />
              {{-- "140+" in English, "+140" in Arabic, as the rest of the copy writes it. --}}
              <strong class="fact-value"><bdi dir="ltr">{{ app()->getLocale() === 'ar' ? '+'.$fact['value'] : $fact['value'].'+' }}</bdi></strong>
              <span class="fact-label">{{ $fact['label'] }}</span>
            </li>
          @endif
        @endforeach
      </ul>
    </section>

    {{-- Voice cloning, announced in one slim line under the hero. --}}
    <section class="clone-announce reveal" aria-labelledby="cloneAnnounceTitle">
      <div class="clone-announce-card">
        <span class="clone-announce-mark" aria-hidden="true">
          <svg class="clone-announce-wave" viewBox="0 0 128 128" fill="currentColor">
            <rect x="8" y="59" width="10" height="10" rx="5"/>
            <rect x="26" y="42" width="10" height="44" rx="5"/>
            <rect x="44" y="28" width="10" height="72" rx="5"/>
            <rect x="62" y="14" width="10" height="100" rx="5"/>
            <rect x="80" y="28" width="10" height="72" rx="5"/>
            <rect x="98" y="42" width="10" height="44" rx="5"/>
            <rect x="116" y="59" width="10" height="10" rx="5"/>
          </svg>
        </span>
        <div class="clone-announce-copy">
          <h2 id="cloneAnnounceTitle">{{ __('ui.landing.clone_announce_title') }}</h2>
          <p>{{ __('ui.landing.clone_announce_body') }}</p>
        </div>
        <a class="clone-announce-link" href="{{ route('pricing') }}">
          {{ __('ui.landing.clone_announce_cta') }}
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </a>
      </div>
    </section>

    {{-- Every kind of voice, one orb each --}}
    @include('components.home.voice-tour')

    {{-- Listen Agents, in the agents page's own words: one agent wherever customers find the business. --}}
    @if($agentsOpen)
      <x-agents.channels home />
    @endif

    {{-- Voice gallery and dialogues --}}
    @include('components.home.voice-gallery')
    @include('components.home.dialogues')
    @include('components.home.environments')

    {{-- The dialect and feature pages, as cards: for visitors and for search engines. --}}
    @include('components.home.explore')


    @auth
      <x-closing-panel :title="__('ui.landing.cta_title')" :body="__('ui.landing.cta_subtitle')"
        :primary="['href' => route('dashboard'), 'label' => __('ui.landing.go_to_dashboard')]" />
    @else
      <x-closing-panel :title="__('ui.landing.cta_title')" :body="__('ui.landing.cta_subtitle')"
        :primary="['href' => route('register', ['next' => 'studio']), 'label' => __('ui.landing.get_started_free')]"
        :secondary="['href' => route('pricing'), 'label' => __('ui.nav.pricing')]" />
    @endauth
  </main>

  {{-- Members' ratings of Listen: the last section, only once the owner switches it on. --}}
  @include('components.home.ratings')

  @include('components.footer')
  @include('components.scripts')
  @include('components.motion')
  @include('components.voice-player-script')
  @include('components.orb-script')
  <script src="{{ asset('js/agents-landing.js') }}?v={{ filemtime(public_path('js/agents-landing.js')) }}" defer></script>
  <script>
    // "Hear the voices" plays the hero conversation, and shows when it is playing.
    (function () {
      var button = document.querySelector('[data-hero-listen]');
      var mark = document.querySelector('[data-vs-play-all]');
      if (!button) return;
      if (!mark) { button.hidden = true; return; }
      var cast = mark.closest('.vs-cast');
      button.addEventListener('click', function () { mark.click(); });
      var sync = function () {
        button.setAttribute('aria-pressed', cast && cast.classList.contains('is-playing-all') ? 'true' : 'false');
      };
      if (cast && window.MutationObserver) {
        new MutationObserver(sync).observe(cast, { attributes: true, attributeFilter: ['class'] });
      }
    })();
  </script>
</body>
</html>
