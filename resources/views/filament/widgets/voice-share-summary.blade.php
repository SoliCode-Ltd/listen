<x-filament-widgets::widget>
  <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
    @foreach($stats as $label => $value)
      <x-filament::section>
        <div class="text-sm text-gray-500">{{ $label }}</div>
        <div class="mt-1 text-xl font-semibold">{{ $value }}</div>
      </x-filament::section>
    @endforeach
  </div>
</x-filament-widgets::widget>
