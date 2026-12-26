{{--
    Billing → Spending, "Your ads" (App\Filament\Widgets\YourAds): a row of boxes for each ad network,
    then all of them together. Figures come ready as text from App\Support\Billing\AdsAtAGlance.
--}}
@php
    use App\Support\Acquisition\Channels;

    $dots = [Channels::GOOGLE_ADS => 'bg-blue-600 dark:bg-blue-500', Channels::META_ADS => 'bg-violet-600 dark:bg-violet-500'];
    $card = 'rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 sm:p-5 dark:bg-gray-900 dark:ring-white/10';
    $box = 'min-w-0 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10';
    $name = 'text-xs text-gray-500 dark:text-gray-400';
    $figure = 'mt-1 block truncate text-2xl font-semibold tracking-tight text-gray-950 dark:text-white';
    $under = 'mt-1 block text-xs text-gray-500 dark:text-gray-400';
    // The whole, on a dark card in both themes.
    $allBox = 'min-w-0 rounded-lg bg-white/10 p-3 ring-1 ring-white/10';
    $allName = 'text-xs text-gray-300';
    $allFigure = 'mt-1 block truncate text-2xl font-semibold tracking-tight text-white';
    $allUnder = 'mt-1 block text-xs text-gray-300';
@endphp
<x-filament-widgets::widget>
    <section class="flex flex-col gap-4" data-your-ads="{{ $period }}">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">Your ads</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400" data-ads-days>{{ $window['label'] }} · Cairo days</p>
            </div>
            {{-- Two by two on a phone, one line from a tablet up. --}}
            <div class="grid w-full grid-cols-2 gap-1 rounded-lg bg-gray-100 p-1 sm:flex sm:w-auto dark:bg-white/5" role="group" aria-label="Period">
                @foreach ($periods as $key => $label)
                    <button type="button" wire:click="show('{{ $key }}')" aria-pressed="{{ $key === $period ? 'true' : 'false' }}" @class([
                        'rounded-md px-3 py-1.5 text-sm font-medium transition',
                        'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white' => $key === $period,
                        'text-gray-600 hover:text-gray-950 dark:text-gray-400 dark:hover:text-white' => $key !== $period,
                    ])>{{ $label }}</button>
                @endforeach
            </div>
        </div>

        <div class="flex flex-col gap-4" wire:loading.class="opacity-60">
            @foreach ($networks as $network)
                <div class="{{ $card }}" data-ad-network="{{ $network['key'] }}">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <h3 class="flex items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">
                            <span class="h-2.5 w-2.5 shrink-0 rounded-full {{ $dots[$network['key']] ?? 'bg-gray-400 dark:bg-gray-500' }}" aria-hidden="true"></span>
                            {{ $network['label'] }}
                        </h3>
                        <p class="text-xs text-gray-500 sm:ms-auto dark:text-gray-400" data-how>{{ $network['how'] }}</p>
                    </div>
                    <dl class="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-5">
                        <div class="{{ $box }}" data-box="spent">
                            <dt class="{{ $name }}">Spent</dt>
                            <dd>
                                @if ($network['spent'] === null)
                                    <span class="mt-1 block text-base font-semibold text-gray-950 dark:text-white">{{ $network['missing'] }}</span>
                                    <span class="{{ $under }}">for these days</span>
                                @else
                                    <span class="{{ $figure }}">{{ $network['spent'] }}</span>
                                    <span class="{{ $under }}">{{ collect([$network['about']['spent'] ?? null ? 'about '.$network['about']['spent'] : null, $network['spent_a_day']])->filter()->implode(' · ') ?: ' ' }}</span>
                                @endif
                            </dd>
                        </div>
                        <div class="{{ $box }}" data-box="sign-ups">
                            <dt class="{{ $name }}">Sign-ups</dt>
                            <dd>
                                <span class="{{ $figure }}">{{ $network['sign_ups'] }}</span>
                                <span class="{{ $under }}">{{ $network['per_sign_up'] ?? ' ' }}</span>
                            </dd>
                        </div>
                        <div class="{{ $box }}" data-box="sales">
                            <dt class="{{ $name }}">Paid sales</dt>
                            <dd>
                                <span class="{{ $figure }}">{{ $network['sales'] }}</span>
                                <span class="{{ $under }}">{{ $network['sales_share'] ?? ' ' }}</span>
                            </dd>
                        </div>
                        <div class="{{ $box }}" data-box="per-sale">
                            <dt class="{{ $name }}">Cost per paid sale</dt>
                            <dd>
                                <span class="{{ $figure }}">{{ $network['per_sale'] ?? '—' }}</span>
                                <span class="{{ $under }}">{{ ($network['about']['per_sale'] ?? null) ? 'about '.$network['about']['per_sale'] : ' ' }}</span>
                            </dd>
                        </div>
                        <div class="{{ $box }} col-span-2 lg:col-span-1" data-box="money">
                            <dt class="{{ $name }}">Paid in those sales</dt>
                            <dd>
                                <span class="{{ $figure }}">{{ $network['money'] ?? '—' }}</span>
                                <span class="{{ $under }}">{{ $network['back'] ?? ' ' }}</span>
                            </dd>
                        </div>
                    </dl>
                </div>
            @endforeach

            <div class="rounded-xl bg-gray-900 p-4 shadow-sm ring-1 ring-gray-950/5 sm:p-5 dark:bg-gray-800 dark:ring-white/10" data-ad-network="all">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-white">
                        <span class="h-2.5 w-2.5 shrink-0 rounded-full bg-white" aria-hidden="true"></span>
                        {{ $all['label'] }}
                    </h3>
                    <p class="text-xs text-gray-300 sm:ms-auto">In {{ ['EGP' => 'Egyptian pounds', 'USD' => 'US dollars'][$all['currency']] ?? $all['currency'] }}, at the rate the site uses for its prices today</p>
                </div>
                <dl class="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-5">
                    <div class="{{ $allBox }}" data-box="spent">
                        <dt class="{{ $allName }}">Spent</dt>
                        <dd><span class="{{ $allFigure }}">{{ $all['spent'] }}</span><span class="{{ $allUnder }}">{{ $all['spent_a_day'] ?? ' ' }}</span></dd>
                    </div>
                    <div class="{{ $allBox }}" data-box="sign-ups">
                        <dt class="{{ $allName }}">Sign-ups</dt>
                        <dd><span class="{{ $allFigure }}">{{ $all['sign_ups'] }}</span><span class="{{ $allUnder }}">{{ $all['per_sign_up'] ?? ' ' }}</span></dd>
                    </div>
                    <div class="{{ $allBox }}" data-box="sales">
                        <dt class="{{ $allName }}">Paid sales</dt>
                        <dd><span class="{{ $allFigure }}">{{ $all['sales'] }}</span><span class="{{ $allUnder }}">{{ $all['sales_share'] ?? ' ' }}</span></dd>
                    </div>
                    <div class="{{ $allBox }}" data-box="per-sale">
                        <dt class="{{ $allName }}">Cost per paid sale</dt>
                        <dd><span class="{{ $allFigure }}">{{ $all['per_sale'] ?? '—' }}</span><span class="{{ $allUnder }}"> </span></dd>
                    </div>
                    <div class="{{ $allBox }} col-span-2 lg:col-span-1" data-box="money">
                        <dt class="{{ $allName }}">Paid in those sales</dt>
                        <dd><span class="{{ $allFigure }}">{{ $all['money'] ?? '—' }}</span><span class="{{ $allUnder }}">{{ $all['back'] ?? ' ' }}</span></dd>
                    </div>
                </dl>
            </div>
        </div>

        <div class="text-xs text-gray-500 dark:text-gray-400">
            <p>Sign-ups and paid sales are the site's own count of who came from each ad network, not the networks' counts. A paid sale is a member's first payment, counted on the day it was paid; renewals are not counted.</p>
            @foreach ($notes as $note)
                <p class="mt-1" data-ads-note>{{ $note }}</p>
            @endforeach
        </div>
    </section>
</x-filament-widgets::widget>
