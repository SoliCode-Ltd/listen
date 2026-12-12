{{-- The page a "Pay now" link from Listen's own agents opens (App\Http\Controllers\PayLinkController):
     the plan at today's price, an email or the phone's wallet, a card, then the account.
     Its own small shell, on purpose: the address holds the link's token, so the page loads no
     script from anywhere but Stripe (no analytics, pixel, custom head code, visit recordings or
     landed beacon), shows no header, footer or contact widget, and names no other company in
     its own words. The wallet buttons are Stripe's, with their own marks.
     States: missing, pay, success, pending, unclaimed, used, expired, locked, unavailable. --}}
@php
  $locale = $locale ?? (app()->getLocale() === 'ar' ? 'ar' : 'en');
  $isolate = fn (string $text): string => "\u{2066}".$text."\u{2069}";
  $final = [
      'missing' => ['title' => __('pay_link.missing_title'), 'body' => __('pay_link.unavailable_body'), 'button' => __('pay_link.see_plans'), 'href' => route('pricing')],
      'expired' => ['title' => __('pay_link.expired_title'), 'body' => __('pay_link.expired_body'), 'button' => __('pay_link.see_plans'), 'href' => route('pricing')],
      'locked' => ['title' => __('pay_link.locked_title'), 'body' => __('pay_link.locked_body'), 'button' => __('pay_link.see_plans'), 'href' => route('pricing')],
      'unavailable' => ['title' => __('pay_link.unavailable_title'), 'body' => __('pay_link.unavailable_body'), 'button' => __('pay_link.see_plans'), 'href' => route('pricing')],
      'used' => ['title' => __('pay_link.used_title'), 'body' => __('pay_link.used_body'), 'button' => __('pay_link.sign_in'), 'href' => route('login')],
      'unclaimed' => ['title' => __('pay_link.unclaimed_title'), 'body' => __('pay_link.unclaimed_body'), 'button' => __('pay_link.contact'), 'href' => route('contact')],
  ][$state] ?? null;
  $paying = in_array($state, ['pay', 'success', 'pending'], true);
  $accountEmail = is_array($account ?? null) ? (string) ($account['email'] ?? '') : '';
@endphp
<!doctype html>
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}" data-theme="{{ \App\Support\SeoHelper::defaultTheme() }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ $title }}</title>
  <meta name="robots" content="noindex,nofollow,noarchive,nosnippet">
  <meta name="referrer" content="strict-origin">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  {!! \App\Support\SeoHelper::faviconMetaTags() !!}
  <script>
    // The visitor's theme before the page paints, and the top bar's theme switch: here, so it
    // works in every state (the final ones load no other script). The same keys as the site.
    (function () {
      var root = document.documentElement;
      try {
        var saved = window.localStorage.getItem('listen_theme');
        if (saved === 'light' || saved === 'dark') root.setAttribute('data-theme', saved);
      } catch (e) {}
      document.addEventListener('DOMContentLoaded', function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-theme-toggle]'), function (button) {
          button.addEventListener('click', function (event) {
            event.preventDefault();
            var next = (root.getAttribute('data-theme') || 'dark') === 'dark' ? 'light' : 'dark';
            root.setAttribute('data-theme', next);
            try { window.localStorage.setItem('listen_theme', next); } catch (e) {}
          });
        });
      });
    })();
  </script>
  @include('components.site-fonts')
  @include('components.styles')
  @php($authCssFile = public_path('css/auth.css'))
  <link rel="stylesheet" href="{{ asset('css/auth.css') }}?v={{ is_file($authCssFile) ? filemtime($authCssFile) : '1' }}">
  @if($state === 'pay')<script src="https://js.stripe.com/v3/"></script>@endif
  <style>
    /* One column, phone first: it opens in a chat app's own browser as often as anywhere. */
    html body.pay-body main.pay-main {
      flex: 1;
      width: min(440px, 100%);
      margin: 0 auto;
      padding: 32px 0 24px;
      display: grid;
      align-content: start;
      gap: 18px;
    }
    .pay-body .pay-box {
      padding: 20px;
      border: 1px solid var(--line);
      border-radius: var(--card-radius, 20px);
      background: var(--surface);
      box-shadow: var(--card-shadow, none);
    }
    .pay-body .pay-plan-name { margin: 0; color: var(--muted); font-size: 15px; font-weight: 600; }
    .pay-body .pay-price { margin: 6px 0 0; color: var(--text); font-size: 32px; font-weight: 700; line-height: 1.2; }
    .pay-body .pay-price .pay-per { font-size: 16px; font-weight: 500; color: var(--muted); }
    .pay-body .pay-price .pay-was { font-size: 16px; font-weight: 500; color: var(--muted); white-space: nowrap; }
    .pay-body .pay-note { margin: 8px 0 0; color: var(--muted); font-size: 14px; line-height: 1.6; }
    .pay-body .pay-offer { margin: 10px 0 0; color: var(--accent-text, var(--a)); font-size: 14px; font-weight: 600; line-height: 1.6; }
    .pay-body .pay-step { display: grid; gap: 10px; }
    .pay-body .pay-step[hidden], .pay-body .pay-section[hidden], .pay-body [hidden] { display: none !important; }
    .pay-body .pay-label { color: var(--text); font-size: 14px; font-weight: 600; }
    .pay-body .pay-input {
      width: 100%;
      min-height: 48px;
      padding: 0 14px;
      border: 1px solid var(--line-strong, var(--line));
      border-radius: 12px;
      background: var(--surface);
      color: var(--text);
      font: inherit;
      /* 16px: an iPhone does not zoom into the box when it is tapped. */
      font-size: 16px;
    }
    .pay-body .pay-input:focus { outline: none; border-color: var(--a); box-shadow: 0 0 0 3px color-mix(in oklab, var(--a) 25%, transparent); }
    .pay-body .pay-hint { margin: 0; color: var(--muted); font-size: 13px; line-height: 1.6; }
    .pay-body .pay-field-error { margin: 0; color: var(--danger); font-size: 14px; line-height: 1.5; }
    .pay-body .pay-field-error:empty { display: none; }
    .pay-body .pay-btn {
      display: flex;
      align-items: center;
      justify-content: center;
      width: 100%;
      min-height: 48px;
      padding: 0 18px;
      border: 0;
      border-radius: var(--btn-radius, 999px);
      background: var(--a);
      color: #fff;
      font: inherit;
      font-size: 16px;
      font-weight: 600;
      text-decoration: none;
      cursor: pointer;
      transition: background-color .15s ease;
    }
    .pay-body .pay-btn:hover { background: var(--brand-hover, var(--a)); }
    .pay-body .pay-btn:disabled { opacity: .6; cursor: wait; }
    .pay-body .pay-btn.is-quiet { background: transparent; color: var(--text); border: 1px solid var(--line-strong, var(--line)); }
    .pay-body .pay-btn.is-quiet:hover { background: color-mix(in oklab, var(--text) 6%, transparent); }
    .pay-body .pay-link-btn {
      min-height: 44px;
      padding: 0 4px;
      border: 0;
      background: none;
      color: var(--accent-text, var(--a));
      font: inherit;
      font-size: 15px;
      font-weight: 600;
      cursor: pointer;
    }
    .pay-body .pay-email-done { display: flex; align-items: center; justify-content: space-between; gap: 12px; min-height: 48px; }
    .pay-body .pay-email-done bdi { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--text); font-weight: 600; }
    .pay-body .pay-message { margin: 0; padding: 12px 14px; border-radius: 12px; font-size: 14px; line-height: 1.6;
      background: color-mix(in oklab, var(--danger) 10%, transparent); color: var(--danger); }
    .pay-body .pay-message:empty { display: none; }
    .pay-body .pay-message.is-info { background: color-mix(in oklab, var(--a) 10%, transparent); color: var(--text); }
    .pay-body .pay-existing h2, .pay-body .pay-final h1, .pay-body .pay-done h1 { margin: 0; color: var(--text); font-size: 22px; line-height: 1.35; }
    .pay-body .pay-existing p, .pay-body .pay-final p, .pay-body .pay-done p { margin: 0; color: var(--muted); font-size: 15px; line-height: 1.6; }
    .pay-body .pay-existing, .pay-body .pay-final, .pay-body .pay-done { display: grid; gap: 14px; }
    .pay-body .pay-secure { margin: 0; color: var(--muted); font-size: 12.5px; line-height: 1.6; text-align: center; }
    .pay-body .pay-egypt { margin: 0; text-align: center; font-size: 14px; line-height: 1.9; }
    /* The underline sits clear of the letters' tails (p, y), thin, and skips them where they cross. */
    .pay-body .pay-egypt a { color: var(--accent-text, var(--a)); font-weight: 600; text-decoration: underline;
      text-decoration-thickness: 1px; text-underline-offset: 3px; text-decoration-skip-ink: auto; }
    .pay-body .pay-check { width: 48px; height: 48px; border-radius: 50%; display: grid; place-items: center;
      background: color-mix(in oklab, var(--ok) 16%, transparent); color: var(--ok); }
    .pay-body .pay-check svg { width: 24px; height: 24px; stroke: currentColor; fill: none; stroke-width: 2.5; }
    .pay-body .pay-account { display: grid; gap: 6px; padding: 14px 16px; border: 1px solid var(--line); border-radius: 12px; }
    .pay-body .pay-account-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    .pay-body .pay-account-label { color: var(--muted); font-size: 13px; }
    .pay-body .pay-account bdi { color: var(--text); font-weight: 600; overflow-wrap: anywhere; }
    /* The address in a cell of the page's own direction: under its label on the right in Arabic,
       its own characters still left to right (the bdi inside). */
    .pay-body .pay-account-email { margin: 0; min-width: 0; text-align: start; }
    /* The email typed, under the title of "This email already has an account", the same way. */
    .pay-body .pay-existing .pay-existing-email { text-align: start; color: var(--text); font-weight: 600; overflow-wrap: anywhere; }
    .pay-body .pay-change-form { display: grid; gap: 10px; }
    .pay-body .pay-change-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .pay-body .pay-spinner { width: 36px; height: 36px; border-radius: 50%; border: 3px solid var(--line); border-top-color: var(--a);
      animation: pay-spin 1s linear infinite; }
    @keyframes pay-spin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .pay-body .pay-spinner { animation-duration: 3s; } }
    .pay-body .auth-legal { width: 100%; line-height: 1.9; }
    /* Links' underlines sit clear of the letters: below the tails of p and y, and of the Arabic
       letters' dots and tails (a little lower in Arabic), thin, and skipping them where they cross. */
    .pay-body .auth-legal a, .pay-body .pay-egypt a { text-decoration: underline; text-decoration-thickness: 1px;
      text-underline-offset: 3px; text-decoration-skip-ink: auto; }
    html[dir="rtl"] .pay-body .auth-legal a, html[dir="rtl"] .pay-body .pay-egypt a { text-underline-offset: 4px; }
    @media (max-width: 480px) {
      html body.pay-body main.pay-main { padding-top: 20px; }
      .pay-body .pay-box { padding: 16px; }
      .pay-body .pay-price { font-size: 28px; }
    }
  </style>
</head>
<body class="auth-split-body pay-body">
  <div class="auth-pane">
  @include('components.auth.topbar')
  <main class="pay-main" data-state="{{ $state }}">
    @if($final !== null)
      <section class="pay-final pay-box">
        <h1>{{ $final['title'] }}</h1>
        <p>{{ $final['body'] }}</p>
        <a class="pay-btn" href="{{ $final['href'] }}">{{ $final['button'] }}</a>
      </section>
    @endif

    @if($state === 'pay')
      @php($q = \App\Http\Controllers\PayLinkController::quoteForPage($quote))
      <section class="pay-box pay-section" id="pay-form">
        <p class="pay-plan-name">{{ __('pay_link.plan_'.$cycle, ['plan' => $planName]) }}</p>
        <p class="pay-price"><bdi dir="ltr" id="pay-amount">{{ $q['amount_formatted'] }}</bdi> <span class="pay-per">{{ __($cycle === 'yearly' ? 'pay_link.price_year' : 'pay_link.price_month') }}</span> <s class="pay-was" id="pay-was" @if($q['original_formatted'] === null) hidden @endif><bdi dir="ltr">{{ $q['original_formatted'] }}</bdi></s></p>
        <p class="pay-offer" id="pay-offer" @if($q['offer'] === null) hidden @endif>{{ $q['offer'] }}</p>
        <p class="pay-note">{{ __($cycle === 'yearly' ? 'pay_link.renews_yearly' : 'pay_link.renews_monthly') }}</p>
      </section>

      @if($walletCents > 0)
        <x-wallet-button id="wallet" />
      @endif

      <section class="pay-step" id="pay-email-step">
        <label class="pay-label" for="pay-email">{{ __('pay_link.email_label') }}</label>
        <input class="pay-input" type="email" id="pay-email" name="email" inputmode="email" autocomplete="email" dir="ltr" maxlength="255" value="{{ $prefill }}" required>
        <p class="pay-field-error" id="pay-email-error" role="alert"></p>
        <p class="pay-hint">{{ __('pay_link.email_hint') }}</p>
        <button class="pay-btn" type="button" id="pay-continue">{{ __('pay_link.continue') }}</button>
      </section>

      <div class="pay-email-done" id="pay-email-done" hidden>
        <bdi dir="ltr" id="pay-email-shown"></bdi>
        <button class="pay-link-btn" type="button" id="pay-email-change">{{ __('pay_link.change') }}</button>
      </div>

      <section class="pay-existing pay-box pay-section" id="pay-existing" hidden>
        <h2>{{ __('pay_link.existing_title') }}</h2>
        {{-- The email they typed (filled by the script), so they see which one has the account. --}}
        <p class="pay-existing-email"><bdi dir="ltr" id="pay-existing-shown"></bdi></p>
        <p>{{ __('pay_link.existing_body') }}</p>
        <form method="POST" action="{{ route('billing.pay-link.sign-in', ['token' => $token]) }}">
          @csrf
          <input type="hidden" name="email" id="pay-existing-email" value="">
          <button class="pay-btn" type="submit">{{ __('pay_link.existing_button') }}</button>
        </form>
        <button class="pay-link-btn" type="button" id="pay-other-email">{{ __('pay_link.other_email') }}</button>
      </section>

      <section class="pay-step pay-section" id="pay-card" hidden>
        <x-card-fields id="card" />
        <p class="pay-field-error" id="card-error" role="alert"></p>
        <button class="pay-btn" type="button" id="pay-button">{{ __('pay_link.pay', ['amount' => $isolate($q['amount_formatted'])]) }}</button>
        <button class="pay-btn is-quiet" type="button" id="pay-bank" hidden>{{ __('pay_link.confirm_bank') }}</button>
        <button class="pay-link-btn" type="button" id="pay-another" hidden>{{ __('pay_link.another_card') }}</button>
        <p class="pay-secure">{{ __('pay_link.secure_note') }}</p>
      </section>

      <p class="pay-message" id="pay-message" role="alert" aria-live="polite">@error('email'){{ $message }}@enderror</p>

      @if(is_array($egypt))
        <p class="pay-egypt"><a href="{{ $egypt['url'] }}">{{ $egypt['text'] }}</a></p>
      @endif

      @include('components.auth.legal')
    @endif

    @if($paying)
      {{-- Filled in place when Pay answers, without a reload; drawn by the server when the payer comes back. --}}
      <section class="pay-done pay-box pay-section" id="pay-success" @if($state !== 'success') hidden @endif>
        <div class="pay-check" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12l5 5 9-10"></path></svg></div>
        <h1>{{ __('pay_link.success_title') }}</h1>
        <p>{{ __('pay_link.success_body', ['plan' => $planName]) }}</p>
        <div class="pay-account">
          <div class="pay-account-row">
            <span class="pay-account-label">{{ __('pay_link.your_account') }}</span>
            <button class="pay-link-btn" type="button" id="pay-change-open" @unless($canChange) hidden @endunless>{{ __('pay_link.change') }}</button>
          </div>
          <div class="pay-account-email"><bdi dir="ltr" id="pay-account-email">{{ $state === 'success' ? $accountEmail : '' }}</bdi></div>
          <div class="pay-change-form" id="pay-change-form" hidden>
            <input class="pay-input" type="email" id="pay-change-email" inputmode="email" autocomplete="email" dir="ltr" maxlength="255" aria-label="{{ __('pay_link.email_label') }}">
            <p class="pay-field-error" id="pay-change-error" role="alert"></p>
            <div class="pay-change-actions">
              <button class="pay-btn" type="button" id="pay-change-save">{{ __('pay_link.change_save') }}</button>
              <button class="pay-btn is-quiet" type="button" id="pay-change-cancel">{{ __('pay_link.cancel') }}</button>
            </div>
          </div>
        </div>
        <p id="pay-confirm-sent">{{ $state === 'success' && $accountEmail !== '' ? __('pay_link.confirm_sent', ['email' => $isolate($accountEmail)]) : '' }}</p>
        <p class="pay-message is-info" id="pay-change-message" role="status"></p>
        <p>{{ __('pay_link.next_sign_in') }}</p>
        <a class="pay-btn" href="{{ route('dashboard') }}">{{ __('pay_link.open_studio') }}</a>
      </section>

      <section class="pay-done pay-box pay-section" id="pay-pending" @if($state !== 'pending') hidden @endif>
        <div class="pay-spinner" aria-hidden="true"></div>
        <p id="pay-pending-text" role="status" aria-live="polite">{{ __('pay_link.pending') }}</p>
      </section>
    @endif
  </main>
  </div>
  @if($paying)
    @include('pay-link.script')
  @endif
</body>
</html>
