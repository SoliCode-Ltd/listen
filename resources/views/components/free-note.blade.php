{{-- A notice for a member on the free characters: one look wherever the studio has something to tell them (the text is
     too long, the characters are used up, downloading needs a plan). An icon, a short title, a few words and one step;
     never red, as nothing went wrong. The slot is the step. --}}
@props(['icon' => 'spark', 'title' => null, 'text' => null])
@once
  <style>
    .free-note {
      --note: var(--brand-accent, #7659FA);
      display: flex; align-items: center; gap: .85rem; min-width: 0; padding: .7rem .8rem; border-radius: 14px;
      border: 1px solid color-mix(in oklab, var(--note) 26%, var(--line));
      background: color-mix(in oklab, var(--note) 7%, var(--surface));
    }
    .free-note[hidden] { display: none !important; }
    .free-note:focus { outline: none; }
    .free-note-icon { flex: none; display: grid; place-items: center; width: 40px; height: 40px; border-radius: 12px; background: color-mix(in oklab, var(--note) 15%, var(--surface)); color: var(--accent-text, var(--note)); }
    .free-note-icon svg { width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
    .free-note-text { flex: 1 1 auto; min-width: 0; display: grid; gap: .1rem; }
    .free-note-text > b { color: var(--text); font-size: .94rem; font-weight: 700; line-height: 1.5; }
    .free-note-text > span { color: var(--muted); font-size: .84rem; line-height: 1.55; }
    .free-note-text > span b { color: var(--text); font-weight: 700; }
    .free-note-go {
      flex: none; display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 0 1.1rem; border-radius: 999px;
      border: 1px solid color-mix(in oklab, var(--note) 45%, var(--line)); background: var(--surface); color: var(--accent-text, var(--note));
      font-size: .88rem; font-weight: 700; white-space: nowrap; text-decoration: none; transition: background-color .15s ease, border-color .15s ease;
    }
    .free-note-go:hover { border-color: var(--note); background: color-mix(in oklab, var(--note) 10%, var(--surface)); }
    .free-note-go.is-main { border-color: transparent; background: var(--note); color: #fff; }
    .free-note-go.is-main:hover { background: var(--brand-hover, #5B3DF5); }
    .free-note-go:focus-visible { outline: 2px solid var(--note); outline-offset: 2px; }
    /* Under a voice just made, in the player that stays in view. */
    .free-note.is-dock { margin-top: .7rem; }
    @media (max-width: 560px) {
      .free-note { flex-wrap: wrap; gap: .75rem; padding: .8rem; }
      .free-note-text { flex: 1 1 calc(100% - 40px - .75rem); }
      .free-note-text > b { font-size: .9rem; text-wrap: balance; }
      .free-note-text > span { text-wrap: pretty; }
      .free-note-go { flex: 1 1 100%; min-height: 44px; border-radius: 12px; font-size: .92rem; }
    }
  </style>
@endonce
<div {{ $attributes->merge(['class' => 'free-note']) }} role="status">
  <span class="free-note-icon" aria-hidden="true">
    <svg viewBox="0 0 24 24">
      @switch($icon)
        @case('cut')<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4 8.1 15.9M14.5 14.5 20 20M8.1 8.1 12 12"/>@break
        @case('tag')<path d="M20.6 13.4 12 22 2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8z"/><circle cx="7" cy="7" r="1.3"/>@break
        @case('download')<path d="M12 4v11m0 0 4.5-4.5M12 15l-4.5-4.5M5 20h14"/>@break
        @default<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3zM19 16v4M21 18h-4"/>
      @endswitch
    </svg>
  </span>
  <span class="free-note-text">@if(filled($title))<b>{{ $title }}</b>@endif@if(filled($text))<span>{{ $text }}</span>@endif</span>
  {{ $slot }}
</div>
