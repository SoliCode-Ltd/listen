{{-- "Manage subscription" for a member on the free plan who never bought anything (BillingController::manage). --}}
@include('components.page-head', ['pageTitle' => __('ui.seo.manage_subscription_title'), 'page' => 'manage_subscription'])
  <link rel="stylesheet" href="{{ asset('css/dub-studio.css') }}?v={{ filemtime(public_path('css/dub-studio.css')) }}">
  <style>
    /* A short page: the footer stays at the bottom of a tall screen. */
    body { display: flex; flex-direction: column; min-height: 100vh; min-height: 100dvh; }
    .main-content { flex: 1 0 auto; padding: 1.5rem 0 3rem; }
    .main-content h1 { margin: 0 0 1.2rem; font-size: 1.75rem; }
  </style>
</head>
<body>
  @include('components.header')

  <main class="container main-content">
    <h1>{{ __('ui.manage_subscription.title') }}</h1>
    <x-plan-invite :title="__('ui.manage_subscription.free_title')" :text="__('ui.manage_subscription.free_text')" :url="route('pricing')" strong>
      <svg viewBox="0 0 24 24"><rect x="3" y="5.500" width="18" height="13" rx="2.500"/><path d="M3 10h18M7 14.500h4"/></svg>
    </x-plan-invite>
  </main>

  @include('components.footer')
  @include('components.scripts')
</body>
</html>
