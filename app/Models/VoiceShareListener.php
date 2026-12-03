<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person who played a shared voice, with how often (App\Services\Sharing\VoiceShares::played).
 * listener: "u:<id>" for a member, else a keyed hash of the visitor's connection and browser.
 */
class VoiceShareListener extends Model
{
    public $timestamps = false;

    protected $fillable = ['voice_share_id', 'listener', 'user_id', 'plays', 'first_played_at', 'last_played_at'];

    protected function casts(): array
    {
        return [
            'voice_share_id' => 'integer',
            'user_id' => 'integer',
            'plays' => 'integer',
            'first_played_at' => 'datetime',
            'last_played_at' => 'datetime',
        ];
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(VoiceShare::class, 'voice_share_id');
    }
}
