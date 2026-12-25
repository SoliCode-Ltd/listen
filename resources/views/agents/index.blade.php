@include('components.page-head', ['pageTitle' => __('agents.title'), 'page' => 'agents'])
  <link rel="stylesheet" href="{{ asset('css/agents.css') }}?v={{ filemtime(public_path('css/agents.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/usage.css') }}?v={{ filemtime(public_path('css/usage.css')) }}">
  @if($agents->isEmpty())<link rel="stylesheet" href="{{ asset('css/agents-landing.css') }}?v={{ filemtime(public_path('css/agents-landing.css')) }}">@endif
  <link rel="stylesheet" href="{{ asset('css/agents-phone.css') }}?v={{ filemtime(public_path('css/agents-phone.css')) }}">
</head>
<body>
  @include('components.header')

  <main class="ag ag-page ag-home" id="agents">
    @if($agents->isEmpty())
      @php
        $planless = $balance['state'] === 'plan';
        $freeSeconds = (int) $balance['free_test_seconds'];
      @endphp
      {{-- No agents yet: the studio's frame, and in it one clear start: what an agent does, the button that
           makes one, a real call to hear, and the four steps. --}}
      <div @class(['ag-layout', 'is-alone' => \App\Support\InApp\InApp::hidesPlans()])>
        <aside class="ag-side">
          <div class="ag-side-inner">
            <x-app-switch current="agents" />
            {{-- Inside the Listen app this page would stand alone in the menu, so there is none. --}}
            @unless(\App\Support\InApp\InApp::hidesPlans())
            <nav class="ag-tabs" aria-label="{{ __('agents.title') }}">
              <a class="ag-tab is-current" href="#agents-start" aria-current="true"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span>{{ __('agents.menu_start') }}</span></a>
              <a class="ag-tab" href="{{ route('billing.page') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5.5" width="18" height="13" rx="2.2"/><path d="M3 10h18M7 14.5h4"/></svg><span>{{ __('agents.menu_plan') }}</span></a>
              <a class="ag-tab" href="{{ route('agents-landing') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 20.5A2.5 2.5 0 0 1 6.5 18H20v3H6.5"/></svg><span>{{ __('agents.menu_guide') }}</span></a>
            </nav>
            @endunless
            @include('agents.partials.side-foot')
          </div>
        </aside>
        <div class="ag-main">
          <section @class(['ag-home-card ag-first', 'is-alone' => \App\Support\InApp\InApp::hidesPlans()]) id="agents-start">
            <div class="ag-first-copy">
              <h1>{{ __('agents.empty_title') }}</h1>
              <p>{{ __('agents.empty_text') }}</p>
              <div class="ag-first-go">
                <a class="ag-btn ag-btn-primary ag-btn-lg" href="{{ route('voice-agents.create') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>{{ __('agents.empty_cta') }}</a>
                @if($sampleAgent)
                  <a class="ag-btn ag-btn-lg" href="{{ route('dashboard') }}#voiceAgentSection"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0M12 18v3"/></svg>{{ __('agents.empty_try') }}</a>
                @endif
              </div>
              {{-- A plan without agents: what is free, then the way to every plan, never one of them. --}}
              @if($planless)
                <p class="ag-first-note">
                  <span>{{ $freeSeconds >= 60 && $freeSeconds % 60 === 0 ? trans_choice('agents.empty_free', intdiv($freeSeconds, 60), ['count' => intdiv($freeSeconds, 60)]) : trans_choice('agents.balance.free_test', $freeSeconds, ['count' => number_format($freeSeconds)]) }}</span>
                  @if($balance['upgrade']['none'])
                    <span>{{ __($freeSeconds > 0 ? 'agents.balance.state_plan_none' : 'agents.balance.state_plan_none_used') }}</span>
                  @else
                    <span>{{ __('agents.empty_live') }} <a href="{{ $balance['upgrade']['url'] }}">{{ __('agents.balance.see_plans') }}</a></span>
                  @endif
                </p>
              @endif
            </div>
            <div class="ag-first-call agl"><x-agents.real-call size="hero" :footnote="__('agents_landing.home_note')" /></div>
            <div class="ag-first-how">
              <h2>{{ __('agents.empty_steps_title') }}</h2>
              <ol>
                @foreach(__('agents.empty_steps') as $step => $line)
                  <li><b aria-hidden="true">{{ $loop->iteration }}</b><span><strong>{{ __('agents.steps.'.$step) }}</strong><small>{{ $line }}</small></span></li>
                @endforeach
              </ol>
            </div>
          </section>
          @if(in_array($balance['state'], ['out', 'low'], true))
            <div class="ag-first-balance">@include('agents.partials.balance', ['balance' => $balance, 'noAgents' => true])</div>
          @endif
        </div>
      </div>
    @else
      @php
        // Where the credits went: read once, shown only when asked for and only when something was used.
        $creditUse = \App\Support\CreditUsage::for(auth()->user());
        $hasUse = \App\Support\CreditUsage::hasUse($creditUse);
      @endphp
      {{-- The studio's frame: the page's sections in a menu down the side (the account's overview, the
           agents, the credit usage when there is any, then the plan and the guide), help and the legal
           pages at its foot. A strip of tabs across the top on tablets and phones. --}}
      <div class="ag-layout">
        <aside class="ag-side">
          <div class="ag-side-inner">
            <x-app-switch current="agents" />
            <nav class="ag-tabs" aria-label="{{ __('agents.title') }}" data-ag-home-menu>
              <a class="ag-tab is-current" href="#agents-overview" aria-current="true"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="3.5" width="7" height="7" rx="1.6"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.6"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.6"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.6"/></svg><span>{{ __('agents.menu_overview') }}</span></a>
              <a class="ag-tab" href="#agents-list"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg><span>{{ __('agents.list_count') }}</span><small class="ag-tab-count">{{ $agents->count() }}</small></a>
              @if($hasUse)
                <a class="ag-tab" href="#usage-breakdown"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg><span>{{ __('usage.where') }}</span></a>
              @endif
              {{-- Inside the Listen app the plan is on the Account tab, and there is no marketing page. --}}
              @unless(\App\Support\InApp\InApp::hidesPlans())
              <a class="ag-tab" href="{{ route('billing.page') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5.5" width="18" height="13" rx="2.2"/><path d="M3 10h18M7 14.5h4"/></svg><span>{{ __('agents.menu_plan') }}</span></a>
              <a class="ag-tab" href="{{ route('agents-landing') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 20.5A2.5 2.5 0 0 1 6.5 18H20v3H6.5"/></svg><span>{{ __('agents.menu_guide') }}</span></a>
              @endunless
            </nav>
            @include('agents.partials.side-foot')
          </div>
        </aside>
        <div class="ag-main">
      <section class="ag-home-card" id="agents-overview">
        <header class="ag-home-head">
          <div>
            <h1>{{ __('agents.title') }}</h1>
            <p>{{ __('agents.subtitle') }}</p>
          </div>
          @if($agents->count() < $limits['agents'])
            <a class="ag-btn ag-btn-primary" href="{{ route('voice-agents.create') }}">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>{{ __('agents.new_agent') }}
            </a>
          @else
            <span class="ag-home-plan"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg>{{ trans_choice('agents.error_max_agents', $limits['agents'], ['count' => $limits['agents']]) }}</span>
          @endif
        </header>
        {{-- The account's call time, once, here (each agent's page shows only its own numbers). --}}
        @include('agents.partials.balance', ['balance' => $balance, 'hasUse' => $hasUse])
      </section>

      <div class="ag-list-head" id="agents-list">
        <h2>{{ __('agents.list_count') }} <small>{{ $agents->count() }}</small></h2>
        {{-- The span the cards' numbers count, as a date range on a pill (the credit month so far). --}}
        <span class="ag-period" title="{{ __('agents.list_period_hint') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2.5"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>{{ __('agents.list_period', ['date' => $since->copy()->locale(app()->getLocale())->translatedFormat('j F')]) }}</span>
      </div>
      @php
        // Every row full: the cards and the new-agent tile two or three to a row. One agent on a plan
        // with no room for another stands beside the way to plans with more agents.
        $room = $agents->count() < $limits['agents'];
        $moreAgents = ! $room && $agents->count() === 1 && \App\Models\Plan::query()->subscriptionPlans()->where('is_active', true)->get()
          ->contains(fn ($p) => \App\Support\Agents\AgentAccess::limits($p)['agents'] > $limits['agents']);
        $tiles = $agents->count() + ($room || $moreAgents ? 1 : 0);
      @endphp
      <div class="ag-grid" style="--cols: {{ $tiles >= 3 ? 3 : max(1, $tiles) }}">
        @foreach($agents as $agent)
          @php
            $count = (int) ($calls[$agent->id]->n ?? 0);
            $mins = intdiv((int) ($calls[$agent->id]->s ?? 0), 60);
            $people = (int) ($customers[$agent->id] ?? 0);
            $last = isset($lastCalls[$agent->id]) ? \Illuminate\Support\Carbon::parse($lastCalls[$agent->id]) : null;
            $setupDone = $agent->status !== \App\Models\Agent::DRAFT;
            $mark = $agent->widgets->sortBy('id')->first()?->look('accent') ?? '#7659FA';
            $voice = $voices[$agent->id] ?? null;
            $speaks = ($agent->language === 'en' ? \App\Support\EnglishAccents::ALL : \App\Support\ArabicDialects::ALL)[$agent->dialect ?? ''][app()->getLocale() === 'ar' ? 'ar' : 'en'] ?? '';
          @endphp
          <a class="ag-card ag-agent" href="{{ $setupDone ? route('voice-agents.show', $agent) : route('voice-agents.edit', $agent) }}">
            <div class="ag-agent-top">
              {{-- The voice's face, or the agent's first letter in its call button's colour before a voice is picked. --}}
              <span class="ag-agent-mark {{ $agent->isLive() ? 'is-live' : '' }}" style="--m: {{ $mark }}" aria-hidden="true">
                @if($voice && $voice['avatar'])<img src="{{ $voice['avatar'] }}" alt="" width="52" height="52" loading="lazy">@else{{ mb_substr($agent->name, 0, 1) }}@endif
              </span>
              <div class="ag-agent-who">
                {{-- Each in its own direction, so a long Latin name ends in "…" at its end, not its start. --}}
                <div class="ag-agent-name" dir="auto" title="{{ $agent->name }}">{{ $agent->name }}</div>
                <div class="ag-agent-biz" dir="auto">{{ $agent->business_name }}</div>
              </div>
              <span class="ag-pill is-{{ $agent->status }}"><i></i>{{ __('agents.status.'.$agent->status) }}</span>
            </div>
            @if($voice)
              {{-- The voice, then the dialect the agent speaks with that dialect's flag (the voice's own
                   home dialect can differ: a voice from Cairo can speak Najdi). --}}
              @php $speaksFlag = \App\Support\VoiceFlag::url($agent->dialect); @endphp
              <div class="ag-agent-voice">
                <span>{{ __('agents.voice_of', ['name' => $voice['name']]) }}</span>@if($speaks !== '')<small>@if($speaksFlag)<img src="{{ $speaksFlag }}" alt="" width="16" height="12" loading="lazy">@endif{{ $speaks }}</small>@endif
              </div>
            @endif
            {{-- This agent's month: the same three numbers on every card, in the same place. --}}
            <dl class="ag-agent-nums">
              <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>{{ __('agents.card_stat_calls') }}</dt><dd>{{ number_format($count) }}</dd></div>
              <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg>{{ __('agents.card_stat_minutes') }}</dt><dd>{{ number_format($mins) }}</dd></div>
              <div><dt><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="8" r="3.5"/><path d="M3.5 20a6.5 6.5 0 0 1 13 0M19 8v6M16 11h6"/></svg>{{ __('agents.card_stat_customers') }}</dt><dd>{{ number_format($people) }}</dd></div>
            </dl>
            <div class="ag-agent-meta">
              {{-- Callers who could not get through today take the place of the last call; its page says why. --}}
              @if($m = $missed[$agent->id] ?? null)
                <span class="ag-agent-miss" role="status" title="{{ trans_choice('agents.missed', $m['count'], ['count' => $m['count'], 'name' => $agent->name, 'reason' => __('agents.missed_reasons.'.$m['reason'])]) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 2.6 17.2A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.8L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>{{ trans_choice('agents.card_missed', $m['count'], ['count' => $m['count']]) }}</span>
              @else
                <span>{{ $setupDone ? ($last ? __('agents.card_last', ['when' => $last->diffForHumans()]) : __('agents.card_none')) : __('agents.card_setup') }}</span>
              @endif
              <span class="ag-agent-open">{{ $setupDone ? __('agents.card_open') : __('agents.card_continue') }}<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></span>
            </div>
          </a>
        @endforeach
        @if($agents->count() < $limits['agents'])
          <a class="ag-agent-new" href="{{ route('voice-agents.create') }}">
            <span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg></span>
            <b>{{ __('agents.new_agent') }}</b>
            <small>{{ trans_choice('agents.new_agent_left', $limits['agents'] - $agents->count(), ['count' => $limits['agents'] - $agents->count()]) }}</small>
          </a>
        @elseif($moreAgents && ! \App\Support\InApp\InApp::hidesPlans())
          <a class="ag-agent-new" href="{{ route('pricing') }}">
            <span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 19V5M6 11l6-6 6 6"/></svg></span>
            <b>{{ __('agents.more_agents') }}</b>
            <small>{{ __('agents.more_agents_text') }}</small>
          </a>
        @endif
      </div>

      {{-- Where the credits went: calls by agent, and the studio's audio (the same credits). --}}
      @if($hasUse)<div class="ag-usage"><x-usage.breakdown :usage="$creditUse" :per-minute="\App\Support\Agents\AgentAccess::creditsPerMinute()" /><x-usage.opener /></div>@endif
        </div>
      </div>
    @endif
  </main>

  @include('components.scripts')
  @include('components.orb-script')
  @if($agents->isEmpty())<script src="{{ asset('js/agents-landing.js') }}?v={{ filemtime(public_path('js/agents-landing.js')) }}" defer></script>@endif
  <script>
    // On tablets and phones the menu is a strip of tabs: it fades only at an edge with more behind it
    // (as js/agents.js does on an agent's page).
    (function () {
      var bar = document.querySelector('.ag-tabs');
      if (!bar) return;
      var edges = function () {
        var max = bar.scrollWidth - bar.clientWidth, x = Math.abs(bar.scrollLeft);
        bar.classList.toggle('is-scrolled', max > 2 && x > 2);
        bar.classList.toggle('is-end', max <= 2 || x >= max - 2);
      };
      bar.addEventListener('scroll', edges, { passive: true });
      window.addEventListener('resize', edges);
      if (document.fonts && document.fonts.ready) document.fonts.ready.then(edges);
      edges();
    })();
    // The menu follows the page: the lit item is the last section whose top has passed under the header
    // (the first at the top of the page, the last one in view at the bottom); a tap scrolls there.
    (function () {
      var menu = document.querySelector('[data-ag-home-menu]');
      if (!menu) return;
      var links = [].slice.call(menu.querySelectorAll('a[href^="#"]'));
      var targets = links.map(function (a) { return document.getElementById(a.getAttribute('href').slice(1)); }).filter(Boolean);
      if (!targets.length) return;
      var light = function (id) {
        links.forEach(function (a) {
          var on = a.getAttribute('href') === '#' + id;
          a.classList.toggle('is-current', on);
          if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
        });
      };
      var held = 0, queued = false;
      var pick = function () {
        queued = false;
        if (Date.now() < held) return;
        var line = window.innerWidth > 1100 ? 160 : 200, cur = targets[0], doc = document.documentElement;
        // A section that is not open (the credit usage until it is asked for) is never the lit one.
        var shown = targets.filter(function (t) { return t.getClientRects().length > 0; });
        shown.forEach(function (t) { if (t.getBoundingClientRect().top <= line) cur = t; });
        if (window.pageYOffset > 0 && doc.scrollHeight > window.innerHeight + 4 && window.innerHeight + window.pageYOffset >= doc.scrollHeight - 4) {
          for (var i = shown.length - 1; i >= 0; i--) { if (shown[i].getBoundingClientRect().top < window.innerHeight - 80) { cur = shown[i]; break; } }
        }
        light(cur.id);
      };
      var soon = function () { if (!queued) { queued = true; requestAnimationFrame(pick); } };
      window.addEventListener('scroll', soon, { passive: true });
      window.addEventListener('resize', soon);
      links.forEach(function (a) { a.addEventListener('click', function () { held = Date.now() + 900; light(a.getAttribute('href').slice(1)); }); });
      pick();
    })();
  </script>
</body>
</html>
