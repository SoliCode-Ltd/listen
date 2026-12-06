{{-- The list of guides (/guides, App\Support\SeoGuides). --}}
@include('components.page-head', ['pageTitle' => '', 'page' => $page, 'faqItems' => []])
  <link rel="stylesheet" href="{{ asset('css/seo-page.css') }}?v={{ filemtime(public_path('css/seo-page.css')) }}">
</head>
<body>
  @php
    $isArabic = app()->getLocale() === 'ar' || str_starts_with((string) app()->getLocale(), 'ar');
    $guideLocale = $isArabic ? 'ar' : 'en';
    $breadcrumbs = \App\Support\SeoHelper::breadcrumbs($page);
  @endphp
  @include('components.header')

  <main class="sp gd container">
    <header class="gd-hero">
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
      <h1>{{ \App\Support\SeoGuides::hubTitle($guideLocale) }}</h1>
      <p class="gd-lead">{{ \App\Support\SeoGuides::hubDescription($guideLocale) }}</p>
    </header>

    <ul class="gd-index">
      @foreach($guides as $guide)
        <li>
          <a href="{{ route('seo.guide', ['guide' => $guide['slug']]) }}">
            <h2>{{ $guide['label'] }}</h2>
            <p>{{ $guide['summary'] }}</p>
            <span class="gd-more">{{ $isArabic ? 'اقرأ الدليل' : 'Read the guide' }}</span>
          </a>
        </li>
      @endforeach
    </ul>

    <section class="sp-cta">
      <div>
        <h2>{{ $isArabic ? 'جرّب على نصك أنت' : 'Try it on your own script' }}</h2>
        <p>{{ $isArabic ? 'الصق نصك، اختر اللهجة والصوت، واسمع النتيجة في ثوانٍ.' : 'Paste your script, choose the dialect and the voice, and hear the result in seconds.' }}</p>
      </div>
      <div class="sp-actions">
        <a class="btn btn-primary" href="{{ $ctaPrimaryUrl }}">{{ $isArabic ? 'افتح الاستوديو' : 'Open the studio' }}</a>
      </div>
    </section>
  </main>

  @include('components.footer')
  @include('components.scripts')
  @include('components.motion')
</body>
</html>
