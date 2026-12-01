@php
    $feesTip = function (array $row) use ($money): string {
        if (! $row['fees_known']) {
            return 'Stripe could not be read in full for this month: its fees are not taken off.';
        }

        return 'Card fees ' . $money($row['card_fees']) . " · Stripe's own " . $money($row['stripe_fees']);
    };
    $countTip = fn (int $count): string => number_format($count) . ' ' . ($count === 1 ? 'payment' : 'payments');
@endphp
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">Money by month</x-slot>
        <x-slot name="description">
            Net is what members paid after refunds, less Stripe's fees (card fees and Stripe's own fees; InstaPay and Vodafone Cash have none), in US dollars{{ $sheet['rates'] === [] ? '' : ', with ' . collect($sheet['rates'])->map(fn ($rate, $currency) => $currency . ' at ' . rtrim(rtrim(number_format($rate, 2), '0'), '.') . ' per dollar')->implode(' and ') . ' (today\'s rate on the site)' }}. Admins' own payments are left out.@if ($sheet['fees_read_at']) Stripe's fees read {{ \Illuminate\Support\Carbon::parse($sheet['fees_read_at'])->diffForHumans() }}.@endif
        </x-slot>

        @if ($sheet['fees_error'] && $sheet['fees_read_at'])
            <p class="mb-3 text-sm text-warning-600 dark:text-warning-400">Stripe could not be read just now: these are the fees from the last time it could.</p>
        @elseif (! $sheet['fees_known'])
            <p class="mb-3 text-sm text-warning-600 dark:text-warning-400">Stripe's fees are missing for some months (marked —): there, the net is before Stripe's fees.</p>
        @endif

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="px-3 py-2 text-start font-medium">Month</th>
                        <th class="px-3 py-2 text-end font-medium">Payments</th>
                        <th class="px-3 py-2 text-end font-medium">Card and wallets</th>
                        <th class="px-3 py-2 text-end font-medium">InstaPay and Vodafone Cash</th>
                        <th class="px-3 py-2 text-end font-medium">Refunded</th>
                        <th class="px-3 py-2 text-end font-medium">Stripe fees</th>
                        <th class="px-3 py-2 text-end font-medium">Net</th>
                        <th class="px-3 py-2 text-end font-medium">On the month before</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($shown as $row)
                        <tr class="border-b border-gray-100 whitespace-nowrap dark:border-white/5">
                            <td class="px-3 py-2">
                                {{ $monthLabel($row['month']) }}@if ($row['current'])<span class="ms-1 text-xs text-gray-500 dark:text-gray-400">so far</span>@endif
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ number_format($row['payments']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums" title="{{ $countTip($row['card_count']) }}">{{ $money($row['card']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums" title="{{ $countTip($row['by_hand_count']) }}">{{ $money($row['by_hand']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $money($row['refunded']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400" title="{{ $feesTip($row) }}">
                                {{ ! $row['fees_known'] ? '—' : ($row['fees_usd_minor'] > 0 ? '−' . $usd($row['fees_usd_minor']) : '—') }}
                            </td>
                            <td class="px-3 py-2 text-end font-semibold tabular-nums" title="{{ $usd($row['total_usd_minor']) }} paid">{{ $usd($row['net_usd_minor']) }}</td>
                            <td @class([
                                'px-3 py-2 text-end tabular-nums',
                                'text-success-600 dark:text-success-400' => $row['change'] !== null && $row['change'] > 0,
                                'text-danger-600 dark:text-danger-400' => $row['change'] !== null && $row['change'] < 0,
                            ])>{{ $change($row['change']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-3 py-4 text-center text-gray-500">No payments yet.</td></tr>
                    @endforelse
                </tbody>
                @if ($sheet['months'] !== [])
                    <tfoot>
                        <tr class="whitespace-nowrap font-semibold">
                            <td class="px-3 py-2">All time</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ number_format($sheet['totals']['payments']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $money($sheet['totals']['card']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $money($sheet['totals']['by_hand']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $money($sheet['totals']['refunded']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $sheet['totals']['fees_usd_minor'] > 0 ? '−' . $usd($sheet['totals']['fees_usd_minor']) : '—' }}</td>
                            <td class="px-3 py-2 text-end tabular-nums" title="{{ $usd($sheet['totals']['total_usd_minor']) }} paid">{{ $usd($sheet['totals']['net_usd_minor']) }}</td>
                            <td class="px-3 py-2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if ($hidden > 0)
            <div class="mt-3">
                <x-filament::link tag="button" wire:click="$toggle('showAll')" size="sm">
                    {{ $showAll ? 'Show the last ' . \App\Filament\Resources\PaymentResource\Widgets\MoneyByMonth::RECENT . ' months' : 'Show all ' . count($sheet['months']) . ' months' }}
                </x-filament::link>
            </div>
        @endif

        @if ($sheet['unconverted'] !== [])
            <p class="mt-3 text-sm text-warning-600 dark:text-warning-400">
                No exchange rate for {{ implode(', ', $sheet['unconverted']) }}: those payments are shown but not counted in the dollar totals.
            </p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
