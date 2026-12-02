<?php

namespace App\Support;

use App\Models\User;
use App\Models\VoiceRating;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Every number the admin shows about "Did this sound right?" (Content → Voice ratings) and the
 * every-two-days check prints (scripts/support/voice_ratings_check.php), worked out in one place,
 * so the two always agree.
 *
 * Counted: ratings standing now (a thumb given), by members. Not counted: the site's staff (admin
 * accounts) and its test members (config services.voice_ratings.test_members): their taps are
 * listed, marked "Staff / test", and left out of every total.
 */
final class VoiceRatingStats
{
    /** Fewer ratings than this and a dialect row says little: it is greyed and listed last. */
    public const ENOUGH = 10;

    /** @var list<int>|null */
    private static ?array $staff = null;

    /** Admin accounts and test members: their ratings are never counted. @return list<int> */
    public static function staffIds(): array
    {
        if (self::$staff !== null) {
            return self::$staff;
        }
        $tests = array_map('intval', array_filter(preg_split('/[\s,]+/', (string) config('services.voice_ratings.test_members', '')) ?: []));
        $admins = rescue(fn () => User::query()->where('is_admin', true)->pluck('id')->map(fn ($id) => (int) $id)->all(), [], false);

        return self::$staff = array_values(array_unique(array_merge($admins, $tests)));
    }

    public static function forget(): void
    {
        self::$staff = null;
    }

    public static function isStaff(?int $userId): bool
    {
        return $userId !== null && in_array($userId, self::staffIds(), true);
    }

    /** Ratings that count: a thumb given, by a member who is not staff. */
    public static function counted(?int $days = null): Builder
    {
        $query = VoiceRating::query()->whereNotNull('rating')->whereNotIn('user_id', self::staffIds() ?: [0]);

        return $days !== null ? $query->where('rated_at', '>=', now()->subDays($days)) : $query;
    }

    /**
     * The whole picture for a period: the four figures, what was off, each dialect and voice from
     * the worst rated, where the voices were made, and paid against free.
     *
     * @return array{total:int, up:int, down:int, right_percent:?int, members:int, paid_members:int, demo_members:int,
     *     with_note:int, reasons:array<string,int>, no_reason:int, top_problem:?string, rows:list<array<string,mixed>>,
     *     made_in:array<string,array{rated:int,down:int}>}
     */
    public static function summary(int $days = 30): array
    {
        $ratings = self::counted($days)->get();

        return self::from($ratings);
    }

    /** @param  Collection<int, VoiceRating>  $ratings */
    public static function from(Collection $ratings): array
    {
        $total = $ratings->count();
        $up = $ratings->where('rating', VoiceRating::UP)->count();
        $down = $ratings->where('rating', VoiceRating::DOWN);
        $reasons = [];
        foreach (VoiceRating::REASONS as $reason) {
            $reasons[$reason] = $down->where('reason', $reason)->count();
        }
        $noReason = $down->whereNull('reason')->count();

        // The most reported problem: a reason and the dialect it was given for, counted together.
        $pairs = $down->whereNotNull('reason')->countBy(fn (VoiceRating $r): string => $r->reason.'|'.$r->group())->sortDesc();
        $top = null;
        if ($pairs->isNotEmpty()) {
            [$reason, $group] = explode('|', (string) $pairs->keys()->first(), 2);
            $top = VoiceRating::reasonLabel($reason).' · '.VoiceRatingLabels::groupLabel($group).' ('.$pairs->first().')';
        } elseif ($noReason > 0) {
            $top = 'No reason given ('.$noReason.')';
        }

        $rows = $ratings->groupBy(fn (VoiceRating $r): string => $r->group().'|'.VoiceRatingLabels::voice($r))
            ->map(function (Collection $set, string $key): array {
                [$group, $voice] = explode('|', $key, 2);
                $n = $set->count();
                $downs = $set->where('rating', VoiceRating::DOWN);

                return [
                    'dialect' => VoiceRatingLabels::groupLabel($group),
                    'voice' => $voice,
                    'rated' => $n,
                    'up' => $set->where('rating', VoiceRating::UP)->count(),
                    'down' => $downs->count(),
                    'right' => (int) round($set->where('rating', VoiceRating::UP)->count() * 100 / max(1, $n)),
                    'wrong_dialect' => $downs->where('reason', 'wrong_dialect')->count(),
                    'mispronounced' => $downs->where('reason', 'mispronounced')->count(),
                    'robotic' => $downs->where('reason', 'robotic')->count(),
                    'other' => $downs->where('reason', 'other')->count(),
                    'no_reason' => $downs->whereNull('reason')->count(),
                    'few' => $n < self::ENOUGH,
                ];
            })
            ->sortBy(fn (array $row): array => [$row['few'] ? 1 : 0, $row['right'], -$row['rated']])
            ->values()->all();

        $madeIn = $ratings->groupBy(fn (VoiceRating $r): string => VoiceRatingLabels::madeIn($r))
            ->map(fn (Collection $set): array => ['rated' => $set->count(), 'down' => $set->where('rating', VoiceRating::DOWN)->count()])
            ->all();

        return [
            'total' => $total,
            'up' => $up,
            'down' => $down->count(),
            'right_percent' => $total > 0 ? (int) round($up * 100 / $total) : null,
            'members' => $ratings->pluck('user_id')->unique()->count(),
            'paid_members' => $ratings->where('paid', true)->pluck('user_id')->unique()->count(),
            'demo_members' => $ratings->where('paid', false)->where('clip_kind', VoiceRating::KIND_DEMO)->pluck('user_id')->unique()->count(),
            'with_note' => $down->whereNotNull('note')->count(),
            'reasons' => $reasons,
            'no_reason' => $noReason,
            'top_problem' => $top,
            'rows' => $rows,
            'made_in' => $madeIn,
        ];
    }

    /** A member's own ratings standing now, all time: up, down, and their main problem. */
    public static function member(User $user): array
    {
        $ratings = VoiceRating::query()->where('user_id', $user->id)->whereNotNull('rating')->get();
        $down = $ratings->where('rating', VoiceRating::DOWN);
        $top = $down->whereNotNull('reason')->countBy('reason')->sortDesc();
        $noReason = $down->whereNull('reason')->count();
        $latest = $ratings->sortByDesc('rated_at')->first();

        return [
            'rated' => $ratings->count(),
            'up' => $ratings->where('rating', VoiceRating::UP)->count(),
            'down' => $down->count(),
            'main_problem' => $top->isNotEmpty()
                ? VoiceRating::reasonLabel((string) $top->keys()->first()).' ('.$top->first().')'
                : ($noReason > 0 ? 'No reason given ('.$noReason.')' : null),
            'paid' => (bool) $latest?->paid,
            'type' => self::isStaff((int) $user->id)
                ? 'Staff / test'
                : VoiceRatingLabels::memberType($latest, $ratings->contains('clip_kind', VoiceRating::KIND_DEMO)),
        ];
    }

    /** Members whose latest rating was given while paying (the Paid tab, as the badge reads). @return list<int> */
    public static function paidNow(): array
    {
        return VoiceRating::query()->whereNotNull('rating')->orderBy('rated_at')->orderBy('id')->get(['user_id', 'paid'])
            ->groupBy('user_id')->filter(fn (Collection $set): bool => (bool) $set->last()->paid)
            ->keys()->map(fn ($id) => (int) $id)->values()->all();
    }

    /** A time as the owner reads it: Saudi time. */
    public static function time(?\DateTimeInterface $at, string $format = 'j M Y, H:i'): string
    {
        return $at ? Carbon::parse($at)->setTimezone('Asia/Riyadh')->format($format) : '—';
    }

    /**
     * The every-two-days check's report (scripts/support/voice_ratings_check.php): the same
     * numbers as the admin, as text. Counts, ids and the page's own reasons only: never a
     * member's note or the text of their voice.
     */
    public static function report(int $days = 7): string
    {
        $out = '';
        $since = now()->subDays($days);
        $line = function (string $label, $value) use (&$out): void {
            $out .= '  '.str_pad($label, 44).$value."\n";
        };
        $share = fn (int $part, int $all): string => $all > 0 ? $part.' ('.round(100 * $part / $all).'%)' : (string) $part;

        // The same numbers as Content → Voice ratings (App\Support\VoiceRatingStats): members only.
        $ratings = VoiceRatingStats::counted($days)->orderBy('rated_at')->get();
        $s = VoiceRatingStats::from($ratings);
        $down = $ratings->where('rating', VoiceRating::DOWN);
        $staff = VoiceRating::query()->whereNotNull('rating')->where('rated_at', '>=', $since)->whereIn('user_id', VoiceRatingStats::staffIds() ?: [0])->count();

        $out .= "== The last {$days} day(s), members only ==\n";
        $line('Voices rated', $s['total']);
        $line('Sounds right', $share($s['up'], $s['total']));
        $line("Doesn't sound right", $share($s['down'], $s['total']));
        $line('Members who rated', $s['members']);
        $line('  of them paying when they rated', $s['paid_members']);
        $line('  free, from the demo', $s['demo_members']);
        $line('With a note left', $s['with_note']);
        $line('Most reported problem', $s['top_problem'] ?? '—');
        $line('Left out: staff and test accounts', $staff.' rating(s)');

        $out .= "\n== What was off ==\n";
        foreach (VoiceRating::REASONS as $reason) {
            $line(VoiceRating::reasonLabel($reason), $share($s['reasons'][$reason], $s['down']));
        }
        $line('No reason given', $share($s['no_reason'], $s['down']));

        $out .= "\n== By dialect and voice, worst first (rows under ".VoiceRatingStats::ENOUGH." ratings marked *) ==\n";
        foreach ($s['rows'] as $row) {
            $why = collect(['wrong_dialect' => 'Wrong dialect', 'mispronounced' => 'Mispronounced word', 'robotic' => 'Sounds robotic', 'other' => 'Something else', 'no_reason' => 'no reason'])
                ->filter(fn ($label, $key) => $row[$key] > 0)->map(fn ($label, $key) => $label.' '.$row[$key])->implode(', ');
            $line(($row['few'] ? '* ' : '').mb_strimwidth($row['dialect'].' / '.$row['voice'], 0, 40, '…'), $row['rated'].' rated, '.$row['right'].'% right'.($why !== '' ? ' | '.$why : ''));
        }

        $out .= "\n== Where the voices were made ==\n";
        foreach ($s['made_in'] as $place => $n) {
            $line($place, $n['rated'].' rated, '.$share($n['down'], $n['rated']).' down');
        }

        $out .= "\n== Every voice rated down (ids only, never a note or a text) ==\n";
        foreach ($down as $r) {
            $out .= '  '.$r->clip_kind.' #'.$r->clip_id
                .' | '.VoiceRatingLabels::group($r).' / '.VoiceRatingLabels::voice($r)
                .' | '.($r->reason ? VoiceRating::reasonLabel($r->reason) : 'no reason')
                .' | '.VoiceRatingLabels::madeIn($r)
                .($r->translated ? ' | translated' : '')
                .' | member '.$r->user_id.($r->paid ? ' (paid '.$r->plan_slug.')' : ' (free)')
                .($r->note ? ' | note left' : '')
                .' | '.VoiceRatingStats::time($r->rated_at, 'Y-m-d H:i')." Saudi time\n";
        }
        if ($down->isEmpty()) {
            $out .= "  none\n";
        }

        return $out;
    }
}
