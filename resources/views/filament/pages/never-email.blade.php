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

    {{-- The addresses the site stopped writing to by itself, from Amazon's notices (App\Support\Mail\AutomaticNeverEmail). --}}
    <x-filament::section>
        <x-slot name="heading">Stopped by the site itself</x-slot>
        <x-slot name="description">
            When an email sent through Amazon comes back for good (the address does not exist or takes no mail), or its reader reports it as spam, Amazon tells the site and the site stops writing to that address, exactly as if it were on the list above.
            An email that comes back for now (a full inbox, an automatic reply) holds nobody.
            These are kept apart from your own list and do not count towards its {{ \App\Support\Mail\NeverEmail::MOST }} lines.
        </x-slot>

        @if (! $this->automaticReady())
            <p class="text-sm text-gray-500 dark:text-gray-400" data-never-email-automatic-missing>
                Not available yet: the database step for this has not been run on this server. Until it has, nothing is added here.
            </p>
        @else
            @php
                $held = $this->automaticCount();
                $allowed = $this->automaticAllowed();
                $entries = $this->automatic();
            @endphp
            <p class="text-sm text-gray-700 dark:text-gray-200" data-never-email-automatic-count>
                {{ $held === 1 ? '1 address is held.' : $held.' addresses are held.' }}
                @if ($allowed > 0)
                    {{ $allowed === 1 ? 'You let 1 be emailed again.' : 'You let '.$allowed.' be emailed again.' }}
                @endif
                @if ($held > count($entries))
                    The newest {{ count($entries) }} are shown.
                @endif
            </p>

            @if ($entries === [])
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Nothing has come back so far.</p>
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-start text-sm" data-never-email-automatic>
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <th class="px-2 py-2 text-start font-medium">Address</th>
                                <th class="px-2 py-2 text-start font-medium">Why</th>
                                <th class="px-2 py-2 text-start font-medium">When</th>
                                <th class="px-2 py-2 text-start font-medium"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($entries as $entry)
                                <tr class="border-b border-gray-100 dark:border-white/5" wire:key="held-{{ $entry->id }}">
                                    <td class="px-2 py-2 text-gray-950 dark:text-white" dir="ltr" style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace;">{{ $entry->email }}</td>
                                    <td class="px-2 py-2 text-gray-700 dark:text-gray-200">
                                        {{ $this->automaticReason($entry) }}
                                        @if ($entry->times > 1)
                                            <span class="text-gray-500 dark:text-gray-400">({{ $entry->times }} times)</span>
                                        @endif
                                    </td>
                                    <td class="px-2 py-2 whitespace-nowrap text-gray-500 dark:text-gray-400">{{ $entry->noticed_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</td>
                                    <td class="px-2 py-2 text-end">
                                        <x-filament::button size="xs" color="gray" wire:click="allowAgain({{ $entry->id }})"
                                            wire:confirm="Let the site write to this address again? If an email to it comes back once more, it is held again.">
                                            Let it be emailed again
                                        </x-filament::button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </x-filament::section>
</x-filament-panels::page>
