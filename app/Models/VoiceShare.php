<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A link to one voice a member made, which anyone holding it can open and play
 * (App\Services\Sharing\VoiceShares). /{locale}/s/{token}. Made by the member, or by an admin
 * from Audio Generations (made_by). An admin can also make one to a voice sample of the site's
 * own (KIND_SAMPLE, a VoiceSample: Voice samples → Share link), for emails and messages.
 */
class VoiceShare extends Model
{
    public const KIND_AUDIO = 'audio';

    public const KIND_DEMO = 'demo';

    /** One of the site's own voice samples (VoiceSample): only an admin makes its link. */
    public const KIND_SAMPLE = 'sample';

    protected $fillable = [
        'token', 'clip_kind', 'clip_id', 'user_id', 'made_by', 'locale',
        'voice_name', 'language', 'dialect', 'avatar', 'is_own_voice', 'is_dialogue', 'duration_seconds',
        'plays', 'signups', 'last_played_at', 'expires_at', 'stopped_at',
        'opens', 'last_opened_at', 'copies', 'sheet_shares', 'file_sends',
    ];

    protected function casts(): array
    {
        return [
            'clip_id' => 'integer',
            'user_id' => 'integer',
            'made_by' => 'integer',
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

    /** The admin who made the link (Audio Generations → Share link); null when the member made it. */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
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
