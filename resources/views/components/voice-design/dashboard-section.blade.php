{{--
  The dashboard's Voice Design section: the studio (components/voice-design/studio), with the
  member's library under it, or, on a plan without Voice Design, what it does and the way to a
  plan with it. On the free plan: how many free characters are left for its one take. $studio: App\Support\VoiceDesign::studio().
--}}
@props(['studio'])
<section id="voiceDesignSection" class="dashboard-panel" data-dashboard-section>
  <article class="page-card reveal vd-section">
    <header class="vd-section-head">
      <div>
        <h1><span class="grad-text">{{ __('voice_design.title') }}</span></h1>
        <p>{{ __('voice_design.subtitle') }}</p>
      </div>
      @if($studio['demo'])
        <p class="vd-free-left" @if((int) ($studio['free_left'] ?? 0) <= 0) hidden @endif><bdi data-vd-free-left data-pattern="{{ __('voice_design.free_chars_left', ['count' => ':count']) }}">{{ __('voice_design.free_chars_left', ['count' => number_format((int) ($studio['free_left'] ?? 0))]) }}</bdi></p>
      @elseif($studio['allowed'] && $studio['unlimited'])
        <div class="vd-section-meta">
          <x-quota-meter :value="__('voice_design.month_unlimited')" :caption="__('voice_design.month_unlimited_caption')" />
        </div>
      @elseif($studio['allowed'] && $studio['monthly'] > 0)
        <div class="vd-section-meta">
          <x-quota-meter data-vd-quota="month" :left="$studio['monthly'] - $studio['kept_month']" :max="$studio['monthly']"
            :value="__('voice_design.month_left')" :caption="__('voice_design.month_left_caption')" />
        </div>
      @elseif($studio['allowed'])
        {{-- The plan's designed voices in all: deleting one does not give it back. --}}
        <div class="vd-section-meta">
          <x-quota-meter data-vd-quota="total" :left="$studio['max_voices'] - $studio['kept_total']" :max="$studio['max_voices']"
            :value="__('voice_design.total_left')" :caption="__('voice_design.total_left_caption')" />
        </div>
      @endif
    </header>
    <x-voice-design.studio :studio="$studio" />
  </article>
</section>
