{{-- The pay link page's own script (pay-link/show), in the states that can still change: pay,
     success and pending. Plain and inline: the page loads nothing but Stripe's script. The
     server decides every outcome; this only carries the payer from one answer to the next.
     No conversion tracking here (no tags, no events): the sale is recorded by the server. --}}
@php
  $payConfig = [
      'state' => $state,
      'routes' => [
          'email' => route('billing.pay-link.email', ['token' => $token]),
          'pay' => route('billing.pay-link.pay', ['token' => $token]),
          'finish' => route('billing.pay-link.finish', ['token' => $token]),
          'change' => route('billing.pay-link.change-email', ['token' => $token]),
      ],
      'stripeKey' => (string) $stripeKey,
      'quote' => $state === 'pay' && is_array($quote) ? \App\Http\Controllers\PayLinkController::quoteForPage($quote) : null,
      'walletCents' => (int) $walletCents,
      'account' => $state === 'success' && is_array($account) ? $account : null,
      'needsSignIn' => (bool) $needsSignIn,
      'i18n' => [
          'pay' => __('pay_link.pay'),
          'paying' => __('pay_link.paying'),
          'bank_check' => __('pay_link.bank_check'),
          'bank_not_done' => __('pay_link.bank_not_done'),
          'pending' => __('pay_link.pending'),
          'pending_long' => __('pay_link.pending_long'),
          'charged_as' => __('pay_link.charged_as'),
          'confirm_sent' => __('pay_link.confirm_sent'),
          'generic' => __('pay_link.errors.generic'),
          'email' => __('pay_link.errors.email'),
          'invalid_card_details' => __('ui.billing.invalid_card_details'),
          'card_form_unavailable' => __('ui.billing.card_form_unavailable'),
          'decline_no_funds' => __('ui.billing.decline_no_funds'),
          'decline_card_details' => __('ui.billing.decline_card_details'),
          'decline_try_again' => __('ui.billing.decline_try_again'),
          'decline_refused' => __('ui.billing.decline_refused'),
      ],
      'declineCodes' => \App\Services\Billing\CardDecline::CODES,
  ];
@endphp
<script>
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var cfg = @json($payConfig);
  var i18n = cfg.i18n;
  var arabic = String(document.documentElement.lang || '').toLowerCase().indexOf('ar') === 0;
  var $ = function (id) { return document.getElementById(id); };
  var isolate = function (text) { return '⁦' + String(text || '') + '⁩'; };
  var fill = function (template, key, value) { return String(template || '').split(':' + key).join(value); };
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

  // One request to the server: {status, data}. A page whose session ran out, or an answer that is
  // not ours, is loaded again, so the payer sees where the link stands now.
  function post(url, body) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(body || {}),
    }).then(function (response) {
      if (response.status === 419) { window.location.reload(); return new Promise(function () {}); }
      return response.json().then(function (data) { return { status: response.status, data: data || {} }; }, function () {
        return { status: response.status, data: {} };
      });
    });
  }

  // The parts of the page shown at each step; the wallet only beside the email and card steps.
  var sections = ['pay-form', 'pay-email-step', 'pay-email-done', 'pay-existing', 'pay-card', 'pay-success', 'pay-pending'];
  var wallet = null;
  function only(ids) {
    sections.forEach(function (id) { var el = $(id); if (el) el.hidden = ids.indexOf(id) < 0; });
    if (wallet) wallet.show(ids.indexOf('pay-form') >= 0 && ids.indexOf('pay-existing') < 0);
    Array.prototype.forEach.call(document.querySelectorAll('.pay-egypt, .auth-legal'), function (el) { el.hidden = ids.indexOf('pay-form') < 0; });
  }
  function message(text, info) {
    var box = $('pay-message');
    if (!box) return;
    box.textContent = String(text || '');
    box.classList.toggle('is-info', Boolean(info));
  }
  function wait(ms) { return new Promise(function (resolve) { window.setTimeout(resolve, ms); }); }

  // ── Success (and its Change form) ──
  var account = cfg.account;
  function showSuccess(data) {
    // Signed in just now: the new session's form token, for Change (a page drawn before has the old one).
    if (data && typeof data.csrf === 'string' && data.csrf) { csrf = data.csrf; var meta = document.querySelector('meta[name="csrf-token"]'); if (meta) meta.setAttribute('content', csrf); }
    account = data.account || account || {};
    var email = String(account.email || '');
    if ($('pay-account-email')) $('pay-account-email').textContent = email;
    if ($('pay-confirm-sent')) $('pay-confirm-sent').textContent = email ? fill(i18n.confirm_sent, 'email', isolate(email)) : '';
    if ($('pay-change-open') && typeof data.can_change === 'boolean') $('pay-change-open').hidden = !data.can_change;
    message('');
    only(['pay-success']);
    var heading = document.querySelector('#pay-success h1');
    if (heading) { heading.setAttribute('tabindex', '-1'); heading.focus(); }
  }
  (function wireChange() {
    var open = $('pay-change-open'), form = $('pay-change-form'), input = $('pay-change-email');
    var save = $('pay-change-save'), cancel = $('pay-change-cancel'), error = $('pay-change-error'), done = $('pay-change-message');
    if (!open || !form || !input || !save) return;
    open.addEventListener('click', function () {
      form.hidden = false; open.hidden = true; error.textContent = ''; input.value = ''; input.focus();
    });
    cancel.addEventListener('click', function () { form.hidden = true; open.hidden = false; error.textContent = ''; });
    var busy = false;
    save.addEventListener('click', function () {
      var email = String(input.value || '').trim();
      if (busy) return;
      if (!email) { error.textContent = i18n.email; input.focus(); return; }
      busy = true; save.disabled = true; error.textContent = '';
      post(cfg.routes.change, { email: email }).then(function (r) {
        if (r.status === 200 && r.data.ok) {
          account = r.data.account || { email: email };
          $('pay-account-email').textContent = String(account.email || email);
          $('pay-confirm-sent').textContent = fill(i18n.confirm_sent, 'email', isolate(account.email || email));
          if (done) done.textContent = String(r.data.message || '');
          form.hidden = true; open.hidden = false;
          return;
        }
        if (r.status === 403) { form.hidden = true; open.hidden = true; error.textContent = ''; if (done) done.textContent = String(r.data.message || ''); return; }
        error.textContent = String(r.data.message || i18n.generic);
      }).catch(function () { error.textContent = i18n.generic; }).then(function () { busy = false; save.disabled = false; });
    });
  })();

  // ── Waiting for the server to finish (after the bank's check, or while the payment goes through) ──
  var bankButton = $('pay-bank');
  var lastSecret = '';
  var lastMethod = '';
  function finishLoop() {
    var started = Date.now();
    var tries = 0;
    // Opened in the pending state, the page has no card to offer (the payment was taken): it only waits.
    var canPay = Boolean($('pay-form'));
    var sawPending = !canPay;
    var step = function () {
      return post(cfg.routes.finish, {}).then(function (r) {
        tries += 1;
        var d = r.data || {};
        if (r.status === 200 && d.state === 'success') { showSuccess(d); return; }
        if (r.status === 200 && d.state === 'unclaimed') { window.location.reload(); return; }
        if (r.status === 202) {
          sawPending = true;
          if ($('pay-pending-text')) $('pay-pending-text').textContent = i18n.pending;
          only(['pay-pending']);
        } else if (!canPay && r.status !== 403 && r.status !== 404 && r.status !== 410) {
          // Any other answer here is a moment's wait, never a card form this state does not have.
        } else if (r.status === 402 && d.requires_action) {
          // The bank's check was left open: nothing was charged. A tap opens it again, never a loop.
          lastSecret = String(d.client_secret || lastSecret);
          busyPay(false);
          only(['pay-form', 'pay-email-done', 'pay-card']);
          message(d.message || i18n.bank_not_done);
          if (bankButton) bankButton.hidden = !lastSecret;
          return;
        } else if (r.status === 422 && d.state === 'declined') {
          declined(d); return;
        } else if (r.status === 409 && d.state === 'not_paid') {
          busyPay(false);
          only(['pay-form', 'pay-email-done', 'pay-card']);
          message('');
          return;
        } else if (r.status === 403 || r.status === 404 || r.status === 410) {
          window.location.reload(); return;
        } else if (r.status !== 429 && r.status < 500) {
          busyPay(false);
          message(d.message || i18n.generic);
          return;
        }
        var elapsed = Date.now() - started;
        if (elapsed >= 120000) {
          if (sawPending && $('pay-pending-text')) $('pay-pending-text').textContent = i18n.pending_long;
          if (!sawPending) { busyPay(false); message(i18n.generic); }
          return;
        }
        return wait(tries < 5 ? 2000 : 5000).then(step);
      }).catch(function () {
        if (Date.now() - started >= 120000) {
          if (sawPending && $('pay-pending-text')) $('pay-pending-text').textContent = i18n.pending_long;
          return;
        }
        return wait(5000).then(step);
      });
    };
    return step();
  }

  // On load: a payment still going through, or the payer back for their one sign-in.
  if (cfg.state === 'pending') { finishLoop(); return; }
  if (cfg.state === 'success') {
    if (cfg.needsSignIn) {
      post(cfg.routes.finish, {}).then(function (r) {
        if (r.status === 200 && r.data.state === 'success') showSuccess(r.data);
        else if (r.status === 403 || r.status === 410) window.location.reload();
      }).catch(function () {});
    }
    return;
  }
  if (cfg.state !== 'pay') return;

  // ── Paying ──
  var quote = cfg.quote || {};
  var emailInput = $('pay-email');
  var emailError = $('pay-email-error');
  var continueButton = $('pay-continue');
  var payButton = $('pay-button');
  var cardError = $('card-error');
  var lockedEmail = '';
  var inFlight = false;

  var stripe = null;
  try { stripe = cfg.stripeKey && typeof window.Stripe === 'function' ? window.Stripe(cfg.stripeKey) : null; } catch (e) { stripe = null; }

  var LIGHT_CARD_STYLE = {
    base: { color: '#13213d', iconColor: '#2e4f8f', fontSize: '16px', '::placeholder': { color: '#7a8da8' } },
    invalid: { color: '#c1244f', iconColor: '#c1244f' },
  };
  var DARK_CARD_STYLE = {
    base: { color: '#f5f7ff', iconColor: '#9fb0d4', fontSize: '16px', '::placeholder': { color: '#8f9bbb' } },
    invalid: { color: '#ff7a9a', iconColor: '#ff7a9a' },
  };
  function resolveCardStyle() {
    return document.documentElement.getAttribute('data-theme') === 'light' ? LIGHT_CARD_STYLE : DARK_CARD_STYLE;
  }
  // Stripe's own words on an English page; ours on an Arabic one.
  function cardMessage(stripeError) {
    var raw = String((stripeError && stripeError.message) || '').trim();
    if (stripeError && stripeError.type === 'card_error') return declineMessage(declineKind(stripeError));
    return raw && !arabic ? raw : i18n.invalid_card_details;
  }
  function declineKind(stripeError) {
    return cfg.declineCodes[String((stripeError && stripeError.decline_code) || '').toLowerCase()]
      || cfg.declineCodes[String((stripeError && stripeError.code) || '').toLowerCase()]
      || 'refused';
  }
  function declineMessage(kind) { return i18n['decline_' + kind] || i18n.decline_refused; }

  // The wallet first, so its frames start loading before the card boxes'.
  wallet = stripe && cfg.walletCents > 0 && typeof window.ListenWalletButton === 'function'
    ? window.ListenWalletButton(stripe, 'wallet', {
        mode: 'subscription',
        amount: cfg.walletCents,
        emailRequired: true,
        // The email typed and checked first wins; otherwise the wallet's own.
        billingDetails: function (w) { return { email: lockedEmail || w.email || undefined, name: w.name || undefined }; },
        onConfirm: function (paymentMethod, error, details) {
          if (error) { message(error.type === 'card_error' ? declineMessage(declineKind(error)) : i18n.generic); return; }
          if (!paymentMethod || inFlight) return;
          var email = lockedEmail || String((details && details.email) || '').trim();
          if (!email) { message(i18n.email); return; }
          payWith(paymentMethod, email, (details && details.name) || null, true);
        },
      })
    : null;
  if (wallet) wallet.show(true);

  var elements = stripe ? window.ListenCardElements(stripe) : null;
  var cardForm = elements ? window.ListenCardFields(elements, 'card', resolveCardStyle(), function (state) {
    if (cardError) cardError.textContent = state.error ? cardMessage(state.error) : '';
  }) : null;
  if (!cardForm && cardError) cardError.textContent = i18n.card_form_unavailable;
  if (cardForm && 'MutationObserver' in window) {
    var currentTheme = document.documentElement.getAttribute('data-theme') || 'dark';
    new MutationObserver(function () {
      var next = document.documentElement.getAttribute('data-theme') || 'dark';
      if (next === currentTheme) return;
      currentTheme = next;
      cardForm.update({ style: resolveCardStyle() });
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
  }

  function payLabel() { return fill(i18n.pay, 'amount', isolate(quote.amount_formatted)); }
  function busyPay(on, text) {
    inFlight = Boolean(on);
    if (payButton) { payButton.disabled = inFlight; payButton.textContent = inFlight ? (text || i18n.paying) : payLabel(); }
    if (continueButton) continueButton.disabled = inFlight;
    if (bankButton && inFlight) bankButton.hidden = true;
  }

  // ── The email step ──
  function lockEmail(email) {
    lockedEmail = email;
    $('pay-email-shown').textContent = email;
    only(['pay-form', 'pay-email-done', 'pay-card']);
    if (cardForm) cardForm.focus();
  }
  function showExisting(email) {
    $('pay-existing-email').value = email;
    if ($('pay-existing-shown')) $('pay-existing-shown').textContent = email;
    message('');
    only(['pay-form', 'pay-existing']);
  }
  function openEmailStep() {
    lockedEmail = '';
    message('');
    if (bankButton) bankButton.hidden = true;
    only(['pay-form', 'pay-email-step']);
    if (emailInput) emailInput.focus();
  }
  var checking = null;
  function checkEmail() {
    if (checking) return checking;
    var email = String((emailInput && emailInput.value) || '').trim();
    emailError.textContent = '';
    message('');
    if (!email || (emailInput && emailInput.validity && emailInput.validity.typeMismatch)) {
      emailError.textContent = i18n.email;
      if (emailInput) emailInput.focus();
      return Promise.resolve(false);
    }
    continueButton.disabled = true;
    checking = post(cfg.routes.email, { email: email }).then(function (r) {
      var d = r.data || {};
      if (r.status === 200 && d.state === 'new') { lockEmail(email); return true; }
      if (r.status === 200 && d.state === 'existing') { showExisting(email); return false; }
      if (r.status === 409 && d.redirect) { window.location.href = d.redirect; return false; }
      if (r.status === 422) { emailError.textContent = String(d.message || i18n.email); if (emailInput) emailInput.focus(); return false; }
      if (r.status === 410 || r.status === 404) { window.location.reload(); return false; }
      message(d.message || i18n.generic);
      return false;
    }).catch(function () { message(i18n.generic); return false; }).then(function (ok) {
      checking = null;
      continueButton.disabled = false;
      return ok;
    });
    return checking;
  }
  continueButton.addEventListener('click', checkEmail);
  emailInput.addEventListener('keydown', function (event) {
    if (event.key === 'Enter') { event.preventDefault(); checkEmail(); }
  });
  $('pay-email-change').addEventListener('click', openEmailStep);
  $('pay-other-email').addEventListener('click', function () {
    if (emailInput) emailInput.value = '';
    openEmailStep();
  });

  // ── Paying by card ──
  payButton.addEventListener('click', function () {
    if (inFlight) return;
    if (!lockedEmail) { checkEmail(); return; }
    if (!stripe || !cardForm) { if (cardError) cardError.textContent = i18n.card_form_unavailable; return; }
    if (cardError) cardError.textContent = '';
    busyPay(true);
    stripe.createPaymentMethod({ type: 'card', card: cardForm.card, billing_details: { email: lockedEmail } }).then(function (result) {
      if (result.error) { busyPay(false); if (cardError) cardError.textContent = cardMessage(result.error); return; }
      payWith(String((result.paymentMethod && result.paymentMethod.id) || ''), lockedEmail, null, false);
    }).catch(function () { busyPay(false); message(i18n.generic); });
  });
  if (bankButton) {
    // "Confirm with your bank": the bank's window again, then the server decides.
    bankButton.addEventListener('click', function () {
      if (inFlight || !lastSecret || !stripe) return;
      message('');
      busyPay(true, i18n.bank_check);
      stripe.confirmCardPayment(lastSecret, lastMethod ? { payment_method: lastMethod } : {})
        .catch(function () {}).then(function () { return finishLoop(); });
    });
  }

  // Every Pay goes through here, from the card boxes or the wallet; one at a time (inFlight).
  function payWith(paymentMethod, email, name, fromWallet) {
    lastMethod = paymentMethod;
    // The wallet's email, when none was typed first, is the one this payment goes on with: a
    // declined wallet card leaves it in place for a card typed next (Change opens the step again).
    if (!lockedEmail && email) {
      lockedEmail = email;
      if (emailInput) emailInput.value = email;
      $('pay-email-shown').textContent = email;
    }
    message('');
    busyPay(true);
    return post(cfg.routes.pay, {
      email: email,
      payment_method: paymentMethod,
      quote: quote.fingerprint,
      amount: quote.base_usd_cents,
      name: name || null,
      wallet: Boolean(fromWallet),
    }).then(function (r) {
      var d = r.data || {};
      if (r.status === 200 && d.state === 'success') { showSuccess(d); return; }
      if (r.status === 200 && d.state === 'unclaimed') { window.location.reload(); return; }
      if (r.status === 402 && d.requires_action) {
        // The bank asks to confirm: whatever its window says, the server decides after it.
        lastSecret = String(d.client_secret || '');
        busyPay(true, i18n.bank_check);
        return stripe.confirmCardPayment(lastSecret, { payment_method: paymentMethod })
          .catch(function () {}).then(function () { return finishLoop(); });
      }
      if (r.status === 202) { return finishLoop(); }
      busyPay(false);
      if (r.status === 409 && d.state === 'existing') { showExisting(email); return; }
      if (r.status === 409 && d.state === 'signed_in' && d.redirect) { window.location.href = d.redirect; return; }
      if (r.status === 409 && d.state === 'price_changed' && d.quote) { priceChanged(d); return; }
      if (r.status === 422 && d.state === 'declined') { declined(d); return; }
      if (r.status === 422 && d.field === 'email') { openEmailStep(); emailError.textContent = String(d.message || i18n.email); return; }
      if (r.status === 403 || r.status === 404 || r.status === 410) { window.location.reload(); return; }
      message(d.message || i18n.generic);
    }).catch(function () { busyPay(false); message(i18n.generic); });
  }

  // Nothing was charged: the email stays, and "Use another card" empties the boxes for the next one.
  var anotherCard = $('pay-another');
  function declined(d) {
    if (d.locked) { window.location.reload(); return; }
    busyPay(false);
    only(['pay-form', 'pay-email-done', 'pay-card']);
    message(d.message || i18n.decline_refused);
    if (anotherCard) anotherCard.hidden = !cardForm;
  }
  if (anotherCard) {
    anotherCard.addEventListener('click', function () {
      anotherCard.hidden = true;
      message('');
      if (cardError) cardError.textContent = '';
      if (cardForm) { cardForm.clear(); cardForm.focus(); }
    });
  }

  // The offer or the price changed since the page opened: the new price everywhere, nothing charged.
  function priceChanged(d) {
    quote = d.quote;
    $('pay-amount').textContent = quote.amount_formatted;
    var charged = $('pay-charged');
    if (charged) {
      charged.hidden = !quote.is_converted;
      charged.textContent = quote.is_converted ? fill(i18n.charged_as, 'usd', isolate(quote.base_usd_formatted)) : '';
    }
    var offer = $('pay-offer');
    if (offer) { offer.hidden = !quote.offer; offer.textContent = quote.offer || ''; }
    if (payButton) payButton.textContent = payLabel();
    if (wallet && quote.wallet_cents > 0) wallet.setAmount(quote.wallet_cents);
    if (wallet && !(quote.wallet_cents > 0)) wallet.show(false);
    message(d.message || '', true);
  }
});
</script>
