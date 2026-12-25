{{-- The dashboard's invitation to a free voice (App\Support\DemoInvite): for a member without credits while
     free characters are left. On the Overview it leads to the studio; in the studio ($here) it stands above
     the form that uses them, so it has no button. --}}
@props(['invite', 'here' => false])
@once
  <style>
    .demo-invite {
      position: relative; isolation: isolate; overflow: hidden;
      display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 1.1rem 2rem;
      margin: 1rem 0 1.4rem; padding: 1.4rem 1.5rem; border-radius: 20px;
      border: 1px solid color-mix(in oklab, var(--a) 45%, var(--line));
      background: linear-gradient(115deg, color-mix(in oklab, var(--a) 15%, var(--surface)), color-mix(in oklab, var(--a) 4%, var(--surface)) 70%);
    }
    html[dir="rtl"] .demo-invite { background: linear-gradient(245deg, color-mix(in oklab, var(--a) 15%, var(--surface)), color-mix(in oklab, var(--a) 4%, var(--surface)) 70%); }
    .demo-invite[hidden] { display: none; }
    .demo-invite-main { display: flex; align-items: center; gap: 1.2rem; min-width: 0; }
    .demo-invite-faces { display: flex; flex: none; }
    .demo-invite-faces img { width: 52px; height: 52px; border-radius: 50%; object-fit: cover; border: 3px solid var(--surface); background: var(--surface2); }
    .demo-invite-faces img + img { margin-inline-start: -18px; }
    .demo-invite h2 { margin: 0; font-size: 1.3rem; font-weight: 800; line-height: 1.35; color: var(--text); }
    .demo-invite p { margin: .3rem 0 0; max-width: 34rem; color: var(--muted); font-size: .95rem; font-weight: 400; line-height: 1.65; }
    .demo-invite-side { display: grid; gap: .8rem; min-width: 250px; }
    .demo-invite-left { display: flex; align-items: baseline; justify-content: space-between; gap: .8rem; font-size: .92rem; color: var(--muted); }
    .demo-invite-left strong { font-size: 1.6rem; font-weight: 800; line-height: 1; color: var(--text); font-variant-numeric: tabular-nums; }
    .demo-invite-track { height: 7px; margin-top: .55rem; border-radius: 999px; overflow: hidden; background: color-mix(in oklab, var(--a) 16%, var(--surface2)); }
    .demo-invite-track i { display: block; height: 100%; border-radius: inherit; background: var(--a); }
    .demo-invite-go {
      display: flex; align-items: center; justify-content: center; gap: .6rem; min-height: 48px; padding: .7rem 1.3rem;
      border-radius: 14px; background: linear-gradient(135deg, var(--a), var(--b)); color: #fff; font-size: 1rem; font-weight: 700; text-decoration: none;
      transition: filter .18s ease, transform .18s ease;
    }
    .demo-invite-go:hover { filter: brightness(1.08); transform: translateY(-1px); }
    .demo-invite-go:focus-visible, .demo-invite-plans:focus-visible { outline: 3px solid color-mix(in oklab, var(--a) 55%, transparent); outline-offset: 3px; }
    .demo-invite-wave { display: flex; align-items: center; gap: 3px; height: 18px; }
    .demo-invite-wave i { width: 3px; height: 100%; border-radius: 3px; background: currentColor; transform: scaleY(.35); animation: demoInviteWave 1.1s ease-in-out infinite alternate; }
    .demo-invite-wave i:nth-child(2) { animation-delay: -.35s; } .demo-invite-wave i:nth-child(3) { animation-delay: -.7s; } .demo-invite-wave i:nth-child(4) { animation-delay: -.15s; }
    @keyframes demoInviteWave { to { transform: scaleY(1); } }
    .demo-invite-plans { justify-self: center; padding: .1rem .4rem; border-radius: 6px; color: var(--accent-text, var(--a)); font-size: .9rem; font-weight: 600; text-decoration: none; }
    .demo-invite-plans:hover { text-decoration: underline; }
    /* The characters friends brought, while any are left (they are part of the number above). */
    .reward-badge { justify-self: start; display: inline-flex; flex-wrap: wrap; align-items: center; gap: .4rem; padding: .3rem .7rem; border: 1px solid color-mix(in oklab, var(--a) 35%, var(--line)); border-radius: 999px; background: color-mix(in oklab, var(--a) 9%, transparent); color: var(--accent-text, var(--a)); font-size: .8rem; font-weight: 600; line-height: 1.5; }
    .reward-badge[hidden] { display: none; }
    .reward-badge svg { flex: none; width: 15px; height: 15px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
    .reward-badge strong { font-variant-numeric: tabular-nums; }
    @media (max-width: 1120px) {
      .demo-invite { grid-template-columns: minmax(0, 1fr); padding: 1.15rem; border-radius: 18px; }
      .demo-invite-side { min-width: 0; }
    }
    @media (max-width: 520px) {
      .demo-invite-main { flex-direction: column; align-items: flex-start; gap: .8rem; }
      .demo-invite-faces img { width: 44px; height: 44px; }
      .demo-invite h2 { font-size: 1.15rem; }
    }
    @media (prefers-reduced-motion: reduce) { .demo-invite-wave i { animation: none; transform: scaleY(.7); } .demo-invite-go { transition: none; } }
  </style>
@endonce
<section class="demo-invite" data-demo-invite>
  <div class="demo-invite-main">
    @if($invite['avatars'] !== [])
      <div class="demo-invite-faces" aria-hidden="true">
        @foreach($invite['avatars'] as $avatar)<img src="{{ $avatar }}" alt="" width="52" height="52" loading="lazy">@endforeach
      </div>
    @endif
    <div>
      <h2>{{ $invite['started'] ? __('ui.demo_invite.title_started') : __('ui.demo_invite.title') }}</h2>
      <p>{{ __('ui.demo_invite.body') }}</p>
    </div>
  </div>
  <div class="demo-invite-side">
    <div>
      <div class="demo-invite-left"><span>{{ __('ui.demo_invite.left') }}</span><strong dir="ltr" data-free-left>{{ number_format($invite['left']) }}</strong></div>
      <div class="demo-invite-track" aria-hidden="true"><i style="width: {{ $invite['percent'] }}%" data-free-bar></i></div>
    </div>
    @if(($invite['bonus'] ?? 0) > 0)
      <div class="reward-badge" data-reward-badge>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12v9H4v-9"/><path d="M22 7H2v5h20V7z"/><path d="M12 22V7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7zM12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/></svg>
        <span>{{ __('ui.referral.reward_badge_prefix') }}</span> <strong dir="ltr" data-reward-left>{{ number_format($invite['bonus']) }}</strong> <span>{{ __('ui.referral.reward_badge_suffix') }}</span>
      </div>
    @endif
    @unless($here)
      <a class="demo-invite-go" href="#generateVoiceSection" data-dashboard-go="generateVoiceSection">
        <span class="demo-invite-wave" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
        {{ __('ui.demo_invite.button') }}
      </a>
    @endunless
    @unless(\App\Support\InApp\InApp::hidesPlans())
      <a class="demo-invite-plans" href="{{ route('pricing') }}">{{ __('ui.demo_invite.plans') }}</a>
    @endunless
  </div>
</section>
