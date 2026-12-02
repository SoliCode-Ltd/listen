<x-filament-widgets::widget>
  <div class="space-y-4">
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
      @foreach($stats as $label => $value)
        <x-filament::section>
          <div class="text-sm text-gray-500">{{ $label }}</div>
          <div class="mt-1 text-2xl font-semibold">{{ $value }}</div>
        </x-filament::section>
      @endforeach
    </div>
    <x-filament::section>
      <x-slot name="heading">By dialect and voice, last 30 days (worst first)</x-slot>
      <x-slot name="description">Members only (staff and test accounts left out). Rows with fewer than {{ \App\Filament\Widgets\VoiceRatingSummary::ENOUGH }} ratings are greyed and listed last: too few to tell.</x-slot>
      @if($rows === [])
        <p class="text-sm text-gray-500">No ratings yet. They appear here once members rate their voices.</p>
      @else
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="text-gray-600 dark:text-gray-300">
              <tr>
                <th class="px-3 py-2 text-start font-semibold">Dialect</th>
                <th class="px-3 py-2 text-start font-semibold">Voice</th>
                <th class="px-3 py-2 text-end font-semibold">Rated</th>
                <th class="px-3 py-2 text-end font-semibold">Sounds right</th>
                <th class="px-3 py-2 text-end font-semibold">Wrong dialect</th>
                <th class="px-3 py-2 text-end font-semibold">Mispronounced</th>
                <th class="px-3 py-2 text-end font-semibold">Robotic</th>
                <th class="px-3 py-2 text-end font-semibold">Other</th>
                <th class="px-3 py-2 text-end font-semibold">No reason</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
              @foreach($rows as $row)
                <tr @class(['text-gray-400' => $row['few']])>
                  <td class="px-3 py-2 font-semibold">{{ $row['dialect'] }}</td>
                  <td class="px-3 py-2">{{ $row['voice'] }}</td>
                  <td class="px-3 py-2 text-end">{{ $row['rated'] }}</td>
                  <td class="px-3 py-2 text-end font-semibold @if(! $row['few']) {{ $row['right'] < 65 ? 'text-danger-600' : ($row['right'] < 80 ? 'text-warning-600' : 'text-success-600') }} @endif">{{ $row['right'] }}%</td>
                  <td class="px-3 py-2 text-end">{{ $row['wrong_dialect'] }}</td>
                  <td class="px-3 py-2 text-end">{{ $row['mispronounced'] }}</td>
                  <td class="px-3 py-2 text-end">{{ $row['robotic'] }}</td>
                  <td class="px-3 py-2 text-end">{{ $row['other'] }}</td>
                  <td class="px-3 py-2 text-end">{{ $row['no_reason'] }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </x-filament::section>
  </div>
</x-filament-widgets::widget>
