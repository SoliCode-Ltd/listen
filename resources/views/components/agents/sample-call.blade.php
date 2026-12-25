{{-- The dashboard's sample call, for members on the free plan: a live call with a sample business's agent, from
     their free test seconds (App\Support\Agents\DemoAgent::studio()). The call is js/agents.js with js/agent-call.js,
     loaded by the page after this. --}}
@props(['call'])
@php
  $demoFirst = $call['presets'][0];
  $demoCanCall = $call['free_left'] >= $call['min_seconds'];
  $demoIcons = [
    'clinic' => '<path d="M8 3.6c-2.3 0-4.2 1.9-4.2 4.3 0 2.5.9 4 1.5 6.2.6 2.4.9 6.3 2.7 6.3 1.6 0 1.6-4.4 3.3-4.4h1.4c1.7 0 1.7 4.4 3.3 4.4 1.8 0 2.1-3.9 2.7-6.3.6-2.2 1.5-3.7 1.5-6.2 0-2.4-1.9-4.3-4.2-4.3-1.6 0-2.5.9-4 .9s-2.4-.9-4-.9z"/>',
    'restaurant' => '<path d="M7 3v7.5M4.8 3v4.8a2.2 2.2 0 0 0 4.4 0V3M7 10.5V21M17.2 3c-1.8 1.3-2.7 3.6-2.7 6.8v3.4h2.7V21"/>',
    'shop' => '<path d="M5.2 8.2h13.6l-1.1 11.6a1.3 1.3 0 0 1-1.3 1.2H7.6a1.3 1.3 0 0 1-1.3-1.2z"/><path d="M9 10.5V7a3 3 0 0 1 6 0v3.5"/>',
  ];
@endphp
<section id="voiceAgentSection" class="dashboard-panel" data-dashboard-section aria-labelledby="demo-agent-title">
  <div class="ag ag-embed demo-agent" data-demo-agent>
    <div class="demo-agent-card">
      <header class="demo-agent-head">
        <h2 id="demo-agent-title">{{ __('agents.demo.title') }}</h2>
        <p>{{ __('agents.demo.text') }}</p>
      </header>
      <div class="demo-agent-grid">
        <fieldset class="demo-agent-picks">
          <legend>{{ __('agents.demo.pick') }}</legend>
          @foreach($call['presets'] as $i => $p)
            <label class="demo-agent-pick">
              <input type="radio" name="demo-agent-preset" value="{{ $p['key'] }}" @checked($i === 0)
                data-name="{{ $p['agent'] }}" data-gender="{{ $p['gender'] }}" data-business="{{ $p['business'] }}" data-try="{{ json_encode($p['try'], JSON_UNESCAPED_UNICODE) }}">
              <span class="demo-agent-pick-icon" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $demoIcons[$p['key']] !!}</svg></span>
              <span class="demo-agent-pick-text">
                <b>{{ $p['kind'] }}</b>
                <small>{{ __('agents.demo.speaks', ['name' => $p['agent'], 'dialect' => $p['dialect']]) }}</small>
              </span>
              <svg class="demo-agent-pick-tick" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 12.5l4 4 8-9"/></svg>
            </label>
          @endforeach
        </fieldset>
        <div class="demo-agent-call">
          <p class="demo-agent-biz" data-demo-biz dir="auto">{{ $demoFirst['business'] }}</p>
          @include('agents.partials.talk', ['agent' => null, 'showCost' => false, 'female' => $demoFirst['gender'] === 'female', 'note' => __('agents.demo.mic')])
        </div>
        <div class="demo-agent-try">
          <p>{{ __('agents.demo.try') }}</p>
          <ul data-demo-try>
            @foreach($demoFirst['try'] as $line)
              <li dir="auto">{{ $line }}</li>
            @endforeach
          </ul>
        </div>
      </div>
      <footer class="demo-agent-foot">
        <p class="demo-agent-left" data-demo-left data-pattern="{{ __('agents.demo.left') }}" @if(! $demoCanCall) hidden @endif>
          <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg>
          <span>
            <b data-demo-left-text>{{ __('agents.demo.left', ['time' => \App\Support\Agents\DemoAgent::clock($call['free_left'])]) }}</b>
            <small>{{ __('agents.demo.left_note') }}</small>
          </span>
        </p>
        <p class="demo-agent-used" data-demo-used role="status" @if($demoCanCall) hidden @endif>{{ __('agents.demo.used_up') }}</p>
        <div class="demo-agent-actions">
          @inapp
            <span data-demo-plans hidden></span>
          @else
          <a class="ag-btn ag-btn-primary" href="{{ route('pricing') }}" data-demo-plans @if($demoCanCall) hidden @endif>{{ __('agents.demo.plans') }}</a>
          @endinapp
          <a class="ag-btn" href="{{ route('voice-agents.create') }}">{{ __('agents.demo.build') }}</a>
        </div>
      </footer>
    </div>
    <div class="ag-toast" data-ag-toast role="status" aria-live="polite"></div>
  </div>
</section>
