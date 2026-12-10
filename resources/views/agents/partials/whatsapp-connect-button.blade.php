{{-- The button that starts connecting a WhatsApp number (agents/partials/whatsapp): Meta's sign-up
     in a window of the browser; from the iPhone and Android apps, the phone's browser opens the
     connect page (Meta's sign-up does not open inside an app). Before the sign-up is set up, an
     admin sees the button greyed out and what is missing; members never see it then. --}}
@php($primary = $primary ?? true)
@php($class = $primary ? 'ag-btn ag-btn-primary' : 'ag-btn ag-btn-sm')
<div class="ag-wa-go{{ $primary ? '' : ' is-more' }}">
  @if(! $whatsapp['signup'])
    @if($primary && $whatsapp['admin'])
      <div class="ag-wa-setup">
        <b>{{ __('agents.whatsapp.setup.title') }}</b>
        <span>{!! __('agents.whatsapp.setup.text', ['keys' => collect($whatsapp['missing'])->map(fn ($key) => '<code>'.e($key).'</code>')->implode(' '.e(__('agents.whatsapp.setup.and')).' '), 'button' => '<b>'.e(str_replace(' ', "\u{00A0}", $label ?? __('agents.whatsapp.connect'))).'</b>']) !!}</span>
      </div>
    @endif
    <button type="button" class="{{ $class }} is-off" disabled>{!! \App\Support\WhatsApp\AgentWhatsApp::icon('whatsapp') !!}{{ $label }}</button>
  @elseif($whatsapp['in_app'])
    <a class="{{ $class }}" href="{{ route('voice-agents.whatsapp.browser', $agent) }}">{!! \App\Support\WhatsApp\AgentWhatsApp::icon('whatsapp') !!}{{ $label }}</a>
    @if($primary)<small>{{ __('agents.whatsapp.in_app') }}</small>@endif
  @else
    <button type="button" class="{{ $class }}" data-ag-wa-connect data-label="{{ $label }}">{!! \App\Support\WhatsApp\AgentWhatsApp::icon('whatsapp') !!}<span>{{ $label }}</span></button>
  @endif
  @if($primary)
    <small>{{ __('agents.whatsapp.cost', ['credits' => number_format(\App\Services\Agents\AgentChats::creditsPerReply($agent))]) }}</small>
  @endif
  {{-- Always on the page, so a screen reader hears what connecting says (empty, it takes no room). --}}
  <p class="ag-wa-status" role="status" aria-live="polite" data-ag-wa-status></p>
</div>
