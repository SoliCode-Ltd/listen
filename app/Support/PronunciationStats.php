<?php

namespace App\Support;

use App\Models\AudioGeneration;
use App\Models\Pronunciation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * How much members use their own pronunciations (the «النُطق» button, App\Support\Pronunciations),
 * for Admin → Content → Pronunciations. Nothing is stored for this: it adds up what is already
 * kept, the words members saved (pronunciations) and, on each voice a saved word was in, those
 * words (audio_generations.settings_snapshot → pronounce, written by GenerateAudioJob).
 *
 * Staff and test members (staffIds: admins, the ratings' test members and this feature's own test
 * accounts) are left out of the members' figures and counted apart, so the owner's own tries
 * never read as members using it. A word a member removes
 * is gone, so the words counted are the ones saved now.
 */
class PronunciationStats
{
    /** The admin's day, as its other pages show times. */
    private const ZONE = 'Asia/Riyadh';

    /**
     * @return array{members: int, words: int, words_week: int, voices: array{today: int, week: int, month: int},
     *     voice_members: int, staff: array{words: int, voices: int}}
     */
    public static function totals(): array
    {
        $empty = ['members' => 0, 'words' => 0, 'words_week' => 0, 'voices' => ['today' => 0, 'week' => 0, 'month' => 0],
            'voice_members' => 0, 'staff' => ['words' => 0, 'voices' => 0]];
        if (! self::ready()) {
            return $empty;
        }
        $staff = self::staffIds() ?: [0];
        $words = fn (): Builder => Pronunciation::query()->whereNotIn('user_id', $staff);
        $today = Carbon::now(self::ZONE)->startOfDay()->utc();
        $week = Carbon::now()->subDays(7);
        $month = Carbon::now()->subDays(30);

        // One read of the month's voices that had a saved word, added up per member: the days are
        // told apart in the database, staff from members here.
        $recent = 'sum(case when created_at >= ? then 1 else 0 end)';
        $perMember = self::voices($month)
            ->selectRaw('user_id, count(*) as in_month, '.$recent.' as in_week, '.$recent.' as today', [$week, $today])
            ->groupBy('user_id')
            ->toBase()
            ->get();
        $voices = ['today' => 0, 'week' => 0, 'month' => 0];
        $voiceMembers = 0;
        $staffVoices = 0;
        foreach ($perMember as $row) {
            if (in_array((int) $row->user_id, $staff, true)) {
                $staffVoices += (int) $row->in_month;

                continue;
            }
            $voiceMembers++;
            $voices['today'] += (int) $row->today;
            $voices['week'] += (int) $row->in_week;
            $voices['month'] += (int) $row->in_month;
        }

        return [
            'members' => (int) $words()->distinct()->count('user_id'),
            'words' => (int) $words()->count(),
            'words_week' => (int) $words()->where('created_at', '>=', $week)->count(),
            'voices' => $voices,
            'voice_members' => $voiceMembers,
            'staff' => [
                'words' => (int) Pronunciation::query()->whereIn('user_id', $staff)->count(),
                'voices' => $staffVoices,
            ],
        ];
    }

    /**
     * Whose use is the team's own: admins and the ratings' test members, and the accounts the
     * button is tried on in "Test accounts only" mode (Pronunciations::testMembers).
     *
     * @return list<int>
     */
    public static function staffIds(): array
    {
        return array_values(array_unique(array_merge(VoiceRatingStats::staffIds(), array_map('intval', Pronunciations::testMembers()))));
    }

    /** The voices made since then that had one of the member's saved words in their text. */
    public static function voices(\DateTimeInterface $since): Builder
    {
        return AudioGeneration::query()
            ->where('created_at', '>=', $since)
            ->whereNotNull('user_id')
            ->whereNotNull('settings_snapshot->pronounce');
    }

    /** Whether this site has the saved words' table yet (between a deploy and its migration it may not). */
    public static function ready(): bool
    {
        return rescue(fn (): bool => Schema::hasTable('pronunciations'), false, false);
    }

    /** Who the button is on for, as Admin → TTS Settings names it. */
    public static function reach(): string
    {
        return match (Pronunciations::mode()) {
            Pronunciations::ON => 'Everyone',
            Pronunciations::ADMINS => 'Admin accounts only',
            Pronunciations::TEST => 'Test accounts only',
            default => 'No one (off)',
        };
    }
}
