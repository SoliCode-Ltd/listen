@include('components.page-head', ['pageTitle' => __('ui.seo.manage_subscription_title'), 'page' => 'manage_subscription'])
  <script src="https://js.stripe.com/v3/"></script>
  <style>
    .main-content {
      padding: 1.5rem 0 3rem;
    }
    .page-header {
      margin-bottom: 1.5rem;
    }
    .page-header h1 {
      margin: 0 0 .35rem;
      font-size: 1.75rem;
    }
    .page-header p {
      margin: 0;
      color: var(--muted);
    }
    .status-grid {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap: .75rem;
      margin-bottom: 1rem;
    }
    .status-item {
      background: var(--surface);
      border: 1px solid var(--line);
      border-radius: var(--radius-lg);
      padding: 1rem;
      box-shadow: var(--shadow-sm);
    }
    .status-item small {
      display: block;
      color: var(--muted);
      text-transform: uppercase;
      letter-spacing: .04em;
      font-size: .7rem;
      margin-bottom: .35rem;
    }
    .next-plan-diff { padding: .2rem .9rem .75rem; border: 1px solid var(--line); border-radius: var(--radius); background: var(--surface); }
    .next-plan-diff .plan-diff { margin-top: .6rem; }
    .status-item .status-next {
      display: block;
      margin-top: .2rem;
      font-size: .8rem;
      font-weight: 500;
      color: color-mix(in oklab, var(--brand-accent) 60%, var(--text));
    }
    .status-item b {
      display: block;
      font-size: 1rem;
    }
    .status-item .status-badge {
      display: inline-flex;
      align-items: center;
      gap: .3rem;
      padding: .25rem .6rem;
      border-radius: var(--radius-full);
      font-size: .8rem;
      font-weight: 600;
    }
    .status-item .status-badge.active {
      background: color-mix(in oklab, var(--ok) 15%, var(--surface));
      border: 1px solid color-mix(in oklab, var(--ok) 40%, var(--line));
      color: color-mix(in oklab, var(--ok) 85%, var(--text));
    }
    .status-item .status-badge.canceled {
      background: color-mix(in oklab, var(--danger) 15%, var(--surface));
      border: 1px solid color-mix(in oklab, var(--danger) 40%, var(--line));
      color: color-mix(in oklab, var(--danger) 85%, var(--text));
    }
    .status-item .status-badge.pending {
      background: color-mix(in oklab, var(--a) 15%, var(--surface));
      border: 1px solid color-mix(in oklab, var(--a) 40%, var(--line));
      color: color-mix(in oklab, var(--a) 85%, var(--text));
    }
    .grid-layout {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 1.25rem;
      margin-bottom: 1rem;
    }
    .card {
      background: var(--surface);
      border: 1px solid var(--line);
      border-radius: var(--radius-lg);
      padding: 1.5rem;
      box-shadow: var(--shadow);
    }
    .status-item,
    .card {
      animation: fadeUp .24s ease both;
    }
    .status-grid .status-item:nth-child(2) { animation-delay: .03s; }
    .status-grid .status-item:nth-child(3) { animation-delay: .06s; }
    .status-grid .status-item:nth-child(4) { animation-delay: .09s; }
    .grid-layout .card:nth-child(1) { animation-delay: .08s; }
    .grid-layout .card:nth-child(2) { animation-delay: .12s; }
    .invoices-card { animation-delay: .16s; }
    .card-header {
      margin-bottom: 1rem;
      padding-bottom: .85rem;
      border-bottom: 1px solid color-mix(in oklab, var(--line) 60%, transparent);
    }
    .card-header h2 {
      margin: 0 0 .2rem;
      font-size: 1.1rem;
    }
    .card-header p {
      margin: 0;
      color: var(--muted);
      font-size: .85rem;
    }
    .detail-list {
      display: flex;
      flex-direction: column;
      gap: .5rem;
    }
    .detail-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: .9rem;
      padding: .65rem .75rem;
      background: var(--surface);
      border: 1px solid var(--line);
      border-radius: var(--radius);
      font-size: .95rem;
    }
    .detail-row dt {
      color: var(--muted);
    }
    .detail-row dd {
      font-weight: 600;
      margin: 0;
      text-align: end;
    }
    .detail-sub { display: block; margin-top: .15rem; font-size: .8rem; font-weight: 500; color: var(--muted); }
    .detail-saving { color: var(--ok, #16a34a); }
    .no-cancel-note {
      display: flex;
      align-items: flex-start;
      gap: .5rem;
      margin: .9rem 0 0;
      font-size: .85rem;
      line-height: 1.55;
      color: var(--muted);
    }
    .no-cancel-note svg { flex: none; width: 16px; height: 16px; margin-top: .17rem; }
    .actions .btn:not(.btn-primary):not(.btn-danger) {
      background: transparent;
      border: 1px solid color-mix(in oklab, var(--a, #6A45F2) 45%, var(--line));
      color: var(--text);
      box-shadow: none;
    }
    .stripe-container {
      margin-top: .5rem;
      padding: 1rem;
      border: 1px solid var(--line);
      border-radius: var(--radius);
      background: color-mix(in oklab, var(--surface) 85%, transparent);
    }
    .stripe-label {
      display: inline-flex;
      align-items: center;
      gap: .4rem;
      font-size: .78rem;
      font-weight: 600;
      color: var(--muted);
      margin-bottom: .65rem;
      text-transform: uppercase;
      letter-spacing: .04em;
    }
    .stripe-label svg {
      width: 1rem;
      height: 1rem;
      fill: currentColor;
    }
    .stripe-label .card-icon {
      width: 1.08rem;
      height: 1.08rem;
      display: inline-block;
      flex-shrink: 0;
    }
    .stripe-label .card-icon svg {
      width: 100%;
      height: 100%;
      display: block;
      fill: none;
      stroke: none;
    }
    .card-error {
      margin-top: .5rem;
      font-size: .85rem;
      color: var(--danger);
      min-height: 1.2em;
    }
    .card-hint {
      margin-top: .6rem;
      font-size: .82rem;
      color: var(--muted);
    }
    .actions {
      margin-top: 1rem;
      display: flex;
      gap: .6rem;
      flex-wrap: wrap;
    }
    .btn-danger {
      background: color-mix(in oklab, var(--danger) 15%, var(--surface));
      border-color: color-mix(in oklab, var(--danger) 40%, var(--line));
      color: color-mix(in oklab, var(--danger) 85%, var(--text));
    }
    .btn-danger:hover {
      background: color-mix(in oklab, var(--danger) 25%, var(--surface));
    }
    .btn.is-loading {
      opacity: .82;
      pointer-events: none;
    }
    /* The cancel dialog, in the same quiet style as the extra-credits dialog. */
    .cx {
      width: min(460px, calc(100vw - 32px)); max-height: calc(100dvh - 32px); padding: 0; margin: auto;
      border: 1px solid var(--line); border-radius: 20px; background: var(--surface); color: var(--text);
      box-shadow: 0 24px 60px rgba(17, 15, 26, .22); overflow: hidden auto; overscroll-behavior: contain;
    }
    html[data-theme="dark"] .cx, html:not([data-theme]) .cx { box-shadow: 0 30px 80px -20px rgba(0, 0, 0, .7); }
    .cx::backdrop { background: rgba(17, 15, 26, .46); }
    .cx[open] { animation: cx-in .26s cubic-bezier(.2, .8, .2, 1); }
    .cx[open]::backdrop { animation: cx-fade .22s ease; }
    .cx.is-closing { animation: cx-out .2s ease forwards; }
    .cx.is-closing::backdrop { animation: cx-fade .2s ease reverse forwards; }
    @keyframes cx-in { from { opacity: 0; transform: translateY(8px) scale(.97); } }
    @keyframes cx-out { to { opacity: 0; transform: scale(.98); } }
    @keyframes cx-fade { from { opacity: 0; } }
    @media (prefers-reduced-motion: reduce) { .cx[open], .cx[open]::backdrop, .cx.is-closing, .cx.is-closing::backdrop { animation: none; } }
    .cx-body { padding: 22px 22px 20px; margin: 0; }
    .cx-title { margin: 0; font-size: 1.19rem; font-weight: 700; line-height: 1.4; }
    .cx-lead { margin: 8px 0 0; font-size: .92rem; line-height: 1.75; color: var(--muted); }
    .cx-reasons { margin: 18px 0 0; padding: 0; border: 0; display: grid; gap: 6px; }
    .cx-reasons legend, .cx-note > span { padding: 0; margin: 0 0 8px; font-size: .92rem; font-weight: 600; color: var(--text); }
    .cx-reasons legend span, .cx-note em { margin-inline-start: 6px; font-size: .8rem; font-weight: 500; font-style: normal; color: var(--muted); }
    .cx-reason {
      display: flex; align-items: center; gap: 10px; min-height: 44px; padding: 10px 14px;
      border: 1px solid var(--line-strong, var(--line)); border-radius: 11px; cursor: pointer;
      font-size: .94rem; line-height: 1.45; -webkit-tap-highlight-color: transparent;
      transition: border-color .2s ease-out, background-color .15s ease-out;
    }
    .cx-reason input { flex: none; width: 17px; height: 17px; margin: 0; accent-color: var(--brand-accent, #7659FA); }
    .cx-reason:has(input:checked) { border-color: var(--brand-accent, #7659FA); background: color-mix(in oklab, var(--brand-accent, #7659FA) 9%, transparent); }
    .cx-reason:has(input:focus-visible) { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 2px; }
    @media (hover: hover) { .cx-reason:not(:has(input:checked)):hover { background: var(--surface2); } }
    /* "Choose a reason": the space opens smoothly (no jump in the dialog's height), the words
       fade in, and the choices are outlined and nudged once so the eye goes to them. */
    .cx-error-wrap { display: grid; grid-template-rows: 0fr; opacity: 0; transition: grid-template-rows .24s cubic-bezier(.2, .8, .2, 1), opacity .2s ease; }
    .cx-error-wrap > .cx-error { overflow: hidden; min-height: 0; }
    .cx-reasons.is-missing .cx-error-wrap { grid-template-rows: 1fr; opacity: 1; }
    .cx-error { margin: 0; padding-top: 4px; font-size: .86rem; font-weight: 600; color: color-mix(in oklab, var(--danger) 85%, var(--text)); }
    .cx-reasons.is-missing .cx-reason { border-color: color-mix(in oklab, var(--danger) 55%, var(--line)); }
    .cx-reasons.is-nudged { animation: cx-nudge .36s cubic-bezier(.36, .07, .19, .97); }
    @keyframes cx-nudge { 20% { transform: translateX(-5px); } 45% { transform: translateX(4px); } 70% { transform: translateX(-2px); } 100% { transform: none; } }
    @media (prefers-reduced-motion: reduce) { .cx-error-wrap { transition: none; } .cx-reasons.is-nudged { animation: none; } }

    .cx-note { display: block; margin-top: 16px; }
    .cx-note > span { display: block; }
    .cx-note textarea {
      display: block; width: 100%; box-sizing: border-box; min-height: 76px; padding: 10px 12px; resize: vertical;
      border: 1px solid var(--line-strong, var(--line)); border-radius: 11px; background: transparent; color: var(--text);
      font: inherit; font-size: .94rem; line-height: 1.6;
    }
    .cx-note textarea:focus { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 1px; border-color: transparent; }
    /* The dialog's two steps (one offer to stay, then the reason): one leaves, the other comes in,
       and the dialog's height follows them without a jump. --cx-way is the side they move to. */
    .cx-steps { transition: height .28s cubic-bezier(.2, .8, .2, 1); }
    .cx-step { transition: opacity .16s ease, transform .24s cubic-bezier(.2, .8, .2, 1); }
    .cx-step[hidden] { display: none; }
    .cx-step.is-leaving { opacity: 0; transform: translateX(calc(var(--cx-way, 1) * -14px)); }
    .cx-step.is-entering { opacity: 0; transform: translateX(calc(var(--cx-way, 1) * 14px)); transition: none; }
    @media (prefers-reduced-motion: reduce) { .cx-steps, .cx-step { transition: none; } }
    .cx-title:focus { outline: none; }
    /* The offer: the plan's orb with the share as a small tag, then staying next to cancelling. */
    /* The offer to stay: the price, then what staying keeps, in the dialog's own plain style. */
    .cx-offer .cx-title { font-size: 1.3rem; font-weight: 750; line-height: 1.35; text-align: center; text-wrap: balance; }
    .cx-price { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: center; gap: 2px 8px; margin: 8px 0 0; }
    .cx-price s { font-size: 1.15rem; font-weight: 600; color: var(--muted); text-decoration: line-through 2px var(--danger); font-variant-numeric: tabular-nums; }
    .cx-price strong { font-size: 2.4rem; font-weight: 800; line-height: 1.1; color: var(--accent-text, var(--brand-accent, #7659FA)); font-variant-numeric: tabular-nums; }
    .cx-offer .cx-lead { margin-top: 6px; text-align: center; text-wrap: balance; }
    .cx-offer { padding-top: 28px; }
    /* Three columns: what it is, staying (in one frame from top to bottom), cancelling (quiet). */
    .cx-compare { width: 100%; margin-top: 16px; border-collapse: separate; border-spacing: 0; table-layout: fixed; font-size: .88rem; line-height: 1.5; }
    .cx-compare th, .cx-compare td { padding: 9px 14px; text-align: start; vertical-align: middle; border-bottom: 1px solid var(--line); overflow-wrap: anywhere; }
    .cx-compare thead td { width: 31%; border-bottom: 0; }
    .cx-compare thead .is-stay { width: 30%; }
    .cx-compare .is-leave { padding-inline-end: 0; }
    .cx-compare thead th { padding-block: 10px 8px; font-size: .84rem; font-weight: 700; border-bottom: 0; }
    .cx-compare tbody th { padding-inline-start: 0; font-weight: 500; color: var(--muted); }
    .cx-compare tbody tr:last-child > * { border-bottom: 0; }
    .cx-compare .is-stay {
      background: color-mix(in oklab, var(--brand-accent, #7659FA) 6%, var(--surface));
      border-inline: 1.5px solid var(--brand-accent, #7659FA); border-bottom-color: color-mix(in oklab, var(--brand-accent, #7659FA) 14%, var(--line));
      font-weight: 650; color: var(--text);
    }
    .cx-compare thead .is-stay { border-top: 1.5px solid var(--brand-accent, #7659FA); border-radius: 12px 12px 0 0; color: var(--accent-text, var(--brand-accent, #7659FA)); }
    .cx-compare tbody tr:last-child .is-stay { border-bottom: 1.5px solid var(--brand-accent, #7659FA); border-radius: 0 0 12px 12px; }
    .cx-compare tbody .is-leave { color: color-mix(in oklab, var(--danger) 72%, var(--text)); }
    .cx-compare thead .is-leave { font-weight: 600; color: var(--muted); }
    .cx-compare td > span { display: flex; align-items: flex-start; gap: 7px; }
    .cx-compare svg { flex: none; width: 15px; height: 15px; margin-top: .2em; fill: none; stroke: currentColor; stroke-width: 2.6; stroke-linecap: round; stroke-linejoin: round; }
    .cx-yes { color: var(--ok); }
    /* The offer's buttons: staying is the button; cancelling all the same is plain words under it. */
    .cx-offer .cx-btns { flex-direction: column; gap: 2px; }
    .cx-quiet, .cx-quiet:hover { min-height: 40px; border-color: transparent; background: transparent; box-shadow: none; font-size: .9rem; font-weight: 600; color: var(--muted); }
    .cx-quiet:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 2px; }
    @media (hover: hover) { .cx-quiet:hover { color: var(--text); text-decoration: underline; text-underline-offset: 3px; } }
    .cx-offer { padding-bottom: 12px; }
    /* Wide enough on a desktop that no line of it breaks in two. */
    .cx.has-offer { width: min(540px, calc(100vw - 32px)); }
    /* On a phone, two columns: what each thing is sits over its value inside the frame, so
       both sides have half the width and nothing breaks in two. */
    @media (max-width: 520px) {
      .cx-compare, .cx-compare thead, .cx-compare tbody { display: block; }
      .cx-compare tr { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr); }
      .cx-compare thead td { display: none; }
      .cx-compare thead .is-stay { width: auto; }
      .cx-compare th, .cx-compare td { padding-inline: 12px; }
      .cx-compare tbody th {
        grid-column: 1; grid-row: 1; padding: 9px 12px 0; border-bottom: 0; font-size: .78rem;
        background: color-mix(in oklab, var(--brand-accent, #7659FA) 6%, var(--surface)); border-inline: 1.5px solid var(--brand-accent, #7659FA);
      }
      .cx-compare tbody .is-stay { grid-column: 1; grid-row: 2; padding-top: 1px; }
      .cx-compare tbody .is-leave { grid-column: 2; grid-row: 1 / span 2; display: flex; align-items: flex-end; padding-inline-end: 0; }
      .cx-offer .cx-title { font-size: 1.2rem; }
      .cx-price strong { font-size: 2.1rem; }
    }
    /* Taken: a tick, and what the next renewal costs. */
    .cx-done-mark {
      display: grid; place-items: center; width: 44px; height: 44px; margin-bottom: 14px; border-radius: 50%;
      background: color-mix(in oklab, var(--ok) 15%, transparent); color: var(--ok);
    }
    .cx-done-mark svg { width: 22px; height: 22px; fill: none; stroke: currentColor; stroke-width: 2.6; stroke-linecap: round; stroke-linejoin: round; }
    .cx-error-wrap.is-open { grid-template-rows: 1fr; opacity: 1; }
    .cx-error-wrap.is-open > .cx-error { padding-top: 10px; }
    .cx-back {
      display: inline-flex; align-items: center; gap: 4px; margin: -4px 0 10px; padding: 4px 0; border: 0; background: none;
      color: var(--muted); font: inherit; font-size: .86rem; font-weight: 600; cursor: pointer; -webkit-tap-highlight-color: transparent;
    }
    .cx-back svg { width: 15px; height: 15px; fill: none; stroke: currentColor; stroke-width: 2.2; stroke-linecap: round; stroke-linejoin: round; }
    html[dir="rtl"] .cx-back svg { transform: scaleX(-1); }
    .cx-back:focus-visible { outline: 2px solid var(--brand-accent, #7659FA); outline-offset: 3px; border-radius: 6px; }
    @media (hover: hover) { .cx-back:hover { color: var(--text); } }
    .cx-btns { margin-top: 20px; display: flex; flex-wrap: wrap; gap: 10px; }
    /* Side by side when both labels fit on one line, one above the other when not. */
    .cx-btns .btn { flex: 1 1 auto; justify-content: center; white-space: nowrap; }
    .cx-btns .btn[hidden] { display: none; }
    @media (max-width: 420px) { .cx-btns { flex-direction: column; } }
    .message {
      margin-top: .85rem;
      padding: .85rem 1rem;
      border-radius: var(--radius);
      display: none;
      font-size: .9rem;
    }
    .message.success {
      display: block;
      border: 1px solid color-mix(in oklab, var(--ok) 45%, var(--line));
      background: color-mix(in oklab, var(--ok) 12%, var(--surface));
      color: color-mix(in oklab, var(--ok) 85%, var(--text));
    }
    .message.error {
      display: block;
      border: 1px solid color-mix(in oklab, var(--danger) 45%, var(--line));
      background: color-mix(in oklab, var(--danger) 12%, var(--surface));
      color: color-mix(in oklab, var(--danger) 85%, var(--text));
    }
    .message.info {
      display: block;
      border: 1px solid color-mix(in oklab, var(--a) 45%, var(--line));
      background: color-mix(in oklab, var(--a) 12%, var(--surface));
      color: color-mix(in oklab, var(--a) 85%, var(--text));
    }
    .invoices-card {
      margin-top: 1rem;
    }
    .invoice-table {
      width: 100%;
      border-collapse: collapse;
    }
    .invoice-table th,
    .invoice-table td {
      padding: .7rem .5rem;
      text-align: start;
      border-bottom: 1px solid color-mix(in oklab, var(--line) 60%, transparent);
      font-size: .95rem;
    }
    .invoice-table th:last-child,
    .invoice-table td:last-child {
      text-align: end;
    }
    .invoice-table th {
      color: var(--muted);
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: .04em;
      font-size: .75rem;
    }
    .invoice-table tr:last-child td {
      border-bottom: none;
    }
    .invoice-status {
      display: inline-flex;
      padding: .2rem .5rem;
      border-radius: var(--radius-full);
      font-size: .75rem;
      font-weight: 600;
    }
    .invoice-status.paid {
      background: color-mix(in oklab, var(--ok) 12%, var(--surface));
      color: color-mix(in oklab, var(--ok) 80%, var(--text));
    }
    .invoice-status.open {
      background: color-mix(in oklab, var(--a) 12%, var(--surface));
      color: color-mix(in oklab, var(--a) 80%, var(--text));
    }
    .invoice-status.void {
      background: color-mix(in oklab, var(--muted) 12%, var(--surface));
      color: var(--muted);
    }
    .invoice-actions {
      display: flex;
      gap: .4rem;
      justify-content: flex-end;
    }
    .invoice-actions .btn {
      padding: .35rem .55rem;
      font-size: .8rem;
    }
    .empty-state {
      text-align: center;
      padding: 2rem;
      color: var(--muted);
    }
    .empty-state p {
      margin: 0;
    }
    @keyframes fadeUp {
      from { opacity: 0; transform: translateY(8px); }
      to { opacity: 1; transform: translateY(0); }
    }
    @media (max-width: 980px) {
      .grid-layout {
        grid-template-columns: 1fr;
      }
      .status-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
    }
    @media (max-width: 640px) {
      .main-content {
        padding: 1rem 0 2rem;
      }
      .page-header h1 {
        font-size: 1.45rem;
      }
      .card {
        padding: 1rem;
      }
      .status-grid {
        grid-template-columns: 1fr;
      }
      .detail-row {
        align-items: flex-start;
        flex-direction: column;
        gap: .2rem;
      }
      /* Stacked, the value and its note line up with the label. */
      .detail-row dd { text-align: start; }
      .actions .btn {
        flex: 1 1 100%;
        justify-content: center;
      }
      .invoice-table th,
      .invoice-table td {
        white-space: nowrap;
      }
    }
  </style>
</head>
<body>
  @php
    $normalizeTierLabel = static function (?string $label): string {
      $raw = trim((string) $label);
      $value = strtolower($raw);
      $display = $value === 'standard' ? __('ui.dashboard.standard') : $raw;
      if ($display !== '' && preg_match('/[A-Za-z0-9+]/', $display) && !preg_match('/[\x{0600}-\x{06FF}]/u', $display)) {
        return "\u{2066}{$display}\u{2069}";
      }
      return $display;
    };
    $subscriptionStatusLower = strtolower((string) $subscriptionStatus);
    $subscriptionStatusLabel = match ($subscriptionStatusLower) {
      'no subscription' => __('ui.manage_subscription.status_no_subscription'),
      'active' => __('ui.manage_subscription.status_active'),
      'trialing' => __('ui.manage_subscription.status_trialing'),
      'past due', 'past_due' => __('ui.manage_subscription.status_past_due'),
      'incomplete payment', 'incomplete' => __('ui.manage_subscription.status_incomplete'),
      'incomplete expired', 'incomplete_expired' => __('ui.manage_subscription.status_incomplete_expired'),
      'canceled', 'cancelled' => __('ui.manage_subscription.status_canceled'),
      'unpaid' => __('ui.manage_subscription.status_unpaid'),
      'cancellation scheduled' => __('ui.manage_subscription.cancellation_scheduled'),
      'active manual' => __('ui.manage_subscription.status_manual_active'),
      'expired' => __('ui.manage_subscription.status_expired'),
      default => __('ui.manage_subscription.status_unknown'),
    };
    $statusClass = match ($subscriptionStatusLower) {
      'active', 'trialing', 'active manual' => 'active',
      'expired' => 'canceled',
      'cancellation scheduled', 'past due', 'past_due', 'unpaid', 'incomplete payment', 'incomplete' => 'pending',
      default => 'canceled',
    };
    // A plan that does not renew by itself: given by the Listen team, or paid by InstaPay / Vodafone Cash.
    $granted = !empty($manual['granted']);
    $noRenewal = !empty($manual['status']) && empty($manual['expired']) && ($granted || !empty($manual['paid_manually']));
    $endsLabel = $granted ? __('ui.manage_subscription.active_until') : __('ui.manage_subscription.paid_until');
    $manualNotice = null;
    if ($granted && !empty($manual['status'])) {
      $noticeArgs = ['plan' => $manual['plan_name'] ?? '', 'date' => $manual['ends_at'] ?? ''];
      $manualNotice = match (true) {
        !empty($manual['expired']) => !empty($manual['ends_at']) ? __('ui.manage_subscription.granted_expired_notice', $noticeArgs) : null,
        !empty($manual['ends_at']) => __('ui.manage_subscription.granted_active_notice', $noticeArgs),
        default => __('ui.manage_subscription.granted_open_notice', $noticeArgs),
      };
    } elseif (!empty($manual['status']) && !empty($manual['ends_at']) && ($manual['expired'] || !empty($manual['paid_manually']))) {
      $manualNotice = $manual['expired']
        ? __('ui.manage_subscription.manual_expired_notice', ['date' => $manual['ends_at']])
        : __('ui.manage_subscription.manual_active_notice', ['date' => $manual['ends_at']]);
    }
  @endphp
  @include('components.header')

  <main class="container main-content">
    <div class="page-header">
      <h1>{{ __('ui.manage_subscription.title') }}</h1>
      <p>{{ __('ui.manage_subscription.subtitle') }}</p>
    </div>
    @if(!empty($trialNotice ?? null))
      <div class="message info" style="margin-top:-.4rem;margin-bottom:1rem;">
        {{ $trialNotice }}
      </div>
    @endif
    @if(!empty($paymentGraceNotice ?? null))
      <div class="message error" id="paymentGraceNotice" role="status" style="margin-top:-.4rem;margin-bottom:1rem;">
        {{ $paymentGraceNotice }}
      </div>
    @endif
    @if(!empty($manual['pending_plan']))
      <div class="message info" style="margin-top:-.4rem;margin-bottom:1rem;">
        {{ __('ui.manage_subscription.manual_pending_notice', ['plan' => $manual['pending_plan']]) }}
      </div>
    @endif
    @php
      $planChange = $planChange ?? null;
      // A card plan booked to follow a plan paid by hand or given: the card is charged that day.
      $bookedCard = $planChange && $planChange['source'] === 'card_start';
    @endphp
    {{-- With a switch booked, its own notice says what happens when this plan ends. --}}
    @if($manualNotice && ! $planChange)
      <div class="message {{ $manual['expired'] ? 'error' : 'info' }}" style="margin-top:-.4rem;margin-bottom:1rem;">
        {{ $manualNotice }}
      </div>
    @endif
    @if($billingProfileRemoved)
      <div class="message info" style="margin-top:-.4rem;margin-bottom:1rem;">
        {{ __('ui.manage_subscription.billing_profile_removed') }}
      </div>
    @endif
    @php
      // A lower plan booked for the renewal (or for the day a plan paid by hand ends).
      $changeCurrent = $planChange ? ($planChange['current'] ?: $activePlanName) : '';
      $changeBody = $planChange ? match ($planChange['source']) {
        'manual' => __('ui.plan_change.body_manual', ['plan' => $planChange['plan'], 'date' => $planChange['date'], 'current' => $changeCurrent]),
        'card_start' => __('ui.plan_change.body_card_start', ['plan' => $planChange['plan'], 'date' => $planChange['date'], 'current' => $changeCurrent, 'terms' => $planChange['terms']]),
        default => __('ui.plan_change.body', ['plan' => $planChange['plan'], 'date' => $planChange['date'], 'current' => $changeCurrent, 'terms' => $planChange['terms']]),
      } : '';
    @endphp
    @if($planChange)
      <div class="message info plan-change-notice" id="planChangeNotice" role="status" style="margin-top:-.4rem;margin-bottom:1rem;">
        {{ $changeBody }}
      </div>
    @endif

    <div class="status-grid">
      <div class="status-item">
        <small>{{ __('ui.manage_subscription.current_plan') }}</small>
        <b>{{ $activePlanName }}</b>
        @if($planChange)
          <span class="status-next">{{ __('ui.plan_change.line', ['plan' => $planChange['plan'], 'date' => $planChange['date']]) }}</span>
        @endif
      </div>
      <div class="status-item">
        <small>{{ __('ui.manage_subscription.status') }}</small>
        <span class="status-badge {{ $statusClass }}" id="subscriptionStatusBadge">{{ $subscriptionStatusLabel }}</span>
      </div>
      <div class="status-item">
        <small>{{ !empty($manual['ends_at']) && empty($manual['expired']) ? $endsLabel : __('ui.manage_subscription.next_billing') }}</small>
        <b>
          @if(!empty($upcomingCharge['total']))
            <bdi>{{ $upcomingCharge['total'] }}</bdi>{{ !empty($upcomingCharge['date']) ? ' ' . __('ui.manage_subscription.on_date', ['date' => $upcomingCharge['date']]) : '' }}
          @elseif(!empty($manual['ends_at']) && empty($manual['expired']))
            {{ $manual['ends_at'] }}
          @else
            {{ __('ui.manage_subscription.not_scheduled') }}
          @endif
        </b>
      </div>
      <div class="status-item">
        <small>{{ __('ui.manage_subscription.saved_card') }}</small>
        <b>
          @if($defaultPaymentMethod)
            <bdi dir="ltr">{{ strtoupper((string) ($defaultPaymentMethod->card->brand ?? '')) }} •••• {{ $defaultPaymentMethod->card->last4 ?? '' }}</bdi>
          @else
            <span style="color: var(--muted);">{{ __('ui.manage_subscription.not_saved') }}</span>
          @endif
        </b>
      </div>
    </div>

    <div class="grid-layout">
      <div class="card">
        <div class="card-header">
          <h2>{{ __('ui.manage_subscription.subscription_details') }}</h2>
          <p>{{ __('ui.manage_subscription.subscription_details_hint') }}</p>
        </div>

        <div class="detail-list">
          <div class="detail-row">
            <dt>{{ __('ui.manage_subscription.current_plan') }}</dt>
            <dd>{{ $activePlanName }}{{ !empty($billing['cycle']) ? ' · '.$billing['cycle'] : '' }}</dd>
          </div>
          @if($planChange)
            <div class="detail-row" id="nextPlanRow">
              <dt>{{ __('ui.plan_change.next_plan') }}</dt>
              <dd>
                {{ __('ui.plan_change.line', ['plan' => $planChange['plan'], 'date' => $planChange['date']]) }}
                <small class="detail-sub">{{ $planChange['terms'] }}</small>
              </dd>
            </div>
            @if(!empty($planChange['changes']))
              <div class="next-plan-diff">
                <x-plan-diff :title="__('ui.plan_change.changes_title', ['date' => $planChange['date']])"
                  :from="$changeCurrent" :to="$planChange['plan']" :changes="$planChange['changes']" />
              </div>
            @endif
          @endif
          @if(!empty($billing['since']))
            <div class="detail-row">
              <dt>{{ __('ui.manage_subscription.member_since') }}</dt>
              <dd>{{ $billing['since'] }}</dd>
            </div>
          @endif
          @if(!empty($billing['last']))
            <div class="detail-row">
              <dt>{{ __('ui.manage_subscription.last_payment') }}</dt>
              <dd>
                <bdi>{{ $billing['last']['amount'] }}</bdi>
                @if(!empty($billing['last']['date'])) · {{ $billing['last']['date'] }} @endif
                <small class="detail-sub">{{ $billing['last']['method'] }}</small>
              </dd>
            </div>
            @if(!empty($billing['last']['discount']))
              <div class="detail-row">
                <dt>{{ __('ui.manage_subscription.discount_label') }}</dt>
                <dd class="detail-saving"><bdi>{{ $billing['last']['discount'] }}</bdi></dd>
              </div>
            @endif
          @endif
          {{-- A plan paid by hand with a switch booked is not renewed by hand: the next plan follows it. --}}
          @if(!empty($billing['next']) && ! ($planChange && $billing['next']['manual']))
            <div class="detail-row">
              <dt>{{ $billing['next']['manual'] ? __('ui.manage_subscription.renew_payment') : __('ui.manage_subscription.next_payment') }}</dt>
              <dd>
                <bdi>{{ $billing['next']['amount'] }}</bdi>
                @if(!empty($billing['next']['date']))
                  {{ $billing['next']['manual'] ? __('ui.manage_subscription.renew_before', ['date' => $billing['next']['date']]) : __('ui.manage_subscription.on_date', ['date' => $billing['next']['date']]) }}
                @endif
                @if(!empty($billing['next']['discount']))
                  <small class="detail-sub detail-saving"><bdi>{{ $billing['next']['discount'] }}</bdi></small>
                @endif
              </dd>
            </div>
          @endif
          @if($bookedCard)
            <div class="detail-row">
              <dt>{{ __('ui.manage_subscription.next_payment') }}</dt>
              <dd>
                <bdi>{{ $planChange['price'] }}</bdi>
                {{ __('ui.manage_subscription.on_date', ['date' => $planChange['date']]) }}
                <small class="detail-sub">{{ __('ui.plan_change.charged_by_card', ['plan' => $planChange['plan']]) }}</small>
              </dd>
            </div>
          @endif
          @if($noRenewal && ! $bookedCard)
            @if($granted && empty($billing['next']))
              <div class="detail-row">
                <dt>{{ __('ui.manage_subscription.next_payment') }}</dt>
                <dd>
                  {{ __('ui.manage_subscription.next_payment_none') }}
                  <small class="detail-sub">{{ __('ui.manage_subscription.nothing_charged') }}</small>
                </dd>
              </div>
            @endif
            <div class="detail-row">
              <dt>{{ __('ui.manage_subscription.auto_renew') }}</dt>
              <dd>{{ __('ui.manage_subscription.auto_renew_off') }}</dd>
            </div>
          @endif
          @if($subscriptionRenewsAt && ! $isCancellationScheduled)
            <div class="detail-row" id="renewsOnRow">
              <dt>{{ __('ui.manage_subscription.renews_on') }}</dt>
              <dd>{{ $subscriptionRenewsAt }}</dd>
            </div>
          @endif
          @if($subscriptionEndsAt)
            <div class="detail-row">
              <dt>{{ __('ui.manage_subscription.access_ends_on') }}</dt>
              <dd>{{ $subscriptionEndsAt }}</dd>
            </div>
          @endif
          @if(!empty($manual['ends_at']))
            <div class="detail-row">
              <dt>{{ $manual['expired'] ? __('ui.manage_subscription.access_ends_on') : $endsLabel }}</dt>
              <dd>{{ $manual['ends_at'] }}</dd>
            </div>
          @endif
        </div>

        <div class="actions">
          @if(!empty($manual['plan_slug']) && ! $planChange)
            <a class="btn btn-primary" href="{{ route('billing.page', ['plan' => $manual['plan_slug']]) }}">{{ $granted && empty($manual['expired']) ? __('ui.manage_subscription.keep_plan') : __('ui.manage_subscription.renew_plan') }}</a>
          @endif
          <a class="btn {{ empty($manual['plan_slug']) || $planChange ? 'btn-primary' : '' }}" href="{{ route('billing.page') }}">{{ __('ui.manage_subscription.change_plan') }}</a>
          @if($isCancellationScheduled)
            <button class="btn btn-primary" id="resumeBtn" type="button">{{ __('ui.manage_subscription.resume_subscription') }}</button>
          @endif
          @if($planChange && $planChange['can_keep'])
            <button class="btn" id="keepPlanBtn" type="button"
              data-confirm="{{ __('ui.plan_change.keep_confirm', ['current' => $changeCurrent, 'plan' => $planChange['plan']]) }}">{{ __('ui.plan_change.keep_button', ['plan' => $changeCurrent]) }}</button>
          @endif
          @if($hasCancelableSubscription)
            <button class="btn btn-danger" id="cancelBtn" type="button"@if(!empty($cancelEndsNow)) data-confirm="{{ __('ui.manage_subscription.confirm_cancel_unpaid_prompt') }}"@endif>{{ __('ui.manage_subscription.cancel_subscription') }}</button>
          @endif
        </div>
        @if(!empty($cancelEndsNow))
          {{-- A failed renewal's grace days: the renewal was never paid, so cancelling ends the plan now. --}}
          <p class="no-cancel-note">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9.25" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 11v5.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><circle cx="12" cy="7.9" r="1.05" fill="currentColor"/></svg>
            <span>{{ __('ui.manage_subscription.cancel_unpaid_note') }}</span>
          </p>
        @endif
        @if($noRenewal && ! $hasCancelableSubscription && ! $planChange)
          <p class="no-cancel-note">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9.25" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M12 11v5.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><circle cx="12" cy="7.9" r="1.05" fill="currentColor"/></svg>
            <span>{{ !empty($manual['ends_at'])
                ? __('ui.manage_subscription.nothing_to_cancel', ['date' => $manual['ends_at']])
                : __('ui.manage_subscription.nothing_to_cancel_open') }}</span>
          </p>
        @endif
        <div id="subscriptionMessage" class="message"></div>
      </div>

      <div class="card">
        <div class="card-header">
          <h2>{{ __('ui.manage_subscription.payment_method') }}</h2>
          <p>{{ __('ui.manage_subscription.payment_method_hint') }}</p>
        </div>

        @if($stripeReady)
          {{-- Apple Pay or Google Pay hands over the new card instead of the card boxes. --}}
          <x-wallet-button id="card-wallet" mode="setup" />
        @endif

        <div class="stripe-container">
          <div class="stripe-label">
            <span class="card-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24">
                <defs>
                  <linearGradient id="manageCardGradient" x1="2" y1="2" x2="22" y2="22" gradientUnits="userSpaceOnUse">
                    <stop offset="0%" stop-color="#3B82F6"></stop>
                    <stop offset="50%" stop-color="#8B5CF6"></stop>
                    <stop offset="100%" stop-color="#F97316"></stop>
                  </linearGradient>
                </defs>
                <rect x="2" y="4" width="20" height="16" rx="4" fill="url(#manageCardGradient)"></rect>
                <rect x="2" y="8" width="20" height="2" fill="rgba(255,255,255,.75)"></rect>
                <rect x="5" y="13" width="4.8" height="3.4" rx="1" fill="rgba(255,255,255,.92)"></rect>
                <rect x="11.5" y="14.2" width="7.3" height="1.1" rx=".55" fill="rgba(255,255,255,.88)"></rect>
              </svg>
            </span>
            {{ __('ui.billing.credit_or_debit_card') }}
          </div>
          <x-card-fields id="card" />
          <div id="card-error" class="card-error"></div>
          @if($stripeReady)
            <p class="card-hint">{{ __('ui.manage_subscription.card_used_for_future') }}</p>
          @else
            <p class="card-hint" style="color: var(--danger);">{{ __('ui.billing.stripe_not_configured') }}</p>
          @endif
        </div>

        <div class="actions">
          <button class="btn btn-primary" id="updateCardBtn" type="button" {{ $stripeReady ? '' : 'disabled' }}>
            {{ __('ui.manage_subscription.update_saved_card') }}
          </button>
        </div>
        <div id="paymentMessage" class="message"></div>
      </div>
    </div>

    <div class="card invoices-card">
      <div class="card-header">
        <h2>{{ __('ui.manage_subscription.invoice_history') }}</h2>
        <p>{{ __('ui.manage_subscription.invoice_history_hint') }}</p>
      </div>

      @if(count($invoices) > 0)
        <div style="overflow-x: auto;">
          <table class="invoice-table">
            <thead>
              <tr>
                <th>{{ __('ui.manage_subscription.invoice_date') }}</th>
                <th>{{ __('ui.manage_subscription.invoice_status') }}</th>
                <th>{{ __('ui.manage_subscription.invoice_paid_for') }}</th>
                <th>{{ __('ui.manage_subscription.invoice_amount') }}</th>
                <th>{{ __('ui.manage_subscription.invoice_payment_details') }}</th>
              </tr>
            </thead>
            <tbody>
              @foreach($invoices as $invoice)
                @php
                  $invStatus = strtolower((string) $invoice['status']);
                  $statusBadgeClass = match ($invStatus) {
                    'paid' => 'paid',
                    'open' => 'open',
                    default => 'void',
                  };
                  $invStatusLabel = match ($invStatus) {
                    'paid' => __('ui.manage_subscription.invoice_status_paid'),
                    'open' => __('ui.manage_subscription.invoice_status_open'),
                    'void' => __('ui.manage_subscription.invoice_status_void'),
                    'uncollectible' => __('ui.manage_subscription.invoice_status_uncollectible'),
                    'refunded' => __('ui.extra_credits.refunded'),
                    default => __('ui.manage_subscription.status_unknown'),
                  };
                @endphp
                <tr>
                  <td>{{ $invoice['date'] }}</td>
                  <td><span class="invoice-status {{ $statusBadgeClass }}">{{ $invStatusLabel }}</span></td>
                  <td>{{ $invoice['purpose'] ?? __('ui.manage_subscription.subscription') }}</td>
                  <td><bdi>{{ $invoice['total'] }}</bdi></td>
                  <td>
                    <div class="invoice-actions">
                      @if(!empty($invoice['pay_url']))
                        <a class="btn btn-primary" target="_blank" rel="noopener" href="{{ $invoice['pay_url'] }}">{{ __('ui.manage_subscription.pay_now') }}</a>
                      @endif
                      @if(!empty($invoice['id']))
                        <a class="btn" target="_blank" href="{{ route('billing.invoice.view', ['invoiceId' => $invoice['id']]) }}">{{ __('ui.manage_subscription.view') }}</a>
                      @else
                        <span style="color: var(--muted);">—</span>
                      @endif
                    </div>
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @else
        <div class="empty-state">
          <p>{{ __('ui.manage_subscription.no_invoices_yet') }}</p>
        </div>
      @endif
    </div>
  </main>

  @if($hasCancelableSubscription)
    {{-- Cancelling. For a member it is for, one offer to stay comes first (CancelOffers), with
         "Cancel anyway" beside it. Then what happens and why (Billing → Cancellations): a reason
         is required to cancel, the note is optional. "Keep my plan" is always one tap away. --}}
    @php
      $cancelOffer = $cancelOffer ?? null;
      // A renewal still unpaid in its grace days: the share comes off what is owed, paid now,
      // and cancelling ends the plan today (UnpaidRenewalOffers).
      $cxUnpaid = ($cancelOffer['kind'] ?? null) === \App\Models\CancelOffer::KIND_UNPAID;
    @endphp
    <dialog @class(['cx', 'has-offer' => $cancelOffer]) id="cancelDialog" aria-labelledby="{{ $cancelOffer ? 'cancelOfferTitle' : 'cancelDialogTitle' }}">
     <div class="cx-steps" id="cancelSteps">
      @if($cancelOffer)
        <section class="cx-body cx-step cx-offer" data-cx-step="offer">
          <h2 class="cx-title" id="cancelOfferTitle" tabindex="-1">{{ __('ui.manage_subscription.cancel_offer_title', ['plan' => $activePlanName]) }}</h2>
          {{-- The price, under the title: what the month cost, struck through in red, then what it costs now. --}}
          <p class="cx-price"><s><bdi>{{ $cancelOffer['price'] }}</bdi></s><strong><bdi>{{ $cancelOffer['pay'] }}</bdi></strong></p>
          <p class="cx-lead">{{ __($cxUnpaid ? 'ui.manage_subscription.cancel_offer_unpaid_lead' : 'ui.manage_subscription.cancel_offer_lead', ['percent' => $cancelOffer['percent']]) }}</p>
          {{-- Staying, next to cancelling: only what this plan has and the free plan has not, so a
               member is never told they would lose what their plan never had. A tick for what
               stays; a cross for what goes on the renewal day, or for the less the free plan gives. --}}
          @if($cancelOffer['keeps'])
            @php
              $cxYes = '<svg class="cx-yes" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
              $cxNo = '<svg class="cx-no" viewBox="0 0 24 24" aria-hidden="true"><path d="M6.5 6.5l11 11M17.5 6.5l-11 11"/></svg>';
            @endphp
            <table class="cx-compare">
              <thead>
                <tr>
                  <td></td>
                  <th scope="col" class="is-stay">{{ $activePlanName }}</th>
                  <th scope="col" class="is-leave">{{ __('ui.manage_subscription.cancel_offer_col_leave') }}</th>
                </tr>
              </thead>
              <tbody>
                @foreach($cancelOffer['keeps'] as $row)
                  <tr>
                    <th scope="row">{{ $row['label'] }}</th>
                    <td class="is-stay"><span>{!! $cxYes !!}{{ $row['stay'] }}</span></td>
                    <td class="is-leave"><span>{!! $cxNo !!}{{ $row['leave'] ?? ($cxUnpaid ? __('ui.manage_subscription.cancel_offer_ends_today') : __('ui.manage_subscription.cancel_offer_lost', ['date' => $cancelOffer['day']])) }}</span></td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          @endif
          <div class="cx-error-wrap" id="cancelOfferErrorWrap"><p class="cx-error" id="cancelOfferError" role="alert"></p></div>
          <div class="cx-btns">
            <button class="btn btn-primary" type="button" id="cancelOfferAccept" autofocus
              data-url="{{ $cxUnpaid ? route('billing.cancel-offer.pay') : route('billing.cancel-offer.accept') }}"
              data-busy="{{ $cxUnpaid ? __('ui.manage_subscription.cancel_offer_paying') : __('ui.manage_subscription.cancel_offer_saving') }}">{{ $cxUnpaid
                ? __('ui.manage_subscription.cancel_offer_unpaid_accept', ['pay' => "\u{2066}".$cancelOffer['pay']."\u{2069}"])
                : __('ui.manage_subscription.cancel_offer_accept', ['percent' => $cancelOffer['percent']]) }}</button>
            @if($cxUnpaid)
              {{-- Declined again: the renewal's own payment page, at the lower amount, for another card. --}}
              <a class="btn btn-primary" id="cancelOfferPayLink" href="#" target="_blank" rel="noopener" hidden>{{ __('ui.manage_subscription.cancel_offer_another_card') }}</a>
            @endif
            <button class="btn cx-quiet" type="button" id="cancelOfferDecline">{{ __('ui.manage_subscription.cancel_offer_decline') }}</button>
          </div>
        </section>
        {{-- Taken: said here, in the dialog, before the page shows the lower charge. --}}
        <section class="cx-body cx-step cx-done" data-cx-step="done" hidden>
          <span class="cx-done-mark"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>
          <h2 class="cx-title" id="cancelOfferDoneTitle" tabindex="-1">{{ __($cxUnpaid ? 'ui.manage_subscription.cancel_offer_unpaid_done_title' : 'ui.manage_subscription.cancel_offer_done_title') }}</h2>
          <p class="cx-lead" id="cancelOfferDoneText" role="status"></p>
          <div class="cx-btns">
            <button class="btn btn-primary" type="button" id="cancelOfferDoneBtn">{{ __('ui.manage_subscription.cancel_offer_done_btn') }}</button>
          </div>
        </section>
      @endif
      <form method="dialog" class="cx-body cx-step" id="cancelForm" data-cx-step="reason"@if($cancelOffer) hidden @endif>
        @if($cancelOffer)
          <button type="button" class="cx-back" id="cancelBackBtn"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg>{{ __('ui.manage_subscription.cancel_back') }}</button>
        @endif
        <h2 class="cx-title" id="cancelDialogTitle" tabindex="-1">{{ __('ui.manage_subscription.cancel_dialog_title') }}</h2>
        <p class="cx-lead">{{ !empty($cancelEndsNow)
            ? __('ui.manage_subscription.confirm_cancel_unpaid_prompt')
            : ($subscriptionRenewsAt
                ? __('ui.manage_subscription.cancel_dialog_lead', ['date' => $subscriptionRenewsAt])
                : __('ui.manage_subscription.cancel_dialog_lead_no_date')) }}</p>

        <fieldset class="cx-reasons">
          <legend>{{ __('ui.manage_subscription.cancel_reason_question') }}</legend>
          @foreach(\App\Models\SubscriptionCancellation::REASONS as $reason)
            <label class="cx-reason">
              <input type="radio" name="reason" value="{{ $reason }}" required aria-describedby="cancelReasonError">
              <span>{{ __('ui.manage_subscription.cancel_reasons.'.$reason) }}</span>
            </label>
          @endforeach
          {{-- Opens smoothly when Cancel is pressed without a reason; its words are put in then, so it is read out. --}}
          <div class="cx-error-wrap"><p class="cx-error" id="cancelReasonError" role="alert" data-text="{{ __('ui.manage_subscription.cancel_reason_required') }}"></p></div>
        </fieldset>

        <label class="cx-note">
          {{-- The question follows the reason: which dialect, or what happened. --}}
          <span><span id="cancelNoteLabel" data-default="{{ __('ui.manage_subscription.cancel_note_label') }}" data-quality="{{ __('ui.manage_subscription.cancel_note_label_quality') }}" data-technical="{{ __('ui.manage_subscription.cancel_note_label_technical') }}">{{ __('ui.manage_subscription.cancel_note_label') }}</span> <em>{{ __('ui.manage_subscription.cancel_reason_optional') }}</em></span>
          <textarea name="note" rows="3" maxlength="{{ \App\Models\SubscriptionCancellation::NOTE_MAX }}" placeholder="{{ __('ui.manage_subscription.cancel_note_placeholder') }}"></textarea>
        </label>

        <div class="cx-btns">
          <button class="btn btn-primary" type="submit" value="keep" formnovalidate autofocus>{{ __('ui.manage_subscription.cancel_keep') }}</button>
          <button class="btn btn-danger" type="button" id="cancelConfirmBtn">{{ __('ui.manage_subscription.cancel_confirm') }}</button>
        </div>
      </form>
     </div>
    </dialog>
  @endif

  @include('components.footer')
  @include('components.scripts')
  @php
    $manageSubscriptionI18n = [
      'keep_failed' => __('ui.plan_change.keep_failed'),
      'update_saved_card' => __('ui.manage_subscription.update_saved_card'),
      'cancel_subscription' => __('ui.manage_subscription.cancel_subscription'),
      'stripe_not_configured' => __('ui.billing.stripe_not_configured'),
      'invalid_card_details' => __('ui.billing.invalid_card_details'),
      'updating_card' => __('ui.manage_subscription.updating_card'),
      'enter_new_card_first' => __('ui.manage_subscription.enter_new_card_first'),
      'card_update_failed' => __('ui.manage_subscription.card_update_failed'),
      'card_updated_successfully' => __('ui.manage_subscription.card_updated_successfully'),
      'canceling' => __('ui.manage_subscription.canceling'),
      'cancel_offer_saving' => __('ui.manage_subscription.cancel_offer_saving'),
      'cancel_offer_failed' => __('ui.backend.billing_cancel_offer_failed'),
      'confirm_cancel_prompt' => __('ui.manage_subscription.confirm_cancel_prompt'),
      'cancellation_failed' => __('ui.manage_subscription.cancellation_failed'),
      'subscription_canceled_success' => __('ui.manage_subscription.subscription_canceled_success'),
      'cancellation_scheduled' => __('ui.manage_subscription.cancellation_scheduled'),
      'status_canceled' => __('ui.manage_subscription.status_canceled'),
      'resuming' => __('ui.manage_subscription.resuming'),
      'resume_failed' => __('ui.manage_subscription.resume_failed'),
      'subscription_resumed' => __('ui.manage_subscription.subscription_resumed'),
      'card_not_approved' => __('ui.backend.billing_card_not_approved'),
    ];
  @endphp
  <script>
    const stripeKey = @json($stripeKey);
    const csrfToken = '{{ csrf_token() }}';
    const userName = @json((string) auth()->user()->name);
    const userEmail = @json((string) auth()->user()->email);

    const paymentMessageBox = document.getElementById('paymentMessage');
    const subscriptionMessageBox = document.getElementById('subscriptionMessage');
    const updateCardBtn = document.getElementById('updateCardBtn');
    const cancelBtn = document.getElementById('cancelBtn');
    const resumeBtn = document.getElementById('resumeBtn');
    const subscriptionStatusBadge = document.getElementById('subscriptionStatusBadge');
    const renewsOnRow = document.getElementById('renewsOnRow');
    const cardError = document.getElementById('card-error');
    const i18n = @json($manageSubscriptionI18n);
    const localeCode = String(document.documentElement.lang || '').toLowerCase();
    const isArabicLocale = localeCode.startsWith('ar');
    const updateCardBtnDefaultText = updateCardBtn ? updateCardBtn.textContent.trim() : i18n.update_saved_card;
    const cancelBtnDefaultText = cancelBtn ? cancelBtn.textContent.trim() : i18n.cancel_subscription;
    const LIGHT_CARD_STYLE = {
      base: {
        color: '#13213d',
        iconColor: '#2e4f8f',
        fontSize: '15px',
        '::placeholder': { color: '#7a8da8' },
      },
      invalid: { color: '#c1244f', iconColor: '#c1244f' },
    };
    const DARK_CARD_STYLE = {
      base: {
        color: '#f5f7ff',
        iconColor: '#9fb0d4',
        fontSize: '15px',
        '::placeholder': { color: '#8f9bbb' },
      },
      invalid: { color: '#ff7a9a', iconColor: '#ff7a9a' },
    };

    function resolveCardStyle() {
      return document.documentElement.getAttribute('data-theme') === 'light'
        ? LIGHT_CARD_STYLE
        : DARK_CARD_STYLE;
    }

    function hasArabicChars(value) {
      return /[\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF]/.test(String(value || ''));
    }

    function normalizeStripeMessage(message, fallback) {
      const raw = String(message || '').trim();
      if (!raw) {
        return fallback || '';
      }

      if (hasArabicChars(raw) || !isArabicLocale) {
        return raw;
      }

      const lowered = raw.toLowerCase();
      const invalidCard =
        lowered.includes('card number') ||
        lowered.includes('cvc') ||
        lowered.includes('expiry') ||
        lowered.includes('expired card') ||
        lowered.includes('insufficient funds') ||
        lowered.includes('declined') ||
        lowered.includes('invalid card') ||
        lowered.includes('incomplete');

      if (invalidCard) {
        return i18n.invalid_card_details;
      }

      return fallback || i18n.invalid_card_details;
    }

    function setMessage(messageBox, type, text) {
      if (!messageBox) return;
      messageBox.className = 'message';
      messageBox.textContent = '';
      if (!text) return;
      messageBox.classList.add(type === 'error' ? 'error' : 'success');
      messageBox.textContent = text;
    }

    function setButtonBusy(button, isBusy, text, defaultText) {
      if (!button) return;
      button.disabled = Boolean(isBusy);
      button.classList.toggle('is-loading', Boolean(isBusy));
      button.textContent = isBusy ? text : defaultText;
    }

    async function post(url, payload = {}) {
      const res = await fetch(url, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': csrfToken,
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify(payload),
      });

      const data = await res.json().catch(() => ({}));
      return { ok: res.ok, status: res.status, data };
    }

    const stripe = stripeKey && typeof Stripe === 'function' ? Stripe(stripeKey, { locale: isArabicLocale ? 'ar' : 'en' }) : null;
    const elements = stripe ? window.ListenCardElements(stripe) : null;
    // The new card in three boxes (components/card-fields): the number, the expiry date
    // and the code. Stripe takes the card from the number field and reads the other two with it.
    let cardComplete = false;
    const cardForm = elements
      ? window.ListenCardFields(elements, 'card', resolveCardStyle(), (state) => {
          cardComplete = state.complete;
          cardError.textContent = state.error
            ? normalizeStripeMessage(state.error.message, i18n.invalid_card_details)
            : '';
        })
      : null;
    const card = cardForm ? cardForm.card : null;

    if (card && 'MutationObserver' in window) {
      let currentTheme = document.documentElement.getAttribute('data-theme') || 'dark';
      const observer = new MutationObserver(() => {
        const nextTheme = document.documentElement.getAttribute('data-theme') || 'dark';
        if (nextTheme === currentTheme) return;
        currentTheme = nextTheme;
        cardForm.update({ style: resolveCardStyle() });
      });
      observer.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['data-theme'],
      });
    }

    // The bank approves the new card first (3D Secure when it asks); only then
    // does it replace the card that renews the subscription. The card is the one in the
    // card boxes, or the phone wallet's (walletPaymentMethod).
    async function confirmCardWithBank(walletPaymentMethod) {
      if (!stripe || (!card && !walletPaymentMethod)) throw new Error(i18n.stripe_not_configured);
      const intent = await post('{{ route('billing.payment-method.intent') }}');
      if (!intent.ok || intent.data?.ok === false || !intent.data?.client_secret) {
        throw new Error(intent.data?.message || i18n.card_update_failed);
      }

      const result = await stripe.confirmCardSetup(String(intent.data.client_secret), {
        payment_method: walletPaymentMethod || {
          card,
          billing_details: {
            name: userName || undefined,
            email: userEmail || undefined,
          },
        },
      });

      if (result.error) {
        // Nothing changed: the current card keeps renewing the subscription.
        throw new Error(i18n.card_not_approved);
      }

      return String(result.setupIntent?.id || '');
    }

    // Replaces the card that renews the plan (and pays a renewal that is overdue) with the
    // card in the card boxes, or with the phone wallet's (walletPaymentMethod).
    async function replaceCard(walletPaymentMethod) {
      setButtonBusy(updateCardBtn, true, i18n.updating_card, updateCardBtnDefaultText);
      setMessage(paymentMessageBox, '', '');

      try {
        if (!walletPaymentMethod && !cardComplete) {
          throw new Error(i18n.enter_new_card_first);
        }

        const setupIntent = await confirmCardWithBank(walletPaymentMethod);
        const response = await post('{{ route('billing.payment-method') }}', { setup_intent: setupIntent });

        if (!response.ok || response.data?.ok === false) {
          throw new Error(response.data?.message || i18n.card_update_failed);
        }

        setMessage(paymentMessageBox, 'ok', response.data?.message || i18n.card_updated_successfully);
        setTimeout(() => window.location.reload(), 2200);
      } catch (error) {
        setMessage(paymentMessageBox, 'error', normalizeStripeMessage(error?.message, i18n.card_update_failed));
      } finally {
        setButtonBusy(updateCardBtn, false, '', updateCardBtnDefaultText);
      }
    }

    updateCardBtn?.addEventListener('click', () => replaceCard(null));

    // Apple Pay or Google Pay: nothing is charged in its sheet; its card then goes through the
    // same steps as a typed one.
    const cardWallet = stripe && window.ListenWalletButton
      ? window.ListenWalletButton(stripe, 'card-wallet', {
          mode: 'setup',
          billingDetails: { name: userName || undefined, email: userEmail || undefined },
          onConfirm: async function(paymentMethod, walletError) {
            if (walletError) {
              setMessage(paymentMessageBox, 'error', normalizeStripeMessage(walletError.message, i18n.card_update_failed));
              return;
            }
            if (!paymentMethod || updateCardBtn?.disabled) return;
            await replaceCard(paymentMethod);
          },
        })
      : null;
    cardWallet?.show(true);

    // The cancel dialog: what happens and, if they want to say, why. "Keep my plan", Escape or a
    // click outside closes it with nothing changed.
    const cancelDialog = document.getElementById('cancelDialog');
    const cancelForm = document.getElementById('cancelForm');
    const cancelConfirmBtn = document.getElementById('cancelConfirmBtn');
    let cancelCloseTimer = null;
    const finishClose = () => {
      cancelCloseTimer = null;
      cancelDialog.classList.remove('is-closing');
      if (cancelDialog.open) cancelDialog.close();
    };
    const closeCancelDialog = () => {
      if (!cancelDialog?.open || cancelCloseTimer) return;
      if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) { finishClose(); return; }
      cancelDialog.classList.add('is-closing');
      cancelCloseTimer = setTimeout(finishClose, 190);
    };
    // The dialog's steps: the offer to stay (when there is one), then the reason. One leaves and
    // the other comes in from the side the member is going to, while the dialog's height follows.
    const cancelSteps = document.getElementById('cancelSteps');
    const cancelOfferStep = cancelSteps?.querySelector('[data-cx-step="offer"]');
    const cancelOfferAccept = document.getElementById('cancelOfferAccept');
    const cancelOfferErrorWrap = document.getElementById('cancelOfferErrorWrap');
    const cancelOfferError = document.getElementById('cancelOfferError');
    let cancelStepTimer = null;
    const showCancelStep = (name, animate = true) => {
      const steps = Array.from(cancelSteps?.querySelectorAll('.cx-step') || []);
      const to = steps.find((step) => step.dataset.cxStep === name);
      const from = steps.find((step) => !step.hidden && step !== to);
      if (!to) return;
      const title = to.querySelector('.cx-title');
      const arrive = () => {
        if (title?.id) cancelDialog.setAttribute('aria-labelledby', title.id);
        if (animate) title?.focus({ preventScroll: true });
      };
      if (cancelStepTimer) { clearTimeout(cancelStepTimer); cancelStepTimer = null; }
      const settle = () => {
        steps.forEach((step) => { step.hidden = step !== to; step.classList.remove('is-leaving', 'is-entering'); });
        cancelSteps.style.height = '';
        cancelSteps.style.overflow = '';
      };
      if (!from || !animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        settle();
        arrive();
        return;
      }
      const forward = name !== 'offer';
      const rtl = document.documentElement.dir === 'rtl';
      cancelSteps.style.setProperty('--cx-way', String((forward ? 1 : -1) * (rtl ? -1 : 1)));
      cancelSteps.style.height = cancelSteps.offsetHeight + 'px';
      cancelSteps.style.overflow = 'hidden';
      from.classList.add('is-leaving');
      cancelStepTimer = setTimeout(() => {
        from.hidden = true;
        from.classList.remove('is-leaving');
        to.classList.add('is-entering');
        to.hidden = false;
        cancelSteps.style.height = to.offsetHeight + 'px';
        void to.offsetWidth;
        to.classList.remove('is-entering');
        arrive();
        cancelStepTimer = setTimeout(() => { cancelStepTimer = null; settle(); }, 300);
      }, 160);
    };
    const showOfferError = (text) => {
      if (!cancelOfferErrorWrap || !cancelOfferError) return;
      cancelOfferErrorWrap.classList.toggle('is-open', Boolean(text));
      // Written a frame later, so a screen reader reads it out each time.
      if (text) { cancelOfferError.textContent = ''; requestAnimationFrame(() => { cancelOfferError.textContent = text; }); }
    };

    let cancelOfferNoted = false;
    const openCancelDialog = () => {
      // Opened again while it was still closing: finish that first, so the old timer cannot shut the new one.
      if (cancelCloseTimer) { clearTimeout(cancelCloseTimer); finishClose(); }
      // Always from its first step.
      showCancelStep(cancelOfferStep ? 'offer' : 'reason', false);
      showOfferError('');
      if (typeof cancelDialog.showModal === 'function') cancelDialog.showModal();
      else cancelDialog.setAttribute('open', '');
      // The offer was seen: noted once (Billing → Cancel offers).
      if (cancelOfferStep && !cancelOfferNoted) {
        cancelOfferNoted = true;
        post('{{ route('billing.cancel-offer.shown') }}').catch(() => {});
      }
    };

    document.getElementById('cancelOfferDecline')?.addEventListener('click', () => { showOfferError(''); showCancelStep('reason'); });
    document.getElementById('cancelBackBtn')?.addEventListener('click', () => showCancelStep('offer'));

    // "Keep my plan with 30% off": the next renewal is lowered; nothing is charged or cancelled.
    // One request per press. If it cannot be done, the member is told and can still cancel.
    let offerInFlight = false;
    let offerTaken = false;
    document.getElementById('cancelOfferDoneBtn')?.addEventListener('click', () => closeCancelDialog());
    cancelDialog?.addEventListener('close', () => { if (offerTaken) window.location.reload(); });
    cancelOfferAccept?.addEventListener('click', async () => {
      if (offerInFlight) return;
      offerInFlight = true;
      const acceptText = cancelOfferAccept.textContent.trim();
      setButtonBusy(cancelOfferAccept, true, cancelOfferAccept.dataset.busy || i18n.cancel_offer_saving, acceptText);
      showOfferError('');
      try {
        const response = await post(cancelOfferAccept.dataset.url);
        // An unpaid renewal declined again: nothing was charged. Its payment page, at the lower
        // amount, takes another card; pressing the button again only tries the card once more.
        const payLink = document.getElementById('cancelOfferPayLink');
        if (response.data?.declined && payLink && response.data?.pay_url) {
          payLink.href = response.data.pay_url;
          payLink.hidden = false;
          cancelOfferAccept.classList.remove('btn-primary');
          cancelOfferAccept.classList.add('cx-quiet');
        }
        if (!response.ok || response.data?.ok === false) {
          throw new Error(response.data?.message || i18n.cancel_offer_failed);
        }
        // Said in the dialog; closing it, by any way, reloads so the next charge shows its lower price.
        offerTaken = true;
        const doneText = document.getElementById('cancelOfferDoneText');
        if (doneText) doneText.textContent = response.data?.message || '';
        showCancelStep('done');
      } catch (error) {
        setButtonBusy(cancelOfferAccept, false, '', acceptText);
        showOfferError(error?.message || i18n.cancel_offer_failed);
        offerInFlight = false;
      }
    });

    cancelForm?.addEventListener('submit', (event) => { event.preventDefault(); closeCancelDialog(); });
    cancelDialog?.addEventListener('cancel', (event) => { event.preventDefault(); closeCancelDialog(); });
    cancelDialog?.addEventListener('click', (event) => { if (event.target === cancelDialog) closeCancelDialog(); });

    const cancelReasons = cancelForm?.querySelector('.cx-reasons');
    const cancelReasonError = document.getElementById('cancelReasonError');
    const showReasonMissing = (missing) => {
      cancelReasons?.classList.toggle('is-missing', missing);
      // The words stay while the space eases shut (taking them out at once would snap it closed);
      // they are written again each time it opens, so a screen reader reads them out again.
      if (missing && cancelReasonError) {
        cancelReasonError.textContent = '';
        requestAnimationFrame(() => { cancelReasonError.textContent = cancelReasonError.dataset.text; });
      }
      if (missing && cancelReasons) {
        // The nudge plays again on each press.
        cancelReasons.classList.remove('is-nudged');
        void cancelReasons.offsetWidth;
        cancelReasons.classList.add('is-nudged');
      }
    };
    cancelReasons?.addEventListener('animationend', () => cancelReasons.classList.remove('is-nudged'));
    cancelForm?.addEventListener('change', (event) => { if (event.target?.name === 'reason') showReasonMissing(false); });
    // The note asks what the reason calls for: which dialect, or what happened.
    const cancelNoteLabel = document.getElementById('cancelNoteLabel');
    cancelForm?.addEventListener('change', (event) => {
      if (event.target?.name !== 'reason' || !cancelNoteLabel) return;
      cancelNoteLabel.textContent = cancelNoteLabel.dataset[event.target.value] || cancelNoteLabel.dataset.default;
    });

    cancelBtn?.addEventListener('click', () => {
      if (!cancelDialog) return;
      showReasonMissing(false);
      openCancelDialog();
    });

    // One cancellation per press: a second click while it is on its way (or while the dialog is
    // still closing) does nothing. An error lets them try again.
    let cancelInFlight = false;
    cancelConfirmBtn?.addEventListener('click', () => {
      if (cancelInFlight) return;
      const data = new FormData(cancelForm);
      const reason = data.get('reason');
      // A reason is required: say so, and take them to the first choice.
      if (!reason) {
        showReasonMissing(true);
        cancelForm.querySelector('input[name="reason"]')?.focus();
        return;
      }
      const answer = { reason, note: String(data.get('note') || '').trim() || null };
      cancelInFlight = true;
      cancelConfirmBtn.disabled = true;
      closeCancelDialog();
      cancelSubscription(answer);
    });

    async function cancelSubscription(answer) {
      setButtonBusy(cancelBtn, true, i18n.canceling, cancelBtnDefaultText);
      setMessage(subscriptionMessageBox, '', '');

      try {
        const response = await post('{{ route('billing.cancel') }}', answer);
        if (!response.ok || response.data?.ok === false) {
          throw new Error(response.data?.message || i18n.cancellation_failed);
        }

        setMessage(subscriptionMessageBox, 'ok', response.data?.message || i18n.subscription_canceled_success);

        // Ended now (a renewal never paid), or set to end with the period paid for.
        const ended = Boolean(response.data?.ended);
        subscriptionStatusBadge?.classList.remove('active', 'canceled', 'pending');
        subscriptionStatusBadge?.classList.add(ended ? 'canceled' : 'pending');
        if (subscriptionStatusBadge) {
          subscriptionStatusBadge.textContent = ended ? i18n.status_canceled : i18n.cancellation_scheduled;
        }

        renewsOnRow?.remove();
        cancelBtn?.remove();
        // Reload so "Access ends on" and the Resume button appear.
        setTimeout(() => window.location.reload(), 1500);
      } catch (error) {
        setMessage(subscriptionMessageBox, 'error', normalizeStripeMessage(error?.message, i18n.cancellation_failed));
        cancelInFlight = false;
        if (cancelConfirmBtn) cancelConfirmBtn.disabled = false;
      } finally {
        setButtonBusy(cancelBtn, false, '', cancelBtnDefaultText);
      }
    }

    // "Keep my plan": the lower plan waiting for the renewal is called off.
    const keepPlanBtn = document.getElementById('keepPlanBtn');
    keepPlanBtn?.addEventListener('click', async () => {
      const prompt = keepPlanBtn.getAttribute('data-confirm');
      if (prompt && !window.confirm(prompt)) return;
      const keepDefaultText = keepPlanBtn.textContent.trim();
      setButtonBusy(keepPlanBtn, true, keepDefaultText, keepDefaultText);
      setMessage(subscriptionMessageBox, '', '');

      try {
        const response = await post('{{ route('billing.plan-change.keep') }}');
        if (!response.ok || response.data?.ok === false) {
          throw new Error(response.data?.message || i18n.keep_failed);
        }

        setMessage(subscriptionMessageBox, 'ok', response.data?.message || '');
        setTimeout(() => window.location.reload(), 1500);
      } catch (error) {
        setMessage(subscriptionMessageBox, 'error', error?.message || i18n.keep_failed);
        setButtonBusy(keepPlanBtn, false, '', keepDefaultText);
      }
    });

    resumeBtn?.addEventListener('click', async () => {
      const resumeBtnDefaultText = resumeBtn.textContent.trim();
      setButtonBusy(resumeBtn, true, i18n.resuming, resumeBtnDefaultText);
      setMessage(subscriptionMessageBox, '', '');

      try {
        const response = await post('{{ route('billing.resume') }}');
        if (!response.ok || response.data?.ok === false) {
          throw new Error(response.data?.message || i18n.resume_failed);
        }

        setMessage(subscriptionMessageBox, 'ok', response.data?.message || i18n.subscription_resumed);
        setTimeout(() => window.location.reload(), 1500);
      } catch (error) {
        setMessage(subscriptionMessageBox, 'error', error?.message || i18n.resume_failed);
      } finally {
        setButtonBusy(resumeBtn, false, '', resumeBtnDefaultText);
      }
    });
  </script>
</body>
</html>

