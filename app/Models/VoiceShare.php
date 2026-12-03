<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A link to one voice a member made, which anyone holding it can open and play
 * (App\Services\Sharing\VoiceShares). /{locale}/s/{token}.
 */
class VoiceShare extends Model
{
    public const KIND_AUDIO = 'audio';

    public const KIND_DEMO = 'demo';

    protected $fillable = [
        'token', 'clip_kind', 'clip_id', 'user_id', 'locale',
        'voice_name', 'language', 'dialect', 'avatar', 'is_own_voice', 'is_dialogue', 'duration_seconds',
        'plays', 'signups', 'last_played_at', 'expires_at', 'stopped_at',
        'opens', 'last_opened_at', 'copies', 'sheet_shares', 'file_sends',
    ];

    protected function casts(): array
    {
        return [
            'clip_id' => 'integer',
            'user_id' => 'integer',
            'is_own_voice' => 'boolean',
            'is_dialogue' => 'boolean',
            'duration_seconds' => 'integer',
            'plays' => 'integer',
            'signups' => 'integer',
            'last_played_at' => 'datetime',
            'expires_at' => 'datetime',
            'stopped_at' => 'datetime',
            'opens' => 'integer',
            'last_opened_at' => 'datetime',
            'copies' => 'integer',
            'sheet_shares' => 'integer',
            'file_sends' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function listeners(): HasMany
    {
        return $this->hasMany(VoiceShareListener::class);
    }

    public function signupRows(): HasMany
    {
        return $this->hasMany(VoiceShareSignup::class);
    }

    /** Not stopped and not past its end (the voice itself is checked by VoiceShares::open). */
    public function isLive(): bool
    {
        return $this->stopped_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
