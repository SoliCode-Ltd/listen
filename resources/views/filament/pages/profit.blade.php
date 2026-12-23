@php
    use App\Support\Billing\MonthlyProfit;

    $t = $totals;
    $months = $sheet['months'];
    $counted = collect($costs['monthly'] ?? [])->keyBy('month');
    $profitClass = fn (int $minor): array => [
        'text-success-600 dark:text-success-400' => $minor > 0,
        'text-danger-600 dark:text-danger-400' => $minor < 0,
    ];
    $basisLabel = fn (string $basis): string => match ($basis) {
        'record' => 'Every reply recorded',
        'both' => 'Part each way',
        default => 'Each feature\'s own figure',
    };
    $ledgerFrom = $sheet['ledger_from'] ? \Illuminate\Support\Carbon::parse($sheet['ledger_from'])->format('j F Y') : null;
@endphp
<x-filament-panels::page>
    <p class="text-sm text-gray-500 dark:text-gray-400">
        Profit is what members paid after refunds, less everything spent: Stripe's fees, the AI providers, and what is kept in
        <a href="{{ $spendingUrl }}" class="text-primary-600 underline dark:text-primary-400">Spending</a>.
        In US dollars{{ $sheet['rates'] === [] ? '' : ', with ' . collect($sheet['rates'])->map(fn ($rate, $currency) => $currency . ' at ' . rtrim(rtrim(number_format($rate, 2), '0'), '.') . ' per dollar')->implode(' and ') . ' (today\'s rate on the site)' }}.
        Months are counted in UTC. Admins' own payments are left out. Each column adds up to its total to the cent.
    </p>

    @if (! $sheet['fees_known'])
        <p class="text-sm text-warning-600 dark:text-warning-400">Stripe's fees are missing for some months (marked —): there, the profit is before Stripe's fees.</p>
    @endif
    @if ($sheet['unconverted'] !== [])
        <p class="text-sm text-warning-600 dark:text-warning-400">No exchange rate for {{ implode(', ', $sheet['unconverted']) }}: amounts in it are not counted in these totals.</p>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">Profit since the start</p>
            <p @class(['mt-1 text-2xl font-semibold tabular-nums', ...$profitClass($t['profit_usd_minor'])])>{{ $usd($t['profit_usd_minor']) }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $usd($t['income_usd_minor']) }} in · {{ $usd($t['spending_usd_minor']) }} out · {{ $t['months'] }} {{ $t['months'] === 1 ? 'month' : 'months' }}</p>
        </x-filament::section>
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $lastWhole ? $monthLabel($lastWhole['month']) : 'Last whole month' }}</p>
            <p @class(['mt-1 text-2xl font-semibold tabular-nums', ...$profitClass($lastWhole['profit_usd_minor'] ?? 0)])>{{ $lastWhole ? $usd($lastWhole['profit_usd_minor']) : '—' }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $lastWhole ? $usd($lastWhole['income_usd_minor']) . ' in · ' . $usd($lastWhole['spending_usd_minor']) . ' out' : 'No whole month yet' }}</p>
        </x-filament::section>
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $thisMonth ? $monthLabel($thisMonth['month']) . ' so far' : 'This month' }}</p>
            <p @class(['mt-1 text-2xl font-semibold tabular-nums', ...$profitClass($thisMonth['profit_usd_minor'] ?? 0)])>{{ $thisMonth ? $usd($thisMonth['profit_usd_minor']) : '—' }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $thisMonth ? $usd($thisMonth['income_usd_minor']) . ' in · ' . $usd($thisMonth['spending_usd_minor']) . ' out' : '' }}</p>
        </x-filament::section>
        <x-filament::section compact>
            <p class="text-sm text-gray-500 dark:text-gray-400">Spent since the start</p>
            <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $usd($t['spending_usd_minor']) }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Advertising {{ $usd($t['spending'][\App\Models\Expense::ADS] ?? 0) }} · AI providers {{ $usd($t['providers_usd_minor']) }} · Stripe {{ \App\Support\Billing\MonthlyProfit::feesLabel($t) }}</p>
        </x-filament::section>
    </div>

    <x-filament::section>
        <x-slot name="heading">Money in and out by month</x-slot>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="px-3 py-2 text-start font-medium">Month</th>
                        <th class="px-3 py-2 text-end font-medium">Paid by members</th>
                        <th class="px-3 py-2 text-end font-medium">Stripe fees</th>
                        <th class="px-3 py-2 text-end font-medium">AI providers</th>
                        @foreach ($categories as $label)
                            <th class="px-3 py-2 text-end font-medium">{{ $label }}</th>
                        @endforeach
                        <th class="px-3 py-2 text-end font-medium">All spending</th>
                        <th class="px-3 py-2 text-end font-medium">Profit</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($months as $row)
                        <tr class="border-b border-gray-100 whitespace-nowrap dark:border-white/5">
                            <td class="px-3 py-2">
                                {{ $monthLabel($row['month']) }}@if ($row['current'])<span class="ms-1 text-xs text-gray-500 dark:text-gray-400">so far</span>@endif
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums" title="{{ number_format($row['payments']) }} {{ $row['payments'] === 1 ? 'payment' : 'payments' }}, after refunds">{{ $usd($row['income_usd_minor']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ ! $row['fees_known'] ? '—' : $out($row['fees_usd_minor']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400"
                                title="{{ $row['providers_basis'] === 'bill' ? 'The provider\'s own bill. The site counted ' . $usd($row['providers_counted_usd_minor']) . '.' : 'Counted by the site: no bill is kept for this month yet.' }}">
                                {{ $out($row['providers_usd_minor']) }}@if ($row['providers_basis'] !== 'bill' && $row['providers_usd_minor'] > 0)<span class="ms-1 text-xs text-warning-600 dark:text-warning-400">counted</span>@endif
                            </td>
                            @foreach ($categories as $category => $label)
                                <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400"
                                    @if ($category === \App\Models\Expense::ADS && $row['ads_paid'] !== []) title="As paid: {{ MonthlyProfit::paid($row['ads_paid']) }}" @endif>{{ $out($row['spending'][$category] ?? 0) }}</td>
                            @endforeach
                            <td class="px-3 py-2 text-end tabular-nums">{{ $out($row['spending_usd_minor']) }}</td>
                            <td @class(['px-3 py-2 text-end font-semibold tabular-nums', ...$profitClass($row['profit_usd_minor'])])>{{ $usd($row['profit_usd_minor']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ 6 + count($categories) }}" class="px-3 py-4 text-center text-gray-500">Nothing paid or spent yet.</td></tr>
                    @endforelse
                </tbody>
                @if ($months !== [])
                    <tfoot>
                        <tr class="whitespace-nowrap font-semibold">
                            <td class="px-3 py-2">Total since the start</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $usd($t['income_usd_minor']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $out($t['fees_usd_minor']) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $out($t['providers_usd_minor']) }}</td>
                            @foreach ($categories as $category => $label)
                                <td class="px-3 py-2 text-end tabular-nums">{{ $out($t['spending'][$category] ?? 0) }}</td>
                            @endforeach
                            <td class="px-3 py-2 text-end tabular-nums">{{ $out($t['spending_usd_minor']) }}</td>
                            <td @class(['px-3 py-2 text-end tabular-nums', ...$profitClass($t['profit_usd_minor'])])>{{ $usd($t['profit_usd_minor']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        @if (array_diff(array_keys($t['ads_paid']), ['USD']) !== [])
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                Advertising as it was paid, since the start: {{ MonthlyProfit::paid($t['ads_paid']) }}. That figure is exact; its dollar amount above moves with the exchange rate.
            </p>
        @endif
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            "counted" beside an AI providers figure means no bill is kept for that month, so the site's own count is used. The provider's bill is the true figure, and the count can differ from it either way: add each month's bill to Spending as "AI provider's own bill".
        </p>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">AI providers: the bill beside the site's count</x-slot>
        <x-slot name="description">
            The provider's own bill is the truth. The site's count works each reply out at the provider's list price, to show where the money goes: it is not the bill.
            It can be above it (a free allowance or a discount the provider gives is not in the count) or below it (tax, and whatever the site did not record).
            @if ($ledgerFrom)
                From {{ $ledgerFrom }} the site records every reply from a paid provider; before that day it counted only some features.
            @else
                The site starts recording every reply from a paid provider on its first whole day after this update; until then it counts only some features.
            @endif
        </x-slot>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="px-3 py-2 text-start font-medium">Month</th>
                        <th class="px-3 py-2 text-end font-medium">The provider's bill</th>
                        <th class="px-3 py-2 text-end font-medium">Counted by the site</th>
                        <th class="px-3 py-2 text-end font-medium">Bill above (+) or below (−) the count</th>
                        <th class="px-3 py-2 text-start font-medium">How the site counted</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($months as $row)
                        @php($gap = $row['providers_billed_usd_minor'] === null ? null : $row['providers_billed_usd_minor'] - $row['providers_counted_usd_minor'])
                        <tr class="border-b border-gray-100 whitespace-nowrap dark:border-white/5">
                            <td class="px-3 py-2">{{ $monthLabel($row['month']) }}@if ($row['current'])<span class="ms-1 text-xs text-gray-500 dark:text-gray-400">so far</span>@endif</td>
                            <td class="px-3 py-2 text-end tabular-nums">
                                @if ($row['providers_billed_usd_minor'] === null)
                                    <a href="{{ $spendingUrl }}" class="text-primary-600 underline dark:text-primary-400">Add it</a>
                                @else
                                    {{ $usd($row['providers_billed_usd_minor']) }}
                                @endif
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $usd($row['providers_counted_usd_minor']) }}</td>
                            <td @class(['px-3 py-2 text-end tabular-nums', 'text-warning-600 dark:text-warning-400' => $gap !== null && $gap !== 0])>
                                {{ $gap === null ? '—' : ($gap === 0 ? 'the same' : ($gap > 0 ? '+' : '−').$usd(abs($gap))) }}@if ($gap !== null && $gap !== 0 && $row['providers_billed_usd_minor'] > 0)<span class="ms-1 text-xs">({{ number_format(abs($gap) / $row['providers_billed_usd_minor'] * 100, 0) }}% of the bill)</span>@endif
                            </td>
                            <td class="px-3 py-2 text-gray-500 dark:text-gray-400">{{ $basisLabel($row['providers_count_basis']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                @if ($months !== [])
                    <tfoot>
                        <tr class="whitespace-nowrap font-semibold">
                            <td class="px-3 py-2">Total</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $t['months_with_a_bill'] > 0 ? $usd($t['providers_billed_usd_minor']) : '—' }}@if ($t['months_with_a_bill'] > 0 && $t['months_with_a_bill'] < $t['months'])<span class="ms-1 text-xs font-normal text-gray-500 dark:text-gray-400">{{ $t['months_with_a_bill'] }} of {{ $t['months'] }} months</span>@endif</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $usd($t['providers_counted_usd_minor']) }}</td>
                            <td class="px-3 py-2"></td>
                            <td class="px-3 py-2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </x-filament::section>

    <x-filament::section collapsible>
        <x-slot name="heading">What the site counted, by part of the site</x-slot>
        <x-slot name="description">Each month's count shared between the parts of the site, to the cent.</x-slot>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="px-3 py-2 text-start font-medium">Month</th>
                        @foreach ($features as $feature)
                            <th class="px-3 py-2 text-end font-medium">{{ $feature }}</th>
                        @endforeach
                        <th class="px-3 py-2 text-end font-medium">Counted</th>
                    </tr>
                </thead>
                <tbody>
                    @php($featureTotals = array_fill_keys($features, 0))
                    @foreach ($months as $row)
                        @php($shares = MonthlyProfit::split($counted->get($row['month'])['by_feature'] ?? [], $row['providers_counted_usd_minor']))
                        <tr class="border-b border-gray-100 whitespace-nowrap dark:border-white/5">
                            <td class="px-3 py-2">{{ $monthLabel($row['month']) }}</td>
                            @foreach ($features as $feature)
                                @php($featureTotals[$feature] += $shares[$feature] ?? 0)
                                <td class="px-3 py-2 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ ($shares[$feature] ?? 0) === 0 ? '—' : $usd($shares[$feature]) }}</td>
                            @endforeach
                            <td class="px-3 py-2 text-end font-semibold tabular-nums">{{ $usd($row['providers_counted_usd_minor']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                @if ($months !== [])
                    <tfoot>
                        <tr class="whitespace-nowrap font-semibold">
                            <td class="px-3 py-2">Total</td>
                            @foreach ($features as $feature)
                                <td class="px-3 py-2 text-end tabular-nums">{{ $featureTotals[$feature] === 0 ? '—' : $usd($featureTotals[$feature]) }}</td>
                            @endforeach
                            <td class="px-3 py-2 text-end tabular-nums">{{ $usd($t['providers_counted_usd_minor']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if (($costs['ledger']['fallback_priced_calls_30d'] ?? 0) > 0)
            <p class="mt-3 text-sm text-warning-600 dark:text-warning-400">
                {{ number_format($costs['ledger']['fallback_priced_calls_30d']) }} of the last 30 days' {{ number_format($costs['ledger']['calls_30d'] ?? 0) }} recorded replies came from a model with no price set on the site: they are counted at the default price. Set its price in the analytics settings.
            </p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
