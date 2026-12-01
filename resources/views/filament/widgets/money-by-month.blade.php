<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Money by month</x-slot>
        <x-slot name="description">
            What members paid each month, after refunds. The total is in US dollars{{ $sheet['rates'] === [] ? '' : ', with ' . collect($sheet['rates'])->map(fn ($rate, $currency) => $currency . ' at ' . rtrim(rtrim(number_format($rate, 2), '0'), '.') . ' per dollar')->implode(' and ') . ' (the rate the site uses for its prices today)' }}. Admins' own payments are left out.
        </x-slot>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="px-3 py-2 text-start font-medium">Month</th>
                        <th class="px-3 py-2 text-end font-medium">Payments</th>
                        <th class="px-3 py-2 text-end font-medium">Card and wallets</th>
                        <th class="px-3 py-2 text-end font-medium">InstaPay and Vodafone Cash</th>
                        <th class="px-3 py-2 text-end font-medium">Refunded</th>
                        <th class="px-3 py-2 text-end font-medium">Total in dollars</th>
                        <th class="px-3 py-2 text-end font-medium">On the month before</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sheet['months'] as $row)
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="px-3 py-2 whitespace-nowrap">
                                {{ $monthLabel($row['month']) }}
                                @if ($row['current'])
                                    <span class="ms-1 text-xs text-gray-500 dark:text-gray-400">so far</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ number_format($row['payments']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">
                                {{ $money($row['card']) }}
                                @if ($row['card_count'] > 0)
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ number_format($row['card_count']) }} {{ $row['card_count'] === 1 ? 'payment' : 'payments' }}</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">
                                {{ $money($row['by_hand']) }}
                                @if ($row['by_hand_count'] > 0)
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ number_format($row['by_hand_count']) }} {{ $row['by_hand_count'] === 1 ? 'payment' : 'payments' }}</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $money($row['refunded']) }}</td>
                            <td class="px-3 py-2 text-end font-semibold tabular-nums">{{ $usd($row['total_usd_minor']) }}</td>
                            <td @class([
                                'px-3 py-2 text-end tabular-nums',
                                'text-success-600 dark:text-success-400' => $row['change'] !== null && $row['change'] > 0,
                                'text-danger-600 dark:text-danger-400' => $row['change'] !== null && $row['change'] < 0,
                            ])>{{ $change($row['change']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-3 py-4 text-center text-gray-500">No payments yet.</td></tr>
                    @endforelse
                </tbody>
                @if ($sheet['months'] !== [])
                    <tfoot>
                        <tr class="font-semibold">
                            <td class="px-3 py-2">Total</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ number_format($sheet['totals']['payments']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $money($sheet['totals']['card']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $money($sheet['totals']['by_hand']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $money($sheet['totals']['refunded']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $usd($sheet['totals']['total_usd_minor']) }}</td>
                            <td class="px-3 py-2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if ($sheet['unconverted'] !== [])
            <p class="mt-3 text-sm text-warning-600 dark:text-warning-400">
                No exchange rate for {{ implode(', ', $sheet['unconverted']) }}: those payments are shown but not counted in the dollar total.
            </p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
