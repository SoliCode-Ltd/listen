<?php

namespace App\Services\Ratings;

use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\User;
use App\Models\VoiceRating;
use App\Models\VoiceRatingEvent;
use App\Services\PlanAccessService;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Did this sound right?" on a voice a member made: in the studio (the player that opens once
 * it is made, and its card in History) or in the free demo. One rating per voice, as it stands
 * now (VoiceRating), and every change in its history (VoiceRatingEvent). Only the member who made
 * the voice can rate it, and only once it is made.
 *
 * What the voice and the member were when rated is kept with it (dialect, voice, two-voice
 * dialogue, own voice, where it was made, plan, paid or not), so the admin reads the same after
 * the voice is deleted or the member changes plan.
 *
 * The note is the member's own words: it is kept here and never written to the logs.
 */
final class VoiceRatings
{
    /** Taps this close together are one change in the history, not several. */
    public const MERGE_SECONDS = 8;

    /** @var array<string, array<int, array{value: ?string, reason: ?string, note: ?string}|null>> */
    private array $known = [];

    /**
     * The member's tap. $value: "up", "down", or null to take the rating back. A reason and a
     * note go with "down" only. $seq is the page's count of taps on this voice: one older than
     * the last counted (arriving late) changes nothing.
     *
     * @throws ModelNotFoundException not this member's voice
     * @throws DomainException the voice is not made (yet), or another tap is being saved
     */
    public function rate(User $user, string $kind, int $clipId, ?string $value, ?string $reason = null, ?string $note = null, int $seq = 0): VoiceRating
    {
        $clip = $this->ownedClip($user, $kind, $clipId);

        try {
            return Cache::lock("voice-rating:{$kind}:{$clipId}", 10)->block(5, function () use ($user, $kind, $clipId, $clip, $value, $reason, $note, $seq): VoiceRating {
                return DB::transaction(function () use ($user, $kind, $clipId, $clip, $value, $reason, $note, $seq): VoiceRating {
                    $rating = VoiceRating::query()->where('clip_kind', $kind)->where('clip_id', $clipId)->lockForUpdate()->first()
                        ?? new VoiceRating(['clip_kind' => $kind, 'clip_id' => $clipId] + $this->snapshot($kind, $clip));

                    if ($rating->exists && $seq > 0 && $seq <= (int) $rating->client_seq) {
                        return $rating;
                    }

                    $before = ['rating' => $rating->rating, 'reason' => $rating->reason, 'note' => $rating->note];
                    $note = $note !== null ? trim($note) : null;
                    [$newRating, $newReason, $newNote] = match ($value) {
                        VoiceRating::UP => [VoiceRating::UP, null, null],
                        VoiceRating::DOWN => [
                            VoiceRating::DOWN,
                            $reason ?? ($before['rating'] === VoiceRating::DOWN ? $before['reason'] : null),
                            ($note !== null && $note !== '') ? $note : ($before['rating'] === VoiceRating::DOWN ? $before['note'] : null),
                        ],
                        default => [null, null, null],
                    };

                    $rating->fill([
                        'user_id' => $user->id,
                        'rating' => $newRating,
                        'reason' => $newReason,
                        'note' => $newNote,
                        'client_seq' => max((int) $rating->client_seq, $seq),
                        'rated_at' => now(),
                        'locale' => app()->getLocale(),
                    ] + $this->member($user));
                    $rating->save();

                    $this->record($rating, $user, $before);
                    $this->known[$kind][$clipId] = $rating->forPage();

                    return $rating;
                });
            });
        } catch (LockTimeoutException) {
            throw new DomainException('Another rating of this voice is being saved.');
        }
    }

    /**
     * The member's ratings of these voices, for the page: id => rating (or null). Nothing at all
     * when the ratings cannot be read (their tables not there yet on the day this is deployed).
     *
     * @param  list<int>  $ids
     * @return array<int, array{value: ?string, reason: ?string, note: ?string}|null>
     */
    public function forPage(string $kind, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $missing = array_values(array_diff($ids, array_keys($this->known[$kind] ?? [])));
        if ($missing !== []) {
            $found = rescue(fn () => VoiceRating::query()->where('clip_kind', $kind)->whereIn('clip_id', $missing)->get()
                ->mapWithKeys(fn (VoiceRating $r): array => [(int) $r->clip_id => $r->forPage()])->all(), [], false);
            foreach ($missing as $id) {
                $this->known[$kind][$id] = $found[$id] ?? null;
            }
        }

        return array_intersect_key($this->known[$kind] ?? [], array_flip($ids));
    }

    public function forClip(string $kind, int $id): ?array
    {
        return $this->forPage($kind, [$id])[$id] ?? null;
    }

    /**
     * The member's own voice, made and playable.
     *
     * @throws ModelNotFoundException
     * @throws DomainException
     */
    private function ownedClip(User $user, string $kind, int $id): AudioGeneration|DemoVoiceGeneration
    {
        if ($kind === VoiceRating::KIND_DEMO) {
            $clip = DemoVoiceGeneration::query()->where('id', $id)->where('user_id', $user->id)->firstOrFail();
            if (trim((string) $clip->audio_path) === '') {
                throw new DomainException('This voice is not made.');
            }

            return $clip;
        }

        $clip = AudioGeneration::query()->with('textItem:id,source_type')->where('id', $id)->where('user_id', $user->id)->firstOrFail();
        if (trim((string) $clip->audio_path) === '' || in_array(strtolower((string) $clip->status), ['failed', 'processing', 'queued', 'pending'], true)) {
            throw new DomainException('This voice is not made yet.');
        }

        return $clip;
    }

    /** @return array<string, mixed> what the voice was made with */
    private function snapshot(string $kind, AudioGeneration|DemoVoiceGeneration $clip): array
    {
        if ($clip instanceof DemoVoiceGeneration) {
            $metadata = is_array($clip->metadata) ? $clip->metadata : [];

            return [
                'dialect' => $this->dialectOf($clip->dialect),
                'language' => $clip->target_language,
                'voice_name' => $clip->voice_name,
                'voice_tier' => $clip->voice_tier,
                'is_dialogue' => false,
                'is_own_voice' => false,
                'translated' => (bool) $clip->translate && $clip->source_language && $clip->source_language !== $clip->target_language,
                'made_in' => $metadata['made_in'] ?? null,
            ];
        }

        $snapshot = is_array($clip->settings_snapshot) ? $clip->settings_snapshot : [];
        $dialogue = (bool) ($snapshot['is_dialogue'] ?? $clip->is_dialogue);
        $speakers = $snapshot['dialogue_speakers'] ?? (is_array($clip->dialogue_metadata) ? ($clip->dialogue_metadata['speakers'] ?? null) : null);
        $voiceName = (string) ($snapshot['voice_name'] ?? $clip->voice_name ?? '');

        return [
            'dialect' => $this->dialectOf($snapshot['dialect'] ?? $clip->dialect),
            'language' => $clip->target_language,
            'voice_name' => $voiceName !== '' ? $voiceName : null,
            'voice_tier' => $clip->voice_tier,
            'is_dialogue' => $dialogue,
            'dialogue_voices' => $dialogue && is_array($speakers)
                ? array_values(array_filter(array_map(fn ($s): ?string => is_array($s) ? (string) ($s['voice'] ?? '') ?: null : null, $speakers)))
                : null,
            'is_own_voice' => str_starts_with($voiceName, 'cloned_') || str_starts_with($voiceName, 'designed_'),
            'translated' => (bool) $clip->translate && $clip->source_language && $clip->source_language !== $clip->target_language,
            'made_in' => $clip->textItem?->source_type,
        ];
    }

    private function dialectOf(mixed $dialect): ?string
    {
        $dialect = trim((string) $dialect);

        return $dialect === '' ? null : substr($dialect, 0, 16);
    }

    /** @return array{plan_slug: ?string, paid: bool} the member's plan at this moment */
    private function member(User $user): array
    {
        $plan = rescue(fn () => app(PlanAccessService::class)->resolveActivePlanForUserId((int) $user->id), null, false);
        $slug = $plan ? strtolower(trim((string) $plan->slug)) : null;

        return [
            'plan_slug' => $slug,
            'paid' => $plan !== null && ((int) $plan->price_cents > 0 || ($slug !== null && $slug !== '' && $slug !== 'free')),
        ];
    }

    /**
     * The changes this tap made, in the history. Quick changes of mind (a thumb, then the other
     * within a few seconds) and quick changes of reason are one change, not a trail of them.
     *
     * @param  array{rating: ?string, reason: ?string, note: ?string}  $before
     */
    private function record(VoiceRating $rating, User $user, array $before): void
    {
        $changes = [];
        if ($rating->rating !== $before['rating']) {
            $changes[] = $rating->rating === null ? VoiceRatingEvent::CLEARED : $rating->rating;
        }
        if ($rating->reason !== null && $rating->reason !== $before['reason']
            && VoiceRatingEvent::query()->where('voice_rating_id', $rating->id)->where('action', VoiceRatingEvent::REASON)->latest('id')->value('reason') !== $rating->reason) {
            $changes[] = VoiceRatingEvent::REASON;
        }
        if ($rating->note !== null && $rating->note !== $before['note']) {
            $changes[] = VoiceRatingEvent::NOTE;
        }

        $thumbs = [VoiceRatingEvent::UP, VoiceRatingEvent::DOWN, VoiceRatingEvent::CLEARED];
        foreach ($changes as $action) {
            $last = VoiceRatingEvent::query()->where('voice_rating_id', $rating->id)->latest('id')->first();
            $recent = $last && $last->created_at && $last->created_at->gt(now()->subSeconds(self::MERGE_SECONDS));
            $sameKind = $last && (in_array($action, $thumbs, true) ? in_array($last->action, $thumbs, true) : $last->action === $action);
            $values = ['action' => $action, 'rating' => $rating->rating, 'reason' => $action === VoiceRatingEvent::REASON ? $rating->reason : null, 'note' => $action === VoiceRatingEvent::NOTE ? $rating->note : null];

            if ($recent && $sameKind) {
                $last->fill($values)->save();
                if (in_array($action, $thumbs, true)) {
                    // Back where it was before this quick change (the thumb taken back and given
                    // again, or swapped and swapped back): the change leaves nothing to say.
                    $before = VoiceRatingEvent::query()->where('voice_rating_id', $rating->id)->where('id', '<', $last->id)
                        ->whereIn('action', $thumbs)->latest('id')->value('action');
                    if ($before === $action || ($before === null && $action === VoiceRatingEvent::CLEARED)) {
                        $last->delete();
                    }
                }

                continue;
            }

            VoiceRatingEvent::create(['voice_rating_id' => $rating->id, 'user_id' => $user->id] + $values);
        }
    }
}
