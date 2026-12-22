<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change to a voice's rating: up, down, cleared, a reason or a note (VoiceRating::events). */
class VoiceRatingEvent extends Model
{
    public const UP = 'up';

    public const DOWN = 'down';

    public const CLEARED = 'cleared';

    public const REASON = 'reason';

    public const NOTE = 'note';

    protected $fillable = ['voice_rating_id', 'user_id', 'action', 'rating', 'reason', 'note'];

    public function voiceRating(): BelongsTo
    {
        return $this->belongsTo(VoiceRating::class);
    }

    /** "Thumbs down", "Thumbs up", "Reason: Wrong dialect", "Note added", "Taken back". */
    public function label(): string
    {
        return match ($this->action) {
            self::UP => 'Thumbs up',
            self::DOWN => 'Thumbs down',
            self::CLEARED => 'Taken back',
            self::REASON => 'Reason: '.VoiceRating::reasonLabel($this->reason).($this->note ? ', with a note' : ''),
            self::NOTE => 'Note added',
            default => (string) $this->action,
        };
    }
}
