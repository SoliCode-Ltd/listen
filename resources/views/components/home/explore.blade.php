{{-- Links from the home page to the pages that answer what people search for: the main dialects
     (and two English accents on the English page), each with its flag and a line in that dialect,
     and the studio's features, each with what it does. Plain links in the page's own text, so
     search engines read the home page pointing to them. --}}
@php
  $exAr = app()->getLocale() === 'ar';
  $exFlag = fn (string $code) => asset('images/flags/'.$code.'.svg');
  $exVoices = [
    ['url' => route('seo.dialect', ['dialect' => 'egyptian']), 'label' => __('ui.landing.explore_egyptian'), 'flags' => [$exFlag('eg')], 'line' => 'إزيك؟ عامل إيه النهارده؟', 'ar' => true],
    ['url' => route('seo.dialect', ['dialect' => 'saudi']), 'label' => __('ui.landing.explore_saudi'), 'flags' => [$exFlag('sa')], 'line' => 'هلا والله، وش أخبارك؟', 'ar' => true],
    ['url' => route('seo.dialect-region', ['region' => 'gulf']), 'label' => __('ui.landing.explore_gulf'), 'flags' => [$exFlag('ae'), $exFlag('kw'), $exFlag('qa')], 'line' => 'شلونك؟ شخبارك؟', 'ar' => true],
    ['url' => route('seo.dialect-region', ['region' => 'levantine']), 'label' => __('ui.landing.explore_levantine'), 'flags' => [$exFlag('jo'), $exFlag('lb')], 'line' => 'كيفك؟ شو الأخبار؟', 'ar' => true],
    ...($exAr ? [
      ['url' => route('seo.dialect', ['dialect' => 'moroccan']), 'label' => __('ui.landing.explore_moroccan'), 'flags' => [$exFlag('ma')], 'line' => 'لاباس عليك؟ كيداير؟', 'ar' => true],
      ['url' => route('seo.dialect', ['dialect' => 'iraqi']), 'label' => __('ui.landing.explore_iraqi'), 'flags' => [$exFlag('iq')], 'line' => 'شلونك؟ شكو ماكو؟', 'ar' => true],
    ] : []),
    ['url' => route('seo.dialect', ['dialect' => 'fusha']), 'label' => __('ui.landing.explore_fusha'), 'flags' => [null], 'line' => 'أهلًا بك، كيف حالك اليوم؟', 'ar' => true],
    ...($exAr ? [] : [
      ['url' => route('seo.accent', ['accent' => 'american']), 'label' => __('ui.landing.explore_american'), 'flags' => [$exFlag('us')], 'line' => 'Hey, how’s it going?', 'ar' => false],
      ['url' => route('seo.accent', ['accent' => 'british']), 'label' => __('ui.landing.explore_british'), 'flags' => [$exFlag('gb')], 'line' => 'Lovely to meet you.', 'ar' => false],
    ]),
  ];

  $exIcons = [
    'arabic_tts' => '<path d="M4 7V5h16v2M9 19h6M12 5v14"/>',
    'tts' => '<path d="M4 10v4h3l4 3.5v-11L7 10z"/><path d="M15 9.5a3.5 3.5 0 0 1 0 5M17.5 7a7 7 0 0 1 0 10"/>',
    'cloning' => '<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/>',
    // The sliders the pricing page shows beside Voice Design.
    'design' => '<path d="M4 7h9M17 7h3M4 12h3M11 12h9M4 17h11M19 17h1"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="17" r="2"/>',
    'dialogue' => '<path d="M4 5h11v8H8l-4 3z"/><path d="M15 9h5v8l-3-2h-6v-2"/>',
    'pron' => '<path d="M4 6h10M4 11h7M4 16h5"/><path d="M14.5 19.5l5.6-5.6-2-2-5.6 5.6V19.5z"/>',
    'stt' => '<path d="M5 9v6M8.5 6v12M12 9v6"/><path d="M15 8h5M15 12h5M15 16h3"/>',
    // The same plain chat icon as the agents' channels drawing: never the app's own mark.
    'whatsapp' => '<path d="M4 5h16v11H8l-4 4z"/><path d="M8 9h8M8 12h5"/>',
    'guides' => '<path d="M4 5a2 2 0 0 1 2-2h12v16H6a2 2 0 0 0-2 2z"/><path d="M4 19V5M8 7h6"/>',
  ];
  $exUses = [
    ['key' => 'arabic_tts', 'url' => route('seo.text-to-speech-arabic')],
    ...($exAr ? [] : [['key' => 'tts', 'url' => route('seo.text-to-speech')]]),
  ];
  foreach (['voice-cloning' => 'cloning', 'voice-design' => 'design', 'two-voice-dialogue' => 'dialogue', 'text-to-speech-pronunciation' => 'pron', 'speech-to-text' => 'stt'] as $exSlug => $exKey) {
    if (\App\Support\SeoFeaturePages::available($exSlug)) {
      $exUses[] = ['key' => $exKey, 'url' => route('seo.feature', ['feature' => $exSlug])];
    }
  }
  // The agent on WhatsApp, only while members can connect a number (CLAUDE.md); a plain chat icon, never its mark.
  if (\App\Support\SeoWhatsAppPage::mentioned()) {
    $exUses[] = ['key' => 'whatsapp', 'url' => route('seo.whatsapp')];
  }
  $exUses[] = ['key' => 'guides', 'url' => route('seo.guides')];
@endphp
<section class="section explore reveal" aria-labelledby="exploreTitle">
  <h2 id="exploreTitle">{{ __('ui.landing.explore_title') }}</h2>
  <p class="section-lead">{{ __('ui.landing.explore_lead') }}</p>

  <div class="ex-block">
    <h3 class="ex-heading">{{ __('ui.landing.explore_voices') }}</h3>
    <ul class="ex-grid ex-grid-voices">
      @foreach($exVoices as $exLink)
        <li>
          <a class="ex-card ex-voice" href="{{ $exLink['url'] }}">
            <span class="ex-flags" aria-hidden="true">
              @foreach($exLink['flags'] as $exUrl)
                <x-home.flag :url="$exUrl" />
              @endforeach
            </span>
            <span class="ex-text">
              <span class="ex-name">{{ $exLink['label'] }}</span>
              <span class="ex-line" @if($exLink['ar']) lang="ar" dir="rtl" @else lang="en" dir="ltr" @endif>{{ $exLink['line'] }}</span>
            </span>
            <svg class="ex-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
          </a>
        </li>
      @endforeach
    </ul>
  </div>

  <div class="ex-block">
    <h3 class="ex-heading">{{ __('ui.landing.explore_uses') }}</h3>
    <ul class="ex-grid ex-grid-uses">
      @foreach($exUses as $exLink)
        <li>
          <a class="ex-card ex-use" href="{{ $exLink['url'] }}">
            <span class="ex-icon" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $exIcons[$exLink['key']] !!}</svg></span>
            <span class="ex-text">
              <span class="ex-name">{{ __('ui.landing.explore_'.$exLink['key']) }}</span>
              <span class="ex-line">{{ __('ui.landing.explore_'.$exLink['key'].'_note') }}</span>
            </span>
            <svg class="ex-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
          </a>
        </li>
      @endforeach
    </ul>
  </div>
</section>
