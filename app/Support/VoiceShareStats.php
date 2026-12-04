<?php

namespace App\Support;

use App\Models\VoiceShare;
use App\Services\Acquisition\SourceReport;
use App\Services\Sharing\VoiceShares;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind Content → Shared voices (App\Services\Sharing\VoiceShares).
 *
 * A sale from a link: an account made after its member's voice was opened (the link's page among
 * the visits the site keeps for 90 days, VisitSources), that has paid since. Its money is what
 * that account has paid, less refunds, by currency. Members who already had an account when they
 * opened a link are not counted as its sales.
 */
final class VoiceShareStats
{
    /**
     * Per link: the accounts made after opening it that have paid, and their money.
     *
     * @param  list<int>|Builder  $shareIds  the links, or a query of them (select id)
     * @return array<int, array{paying: int, money: array<string, int>}>
     */
    public static function sales(array|Builder $shareIds): array
    {
        if ($shareIds === [] || ! VoiceShares::statsReady()) {
            return [];
        }

        $sales = [];
        foreach (DB::table('voice_share_signups as s')
            ->join('payments as p', 'p.user_id', '=', 's.user_id')
            ->whereIn('s.voice_share_id', $shareIds)
            ->selectRaw('s.voice_share_id, s.user_id, p.currency, SUM(p.amount_minor) as amount, SUM(p.refunded_minor) as refunded')
            ->groupBy('s.voice_share_id', 's.user_id', 'p.currency')
            ->get() as $row) {
            $id = (int) $row->voice_share_id;
            $net = max(0, (int) $row->amount - (int) $row->refunded);
            $currency = strtoupper((string) ($row->currency ?: 'USD'));
            $sales[$id]['payers'][(int) $row->user_id] = ($sales[$id]['payers'][(int) $row->user_id] ?? false) || $net > 0;
            $sales[$id]['money'][$currency] = ($sales[$id]['money'][$currency] ?? 0) + $net;
        }

        return array_map(fn (array $s): array => [
            'paying' => count(array_filter($s['payers'])),
            'money' => array_filter($s['money']),
        ], $sales);
    }

    /**
     * Every link's numbers added up, staff and test members' own links and links made by admins left out.
     *
     * @return array{links: int, live: int, members: int, opens: int, plays: int, listeners: int, signups: int, paying: int, money: string, sent: array{copy: int, sheet: int, file: int}}
     */
    public static function totals(): array
    {
        $empty = ['links' => 0, 'live' => 0, 'members' => 0, 'opens' => 0, 'plays' => 0, 'listeners' => 0, 'signups' => 0, 'paying' => 0, 'money' => '–', 'sent' => ['copy' => 0, 'sheet' => 0, 'file' => 0]];
        if (! VoiceShares::ready()) {
            return $empty;
        }

        $staff = VoiceRatingStats::staffIds() ?: [0];
        $links = self::membersOwn(VoiceShare::query()->whereNotIn('user_id', $staff));
        $stats = VoiceShares::statsReady();

        $row = (clone $links)->selectRaw('COUNT(*) as links, COUNT(DISTINCT user_id) as members, COALESCE(SUM(plays), 0) as plays, COALESCE(SUM(signups), 0) as signups'
            .($stats ? ', COALESCE(SUM(opens), 0) as opens, COALESCE(SUM(copies), 0) as copies, COALESCE(SUM(sheet_shares), 0) as sheets, COALESCE(SUM(file_sends), 0) as files' : ''))
            ->first();
        $live = (clone $links)->whereNull('stopped_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();

        $totals = [
            'links' => (int) ($row->links ?? 0),
            'live' => $live,
            'members' => (int) ($row->members ?? 0),
            'opens' => (int) ($row->opens ?? 0),
            'plays' => (int) ($row->plays ?? 0),
            'listeners' => 0,
            'signups' => (int) ($row->signups ?? 0),
            'paying' => 0,
            'money' => '–',
            'sent' => ['copy' => (int) ($row->copies ?? 0), 'sheet' => (int) ($row->sheets ?? 0), 'file' => (int) ($row->files ?? 0)],
        ];
        if (! $stats) {
            return $totals;
        }

        $ids = (clone $links)->select('id');
        $totals['listeners'] = (int) DB::table('voice_share_listeners')->whereIn('voice_share_id', (clone $ids))->count();
        $money = [];
        foreach (self::sales(clone $ids) as $sale) {
            $totals['paying'] += $sale['paying'];
            foreach ($sale['money'] as $currency => $minor) {
                $money[$currency] = ($money[$currency] ?? 0) + $minor;
            }
        }
        $totals['money'] = SourceReport::money($money);

        return $totals;
    }

    /** The voice as its page names it, in English: "Karim · Arabic · Saudi (Najdi)", "Custom voice", "Dialogue". */
    /** Only the links members made themselves (not those an admin made from Audio Generations). */
    public static function membersOwn(Builder $query): Builder
    {
        return VoiceShares::adminReady() ? $query->whereNull('voice_shares.made_by') : $query;
    }

    /** Only the links admins made. */
    public static function adminMade(Builder $query): Builder
    {
        return VoiceShares::adminReady() ? $query->whereNotNull('voice_shares.made_by') : $query->whereRaw('1 = 0');
    }

    public static function voiceLabel(VoiceShare $share): string
    {
        try {
            $voice = app(VoiceShares::class)->describe($share, 'en');

            return trim($voice['name'].($voice['meta'] !== '' ? ' · '.$voice['meta'] : ''));
        } catch (\Throwable) {
            return $share->is_dialogue ? 'Dialogue' : ($share->is_own_voice ? 'Custom voice' : 'Studio voice');
        }
    }

    /** Live, Stopped or Ended (past the plan's history days). */
    public static function state(VoiceShare $share): string
    {
        return match (true) {
            $share->stopped_at !== null => 'Stopped',
            $share->expires_at !== null && ! $share->expires_at->isFuture() => 'Ended',
            default => 'Live',
        };
    }
}
