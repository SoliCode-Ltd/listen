{{-- One guide (/guides/{slug}, App\Support\SeoGuides): an article, not a landing page. It opens
     with what the reader will be able to do, then numbered steps with the studio's own screens,
     advice in sections, the studio's recordings, a FAQ and where to go next. No price and no
     link to the plans: the same page is read inside the apps. --}}
@include('components.page-head', ['pageTitle' => '', 'page' => $page, 'faqItems' => $faqItems ?? []])
  <link rel="stylesheet" href="{{ asset('css/voice-showcase.css') }}?v={{ filemtime(public_path('css/voice-showcase.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/seo-page.css') }}?v={{ filemtime(public_path('css/seo-page.css')) }}">
</head>
<body>
  @php
    $isArabic = app()->getLocale() === 'ar' || str_starts_with((string) app()->getLocale(), 'ar');
    $guideLocale = $isArabic ? 'ar' : 'en';
    $breadcrumbs = \App\Support\SeoHelper::breadcrumbs($page);
    $samples = $samples ?? ['lead' => null, 'more' => [], 'title' => '', 'note' => ''];
    $cards = array_values(array_filter(array_merge([$samples['lead'] ?? null], $samples['more'] ?? [])));
    $cards = array_slice($cards, 0, 4);
    $updated = \Illuminate\Support\Carbon::parse($pageContent['updated'] ?: now())->locale($guideLocale);
    // A step's picture: the studio's own screen in the guide's language, when the file is there.
    $shot = function (string $name) use ($guideLocale): ?array {
      $file = "images/guides/studio-{$name}-{$guideLocale}.webp";
      $path = public_path($file);
      if (! is_file($path)) {
        return null;
      }
      [$w, $h] = getimagesize($path) ?: [0, 0];

      return ['src' => asset($file).'?v='.filemtime($path), 'w' => $w, 'h' => $h];
    };
    $related = array_values(array_filter([
      ! empty($dialect) ? ['url' => route('seo.dialect', ['dialect' => $dialect]), 'label' => \App\Support\SeoDialectPages::title($dialect, $guideLocale)] : null,
      ['url' => route('seo.arabic-dialects'), 'label' => $isArabic ? 'كل اللهجات العربية' : 'All Arabic dialects'],
      ['url' => route('seo.english-accents'), 'label' => $isArabic ? 'كل اللكنات الإنجليزية' : 'All English accents'],
      ['url' => route('samples'), 'label' => __('ui.nav.samples')],
    ]));
    $featureLinks = array_map(
      fn ($l) => ['url' => route('seo.feature', ['feature' => $l['slug']]), 'label' => $l['label']],
      \App\Support\SeoFeaturePages::links($guideLocale)
    );
  @endphp
  @include('components.header')

  <main class="sp gd container">
    <article class="gd-article">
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
        <p class="gd-eyebrow">{{ $pageContent['eyebrow'] ?? '' }}</p>
        <h1>{{ $pageContent['h1'] ?? '' }}</h1>
        <p class="gd-lead">{{ $pageContent['intro'] ?? '' }}</p>
        <p class="gd-meta">
          <time datetime="{{ $updated->toDateString() }}">{{ $isArabic ? 'آخر تحديث: ' : 'Updated ' }}{{ $updated->translatedFormat('j F Y') }}</time>
          @if(! empty($pageContent['minutes']))
            <span aria-hidden="true">·</span>
            <span>{{ $isArabic ? 'قراءة '.$pageContent['minutes'].' دقائق' : $pageContent['minutes'].' min read' }}</span>
          @endif
        </p>
      </header>

      @if(! empty($pageContent['steps']))
        <section class="gd-section" id="steps">
          <h2>{{ $pageContent['steps_title'] ?? '' }}</h2>
          <ol class="gd-steps">
            @foreach($pageContent['steps'] as $step)
              @php $picture = ! empty($step['image']) ? $shot($step['image']) : null; @endphp
              <li>
                <h3>{{ $step['title'] }}</h3>
                <p>{{ $step['body'] }}</p>
                @if($picture)
                  <figure class="gd-shot">
                    <img src="{{ $picture['src'] }}" width="{{ $picture['w'] }}" height="{{ $picture['h'] }}" loading="lazy" decoding="async"
                         alt="{{ ($isArabic ? 'شاشة الاستوديو: ' : 'The studio screen: ').$step['title'] }}">
                  </figure>
                @endif
              </li>
            @endforeach
          </ol>
        </section>
      @endif

      @foreach(($pageContent['sections'] ?? []) as $section)
        <section class="gd-section">
          <h2>{{ $section['title'] }}</h2>
          @foreach(($section['body'] ?? []) as $paragraph)
            <p>{{ $paragraph }}</p>
          @endforeach
          @if(! empty($section['words']))
            <ul class="sp-chips sp-words gd-words" lang="ar" dir="rtl">
              @foreach($section['words'] as $word)
                <li>{{ $word }}</li>
              @endforeach
            </ul>
          @endif
          @if(! empty($section['list']))
            <ul class="gd-list">
              @foreach($section['list'] as $item)
                <li>{{ $item }}</li>
              @endforeach
            </ul>
          @endif
        </section>
      @endforeach

      @if($cards !== [])
        <section class="gd-section gd-samples" id="samples">
          <h2>{{ $pageContent['samples_title'] ?? '' }}</h2>
          @if(($pageContent['samples_note'] ?? '') !== '')
            <p>{{ $pageContent['samples_note'] }}</p>
          @endif
          <div class="sp-sample-grid" data-count="{{ count($cards) >= 2 ? 2 : 1 }}">
            @foreach($cards as $card)
              @include('seo.partials.sample', ['card' => $card, 'cardClass' => ''])
            @endforeach
          </div>
        </section>
      @endif

      @if(! empty($faqItems))
        <section class="gd-section">
          <h2>{{ $pageContent['faq_title'] ?? '' }}</h2>
          <div class="sp-faq">
            @foreach($faqItems as $faq)
              <details @if($loop->first) open @endif>
                <summary><h3>{{ $faq['question'] ?? '' }}</h3></summary>
                <p>{{ $faq['answer'] ?? '' }}</p>
              </details>
            @endforeach
          </div>
        </section>
      @endif
    </article>

    <section class="sp-cta">
      <div>
        <h2>{{ $pageContent['cta_title'] ?? '' }}</h2>
        <p>{{ $pageContent['cta_body'] ?? '' }}</p>
      </div>
      <div class="sp-actions">
        <a class="btn btn-primary" href="{{ $ctaPrimaryUrl }}">{{ $pageContent['cta_primary'] ?? __('ui.nav.get_started_free') }}</a>
      </div>
    </section>

    <nav class="sp-explore" aria-label="{{ $isArabic ? 'صفحات ذات صلة' : 'Related pages' }}">
      @if(! empty($otherGuides))
        <details class="sp-explore-group" open>
          <summary><h2>{{ $isArabic ? 'أدلة أخرى' : 'More guides' }}</h2></summary>
          <ul>
            @foreach($otherGuides as $link)
              <li><a href="{{ route('seo.guide', ['guide' => $link['slug']]) }}">{{ $link['label'] }}</a></li>
            @endforeach
            <li><a class="sp-all" href="{{ route('seo.guides') }}">{{ $isArabic ? 'كل الأدلة' : 'All guides' }}</a></li>
          </ul>
        </details>
      @endif
      <details class="sp-explore-group" open>
        <summary><h2>{{ $isArabic ? 'اللهجات والأصوات' : 'Dialects and voices' }}</h2></summary>
        <ul>
          @foreach($related as $link)
            <li><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
          @endforeach
        </ul>
      </details>
      @if($featureLinks !== [])
        <details class="sp-explore-group" open>
          <summary><h2>{{ $isArabic ? 'ميزات الاستوديو' : 'Studio features' }}</h2></summary>
          <ul>
            @foreach($featureLinks as $link)
              <li><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
            @endforeach
          </ul>
        </details>
      @endif
    </nav>
  </main>

  @include('components.footer')
  @include('components.scripts')
  @include('components.motion')
  @include('components.voice-player-script')
  <script>
    // On a phone the related pages start folded, one group at a time.
    if (window.matchMedia('(max-width: 760px)').matches) {
      document.querySelectorAll('.sp-explore-group').forEach(function (group) { group.removeAttribute('open'); });
    }
  </script>
</body>
</html>
