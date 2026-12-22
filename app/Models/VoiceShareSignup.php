<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An account made after opening a shared voice's link (App\Services\Sharing\VoiceShares::signedUp). */
class VoiceShareSignup extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['voice_share_id', 'user_id'];

    protected function casts(): array
    {
        return ['voice_share_id' => 'integer', 'user_id' => 'integer'];
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(VoiceShare::class, 'voice_share_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
