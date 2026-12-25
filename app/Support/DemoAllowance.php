<?php

namespace App\Support;

use App\Models\SiteSetting;
use App\Models\User;
use App\Services\DemoSamePerson;
use App\Services\Referral\DemoRewardLedgerService;
use Illuminate\Http\Request;

/**
 * How many premium demo characters each member gets in total, which is also
 * the longest single demo text. Set in Admin → Site Settings → Free demo;
 * falls back to listen.demo.guest_char_allowance (DEMO_GUEST_CHAR_ALLOWANCE).
 */
final class DemoAllowance
{
    public const SETTING_KEY = 'demo_char_allowance';

    public const MAX = 100000;

    public static function chars(): int
    {
        $setting = (int) SiteSetting::get(self::SETTING_KEY, 0);
        $chars = $setting > 0 ? $setting : (int) config('listen.demo.guest_char_allowance', 300);

        return max(1, min(self::MAX, $chars));
    }

    /**
     * What a member has left in the demo: their allowance less what every
     * account that is the same person has used (App\Services\DemoSamePerson),
     * and their invitation characters. The demo page and the studio's
     * invitation to it (App\Support\DemoInvite) read it here, so they agree.
     *
     * @return array{limit_chars: int, used_chars: int, remaining_chars: int, reward_chars_remaining: int, reward_chars_earned: int, total_remaining_chars: int}
     */
    public static function quota(User $user, ?Request $request = null): array
    {
        $limit = self::chars();
        $used = min($limit, max(0, app(DemoSamePerson::class)->demoCharsUsed($user, $request)));
        $ledger = app(DemoRewardLedgerService::class);
        $reward = $ledger->balanceFor($user);

        return [
            'limit_chars' => $limit,
            'used_chars' => $used,
            'remaining_chars' => $limit - $used,
            'reward_chars_remaining' => $reward,
            'reward_chars_earned' => $ledger->totalGrantedFor($user),
            'total_remaining_chars' => $limit - $used + $reward,
        ];
    }
}
