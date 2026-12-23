<x-filament-panels::page>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Totals only: no name, email or account. Days are Cairo days; money is in US dollars with refunds taken off. Admin and test accounts are left out.
        </p>
        <label class="flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-200">
            Up to
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live="to" max="{{ $today }}" aria-label="The report's last day" />
            </x-filament::input.wrapper>
        </label>
    </div>

    <x-filament::section>
        <div x-data="{ copied: false }" class="flex flex-col gap-3">
            <div class="flex items-center gap-3">
                <x-filament::button color="gray" icon="heroicon-o-clipboard-document" size="sm"
                    x-on:click="navigator.clipboard.writeText($refs.figures.innerText).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                    Copy all
                </x-filament::button>
                <span x-show="copied" x-cloak class="text-sm text-gray-500 dark:text-gray-400">Copied.</span>
            </div>
            <div class="overflow-x-auto">
                <pre x-ref="figures" dir="ltr" class="text-xs leading-relaxed text-gray-800 dark:text-gray-100" style="white-space: pre; tab-size: 4;">{{ $text }}</pre>
            </div>
        </div>
    </x-filament::section>
</x-filament-panels::page>
