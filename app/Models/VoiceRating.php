<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A member's "Did this sound right?" on one voice they made, as it stands now
 * (App\Services\Ratings\VoiceRatings). Its changes are in events(). Content → Voice ratings.
 */
class VoiceRating extends Model
{
    public const KIND_AUDIO = 'audio';

    public const KIND_DEMO = 'demo';

    public const UP = 'up';

    public const DOWN = 'down';

    /** What was off, as the member can say it (lang/*\/ui.php → rating.reasons). */
    public const REASONS = ['wrong_dialect', 'mispronounced', 'robotic', 'other'];

    protected $fillable = [
        'clip_kind', 'clip_id', 'user_id', 'rating', 'reason', 'note',
        'dialect', 'language', 'voice_name', 'voice_tier', 'is_dialogue', 'dialogue_voices',
        'is_own_voice', 'translated', 'made_in', 'plan_slug', 'paid', 'locale', 'rated_at',
    ];

    protected function casts(): array
    {
        return [
            'clip_id' => 'integer',
            'is_dialogue' => 'boolean',
            'dialogue_voices' => 'array',
            'is_own_voice' => 'boolean',
            'translated' => 'boolean',
            'paid' => 'boolean',
            'rated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(VoiceRatingEvent::class)->orderBy('id');
    }

    public function audio(): BelongsTo
    {
        return $this->belongsTo(AudioGeneration::class, 'clip_id');
    }

    public function demo(): BelongsTo
    {
        return $this->belongsTo(DemoVoiceGeneration::class, 'clip_id');
    }

    /**
     * What the page knows of it: the member's own rating, reason and note, and the last reason
     * and note they gave with a thumbs down (kept in the history when they changed to thumbs
     * up), so a thumbs down given again brings them back.
     */
    public function forPage(): ?array
    {
        if ($this->rating === null && $this->reason === null) {
            return null;
        }
        $lastReason = $this->reason;
        $lastNote = $this->note;
        if ($this->rating !== self::DOWN) {
            $events = $this->relationLoaded('events') ? $this->events : $this->events()->get();
            $last = $events->whereIn('action', [VoiceRatingEvent::REASON, VoiceRatingEvent::NOTE])->last();
            $lastReason = $events->where('action', VoiceRatingEvent::REASON)->last()?->reason;
            $lastNote = $last?->note;
        }

        return [
            'value' => $this->rating,
            'reason' => $this->reason,
            'note' => $this->note,
            'last_reason' => $lastReason,
            'last_note' => $lastNote,
        ];
    }

    /** The dialect as the admin groups it: "Dialogue", "Member's own voice", "Auto" or the code. */
    public function group(): string
    {
        return match (true) {
            $this->is_dialogue => 'dialogue',
            $this->is_own_voice => 'own_voice',
            blank($this->dialect) => in_array($this->language, ['ar', 'en'], true) ? 'auto' : 'none',
            default => (string) $this->dialect,
        };
    }

    public static function reasonLabel(?string $reason): string
    {
        return match ($reason) {
            'wrong_dialect' => 'Wrong dialect',
            'mispronounced' => 'Mispronounced word',
            'robotic' => 'Sounds robotic',
            'other' => 'Something else',
            default => '—',
        };
    }
}
