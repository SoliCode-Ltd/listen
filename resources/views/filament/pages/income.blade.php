@php
    $t = $chosen['totals'];
    $feeShare = $t['total_usd_minor'] > 0 ? $t['fees_usd_minor'] / $t['total_usd_minor'] : null;
    $feesTip = function (array $row) use ($money): string {
        if (! $row['fees_known']) {
            return 'Stripe could not be read in full for this month: its fees are not taken off.';
        }

        return 'Card fees ' . $money($row['card_fees']) . " · Stripe's own " . $money($row['stripe_fees']);
    };
    $countTip = fn (int $count): string => number_format($count) . ' ' . ($count === 1 ? 'payment' : 'payments');
@endphp
<x-filament-panels::page>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Net is what members paid after refunds, less Stripe's fees. In US dollars{{ $sheet['rates'] === [] ? '' : ', with ' . collect($sheet['rates'])->map(fn ($rate, $currency) => $currency . ' at ' . rtrim(rtrim(number_format($rate, 2), '0'), '.') . ' per dollar')->implode(' and ') . ' (today\'s rate on the site)' }}. Admins' own payments are left out.@if ($sheet['fees_read_at']) Stripe's fees read {{ \Illuminate\Support\Carbon::parse($sheet['fees_read_at'])->diffForHumans() }}.@endif
        </p>
        <label class="flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-200">
            Year
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="year" aria-label="Year">
                    @foreach ($years as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    </div>

    @if ($sheet['fees_error'] && $sheet['fees_read_at'])
        <p class="text-sm text-warning-600 dark:text-warning-400">Stripe could not be read just now: these are the fees from the last time it could.</p>
    @elseif (! $chosen['fees_known'])
        <p class="text-sm text-warning-600 dark:text-warning-400">Stripe's fees are missing for some months (marked —): there, the net is before Stripe's fees.</p>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">Net in {{ $year }}</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $usd($t['net_usd_minor']) }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                @if ($previousNet !== null && $previousNet > 0)
                    {{ $change($t['net_usd_minor'] / $previousNet - 1) }} on {{ $year - 1 }} ({{ $usd($previousNet) }})
                @else
                    After refunds and Stripe's fees
                @endif
            </p>
        </x-filament::section>
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">Paid by members</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $usd($t['total_usd_minor']) }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $money($t['card']) }} by card · {{ $money($t['by_hand']) }} by hand</p>
        </x-filament::section>
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">Stripe's fees</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $t['fees_usd_minor'] > 0 ? '−' . $usd($t['fees_usd_minor']) : '—' }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $feeShare !== null && $t['fees_usd_minor'] > 0 ? number_format($feeShare * 100, 1) . '% of what members paid' : 'None taken' }}</p>
        </x-filament::section>
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">Payments</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($t['payments']) }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                @if ($best)
                    Best month: {{ $monthLabel($best['month']) }} ({{ $usd($best['net_usd_minor']) }} net)
                @else
                    {{ number_format($t['card_count']) }} by card · {{ number_format($t['by_hand_count']) }} by hand
                @endif
            </p>
        </x-filament::section>
    </div>

    <x-filament::section>
        <x-slot name="heading">{{ $year }} by month</x-slot>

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
                    @forelse ($chosen['months'] as $row)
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
                        <tr><td colspan="8" class="px-3 py-4 text-center text-gray-500">No payments in {{ $year }}.</td></tr>
                    @endforelse
                </tbody>
                @if ($chosen['months'] !== [])
                    <tfoot>
                        <tr class="whitespace-nowrap font-semibold">
                            <td class="px-3 py-2">Total {{ $year }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ number_format($t['payments']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $money($t['card']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $money($t['by_hand']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $money($t['refunded']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $t['fees_usd_minor'] > 0 ? '−' . $usd($t['fees_usd_minor']) : '—' }}</td>
                            <td class="px-3 py-2 text-end tabular-nums" title="{{ $usd($t['total_usd_minor']) }} paid">{{ $usd($t['net_usd_minor']) }}</td>
                            <td class="px-3 py-2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if ($sheet['unconverted'] !== [])
            <p class="mt-3 text-sm text-warning-600 dark:text-warning-400">
                No exchange rate for {{ implode(', ', $sheet['unconverted']) }}: those payments are shown but not counted in the dollar totals.
            </p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
