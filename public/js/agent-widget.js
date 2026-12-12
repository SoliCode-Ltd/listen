/*
 * Listen: the call button and its call card on a business's website, loaded by
 * listen-agent.js with the agent's settings. Everything sits in a shadow root,
 * so the website's styles never reach it and it never reaches the website's.
 * The call itself is ListenAgentCall (agent-call.js), loaded on first use.
 *
 * The owner styles it (Design tab): what the call shows (an orb that moves
 * with the voice, the brand's waves, or a slim bar), the button's icon, text,
 * shape and size, its colours, the card's title, corners and font, the corner
 * it sits in and light or dark. ListenAgentWidget.preview() draws the same
 * button inside the Design tab, with a pretend call, so the owner sees it move.
 */
(function () {
  'use strict';
  if (window.ListenAgentWidget) return;

  var EASE = 'cubic-bezier(.22,1,.36,1)';
  var CSS = [
    ':host{all:initial}',
    '.lva{position:fixed;bottom:20px;z-index:2147483000;font-family:var(--font);font-size:15px;line-height:1.45;color:var(--text);-webkit-font-smoothing:antialiased;',
    '  --font:system-ui,-apple-system,"Segoe UI",Tahoma,"Noto Sans Arabic","Geeza Pro",Arial,sans-serif;',
    '  --bg:#ffffff;--text:#16132F;--muted:#615C80;--line:rgba(23,20,74,.12);--soft:rgba(23,20,74,.05);--shadow:0 26px 60px -20px rgba(23,20,74,.42),0 2px 8px rgba(23,20,74,.08);',
    '  --r-card:26px;--r-btn:999px;--h:52px;--ico:38px;--fs:15px;--room:calc(100vh - var(--h) - 60px)}',
    '@supports (height:100dvh){.lva{--room:calc(100dvh - var(--h) - 60px)}}',
    '.lva[data-theme="dark"]{--bg:#17142E;--text:#F3F1FF;--muted:#B9B2DD;--line:rgba(255,255,255,.12);--soft:rgba(255,255,255,.06);--shadow:0 26px 60px -20px rgba(0,0,0,.75),0 2px 8px rgba(0,0,0,.35)}',
    '.lva[data-font="rounded"]{--font:ui-rounded,"SF Pro Rounded","Nunito","Varela Round","Tajawal","Noto Sans Arabic",system-ui,sans-serif}',
    '.lva[data-font="site"]{--font:var(--site-font)}',
    '.lva[data-radius="square"]{--r-card:10px;--r-btn:10px}.lva[data-radius="soft"]{--r-card:18px;--r-btn:14px}',
    '.lva[data-size="s"]{--h:44px;--ico:32px;--fs:14px}.lva[data-size="l"]{--h:60px;--ico:44px;--fs:16.5px}',
    '.lva.is-preview{position:absolute}',
    '.lva *,.lva *::before,.lva *::after{box-sizing:border-box}',
    '.lva [hidden]{display:none !important}',
    '.lva button{font:inherit;color:inherit;cursor:pointer;-webkit-tap-highlight-color:transparent}',
    '.lva button:focus-visible,.lva a:focus-visible{outline:3px solid color-mix(in srgb,var(--a) 45%,transparent);outline-offset:2px}',
    '.lva.is-right{right:20px}.lva.is-left{left:20px}',
    '.lva svg{display:block}',

    /* The button: the accent circle with its icon, then the words. */
    '.lva-dock{position:relative;display:flex;justify-content:flex-end}.lva.is-left .lva-dock{justify-content:flex-start}',
    '.lva-launch{display:flex;align-items:center;gap:10px;height:var(--h);padding:0 18px 0 calc((var(--h) - var(--ico)) / 2);border:1px solid var(--line);border-radius:var(--r-btn);background:var(--bg);box-shadow:var(--shadow);font-weight:700;font-size:var(--fs);white-space:nowrap;',
    '  transition:transform .3s ' + EASE + ',box-shadow .3s ease,opacity .25s ease;animation:lva-enter .55s ' + EASE + ' both}',
    '.lva[dir="rtl"] .lva-launch{padding:0 calc((var(--h) - var(--ico)) / 2) 0 18px}',
    '.lva-launch.is-round,.lva[dir="rtl"] .lva-launch.is-round{width:var(--h);padding:0;justify-content:center;background:var(--a);border-color:transparent}',
    '.lva-launch.is-round .lva-ico{width:100%;height:100%}',
    '.lva-launch.is-round .lva-ico svg{width:40%;height:40%}',
    '.lva-launch:hover{transform:translateY(-2px);box-shadow:0 30px 64px -20px rgba(23,20,74,.5),0 2px 8px rgba(23,20,74,.1)}',
    '.lva-launch:active{transform:scale(.97)}',
    '.lva-ico{position:relative;display:grid;place-items:center;width:var(--ico);height:var(--ico);border-radius:var(--r-btn);background:var(--a);color:var(--a-ink);flex:0 0 auto;transition:background .3s ease}',
    '.lva[data-radius="round"] .lva-ico{border-radius:50%}',
    '.lva-ico svg{width:46%;height:46%;fill:none;stroke:currentColor;stroke-width:2.1;stroke-linecap:round;stroke-linejoin:round}',
    '.lva-ico svg.is-fill{fill:currentColor;stroke:none}',
    '.lva-ico.is-orb{background:transparent;overflow:hidden}',
    /* A soft ring once the button arrives, so it is noticed, then never again. */
    '.lva-ico::after{content:"";position:absolute;inset:0;border-radius:inherit;box-shadow:0 0 0 0 color-mix(in srgb,var(--a) 55%,transparent);animation:lva-hello 1.6s ease-out .8s 2}',
    /* On a call (card closed): moving bars instead of the icon, and the time instead of the words. */
    '.lva-eq{display:none;align-items:center;gap:3px;height:42%}',
    '.lva-eq i{width:3px;height:40%;border-radius:2px;background:currentColor;animation:lva-eq .9s ease-in-out infinite}',
    '.lva-eq i:nth-child(2){animation-delay:-.3s}.lva-eq i:nth-child(3){animation-delay:-.6s}',
    '.lva.is-live .lva-launch .lva-eq{display:flex}.lva.is-live .lva-launch .lva-ico > svg,.lva.is-live .lva-launch .lva-ico > .lva-mini{display:none}',
    '.lva.is-live .lva-ico{background:#E2445F;color:#fff}',
    '.lva.is-speaking .lva-eq i{animation-duration:.55s}',
    '.lva-time{font-variant-numeric:tabular-nums;font-weight:800}',

    /* The card. */
    '.lva-panel{position:absolute;bottom:calc(100% + 14px);width:344px;max-width:calc(100vw - 24px);max-height:var(--room);padding:18px 18px 14px;border-radius:var(--r-card);background:var(--bg);border:1px solid var(--line);box-shadow:var(--shadow);display:flex;flex-direction:column;gap:12px;',
    '  transform-origin:bottom var(--side);opacity:0;transform:translateY(12px) scale(.94);pointer-events:none;visibility:hidden;transition:opacity .24s ease,transform .42s ' + EASE + ',visibility 0s linear .42s}',
    '.lva.is-right .lva-panel{right:0}.lva.is-left .lva-panel{left:0}',
    '.lva.is-open .lva-panel{opacity:1;transform:none;pointer-events:auto;visibility:visible;transition:opacity .24s ease,transform .42s ' + EASE + ',visibility 0s}',
    '.lva-head{display:flex;align-items:center;gap:10px;flex:none}',
    /* The agent's photo, small, next to its name. */
    '.lva-face{width:42px;height:42px;border-radius:50%;flex:0 0 auto;background:var(--soft);box-shadow:0 0 0 2px var(--bg),0 0 0 3.5px var(--c2)}',
    '.lva-face img{width:100%;height:100%;border-radius:50%;object-fit:cover;display:block}',
    '.lva-who{flex:1;min-width:0;display:grid;gap:1px}',
    '.lva-who strong{font-size:16px;font-weight:800;line-height:1.3;overflow-wrap:anywhere}',
    '.lva-who small{color:var(--muted);font-size:12.5px}',
    '.lva-pill{display:none;align-items:center;gap:6px;height:26px;padding:0 10px;border-radius:999px;background:var(--soft);font-size:12px;font-weight:700;font-variant-numeric:tabular-nums}',
    '.lva-pill i{width:7px;height:7px;border-radius:50%;background:#E2445F;animation:lva-blink 1.4s ease-in-out infinite}',
    '.lva.is-live .lva-pill{display:inline-flex}',
    /* The last half minute: the timer counts down, in plain amber words (no box round them). */
    '.lva-pill{transition:background .35s ease,color .35s ease,padding .35s ease}',
    '.lva-pill.is-ending{background:transparent;padding:0;color:#B45309;white-space:nowrap}',
    '.lva[data-theme="dark"] .lva-pill.is-ending{color:#FCD34D}',
    '.lva-pill.is-ending i{background:currentColor;animation:none}',
    '.lva-x{width:34px;height:34px;margin:-4px;border-radius:50%;border:0;background:transparent;display:grid;place-items:center;color:var(--muted);flex:0 0 auto}',
    '.lva-x:hover{background:var(--soft);color:var(--text)}',
    '.lva-x svg,.lva-call svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}',

    /* The orb: one, in the middle, moving with the voice. */
    '.lva-stage{display:grid;place-items:center;flex:0 3 164px;min-height:118px}',
    '.lva-orbwrap{position:relative;width:112px;height:112px}',
    '.lva-orb{position:absolute;inset:0;border-radius:50%;overflow:hidden;isolation:isolate;',
    '  background:radial-gradient(120% 120% at 32% 24%,var(--c3) 0%,var(--c2) 46%,var(--c1) 100%);',
    '  box-shadow:inset 0 -12px 26px rgba(0,0,0,.28),inset 0 10px 20px rgba(255,255,255,.22),0 20px 44px -18px var(--c2);',
    '  transform:scale(var(--s,1));transition:transform .12s linear}',
    '.lva-orb::before{content:"";position:absolute;inset:-35%;background:conic-gradient(from 0deg,transparent 0 12%,var(--c3) 26%,transparent 42%,var(--c4) 62%,transparent 80%);filter:blur(14px);opacity:.55;mix-blend-mode:screen;animation:lva-spin 11s linear infinite}',
    '.lva-orb::after{content:"";position:absolute;top:9%;left:19%;width:46%;height:30%;border-radius:50%;background:radial-gradient(ellipse at 50% 40%,rgba(255,255,255,.78),transparent 72%)}',
    '.lva.is-speaking .lva-orb::before{animation-duration:3.4s;opacity:.85}',
    // Drawn as the site's own orbs (flowOrb): the light flows inside the ball; the CSS one stays without WebGL.
    '.lva-orb.is-gl{background:none;box-shadow:0 20px 44px -18px var(--c2)}',
    '.lva-orb.is-gl::before,.lva-orb.is-gl::after{display:none}',
    '.lva-gl{position:absolute;inset:0;width:100%;height:100%;display:block}',
    '.lva.is-connecting .lva-orb{animation:lva-breathe 1.4s ease-in-out infinite}',
    '.lva-rings i{position:absolute;inset:0;border-radius:50%;border:2px solid var(--c3);opacity:0}',
    // The orb moves with the voice inside the ball only, as every orb on the site does: no rings spread round it.
    '.lva.is-speaking .lva-rings i{animation:none}',
    '.lva-spin{position:absolute;inset:-10px;border-radius:50%;border:2px solid transparent;border-top-color:var(--c2);opacity:0;transition:opacity .3s ease}',
    '.lva.is-connecting .lva-spin{opacity:1;animation:lva-spin .9s linear infinite}',
    '.lva-mini{position:absolute;inset:0;border-radius:50%;overflow:hidden;background:radial-gradient(120% 120% at 32% 24%,var(--c3) 0%,var(--c2) 46%,var(--c1) 100%);box-shadow:inset 0 -5px 10px rgba(0,0,0,.25)}',
    '.lva-mini::after{content:"";position:absolute;top:10%;left:20%;width:44%;height:30%;border-radius:50%;background:radial-gradient(ellipse at 50% 40%,rgba(255,255,255,.75),transparent 72%)}',

    /* The waves: the brand mark, its bars moving with the voice. */
    '.lva-wave{display:flex;align-items:center;justify-content:center;gap:7px;height:96px}',
    '.lva-wave i{display:block;width:7px;height:var(--rest,12px);border-radius:7px;background:linear-gradient(180deg,var(--c3),var(--c2));transition:height .08s linear}',
    '.lva:not(.is-live) .lva-wave i{animation:lva-idle 2.6s ease-in-out infinite}',
    '.lva-wave i:nth-child(2n){animation-delay:-.7s}.lva-wave i:nth-child(3n){animation-delay:-1.4s}',

    '.lva-state{margin:0;text-align:center;font-weight:700;font-size:15px;min-height:22px;transition:opacity .2s ease}',
    '.lva-state.is-error{color:#D0335F}',
    /* What was said: the last lines, older ones fading at the top. */
    /* The chat grows smoothly as lines come (agent-widget.js smoothly) and scrolls gently to the newest. */
    '.lva-lines{display:flex;flex-direction:column;gap:10px;flex:0 1 auto;min-height:0;max-height:150px;overflow:auto;overscroll-behavior:contain;scrollbar-width:none;padding:14px 2px 2px;-webkit-mask-image:linear-gradient(to bottom,transparent 0,#000 22px);mask-image:linear-gradient(to bottom,transparent 0,#000 22px)}',
    '.lva-lines::-webkit-scrollbar{display:none}',
    '.lva-lines:empty{display:none}',
    '.lva-lines>:first-child{margin-top:auto}',
    '.lva-line{padding:10px 14px;border-radius:18px;background:var(--soft);font-size:14px;line-height:1.65;max-width:86%;align-self:flex-start;overflow-wrap:anywhere;animation:lva-in .42s ' + EASE + ' both}',
    '.lva[data-radius="square"] .lva-line{border-radius:8px}',
    '.lva-line.is-caller{align-self:flex-end;background:transparent;border:1px solid var(--line)}',
    /* A change of speaker gets more room than two lines of the same one. */
    '.lva-line.is-agent+.lva-line.is-caller,.lva-line.is-caller+.lva-line.is-agent,.lva-line.is-caller+.lva-line.is-links,.lva-line.is-links+.lva-line.is-caller{margin-top:8px}',
    /* While the agent speaks, three dots in its bubble, which then holds its words. */
    '.lva-line.is-typing{display:inline-flex;align-items:center;gap:5px;min-height:42px;padding:0 16px}',
    '.lva-line.is-typing i{width:6px;height:6px;border-radius:50%;background:var(--text);opacity:.28;animation:lva-dot 1.2s ease-in-out infinite}',
    '.lva-line.is-typing i:nth-child(2){animation-delay:.16s}.lva-line.is-typing i:nth-child(3){animation-delay:.32s}',
    /* The agent's words as it says them, each fading in as it comes (onWords). */
    '.lva-w{animation:lva-word .34s ease both}',
    /* A line written again (the caller's from their voice, the agent's in Arabic letters) settles in softly. */
    '.lva-line.is-fixed{animation:lva-fix .5s ease}',
    /* The business's own links, written in the chat when the caller asks for them (show_links). */
    '.lva-line.is-links{display:grid;gap:4px;padding:6px;min-width:62%}',
    /* Room for every link at once, with the line that follows them. */
    '.lva-lines.has-links{max-height:min(290px,46vh)}',
    '.lva-link{display:flex;align-items:center;gap:8px;min-height:36px;padding:6px 10px;border-radius:10px;background:var(--bg);border:1px solid var(--line);color:var(--text) !important;text-decoration:none !important;font-size:13px;font-weight:700;direction:ltr;text-align:left;overflow:hidden;transition:border-color .18s ease,background .18s ease}',
    '.lva-link:hover{border-color:var(--a)}',
    '.lva-link:focus-visible{outline:2px solid var(--a);outline-offset:2px}',
    '.lva-link span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
    '.lva-link svg{flex:none;width:15px;height:15px;fill:none;stroke:var(--a);stroke-width:2;stroke-linecap:round;stroke-linejoin:round}',
    /* Listen's own "Pay now" button (pay_link): filled, in the page's language; members' links stay outlined. */
    '.lva-link.is-pay{width:100%;font-family:inherit;cursor:pointer;-webkit-appearance:none;appearance:none;justify-content:center;min-height:44px;background:var(--a);border-color:var(--a);color:var(--a-ink) !important;direction:inherit;text-align:center;font-size:14.5px;font-weight:800}',
    '.lva-link.is-pay:hover{background:var(--a-2);border-color:var(--a-2)}',
    '.lva-link.is-pay svg{stroke:currentColor}',
    '.lva-barlinks{display:flex;align-items:flex-start;gap:6px;padding:6px;width:min(300px,calc(100vw - 40px))}',
    '.lva-barlinks>div{flex:1;min-width:0}.lva-barlinks .lva-line{max-width:none;min-width:0;background:none;padding:0;animation:none}',
    '.lva-barlinks .lva-x{flex:none;width:30px;height:30px}',
    '.lva-buttons{display:flex;gap:8px;justify-content:center;align-items:center;flex:none}',
    '.lva-call{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:48px;padding:0 24px;border:0;border-radius:var(--r-btn);background:var(--a);color:var(--a-ink) !important;font-weight:800;font-size:15.5px;box-shadow:0 0 0 1px var(--line),0 12px 26px -12px var(--a);transition:background .25s ease,transform .18s ease,box-shadow .25s ease}',
    '.lva-call:hover{background:var(--a-2)}',
    '.lva-call:active{transform:scale(.97)}',
    '.lva-call.is-live{background:#E2445F;color:#fff !important;box-shadow:0 12px 26px -12px #E2445F}',
    '.lva-powered{align-self:center;display:inline-block;padding:4px 10px;color:var(--muted);font-size:11.5px;font-weight:700;text-decoration:none;border-radius:8px}',
    '.lva-powered:hover{color:var(--text)}',

    /* Every line busy: the orb breathes slowly while the caller waits, their place under it. */
    '.lva-callview{display:contents}',
    /* Waiting: the orb a little smaller and breathing slowly, a ring round it filling over the minute
       the call button waits, the caller's place in a pill, then the way out. */
    '.lva-orbwrap{transition:transform .5s ' + EASE + '}',
    '.lva.is-waiting .lva-orbwrap{transform:scale(.84)}',
    '.lva.is-waiting .lva-orb{animation:lva-breathe 3s ease-in-out infinite}',
    '.lva.is-waiting .lva-wave i{animation:lva-idle 3s ease-in-out infinite}',
    '.lva-ring{position:absolute;inset:-11px;width:calc(100% + 22px);height:calc(100% + 22px);transform:rotate(-90deg);opacity:0;transition:opacity .35s ease;pointer-events:none}',
    '.lva-ring circle{fill:none;stroke-width:2.6}',
    '.lva-ring .t{stroke:var(--line)}',
    '.lva-ring .p{stroke:var(--a);stroke-linecap:round;stroke-dasharray:100;stroke-dashoffset:100}',
    '.lva.is-waiting .lva-ring{opacity:1}',
    '.lva.is-waiting .lva-ring .p{animation:lva-fill 60s linear forwards}',
    '.lva-pos{align-self:center;display:inline-flex;align-items:center;gap:7px;height:28px;padding:0 12px;margin:2px 0 -4px;border-radius:999px;background:color-mix(in srgb,var(--a) 13%,transparent);color:var(--text);font-size:12.5px;font-weight:800;animation:lva-in .35s ' + EASE + '}',
    '.lva-pos i{width:7px;height:7px;border-radius:50%;background:var(--a);animation:lva-blink 1.4s ease-in-out infinite}',
    '.lva-sub{margin:-6px 0 0;text-align:center;color:var(--muted);font-size:13.5px;line-height:1.5;text-wrap:balance}',
    '.lva-sub:empty{display:none}',
    '.lva.is-waiting .lva-buttons{flex-direction:column;align-items:stretch;gap:4px;margin-top:2px}',
    '.lva-leave{width:100%}',
    '.lva-call.is-quiet{background:transparent;color:var(--muted) !important;box-shadow:none;min-height:42px;font-weight:700;font-size:14.5px}',
    '.lva-call.is-quiet:hover{background:var(--soft);color:var(--text) !important}',
    /* Leave a number: in the card, or above the slim bar. */
    '.lva-slot{display:grid;gap:10px;animation:lva-in .35s ' + EASE + '}',
    '.lva-slot h3{margin:0;font-size:16.5px;font-weight:800;line-height:1.35;text-align:center;text-wrap:balance}',
    '.lva-slot p{margin:0;color:var(--muted);font-size:13.5px;line-height:1.5;text-align:center;text-wrap:balance}',
    '.lva-form{display:grid;gap:10px}',
    '.lva-field{display:grid;gap:5px;font-size:12.5px;font-weight:700;color:var(--muted)}',
    '.lva-field input{font:inherit;font-size:16px;font-weight:600;color:var(--text);width:100%;height:46px;padding:0 14px;border-radius:14px;border:1px solid var(--line);background:var(--bg);outline:none;transition:border-color .2s ease,box-shadow .2s ease}',
    '.lva[data-radius="square"] .lva-field input{border-radius:8px}',
    '.lva-field input:focus{border-color:var(--a);box-shadow:0 0 0 3px color-mix(in srgb,var(--a) 24%,transparent)}',
    '.lva-field input[aria-invalid="true"]{border-color:#D0335F}',
    '.lva-slot .lva-err{color:#D0335F;font-weight:700}',
    '.lva-slot .lva-call{width:100%;margin-top:2px}',
    '.lva-slot .lva-call:disabled{opacity:.7;cursor:progress}',
    '.lva-tick{justify-self:center;display:grid;place-items:center;width:56px;height:56px;border-radius:50%;background:color-mix(in srgb,var(--a) 14%,transparent);color:var(--a);animation:lva-pop .45s ' + EASE + ' both}',
    '.lva-tick svg{width:26px;height:26px;fill:none;stroke:currentColor;stroke-width:2.4;stroke-linecap:round;stroke-linejoin:round}',
    '.lva-slot bdi{color:var(--text);font-weight:700}',
    '.lva-bartip .lva-slot{min-width:260px}',

    /* The slim bar: the button itself becomes the call, no card. */
    '.lva-bar{display:none;align-items:center;gap:10px;height:var(--h);padding:0 calc((var(--h) - var(--ico)) / 2);border:1px solid var(--line);border-radius:var(--r-btn);background:var(--bg);box-shadow:var(--shadow);animation:lva-pop .38s ' + EASE + ' both}',
    '.lva.is-barlive .lva-bar{display:flex}.lva.is-barlive .lva-launch{display:none}',
    '.lva-bar .lva-viz{position:relative;display:grid;place-items:center;width:var(--ico);height:var(--ico);flex:0 0 auto}',
    '.lva-bar .lva-viz .lva-orbwrap{width:100%;height:100%}',
    '.lva-bar .lva-viz .lva-orb{box-shadow:inset 0 -5px 10px rgba(0,0,0,.25)}',
    '.lva-bar .lva-viz .lva-orb::before{filter:blur(6px)}',
    '.lva-bar .lva-viz .lva-rings i{border-width:1.5px}',
    '.lva-bar .lva-viz .lva-spin{inset:-5px}',
    '.lva-bar .lva-wave{height:var(--ico);gap:3px}.lva-bar .lva-wave i{width:3.5px}',
    '.lva-barinfo{display:grid;min-width:92px;line-height:1.25}',
    '.lva-barinfo b{font-size:13.5px;font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:150px}',
    '.lva-barinfo span{font-size:12px;color:var(--muted);font-variant-numeric:tabular-nums}',
    '.lva-bar .lva-end{width:var(--ico);height:var(--ico);min-height:0;padding:0;border-radius:50%}',
    '.lva-end{display:grid;place-items:center;border:0;background:#E2445F;color:#fff !important}',
    '.lva-end svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}',
    '.lva-bartip{position:absolute;bottom:calc(100% + 10px);max-width:min(320px,calc(100vw - 40px));padding:9px 13px;border-radius:14px;background:var(--bg);border:1px solid var(--line);box-shadow:var(--shadow);font-size:13.5px;animation:lva-in .3s ' + EASE + '}',
    '.lva.is-right .lva-bartip{right:0}.lva.is-left .lva-bartip{left:0}',
    '.lva-bartip.is-error{color:#D0335F}',

    '@media (max-width:480px){.lva{bottom:14px}.lva.is-right{right:14px}.lva.is-left{left:14px}.lva:not(.is-preview):not(.is-inline) .lva-panel{position:fixed;left:10px !important;right:10px !important;bottom:calc(var(--h) + 26px + var(--kb,0px));width:auto;max-width:none}}',
    '.lva-launch.is-there,.lva-launch.is-there .lva-ico::after,.lva-line.is-there{animation:none}',
    '@keyframes lva-enter{from{opacity:0;transform:translateY(14px) scale(.96)}}',
    '@keyframes lva-pop{from{opacity:0;transform:scale(.92)}}',
    '@keyframes lva-hello{to{box-shadow:0 0 0 12px transparent}}',
    '@keyframes lva-spin{to{transform:rotate(360deg)}}',
    '@keyframes lva-breathe{0%,100%{transform:scale(.97)}50%{transform:scale(1.03)}}',
    '@keyframes lva-ring{0%{transform:scale(1);opacity:.55}100%{transform:scale(1.6);opacity:0}}',
    '@keyframes lva-eq{0%,100%{height:30%}50%{height:100%}}',
    '@keyframes lva-idle{0%,100%{height:var(--rest,12px)}50%{height:calc(var(--rest,12px) * 1.35)}}',
    '@keyframes lva-blink{0%,100%{opacity:1}50%{opacity:.35}}',
    '@keyframes lva-in{from{opacity:0;transform:translateY(8px) scale(.985)}}',
    '@keyframes lva-dot{0%,70%,100%{opacity:.22;transform:none}35%{opacity:.75;transform:translateY(-2px)}}',
    '@keyframes lva-fix{from{opacity:.4}}',
    '@keyframes lva-word{from{opacity:0}}',
    '@keyframes lva-fill{to{stroke-dashoffset:0}}',
    /* The written chat (cfg.channels.chat): the card opens on it. The name, the call button beside it,
       the conversation, and the box to write in. A call runs in a slim bar above the same conversation. */
    '.lva{bottom:calc(20px + var(--kb,0px))}',
    '.lva-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}',
    '.lva-panel.is-chat{height:min(560px,var(--room));padding-bottom:10px;gap:12px}',
    '.lva-panel.is-chat .lva-lines,.lva-panel.is-chat .lva-lines.has-links{flex:1 1 auto;max-height:none;min-height:0;padding-top:16px}',
    '.lva-panel.is-chat .lva-who small{display:flex;align-items:center;gap:6px}',
    '.lva-panel.is-chat .lva-who small i{width:7px;height:7px;border-radius:50%;background:#1F9D63;flex:none}',
    '.lva-hcall{position:relative;width:38px;height:38px;border-radius:50%;border:0;background:var(--a);color:var(--a-ink) !important;display:grid;place-items:center;flex:0 0 auto;box-shadow:0 10px 22px -12px var(--a);transition:background .25s ease,box-shadow .25s ease,transform .2s ' + EASE + '}',
    '.lva-hcall:hover{transform:translateY(-1px)}.lva-hcall:active{transform:scale(.94)}',
    '.lva-hcall svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}',
    '.lva-hcall.is-live,.lva-hcall.is-quiet{background:#E2445F;color:#fff !important;box-shadow:none}',
    /* The call's bar: it opens and closes smoothly (its height is its content's, from nothing). */
    '.lva-callbar{display:grid;grid-template-rows:0fr;flex:none;margin:-6px 0;opacity:0;transition:grid-template-rows .32s ' + EASE + ',opacity .25s ease,margin .32s ' + EASE + '}',
    '.lva-callbar>div{min-height:0;overflow:hidden;display:grid;gap:8px}',
    '.lva.is-oncall .lva-callbar{grid-template-rows:1fr;opacity:1;margin:0}',
    '.lva-cbrow{display:flex;align-items:center;gap:10px;padding:8px 12px;border-radius:16px;background:var(--soft)}',
    '.lva-cbviz{position:relative;display:grid;place-items:center;width:30px;height:30px;flex:none}',
    '.lva-cbviz .lva-orbwrap{width:30px;height:30px}.lva-cbviz .lva-wave{height:26px;gap:3px}.lva-cbviz .lva-wave i{width:3px}',
    '.lva-cbviz .lva-spin{inset:-4px}',
    '.lva-cbstate{flex:1;min-width:0;margin:0;font-size:13.5px;font-weight:800;text-align:start;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
    '.lva-cbstate.is-error{color:#D0335F;white-space:normal}',
    '.lva-callbar .lva-pill{display:inline-flex;background:transparent;padding:0}',
    '.lva-callbar .lva-pos{margin:0}.lva-callbar .lva-sub{margin:0}.lva-callbar .lva-leave{justify-self:center}',
    '.lva-line.is-typed{background:var(--a);color:var(--a-ink);border-color:transparent;white-space:pre-wrap}',
    '.lva-line.is-typed.is-failed{opacity:.6}',
    '.lva-panel.is-chat .lva-line.is-agent{white-space:pre-wrap}',
    '.lva-line.is-note{align-self:center;max-width:100%;padding:0 4px;background:transparent;color:var(--muted);font-size:12.5px;font-weight:700;text-align:center}',
    '.lva-line.is-note.is-error{color:#D0335F}',
    '.lva-retry{display:inline;margin-inline-start:6px;padding:0;border:0;background:transparent;color:var(--a) !important;font:inherit;font-weight:800;text-decoration:underline;text-underline-offset:3px}',
    '.lva-compose{display:flex;align-items:flex-end;gap:8px;flex:none;margin:0;padding:5px;padding-inline-start:16px;border:1px solid var(--line);border-radius:24px;background:var(--bg);transition:border-color .2s ease,box-shadow .2s ease}',
    '.lva-compose:focus-within{border-color:var(--a);box-shadow:0 0 0 3px color-mix(in srgb,var(--a) 18%,transparent)}',
    '.lva-compose{transition:border-color .2s ease,box-shadow .2s ease,opacity .25s ease}.lva-compose.is-off{opacity:.5}',
    /* 16px: a smaller box makes phones zoom the page in when it is tapped. */
    /* width:0 : the box takes the room that is left, and never asks the card to be wider for it. */
    '.lva-compose textarea{flex:1 1 0;width:0;min-width:0;height:38px;max-height:104px;margin:0;padding:8px 0;border:0;outline:0;background:transparent;resize:none;font:inherit;font-size:16px;line-height:22px;color:var(--text);scrollbar-width:none}',
    '.lva-compose textarea::placeholder{color:var(--muted);opacity:1}',
    '.lva-send{width:38px;height:38px;border-radius:50%;border:0;background:var(--a);color:var(--a-ink) !important;display:grid;place-items:center;flex:0 0 auto;transition:background .2s ease,color .2s ease,transform .2s ' + EASE + '}',
    '.lva-send:active{transform:scale(.92)}',
    '.lva-send:disabled{background:var(--soft);color:var(--muted) !important;cursor:default}',
    '.lva-send svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}',
    '.lva[dir="rtl"] .lva-send svg{transform:scaleX(-1)}',
    '.lva.is-inline .lva-panel.is-chat{height:min(600px,78vh)}',
    '.lva.is-inline .lva-panel.is-chat .lva-lines{max-height:none}',
    '@media (max-width:480px){.lva{bottom:calc(14px + var(--kb,0px))}.lva:not(.is-inline) .lva-panel.is-chat{height:min(620px,var(--room))}}',
    '@media (prefers-reduced-motion:reduce){.lva *,.lva *::before,.lva *::after{animation:none !important;transition:none !important}}',
    /* The link page: the same card, open in the page, with no button to open it and nothing to close. */
    '.lva.is-inline,.lva.is-inline.is-right,.lva.is-inline.is-left{position:relative;inset:auto;z-index:auto;display:flex;justify-content:center;width:100%}',
    '.lva.is-inline .lva-dock{display:none}',
    '.lva.is-inline .lva-panel{position:relative;inset:auto;width:min(400px,100%);max-width:none;max-height:none;opacity:1;transform:none;pointer-events:auto;visibility:visible;transition:none}',
    '.lva.is-inline .lva-head .lva-x{display:none}',
    '.lva.is-inline .lva-lines,.lva.is-inline .lva-lines.has-links{max-height:min(420px,46vh)}',
    // The link page of an agent that is not taking calls: the button stays, dimmed, under the reason.
    '.lva.is-inline .lva-call:disabled,.lva.is-inline .lva-call:disabled:hover{background:var(--a);opacity:.45;cursor:not-allowed;box-shadow:none;transform:none}',
  ].join('\n');

  var ICONS = {
    // A written chat only (calls switched off): the button never shows a phone or a microphone.
    chat: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5h14a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-6.5L8 20.5V17H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z"/></svg>',
    phone: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5.1 3.5h3.1l1.6 4.1-2 1.3a11.3 11.3 0 0 0 5.3 5.3l1.3-2 4.1 1.6v3.1a2 2 0 0 1-2.2 2A16.6 16.6 0 0 1 3.1 5.7a2 2 0 0 1 2-2.2z"/></svg>',
    mic: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0M12 18v3"/></svg>',
    headset: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="3" y="13" width="4.5" height="7" rx="2"/><rect x="16.5" y="13" width="4.5" height="7" rx="2"/><path d="M20 20c0 1-1.5 1.8-4 1.8h-2"/></svg>',
    waves: '<svg viewBox="0 0 24 24" class="is-fill" aria-hidden="true"><rect x="2" y="10.5" width="2.4" height="3" rx="1.2"/><rect x="6.2" y="7.5" width="2.4" height="9" rx="1.2"/><rect x="10.8" y="3.5" width="2.4" height="17" rx="1.2"/><rect x="15.4" y="7.5" width="2.4" height="9" rx="1.2"/><rect x="19.6" y="10.5" width="2.4" height="3" rx="1.2"/></svg>',
    micOff: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18M9 9v3a3 3 0 0 0 5.1 2.1M15 9.3V6a3 3 0 0 0-5.7-1.3"/><path d="M19 11a7 7 0 0 1-1.2 3.9M5 11a7 7 0 0 0 10.8 5.9M12 18v3"/></svg>',
    end: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 15.2c5-4.6 13-4.6 18 0l-2.3 2.7-3.7-1.4v-2.8a12.4 12.4 0 0 0-6 0v2.8l-3.7 1.4z"/></svg>',
    close: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>',
    send: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 3L10.5 13.5"/><path d="M21 3l-6.5 18-4-7.500L3 9.500z"/></svg>',
    check: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
    link: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 14a4.5 4.5 0 0 0 6.4 0l3-3a4.5 4.5 0 0 0-6.4-6.4l-1 1"/><path d="M14 10a4.5 4.5 0 0 0-6.4 0l-3 3a4.5 4.5 0 0 0 6.4 6.4l1-1"/></svg>',
    callback: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5.1 3.5h3.1l1.6 4.1-2 1.3a11.3 11.3 0 0 0 5.3 5.3l1.3-2 4.1 1.6v3.1a2 2 0 0 1-2.2 2A16.6 16.6 0 0 1 3.1 5.7a2 2 0 0 1 2-2.2zM15 3h6v6M21 3l-6.5 6.5"/></svg>',
    // Listen's own "Pay now" button (pay_link).
    card: '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18"/></svg>',
  };
  var WAVE = [0.3, 0.5, 0.72, 0.9, 1, 0.9, 0.72, 0.5, 0.3];

  /*
   * The card's big orb drawn as Listen's own orbs are (listen-orbs.js, the same light): soft, grainy
   * colour flowing inside the ball, drifting at rest and flowing faster and brighter with the agent's
   * voice, rings rippling inside it with the loudness. The card lives in its own shadow root on any
   * website, so it draws in a WebGL canvas of its own; without WebGL the CSS ball stays, and with
   * reduced motion the orb keeps a still frame. It stops when the card is gone.
   */
  var ORB_FRAG = [
    'precision highp float;',
    'uniform float uSize; uniform float uTime; uniform float uLevel; uniform float uSeed; uniform float uLift;',
    'uniform vec3 uC0; uniform vec3 uC1; uniform vec3 uC2; uniform vec3 uC3;',
    'float hash(vec3 p){ p = fract(p * 0.1031); p += dot(p, p.zyx + 31.32); return fract((p.x + p.y) * p.z); }',
    'float noise(vec3 x){',
    '  vec3 i = floor(x); vec3 f = fract(x); f = f * f * (3.0 - 2.0 * f);',
    '  return mix(mix(mix(hash(i), hash(i + vec3(1,0,0)), f.x), mix(hash(i + vec3(0,1,0)), hash(i + vec3(1,1,0)), f.x), f.y),',
    '             mix(mix(hash(i + vec3(0,0,1)), hash(i + vec3(1,0,1)), f.x), mix(hash(i + vec3(0,1,1)), hash(i + vec3(1,1,1)), f.x), f.y), f.z);',
    '}',
    'float fbm(vec3 p){ float a = 0.55; float s = 0.0; for (int i = 0; i < 3; i++){ s += a * noise(p); p = p * 2.07 + vec3(1.7, 9.2, 3.1); a *= 0.45; } return s; }',
    'void main(){',
    '  vec2 uv = (gl_FragCoord.xy / uSize) * 2.0 - 1.0;',
    '  float r = length(uv);',
    '  if (r > 1.0) { gl_FragColor = vec4(0.0); return; }',
    '  vec3 n = vec3(uv, sqrt(max(0.0, 1.0 - r * r)));',
    '  float a = uTime * 0.16 + uSeed;',
    '  vec3 q = vec3(n.x * cos(a) - n.z * sin(a), n.y, n.x * sin(a) + n.z * cos(a));',
    '  vec3 s = q * 0.7 + uSeed;',
    '  vec3 w = vec3(fbm(s + vec3(0.0, 0.0, uTime * 0.11)), fbm(s + vec3(5.2, 1.3, 2.8 + uTime * 0.05)), fbm(s + vec3(1.7, 9.2, uTime * 0.08)));',
    '  float v = fbm(s * 0.8 + 1.7 * w);',
    '  float ring = sin(r * 17.0 + (w.x - 0.5) * 7.0 - uTime * 5.0);',
    '  v += ring * 0.1 * uLevel * smoothstep(0.08, 0.4, r) * (1.0 - r * 0.6);',
    '  v = clamp((v - 0.26) / 0.42, 0.0, 1.0);',
    '  vec3 col = mix(uC0, uC1, smoothstep(0.0, 0.38, v));',
    '  col = mix(col, uC2, smoothstep(0.35, 0.8, v));',
    '  col = mix(col, uC3, smoothstep(0.75, 1.0, v) * 0.85);',
    '  vec3 L = normalize(vec3(-0.45, 0.55, 0.8));',
    '  float diff = dot(n, L) * 0.5 + 0.5;',
    '  col *= 0.8 + 0.32 * diff;',
    '  float glow = pow(max(dot(n, L), 0.0), 6.0);',
    '  col = mix(col, uC3, glow * 0.22);',
    '  float rim = pow(1.0 - n.z, 2.6);',
    '  col = mix(col, mix(uC2, uC3, 0.6), rim * 0.55);',
    '  col += uLevel * 0.05 * uC3;',
    '  col = mix(col, mix(uC2, uC3, 0.7), uLift);',
    '  float g = hash(vec3(floor(gl_FragCoord.xy), floor(uTime * 10.0)));',
    '  col += (g - 0.5) * 0.05;',
    '  float edge = 1.0 - smoothstep(1.0 - 1.6 / uSize, 1.0, r);',
    '  gl_FragColor = vec4(clamp(col, 0.0, 1.0) * edge, edge);',
    '}'
  ].join('\n');
  // A CSS colour as 0..1 red, green and blue.
  var paint = null;
  function rgb3(c) {
    paint = paint || document.createElement('canvas').getContext('2d');
    paint.fillStyle = '#000'; paint.fillStyle = String(c || '').trim() || '#7659FA';
    var v = paint.fillStyle;
    if (v.charAt(0) === '#') return [parseInt(v.slice(1, 3), 16) / 255, parseInt(v.slice(3, 5), 16) / 255, parseInt(v.slice(5, 7), 16) / 255];
    var m = v.match(/[\d.]+/g) || [0, 0, 0];
    return [m[0] / 255, m[1] / 255, m[2] / 255];
  }
  function flowOrb(orb) {
    var cv = document.createElement('canvas'), gl = null;
    try { gl = cv.getContext('webgl', { alpha: true, premultipliedAlpha: true, antialias: false }); } catch (e) {}
    if (!gl) return;
    var sh = function (type, src) { var o = gl.createShader(type); gl.shaderSource(o, src); gl.compileShader(o); return gl.getShaderParameter(o, gl.COMPILE_STATUS) ? o : null; };
    var vs = sh(gl.VERTEX_SHADER, 'attribute vec2 p; void main(){ gl_Position = vec4(p, 0.0, 1.0); }'), fs = sh(gl.FRAGMENT_SHADER, ORB_FRAG);
    if (!vs || !fs) return;
    var prog = gl.createProgram();
    gl.attachShader(prog, vs); gl.attachShader(prog, fs); gl.linkProgram(prog);
    if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) return;
    gl.useProgram(prog);
    var buf = gl.createBuffer();
    gl.bindBuffer(gl.ARRAY_BUFFER, buf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
    var at = gl.getAttribLocation(prog, 'p');
    gl.enableVertexAttribArray(at); gl.vertexAttribPointer(at, 2, gl.FLOAT, false, 0, 0);
    var u = {};
    ['uSize', 'uTime', 'uLevel', 'uSeed', 'uLift', 'uC0', 'uC1', 'uC2', 'uC3'].forEach(function (k) { u[k] = gl.getUniformLocation(prog, k); });
    cv.className = 'lva-gl';
    cv.setAttribute('aria-hidden', 'true');
    orb.appendChild(cv);
    orb.classList.add('is-gl');
    var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    var o = { time: Math.random() * 30, speed: 0.7, level: 0, lift: 0, seed: Math.random() * 10 }, last = 0, n = 0, colors = null, seen = false, still = false;
    function draw() {
      var dpr = Math.min(window.devicePixelRatio || 1, 2), size = Math.max(8, Math.round((orb.offsetWidth || 112) * dpr));
      if (cv.width !== size) { cv.width = size; cv.height = size; }
      if (!colors || n % 30 === 0) {
        var st = getComputedStyle(orb);
        colors = ['--c1', '--c2', '--c3', '--c4'].map(function (k) { return rgb3(st.getPropertyValue(k)); });
      }
      gl.viewport(0, 0, size, size);
      gl.clearColor(0, 0, 0, 0); gl.clear(gl.COLOR_BUFFER_BIT);
      gl.uniform1f(u.uSize, size); gl.uniform1f(u.uTime, o.time); gl.uniform1f(u.uLevel, o.level);
      gl.uniform1f(u.uSeed, o.seed); gl.uniform1f(u.uLift, o.lift);
      gl.uniform3fv(u.uC0, colors[0]); gl.uniform3fv(u.uC1, colors[1]); gl.uniform3fv(u.uC2, colors[2]); gl.uniform3fv(u.uC3, colors[3]);
      gl.drawArrays(gl.TRIANGLES, 0, 3);
    }
    (function tick(now) {
      // Gone with its card (once it was shown): its drawing stops and its context is given back.
      if (orb.isConnected) seen = true;
      else if (seen || n > 600) { var lose = gl.getExtension('WEBGL_lose_context'); if (lose) lose.loseContext(); return; }
      var dt = last ? Math.min(0.05, (now - last) / 1000) : 0.016;
      last = now;
      var voice = Math.max(0, Math.min(1, orb.__lvl || 0)), k = Math.min(1, dt * 8);
      o.level += (voice - o.level) * k;
      o.lift += ((voice > 0.02 ? 0.1 + 0.22 * voice : 0) - o.lift) * k;
      o.speed += ((voice > 0.02 ? 2.2 + 2.6 * voice : 0.9) - o.speed) * Math.min(1, dt * 4);
      o.time += dt * o.speed;
      // Drawn only while it can be seen (the card open); with reduced motion, one still frame.
      if (orb.isConnected && orb.getClientRects().length && (!reduce || !still)) { draw(); still = true; }
      n++;
      requestAnimationFrame(tick);
    })(0);
  }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function hexRgb(h) {
    var m = /^#?([0-9a-f]{6})$/i.exec(String(h || ''));
    if (!m) return null;
    var n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
  }
  // Text on the accent colour: white on a deep colour, ink on a light one.
  function inkOn(h) {
    var c = hexRgb(h);
    if (!c) return '#fff';
    var l = function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * l(c[0]) + 0.7152 * l(c[1]) + 0.0722 * l(c[2]) > 0.42 ? '#16132F' : '#fff';
  }
  function darker(h) {
    var c = hexRgb(h);
    if (!c) return h;
    return 'rgb(' + c.map(function (v) { return Math.round(v * 0.86); }).join(',') + ')';
  }
  function isDarkPage() {
    var pick = function (node) {
      if (!node) return null;
      var c = getComputedStyle(node).backgroundColor;
      var m = c && c.match(/rgba?\(([\d.]+),\s*([\d.]+),\s*([\d.]+)(?:,\s*([\d.]+))?/);
      if (!m || (m[4] !== undefined && +m[4] < 0.5)) return null;
      return (0.2126 * m[1] + 0.7152 * m[2] + 0.0722 * m[3]) / 255 < 0.45;
    };
    var v = pick(document.body);
    if (v === null) v = pick(document.documentElement);
    return v === true;
  }
  function visitorId() {
    try {
      var id = localStorage.getItem('listen_agent_visitor');
      if (!id) { id = Math.random().toString(36).slice(2) + Date.now().toString(36); localStorage.setItem('listen_agent_visitor', id); }
      return id;
    } catch (e) { return ''; }
  }
  function clock(s) { return ('0' + Math.floor(s / 60)).slice(-2) + ':' + ('0' + (s % 60)).slice(-2); }

  /*
   * One button. opts.preview: drawn inside opts.into (the Design tab), with a
   * pretend call instead of a real one.
   */
  function build(cfg, ctx, opts) {
    opts = opts || {};
    var preview = !!opts.preview;
    var host = el('div');
    host.setAttribute(preview ? 'data-listen-agent-preview' : 'data-listen-agent', '');
    var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
    // A constructed sheet where the browser has them (a page whose policy refuses inline styles
    // still shows the card as drawn); a style element otherwise.
    var sheeted = false;
    try {
      if (root.adoptedStyleSheets && window.CSSStyleSheet && CSSStyleSheet.prototype.replaceSync) {
        var sheet = new CSSStyleSheet();
        sheet.replaceSync(CSS);
        root.adoptedStyleSheets = [sheet];
        sheeted = true;
      }
    } catch (e) { sheeted = false; }
    if (!sheeted) {
      var style = el('style');
      style.textContent = CSS;
      root.appendChild(style);
    }
    var box = el('div', 'lva');
    root.appendChild(box);
    (opts.into || document.body).appendChild(host);

    var text, look, states;
    var stateNow = 'idle', call = null, starting = false, muted = false, pendingError = '', open = false;
    // The link page (ListenAgentWidget.page): the card open in the page, never closed.
    var inline = !!opts.inline;
    if (inline) open = true;
    var startedAt = 0, tick = 0, demo = null;
    // The written chat (cfg.channels.chat): the card opens on it, the call beside the name.
    // chat: the open conversation's id, key and address; log: what the card shows, kept for the
    // visit (sessionStorage), so the next page of the website goes on with the same conversation.
    var chatOn = false, callOn = true, chatText = {}, chat = null, sending = false, lastCall = null, log = [];
    // Every line busy: the caller's place in line, then the number they left (waiting, busy, sent).
    var waitPos = 0, sentTo = null;
    var parts = {};

    /*
     * A change of settings reaches a card that is already on the screen (its owner styling it in
     * the Design tab, or a visitor's page reading it again). Most changes need nothing built:
     * the name, the line under it, the button's words, the line before a call, colours, size,
     * corners, font, light or dark and the side are set on the card as it stands (mend). Only a
     * change to its frame (frameOf: everything else, such as its style, icon, photo, chat or
     * calls) draws it again, and then with no entrance: the card and its button are simply there,
     * so nothing fades or blinks while its owner types.
     */
    var MENDED = ['title', 'subtitle', 'label', 'ready_text', 'ready_show', 'accent', 'palette', 'orb_colors', 'colors', 'size', 'radius', 'font', 'theme', 'position', 'background'];
    var framed = null, redrawn = false;
    function frameOf(c) {
      var t = c.text || {}, l = c.look || {}, st = t.states || {}, o = { label: !!t.label, text: {}, states: {}, look: {} }, k;
      for (k in c) if (k !== 'text' && k !== 'look' && k !== 'colors' && k !== 'assets') o[k] = c[k];
      for (k in t) if (k !== 'title' && k !== 'subtitle' && k !== 'label' && k !== 'states') o.text[k] = t[k];
      for (k in st) if (k !== 'idle') o.states[k] = st[k];
      for (k in l) if (MENDED.indexOf(k) < 0) o.look[k] = l[k];
      try { return JSON.stringify(o); } catch (e) { return ''; }
    }
    function mend() {
      var name = text.title || cfg.business || '';
      if (parts.title) parts.title.textContent = text.title || cfg.business || cfg.name || '';
      if (parts.under) parts.under.textContent = (chatOn ? look.subtitle || chatText.online : '') || text.subtitle || '';
      if (parts.panel) parts.panel.setAttribute('aria-label', name);
      if (parts.barTitle) { parts.barTitle.textContent = name; parts.barTitle.parentNode.parentNode.setAttribute('aria-label', name); }
      if (parts.launch) parts.launch.setAttribute('aria-label', text.label || name);
      // The line before a call and whether it shows (a problem being said stays as it is).
      if (stateNow !== 'error' && stateNow !== 'mic') paintState();
      timer();
    }

    function render(next) {
      cfg = next || cfg;
      text = cfg.text || {};
      // Settings a cache kept from before this sentence existed still say it, in the card's
      // language (the same words as agents.network_error).
      if (!text.offline) text.offline = cfg.language === 'en' ? "Couldn't connect. Check your internet connection and try again." : 'تعذّر الاتصال. تحقّق من اتصالك بالإنترنت ثم حاول مرة أخرى.';
      states = text.states || {};
      look = cfg.look || {};
      if (inline && look.style === 'bar') { var asCard = {}; for (var lk in look) asCard[lk] = look[lk]; asCard.style = 'orb'; look = asCard; }
      // How customers reach the agent. Settings from before the chat came have no channels: calls, as before.
      chatText = cfg.chat || {};
      // (The Design tab's preview draws the same card, so the owner styles what visitors get.)
      chatOn = !!(cfg.channels && cfg.channels.chat) && !!cfg.chat;
      callOn = !cfg.channels || cfg.channels.call !== false;
      // With a chat every style is the card (the slim bar has nowhere to write).
      if (chatOn && look.style === 'bar') { var asChat = {}; for (var ck in look) asChat[ck] = look[ck]; asChat.style = 'orb'; look = asChat; }
      var colors = cfg.colors || ['#2A1A8F', '#7659FA', '#C9BEFF', '#F4F1FF'];
      var pageRtl = opts.rtl != null ? !!opts.rtl : (getComputedStyle(document.documentElement).direction === 'rtl' || document.documentElement.dir === 'rtl');
      var side = (look.position === 'start') !== pageRtl ? 'left' : 'right';
      var theme = look.theme === 'dark' || (look.theme !== 'light' && (opts.dark != null ? opts.dark : isDarkPage())) ? 'dark' : 'light';
      var accent = hexRgb(look.accent) ? look.accent : '#7659FA';

      // (Set one by one: the card's own state, open or on a call, stays as it is.)
      box.classList.toggle('is-left', side === 'left');
      box.classList.toggle('is-right', side === 'right');
      box.classList.toggle('is-preview', preview);
      box.classList.toggle('is-inline', inline);
      box.dir = cfg.dir === 'rtl' ? 'rtl' : 'ltr';
      box.lang = cfg.language === 'en' ? 'en' : 'ar';
      box.setAttribute('data-theme', theme);
      box.setAttribute('data-style', look.style || 'orb');
      box.setAttribute('data-size', look.size || 'm');
      box.setAttribute('data-radius', look.radius || 'round');
      box.setAttribute('data-font', look.font || 'system');
      box.style.setProperty('--side', side);
      box.style.setProperty('--a', accent);
      box.style.setProperty('--a-2', darker(accent));
      box.style.setProperty('--a-ink', inkOn(accent));
      box.style.setProperty('--site-font', opts.siteFont || getComputedStyle(document.body).fontFamily || 'inherit');
      if (preview && opts.into) {
        var btnH = { s: 44, m: 52, l: 60 }[look.size] || 52;
        box.style.setProperty('--room', Math.max(300, (opts.into.clientHeight || 580) - btnH - 48) + 'px');
      }
      ['--c1', '--c2', '--c3', '--c4'].forEach(function (v, i) { box.style.setProperty(v, colors[i] || colors[colors.length - 1]); });
      // The same frame as the card on the screen: its words and look are set on it, nothing is built.
      var frame = frameOf(cfg), same = framed !== null && frame !== '' && frame === framed && !!parts.launch;
      redrawn = framed !== null;
      framed = frame;
      if (same) { redrawn = false; mend(); return; }
      box.innerHTML = '';
      parts = {};
      var bar = look.style === 'bar';

      // The voice: one orb, or the waves.
      function voice(small) {
        if (look.style === 'waves') {
          var w = el('span', 'lva-wave');
          w.setAttribute('aria-hidden', 'true');
          var n = small ? 5 : WAVE.length;
          for (var b = 0; b < n; b++) {
            var i = el('i');
            var k = small ? [0.4, 0.75, 1, 0.75, 0.4][b] : WAVE[b];
            i.style.setProperty('--rest', (small ? 5 + 12 * k : 8 + 22 * k).toFixed(1) + 'px');
            i.__k = k;
            w.appendChild(i);
          }
          return w;
        }
        var wrap = el('span', 'lva-orbwrap');
        wrap.setAttribute('aria-hidden', 'true');
        var rings = el('span', 'lva-rings');
        rings.appendChild(el('i')); rings.appendChild(el('i'));
        wrap.appendChild(rings);
        wrap.appendChild(el('i', 'lva-spin'));
        var orbEl = el('i', 'lva-orb');
        wrap.appendChild(orbEl);
        if (!small) flowOrb(orbEl);
        if (!small) {
          var ring = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
          ring.setAttribute('class', 'lva-ring');
          ring.setAttribute('viewBox', '0 0 120 120');
          ring.innerHTML = '<circle class="t" cx="60" cy="60" r="58"/><circle class="p" cx="60" cy="60" r="58" pathLength="100"/>';
          wrap.appendChild(ring);
        }
        return wrap;
      }

      // The chat card: the name with the call button beside it, a call's bar, the conversation, the box to write in.
      if (!bar && chatOn) {
        var cpanel = el('div', 'lva-panel is-chat');
        parts.panel = cpanel;
        cpanel.id = 'lva-panel';
        cpanel.setAttribute('role', 'dialog');
        cpanel.setAttribute('aria-label', text.title || cfg.business || '');
        var chead = el('div', 'lva-head');
        var cwho = el('div', 'lva-who');
        // The name and the line under it sit on the card's side; each is read in its own
        // direction (an English name on an Arabic card, and the other way round).
        var ctitle = el('strong');
        parts.title = el('bdi', '', text.title || cfg.business || cfg.name);
        ctitle.appendChild(parts.title);
        cwho.appendChild(ctitle);
        var conline = el('small');
        conline.appendChild(el('i'));
        // The owner's own line under the name (Design: "Line under the title"), else "Available now".
        parts.under = el('bdi', '', look.subtitle || chatText.online || text.subtitle || '');
        conline.appendChild(parts.under);
        cwho.appendChild(conline);
        var cphoto = look.photo !== false && cfg.avatar && (/^https:\/\//.test(cfg.avatar) || (ctx.origin && cfg.avatar.indexOf(ctx.origin + '/') === 0)) ? cfg.avatar : null;
        if (cphoto) { var cface = el('span', 'lva-face'); var cimg = el('img'); cimg.alt = ''; cimg.src = cphoto; cface.appendChild(cimg); chead.appendChild(cface); }
        chead.appendChild(cwho);
        if (callOn) {
          // One round button: call, then hang up.
          parts.call = el('button', 'lva-hcall');
          parts.call.type = 'button';
          parts.callIcon = el('span');
          parts.callIcon.style.display = 'contents';
          parts.callLabel = el('span', 'lva-sr', chatText.call || text.start);
          parts.call.appendChild(parts.callIcon); parts.call.appendChild(parts.callLabel);
          parts.call.addEventListener('click', toggleCall);
          chead.appendChild(parts.call);
        }
        var cclose = el('button', 'lva-x');
        cclose.type = 'button';
        cclose.setAttribute('aria-label', text.close || 'Close');
        cclose.innerHTML = ICONS.close;
        cclose.addEventListener('click', function () { setOpen(false); });
        if (!inline) chead.appendChild(cclose);
        // A call: its voice, what it is doing, its time; while every line is busy, the caller's place.
        parts.callBox = el('div', 'lva-callbar');
        var cbar = el('div');
        var crow = el('div', 'lva-cbrow');
        var cviz = el('span', 'lva-cbviz');
        parts.voice = voice(true);
        cviz.appendChild(parts.voice);
        parts.state = el('p', 'lva-cbstate', '');
        parts.state.setAttribute('aria-live', 'polite');
        var cpill = el('span', 'lva-pill');
        cpill.appendChild(el('i'));
        parts.pillTime = el('span', '', '00:00');
        cpill.appendChild(parts.pillTime);
        crow.appendChild(cviz); crow.appendChild(parts.state); crow.appendChild(cpill);
        parts.pos = el('span', 'lva-pos');
        parts.pos.hidden = true;
        parts.pos.appendChild(el('i'));
        parts.posText = el('span');
        parts.pos.appendChild(parts.posText);
        parts.sub = el('p', 'lva-sub');
        parts.leave = leaveButton();
        parts.leave.hidden = true;
        [crow, parts.pos, parts.sub, parts.leave].forEach(function (n) { cbar.appendChild(n); });
        parts.callBox.appendChild(cbar);
        parts.slot = el('div', 'lva-slot');
        parts.slot.hidden = true;
        parts.lines = el('div', 'lva-lines');
        parts.lines.addEventListener('scroll', function () {
          var box = parts.lines;
          if (!box || Date.now() - (box.__auto || 0) < 800) return;
          box.__pinned = box.scrollHeight - box.scrollTop - box.clientHeight < 40;
        }, { passive: true });
        parts.lines.setAttribute('role', 'log');
        parts.lines.setAttribute('aria-live', 'polite');
        parts.form = el('form', 'lva-compose');
        parts.form.setAttribute('novalidate', '');
        parts.input = el('textarea');
        parts.input.rows = 1;
        parts.input.dir = 'auto';
        parts.input.maxLength = Math.max(100, Number(chatText.max_chars) || 1000);
        parts.input.placeholder = chatText.placeholder || '';
        parts.input.setAttribute('aria-label', chatText.placeholder || '');
        parts.input.setAttribute('enterkeyhint', 'send');
        // The Design tab's preview shows the box; nothing is written or sent from it.
        if (preview) { parts.input.readOnly = true; parts.input.tabIndex = -1; }
        parts.send = el('button', 'lva-send');
        parts.send.type = 'submit';
        parts.send.disabled = true;
        parts.send.setAttribute('aria-label', chatText.send || 'Send');
        parts.send.innerHTML = ICONS.send;
        parts.form.appendChild(parts.input); parts.form.appendChild(parts.send);
        parts.input.addEventListener('input', roomToWrite);
        // Enter sends (the key is labelled "send" on a phone); Shift+Enter starts a new line, and
        // an Enter that only picks a word while composing (Arabic, Chinese, Japanese keyboards) does nothing.
        parts.input.addEventListener('keydown', function (e) {
          if (e.key !== 'Enter' || e.shiftKey || e.isComposing || e.keyCode === 229) return;
          e.preventDefault();
          sendChat();
        });
        // Pressing send never takes the keyboard away: the box keeps its focus.
        parts.send.addEventListener('pointerdown', function (e) { e.preventDefault(); });
        parts.form.addEventListener('submit', function (e) { e.preventDefault(); sendChat(); });
        [chead, parts.callBox, parts.slot, parts.lines, parts.form, powered()].forEach(function (n) { cpanel.appendChild(n); });
        box.appendChild(cpanel);
        showChat();
      }

      // The card (orb and waves).
      if (!bar && !chatOn) {
        var panel = el('div', 'lva-panel');
        parts.panel = panel;
        panel.id = 'lva-panel';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', text.title || cfg.business || '');
        var head = el('div', 'lva-head');
        var who = el('div', 'lva-who');
        var title = el('strong');
        parts.title = el('bdi', '', text.title || cfg.business || cfg.name);
        title.appendChild(parts.title);
        who.appendChild(title);
        var under = el('small');
        parts.under = el('bdi', '', text.subtitle || '');
        under.appendChild(parts.under);
        who.appendChild(under);
        var pill = el('span', 'lva-pill');
        pill.appendChild(el('i'));
        parts.pillTime = el('span', '', '00:00');
        pill.appendChild(parts.pillTime);
        var close = el('button', 'lva-x');
        close.type = 'button';
        close.setAttribute('aria-label', text.close || 'Close');
        close.innerHTML = ICONS.close;
        close.addEventListener('click', function () { setOpen(false); });
        // The agent's photo next to its name (an https or Listen address only).
        var photo = look.photo !== false && cfg.avatar && (/^https:\/\//.test(cfg.avatar) || (ctx.origin && cfg.avatar.indexOf(ctx.origin + '/') === 0)) ? cfg.avatar : null;
        if (photo) { var face = el('span', 'lva-face'); var img = el('img'); img.alt = ''; img.src = photo; face.appendChild(img); head.appendChild(face); }
        head.appendChild(who); head.appendChild(pill); head.appendChild(close);
        var stage = el('div', 'lva-stage');
        parts.voice = voice(false);
        stage.appendChild(parts.voice);
        parts.state = el('p', 'lva-state', states.idle || '');
        parts.state.setAttribute('aria-live', 'polite');
        parts.lines = el('div', 'lva-lines');
        // The chat follows the newest line until the caller scrolls up to read (not while it scrolls itself).
        parts.lines.addEventListener('scroll', function () {
          var box = parts.lines;
          if (!box || Date.now() - (box.__auto || 0) < 800) return;
          box.__pinned = box.scrollHeight - box.scrollTop - box.clientHeight < 40;
        }, { passive: true });
        parts.lines.setAttribute('aria-live', 'polite');
        parts.lines.hidden = look.captions === false;
        // One button: start, then hang up (no mute: a caller who is done simply ends the call).
        var buttons = el('div', 'lva-buttons');
        parts.call = el('button', 'lva-call');
        parts.call.type = 'button';
        parts.callIcon = el('span');
        parts.callIcon.style.display = 'contents';
        parts.callLabel = el('span', '', text.start);
        parts.call.appendChild(parts.callIcon); parts.call.appendChild(parts.callLabel);
        parts.call.addEventListener('click', toggleCall);
        buttons.appendChild(parts.call);
        // Every line busy: the caller's place under the line, and a way to leave a number instead.
        parts.pos = el('span', 'lva-pos');
        parts.pos.hidden = true;
        parts.pos.appendChild(el('i'));
        parts.posText = el('span');
        parts.pos.appendChild(parts.posText);
        parts.sub = el('p', 'lva-sub');
        parts.leave = leaveButton();
        parts.leave.hidden = true;
        buttons.insertBefore(parts.leave, buttons.firstChild);
        // The call (or the wait), or in its place the form to leave a number and the thanks.
        parts.callBox = el('div', 'lva-callview');
        [stage, parts.pos, parts.state, parts.sub, parts.lines, buttons].forEach(function (n) { parts.callBox.appendChild(n); });
        parts.slot = el('div', 'lva-slot');
        parts.slot.hidden = true;
        [head, parts.callBox, parts.slot, powered()].forEach(function (n) { panel.appendChild(n); });
        box.appendChild(panel);
      }

      // The button.
      var dock = el('div', 'lva-dock');
      var round = look.shape === 'round' || !text.label;
      var launch = el('button', 'lva-launch' + (round ? ' is-round' : ''));
      launch.type = 'button';
      // Drawn again: it is already there, so it does not arrive a second time (nor its ring).
      if (redrawn) launch.classList.add('is-there');
      launch.setAttribute('aria-label', text.label || text.title || cfg.business || '');
      if (!bar) { launch.setAttribute('aria-expanded', open ? 'true' : 'false'); launch.setAttribute('aria-controls', 'lva-panel'); }
      var ico = el('span', 'lva-ico');
      // With calls switched off the card is a chat and nothing on it says "call": the button's
      // phone, microphone or headset becomes a chat bubble (the orb, the brand's own mark, stays).
      var launchIcon = look.icon === 'orb' ? 'orb' : (chatOn && !callOn ? 'chat' : (ICONS[look.icon] ? look.icon : 'phone'));
      ico.setAttribute('data-icon', launchIcon);
      if (launchIcon === 'orb') { ico.classList.add('is-orb'); ico.appendChild(el('i', 'lva-mini')); }
      else ico.innerHTML = ICONS[launchIcon];
      var eq = el('span', 'lva-eq');
      eq.appendChild(el('i')); eq.appendChild(el('i')); eq.appendChild(el('i'));
      ico.appendChild(eq);
      launch.appendChild(ico);
      parts.launchLabel = el('span', '', text.label || '');
      if (!round) launch.appendChild(parts.launchLabel);
      launch.addEventListener('click', function () {
        if (bar) toggleCall(); else setOpen(!open);
      });
      launch.addEventListener('pointerenter', function () { if (!preview && callOn) loadCall().catch(function () {}); }, { once: true });
      dock.appendChild(launch);
      parts.launch = launch;

      // The slim bar: the button becomes the call.
      if (bar) {
        var b = el('div', 'lva-bar');
        b.setAttribute('role', 'group');
        b.setAttribute('aria-label', text.title || cfg.business || '');
        var viz = el('span', 'lva-viz');
        parts.voice = voice(true);
        viz.appendChild(parts.voice);
        var info = el('span', 'lva-barinfo');
        parts.barTitle = el('b', '', text.title || cfg.business || '');
        parts.barTitle.dir = 'auto';
        parts.barState = el('span', '', states.connecting || '');
        parts.barState.setAttribute('aria-live', 'polite');
        info.appendChild(parts.barTitle); info.appendChild(parts.barState);
        var end = el('button', 'lva-end');
        end.type = 'button';
        end.setAttribute('aria-label', text.end || 'End');
        end.innerHTML = ICONS.end;
        end.addEventListener('click', toggleCall);
        b.appendChild(viz); b.appendChild(info); b.appendChild(end);
        dock.appendChild(b);
        // Above the bar: a problem, the caller's place in line, or the form to leave a number.
        parts.tip = el('div', 'lva-bartip');
        parts.tip.hidden = true;
        parts.tipText = el('span');
        parts.tipText.setAttribute('aria-live', 'polite');
        parts.leave = leaveButton();
        parts.leave.hidden = true;
        parts.slot = el('div', 'lva-slot');
        parts.slot.hidden = true;
        parts.tip.appendChild(parts.tipText); parts.tip.appendChild(parts.leave); parts.tip.appendChild(parts.slot);
        dock.appendChild(parts.tip);
        // The business's own links, when the caller asks for them (the bar has no chat to write them in).
        parts.barLinks = el('div', 'lva-bartip lva-barlinks');
        parts.barLinks.hidden = true;
        parts.barLinksBody = el('div');
        var shut = el('button', 'lva-x');
        shut.type = 'button';
        shut.setAttribute('aria-label', text.close || 'Close');
        shut.innerHTML = ICONS.close;
        shut.addEventListener('click', function () { parts.barLinks.hidden = true; });
        parts.barLinks.appendChild(parts.barLinksBody); parts.barLinks.appendChild(shut);
        dock.appendChild(parts.barLinks);
      }
      box.appendChild(dock);
      box.classList.toggle('is-open', open && !bar);
      paintState();
      if (inline && cfg.available === false && parts.call) {
        parts.call.disabled = true;
        if (parts.state) { parts.state.hidden = false; parts.state.textContent = text.paused || ''; }
      }
      // What is written from here on arrives as it always does.
      redrawn = false;
    }

    function linkButton(label, onClick) {
      var b = el('button', 'lva-call is-quiet', label || '');
      b.type = 'button';
      b.addEventListener('click', onClick);
      return b;
    }
    function leaveButton() {
      var b = el('button', 'lva-call lva-leave');
      b.type = 'button';
      b.innerHTML = ICONS.callback;
      b.appendChild(el('span', '', lineText().leave || ''));
      b.addEventListener('click', leaveNumber);
      return b;
    }
    function powered() {
      var a = el('a', 'lva-powered', text.powered || 'Powered by Listen');
      a.href = (ctx.origin || '') + '/';
      a.target = '_blank';
      a.rel = 'noopener';
      return a;
    }

    function setOpen(v) {
      if (look.style === 'bar' || inline) return;
      open = v;
      box.classList.toggle('is-open', v);
      parts.launch.setAttribute('aria-expanded', v ? 'true' : 'false');
      if (v) refreshCard(false, 4000);
      // The greeting arrives once the card has opened.
      if (v) setTimeout(greetSoon, 260);
      // The chat card: straight to writing where there is a keyboard (on a phone that would open it over the card).
      if (v && chatOn) { setTimeout(function () { if (!preview && window.matchMedia && matchMedia('(pointer:fine)').matches && parts.input) parts.input.focus(); follow(true); }, 80); }
      else if (v) setTimeout(function () { if (!preview && parts.call) parts.call.focus(); }, 60); else if (!preview) parts.launch.focus();
      timer();
    }
    root.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) setOpen(false); });

    function live() { return stateNow === 'connecting' || stateNow === 'listening' || stateNow === 'speaking'; }

    function paintState(message) {
      var on = live(), waiting = stateNow === 'waiting', form = stateNow === 'busy' || stateNow === 'sent';
      var msg = message || (stateNow === 'mic' ? text.mic : waiting ? (lineText().waiting || '') : endedText() || states[stateNow] || '');
      // Before and after a call the owner may hide the line under the orb (look.ready_show).
      // (Why a call ended at its time limit is always said: it is news, not the line that waits for a call.)
      var quiet = !on && !waiting && stateNow !== 'error' && stateNow !== 'mic' && !message && look.ready_show === false && !timeUp();
      box.classList.toggle('is-live', on);
      box.classList.toggle('is-waiting', waiting);
      box.classList.toggle('is-connecting', stateNow === 'connecting');
      box.classList.toggle('is-speaking', stateNow === 'speaking');
      box.classList.toggle('is-barlive', look.style === 'bar' && (on || waiting || form || stateNow === 'error' || stateNow === 'mic'));
      // The chat card: a call's bar is open while there is a call (or a wait) to show, and writing
      // waits for the call to end (one conversation at a time, spoken or written).
      box.classList.toggle('is-oncall', chatOn && (on || waiting));
      if (chatOn && parts.input) { parts.input.disabled = on || waiting; parts.form.classList.toggle('is-off', on || waiting); if (parts.send) parts.send.disabled = on || waiting || sending || !parts.input.value.replace(/\s+/g, ''); }
      if (parts.state) {
        parts.state.hidden = quiet;
        parts.state.textContent = quiet ? '' : msg;
        parts.state.classList.toggle('is-error', stateNow === 'error' || stateNow === 'mic');
      }
      if (parts.pos) { parts.pos.hidden = !waiting; parts.posText.textContent = waiting ? waitText() : ''; }
      if (parts.sub) parts.sub.textContent = waiting ? (lineText().hold || '') : (timeUp() && !message && endedFor >= 1 && text.lasted ? String(text.lasted).replace(':time', clock(endedFor)) : '');
      if (parts.leave) parts.leave.hidden = !waiting;
      if (parts.callBox) parts.callBox.hidden = form;
      if (parts.slot) parts.slot.hidden = !form;
      if (parts.call) {
        // While waiting the button quietly gives up the wait; "leave my number" is the main way on.
        parts.call.classList.toggle('is-live', on);
        parts.call.classList.toggle('is-quiet', waiting);
        parts.callLabel.textContent = waiting ? (lineText().cancel || text.end) : on ? text.end : (timeUp() && text.again) || text.start;
        parts.callIcon.innerHTML = waiting ? '' : on ? ICONS.end : ICONS.phone;
        // The chat card's round button has no words to show: hang up is its icon while waiting too.
        if (chatOn) {
          if (waiting) parts.callIcon.innerHTML = ICONS.end;
          if (!on && !waiting) parts.callLabel.textContent = chatText.call || text.start;
        }
      }
      if (parts.barState) parts.barState.textContent = on && startedAt && stateNow !== 'connecting' ? timeText() : (form ? '' : msg);
      if (parts.tip) {
        var err = stateNow === 'error' || stateNow === 'mic';
        parts.tip.hidden = !(err || waiting || form);
        parts.tip.classList.toggle('is-error', err);
        parts.tipText.hidden = form;
        parts.tipText.textContent = err ? msg : waiting ? waitText() : '';
      }
    }
    function lineText() { return (text && text.lines) || {}; }
    function backText() { return (text && text.callback) || {}; }
    // "You're next", or how many callers are ahead (the words for 1 to 10 come ready, Arabic plurals too).
    function waitText() {
      var L = lineText(), ahead = L.ahead || {}, k = Math.max(0, waitPos - 1);
      if (k < 1) return L.next || '';
      return ahead[k] || String(ahead.many || '').replace(':count', k);
    }
    function leaveNumber() {
      if (call && call.giveUp) call.giveUp(); else setState('busy');
    }

    // Still busy (or the caller would rather not wait): their name and number, so the business calls back.
    function showForm() {
      var B = backText();
      parts.slot.innerHTML = '';
      var f = el('form', 'lva-form');
      f.noValidate = true;
      var name = field(B.name, 'text', 'name', 80), phone = field(B.phone, 'tel', 'tel', 24);
      phone.input.dir = 'ltr';
      phone.input.inputMode = 'tel';
      phone.input.required = true;
      var err = el('p', 'lva-err');
      err.hidden = true;
      err.setAttribute('role', 'alert');
      var send = el('button', 'lva-call', B.send || '');
      send.type = 'submit';
      var bad = function (m, onPhone) {
        err.textContent = m || '';
        err.hidden = !m;
        send.disabled = false;
        send.textContent = B.send || '';
        phone.input.setAttribute('aria-invalid', onPhone ? 'true' : 'false');
        if (onPhone) phone.input.focus();
      };
      f.addEventListener('submit', function (e) {
        e.preventDefault();
        var number = phone.input.value.trim(), who = name.input.value.trim();
        if ((number.match(/[0-9٠-٩۰-۹]/g) || []).length < 6) { bad(B.invalid_phone, true); return; }
        send.disabled = true;
        send.textContent = B.sending || '';
        err.hidden = true;
        fetch(ctx.origin + '/agent-api/callbacks', {
          method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
          body: JSON.stringify(ctx.slug ? { slug: ctx.slug, visitor: visitorId(), name: who, phone: number } : { key: ctx.key, visitor: visitorId(), name: who, phone: number }),
        }).then(function (r) {
          return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok && d.ok, d: d || {} }; });
        }).then(function (res) {
          if (!res.ok) { bad(res.d.message || B.not_now, res.d.error === 'phone'); return; }
          sentTo = { name: who, phone: res.d.phone || number };
          setState('sent');
        }, function () { bad(B.not_now); });
      });
      [name.label, phone.label, err, send].forEach(function (n) { f.appendChild(n); });
      [el('h3', '', B.title || ''), el('p', '', B.text || ''), f, linkButton(B.again, function () { setState('idle'); toggleCall(); })]
        .forEach(function (n) { parts.slot.appendChild(n); });
      if (look.style !== 'bar' && !open) setOpen(true);
      setTimeout(function () { name.input.focus(); }, 90);
    }
    function field(label, type, autocomplete, max) {
      var l = el('label', 'lva-field');
      var input = el('input');
      input.type = type;
      input.autocomplete = autocomplete;
      input.maxLength = max;
      if (type === 'text') input.dir = 'auto';
      l.appendChild(el('span', '', label || ''));
      l.appendChild(input);
      return { label: l, input: input };
    }
    function showSent() {
      var B = backText();
      parts.slot.innerHTML = '';
      var mark = el('span', 'lva-tick');
      mark.innerHTML = ICONS.check;
      var title = sentTo && sentTo.name ? String(B.sent_title_named || B.sent_title || '').replace(':name', sentTo.name) : (B.sent_title || '');
      var h = el('h3', '', title);
      h.dir = 'auto';
      // ":business will call you back on :phone.", the number kept left to right.
      var p = el('p'), words = String(B.sent_text || '').split(':phone');
      p.appendChild(document.createTextNode(words[0] || ''));
      if (words.length > 1) {
        var num = el('bdi', '', sentTo ? sentTo.phone : '');
        num.dir = 'ltr';
        p.appendChild(num);
        p.appendChild(document.createTextNode(words[1] || ''));
      }
      var done = el('button', 'lva-call', B.close || text.close || '');
      done.type = 'button';
      done.addEventListener('click', function () {
        if (look.style === 'bar') { setState('idle'); return; }
        setOpen(false);
        setTimeout(function () { if (stateNow === 'sent') setState('idle'); }, 450);
      });
      [mark, h, p, done].forEach(function (n) { parts.slot.appendChild(n); });
      setTimeout(function () { done.focus(); }, 60);
    }
    var endedFor = 0;
    // The call's time limit: when it ends (set once the agent has warned the caller, so the timer
    // counts down from there), and why the last call ended ("limit": its time was up).
    var endsAt = 0, endedWhy = '';
    function elapsed() { return startedAt ? Math.max(0, Math.floor((Date.now() - startedAt) / 1000)) : 0; }
    function leftNow() { return endsAt ? Math.max(0, Math.ceil((endsAt - Date.now()) / 1000)) : 0; }
    // "Ends in 00:29" while the last half minute runs (a card cached before these words came keeps the plain timer).
    function ending() { return live() && endsAt > 0 && !!text.ends_in && leftNow() <= endsLead; }
    function timeUp() { return stateNow === 'ended' && endedWhy === 'limit' && !!text.ended_limit; }
    // "Call ended after 01:24", in place of "Call ended", once a call that was answered is over;
    // "The call's time is up" when it reached its limit (its length goes on the line under it).
    function endedText() {
      if (timeUp()) return text.ended_limit;
      return stateNow === 'ended' && endedFor >= 1 && text.ended_after ? String(text.ended_after).replace(':time', clock(endedFor)) : '';
    }
    function setState(s, message) {
      if (s === 'error' && !message && pendingError) message = pendingError;
      // The internet dropped during the call: said in the card's language, not "something went wrong".
      if (s === 'error' && !message && typeof navigator !== 'undefined' && navigator.onLine === false) message = text.offline || '';
      if (s !== 'error') pendingError = '';
      var was = live(), before = stateNow;
      // How long the call that just ended lasted, said with "Call ended" until the next one.
      endedFor = s === 'ended' ? elapsed() : 0;
      stateNow = s;
      // The agent's dots: while it speaks, and a moment after (its words can follow its voice).
      if (s === 'speaking') showTyping();
      else if (s === 'listening') hideTyping(4500);
      else hideTyping(0);
      if (live() && !was) {
        startedAt = 0;
        endsAt = 0;
        endedWhy = '';
        clearInterval(tick);
        tick = setInterval(timer, 1000);
      }
      if (s === 'idle') endedWhy = '';
      if ((s === 'listening' || s === 'speaking') && !startedAt) startedAt = Date.now();
      if (chatOn && (s === 'listening' || s === 'speaking') && !callNoted) { callNoted = true; chatNote(chatText.call_started || ''); }
      if (s === 'busy' && before !== 'busy') showForm();
      if (s === 'sent') showSent();
      // Waiting for a line is part of the call (it can still be given up); after it, all is reset.
      if (!live() && s !== 'waiting') {
        clearInterval(tick);
        startedAt = 0;
        call = null;
        muted = false;
        level(0, 0);
        if (look.style === 'bar' && (s === 'ended' || s === 'idle')) setTimeout(function () { if (!live()) { box.classList.remove('is-barlive'); } }, 900);
      }
      paintState(message);
      timer();
      // The chat card has no place of its own for a call that is over or failed: it is said in
      // the conversation (why it ended, how long it was), and the card is ready again.
      if (chatOn && (s === 'ended' || s === 'error' || s === 'mic') && before !== s) {
        var said = s === 'ended'
          ? (timeUp() ? text.ended_limit + (endedFor >= 1 && text.lasted ? ' · ' + String(text.lasted).replace(':time', clock(endedFor)) : '') : (endedText() || chatText.call_ended || states.ended || ''))
          : (message || (s === 'mic' ? text.mic : states.error) || '');
        if (said) chatNote(said, s !== 'ended');
        stateNow = 'idle';
        endedFor = 0;
        paintState();
        timer();
      }
      // A call that could not start (the owner switched calls off a moment ago) or has ended:
      // the card is read again, so a button that no longer works is not left on it.
      if ((s === 'error' || s === 'ended') && before !== s) setTimeout(function () { refreshCard(true); }, s === 'error' ? 1600 : 400);
    }
    // The call's time as it shows: counting up, or "Ends in 00:29" through its last half minute.
    function timeText() { return ending() ? String(text.ends_in).replace(':time', clock(leftNow())) : clock(elapsed()); }
    function timer() {
      var t = timeText();
      if (parts.pillTime) parts.pillTime.textContent = t;
      if (parts.pillTime && parts.pillTime.parentNode) parts.pillTime.parentNode.classList.toggle('is-ending', ending());
      if (live() && startedAt) {
        if (parts.launchLabel && !open) parts.launchLabel.textContent = t;
        if (parts.barState && stateNow !== 'connecting') parts.barState.textContent = t;
      } else if (parts.launchLabel) parts.launchLabel.textContent = text.label || '';
    }

    // The voice level (0..1) moves the orb or the waves; the caller's voice moves them gently.
    function level(a, c) {
      a = Math.min(1, a || 0); c = Math.min(1, c || 0);
      var v = parts.voice;
      if (!v) return;
      if (look.style !== 'waves') {
        var orbEl = v.querySelector('.lva-orb');
        if (orbEl) { orbEl.style.setProperty('--s', (1 + a * 0.12 + c * 0.04).toFixed(3)); orbEl.__lvl = Math.max(a, c * 0.35); }
        return;
      }
      var bars = v.children, t = Date.now() / 95, small = look.style === 'bar';
      var lvl = Math.max(a, c * 0.5);
      for (var i = 0; i < bars.length; i++) {
        var k = bars[i].__k || 0.5;
        if (!live() || lvl < 0.01) { bars[i].style.height = ''; continue; }
        var h = (small ? 5 + 12 * k : 8 + 22 * k) + lvl * (small ? 18 : 62) * k * (0.55 + 0.45 * Math.abs(Math.sin(t + i * 1.7)));
        bars[i].style.height = h.toFixed(1) + 'px';
      }
    }
    /*
     * The chat changes without jumps: its height moves smoothly to the new one (to its most, then
     * it scrolls), and it follows the newest line unless the caller scrolled up to read.
     */
    var typing = null, typingOff = 0, endsLead = 30, callNoted = false;
    function smoothly(change) {
      var box = parts.lines;
      if (!box) { change(); return; }
      var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
      var follow = box.__pinned !== false;
      // What shows now (also in the middle of the last change), then the height the change needs.
      var before = box.offsetHeight;
      clearTimeout(box.__grow);
      box.style.transition = 'none';
      box.style.height = '';
      change();
      var after = box.offsetHeight;
      if (!reduce && after !== before) {
        box.style.height = before + 'px';
        void box.offsetHeight;
        box.style.transition = 'height .32s ' + EASE;
        box.style.height = after + 'px';
        box.__grow = setTimeout(function () { box.style.height = ''; box.style.transition = ''; }, 360);
      } else {
        box.style.transition = '';
      }
      if (follow) {
        box.__auto = Date.now();
        box.__pinned = true;
        if (reduce || !box.scrollTo) box.scrollTop = box.scrollHeight;
        else box.scrollTo({ top: box.scrollHeight, behavior: 'smooth' });
      }
    }
    // "Show what is said during the call" switched off (Design): a call's words are not written.
    // In the chat card that is about the call only: what is written in the chat always shows.
    function unwritten() { return look.captions === false && (!chatOn || live() || stateNow === 'waiting'); }
    // Three dots in the agent's bubble while it speaks; its words take their place.
    function showTyping() {
      clearTimeout(typingOff);
      // Not under words already coming (a short pause in the voice), only before a line starts.
      if (typing || liveView || !parts.lines || unwritten() || parts.lines.hidden) return;
      smoothly(function () {
        typing = el('div', 'lva-line is-agent is-typing');
        typing.setAttribute('aria-hidden', 'true');
        typing.innerHTML = '<i></i><i></i><i></i>';
        parts.lines.appendChild(typing);
      });
    }
    function hideTyping(later) {
      clearTimeout(typingOff);
      if (!typing) return;
      // The agent's line can come a moment after its voice ends (written again, or after the caller's).
      if (later) { typingOff = setTimeout(function () { hideTyping(false); }, later); return; }
      var dots = typing;
      typing = null;
      smoothly(function () { if (dots.parentNode) dots.parentNode.removeChild(dots); });
    }
    // The agent's words as it says them (onWords): the dots become its bubble, which grows a word at
    // a time; its turn (onTurn, t.live) ends it in place. A dropped line (wrong language) goes away.
    var liveView = null;
    function addWords(node, from, to) {
      if (to.indexOf(from) !== 0 || !from) { node.textContent = to; return; }
      if (to.length > from.length) node.appendChild(el('span', 'lva-w', to.slice(from.length)));
    }
    function words(w) {
      if (!parts.lines || unwritten()) return;
      if (w.gone) {
        if (liveView && liveView.n === w.n) {
          var old = liveView.el;
          liveView = null;
          smoothly(function () { if (old.parentNode) old.parentNode.removeChild(old); });
        }
        return;
      }
      smoothly(function () {
        if (!liveView || liveView.n !== w.n) {
          var n = typing;
          typing = null;
          clearTimeout(typingOff);
          if (n) n.innerHTML = '';
          else { n = el('div'); parts.lines.appendChild(n); }
          n.className = 'lva-line is-agent';
          n.dir = 'auto';
          // Read out once it is whole (its turn), not word by word.
          n.setAttribute('aria-hidden', 'true');
          liveView = { n: w.n, el: n, text: '' };
        }
        addWords(liveView.el, liveView.text, w.text);
        liveView.text = w.text;
      });
    }
    // The caller's line from the moment they start it (onHear): dots in their bubble while they speak
    // and while it is written again from their voice (onHold), in its place, until its words come with
    // its turn. A line that came to nothing takes its dots away. A line said before the agent's answer
    // that is coming now (its words came late: before) goes above that answer.
    var hearing = null;
    function hear(on, before) {
      if (!parts.lines || unwritten()) return;
      if (!on) {
        var old = hearing;
        hearing = null;
        if (old) smoothly(function () { if (old.parentNode) old.parentNode.removeChild(old); });
        return;
      }
      if (hearing) return;
      // They started speaking now: after everything said before (an answer they talk over included).
      smoothly(function () {
        var n = el('div', 'lva-line is-caller is-typing');
        n.setAttribute('aria-hidden', 'true');
        n.innerHTML = '<i></i><i></i><i></i>';
        var next = before && ((liveView && liveView.el) || typing);
        if (next && next.parentNode === parts.lines) parts.lines.insertBefore(n, next); else parts.lines.appendChild(n);
        hearing = n;
      });
    }
    // Their words as they say them (onHearWords): the dots give way to them, a word at a time.
    function hearWords(text) {
      if (!parts.lines || unwritten() || parts.lines.hidden) return;
      if (!hearing) hear(true);
      smoothly(function () {
        var n = hearing;
        if (!n) return;
        if (n.className.indexOf('is-typing') >= 0) { n.className = 'lva-line is-caller'; n.dir = 'auto'; n.textContent = ''; n.__text = ''; }
        addWords(n, n.__text || '', text);
        n.__text = text;
      });
    }
    function hold(t) {
      if (t.role !== 'caller') return;
      if (!hearing) hear(true);
      t.view = hearing;
      hearing = null;
    }
    function line(t) {
      if (!parts.lines || unwritten()) return;
      smoothly(function () {
        var n;
        if (t.role === 'caller' && !t.view && hearing) { t.view = hearing; hearing = null; }
        if (t.view && t.view.parentNode === parts.lines) {
          // Its place was kept (onHold): the dots give way to its words.
          n = t.view;
          n.className = 'lva-line is-' + t.role;
          n.removeAttribute('aria-hidden');
          // Words already there (as they were said): the line carries on from them, or is written anew.
          if (n.__text && t.text.indexOf(n.__text) === 0) addWords(n, n.__text, t.text);
          else { n.textContent = ''; n.appendChild(el('span', 'lva-w', t.text)); }
          n.__text = '';
        } else if (t.role === 'agent' && t.live && liveView && liveView.n === t.live) {
          // Shown as it was said: the line ends where it is, with any last words.
          n = liveView.el;
          addWords(n, liveView.text, t.text);
          liveView = null;
          n.removeAttribute('aria-hidden');
        } else if (t.role === 'agent' && typing) {
          // The dots become the agent's words, in the same bubble.
          n = typing;
          typing = null;
          clearTimeout(typingOff);
          n.className = 'lva-line is-agent';
          n.removeAttribute('aria-hidden');
          n.textContent = '';
          n.appendChild(el('span', 'lva-w', t.text));
        } else {
          n = el('div', 'lva-line is-' + t.role, t.text);
          // A caller line comes before the agent's answer that has started (its dots or its words).
          var after = (liveView && liveView.el) || typing;
          if (t.role !== 'agent' && after && after.parentNode === parts.lines) parts.lines.insertBefore(n, after);
          else parts.lines.appendChild(n);
        }
        n.dir = 'auto';
        // The line written again (the caller's from their voice, the agent's in Arabic letters) replaces this one (onFix).
        t.view = n;
        trimLines();
      });
    }
    function fixLine(t) {
      if (!t.view) return;
      smoothly(function () {
        t.view.textContent = t.text;
        t.view.classList.remove('is-fixed');
        void t.view.offsetWidth;
        t.view.classList.add('is-fixed');
      });
    }
    // The business's own links the agent wrote in the chat (show_links): they show also when the
    // words of the call do not (captions off), and stay while newer lines come and go.
    function linksLine(t) {
      if (!parts.lines && !parts.barLinks) return;
      var n = el('div', 'lva-line is-links');
      (t.links || []).forEach(function (l) {
        if (!/^https?:\/\//i.test(String(l.url || ''))) return;
        // Listen's own "Pay now" (pay_link): a button whose address is never in the page (payItem). An item
        // marked 'pay' that is not Listen's own pay page is not drawn at all, never as a link with its address.
        if (l.network === 'pay') { var p = isPayItem(l) ? payItem(l) : null; if (p) n.appendChild(p); return; }
        var a = el('a', 'lva-link');
        a.href = l.url;
        a.target = '_blank';
        a.rel = 'noopener noreferrer nofollow';
        a.dir = 'ltr';
        a.innerHTML = ICONS.link;
        a.appendChild(el('span', '', l.label || l.url));
        n.appendChild(a);
      });
      if (!n.children.length) return;
      t.view = n;
      // The slim bar has no chat: the links wait above it, until closed or the next call.
      if (!parts.lines) {
        parts.barLinksBody.innerHTML = '';
        parts.barLinksBody.appendChild(n);
        parts.barLinks.hidden = false;
        return;
      }
      parts.lines.hidden = false;
      smoothly(function () {
        parts.lines.classList.add('has-links');
        if (typing && typing.parentNode === parts.lines) parts.lines.insertBefore(n, typing);
        else parts.lines.appendChild(n);
        trimLines();
      });
    }
    // Only Listen's own pay page gets the "Pay now" button: sessionStorage can be written by any
    // script on a member's page (loadChat), so an item merely marked 'pay' proves nothing.
    function isPayItem(l) {
      var url = String(l.url || '');
      return l.network === 'pay' && !!ctx.origin && url.indexOf(ctx.origin + '/') === 0
        && /^\/(ar|en)\/pay\/[A-Za-z0-9]{48}$/.test(url.slice(ctx.origin.length));
    }
    // Listen's own "Pay now". A button, never a link: the pages the house agent answers on are
    // recorded and run tags that keep a link's address, and this address pays the plan. It lives
    // only in this closure; the button carries no href, data-* or title, and its words are the
    // label, never the address (an item without a label is not drawn).
    function payItem(l) {
      var label = typeof l.label === 'string' ? l.label.trim() : '';
      if (!label) return null;
      var url = String(l.url), b = el('button', 'lva-link is-pay');
      b.type = 'button';
      b.dir = 'auto';
      b.setAttribute('data-clarity-mask', 'True');
      b.innerHTML = ICONS.card;
      b.appendChild(el('span', '', label));
      b.addEventListener('click', function () {
        // Not window.open's "noopener": with it the call always answers null, so a blocked tab could
        // not be told apart and the chat page would be sent away too. The tab is Listen's own page;
        // its tie back to this one is cut by hand.
        var w = null;
        try { w = window.open(url, '_blank'); } catch (e) {}
        if (w) { try { w.opener = null; } catch (e) {} } else { location.assign(url); }
      });
      return b;
    }
    // The whole call stays, scrolled to the newest; only a very long one lets its oldest lines go.
    function trimLines() {
      var lines = parts.lines;
      while (lines.children.length > 80) {
        var old = null;
        for (var i = 0; i < lines.children.length && !old; i++) if (!lines.children[i].classList.contains('is-links')) old = lines.children[i];
        lines.removeChild(old || lines.firstChild);
      }
    }

    // The real call.
    function loadCall() {
      if (window.ListenAgentCall) return Promise.resolve();
      if (loadCall.p) return loadCall.p;
      loadCall.p = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = ctx.callScript;
        s.async = true;
        s.onload = function () { window.ListenAgentCall ? resolve() : reject(new Error('call')); };
        s.onerror = function () { loadCall.p = null; reject(new Error('call')); };
        (document.head || document.documentElement).appendChild(s);
      });
      return loadCall.p;
    }
    /*
     * The written chat. The visitor's message shows at once; the agent's reply comes from Listen
     * (agent-api/chats) and is written a word at a time. A message that did not go through says so
     * with "send again"; sent again it keeps its own id, so it is answered, and charged, once.
     */
    var CHAT_STORE = 'listen_chat_' + (ctx.key || ctx.slug || '');
    function chatRef() { return chat ? { conversation: chat.id, chat_key: chat.key } : undefined; }
    function saveChat() {
      if (!chatOn || preview) return;
      try { window.sessionStorage.setItem(CHAT_STORE, JSON.stringify({ chat: chat, call: lastCall, log: log.slice(-60), at: Date.now() })); } catch (e) {}
    }
    function loadChat() {
      try {
        var kept = JSON.parse(window.sessionStorage.getItem(CHAT_STORE) || 'null');
        // Kept for the visit, an hour at most (and never from a time yet to come).
        if (!kept || typeof kept !== 'object' || !(kept.at > 0) || kept.at > Date.now() + 60000 || Date.now() - kept.at > 3600000) return;
        // Another script on the page can write here: only a conversation of this agent's own
        // address is believed, and only lines of the kinds the card writes.
        var c = kept.chat, id = c && typeof c.id === 'string' && /^cnv_[a-z0-9]{24}$/.test(c.id) ? c.id : '';
        chat = id && typeof c.key === 'string' && /^[A-Za-z0-9]{20,80}$/.test(c.key) ? { id: id, key: c.key, api: ctx.origin + '/agent-api/chats/' + id } : null;
        var k = kept.call;
        lastCall = k && typeof k.conversation === 'string' && typeof k.call_key === 'string' ? { conversation: k.conversation, call_key: k.call_key } : null;
        log = (Array.isArray(kept.log) ? kept.log : []).map(function (l) {
          if (!l || typeof l !== 'object') return null;
          if (l.k === 'links') {
            var links = (Array.isArray(l.links) ? l.links : []).filter(function (x) { return x && typeof x === 'object' && /^https?:\/\//i.test(String(x.url || '')); })
              .map(function (x) { return { url: String(x.url), label: typeof x.label === 'string' ? x.label : '', network: typeof x.network === 'string' ? x.network : '' }; });
            return links.length ? { k: 'links', links: links } : null;
          }
          if ((l.k !== 'me' && l.k !== 'agent' && l.k !== 'note') || typeof l.t !== 'string') return null;
          var line = { k: l.k, t: l.t.slice(0, 4000) };
          // A message still waiting for its answer when the page was left.
          if (l.k === 'me' && l.wait && typeof l.id === 'string' && /^[A-Za-z0-9_-]{1,40}$/.test(l.id)) { line.wait = true; line.id = l.id; }
          return line;
        }).filter(Boolean);
      } catch (e) { chat = null; lastCall = null; log = []; try { window.sessionStorage.removeItem(CHAT_STORE); } catch (e2) {} }
    }
    // The conversation stays on its newest line (unless the visitor scrolled up to read).
    function follow(now) {
      var box = parts.lines;
      if (!box || box.__pinned === false) return;
      box.__auto = Date.now();
      if (now || !box.scrollTo || (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches)) box.scrollTop = box.scrollHeight;
      else box.scrollTo({ top: box.scrollHeight, behavior: 'smooth' });
    }
    function chatBubble(kind, words) {
      var n = el('div', 'lva-line ' + (kind === 'me' ? 'is-caller is-typed' : kind === 'note' ? 'is-note' : kind === 'error' ? 'is-note is-error' : 'is-agent'), words || '');
      n.dir = 'auto';
      if (showing && redrawn) n.classList.add('is-there');
      return n;
    }
    // A small line in the middle of the conversation: a call started, a call ended, a problem.
    function chatNote(words, isError) {
      if (!parts.lines || !words) return;
      greetNow();
      var n = chatBubble(isError ? 'error' : 'note', words);
      smoothly(function () { parts.lines.appendChild(n); });
      if (!isError && !preview) { if (!log.length && chatText.greeting) log.push({ k: 'agent', t: chatText.greeting }); log.push({ k: 'note', t: words }); saveChat(); }
    }
    // The card as it opens: the conversation of this visit, or the agent's greeting.
    /*
     * The greeting arrives, it is not just there: the first time a visitor sees the card (as it
     * opens, or as the link page loads) the agent's dots move for a moment and its greeting is
     * written out, as its answers are. Once per page; a card drawn again, a visit that already
     * has a conversation, and a visitor who asked for less motion get the greeting as it is.
     * Anything the visitor does first (a message, a call) puts the whole greeting in place.
     */
    var greeted = false, greeting = null, greetTimer = 0;
    function greet() {
      clearTimeout(greetTimer);
      // Drawn again while it was arriving: it has arrived.
      if (greeting && greeting.begun) greeted = true;
      greeting = null;
      var calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
      if (greeted || calm) { greeted = true; parts.lines.appendChild(chatBubble('agent', chatText.greeting)); return; }
      var n = el('div', 'lva-line is-agent is-typing is-greeting');
      n.setAttribute('aria-hidden', 'true');
      n.innerHTML = '<i></i><i></i><i></i>';
      if (redrawn) n.classList.add('is-there');
      parts.lines.appendChild(n);
      greeting = { view: n, words: chatText.greeting, begun: false };
      if (open || inline) greetSoon();
    }
    // Seen now (the card has opened): the dots for a moment, then the words.
    function greetSoon() {
      if (!greeting || greeting.begun) return;
      var g = greeting;
      g.begun = true;
      greetTimer = setTimeout(function () {
        if (greeting !== g || !g.view.parentNode) return;
        greeting = null;
        greeted = true;
        g.view.className = 'lva-line is-agent is-greeting is-there';
        g.view.dir = 'auto';
        g.view.innerHTML = '';
        writeOut(g.view, g.words, function () { g.view.classList.remove('is-greeting'); });
      }, 950);
    }
    // The visitor is ahead of it: the whole greeting, at once.
    function greetNow() {
      if (!greeting) return;
      var g = greeting;
      clearTimeout(greetTimer);
      greeting = null;
      greeted = true;
      if (!g.view.parentNode) return;
      g.view.className = 'lva-line is-agent is-there';
      g.view.dir = 'auto';
      g.view.removeAttribute('aria-hidden');
      g.view.textContent = g.words;
    }
    var showing = false;
    function showChat() {
      if (!log.length && !chat && !preview) loadChat();
      if (!parts.lines) return;
      parts.lines.innerHTML = '';
      parts.lines.__pinned = true;
      showing = true;
      if (!log.length && chatText.greeting) greet();
      var waiting = null;
      log.forEach(function (l, i) {
        if (l.k === 'links') { var kept = { links: l.links || [] }; linksLine(kept); if (redrawn && kept.view) kept.view.classList.add('is-there'); return; }
        var view = chatBubble(l.k, l.t);
        parts.lines.appendChild(view);
        if (l.k === 'me' && l.wait && i === log.length - 1) waiting = { id: l.id, text: l.t, view: view, kept: true };
      });
      showing = false;
      follow(true);
      // The last message was still waiting for its answer when the page was left: asked again
      // with its own id, it gets the answer it already has (or its first), charged once.
      if (waiting && !sending) {
        sending = true;
        showTyping();
        deliver(waiting, 0);
        roomToWrite();
      }
    }
    // A message as it is kept while its answer is on the way.
    function keepWaiting(msg) {
      if (!log.length && chatText.greeting) log.push({ k: 'agent', t: chatText.greeting });
      log.push({ k: 'me', t: msg.text, id: msg.id, wait: true });
      saveChat();
    }
    function forgetWaiting(msg) {
      for (var i = log.length - 1; i >= 0; i--) if (log[i].k === 'me' && log[i].id === msg.id) { log.splice(i, 1); break; }
      saveChat();
    }
    // The box grows with what is written (four lines at most), and the send button wakes with the first letter.
    function roomToWrite() {
      var input = parts.input;
      if (!input) return;
      input.style.height = '38px';
      input.style.height = Math.min(104, Math.max(38, input.scrollHeight)) + 'px';
      if (parts.send) parts.send.disabled = sending || !input.value.replace(/\s+/g, '');
    }
    function askChat(url, body) {
      var stop = window.AbortController ? new AbortController() : null;
      var timer = setTimeout(function () { stop && stop.abort(); }, 55000);
      return fetch(url, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain;charset=UTF-8' }, body: JSON.stringify(body), signal: stop ? stop.signal : undefined })
        .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { clearTimeout(timer); return { ok: r.ok, status: r.status, data: d || {} }; }); },
          function (e) { clearTimeout(timer); throw e; });
    }
    function openChat() {
      if (chat) return Promise.resolve();
      var body = ctx.slug ? { slug: ctx.slug, page_url: location.href, visitor: visitorId(), call: lastCall || undefined }
        : { key: ctx.key, page_url: location.href, visitor: visitorId(), caller: ctx.caller || undefined, call: lastCall || undefined };
      return askChat(ctx.origin + '/agent-api/chats', body).then(function (res) {
        if (!res.ok || !res.data.conversation) { var e = new Error(res.data.message || chatText.away || ''); e.said = true; throw e; }
        chat = { id: res.data.conversation, key: res.data.chat_key, api: res.data.api };
        saveChat();
      });
    }
    function sendChat(again) {
      if (sending || !parts.input) return;
      if (preview) return;
      greetNow();
      // On a call the conversation is spoken: nothing is written (or sent again) until it ends.
      if (live() || starting || stateNow === 'waiting' || stateNow === 'connecting') return;
      var msg = again || { id: 'm' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8), text: parts.input.value.replace(/^\s+|\s+$/g, '') };
      if (!msg.text) return;
      if (msg.text.length > parts.input.maxLength) { chatNote(chatText.too_long || '', true); return; }
      sending = true;
      // A call that is over, a form that was sent: the card is the chat again.
      if (stateNow === 'sent' || stateNow === 'busy') setState('idle');
      if (!again) {
        parts.input.value = '';
        msg.view = chatBubble('me', msg.text);
        parts.lines.__pinned = true;
        smoothly(function () { parts.lines.appendChild(msg.view); });
      } else {
        msg.view.classList.remove('is-failed');
        if (msg.fail && msg.fail.parentNode) msg.fail.parentNode.removeChild(msg.fail);
        msg.fail = null;
      }
      roomToWrite();
      showTyping();
      keepWaiting(msg);
      deliver(msg, 0);
    }
    function deliver(msg, tries) {
      var later = function (ms) { return new Promise(function (go) { setTimeout(go, ms); }); };
      openChat().then(function () {
        return askChat(chat.api + '/messages', { chat_key: chat.key, id: msg.id, text: msg.text, call: lastCall || undefined });
      }).then(function (res) {
        if (res.ok && typeof res.data.reply === 'string') { answered(msg, res.data); return; }
        // This conversation is over (quiet for a while, or all its replies given): a new one, once.
        if ((res.status === 410 || res.status === 404) && tries < 1) { chat = null; saveChat(); deliver(msg, tries + 1); return; }
        // The agent did not answer in time: once more, the same message (answered and charged once).
        if (res.status >= 500 && tries < 1) { later(1200).then(function () { deliver(msg, tries + 1); }); return; }
        failed(msg, res.data.message || chatText.failed || '');
      }, function (e) {
        if (e && e.said) { failed(msg, e.message); return; }
        if (tries < 1) { later(1500).then(function () { deliver(msg, tries + 1); }); return; }
        failed(msg, (typeof navigator !== 'undefined' && navigator.onLine === false ? text.offline : chatText.failed) || '');
      });
    }
    function answered(msg, data) {
      sending = false;
      // Kept since it was sent (keepWaiting): it is waiting no more.
      forgetWaiting(msg);
      if (!log.length && chatText.greeting) log.push({ k: 'agent', t: chatText.greeting });
      log.push({ k: 'me', t: msg.text });
      var links = Array.isArray(data.links) ? data.links.filter(function (l) { return l && /^https?:\/\//i.test(String(l.url || '')); }) : [];
      if (links.length) { linksLine({ links: links }); log.push({ k: 'links', links: links }); }
      log.push({ k: 'agent', t: data.reply });
      saveChat();
      // The dots become the agent's bubble; its words come in a word at a time (all at once for reduced motion).
      smoothly(function () {
        var n = typing;
        typing = null;
        clearTimeout(typingOff);
        if (n) n.innerHTML = ''; else { n = el('div'); parts.lines.appendChild(n); }
        n.className = 'lva-line is-agent';
        n.dir = 'auto';
        n.removeAttribute('aria-hidden');
        writeOut(n, String(data.reply));
      });
      roomToWrite();
    }
    function writeOut(node, words, done) {
      var bits = words.match(/\s*\S+/g) || [words];
      if ((window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) || bits.length < 2) { node.removeAttribute('aria-hidden'); node.textContent = words; follow(); if (done) done(); return; }
      node.setAttribute('aria-hidden', 'true');
      // Never slower than reading: the whole reply is out within about a second and a half.
      var every = Math.max(12, Math.min(45, 1500 / bits.length)), i = 0;
      (function next() {
        if (!node.parentNode) return;
        node.appendChild(el('span', 'lva-w', bits[i++]));
        follow();
        if (i < bits.length) setTimeout(next, every);
        else { node.textContent = words; node.removeAttribute('aria-hidden'); follow(); if (done) done(); }
      })();
    }
    function failed(msg, words) {
      sending = false;
      forgetWaiting(msg);
      // The chat may have been switched off a moment ago: the card as it is now.
      setTimeout(function () { refreshCard(true); }, 1600);
      hideTyping(0);
      if (!msg.view || !msg.view.parentNode) { msg.view = chatBubble('me', msg.text); parts.lines.appendChild(msg.view); }
      msg.view.classList.add('is-failed');
      msg.fail = chatBubble('error', words || chatText.failed || '');
      var retry = el('button', 'lva-retry', chatText.retry || '');
      retry.type = 'button';
      retry.addEventListener('click', function () { sendChat(msg); });
      msg.fail.appendChild(retry);
      smoothly(function () {
        if (msg.view.nextSibling) parts.lines.insertBefore(msg.fail, msg.view.nextSibling); else parts.lines.appendChild(msg.fail);
      });
      roomToWrite();
    }
    // A phone's keyboard covers the bottom of the page: the card lifts above it and fits the room left.
    if (window.visualViewport && !preview) {
      var fitKeyboard = function () {
        if (!chatOn || inline) return;
        var vv = window.visualViewport;
        var under = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
        // Only a keyboard under the box being written in: a page zoomed with two fingers, or the
        // address bar moving, is not one.
        var typingNow = open && under > 120 && !(vv.scale > 1.01) && !!parts.input && root.activeElement === parts.input;
        box.style.setProperty('--kb', typingNow ? under + 'px' : '0px');
        if (typingNow) box.style.setProperty('--room', Math.max(200, Math.round(vv.height) - 96) + 'px'); else box.style.removeProperty('--room');
        follow(true);
      };
      window.visualViewport.addEventListener('resize', fitKeyboard);
      window.visualViewport.addEventListener('scroll', fitKeyboard);
      box.addEventListener('focusin', fitKeyboard);
      box.addEventListener('focusout', function () { setTimeout(fitKeyboard, 60); });
    }
    // Back to a page the browser kept as it was left: the conversation may have gone on since,
    // on the page after it. What is kept for the visit is shown, never the page's old copy.
    if (!preview) {
      window.addEventListener('pageshow', function (e) {
        if (!e.persisted || !chatOn || sending || live() || starting) return;
        log = []; chat = null;
        showChat();
      });
    }

    function toggleCall() {
      if (preview) { demo ? demo.stop() : runDemo(); return; }
      if (inline && cfg.available === false) return;
      if (call) { call.end(); return; }
      if (starting || sending) return;
      greetNow();
      starting = true;
      typing = null;
      liveView = null;
      hearing = null;
      clearTimeout(typingOff);
      if (parts.lines) parts.lines.__pinned = true;
      // The chat card keeps its conversation: the call is one more part of it ("Call started" is
      // written once it really is on, in setState).
      callNoted = false;
      if (chatOn) { /* the conversation stays */ }
      else if (parts.lines) { parts.lines.innerHTML = ''; parts.lines.hidden = look.captions === false; parts.lines.classList.remove('has-links'); }
      if (parts.barLinks) parts.barLinks.hidden = true;
      setState('connecting');
      loadCall().then(function () {
        starting = false;
        call = window.ListenAgentCall.start({
          begin: function () {
            return fetch(ctx.origin + '/agent-api/calls', {
              method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
              // The chat written just before the call goes with it: the agent goes on from what was written.
              body: JSON.stringify(ctx.slug ? { slug: ctx.slug, page_url: location.href, visitor: visitorId(), chat: chatRef() } : { key: ctx.key, page_url: location.href, visitor: visitorId(), caller: ctx.caller || undefined, chat: chatRef() }),
            }).then(function (r) { return r.json().catch(function () { return {}; }); });
          },
          // As the time runs out the agent offers the chat, where the card has one.
          afterLimit: chatOn ? 'chat' : '',
          onInfo: function (i) { lastCall = i && i.conversation ? { conversation: i.conversation, call_key: i.call_key } : null; saveChat(); },
          onState: function (s) { setState(s); },
          // The agent has told the caller the time is nearly up: the timer counts down from here.
          onLimit: function (at, left, lead) { endsAt = Number(at) || 0; endsLead = Math.max(5, Number(lead) || 30); timer(); },
          onEnd: function (reason) { endedWhy = String(reason || ''); },
          onTurn: line,
          onWords: words,
          onHold: hold,
          onHear: hear,
          onHearWords: hearWords,
          onFix: fixLine,
          onLinks: linksLine,
          onLevel: level,
          onError: function (msg, err) { pendingError = (err && err.offline ? text.offline : msg) || ''; },
          // Every line busy: the caller's place, kept fresh while they wait (a minute at most).
          onWait: function (w) { waitPos = (w && w.position) || 0; if (stateNow === 'waiting') paintState(); },
          patience: 60,
        });
      }, function () { starting = false; setState('error'); });
    }

    // The pretend call in the Design tab: no sound, the button and the voice move as in a call.
    function runDemo() {
      var sample = (cfg.text && cfg.text.sample) || [];
      var raf = 0, timers = [], speakingNow = false, alive = true;
      var at = function (ms, fn) { timers.push(setTimeout(function () { if (alive) fn(); }, ms)); };
      typing = null;
      liveView = null;
      clearTimeout(typingOff);
      // The chat card keeps its greeting and the pretend call goes on under it, as a real one
      // does (so its first line, the same greeting, is not said twice).
      callNoted = false;
      if (chatOn) { showChat(); if (sample.length && sample[0].role === 'agent') sample = sample.slice(1); }
      else if (parts.lines) parts.lines.innerHTML = '';
      setState('connecting');
      var loop = function () {
        if (!alive) return;
        var t = Date.now();
        level(speakingNow ? 0.32 + 0.3 * Math.abs(Math.sin(t / 150)) * (0.65 + 0.35 * Math.sin(t / 610)) : 0, speakingNow ? 0 : 0.12 + 0.1 * Math.abs(Math.sin(t / 240)));
        raf = requestAnimationFrame(loop);
      };
      loop();
      var t = 900, seq = 0;
      sample.forEach(function (turn) {
        var text = String(turn.text || ''), said = text.split(' '), lasts = Math.max(1600, said.length * 260);
        if (turn.role !== 'agent') {
          at(t, function () { speakingNow = false; setState('listening'); line(turn); });
          t += lasts;
          return;
        }
        // The agent's words come as it says them, as in a call.
        var n = 'demo-' + (++seq), first = 340;
        at(t, function () { speakingNow = true; setState('speaking'); });
        said.forEach(function (w, i) { at(t + first + i * 260, function () { words({ n: n, text: said.slice(0, i + 1).join(' ') }); }); });
        at(t + first + said.length * 260, function () { line({ role: 'agent', text: text, live: n }); });
        t += Math.max(lasts, first + said.length * 260 + 300);
      });
      at(t, function () { speakingNow = false; setState('listening'); });
      demo = {
        stop: function () {
          alive = false; timers.forEach(clearTimeout); cancelAnimationFrame(raf); demo = null;
          setState('ended');
          setTimeout(function () { if (!demo) setState('idle'); }, 1200);
          // The chat card goes back to how it opens.
          if (chatOn) setTimeout(function () { if (!demo) showChat(); }, 2600);
        },
      };
      at(t + 2500, function () { if (demo) demo.stop(); });
    }

    /*
     * The card follows its owner's settings while the page stays open. Its owner switches calls
     * off, changes the greeting or pauses the agent from another device: a page already open
     * would go on showing what it loaded (a call button that answers "not taking calls"). So
     * the card reads its settings again when it is opened, when the page is looked at again,
     * every so often while it is open, and right after the server refused something; it is
     * drawn again only when something really changed, and never under a call or a message on
     * its way. The conversation and what is being typed stay.
     */
    var cardAt = Date.now(), cardAsking = false;
    function cardMark(c) { var o = {}; for (var k in (c || {})) if (k !== 'assets') o[k] = c[k]; try { return JSON.stringify(o); } catch (e) { return ''; } }
    function cardBusy() { return live() || starting || sending || stateNow === 'waiting' || stateNow === 'busy' || !!demo; }
    function refreshCard(force, within) {
      if (preview || cardAsking || !ctx.origin || (!ctx.key && !ctx.slug) || !window.fetch) return;
      if (!force && Date.now() - cardAt < (within || 20000)) return;
      if (cardBusy() || document.visibilityState === 'hidden') return;
      cardAsking = true;
      cardAt = Date.now();
      var url = ctx.origin + (ctx.slug ? '/agent-api/links/' + encodeURIComponent(ctx.slug) : '/agent-api/widgets/' + encodeURIComponent(ctx.key) + '?again=1');
      fetch(url, { credentials: 'omit', cache: 'no-store' }).then(function (r) {
        if (r.status === 404) return { gone: true };
        return r.ok ? r.json() : null;
      }).then(function (next) {
        cardAsking = false;
        if (!next || cardBusy()) return;
        // Gone, or neither a chat nor calls on offer now: no button (it comes back when they do).
        var none = !!next.gone || (!inline && !!next.channels && next.channels.chat === false && next.channels.call === false);
        host.style.display = none ? 'none' : '';
        if (none || !next.text || cardMark(next) === cardMark(cfg)) return;
        var typed = parts.input ? parts.input.value : '', had = !!(parts.input && root.activeElement === parts.input);
        // What is on the card stays on it: a call's spoken lines are kept nowhere else, so when
        // the card drawn again (still the same kind of card) would show fewer lines than were
        // there, the lines that were there go back in. Otherwise it is drawn new (a new greeting).
        var wasChat = chatOn, shown = parts.lines ? Array.prototype.slice.call(parts.lines.childNodes) : [], linked = !!(parts.lines && parts.lines.classList.contains('has-links'));
        render(next);
        if (parts.lines && wasChat === chatOn && shown.length > parts.lines.childNodes.length) {
          parts.lines.innerHTML = '';
          shown.forEach(function (n) { parts.lines.appendChild(n); });
          parts.lines.classList.toggle('has-links', linked);
          follow(true);
        }
        if (parts.input && typed) { parts.input.value = typed; roomToWrite(); }
        if (had && parts.input) parts.input.focus();
      }, function () { cardAsking = false; });
    }
    if (!preview) {
      // Coming back to the page (its owner has just changed something in another tab or in the
      // app) and opening the card ask at once; only the quiet check while it stays open is spaced out.
      document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') refreshCard(false, 2000); });
      window.addEventListener('focus', function () { refreshCard(false, 2000); });
      window.addEventListener('pageshow', function (e) { if (e.persisted) refreshCard(true); });
      setInterval(function () { if (open || inline) refreshCard(false); }, 30000);
    }

    render(cfg);
    return {
      // (o.dark: the Design tab's pretend website switched between light and dark.)
      update: function (next, o) { if (o && o.dark != null) opts.dark = !!o.dark; render(next); },
      open: function (o) {
        if (look.style !== 'bar') setOpen(true);
        if (o && o.call && callOn && !call && !starting && !demo) toggleCall();
      },
      demo: function (on) { if (on && !demo) { if (look.style !== 'bar') setOpen(true); runDemo(); } else if (!on && demo) demo.stop(); },
      destroy: function () { if (demo) demo.stop(); clearInterval(tick); host.remove(); },
    };
  }

  /* Who is calling, as the website signed it on the button's script tag (CallerIdentity). The
     loader reads it too, but a browser or the CDN can still serve an older loader that does not
     (it is cached for a long time), and this file is always the current one. */
  function signedCaller(key) {
    var tags = document.querySelectorAll('script[data-agent][data-caller-signature]');
    for (var i = 0; i < tags.length; i++) {
      var s = tags[i];
      if (String(s.getAttribute('data-agent') || '').trim() !== key) continue;
      return {
        email: String(s.getAttribute('data-caller-email') || ''),
        name: String(s.getAttribute('data-caller-name') || ''),
        expires: String(s.getAttribute('data-caller-expires') || ''),
        signature: String(s.getAttribute('data-caller-signature') || '')
      };
    }
    return null;
  }

  function mount(cfg, ctx) {
    if (!document.body || document.querySelector('[data-listen-agent]')) return;
    // Neither a chat nor calls on offer right now (a chat-only agent that cannot answer): no button.
    if (cfg && cfg.channels && cfg.channels.chat === false && cfg.channels.call === false) return;
    if (ctx && !ctx.caller) ctx.caller = signedCaller(ctx.key);
    var w = build(cfg, ctx, {});
    // The page can open it too ("Talk to our agent"), and start the call at once.
    window.ListenAgentWidget.open = function (o) { w.open(o); };
    try { document.dispatchEvent(new CustomEvent('listen-agent:ready')); } catch (e) {}
    return w;
  }

  /* The Design tab's preview: the same button, drawn inside `into`. */
  function preview(into, cfg, opts) {
    opts = opts || {};
    return build(cfg, { origin: opts.origin || '' }, { preview: true, into: into, rtl: opts.rtl, dark: opts.dark, siteFont: opts.siteFont });
  }

  /* The link page: the same card, open in `into`, its calls asked for by the link (o.slug). */
  function page(into, cfg, o) {
    o = o || {};
    return build(cfg, { origin: o.origin || '', slug: o.slug || '', callScript: o.callScript || '' }, { inline: true, into: into, dark: o.dark });
  }

  window.ListenAgentWidget = { mount: mount, preview: preview, page: page };
})();
