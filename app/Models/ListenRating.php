<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member's rating of Listen itself (App\Support\Ratings\ListenRatings): the stars and the
 * optional comment they gave in the studio, one row per member. Content → Listen ratings.
 */
class ListenRating extends Model
{
    protected $fillable = [
        'user_id', 'stars', 'comment', 'asked_times', 'asked_at', 'rated_at',
        'left_out_at', 'featured_at', 'locale', 'plan_slug', 'made_in',
    ];

    protected function casts(): array
    {
        return [
            'stars' => 'integer',
            'asked_times' => 'integer',
            'asked_at' => 'datetime',
            'rated_at' => 'datetime',
            'left_out_at' => 'datetime',
            'featured_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Answered: the stars were given. */
    public function scopeRated(Builder $query): Builder
    {
        return $query->whereNotNull('stars');
    }

    /**
     * "Mona A.": the first name and the family name's first letter, as the home page shows a
     * member beside their comment. Never the whole name, never the email.
     */
    public function publicName(): string
    {
        $parts = preg_split('/\s+/u', trim((string) $this->user?->name)) ?: [];
        $first = (string) ($parts[0] ?? '');
        // An email typed as a name, or nothing: no name is shown.
        if ($first === '' || str_contains($first, '@')) {
            return '';
        }
        $last = count($parts) > 1 ? mb_strtoupper(mb_substr((string) end($parts), 0, 1)).'.' : '';

        return trim(mb_substr($first, 0, 24).' '.$last);
    }
}
