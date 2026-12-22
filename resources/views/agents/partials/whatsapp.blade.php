{{-- WhatsApp on Go live (design A): the agent answers the owner's WhatsApp Business number. Not
     connected: what it does beside three steps to connect it. Connected: each number with its switch,
     why the agent does not answer there now when it does not, and how it works (rows like the
     number's own, each a short title over its rule; the last opens the WhatsApp chats). WhatsApp is named
     here at the owner's request (10 December 2026: CLAUDE.md). Shown only to whom
     WhatsAppAccess::shownTo() lets in (AgentWhatsApp::forPage). --}}
@php
  use App\Support\WhatsApp\AgentWhatsApp as WA;
  $numbers = $whatsapp['numbers'];
  $overall = WA::overall($numbers, $agent);
  $credits = number_format(\App\Services\Agents\AgentChats::creditsPerReply($agent));
  $hours = WA::hours();
  $many = $numbers->count() > 1;
  $appKept = $numbers->contains(fn ($n) => ! empty(((array) $n->settings)['app_kept']));
  $connectLabel = __('agents.whatsapp.connect');
  // @json splits its argument at commas, so the list is built here (the browser's own failures).
  $browserErrors = collect(['cancelled', 'closed_early', 'signup_error', 'sdk_blocked', 'loading', 'ready_now', 'blocked', 'network', 'failed', 'too_many'])
    ->mapWithKeys(fn ($key) => [$key => __('agents.whatsapp.errors.'.$key)])->all();
@endphp
<section class="ag-live-section ag-wa-section" id="ag-whatsapp" data-ag-wa
  data-connect-url="{{ route('voice-agents.whatsapp.connect', $agent) }}"
  data-app-id="{{ $whatsapp['signup'] ? trim((string) config('services.whatsapp.app_id')) : '' }}"
  data-config-id="{{ $whatsapp['signup'] ? trim((string) config('services.whatsapp.signup_config_id')) : '' }}"
  data-graph="{{ trim((string) config('services.whatsapp.graph_version', 'v27.0'), '/') }}"
  data-busy="{{ __('agents.whatsapp.connecting') }}"
  data-errors='@json($browserErrors)'>
  @if($head ?? true)
    <div class="ag-live-head">
      <h3>{{ WA::say('title', $agent) }}</h3>
      <p>{{ WA::say('text', $agent) }}</p>
    </div>
  @endif
  <div class="ag-card ag-sites ag-wa">
    <div class="ag-sites-head">
      <h4><span class="ag-wa-logo" aria-hidden="true">{!! WA::icon('whatsapp') !!}</span>{{ __('agents.whatsapp.name') }}</h4>
      <span class="ag-pill {{ WA::pill($overall) }}" data-ag-wa-pill><i aria-hidden="true"></i><span>{{ WA::say('state.'.$overall, $agent) }}</span></span>
    </div>

    @if($numbers->isEmpty())
      <div class="ag-wa-body">
        <div class="ag-wa-col">
          <p class="ag-wa-label">{{ __('agents.whatsapp.how') }}</p>
          <ul class="ag-wa-points">
            <li><i aria-hidden="true">{!! WA::icon('book') !!}</i><span><b>{{ __('agents.whatsapp.titles.knowledge') }}</b>{{ WA::say('points.knowledge', $agent) }}</span></li>
            <li><i aria-hidden="true">{!! WA::icon('reply') !!}</i><span><b>{{ __('agents.whatsapp.titles.first') }}</b>{{ WA::say('points.first', $agent) }}</span></li>
            <li><i aria-hidden="true">{!! WA::icon('person') !!}</i><span><b>{{ __('agents.whatsapp.titles.step_in') }}</b>{{ WA::say('points.step_in', $agent, ['hours' => $hours]) }}</span></li>
            <li><i aria-hidden="true">{!! WA::icon('image') !!}</i><span><b>{{ __('agents.whatsapp.titles.media') }}</b>{{ WA::say('points.media', $agent) }}</span></li>
          </ul>
        </div>
        <div class="ag-wa-col is-connect">
          <p class="ag-wa-label">{{ __('agents.whatsapp.steps_title') }}</p>
          <ol class="ag-steps">
            <li>{!! __('agents.whatsapp.steps.press', ['button' => '<b>'.e(str_replace(' ', "\u{00A0}", $connectLabel)).'</b>']) !!}</li>
            <li>{{ __('agents.whatsapp.steps.sign_in') }}</li>
            <li>{{ __('agents.whatsapp.steps.number') }}</li>
          </ol>
          @include('agents.partials.whatsapp-connect-button', ['agent' => $agent, 'whatsapp' => $whatsapp, 'label' => $connectLabel, 'primary' => true])
        </div>
      </div>
    @else
      {{-- Each number with its own rows (its switch or PIN, why it does not answer, the question
           before disconnecting); with more than one, a clear gap between them. --}}
      <ul class="ag-sites-list ag-wa-numbers{{ $many ? ' is-many' : '' }}">
        @foreach($numbers as $number)
          @php
            $row = WA::row($number, $agent);
            $signup = $number->isSignup();
            $label = $number->label();
            $named = trim((string) $number->verified_name);
          @endphp
          <li class="ag-wa-head-row{{ $signup ? '' : ' has-team' }}" data-ag-wa-number="{{ $number->id }}"
            data-update-url="{{ route('voice-agents.whatsapp.update', ['agent' => $agent, 'number' => $number->id]) }}"
            data-disconnect-url="{{ route('voice-agents.whatsapp.disconnect', ['agent' => $agent, 'number' => $number->id]) }}">
            <span class="ag-site-mark is-wa" aria-hidden="true">{!! WA::icon('whatsapp') !!}</span>
            <span class="ag-site-name ag-wa-num">
              <bdi dir="ltr">{{ $label }}</bdi>
              @if($named !== '' && $named !== $label)<small><bdi>{{ $named }}</bdi></small>@endif
            </span>
            @unless($signup)
              <span class="ag-wa-team">{{ __('agents.whatsapp.added_by_team') }}</span>
            @endunless
            <button type="button" class="ag-sites-remove" data-ag-wa-disconnect aria-label="{{ __('agents.whatsapp.disconnect_label', ['number' => $number->labelInText()]) }}" aria-expanded="false">{{ __('agents.whatsapp.disconnect') }}</button>
          </li>
          {{-- A number Listen's team added leaves the agent too; only the team can give it back. --}}
          <li class="ag-wa-confirm" data-ag-wa-confirm="{{ $number->id }}" hidden>
            <p role="alert">{{ WA::say('disconnect_confirm', $agent, ['number' => $number->labelInText()]) }}@unless($signup) {{ __($whatsapp['admin'] ? 'agents.whatsapp.disconnect_team_admin' : 'agents.whatsapp.disconnect_team') }}@endunless</p>
            <div>
              <button type="button" class="ag-btn ag-btn-sm" data-ag-wa-confirm-no>{{ __('agents.whatsapp.cancel') }}</button>
              <button type="button" class="ag-btn ag-btn-sm ag-btn-danger" data-ag-wa-confirm-yes>{{ __('agents.whatsapp.disconnect') }}</button>
            </div>
          </li>
          @if($row['state'] === 'pin')
            {{-- Meta asked for the number's own two-step verification PIN to finish connecting it. --}}
            <li class="ag-wa-pin" data-ag-wa-pin="{{ $number->id }}" data-url="{{ route('voice-agents.whatsapp.pin', ['agent' => $agent, 'number' => $number->id]) }}">
              <span class="ag-site-mark is-way" aria-hidden="true">{!! WA::icon('lock') !!}</span>
              <form class="ag-wa-pin-form" data-ag-wa-pin-form data-six="{{ __('agents.whatsapp.pin.six') }}" novalidate>
                <label for="ag-wa-pin-{{ $number->id }}"><b>{{ __('agents.whatsapp.pin.label') }}</b><small>{{ __('agents.whatsapp.pin.help') }}</small></label>
                <div class="ag-wa-pin-row">
                  <input id="ag-wa-pin-{{ $number->id }}" class="ag-input" type="text" inputmode="numeric" autocomplete="off" pattern="\d{6}" maxlength="6" dir="ltr" placeholder="{{ __('agents.whatsapp.pin.placeholder') }}" required>
                  <button type="submit" class="ag-btn ag-btn-primary">{{ __('agents.whatsapp.pin.save') }}</button>
                </div>
                <p class="ag-error" role="alert" data-ag-wa-error hidden></p>
              </form>
            </li>
          @else
            <li data-ag-wa-switch-row="{{ $number->id }}">
              <span class="ag-site-mark is-way" aria-hidden="true">{!! WA::icon('chat') !!}</span>
              <span class="ag-site-name">
                <b id="ag-wa-switch-{{ $number->id }}">{{ $many ? WA::say('switch_number', $agent, ['number' => $number->labelInText()]) : WA::say('switch', $agent) }}</b>
                <small data-ag-wa-line>{{ $row['switch_line'] }}</small>
              </span>
              <input type="checkbox" role="switch" class="ag-switch" data-ag-wa-switch="{{ $number->id }}" aria-labelledby="ag-wa-switch-{{ $number->id }}" @checked($row['on'])>
            </li>
          @endif
          <li class="ag-wa-why" data-ag-wa-why="{{ $number->id }}" @if(! $row['why']) hidden @endif>
            <span data-ag-wa-why-text>{{ $row['why'] }}</span>
          </li>
        @endforeach
      </ul>
      <p class="ag-error ag-wa-row-error" role="alert" data-ag-wa-error hidden></p>
      {{-- How it works, as rows like the number's own: a short title, the rule under it. The last
           row opens the WhatsApp chats in Conversations. --}}
      <ul class="ag-sites-list ag-wa-how" aria-label="{{ __('agents.whatsapp.how') }}">
        <li><span class="ag-site-mark is-way" aria-hidden="true">{!! WA::icon('reply') !!}</span><span class="ag-site-name"><b>{{ __('agents.whatsapp.titles.first') }}</b><small>{{ WA::say('points.first', $agent) }}</small></span></li>
        <li><span class="ag-site-mark is-way" aria-hidden="true">{!! WA::icon('person') !!}</span><span class="ag-site-name"><b>{{ __('agents.whatsapp.titles.step_in') }}</b><small>{{ WA::say($appKept ? 'points.step_in_phone' : 'points.step_in', $agent, ['hours' => $hours]) }}</small></span></li>
        <li><span class="ag-site-mark is-way" aria-hidden="true">{!! WA::icon('image') !!}</span><span class="ag-site-name"><b>{{ __('agents.whatsapp.titles.media') }}</b><small>{{ WA::say('points.media', $agent) }}</small></span></li>
        <li class="ag-wa-how-go">
          @if(! empty($whatsapp['page']))
            <a href="{{ route('voice-agents.show', $agent) }}#conversations">
          @else
            <button type="button" data-ag-tab-go="conversations">
          @endif
            <span class="ag-site-mark is-way" aria-hidden="true">{!! WA::icon('chat') !!}</span>
            <span class="ag-site-name"><b>{{ __('agents.whatsapp.titles.chats') }}</b><small>{{ __('agents.whatsapp.points.chats') }}</small></span>
            <span class="ag-wa-how-arrow" aria-hidden="true">{!! WA::icon('go') !!}</span>
          @if(! empty($whatsapp['page']))
            </a>
          @else
            </button>
          @endif
        </li>
      </ul>
      @if($whatsapp['signup'])
        <div class="ag-sites-foot ag-wa-foot">
          <div class="ag-wa-actions">
            @include('agents.partials.whatsapp-connect-button', ['agent' => $agent, 'whatsapp' => $whatsapp, 'label' => __('agents.whatsapp.connect_more'), 'primary' => false])
          </div>
        </div>
      @endif
    @endif
  </div>
</section>
