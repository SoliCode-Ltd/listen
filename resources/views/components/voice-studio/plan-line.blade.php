{{--
  On the free plan with gift credits: one line for the dimmed options of a card (the text box; delivery
  and sound), instead of a button on each of them (App\Http\Controllers\DashboardController::featureLocks, 'quiet').
--}}
@props(['url', 'higher' => false])
<p {{ $attributes->merge(['class' => 'vs-plan-line']) }}>
  <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10.5" width="14" height="10" rx="2.2"/><path d="M8.5 10.5V7.8a3.5 3.5 0 0 1 7 0v2.7"/></svg>
  <span>{{ __('ui.dashboard.plan_options'.($higher ? '_higher' : '')) }}</span>
  <a href="{{ $url }}">{{ __('ui.plan_invite.see') }}</a>
</p>
