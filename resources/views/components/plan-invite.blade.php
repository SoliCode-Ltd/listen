{{--
  A tool the member's plan does not include (speech to text, dubbing): what they can do now, what the
  plans add, and the way to the plans. One card on the dashboard's tabs, styled in css/dub-studio.css.

  title, text: what is theirs now (the free try, or that it is used). points: what a plan adds; url:
  the plans. Both empty inside the Listen app, where plans are not sold, and when no plan has the tool.
  strong: nothing free is left, so the way to the plans is the main button. used: the title and text
  for when the free try is used while the page is open (ListenPlanInvite). The slot is the tool's icon.
--}}
@props(['title', 'text' => null, 'points' => [], 'url' => null, 'strong' => false, 'used' => null])
<section {{ $attributes->merge(['class' => 'pi-card'.($strong ? ' is-strong' : '')]) }} data-plan-invite @if($used) data-used="{{ json_encode($used, JSON_UNESCAPED_UNICODE) }}" @endif>
  <div class="pi-row">
    <span class="pi-mark" aria-hidden="true">{{ $slot }}</span>
    <div class="pi-words">
      <h2>{{ $title }}</h2>
      <p @if(! $text) hidden @endif>{{ $text }}</p>
    </div>
    @if($url)
      <a class="pi-btn" href="{{ $url }}">{{ __('ui.plan_invite.see') }}</a>
    @endif
  </div>
  @if($url && $points !== [])
    <div class="pi-plans">
      <strong>{{ __('ui.plan_invite.with') }}</strong>
      {{-- On a narrow card, while something is free, the button above gives its place to this link: the tool stays in view. --}}
      <a class="pi-link" href="{{ $url }}">{{ __('ui.plan_invite.see') }}</a>
      <ul>
        @foreach($points as $point)
          <li><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M5 10.4 8.6 14 15 6.8"/></svg><span>{{ $point }}</span></li>
        @endforeach
      </ul>
    </div>
  @endif
</section>
@once
  <script>
    // The free try is used, or given back when it failed: the card in this section says so without a reload.
    window.ListenPlanInvite = function (section, used) {
      var card = section && section.querySelector('[data-plan-invite][data-used]');
      if (!card) return;
      var title = card.querySelector('h2'), text = card.querySelector('.pi-words p');
      card.free = card.free || { title: title.textContent, text: text.textContent };
      var now = used ? JSON.parse(card.dataset.used) : card.free;
      title.textContent = now.title;
      text.textContent = now.text || '';
      text.hidden = !now.text;
      card.classList.toggle('is-strong', !!used);
    };
  </script>
@endonce
