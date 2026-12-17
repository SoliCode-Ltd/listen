{{-- Setting up the admin's authenticator app (App\Filament\Authenticator\SetUpAuthenticator). --}}
<x-filament-panels::page.simple>
    @if ($recoveryCodes === [] && $pending === null)
        {{-- First the one-time set-up code made on the server, so a stolen session cannot put its own app on. --}}
        <form wire:submit="enrol" class="grid gap-y-6" data-enrol-step>
            <div class="grid gap-y-2 text-sm text-gray-700 dark:text-gray-300">
                <p>First, type the set-up code made on the server. To make one, run mode admin-mfa-enrol of the Server deploy workflow with your email. It prints a code that works for {{ \App\Support\Admin\AdminAuthenticator::ENROL_MINUTES }} minutes, once.</p>
            </div>

            <div class="grid gap-y-2">
                <label for="authenticator-enrol-code" class="text-sm font-medium text-gray-950 dark:text-white">Set-up code</label>
                <x-filament::input.wrapper :valid="! $errors->has('enrolCode')">
                    <x-filament::input
                        id="authenticator-enrol-code"
                        type="text"
                        wire:model="enrolCode"
                        autocomplete="off"
                        spellcheck="false"
                        dir="ltr"
                        placeholder="XXXX-XXXX-XXXX-XXXX"
                        autofocus
                        required
                    />
                </x-filament::input.wrapper>
                @error('enrolCode')
                    <p class="text-sm text-danger-600 dark:text-danger-400" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <x-filament::button type="submit" class="w-full" wire:target="enrol">
                Continue
            </x-filament::button>
        </form>

        <form method="POST" action="{{ filament()->getLogoutUrl() }}" class="mt-6 text-center">
            @csrf
            <x-filament::link tag="button" type="submit" color="gray" size="sm">
                Sign out
            </x-filament::link>
        </form>
    @elseif ($recoveryCodes === [])
        <form wire:submit="confirm" class="grid gap-y-6">
            <ol class="grid gap-y-1 text-sm text-gray-700 dark:text-gray-300 list-decimal ps-5">
                <li>Install an authenticator app on your phone, if you have none yet.</li>
                <li>In the app, add an account and scan this QR code.</li>
                <li>Type the 6-digit code the app then shows.</li>
            </ol>

            @php($qr = $this->qrCode())
            @if ($qr)
                <div class="flex justify-center">
                    {{-- A white square in dark mode too, so the phone's camera can read it. --}}
                    <div class="rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/10">
                        <img src="{{ $qr }}" alt="QR code for your authenticator app" width="192" height="192" class="block h-48 w-48">
                    </div>
                </div>
            @endif

            <div class="grid gap-y-1 text-center">
                <p class="text-sm text-gray-500 dark:text-gray-400">Cannot scan it? Type this key in the app instead:</p>
                <p dir="ltr" class="font-mono text-base font-semibold tracking-wider text-gray-950 dark:text-white select-all" data-key>{{ $this->manualKey() }}</p>
            </div>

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

            <x-filament::button type="submit" class="w-full" wire:target="confirm">
                Turn it on
            </x-filament::button>
        </form>

        <form method="POST" action="{{ filament()->getLogoutUrl() }}" class="mt-6 text-center">
            @csrf
            <x-filament::link tag="button" type="submit" color="gray" size="sm">
                Sign out
            </x-filament::link>
        </form>
    @else
        <div class="grid gap-y-6">
            <ul dir="ltr" class="grid grid-cols-1 gap-2 sm:grid-cols-2 rounded-xl bg-gray-50 p-4 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10" data-recovery-codes>
                @foreach ($recoveryCodes as $recoveryCode)
                    <li class="font-mono text-sm text-gray-950 dark:text-white select-all">{{ $recoveryCode }}</li>
                @endforeach
            </ul>

            <p class="text-sm text-gray-700 dark:text-gray-300">
                Keep them somewhere safe away from your phone: a password manager, or printed on paper.
                With one of them you can still open the admin if your phone is lost.
            </p>

            <div class="flex flex-wrap gap-3">
                <x-filament::button
                    color="gray"
                    tag="a"
                    :href="'data:text/plain;charset=utf-8,'.rawurlencode(implode(PHP_EOL, $recoveryCodes).PHP_EOL)"
                    download="listen-admin-recovery-codes.txt"
                    icon="heroicon-o-arrow-down-tray"
                >
                    Download them
                </x-filament::button>
            </div>

            <x-filament::button tag="a" :href="$continueUrl" class="w-full">
                I saved them, open the admin
            </x-filament::button>
        </div>
    @endif
</x-filament-panels::page.simple>
