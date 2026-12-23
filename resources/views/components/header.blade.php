@php
  use Illuminate\Support\Facades\Storage;

  $siteName = \App\Models\SiteSetting::get('site_name', 'Listen');
  $currentLocale = strtolower((string) app()->getLocale());
  $currentLocaleCode = str_starts_with($currentLocale, 'ar') ? 'ar' : 'en';
  $isArabicUi = $currentLocaleCode === 'ar';
  $brandName = $isArabicUi ? 'منصة إسمع' : $siteName;
  $logoPath = trim((string) \App\Models\SiteSetting::get('logo_url', ''));
  $logoUrl = null;

  if ($logoPath !== '') {
    if (filter_var($logoPath, FILTER_VALIDATE_URL)) {
      $logoUrl = $logoPath;
    } elseif (Storage::disk('public')->exists($logoPath)) {
      $logoUrl = Storage::disk('public')->url($logoPath);
    }
  }

  $currentRoute = Route::currentRouteName() ?? '';
  $languageLinks = [];
  foreach (['en', 'ar'] as $localeCode) {
    $supportedLocales = \Mcamara\LaravelLocalization\Facades\LaravelLocalization::getSupportedLocales();
    if (!isset($supportedLocales[$localeCode])) continue;
    $localeLabel = $localeCode === 'ar'
      ? ($isArabicUi ? 'العربية' : 'Arabic')
      : 'English';
    $languageLinks[] = [
      'code' => $localeCode,
      'label' => $localeLabel,
      'url' => \Mcamara\LaravelLocalization\Facades\LaravelLocalization::getLocalizedURL($localeCode, null, [], true),
      'active' => $currentLocaleCode === $localeCode,
    ];
  }
  // The menu, by who is looking, Home first. Visitors: what Listen does and costs, the demo to try,
  // and how to reach us.
  $navLinks = [
    ['route' => 'home', 'label' => __('ui.nav.home')],
    ['route' => 'samples', 'label' => __('ui.nav.samples')],
    ['route' => 'agents-landing', 'label' => __('agents.switch_agents')],
    // A visitor who taps Demo is most often new: its link leads them to sign-up (SendDemoGuestsToSignUp).
    ['route' => 'demo.page', 'label' => __('ui.nav.demo'), 'href' => \App\Http\Middleware\SendDemoGuestsToSignUp::link()],
    ['route' => 'pricing', 'label' => __('ui.nav.pricing')],
    ['route' => 'browsers-extension.page', 'label' => __('ui.nav.extension')],
    ['route' => 'contact', 'label' => __('ui.nav.contact')],
  ];
  // Members: Home, the app (the Dashboard; Studio and Agents switch at the top of its side menu),
  // the voices, Agents, the demo while on the free plan, plans, the extension and help. Billing and
  // the rest are in the account menu.
  $authNavLinks = [
    ['route' => 'home', 'label' => __('ui.nav.home')],
    ['route' => 'dashboard', 'label' => __('ui.nav.dashboard')],
    ['route' => 'samples', 'label' => __('ui.nav.samples')],
    ['route' => 'agents-landing', 'label' => __('agents.switch_agents')],
    ['route' => 'pricing', 'label' => __('ui.nav.pricing')],
    ['route' => 'browsers-extension.page', 'label' => __('ui.nav.extension')],
    ['route' => 'contact', 'label' => __('ui.nav.contact')],
  ];
  if (auth()->check()) {
    $activePlan = app(\App\Services\PlanAccessService::class)->resolveActivePlanForUserId((int) auth()->id());
    if (strtolower(trim((string) ($activePlan?->slug ?? 'free'))) === 'free') {
      $at = array_search('pricing', array_column($authNavLinks, 'route'), true);
      array_splice($authNavLinks, $at === false ? count($authNavLinks) : $at, 0, [['route' => 'demo.page', 'label' => __('ui.nav.demo')]]);
    }
  }
  // Agents only for whom Agents → Settings opens them (everyone, or the admin email before launch).
  $agentsOpen = \App\Support\Agents\AgentAccess::openTo(auth()->user());
  if (! $agentsOpen) {
    $navLinks = array_values(array_filter($navLinks, fn ($l) => $l['route'] !== 'agents-landing'));
    $authNavLinks = array_values(array_filter($authNavLinks, fn ($l) => $l['route'] !== 'agents-landing'));
  }
  // Inside the Listen app (App\Support\InApp\InApp) nothing is sold: no home page, plans or
  // extension in the menu; the logo leads to the studio, and "Your plan" stands in for billing.
  $inApp = \App\Support\InApp\InApp::hidesPlans();
  $brandHref = $inApp ? \App\Support\InApp\InApp::homeUrl() : route('home');
  if ($inApp) {
    $navLinks = [
      ['route' => 'samples', 'label' => __('ui.nav.samples')],
      ['route' => 'contact', 'label' => __('ui.nav.contact')],
    ];
    $inAppMemberLinks = [
      ['route' => 'dashboard', 'label' => __('ui.nav.dashboard')],
      ['route' => 'samples', 'label' => __('ui.nav.samples')],
    ];
    if ($agentsOpen) {
      $inAppMemberLinks[] = ['route' => 'voice-agents.index', 'label' => __('agents.switch_agents')];
    }
    if (in_array('demo.page', array_column($authNavLinks, 'route'), true)) {
      $inAppMemberLinks[] = ['route' => 'demo.page', 'label' => __('ui.nav.demo')];
    }
    $inAppMemberLinks[] = ['route' => 'app.plan', 'label' => __('app.plan.title')];
    $inAppMemberLinks[] = ['route' => 'contact', 'label' => __('ui.nav.contact')];
    $authNavLinks = $inAppMemberLinks;
  }
  // A signed-in member in the app gets an app, not a website: no menu of pages, only the tools
  // on a bar at the bottom (Studio, Agents, Voices, Account). Help, language and signing out are
  // on the Account page (app/plan).
  $appTabs = $inApp && auth()->check();
  $appTabLinks = [];
  if ($appTabs) {
    $onAgents = str_starts_with($currentRoute, 'voice-agents.');
    $onVoices = $currentRoute === 'samples';
    $onAccount = in_array($currentRoute, ['app.plan', 'app.upgrade', 'app.consent', 'account.delete', 'contact'], true) || str_starts_with($currentRoute, 'legal.');
    // A free member with nothing to spend in the studio has the demo as their studio (InApp::studioUrl).
    $appTabLinks[] = ['key' => 'studio', 'href' => \App\Support\InApp\InApp::studioUrl(auth()->user()), 'label' => __('agents.switch_studio'), 'on' => ! $onAgents && ! $onVoices && ! $onAccount,
      'icon' => '<path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0M12 18v3"/>'];
    if ($agentsOpen) {
      $appTabLinks[] = ['key' => 'agents', 'href' => route('voice-agents.index'), 'label' => __('agents.switch_agents'), 'on' => $onAgents,
        'icon' => '<path d="M21 12a8 8 0 0 1-11.8 7L4 20l1.1-4.6A8 8 0 1 1 21 12z"/><path d="M9 11v2M12 9.5v5M15 11v2"/>'];
    }
    $appTabLinks[] = ['key' => 'voices', 'href' => route('samples'), 'label' => __('app.tabs.voices'), 'on' => $onVoices,
      'icon' => '<path d="M4 10v4M8 6v12M12 3v18M16 7v10M20 10v4"/>'];
    $appTabLinks[] = ['key' => 'account', 'href' => route('app.plan'), 'label' => __('app.tabs.account'), 'on' => $onAccount,
      'icon' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>'];
  }
  // The link that is lit: the page's own, and Dashboard anywhere in the app (Studio or Agents).
  $navActive = fn (string $route) => $currentRoute === $route || ($route === 'dashboard' && str_starts_with($currentRoute, 'voice-agents.'));
  // The yearly offer bar above the header, on the public pages while the admin has it on.
  $offerBanner = $appTabs ? null : \App\Support\YearlyOfferBanner::forPage($currentRoute, auth()->user(), $currentLocaleCode);
@endphp

@include('components.offer-banner', ['offerBanner' => $offerBanner])
<header class="app-header {{ $appTabs ? 'is-app' : '' }}">
  <div class="header-inner">
    <a class="brand" href="{{ $brandHref }}" aria-label="{{ __('ui.header.brand_home', ['name' => $brandName]) }}">
      @if($logoUrl)
        <img src="{{ $logoUrl }}" alt="{{ $brandName }}" style="max-height: 40px; width: auto;" />
      @else
        @if($isArabicUi)
          <img src="{{ \App\Support\VersionedAsset::url('images/logo-ar-dark.svg') }}" alt="منصة إسمع" class="site-logo logo-dark">
          <img src="{{ \App\Support\VersionedAsset::url('images/logo-ar-light.svg') }}" alt="منصة إسمع" class="site-logo logo-light">
        @else
          <img src="{{ \App\Support\VersionedAsset::url('images/logo-dark.svg') }}" alt="Listen" class="site-logo logo-dark">
          <img src="{{ \App\Support\VersionedAsset::url('images/logo-light.svg') }}" alt="Listen" class="site-logo logo-light">
        @endif
      @endif
    </a>

    {{-- The middle of the bar: the links. --}}
    <div class="header-center">
    @unless($appTabs)
    <nav class="desktop-nav" aria-label="{{ __('ui.header.main_nav') }}">
      @foreach(auth()->check() ? $authNavLinks : $navLinks as $link)
        <a href="{{ $link['href'] ?? route($link['route']) }}" class="nav-link {{ $navActive($link['route']) ? 'active' : '' }}" @if($link['route'] === 'app.plan') data-in-app-plan @endif @if($navActive($link['route'])) aria-current="page" @endif>{{ $link['label'] }}</a>
      @endforeach
    </nav>
    @endunless
    </div>

    <div class="header-actions">
      @if($inApp)
      {{-- In the app, as on the sign-in page: one link to the other language, in its own name. On
           the account page it leads back to that page, so it is marked as the page's own link. --}}
      @foreach($languageLinks as $language)
        @unless($language['active'])
          <a class="app-lang" href="{{ $language['url'] }}" hreflang="{{ $language['code'] }}" lang="{{ $language['code'] }}" data-in-app-plan aria-label="{{ __('design.auth.switch_language') }}">{{ $language['code'] === 'ar' ? 'العربية' : 'English' }}</a>
        @endunless
      @endforeach
      @else
      <div class="locale-switch {{ $isArabicUi ? 'ar-active' : '' }}" aria-label="{{ __('ui.locale.switch') }}">
        <span class="locale-indicator" aria-hidden="true"></span>
        @foreach($languageLinks as $language)
          <a
            href="{{ $language['url'] }}"
            hreflang="{{ $language['code'] }}"
            class="locale-link {{ $language['active'] ? 'active' : '' }}"
          >{{ $language['label'] }}</a>
        @endforeach
      </div>
      @endif

      <button type="button" class="btn-icon theme-toggle" id="themeToggle" data-theme-toggle aria-label="{{ __('ui.header.toggle_theme') }}">
        <svg class="icon sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"></path></svg>
        <svg class="icon moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 1 0 9.8 9.8z"></path></svg>
      </button>

      @if($appTabs)
      @elseauth
        {{-- data-clarity-mask: the member's name, picture and e-mail never show in visit recordings (App\Support\Clarity). --}}
        <div class="user-menu" id="userMenu" data-clarity-mask="True">
          <button type="button" class="user-trigger" id="userMenuTrigger" aria-expanded="false" aria-haspopup="true">
            <div class="user-avatar">
              @if(auth()->user()->google_avatar)
                <img src="{{ auth()->user()->google_avatar }}" alt="{{ auth()->user()->name }}" />
              @else
                {{-- The name's first letter in any script (أحمد → أ). --}}
                {{ mb_strtoupper(mb_substr(preg_replace('/[^\p{L}]/u', '', auth()->user()->name ?? '') ?: 'U', 0, 1)) }}
              @endif
            </div>
            {{-- The first name only, so a long name never pushes the header off the screen (the full name is in the menu). --}}
            <span class="user-name" title="{{ auth()->user()->name }}">{{ \Illuminate\Support\Str::of((string) auth()->user()->name)->squish()->explode(' ')->first() ?: auth()->user()->name }}</span>
            <svg class="chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
          </button>
          <div class="user-dropdown" id="userDropdown">
            <div class="dropdown-header">
              <div class="dropdown-avatar">
                @if(auth()->user()->google_avatar)
                  <img src="{{ auth()->user()->google_avatar }}" alt="{{ auth()->user()->name }}" />
                @else
                  {{ mb_strtoupper(mb_substr(preg_replace('/[^\p{L}]/u', '', auth()->user()->name ?? '') ?: 'U', 0, 1)) }}
                @endif
              </div>
              <div class="dropdown-user-info">
                <strong>{{ auth()->user()->name }}</strong>
                <span dir="ltr">{{ auth()->user()->displayContact() }}</span>
              </div>
            </div>
            <div class="dropdown-divider"></div>
            <a href="{{ route('dashboard') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>
              {{ __('ui.nav.dashboard') }}
            </a>
            @if($agentsOpen)
            <a href="{{ route('voice-agents.index') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0M12 18v3"/></svg>
              {{ __('agents.my_agents') }}
            </a>
            @endif
            @if($inApp)
            <a href="{{ route('app.plan') }}" class="dropdown-item" data-in-app-plan>
              <svg viewBox="0 0 24 24"><path d="M12 2v6M6 8h12M4 12h16M7 16h10M9 20h6"/></svg>
              {{ __('app.plan.title') }}
            </a>
            @else
            <a href="{{ route('browsers-extension.page') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
              {{ __('ui.nav.extension') }}
            </a>
            <a href="{{ route('developers.keys') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M8 9l-4 3 4 3M16 9l4 3-4 3M14 5l-4 14"/></svg>
              {{ __('developers.nav') }}
            </a>
            <a href="{{ route('billing.page') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M3 7h18v10H3zM3 10h18"/></svg>
              {{ __('ui.nav.billing') }}
            </a>
            <a href="{{ route('manage-subscription.page') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M12 2v6M6 8h12M4 12h16M7 16h10M9 20h6"/></svg>
              {{ __('ui.nav.manage_subscription') }}
            </a>
            <a href="{{ route('pricing') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
              {{ __('ui.nav.pricing') }}
            </a>
            @endif
            @if(auth()->user()->is_admin && ! $inApp)
            <div class="dropdown-divider"></div>
            <a href="{{ url('/admin') }}" class="dropdown-item">
              <svg viewBox="0 0 24 24"><path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/></svg>
              {{ __('ui.nav.admin_dashboard') }}
            </a>
            @endif
            <div class="dropdown-divider"></div>
            <form method="POST" action="{{ route('logout') }}">
              @csrf
              <button type="submit" class="dropdown-item logout">
                <svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
                {{ __('ui.nav.sign_out') }}
              </button>
            </form>
          </div>
        </div>
      @else
        <div class="auth-buttons">
          <a class="btn btn-ghost" href="{{ route('login') }}">{{ __('ui.nav.sign_in') }}</a>
          <a class="btn btn-primary" href="{{ route('register') }}">{{ __('ui.nav.get_started') }}</a>
        </div>
      @endif
    </div>

    @unless($appTabs)
    <button type="button" class="mobile-toggle" id="mobileMenuToggle" aria-label="{{ __('ui.header.toggle_menu') }}" aria-expanded="false">
      <span class="hamburger"></span>
    </button>
    @endunless
  </div>

</header>

@if($appTabs)
<nav class="app-tabs" aria-label="{{ __('ui.header.main_nav') }}">
  @foreach($appTabLinks as $tab)
    <a href="{{ $tab['href'] }}" class="app-tab {{ $tab['on'] ? 'is-on' : '' }}" data-app-tab="{{ $tab['key'] }}" @if($tab['key'] === 'account') data-in-app-plan @endif @if($tab['on']) aria-current="page" @endif>
      <svg viewBox="0 0 24 24" aria-hidden="true">{!! $tab['icon'] !!}</svg>
      <span>{{ $tab['label'] }}</span>
    </a>
  @endforeach
</nav>
@else
<div class="mobile-nav" id="mobileNav" aria-hidden="true">
  <nav class="mobile-nav-inner">
    <div class="mobile-nav-top">
      <a class="mobile-nav-brand" href="{{ $brandHref }}" aria-label="{{ __('ui.header.brand_home', ['name' => $brandName]) }}">
        @if($logoUrl)
          <img src="{{ $logoUrl }}" alt="{{ $brandName }}" />
        @else
          @if($isArabicUi)
            <img src="{{ \App\Support\VersionedAsset::url('images/logo-ar-dark.svg') }}" alt="منصة إسمع" class="site-logo logo-dark">
            <img src="{{ \App\Support\VersionedAsset::url('images/logo-ar-light.svg') }}" alt="منصة إسمع" class="site-logo logo-light">
          @else
            <img src="{{ \App\Support\VersionedAsset::url('images/logo-dark.svg') }}" alt="Listen" class="site-logo logo-dark">
            <img src="{{ \App\Support\VersionedAsset::url('images/logo-light.svg') }}" alt="Listen" class="site-logo logo-light">
          @endif
        @endif
      </a>
      <div class="mobile-nav-tools">
        <button type="button" class="btn-icon theme-toggle" data-theme-toggle data-mobile-menu-stay-open aria-label="{{ __('ui.header.toggle_theme') }}">
          <svg class="icon sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"></path></svg>
          <svg class="icon moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 1 0 9.8 9.8z"></path></svg>
        </button>
        <button type="button" class="btn-icon mobile-close" id="mobileMenuClose" aria-label="{{ __('ui.header.close_menu') }}">
          <svg class="close-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6l-12 12"/></svg>
        </button>
      </div>
    </div>
    @unless($inApp)
    <div class="mobile-nav-divider"></div>
    <div class="mobile-locale-switch {{ $isArabicUi ? 'ar-active' : '' }}" aria-label="{{ __('ui.locale.switch') }}">
      <span class="locale-indicator" aria-hidden="true"></span>
      @foreach($languageLinks as $language)
        <a
          href="{{ $language['url'] }}"
          hreflang="{{ $language['code'] }}"
          class="locale-link {{ $language['active'] ? 'active' : '' }}"
        >{{ $language['label'] }}</a>
      @endforeach
    </div>
    @endunless
    <div class="mobile-nav-divider"></div>
    @auth
      @foreach($authNavLinks as $link)
        <a href="{{ route($link['route']) }}" class="mobile-nav-link {{ $navActive($link['route']) ? 'active' : '' }}" @if($link['route'] === 'app.plan') data-in-app-plan @endif>{{ $link['label'] }}</a>
      @endforeach
      @if(auth()->user()->is_admin && ! $inApp)
      <a href="{{ url('/admin') }}" class="mobile-nav-link">{{ __('ui.nav.admin_dashboard') }}</a>
      @endif
      <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="mobile-nav-link logout">{{ __('ui.nav.sign_out') }}</button>
      </form>
    @else
      @foreach($navLinks as $link)
        <a href="{{ $link['href'] ?? route($link['route']) }}" class="mobile-nav-link {{ $navActive($link['route']) ? 'active' : '' }}">{{ $link['label'] }}</a>
      @endforeach
      <div class="mobile-nav-divider"></div>
      <a href="{{ route('login') }}" class="mobile-nav-link">{{ __('ui.nav.sign_in') }}</a>
      <a href="{{ route('register') }}" class="btn btn-primary mobile-cta">{{ __('ui.nav.get_started_free') }}</a>
    @endauth
  </nav>
</div>
@endif
