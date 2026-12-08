@include('components.page-head', ['pageTitle' => '', 'page' => $page, 'faqItems' => $faqItems ?? []])
  <link rel="stylesheet" href="{{ asset('css/seo-page.css') }}?v={{ filemtime(public_path('css/seo-page.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/seo-compare.css') }}?v={{ filemtime(public_path('css/seo-compare.css')) }}">
</head>
<body>
  @php
    // Listen's plans beside another company's (App\Support\SeoComparePages): the one page
    // where that company is named, in plain text.
    $isArabic = app()->getLocale() === 'ar' || str_starts_with((string) app()->getLocale(), 'ar');
    $compare = \App\Support\SeoComparePages::class;
    $other = $compare::OTHER;
    $breadcrumbs = \App\Support\SeoHelper::breadcrumbs($page);
    $minutesWord = $isArabic ? 'دقيقة' : 'minutes';
    $columns = $isArabic ? ['الباقة', 'شهرياً', 'الدقائق', 'سعر الدقيقة'] : ['Plan', 'Monthly', 'Minutes', 'Per minute'];
  @endphp
  @include('components.header')

  <main class="sp container">
    <header class="sp-hero">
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
          <a class="btn btn-ghost" href="{{ route('pricing') }}">{{ __('ui.nav.pricing') }}</a>
        </div>
        <dl class="sp-facts">
          @foreach($pageContent['facts'] as [$number, $label])
            <div><dt>{{ $number }}</dt><dd>{{ $label }}</dd></div>
          @endforeach
        </dl>
      </div>
    </header>

    @if($pageContent['pairs'] !== [])
      <section class="sp-row">
        <div class="sp-head">
          <h2>{{ $pageContent['pairs_title'] }}</h2>
          <p>{{ $pageContent['pairs_intro'] }}</p>
        </div>
        <div class="sp-body cmp-pairs">
          @foreach($pageContent['pairs'] as $pair)
            @php $share = max(4, (int) round($pair['other']['minutes'] / max(1, $pair['listen']['minutes']) * 100)); @endphp
            <article class="cmp-pair">
              <p class="cmp-price"><span class="cmp-num">${{ $pair['price'] }}</span> <small>{{ $isArabic ? 'شهرياً' : 'a month' }}</small></p>
              <div class="cmp-side is-listen">
                <p class="cmp-who">{{ $isArabic ? 'إسمع' : 'Listen' }} <small>{{ $pair['listen']['name'] }}</small></p>
                <p class="cmp-minutes"><span class="cmp-num">{{ number_format($pair['listen']['minutes']) }}</span> {{ $minutesWord }}</p>
                <div class="cmp-track" aria-hidden="true"><span style="width: 100%"></span></div>
              </div>
              <div class="cmp-side">
                <p class="cmp-who">{{ $other }} <small>{{ $pair['other']['name'] }}</small></p>
                <p class="cmp-minutes">{{ $isArabic ? 'نحو' : 'about' }} <span class="cmp-num">{{ number_format($pair['other']['minutes']) }}</span> {{ $minutesWord }}</p>
                <div class="cmp-track" aria-hidden="true"><span style="width: {{ $share }}%"></span></div>
              </div>
              <p class="cmp-times">{{ $isArabic ? 'دقائق أكثر بـ'.$compare::times($pair['times']).' مرة في إسمع' : $compare::times($pair['times']).' times the minutes on Listen' }}</p>
            </article>
          @endforeach
        </div>
      </section>
    @endif

    <section class="sp-row">
      <div class="sp-head">
        <h2>{{ $pageContent['tables_title'] }}</h2>
        <p>{{ $pageContent['tables_intro'] }}</p>
      </div>
      <div class="sp-body">
        <div class="cmp-tables">
          <div class="cmp-table is-listen">
            <h3>{{ $isArabic ? 'إسمع' : 'Listen' }}</h3>
            <table>
              <thead><tr>@foreach($columns as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
              <tbody>
                @foreach($pageContent['listen'] as $plan)
                  <tr>
                    <th scope="row">{{ $plan['name'] }}</th>
                    <td><span class="cmp-num">{{ $compare::money($plan['cents']) }}</span></td>
                    <td><span class="cmp-num">{{ number_format($plan['minutes']) }}</span></td>
                    <td><span class="cmp-num">{{ $compare::perMinute($plan['cents'], $plan['minutes']) }}</span></td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          <div class="cmp-table">
            <h3>{{ $other }}</h3>
            <table>
              <thead><tr>@foreach($columns as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
              <tbody>
                @foreach($compare::OTHER_PLANS as $plan)
                  <tr>
                    <th scope="row">{{ $plan['name'] }}</th>
                    <td><span class="cmp-num">${{ number_format($plan['price']) }}</span></td>
                    <td><span class="cmp-num">≈ {{ number_format($plan['minutes']) }}</span></td>
                    <td><span class="cmp-num">{{ $compare::perMinute($plan['price'] * 100, $plan['minutes']) }}</span></td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>
        @if($pageContent['small'] !== '')
          <p class="cmp-small">{{ $pageContent['small'] }}</p>
        @endif
        <p class="cmp-basis">{{ $pageContent['basis'] }}</p>
      </div>
    </section>

    <section class="sp-row">
      <div class="sp-head">
        <h2>{{ $pageContent['highlights_title'] }}</h2>
        <p>{{ $pageContent['highlights_intro'] }}</p>
      </div>
      <ul class="sp-body sp-list">
        @foreach($pageContent['highlights'] as $item)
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
  </main>

  @include('components.footer')
  @include('components.scripts')
  @include('components.motion')
</body>
</html>
