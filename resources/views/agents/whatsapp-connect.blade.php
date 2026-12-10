{{-- Connecting a WhatsApp number in a browser: the page the iPhone and Android apps open in the
     phone's browser, as Meta's sign-up does not open inside an app (AgentWhatsAppController::page).
     The same WhatsApp section as on the agent's Go live (without its own heading: this page's is
     above it); just after a number is connected and answers no PIN, a line saying the member can
     go back to the app. --}}
@php($pageTitle = __($whatsapp['numbers']->isNotEmpty() ? 'agents.whatsapp.page.title_connected' : 'agents.whatsapp.page.title', ['name' => $agent->name]))
@include('components.page-head', ['pageTitle' => $pageTitle])
  <meta name="robots" content="noindex, nofollow">
  <link rel="stylesheet" href="{{ asset('css/agents.css') }}?v={{ filemtime(public_path('css/agents.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/agents-phone.css') }}?v={{ filemtime(public_path('css/agents-phone.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/agents-whatsapp.css') }}?v={{ filemtime(public_path('css/agents-whatsapp.css')) }}">
</head>
<body>
  @include('components.header')
  <main class="ag ag-page ag-wa-page" id="agents">
    <header class="ag-wa-page-head">
      <h1>{{ $pageTitle }}</h1>
      <p>{{ \App\Support\WhatsApp\AgentWhatsApp::say('page.text', $agent) }}</p>
    </header>
    @if(! empty($whatsapp['just_connected']))
      <div class="ag-card ag-wa-done" role="status">
        <p>{{ __('agents.whatsapp.page.done') }}</p>
        <a class="ag-btn ag-btn-sm" href="{{ route('voice-agents.show', $agent) }}#live">{{ __('agents.whatsapp.page.back', ['name' => $agent->name]) }}</a>
      </div>
    @endif
    <div class="ag-live">
      @include('agents.partials.whatsapp', ['agent' => $agent, 'whatsapp' => $whatsapp, 'head' => false])
    </div>
    <div class="ag-toast" data-ag-toast role="status" aria-live="polite"></div>
  </main>
  <script>window.LISTEN_AGENTS = { csrf: @json(csrf_token()) };</script>
  @include('components.scripts')
  <script src="{{ asset('js/agents-whatsapp.js') }}?v={{ filemtime(public_path('js/agents-whatsapp.js')) }}" defer></script>
</body>
</html>
