{{--
    One figure in a box of its own (Emails → Mailbox): its name, the number, and a few words under it.
    $share, when given, draws how much of a limit is used. The box takes three rows of the grid it stands
    in, so the numbers of a row of boxes stay on one line when one of the names needs two.
--}}
@php($alarm ??= false)
@php($share ??= null)
<div class="row-span-3 grid min-w-0 grid-cols-1 grid-rows-subgrid gap-y-0 rounded-xl bg-white p-3.5 sm:p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10" data-figure="{{ $figure }}">
    <dt class="flex items-start gap-2 text-sm text-gray-600 dark:text-gray-300">
        <x-filament::icon :icon="$icon" class="h-5 w-5 shrink-0 text-gray-400 dark:text-gray-500" />
        <span class="min-w-0">{{ $label }}</span>
    </dt>
    <dd class="mt-3 text-3xl font-semibold tracking-tight {{ $alarm ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">{{ $number }}</dd>
    <dd class="mt-1 text-xs text-gray-500 dark:text-gray-400">
        {{ $detail }}
        @if ($share !== null)
            <span class="mt-3 block h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10" aria-hidden="true">
                <span class="block h-full rounded-full bg-blue-600 dark:bg-blue-500" style="width: {{ $share }}%; min-width: {{ $share > 0 ? '0.5rem' : '0' }}"></span>
            </span>
        @endif
    </dd>
</div>
