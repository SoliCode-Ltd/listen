{{-- The admin's authenticator app: status and new recovery codes (App\Filament\Pages\SignInSecurity). --}}
<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Authenticator app</x-slot>
        <x-slot name="description">
            The admin asks for a 6-digit code from the app on your phone once each time you sign in, and again after 12 hours.
        </x-slot>

        <dl class="grid gap-4 sm:grid-cols-3">
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">Status</dt>
                <dd class="mt-1">
                    @if ($this->isOn())
                        <x-filament::badge color="success" icon="heroicon-m-check-circle">On</x-filament::badge>
                    @else
                        <x-filament::badge color="danger">Not set up</x-filament::badge>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">Recovery codes left</dt>
                <dd class="mt-1 text-base font-semibold text-gray-950 dark:text-white" data-codes-left>{{ $this->codesLeft() }} of {{ \App\Support\Admin\AdminAuthenticator::RECOVERY_CODES }}</dd>
            </div>
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">Code given in this browser</dt>
                <dd class="mt-1 text-base text-gray-950 dark:text-white">{{ $this->passedAt() ?? 'Not yet' }}</dd>
            </div>
        </dl>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">New recovery codes</x-slot>
        <x-slot name="description">
            Makes 8 new codes; the old ones stop working. Type the code the app shows now first.
        </x-slot>

        @if ($newCodes !== [])
            <div class="grid gap-y-4">
                <ul dir="ltr" class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4 rounded-xl bg-gray-50 p-4 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10" data-recovery-codes>
                    @foreach ($newCodes as $recoveryCode)
                        <li class="font-mono text-sm text-gray-950 dark:text-white select-all">{{ $recoveryCode }}</li>
                    @endforeach
                </ul>
                <p class="text-sm text-gray-700 dark:text-gray-300">They are shown only now. Keep them somewhere safe away from your phone.</p>
                <div>
                    <x-filament::button
                        color="gray"
                        tag="a"
                        :href="'data:text/plain;charset=utf-8,'.rawurlencode(implode(PHP_EOL, $newCodes).PHP_EOL)"
                        download="listen-admin-recovery-codes.txt"
                        icon="heroicon-o-arrow-down-tray"
                    >
                        Download them
                    </x-filament::button>
                </div>
            </div>
        @else
            <form wire:submit="regenerate" class="flex flex-wrap items-start gap-3">
                <div class="grid gap-y-2 w-full max-w-xs">
                    <label for="security-code" class="sr-only">Code from the app</label>
                    <x-filament::input.wrapper :valid="! $errors->has('code')">
                        <x-filament::input
                            id="security-code"
                            type="text"
                            wire:model="code"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            maxlength="6"
                            dir="ltr"
                            placeholder="Code from the app"
                            required
                        />
                    </x-filament::input.wrapper>
                    @error('code')
                        <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <x-filament::button type="submit" wire:target="regenerate">Make new codes</x-filament::button>
            </form>
        @endif
    </x-filament::section>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        Lost your phone and your recovery codes? The owner can clear the app from the server
        (mode admin-mfa-reset of the Server deploy workflow); the admin then asks to set it up again.
    </p>
</x-filament-panels::page>
