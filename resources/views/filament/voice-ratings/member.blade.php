{{-- Content → Voice ratings → a member: every voice they rated, what they said, and each change. --}}
@php
  $member = $getRecord();
  $ratings = \App\Support\VoiceRatingLabels::forMember($member);
  $latest = $ratings->first();
  $up = $ratings->where('rating', \App\Models\VoiceRating::UP)->count();
  $down = $ratings->where('rating', \App\Models\VoiceRating::DOWN)->count();
@endphp
<div class="space-y-6">
  <dl class="grid grid-cols-2 gap-4 sm:grid-cols-5">
    <div><dt class="text-sm text-gray-500">Type</dt><dd class="mt-1"><x-filament::badge :color="\App\Support\VoiceRatingLabels::memberTypeColor(\App\Filament\Resources\VoiceRatingResource::memberType($member))">{{ \App\Filament\Resources\VoiceRatingResource::memberType($member) }}</x-filament::badge></dd></div>
    <div><dt class="text-sm text-gray-500">Plan at their latest rating</dt><dd class="mt-1 font-semibold">{{ $latest?->plan_slug ? ucwords(str_replace(['_', '-'], ' ', $latest->plan_slug)) : '—' }}</dd></div>
    <div><dt class="text-sm text-gray-500">Voices rated</dt><dd class="mt-1 font-semibold">{{ $ratings->count() }}</dd></div>
    <div><dt class="text-sm text-gray-500">👍 / 👎 now</dt><dd class="mt-1 font-semibold">👍 {{ $up }} &nbsp; 👎 {{ $down }}</dd></div>
    <div><dt class="text-sm text-gray-500">Member since</dt><dd class="mt-1 font-semibold">{{ $member->created_at?->format('j M Y') ?? '—' }}</dd></div>
  </dl>

  <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
    <table class="w-full text-sm">
      <thead class="bg-gray-50 text-start text-gray-600 dark:bg-white/5 dark:text-gray-300">
        <tr>
          <th class="px-4 py-3 text-start font-semibold">Voice</th>
          <th class="px-4 py-3 text-start font-semibold">Dialect</th>
          <th class="px-4 py-3 text-start font-semibold">Speaker</th>
          <th class="px-4 py-3 text-start font-semibold">Made in</th>
          <th class="px-4 py-3 text-start font-semibold">Now</th>
          <th class="px-4 py-3 text-start font-semibold">Reason</th>
          <th class="px-4 py-3 text-start font-semibold">Note</th>
          <th class="px-4 py-3 text-start font-semibold">History</th>
          <th class="px-4 py-3 text-start font-semibold">Listen</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-gray-100 dark:divide-white/5">
        @foreach($ratings as $rating)
          @php
            $isDemo = $rating->clip_kind === \App\Models\VoiceRating::KIND_DEMO;
            $clip = $isDemo ? $rating->demo : $rating->audio;
            $label = $isDemo ? 'Demo voice' : ('#'.($rating->audio?->user_sequence_number ?: $rating->clip_id));
            $adminUrl = $clip ? ($isDemo
              ? \App\Filament\Resources\DemoVoiceGenerationResource::getUrl('view', ['record' => $clip])
              : \App\Filament\Resources\AudioGenerationResource::getUrl('view', ['record' => $clip])) : null;
            $audioUrl = $clip && $clip->audio_path ? \App\Support\AudioUrl::fromPath($clip->audio_path) : null;
          @endphp
          <tr class="align-top">
            <td class="px-4 py-3"><div class="font-semibold">{{ $label }}</div><div class="text-xs text-gray-500">{{ $rating->rated_at?->format('j M Y, H:i') }}</div></td>
            <td class="px-4 py-3">{{ \App\Support\VoiceRatingLabels::group($rating) }}@if($rating->translated)<div class="text-xs text-gray-500">translated</div>@endif</td>
            <td class="px-4 py-3">{{ \App\Support\VoiceRatingLabels::voice($rating) }}</td>
            <td class="px-4 py-3">{{ \App\Support\VoiceRatingLabels::madeIn($rating) }}</td>
            <td class="px-4 py-3 whitespace-nowrap"><x-filament::badge :color="\App\Support\VoiceRatingLabels::thumbColor($rating->rating)">{{ $rating->rating === 'up' ? '👍' : '👎' }}</x-filament::badge></td>
            <td class="px-4 py-3">{{ $rating->reason ? \App\Models\VoiceRating::reasonLabel($rating->reason) : '—' }}</td>
            <td class="px-4 py-3" style="max-width: 18rem"><span dir="auto">{{ $rating->note ?: '—' }}</span></td>
            <td class="px-4 py-3 text-xs leading-6 text-gray-600 dark:text-gray-300 whitespace-nowrap">
              @foreach($rating->events as $event)
                <div>{{ $event->created_at?->format('j M, H:i') }} · {{ $event->label() }}</div>
              @endforeach
            </td>
            <td class="px-4 py-3">
              @if($audioUrl)<audio controls preload="none" src="{{ $audioUrl }}" style="width: 12rem; height: 2rem"></audio>@else<span class="text-xs text-gray-500">Voice deleted</span>@endif
              @if($adminUrl)<div><a href="{{ $adminUrl }}" class="text-xs font-semibold text-primary-600 hover:underline">Open the voice</a></div>@endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</div>
