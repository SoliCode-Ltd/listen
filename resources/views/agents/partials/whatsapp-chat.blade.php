{{-- One WhatsApp customer in Conversations (AgentWhatsApp::chats): who they are, what the agent's
     replies used, every message both ways (those the agent did not answer too, with why), whether the
     agent is quiet with them, and the box to write to them while WhatsApp allows it. --}}
@php
  $wa = \App\Support\WhatsApp\AgentWhatsApp::class;
  $thread = $chat['thread'];
  $name = $chat['name'];
  $who = $name ?? $chat['phone'] ?? __('agents.whatsapp.customer');
  $messages = $chat['messages'];
  $last = $messages->last();
  $sides = ['customer' => 'caller', 'agent' => 'agent', 'team' => 'team'];
@endphp
<article class="ag-card ag-convo ag-wa-chat" data-ag-wa-chat="{{ $thread->id }}"
  @if($chat['can_write'])
    data-write-url="{{ route('voice-agents.whatsapp.write', ['agent' => $agent, 'thread' => $thread->id]) }}"
    data-resume-url="{{ route('voice-agents.whatsapp.resume', ['agent' => $agent, 'thread' => $thread->id]) }}"
  @endif>
  {{-- The customer is the card's title (the cards differ by who wrote); WhatsApp is its mark. --}}
  <header class="ag-convo-top">
    <span class="ag-convo-icon is-wa" role="img" aria-label="{{ __('agents.whatsapp.name') }}">{!! $wa::icon('whatsapp') !!}</span>
    <div class="ag-convo-meta ag-wa-who">
      <b>
        @if($name)<bdi>{{ $name }}</bdi>@endif
        @if($chat['phone'])<a href="tel:{{ $chat['phone'] }}" dir="ltr" class="{{ $name ? 'is-beside' : '' }}">{{ $chat['phone'] }}</a>@elseif(! $name){{ __('agents.whatsapp.customer') }}@endif
      </b>
      <span>{{ trans_choice('agents.conversation_replies', $chat['replies'], ['count' => $chat['replies']]) }}@if($chat['credits'] > 0) · {{ __('agents.conversation_credits', ['count' => number_format($chat['credits'])]) }}@endif</span>
    </div>
    @if($chat['at'])<time datetime="{{ $chat['at']->toIso8601String() }}">{{ $chat['at']->diffForHumans() }}</time>@endif
  </header>
  @if($chat['summary'])
    <p class="ag-convo-summary" dir="auto">{{ $chat['summary'] }}</p>
  @elseif($last)
    {{-- The newest message: whose it is, then its words in their own direction. --}}
    <div class="ag-convo-last">
      <b><bdi>{{ $last['label'] }}</bdi></b>
      <span dir="auto">{{ $last['text'] !== '' ? $last['text'] : $last['kind'] }}</span>
    </div>
  @endif
  @if($last && $last['note'])
    {{-- The newest message was not answered, or the reply did not arrive: said before it is opened. --}}
    <p class="ag-wa-flag">{{ $last['note'] }}</p>
  @endif
  @if($chat['lead'])
    <div class="ag-convo-lead">
      <b>{{ __('agents.conversation_details') }}</b>
      <ul>
        @if(! empty($chat['lead']['name']))<li dir="auto">{{ $chat['lead']['name'] }}</li>@endif
        @if(! empty($chat['lead']['phone']))<li><a href="tel:{{ $chat['lead']['phone'] }}" dir="ltr">{{ $chat['lead']['phone'] }}</a></li>@endif
        @if(! empty($chat['lead']['email']))<li><a href="mailto:{{ $chat['lead']['email'] }}" dir="ltr">{{ $chat['lead']['email'] }}</a></li>@endif
        @if(! empty($chat['lead']['note']))<li dir="auto">{{ $chat['lead']['note'] }}</li>@endif
      </ul>
    </div>
  @endif
  {{-- Above the thread while it is closed; once it is open, just under the write box (agents-whatsapp.css). --}}
  <div class="ag-wa-quiet" data-ag-wa-quiet @if(! $chat['quiet_until']) hidden @endif>
    <p data-ag-wa-quiet-text>@if($chat['quiet_until']){{ $wa::say('quiet_until', $agent, ['time' => $wa::when($chat['quiet_until'], $agent)]) }}@endif</p>
    @if($chat['can_write'])<button type="button" class="ag-btn ag-btn-sm" data-ag-wa-resume>{{ $wa::say('resume', $agent) }}</button>@endif
  </div>
  <details class="ag-convo-more" @if(! empty($open)) open @endif>
    <summary><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>{{ __($chat['can_write'] && $chat['window'] ? 'agents.whatsapp.read_reply' : 'agents.whatsapp.messages') }}</summary>
    <div class="ag-transcript" style="max-height:none" data-ag-wa-messages>
      @if($chat['more'])<p class="ag-wa-older">{{ __('agents.whatsapp.older', ['count' => \App\Support\WhatsApp\AgentWhatsApp::MESSAGES]) }}</p>@endif
      @foreach($messages as $m)
        <div class="ag-bubble is-{{ $sides[$m['side']] ?? 'caller' }}" style="opacity:1;transform:none">
          <small><bdi>{{ $m['label'] }}</bdi>@if($m['at']) · <time datetime="{{ $m['at']->toIso8601String() }}"><bdi>{{ $wa::when($m['at'], $agent) }}</bdi></time>@endif</small>
          @if($m['kind'])
            {{-- A photo, a voice message…: on a number kept on the phone's app, the business sees it there; a voice message's words follow, once written down. --}}
            <span class="ag-wa-media">{!! $wa::kindIcon($m['type']) !!}<span>{{ $m['kind'] }}@if($m['side'] === 'customer' && $chat['on_phone'] && $m['media']) · {{ __('agents.whatsapp.on_phone') }}@endif</span></span>
          @endif
          @if($m['text'] !== '')<span class="ag-wa-text" dir="auto">{{ $m['text'] }}</span>@endif
          @if($m['note'])<span class="ag-wa-note">{{ $m['note'] }}</span>@endif
        </div>
      @endforeach
    </div>
    @if($chat['can_write'] && $chat['window'])
      <form class="ag-wa-write" data-ag-wa-write novalidate>
        <div class="ag-wa-write-row">
          <textarea rows="1" maxlength="4096" dir="auto" placeholder="{{ __('agents.whatsapp.write_placeholder', ['customer' => $who]) }}" aria-label="{{ __('agents.whatsapp.write_label', ['customer' => $who]) }}" required></textarea>
          <button type="submit" class="ag-btn ag-btn-primary">{{ __('agents.whatsapp.send') }}</button>
        </div>
        <p>{{ __('agents.whatsapp.write_until', ['time' => $wa::when($chat['window_ends'], $agent)]) }}</p>
        <p class="ag-error" role="alert" data-ag-wa-error hidden></p>
      </form>
    @elseif($chat['can_write'])
      <p class="ag-wa-closed">{{ __('agents.whatsapp.closed') }}</p>
    @endif
  </details>
</article>
