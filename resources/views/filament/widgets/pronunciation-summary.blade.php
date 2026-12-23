<x-filament-widgets::widget>
  <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
    @foreach($stats as $label => [$value, $detail])
      <x-filament::section>
        <div class="text-sm text-gray-500">{{ $label }}</div>
        <div class="mt-1 text-xl font-semibold">{{ $value }}</div>
        @if($detail)
          <div class="mt-1 text-sm text-gray-500">{{ $detail }}</div>
        @endif
      </x-filament::section>
    @endforeach
  </div>
  <p class="mt-3 text-sm text-gray-500">{{ $note }}</p>
</x-filament-widgets::widget>
