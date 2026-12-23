{{-- Content → Shared voices → a link: its numbers, and the accounts made after opening it. --}}
@php
  $share = $getRecord();
  $stats = \App\Services\Sharing\VoiceShares::statsReady();
  $signups = $stats ? \App\Models\VoiceShareSignup::query()->where('voice_share_id', $share->id)->with('user:id,name,email,created_at')->latest('created_at')->get() : collect();
  $paid = [];
  if ($signups->isNotEmpty()) {
    foreach (\Illuminate\Support\Facades\DB::table('payments')->whereIn('user_id', $signups->pluck('user_id')->all())
      ->selectRaw('user_id, currency, SUM(amount_minor) as amount, SUM(refunded_minor) as refunded')->groupBy('user_id', 'currency')->get() as $row) {
      $paid[(int) $row->user_id][strtoupper((string) $row->currency)] = max(0, (int) $row->amount - (int) $row->refunded);
    }
  }
  $members = $stats ? \App\Models\VoiceShareListener::query()->where('voice_share_id', $share->id)->whereNotNull('user_id')->count() : 0;
  $visitors = $stats ? \App\Models\VoiceShareListener::query()->where('voice_share_id', $share->id)->whereNull('user_id')->count() : 0;
  $live = \App\Support\VoiceShareStats::state($share) === 'Live';
  $url = app(\App\Services\Sharing\VoiceShares::class)->url($share);
@endphp
<div class="space-y-6">
  <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
    <div><dt class="text-sm text-gray-500">Member</dt><dd class="mt-1 font-semibold">{{ $share->user?->name ?? '—' }}</dd><dd class="text-sm text-gray-500">{{ $share->user?->email }}</dd></div>
    <div><dt class="text-sm text-gray-500">Shared (Saudi time)</dt><dd class="mt-1 font-semibold">{{ \App\Support\VoiceRatingStats::time($share->created_at) }}</dd></div>
    <div><dt class="text-sm text-gray-500">Link</dt><dd class="mt-1 font-semibold">{{ \App\Support\VoiceShareStats::state($share) }}</dd><dd class="text-sm text-gray-500">{{ $share->expires_at ? 'until '.\App\Support\VoiceRatingStats::time($share->expires_at, 'j M Y') : 'no end date' }}</dd></div>
    <div><dt class="text-sm text-gray-500">Page</dt><dd class="mt-1">@if($live)<a class="text-primary-600 underline" href="{{ $url }}" target="_blank" rel="noopener">{{ $url }}</a>@else<span class="text-gray-500">{{ $url }} (no longer opens)</span>@endif</dd></div>
    <div><dt class="text-sm text-gray-500">Sent by</dt><dd class="mt-1 font-semibold">{{ \App\Filament\Resources\VoiceShareResource::sentText($share) }}</dd></div>
    <div><dt class="text-sm text-gray-500">Opened</dt><dd class="mt-1 font-semibold">{{ (int) $share->opens }}</dd><dd class="text-sm text-gray-500">{{ $share->last_opened_at ? 'last '.\App\Support\VoiceRatingStats::time($share->last_opened_at) : '' }}</dd></div>
    <div><dt class="text-sm text-gray-500">Played</dt><dd class="mt-1 font-semibold">{{ (int) $share->plays }}</dd><dd class="text-sm text-gray-500">{{ $share->last_played_at ? 'last '.\App\Support\VoiceRatingStats::time($share->last_played_at) : '' }}</dd></div>
    <div><dt class="text-sm text-gray-500">People who played (about)</dt><dd class="mt-1 font-semibold">{{ $members + $visitors }}</dd><dd class="text-sm text-gray-500">{{ $members }} {{ $members === 1 ? 'member' : 'members' }} · {{ $visitors }} {{ $visitors === 1 ? 'visitor' : 'visitors' }}</dd></div>
  </dl>

  <div>
    <h3 class="mb-2 text-base font-semibold">Accounts made after opening it ({{ $signups->count() }})</h3>
    @if($signups->isEmpty())
      <p class="text-sm text-gray-500">None yet. An account counts here when it is made after opening this link, within the 90 days the site keeps where visitors came from (not for visitors from the UK, the EEA or Switzerland).</p>
    @else
      <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
        <table class="w-full text-sm">
          <thead class="bg-gray-50 text-gray-600 dark:bg-white/5 dark:text-gray-300">
            <tr>
              <th class="px-4 py-3 text-start font-semibold">Member</th>
              <th class="px-4 py-3 text-start font-semibold">Account made (Saudi time)</th>
              <th class="px-4 py-3 text-start font-semibold">Paid since (less refunds)</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100 dark:divide-white/5">
            @foreach($signups as $signup)
              <tr>
                <td class="px-4 py-3">
                  @if($signup->user)
                    <a class="font-semibold text-primary-600" href="{{ \App\Filament\Resources\UserResource::getUrl('view', ['record' => $signup->user]) }}">{{ $signup->user->name }}</a>
                    <div class="text-gray-500">{{ $signup->user->email }}</div>
                  @else — @endif
                </td>
                <td class="px-4 py-3">{{ \App\Support\VoiceRatingStats::time($signup->created_at) }}</td>
                <td class="px-4 py-3 font-semibold">{{ \App\Services\Acquisition\SourceReport::money($paid[(int) $signup->user_id] ?? []) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </div>
</div>
