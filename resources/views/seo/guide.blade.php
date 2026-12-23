{{-- One guide (/guides/{slug}, App\Support\SeoGuides): a how-to, not a landing page. It opens
     with the result (a recording made in the studio), then numbered steps, each beside the
     studio's own screen in the page's language and look, then advice set as rows, more
     recordings, a FAQ and where to go next. No price and no link to the plans: the same page
     is read inside the apps. --}}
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
    $lead = $samples['lead'] ?? null;
    $cards = array_slice(array_values(array_filter($samples['more'] ?? [])), 0, 4);
    $updated = \Illuminate\Support\Carbon::parse($pageContent['updated'] ?: now())->locale($guideLocale);
    $sections = array_values($pageContent['sections'] ?? []);
    // A step's picture: the studio's own screen, in the page's language, dark and light.
    $shot = function (string $name) use ($guideLocale, $pageContent): ?array {
      $pictures = [];
      foreach (['dark', 'light'] as $look) {
        $file = 'images/guides/'.($pageContent['shots'] ?? 'general')."/{$name}-{$guideLocale}-{$look}.webp";
        $path = public_path($file);
        if (! is_file($path)) {
          return null;
        }
        [$w, $h] = getimagesize($path) ?: [0, 0];
        $pictures[$look] = ['src' => asset($file).'?v='.filemtime($path), 'w' => $w, 'h' => $h];
      }

      return $pictures;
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
    // The agent on WhatsApp among the features, only while members can connect a number
    // (App\Support\SeoWhatsAppPage): a link under the guide, never in the guide's own text.
    if (\App\Support\SeoWhatsAppPage::mentioned()) {
      $featureLinks[] = ['url' => route('seo.whatsapp'), 'label' => \App\Support\SeoWhatsAppPage::linkLabel($guideLocale)];
    }
  @endphp
  @include('components.header')

  <main class="sp gd container">
    <article>
      <header class="sp-hero{{ $lead ? ' has-stage' : '' }}">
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
          <h1>{{ $pageContent['h1'] ?? '' }}</h1>
          <p class="sp-intro">{{ $pageContent['intro'] ?? '' }}</p>
          <div class="sp-actions">
            <a class="btn btn-primary" href="{{ $ctaPrimaryUrl }}">{{ $pageContent['cta_primary'] ?? __('ui.nav.get_started_free') }}</a>
            <a class="btn btn-ghost" href="#steps">{{ $pageContent['steps_link'] ?? '' }}</a>
          </div>
          <dl class="sp-facts">
            @foreach(($pageContent['facts'] ?? []) as [$number, $label])
              <div><dt>{{ $number }}</dt><dd>{{ $label }}</dd></div>
            @endforeach
          </dl>
          <p class="gd-updated"><time datetime="{{ $updated->toDateString() }}">{{ $isArabic ? 'آخر تحديث: ' : 'Updated ' }}{{ $updated->translatedFormat('j F Y') }}</time></p>
        </div>
        @if($lead)
          <div class="sp-stage">
            <p class="sp-stage-label"><span class="sp-live" aria-hidden="true"></span>{{ $isArabic ? 'عينة حقيقية من الاستوديو' : 'A real sample from the studio' }}</p>
            @include('seo.partials.sample', ['card' => $lead, 'cardClass' => ' sp-lead'])
          </div>
        @endif
      </header>

      <nav class="gd-contents" aria-labelledby="gd-contents-title">
        <h2 id="gd-contents-title">{{ $pageContent['contents_title'] ?? '' }}</h2>
        <ol>
          <li><a href="#steps">{{ $pageContent['steps_title'] ?? '' }}</a></li>
          @foreach($sections as $section)
            <li><a href="#section-{{ $loop->iteration }}">{{ $section['title'] }}</a></li>
          @endforeach
          @if($cards !== [])
            <li><a href="#samples">{{ $pageContent['samples_title'] ?? '' }}</a></li>
          @endif
          @if(! empty($faqItems))
            <li><a href="#faq">{{ $pageContent['faq_title'] ?? '' }}</a></li>
          @endif
        </ol>
      </nav>

      @if(! empty($pageContent['steps']))
        <section class="gd-steps-section" id="steps">
          <h2>{{ $pageContent['steps_title'] ?? '' }}</h2>
          <ol class="gd-steps">
            @foreach($pageContent['steps'] as $step)
              @php $pictures = ! empty($step['image']) ? $shot($step['image']) : null; @endphp
              <li class="gd-step" id="step-{{ $loop->iteration }}">
                <div class="gd-step-copy">
                  <h3>{{ $step['title'] }}</h3>
                  <p>{{ $step['body'] }}</p>
                  @if(! empty($step['tip']))
                    <p class="gd-tip"><strong>{{ $pageContent['tip_label'] ?? '' }}</strong> {{ $step['tip'] }}</p>
                  @endif
                </div>
                @if($pictures)
                  <figure class="gd-stage">
                    <div class="gd-screen{{ in_array($step['image'], ['picker', 'style'], true) ? ' is-tall' : '' }}">
                      @foreach($pictures as $look => $picture)
                        <img class="gd-shot-{{ $look }}" src="{{ $picture['src'] }}" width="{{ $picture['w'] }}" height="{{ $picture['h'] }}" loading="lazy" decoding="async"
                             alt="{{ ($isArabic ? 'شاشة الاستوديو: ' : 'The studio screen: ').($step['caption'] ?? $step['title']) }}">
                      @endforeach
                    </div>
                    @if(! empty($step['caption']))
                      <figcaption>{{ $step['caption'] }}</figcaption>
                    @endif
                  </figure>
                @elseif(! empty($step['example']))
                  <div class="gd-stage gd-example">
                    <div class="gd-example-before">
                      <p class="gd-example-label">{{ $step['example']['before_label'] }}</p>
                      <p>{{ $step['example']['before'] }}</p>
                    </div>
                    <div class="gd-example-after">
                      <p class="gd-example-label">{{ $step['example']['after_label'] }}</p>
                      <p>{{ $step['example']['after'] }}</p>
                    </div>
                  </div>
                @endif
              </li>
            @endforeach
          </ol>
        </section>
      @endif

      @foreach($sections as $section)
        <section class="sp-row gd-row" id="section-{{ $loop->iteration }}">
          <div class="sp-head">
            <h2>{{ $section['title'] }}</h2>
          </div>
          <div class="sp-body gd-body">
            @foreach(($section['body'] ?? []) as $paragraph)
              <p>{{ $paragraph }}</p>
            @endforeach
            @if(! empty($section['pairs']))
              <table class="gd-pairs">
                <thead>
                  <tr>
                    @foreach(($section['pairs_head'] ?? []) as $heading)
                      <th scope="col">{{ $heading }}</th>
                    @endforeach
                  </tr>
                </thead>
                <tbody>
                  @foreach($section['pairs'] as $pair)
                    <tr>
                      <td lang="ar" dir="rtl">{{ $pair[0] }}</td>
                      <td lang="ar" dir="rtl"><strong>{{ $pair[1] }}</strong></td>
                      @if(isset($pair[2]))
                        <td>{{ $pair[2] }}</td>
                      @endif
                    </tr>
                  @endforeach
                </tbody>
              </table>
            @endif
            @if(! empty($section['rows']))
              <dl class="gd-rows">
                @foreach($section['rows'] as [$name, $text])
                  <div><dt>{{ $name }}</dt><dd>{{ $text }}</dd></div>
                @endforeach
              </dl>
            @endif
            @if(! empty($section['words']))
              @if(! empty($section['words_title']))
                <h3>{{ $section['words_title'] }}</h3>
              @endif
              <ul class="sp-chips sp-words" lang="ar" dir="rtl">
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
            @foreach(($section['note'] ?? []) as $paragraph)
              <p>{{ $paragraph }}</p>
            @endforeach
          </div>
        </section>
      @endforeach

      @if($cards !== [])
        <section class="sp-samples" id="samples">
          <div class="sp-head">
            <h2>{{ $pageContent['samples_title'] ?? '' }}</h2>
            @if(($pageContent['samples_note'] ?? '') !== '')
              <p>{{ $pageContent['samples_note'] }}</p>
            @endif
          </div>
          <div class="sp-sample-grid" data-count="{{ count($cards) }}">
            @foreach($cards as $card)
              @include('seo.partials.sample', ['card' => $card, 'cardClass' => ''])
            @endforeach
          </div>
        </section>
      @endif

      @if(! empty($faqItems))
        <section class="sp-row" id="faq">
          <div class="sp-head">
            <h2>{{ $pageContent['faq_title'] ?? '' }}</h2>
          </div>
          <div class="sp-body sp-faq">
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
