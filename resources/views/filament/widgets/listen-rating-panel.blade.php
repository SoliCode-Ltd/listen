<x-filament-widgets::widget>
  @php
    $toggle = function (bool $on, string $switch, bool $locked = false): string {
        return '<button type="button" role="switch" aria-checked="'.($on ? 'true' : 'false').'" '.($locked ? 'disabled' : 'wire:click="flip(\''.$switch.'\')"')
            .' class="relative inline-flex h-6 w-11 shrink-0 rounded-full transition '.($on ? 'bg-primary-600' : 'bg-gray-300 dark:bg-gray-600').($locked ? ' opacity-40 cursor-not-allowed' : ' cursor-pointer').'">'
            .'<span class="inline-block h-5 w-5 rounded-full bg-white shadow transition" style="margin:2px;transform:translateX('.($on ? '20px' : '0').')"></span></button>';
    };
    $answerRate = $asked > 0 ? round($answered / $asked * 100).'%' : '—';
  @endphp
  <div class="space-y-4">
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
      <x-filament::section>
        <div class="text-sm text-gray-500">Average rating</div>
        <div class="mt-1 text-2xl font-semibold">{{ $stats['average'] !== null ? number_format($stats['average'], 1) : '—' }} <span class="text-sm font-normal text-gray-500">out of 5</span></div>
      </x-filament::section>
      <x-filament::section>
        <div class="text-sm text-gray-500">Ratings counted</div>
        <div class="mt-1 text-2xl font-semibold">{{ number_format($stats['count']) }} <span class="text-sm font-normal text-gray-500">+{{ $week }} this week</span></div>
      </x-filament::section>
      <x-filament::section>
        <div class="text-sm text-gray-500">Asked and answered</div>
        <div class="mt-1 text-2xl font-semibold">{{ $answerRate }} <span class="text-sm font-normal text-gray-500">of {{ number_format($asked) }} asked</span></div>
      </x-filament::section>
      <x-filament::section>
        <div class="text-sm text-gray-500">Home page and Google</div>
        @if($home['showing'])
          <div class="mt-1 text-lg font-semibold text-success-600">Showing</div>
          <div class="text-sm text-gray-500">The home page shows it, and Google is told.</div>
        @elseif(! $home['switch'])
          <div class="mt-1 text-lg font-semibold">Off</div>
          <div class="text-sm text-gray-500">Switched off by you.</div>
        @else
          <div class="mt-1 text-lg font-semibold text-warning-600">Waiting</div>
          <div class="text-sm text-gray-500">{{ $home['count'] }} of {{ $home['minimum'] }} ratings, {{ $home['comments'] }} of {{ $home['comments_needed'] }} chosen comments.</div>
        @endif
      </x-filament::section>
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
      <div class="lg:col-span-2">
        <x-filament::section>
          <x-slot name="heading">Switches</x-slot>
          <x-slot name="description">Each takes effect at once, with no deploy.</x-slot>
          <div class="divide-y divide-gray-100 dark:divide-white/5">
            <div class="flex items-start justify-between gap-6 py-3">
              <div>
                <div class="text-sm font-semibold">Ask members to rate Listen</div>
                <div class="text-sm text-gray-500">In the studio, once, after a member's third finished voice. Off: nobody is asked any more; ratings already given are kept.</div>
              </div>
              {!! $toggle($asks, 'ask', ! $enabled) !!}
            </div>
            <div class="flex items-start justify-between gap-6 py-3">
              <div>
                <div class="text-sm font-semibold">Show the rating on the home page</div>
                <div class="text-sm text-gray-500">The "What members say" section, last on the home page: the average, the count and the comments you choose below with "Show on home page". It appears once there are enough ratings and {{ $home['comments_needed'] }} chosen comments. Google is told the rating only while this section shows.</div>
              </div>
              {!! $toggle($homeSwitch && $enabled, 'home', ! $enabled) !!}
            </div>
            <div class="flex items-start justify-between gap-6 py-3">
              <div>
                <div class="text-sm font-semibold">Ratings needed before it shows</div>
                <div class="text-sm text-gray-500">The home page section and Google wait for at least this many counted ratings.</div>
              </div>
              <form wire:submit="saveMinimum" class="flex shrink-0 items-center gap-2">
                <input type="number" min="1" max="100000" wire:model="minimum" class="w-20 rounded-lg border border-gray-300 bg-white px-2 py-1.5 text-sm dark:border-white/10 dark:bg-white/5" aria-label="Ratings needed">
                <x-filament::button type="submit" size="sm" color="gray">Save</x-filament::button>
              </form>
            </div>
            <div class="flex items-start justify-between gap-6 py-3">
              <div>
                <div class="text-sm font-semibold">Ratings switched on</div>
                <div class="text-sm text-gray-500">Off turns everything off: nobody is asked, nothing is shown on the site, and Google is told nothing. The ratings stay here.</div>
              </div>
              {!! $toggle($enabled, 'enabled') !!}
            </div>
          </div>
        </x-filament::section>
      </div>
      <x-filament::section>
        <x-slot name="heading">How members rated</x-slot>
        <x-slot name="description">Counted ratings only.</x-slot>
        <div class="space-y-2">
          @foreach($stats['stars'] as $star => $n)
            <div class="flex items-center gap-3 text-sm">
              <span class="w-8 shrink-0 text-gray-600 dark:text-gray-300">{{ $star }} ★</span>
              <span class="h-2 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10"><span class="block h-full rounded-full" style="background:#F5A80B;width:{{ $stats['count'] > 0 ? round($n / $stats['count'] * 100) : 0 }}%"></span></span>
              <span class="w-10 shrink-0 text-end text-gray-500">{{ number_format($n) }}</span>
            </div>
          @endforeach
        </div>
      </x-filament::section>
    </div>
  </div>
</x-filament-widgets::widget>
