{{-- The help@ mailbox (part 1) and Amazon's sending service (part 2): App\Filament\Pages\NewsletterMailbox. --}}
<x-filament-panels::page>
    <form wire:submit="save" data-mailbox-and-sending>
        {{ $this->form }}

        <div class="mt-6">
            <x-filament::button type="submit" icon="heroicon-o-check">
                Save
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
