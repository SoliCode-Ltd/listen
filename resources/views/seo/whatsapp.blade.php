@include('components.page-head', ['pageTitle' => '', 'page' => $page, 'faqItems' => $faqItems ?? []])
  <link rel="stylesheet" href="{{ asset('css/seo-page.css') }}?v={{ filemtime(public_path('css/seo-page.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/seo-whatsapp.css') }}?v={{ filemtime(public_path('css/seo-whatsapp.css')) }}">
</head>
<body>
  @php
    // An AI agent for WhatsApp (App\Support\SeoWhatsAppPage): WhatsApp named in plain text, no
    // mark. Shown only while members can connect a number; every figure is read live.
    $isArabic = app()->getLocale() === 'ar' || str_starts_with((string) app()->getLocale(), 'ar');
    $breadcrumbs = \App\Support\SeoHelper::breadcrumbs($page);
    $stage = $pageContent['stage'];
  @endphp
  @include('components.header')

  <main class="sp container">
    <header class="sp-hero has-stage">
      <div class="sp-hero-copy">
        @if(count($breadcrumbs) > 1)
          <nav class="sp-crumbs" aria-label="{{ $isArabic ? 'مسار التنقل' : 'Breadcrumb' }}">
            <ol>
              @foreach($breadcrumbs as $crumb)
                <li>
                  @if($loop->last)
                    <span aria-current="page">{{ $crumb['name'] }}</span>
                  @else
                    <a href="{{ $crumb['url'] }}">{{ $crumb['name'] }}</a>
                  @endif
                </li>
              @endforeach
            </ol>
          </nav>
        @endif
        <h1>{{ $pageContent['h1'] }}</h1>
        <p class="sp-intro">{{ $pageContent['intro'] }}</p>
        <div class="sp-actions">
          <a class="btn btn-primary" href="{{ $ctaPrimaryUrl }}">{{ $pageContent['cta_primary'] }}</a>
          <a class="btn btn-ghost" href="#connect">{{ $pageContent['cta_steps'] }}</a>
        </div>
        <dl class="sp-facts">
          @foreach($pageContent['facts'] as [$number, $label])
            <div><dt>{{ $number }}</dt><dd>{{ $label }}</dd></div>
          @endforeach
        </dl>
      </div>

      {{-- A customer's message and the agent's answer, drawn in the site's own colours: no picture of anyone's app. --}}
      <div class="sp-stage wl-phone" aria-hidden="true">
        <div class="wl-top">
          <span class="wl-avatar">{{ mb_substr($stage['business'], 0, 1) }}</span>
          <span class="wl-who"><b>{{ $stage['business'] }}</b><small>{{ $stage['agent'] }}</small></span>
        </div>
        <div class="wl-chat">
          <p class="wl-msg is-in">{{ $stage['ask'] }}<time>{{ $isArabic ? '9:41 ص' : '9:41 am' }}</time></p>
          <p class="wl-msg is-out">{{ $stage['reply'] }}<time>{{ $isArabic ? '9:41 ص' : '9:41 am' }}</time></p>
          <p class="wl-saved"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>{{ $stage['saved'] }}</p>
        </div>
      </div>
    </header>

    <section class="sp-row">
      <div class="sp-head">
        <h2>{{ $pageContent['examples_title'] }}</h2>
        <p>{{ $pageContent['examples_intro'] }}</p>
      </div>
      <div class="sp-body">
        <ul class="wl-asks">
          @foreach($pageContent['examples'] as $example)
            <li>
              <p class="wl-ask" dir="auto"><span class="wl-sr">{{ $pageContent['ask_label'] }}: </span>{{ $example['ask'] }}</p>
              <p class="wl-does">{{ $example['does'] }}</p>
            </li>
          @endforeach
        </ul>
      </div>
    </section>

    <section class="sp-row">
      <div class="sp-head">
        <h2>{{ $pageContent['how_title'] }}</h2>
        <p>{{ $pageContent['how_intro'] }}</p>
      </div>
      <ul class="sp-body sp-list">
        @foreach($pageContent['points'] as $item)
          <li>
            <h3>{{ $item['title'] }}</h3>
            <p>{{ $item['body'] }}</p>
          </li>
        @endforeach
      </ul>
    </section>

    <section class="sp-row" id="connect">
      <div class="sp-head">
        <h2>{{ $pageContent['connect_title'] }}</h2>
        <p>{{ $pageContent['connect_intro'] }}</p>
      </div>
      <div class="sp-body">
        <ol class="wl-steps">
          @foreach($pageContent['steps'] as $step)
            <li>{{ $step }}</li>
          @endforeach
        </ol>
        <p class="wl-note">{{ $pageContent['phone_note'] }}</p>
      </div>
    </section>

    <section class="sp-row">
      <div class="sp-head">
        <h2>{{ $pageContent['cost_title'] }}</h2>
        <p>{{ $pageContent['cost_intro'] }}</p>
      </div>
      <ul class="sp-body sp-list">
        @foreach($pageContent['costs'] as $item)
          <li>
            <h3>{{ $item['title'] }}</h3>
            <p>{{ $item['body'] }}</p>
          </li>
        @endforeach
      </ul>
    </section>

    <section class="sp-row">
      <div class="sp-head">
        <h2>{{ $pageContent['faq_title'] }}</h2>
      </div>
      <div class="sp-body sp-faq">
        @foreach($faqItems as $faq)
          <details @if($loop->first) open @endif>
            <summary><h3>{{ $faq['question'] }}</h3></summary>
            <p>{{ $faq['answer'] }}</p>
          </details>
        @endforeach
      </div>
    </section>

    <section class="sp-cta">
      <div>
        <h2>{{ $pageContent['cta_title'] }}</h2>
        <p>{{ $pageContent['cta_body'] }}</p>
      </div>
      <div class="sp-actions">
        <a class="btn btn-primary" href="{{ $ctaPrimaryUrl }}">{{ $pageContent['cta_primary'] }}</a>
        <a class="btn btn-ghost" href="{{ route('agents-landing') }}">{{ $pageContent['agents_link'] }}</a>
      </div>
    </section>
  </main>

  @include('components.footer')
  @include('components.scripts')
  @include('components.motion')
</body>
</html>
