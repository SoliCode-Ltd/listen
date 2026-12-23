@include('components.page-head', ['pageTitle' => '', 'page' => $page, 'faqItems' => $faqItems ?? []])
  <link rel="stylesheet" href="{{ asset('css/seo-page.css') }}?v={{ filemtime(public_path('css/seo-page.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/seo-claude.css') }}?v={{ filemtime(public_path('css/seo-claude.css')) }}">
</head>
<body>
  @php
    // Text to speech in Claude (App\Support\SeoClaudePage): the one search page where Claude is
    // named, in plain text. The steps are the developers page's own, through the same renderer.
    $isArabic = app()->getLocale() === 'ar' || str_starts_with((string) app()->getLocale(), 'ar');
    $breadcrumbs = \App\Support\SeoHelper::breadcrumbs($page);
    $ui = fn (string $text) => \App\Support\Api\ApiDocs::screenText($text);
    $address = url('/mcp');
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
        <p class="cl-who">{{ $pageContent['who'] }}</p>
        <dl class="sp-facts">
          @foreach($pageContent['facts'] as [$number, $label])
            <div><dt>{{ $number }}</dt><dd>{{ $label }}</dd></div>
          @endforeach
        </dl>
      </div>

      {{-- One request and its answer, as the chat shows them: words only, no picture of anyone's screen. --}}
      @php $first = $pageContent['examples'][0]; @endphp
      <div class="sp-stage cl-chat" aria-hidden="true">
        <p class="cl-bubble is-ask">{{ $first['ask'] }}</p>
        <div class="cl-bubble is-answer">
          <p>{{ $first['does'] }}</p>
          <div class="cl-clip">
            <span class="cl-play"></span>
            <span class="cl-wave">@for($i = 0; $i < 34; $i++)<i style="height: {{ (int) round(22 + 78 * abs(sin($i * 0.55) * cos($i * 0.17 + 0.4))) }}%"></i>@endfor</span>
            <span class="cl-file" dir="ltr">MP3</span>
          </div>
        </div>
      </div>
    </header>

    <section class="sp-row">
      <div class="sp-head">
        <h2>{{ $pageContent['examples_title'] }}</h2>
        <p>{{ $pageContent['examples_intro'] }}</p>
      </div>
      <div class="sp-body">
        <ul class="cl-asks">
          @foreach($pageContent['examples'] as $example)
            <li>
              <p class="cl-ask"><span class="cl-sr">{{ $pageContent['ask_label'] }}: </span>{{ $example['ask'] }}</p>
              <p class="cl-does">{{ $example['does'] }}</p>
              @if($example['only'] ?? null)<p class="cl-only">{{ $example['only'] }}</p>@endif
            </li>
          @endforeach
        </ul>
        @if($pageContent['examples_note'])<p class="cl-note">{{ $pageContent['examples_note'] }}</p>@endif
      </div>
    </section>

    {{-- What each plan that connects gives, read from the plans as they are now (App\Support\AiAppPlans). No prices. --}}
    @if($plans = $pageContent['plans'])
      {{-- Past four plans the table takes the page's whole width, its heading above it. --}}
      <section class="sp-row{{ count($plans['names']) > 4 ? ' cl-row-wide' : '' }}" id="plans">
        <div class="sp-head">
          <h2>{{ $plans['title'] }}</h2>
          <p>{{ $plans['intro'] }}</p>
        </div>
        <div class="sp-body">
          @if(count($plans['names']) > 2)<p class="cl-swipe">{{ $plans['swipe'] }}</p>@endif
          <div class="cl-plans" role="region" aria-label="{{ $plans['title'] }}" tabindex="0">
            <table>
              <thead>
                <tr>
                  <th scope="col">{{ $plans['corner'] }}</th>
                  @foreach($plans['names'] as $planName)
                    <th scope="col">{{ $planName }}</th>
                  @endforeach
                </tr>
              </thead>
              <tbody>
                @foreach($plans['rows'] as $row)
                  <tr @class(['is-same' => ! $row['differs']])>
                    <th scope="row">{{ $row['label'] }}</th>
                    @foreach($row['values'] as $value)
                      @if($value === null)
                        <td class="is-none"><span aria-hidden="true">—</span> <span class="cl-sr">{{ $plans['none'] }}</span></td>
                      @else
                        <td>{{ $value }}</td>
                      @endif
                    @endforeach
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          <p class="cl-note">@if($plans['dialogue']){{ $plans['dialogue'] }} @endif{{ $plans['note'] }} <a href="{{ route('pricing') }}">{{ $plans['link'] }}</a>.</p>
        </div>
      </section>
    @endif

    <section class="sp-row" id="connect">
      <div class="sp-head">
        <h2>{{ $pageContent['connect_title'] }}</h2>
        <p>{!! $ui($pageContent['connect_intro']) !!}</p>
      </div>
      <div class="sp-body cl-connect">
        <div class="cl-address">
          <span class="cl-address-label" id="clAddressLabel">{{ $pageContent['address_label'] }}</span>
          <code dir="ltr" id="clAddress">{{ $address }}</code>
          <button type="button" class="cl-copy" data-copy="{{ $address }}" data-copied="{{ $pageContent['copied'] }}" aria-describedby="clAddressLabel">{{ $pageContent['copy'] }}</button>
        </div>

        <h3>{{ $pageContent['web_title'] }}</h3>
        <ol class="cl-steps">
          @foreach($pageContent['steps'] as $step)
            <li>{!! $ui($step) !!}</li>
          @endforeach
        </ol>
        <p class="cl-note">{!! $ui($pageContent['team']) !!}</p>

        <h3>{{ $pageContent['code_title'] }}</h3>
        <p class="cl-text">{!! $ui($pageContent['code_body']) !!}</p>
        <pre class="cl-code" dir="ltr"><code>{{ $pageContent['command'] }}</code></pre>

        <p class="cl-note">{{ $pageContent['help'] }} <a href="{{ route('developers') }}#mcp-claude-help">{{ $pageContent['help_link'] }}</a>.</p>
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
        <h2>{{ $pageContent['voices_title'] }}</h2>
        <p>{{ $pageContent['voices_intro'] }}</p>
      </div>
      <ul class="sp-body sp-list">
        @foreach($pageContent['voices'] as $item)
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
        <a class="btn btn-ghost" href="{{ route('pricing') }}">{{ __('ui.nav.pricing') }}</a>
      </div>
    </section>

    <p class="cl-independent">{{ $pageContent['independent'] }}</p>
  </main>

  @include('components.footer')
  @include('components.scripts')
  @include('components.motion')
  <script>
    // Copy Listen's address; the button says so for a moment.
    document.querySelectorAll('.cl-copy').forEach(function (button) {
      var label = button.textContent;
      button.addEventListener('click', function () {
        if (!navigator.clipboard) { return; }
        navigator.clipboard.writeText(button.dataset.copy).then(function () {
          button.textContent = button.dataset.copied;
          setTimeout(function () { button.textContent = label; }, 1600);
        });
      });
    });
  </script>
</body>
</html>
