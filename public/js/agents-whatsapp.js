/*
 * Listen Agents: WhatsApp on an agent's page (agents/partials/whatsapp, whatsapp-chat) and on the
 * page that connects a number in a browser (agents/whatsapp-connect).
 *
 * Connecting opens Meta's sign-up in a window of its own (Facebook's SDK, loaded only on a page
 * that can connect, when the button is about to be used). The sign-up hands back a one-time code
 * and the number the business chose; the server checks all of it with Meta (WhatsAppConnect).
 * Then: each number's switch, disconnecting (asked once, in the row), the number's PIN when Meta
 * asks for it, and in Conversations writing to a customer and letting the agent answer again.
 */
(function () {
  'use strict';
  var C = window.LISTEN_AGENTS || {};
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var section = $('[data-ag-wa]');
  var errors = {};
  try { errors = JSON.parse((section && section.getAttribute('data-errors')) || '{}') || {}; } catch (e) { errors = {}; }

  function api(method, url, body) {
    return fetch(url, {
      method: method,
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': C.csrf || '', 'X-Requested-With': 'XMLHttpRequest' },
      body: body ? JSON.stringify(body) : undefined,
      credentials: 'same-origin',
    }).catch(function () {
      throw new Error(errors.network || 'error');
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (data) {
        // Too many tries: the site's own words for it, in the page's language.
        if (r.status === 429) throw new Error(errors.too_many || errors.failed || 'error');
        if (!r.ok) throw new Error((data && data.message) || errors.failed || 'error');
        return data;
      });
    });
  }

  var toastTimer;
  function toast(text) {
    var el = $('[data-ag-toast]');
    if (!el || !text) return;
    el.textContent = text;
    el.classList.add('is-on');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.classList.remove('is-on'); }, 2600);
  }
  function say(el, text, bad) {
    if (!el) return;
    el.textContent = text || '';
    // A live region stays on the page (only its words change), so screen readers announce them.
    if (!el.hasAttribute('aria-live')) el.hidden = !text;
    el.classList.toggle('is-bad', !!bad);
  }
  // The page again, at the same place, after a number was connected or disconnected.
  function reload() {
    try { sessionStorage.setItem('ag_scroll', String(window.scrollY || 0)); } catch (e) {}
    location.reload();
  }

  /* ---------- Connecting: Meta's sign-up ---------- */
  var sdk = null, fb = null;
  // Facebook's SDK, loaded once; it fails after a while when something keeps it from loading
  // (often an ad or tracking blocker), rather than leaving the button waiting.
  function loadSdk() {
    if (sdk) return sdk;
    var appId = section.getAttribute('data-app-id'), version = section.getAttribute('data-graph') || 'v27.0';
    sdk = new Promise(function (resolve, reject) {
      var timer = setTimeout(function () { sdk = null; reject(new Error(errors.sdk_blocked || errors.network || 'error')); }, 15000);
      function init() {
        clearTimeout(timer);
        // The sign-up in a window of its own (Meta's newer sign-in prompt is not for sign-ups yet).
        window.FB.init({ appId: appId, autoLogAppEvents: false, xfbml: false, version: version, fedCM: false });
        fb = window.FB;
        resolve(fb);
      }
      if (window.FB && window.FB.login) { init(); return; }
      window.fbAsyncInit = init;
      var s = document.createElement('script');
      s.async = true;
      s.defer = true;
      s.crossOrigin = 'anonymous';
      s.src = 'https://connect.facebook.net/' + (document.documentElement.lang === 'ar' ? 'ar_AR' : 'en_US') + '/sdk.js';
      s.onerror = function () { clearTimeout(timer); sdk = null; reject(new Error(errors.sdk_blocked || errors.network || 'error')); };
      document.head.appendChild(s);
    });
    return sdk;
  }

  // What the sign-up's window says (Meta's own pages only): the number the business chose when it
  // finishes, the step it was on when it is closed, or the problem it showed.
  var chosen = null, told = null;
  window.addEventListener('message', function (e) {
    var host = '';
    try { host = new URL(e.origin).hostname; } catch (x) { return; }
    if (host !== 'facebook.com' && !/\.facebook\.com$/.test(host)) return;
    var data = e.data;
    if (typeof data === 'string') { try { data = JSON.parse(data); } catch (x) { return; } }
    if (!data || data.type !== 'WA_EMBEDDED_SIGNUP') return;
    var d = data.data || {}, ev = String(data.event || '');
    if (/^FINISH/.test(ev)) {
      chosen = {
        phone: /^\d{5,25}$/.test(String(d.phone_number_id || '')) ? String(d.phone_number_id) : '',
        waba: /^\d{5,25}$/.test(String(d.waba_id || '')) ? String(d.waba_id) : '',
        // The business keeps the WhatsApp Business app on its phone (the server asks Meta too).
        appKept: ev === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' || d.is_on_biz_app === true,
      };
      told = { kind: 'finish' };
    } else if (ev === 'ERROR') {
      told = { kind: 'error', code: String(d.error_code || d.session_id || '').slice(0, 40) };
    } else if (ev === 'CANCEL') {
      told = { kind: 'cancel' };
    }
  });
  // The number usually arrives before the code; a moment's wait for it when it does not. Without
  // it, the server asks Meta which number was chosen (when there is only one).
  function waitForChosen(ms) {
    return new Promise(function (resolve) {
      var waited = 0;
      (function look() {
        if (chosen || waited >= ms) { resolve(chosen); return; }
        waited += 150;
        setTimeout(look, 150);
      })();
    });
  }

  function connectButton(button) {
    var go = button.closest('.ag-wa-go');
    var status = go && $('[data-ag-wa-status]', go);
    var label = $('span', button);
    var busy = false, sending = false;
    function working(on, text) {
      busy = on;
      button.classList.toggle('is-busy', on);
      button.setAttribute('aria-busy', on ? 'true' : 'false');
      if (label) label.textContent = on ? (text || section.getAttribute('data-busy')) : button.getAttribute('data-label');
    }
    // Loaded before the press, so the window opens from the press itself (browsers block it later).
    ['pointerenter', 'focus', 'touchstart'].forEach(function (ev) {
      button.addEventListener(ev, function () { loadSdk().catch(function () {}); }, { once: true, passive: true });
    });
    if ('IntersectionObserver' in window) {
      var seen = new IntersectionObserver(function (entries) {
        if (entries.some(function (x) { return x.isIntersecting; })) { seen.disconnect(); loadSdk().catch(function () {}); }
      });
      seen.observe(button);
    }

    // The window closed with no answer: what it said, in a few words for the member.
    function closedWithout() {
      if (told && told.kind === 'error') return (errors.signup_error || errors.failed || '').replace(':code', told.code || '—');
      if (told && told.kind === 'finish') return errors.closed_early || errors.cancelled;
      return errors.cancelled;
    }

    function launch(FB) {
      chosen = null;
      told = null;
      FB.login(function (response) {
        var code = response && response.authResponse && response.authResponse.code;
        if (!code) { working(false); say(status, closedWithout(), true); return; }
        sending = true;
        waitForChosen(5000).then(function (picked) {
          picked = picked || {};
          api('POST', section.getAttribute('data-connect-url'), { code: code, phone_number_id: picked.phone || null, waba_id: picked.waba || null, app_kept: !!picked.appKept })
            .then(function (d) { say(status, d.message, false); toast(d.message); setTimeout(reload, 900); })
            .catch(function (e) { sending = false; working(false); say(status, e.message, true); });
        });
      }, {
        config_id: section.getAttribute('data-config-id'),
        response_type: 'code',
        override_default_response_type: true,
        // A business may keep the WhatsApp Business app on its phone, or move its number here.
        extras: { setup: {}, featureType: 'whatsapp_business_app_onboarding' },
      });
    }

    // Back on the page with the sign-up's window gone and no answer from it (a window the browser
    // never opened, for one): the button works again.
    window.addEventListener('focus', function () {
      if (!busy || sending) return;
      setTimeout(function () { if (busy && !sending && !chosen) working(false); }, 1500);
    });

    button.addEventListener('click', function () {
      if (busy) return;
      say(status, '');
      // Ready: the window opens straight from the press (browsers block a window opened later).
      if (fb) {
        working(true);
        try { launch(fb); } catch (e) { working(false); say(status, errors.blocked, true); }
        return;
      }
      // Not loaded yet: get it ready, then the next press opens the window.
      working(true, errors.loading);
      loadSdk().then(function () {
        working(false);
        say(status, errors.ready_now, false);
      }, function (e) { working(false); say(status, e.message, true); });
    });
  }

  /* ---------- A connected number: its switch, disconnecting, its PIN ---------- */
  function rowError(text) {
    var el = section && $('.ag-wa-row-error', section);
    say(el, text, true);
    if (!text) return;
    clearTimeout(rowError.t);
    rowError.t = setTimeout(function () { say(el, ''); }, 6000);
  }
  function applyState(id, d) {
    var line = $('[data-ag-wa-switch-row="' + id + '"] [data-ag-wa-line]');
    if (line && d.switch_line) line.textContent = d.switch_line;
    var why = $('[data-ag-wa-why="' + id + '"]');
    if (why) { $('[data-ag-wa-why-text]', why).textContent = d.why || ''; why.hidden = !d.why; }
    var pill = $('[data-ag-wa-pill]');
    if (pill && d.overall) {
      pill.classList.remove('is-live', 'is-paused', 'is-warn');
      pill.classList.add(d.overall.pill);
      $('span', pill).textContent = d.overall.label;
    }
  }
  function numbers() {
    $$('[data-ag-wa-switch]').forEach(function (sw) {
      var id = sw.getAttribute('data-ag-wa-switch');
      var row = $('[data-ag-wa-number="' + id + '"]');
      // While its change is on its way the switch keeps the focus (aria-disabled, not disabled,
      // which would drop the focus to the page) and ignores presses.
      var waiting = false;
      sw.addEventListener('click', function (e) { if (waiting) e.preventDefault(); });
      sw.addEventListener('change', function () {
        var want = sw.checked;
        waiting = true;
        sw.setAttribute('aria-disabled', 'true');
        sw.classList.add('is-waiting');
        rowError('');
        api('PATCH', row.getAttribute('data-update-url'), { on: want })
          .then(function (d) { sw.checked = !!d.on; applyState(id, d); toast(d.message); })
          .catch(function (e) { sw.checked = !want; rowError(e.message); })
          .then(function () { waiting = false; sw.removeAttribute('aria-disabled'); sw.classList.remove('is-waiting'); });
      });
    });

    $$('[data-ag-wa-disconnect]').forEach(function (button) {
      var row = button.closest('[data-ag-wa-number]');
      var id = row.getAttribute('data-ag-wa-number');
      var ask = $('[data-ag-wa-confirm="' + id + '"]');
      if (!ask) return;
      var no = $('[data-ag-wa-confirm-no]', ask), yes = $('[data-ag-wa-confirm-yes]', ask);
      // The question takes the button's place while it is open (one Disconnect on screen at a time).
      function toggle(open) {
        ask.hidden = !open;
        button.hidden = open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        (open ? no : button).focus();
      }
      button.addEventListener('click', function () { toggle(ask.hidden); });
      no.addEventListener('click', function () { toggle(false); });
      yes.addEventListener('click', function () {
        yes.disabled = no.disabled = true;
        api('DELETE', row.getAttribute('data-disconnect-url'))
          .then(function (d) { toast(d.message); setTimeout(reload, 700); })
          .catch(function (e) { yes.disabled = no.disabled = false; toggle(false); rowError(e.message); });
      });
    });

    $$('[data-ag-wa-pin-form]').forEach(function (form) {
      var row = form.closest('[data-ag-wa-pin]');
      var input = $('input', form), submit = $('button[type="submit"]', form), err = $('[data-ag-wa-error]', form), saving = false;
      input.addEventListener('input', function () { input.value = input.value.replace(/\D+/g, '').slice(0, 6); say(err, ''); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (saving) return;
        if (input.value.length !== 6) { say(err, form.getAttribute('data-six') || '', true); input.focus(); return; }
        saving = true;
        submit.disabled = true;
        api('POST', row.getAttribute('data-url'), { pin: input.value })
          .then(function (d) { toast(d.message); setTimeout(reload, 700); })
          .catch(function (x) { saving = false; submit.disabled = false; say(err, x.message, true); input.select(); });
      });
    });
  }

  /* ---------- Conversations: writing to a customer, letting the agent answer again ---------- */
  function grow(ta) {
    ta.style.height = 'auto';
    ta.style.height = Math.min(ta.scrollHeight + 2, 180) + 'px';
  }
  function chats() {
    $$('[data-ag-wa-chat]').forEach(function (card) {
      var quiet = $('[data-ag-wa-quiet]', card);
      var resume = quiet && $('[data-ag-wa-resume]', quiet);
      if (resume) {
        resume.addEventListener('click', function () {
          if (resume.getAttribute('aria-disabled') === 'true') return;
          resume.setAttribute('aria-disabled', 'true');
          api('POST', card.getAttribute('data-resume-url'))
            .then(function (d) {
              quiet.hidden = true;
              toast(d.message);
              // The box with the focused button is gone: the focus goes to the chat's own control.
              var next = $('textarea', card) || $('summary', card);
              if (next) next.focus();
            })
            .catch(function (e) { toast(e.message); })
            .then(function () { resume.removeAttribute('aria-disabled'); });
        });
      }

      var form = $('[data-ag-wa-write]', card);
      if (!form) return;
      var ta = $('textarea', form), send = $('button[type="submit"]', form), err = $('[data-ag-wa-error]', form), sending = false;
      ta.addEventListener('input', function () { grow(ta); say(err, ''); });
      // Ctrl+Enter (⌘+Enter on a Mac) sends; Enter alone starts a new line, as on WhatsApp's web page.
      ta.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
          e.preventDefault();
          if (!e.repeat) form.requestSubmit ? form.requestSubmit() : send.click();
        }
      });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        // One message at a time: a second press while it goes out sends nothing.
        if (sending) return;
        var text = ta.value.trim();
        if (!text) { ta.focus(); return; }
        sending = true;
        send.disabled = true;
        api('POST', card.getAttribute('data-write-url'), { text: text }).then(function (d) {
          var list = $('[data-ag-wa-messages]', card);
          if (list) {
            var bubble = document.createElement('div');
            bubble.className = 'ag-bubble is-team';
            bubble.style.opacity = '1';
            bubble.style.transform = 'none';
            // As the server writes the chat's other times (in the business's time zone).
            var who = document.createElement('small');
            var by = document.createElement('bdi');
            by.textContent = d.label || '';
            who.appendChild(by);
            if (d.at) {
              who.appendChild(document.createTextNode(' · '));
              var time = document.createElement('time');
              if (d.at_iso) time.setAttribute('datetime', d.at_iso);
              var at = document.createElement('bdi');
              at.textContent = d.at;
              time.appendChild(at);
              who.appendChild(time);
            }
            var words = document.createElement('span');
            words.className = 'ag-wa-text';
            words.setAttribute('dir', 'auto');
            words.textContent = d.text || text;
            bubble.appendChild(who);
            bubble.appendChild(words);
            list.appendChild(bubble);
            var more = list.closest('details');
            if (more) more.open = true;
          }
          ta.value = '';
          grow(ta);
          if (quiet && d.quiet) { $('[data-ag-wa-quiet-text]', quiet).textContent = d.quiet; quiet.hidden = false; }
          toast(d.message);
        }).catch(function (x) { say(err, x.message, true); }).then(function () { sending = false; send.disabled = false; });
      });
    });
  }

  function start() {
    if (section) {
      $$('[data-ag-wa-connect]', section).forEach(connectButton);
      numbers();
    }
    chats();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
