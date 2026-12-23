{{-- The addresses the site never writes to (App\Filament\Pages\NeverEmailList). --}}
<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Addresses the site never writes to</x-slot>
        <x-slot name="description">
            An address here gets no email of any kind from the site: no confirmation or password link, no newsletter, no account email. Nobody can sign up with it.
            Add an address when its owner reported one of our emails as spam (the mailbox provider's warning names it in its report), or asked never to be written to again.
            To block every address at a domain, write the domain with an @ before it, for example <span dir="ltr">@example.com</span>.
            This is not the unsubscribe list: someone who only unsubscribed from newsletters still gets the emails they ask for.
        </x-slot>

        <form wire:submit="save" class="flex flex-col gap-4">
            <label class="flex flex-col gap-2 text-sm font-medium text-gray-700 dark:text-gray-200">
                One address, or one @domain, on each line
                <x-filament::input.wrapper>
                    <textarea wire:model="addresses" rows="10" dir="ltr" spellcheck="false" autocomplete="off" data-never-email
                        class="fi-input block w-full border-none bg-transparent px-3 py-2 text-sm text-gray-950 outline-none focus:ring-0 dark:text-white"
                        style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace;"></textarea>
                </x-filament::input.wrapper>
            </label>

            @error('addresses')
                <p class="text-sm text-danger-600 dark:text-danger-400" data-never-email-error>{{ $message }}</p>
            @enderror

            <div class="flex flex-wrap items-center gap-3">
                <x-filament::button type="submit" icon="heroicon-o-check">Save</x-filament::button>
                <span class="text-sm text-gray-500 dark:text-gray-400" data-never-email-count>
                    {{ $this->count() === 1 ? '1 line on the list.' : $this->count().' lines on the list.' }}
                </span>
            </div>
        </form>
    </x-filament::section>
</x-filament-panels::page>
