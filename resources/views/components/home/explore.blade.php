{{-- Plain links from the home page to the pages that answer what people search for:
     the main dialects (and two English accents on the English page) and the studio's features. --}}
@php
  $exAr = app()->getLocale() === 'ar';
  $exVoices = [
    ['url' => route('seo.dialect', ['dialect' => 'egyptian']), 'label' => __('ui.landing.explore_egyptian')],
    ['url' => route('seo.dialect', ['dialect' => 'saudi']), 'label' => __('ui.landing.explore_saudi')],
    ['url' => route('seo.dialect-region', ['region' => 'gulf']), 'label' => __('ui.landing.explore_gulf')],
    ['url' => route('seo.dialect-region', ['region' => 'levantine']), 'label' => __('ui.landing.explore_levantine')],
    ...($exAr ? [
      ['url' => route('seo.dialect', ['dialect' => 'moroccan']), 'label' => __('ui.landing.explore_moroccan')],
      ['url' => route('seo.dialect', ['dialect' => 'iraqi']), 'label' => __('ui.landing.explore_iraqi')],
    ] : []),
    ['url' => route('seo.dialect', ['dialect' => 'fusha']), 'label' => __('ui.landing.explore_fusha')],
    ...($exAr ? [] : [
      ['url' => route('seo.accent', ['accent' => 'american']), 'label' => __('ui.landing.explore_american')],
      ['url' => route('seo.accent', ['accent' => 'british']), 'label' => __('ui.landing.explore_british')],
    ]),
  ];
  $exUses = [
    ['url' => route('seo.text-to-speech-arabic'), 'label' => __('ui.landing.explore_arabic_tts')],
    ...($exAr ? [] : [['url' => route('seo.text-to-speech'), 'label' => __('ui.landing.explore_tts')]]),
  ];
  foreach (['voice-cloning' => 'explore_cloning', 'two-voice-dialogue' => 'explore_dialogue', 'speech-to-text' => 'explore_stt'] as $exSlug => $exKey) {
    if (\App\Support\SeoFeaturePages::available($exSlug)) {
      $exUses[] = ['url' => route('seo.feature', ['feature' => $exSlug]), 'label' => __('ui.landing.'.$exKey)];
    }
  }
  // The agent on WhatsApp, only while members can connect a number (CLAUDE.md).
  if (\App\Support\SeoWhatsAppPage::mentioned()) {
    $exUses[] = ['url' => route('seo.whatsapp'), 'label' => __('ui.landing.explore_whatsapp')];
  }
  $exUses[] = ['url' => route('seo.guides'), 'label' => __('ui.landing.explore_guides')];
@endphp
<section class="section explore reveal" aria-labelledby="exploreTitle">
  <h2 id="exploreTitle">{{ __('ui.landing.explore_title') }}</h2>
  <p class="section-lead">{{ __('ui.landing.explore_lead') }}</p>
  <div class="explore-groups">
    @foreach([[__('ui.landing.explore_voices'), $exVoices], [__('ui.landing.explore_uses'), $exUses]] as [$exHeading, $exLinks])
      <div class="explore-group">
        <h3>{{ $exHeading }}</h3>
        <ul>
          @foreach($exLinks as $exLink)
            <li><a href="{{ $exLink['url'] }}">{{ $exLink['label'] }}</a></li>
          @endforeach
        </ul>
      </div>
    @endforeach
  </div>
</section>
