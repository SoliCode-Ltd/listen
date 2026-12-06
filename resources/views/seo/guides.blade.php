{{-- The list of guides (/guides, App\Support\SeoGuides). --}}
@include('components.page-head', ['pageTitle' => '', 'page' => $page, 'faqItems' => []])
  <link rel="stylesheet" href="{{ asset('css/voice-showcase.css') }}?v={{ filemtime(public_path('css/voice-showcase.css')) }}">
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
    <header class="gd-hub-hero">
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
      <p class="sp-intro">{{ \App\Support\SeoGuides::hubDescription($guideLocale) }}</p>
    </header>

    <ul class="gd-index">
      @foreach($guides as $guide)
        @php
          $content = \App\Support\SeoGuides::content($guide['slug'], $guideLocale);
          $thumbs = [];
          foreach (['dark', 'light'] as $look) {
            $file = 'images/guides/'.$content['shots']."/picker-{$guideLocale}-{$look}.webp";
            if (is_file(public_path($file))) {
              $thumbs[$look] = asset($file).'?v='.filemtime(public_path($file));
            }
          }
        @endphp
        <li>
          <a href="{{ route('seo.guide', ['guide' => $guide['slug']]) }}">
            @if(count($thumbs) === 2)
              <div class="gd-thumb" aria-hidden="true">
                @foreach($thumbs as $look => $src)
                  <img class="gd-shot-{{ $look }}" src="{{ $src }}" alt="" loading="lazy" decoding="async">
                @endforeach
              </div>
            @endif
            <div>
              <h2>{{ $guide['label'] }}</h2>
              <p>{{ $guide['summary'] }}</p>
              <p class="gd-count">{{ $isArabic ? count($content['steps']).' خطوات مصوّرة' : count($content['steps']).' illustrated steps' }}</p>
            </div>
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
