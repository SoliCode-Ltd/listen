{{-- The code from the admin's authenticator app, once per session (App\Filament\Authenticator\ChallengeAuthenticator). --}}
<x-filament-panels::page.simple>
    <form wire:submit="verify" class="grid gap-y-6">
        @if (! $useRecoveryCode)
            <div class="grid gap-y-2">
                <label for="authenticator-code" class="text-sm font-medium text-gray-950 dark:text-white">Code from the app</label>
                <x-filament::input.wrapper :valid="! $errors->has('code')">
                    <x-filament::input
                        id="authenticator-code"
                        type="text"
                        wire:model="code"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        maxlength="6"
                        pattern="[0-9 ]*"
                        dir="ltr"
                        placeholder="123456"
                        autofocus
                        required
                    />
                </x-filament::input.wrapper>
                @error('code')
                    <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
                @enderror
            </div>
        @else
            <div class="grid gap-y-2">
                <label for="authenticator-recovery-code" class="text-sm font-medium text-gray-950 dark:text-white">Recovery code</label>
                <x-filament::input.wrapper :valid="! $errors->has('recoveryCode')">
                    <x-filament::input
                        id="authenticator-recovery-code"
                        type="text"
                        wire:model="recoveryCode"
                        autocomplete="off"
                        spellcheck="false"
                        dir="ltr"
                        autofocus
                        required
                    />
                </x-filament::input.wrapper>
                @error('recoveryCode')
                    <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
                @enderror
            </div>
        @endif

        <x-filament::button type="submit" class="w-full" wire:target="verify">
            Continue
        </x-filament::button>

        <div class="flex flex-wrap items-center justify-between gap-3 text-sm">
            <x-filament::link tag="button" type="button" wire:click="toggleRecoveryCode">
                {{ $useRecoveryCode ? 'Use the code from the app' : 'Use a recovery code instead' }}
            </x-filament::link>
        </div>
    </form>

    <form method="POST" action="{{ filament()->getLogoutUrl() }}" class="mt-6 text-center">
        @csrf
        <x-filament::link tag="button" type="submit" color="gray" size="sm">
            Sign out
        </x-filament::link>
    </form>
</x-filament-panels::page.simple>
