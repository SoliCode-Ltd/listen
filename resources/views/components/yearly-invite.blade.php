{{--
  The studio's invitation to pay yearly (App\Support\YearlyInvite): members who pay
  monthly by card and have paid at least twice. "Switch to yearly" opens the billing
  page on their own plan, yearly; "No thanks" closes it for good.
--}}
@php
  $yearlyInvite = \App\Support\YearlyInvite::for(auth()->user());
@endphp
@if($yearlyInvite)
  <section class="yearly-invite" id="yearlyInvite" aria-labelledby="yearlyInviteTitle">
    <span class="yearly-invite-icon" aria-hidden="true">
      <svg viewBox="0 0 24 24"><rect x="3" y="4.5" width="18" height="16" rx="2"/><path d="M3 9.5h18M8 3v3M16 3v3"/><path d="m9 15 2 2 4-4"/></svg>
    </span>
    <div class="yearly-invite-text">
      <h2 id="yearlyInviteTitle">{{ $yearlyInvite['months'] >= 3 && $yearlyInvite['months'] <= 10
        ? __('ui.yearly_invite.title_months', ['months' => $yearlyInvite['months']])
        : __('ui.yearly_invite.title_percent', ['percent' => $yearlyInvite['percent']]) }}</h2>
      <p>{{ __('ui.yearly_invite.body', ['plan' => $yearlyInvite['plan_name'], 'percent' => $yearlyInvite['percent']]) }}</p>
    </div>
    <div class="yearly-invite-actions">
      <a class="btn btn-primary" href="{{ $yearlyInvite['url'] }}">{{ __('ui.yearly_invite.switch') }}</a>
      <form method="POST" action="{{ route('dashboard.yearly-invite.dismiss') }}" class="yearly-invite-dismiss" data-yearly-invite-dismiss>
        @csrf
        <button type="submit" class="btn btn-ghost">{{ __('ui.yearly_invite.dismiss') }}</button>
      </form>
    </div>
  </section>
  <style>
    .yearly-invite { display: flex; align-items: center; gap: 1rem; margin-bottom: 1.1rem; padding: 1.1rem 1.25rem; border-radius: var(--card-radius, 20px); border: 1px solid color-mix(in oklab, var(--a) 40%, var(--line)); background: color-mix(in oklab, var(--a) 8%, var(--surface)); }
    .yearly-invite-icon { flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center; width: 2.75rem; height: 2.75rem; border-radius: 50%; background: color-mix(in oklab, var(--a) 18%, var(--surface)); color: var(--accent-text, var(--a)); }
    .yearly-invite-icon svg { width: 1.35rem; height: 1.35rem; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
    .yearly-invite-text { flex: 1 1 auto; min-width: 0; }
    .yearly-invite-text h2 { margin: 0 0 .3rem; font-size: 1.1rem; line-height: 1.3; }
    .yearly-invite-text p { margin: 0; line-height: 1.55; color: var(--muted); }
    .yearly-invite-actions { flex: 0 0 auto; display: flex; align-items: center; gap: .5rem; }
    .yearly-invite-actions .btn { white-space: nowrap; }
    .yearly-invite-dismiss { margin: 0; }
    @media (max-width: 640px) {
      .yearly-invite { flex-direction: column; align-items: stretch; }
      .yearly-invite-icon { display: none; }
      .yearly-invite-actions { flex-direction: column; align-items: stretch; }
      .yearly-invite-actions .btn { width: 100%; justify-content: center; }
    }
  </style>
  <script>
    (function () {
      var form = document.querySelector('[data-yearly-invite-dismiss]');
      if (!form || !window.fetch) return;
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        var box = document.getElementById('yearlyInvite');
        if (box) box.remove();
        fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' }).catch(function () {});
      });
    })();
  </script>
@endif
