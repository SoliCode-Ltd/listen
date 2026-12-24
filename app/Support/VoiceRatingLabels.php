<?php

namespace App\Support;

use App\Models\DesignedVoice;
use App\Models\User;
use App\Models\VoiceRating;
use App\Models\VoiceRatingEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;

/**
 * How the admin names what a rating was about (Content → Voice ratings, Audio Generations and the
 * demo's Voice Generations): the dialect or what stands for it, who rated, and the thumb.
 */
final class VoiceRatingLabels
{
    /** Whether the ratings can be read here (their tables, on the day this is deployed). */
    public static function ready(): bool
    {
        return rescue(fn (): bool => Schema::hasTable('voice_ratings') && Schema::hasTable('voice_rating_events'), false, false);
    }

    /** "Saudi (Najdi)", "Dialogue", "Member's own voice", "Auto" or "No dialect". */
    public static function group(VoiceRating $rating): string
    {
        return self::groupLabel($rating->group());
    }

    public static function groupLabel(string $group): string
    {
        return match ($group) {
            'dialogue' => 'Dialogue',
            'own_voice' => "Member's own voice",
            'auto' => 'Auto',
            'none' => 'No dialect',
            default => VoicePreviews::label($group, false),
        };
    }

    /** "Zephyr", or "Zephyr + Kore" for a dialogue. */
    public static function voice(VoiceRating $rating): string
    {
        if ($rating->is_dialogue && is_array($rating->dialogue_voices) && $rating->dialogue_voices !== []) {
            return implode(' + ', array_map(fn (string $v): string => self::voiceName($v), array_unique($rating->dialogue_voices)));
        }

        return $rating->is_own_voice ? 'Own voice' : self::voiceName((string) $rating->voice_name);
    }

    private static function voiceName(string $voice): string
    {
        if (DesignedVoice::isKey($voice)) {
            return 'Own voice';
        }
        $meta = $voice !== '' ? VoiceCatalog::voiceMeta($voice) : null;

        return is_array($meta) && ! empty($meta['label']) ? (string) $meta['label'] : ($voice !== '' ? $voice : '—');
    }

    /** Where the voice was made: "Studio", "iPhone app", "Demo · website" … */
    public static function madeIn(VoiceRating $rating): string
    {
        return $rating->clip_kind === VoiceRating::KIND_DEMO
            ? 'Demo · '.strtolower(GenerationSource::demoLabel($rating->made_in))
            : GenerationSource::label($rating->made_in);
    }

    /** "Paid · Creator", "Free · demo" or "Free", from the member's latest rating. */
    public static function memberType(?VoiceRating $latest, bool $usedDemo = false): string
    {
        if ($latest && $latest->paid) {
            return 'Paid · '.ucwords(str_replace(['_', '-'], ' ', (string) $latest->plan_slug));
        }

        return $usedDemo ? 'Free · demo' : 'Free';
    }

    public static function memberTypeColor(string $type): string
    {
        return match (true) {
            str_starts_with($type, 'Staff') => 'gray',
            str_starts_with($type, 'Paid') => 'primary',
            str_contains($type, 'demo') => 'info',
            default => 'gray',
        };
    }

    public static function thumb(?string $value): string
    {
        return match ($value) {
            VoiceRating::UP => 'Sounds right',
            VoiceRating::DOWN => "Doesn't sound right",
            default => 'Not rated',
        };
    }

    public static function thumbColor(?string $value): string
    {
        return match ($value) {
            VoiceRating::UP => 'success',
            VoiceRating::DOWN => 'danger',
            default => 'gray',
        };
    }

    /** The studio's own thumb, as a small icon. */
    public static function icon(string $value, int $size = 15): string
    {
        $path = $value === VoiceRating::UP
            ? 'M7 11v9H4v-9h3zm0 0 4-7c1.2 0 2 .9 2 2v3h5a2 2 0 0 1 2 2.3l-1.2 7A2 2 0 0 1 16.8 20H7'
            : 'M17 13V4h3v9h-3zm0 0-4 7c-1.2 0-2-.9-2-2v-3H6a2 2 0 0 1-2-2.3l1.2-7A2 2 0 0 1 7.2 4H17';

        return '<svg viewBox="0 0 24 24" width="'.$size.'" height="'.$size.'" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="'.$path.'"/></svg>';
    }

    /** One thumb in a coloured pill, with a count or a word beside it. */
    public static function pill(string $value, string|int|null $text = null): string
    {
        $colors = $value === VoiceRating::UP
            ? 'background:rgba(22,163,74,.12);color:rgb(21,128,61)'
            : 'background:rgba(220,38,38,.1);color:rgb(185,28,28)';
        $label = $value === VoiceRating::UP ? 'Sounds right' : "Doesn't sound right";

        return '<span title="'.e($label).'" style="display:inline-flex;align-items:center;gap:.3rem;padding:.15rem .55rem;border-radius:999px;font-weight:600;font-size:.8rem;line-height:1.5;'.$colors.'">'
            .self::icon($value, 13).($text !== null && $text !== '' ? '<span>'.e((string) $text).'</span>' : '').'</span>';
    }

    /** "[up 3] [down 1]": a member's thumbs as they stand. */
    public static function thumbsHtml(int $up, int $down): HtmlString
    {
        return new HtmlString('<span style="display:inline-flex;gap:.35rem;white-space:nowrap">'.self::pill(VoiceRating::UP, $up).self::pill(VoiceRating::DOWN, $down).'</span>');
    }

    /** A voice's rating: its thumb and, when thumbs down, the reason. */
    public static function ratingHtml(?VoiceRating $rating): ?HtmlString
    {
        if (! $rating || $rating->rating === null) {
            return null;
        }

        return new HtmlString(self::pill($rating->rating, $rating->rating === VoiceRating::DOWN && $rating->reason ? VoiceRating::reasonLabel($rating->reason) : null));
    }

    /** Audio Generations and the demo's voices, by the member's rating: up, down or none. */
    public static function filter(Builder $query, ?string $value): Builder
    {
        if (blank($value) || ! self::ready()) {
            return $query;
        }

        return $value === 'none'
            ? $query->whereDoesntHave('voiceRating', fn (Builder $r): Builder => $r->whereNotNull('rating'))
            : $query->whereHas('voiceRating', fn (Builder $r): Builder => $r->where('rating', $value));
    }

    /** A voice's page in the admin: the rating, what was off, the note and each change. */
    public static function summaryHtml(?VoiceRating $rating): HtmlString
    {
        if (! $rating || $rating->rating === null) {
            return new HtmlString('<span class="text-gray-500">Not rated</span>');
        }
        $rating->loadMissing(['events', 'user:id,name,email']);
        $rows = [
            'Rating' => self::pill($rating->rating, self::thumb($rating->rating)),
            'Reason' => e($rating->rating === VoiceRating::DOWN ? ($rating->reason ? VoiceRating::reasonLabel($rating->reason) : 'No reason given') : '—'),
            'Note' => $rating->note ? '<span dir="auto">'.e($rating->note).'</span>' : '—',
            'By' => e(trim(($rating->user?->name ?? '').' · '.(VoiceRatingStats::isStaff($rating->user_id) ? 'Staff / test' : self::memberType($rating, $rating->clip_kind === VoiceRating::KIND_DEMO)), ' ·')),
            'History (Saudi time)' => $rating->events->map(fn (VoiceRatingEvent $e): string => e(VoiceRatingStats::time($e->created_at, 'j M, H:i').' · '.$e->label()))->implode('<br>'),
        ];
        $html = '<dl class="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-5">';
        foreach ($rows as $label => $value) {
            $html .= '<div><dt class="text-gray-500">'.$label.'</dt><dd class="mt-1 font-semibold">'.$value.'</dd></div>';
        }

        return new HtmlString($html.'</dl>');
    }

    /** The member's ratings, newest first, with their history, for their page. */
    public static function forMember(User $user)
    {
        return VoiceRating::query()->with(['events', 'audio:id,user_sequence_number,audio_path', 'demo:id,audio_path'])
            ->where('user_id', $user->id)->whereNotNull('rating')->latest('rated_at')->get();
    }
}
