<?php

namespace App\Support;

use App\Models\User;
use App\Services\DemoLinkedAccounts;
use App\Services\PlanAccessService;
use App\Support\Auth\DeviceCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * A member on the free plan: the one who may use what Listen gives for free, in the
 * studio (the free characters, the one Voice Design take, the call with a sample
 * business's agent). Until December 2026 these were on a page of their own, /demo.
 *
 * Only the plan is asked about here. How much is left, and that one person's accounts
 * share it, is counted where each is used (DemoAllowance, DemoSamePerson, AgentCalls).
 */
final class FreeMember
{
    /**
     * On the free plan, or on none yet. Gift credits and packs change nothing: they are
     * not a plan. The same rule keeps members with a plan off the free addresses
     * (App\Http\Middleware\EnsureFreeDemoAccess).
     */
    public static function is(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        $plan = app(PlanAccessService::class)->resolveActivePlanForUserId((int) $user->id);

        return strtolower(trim((string) ($plan?->slug ?? 'free'))) === 'free';
    }

    /** What is left of gift credits when it makes no more than a short sentence: ten seconds of voice. */
    public const FEW_CREDITS = 10 * Credits::PER_SECOND;

    /**
     * On the free plan with no credits to speak of: the studio works with the free characters then,
     * and the few gift credits left wait for them to be used. Credits that were paid for (a pack,
     * extra credits) come first, down to the last second.
     */
    public static function withoutCredits(?User $user): bool
    {
        if (! self::is($user)) {
            return false;
        }
        $id = (int) $user->id;

        return self::hasFewCredits(UsageSnapshot::for($id, app(PlanAccessService::class)->resolveQuotaPlanForUserId($id), CreditPeriod::counter($id)));
    }

    /** @param  array<string, mixed>  $snapshot  UsageSnapshot::for, of a member on the free plan */
    public static function hasFewCredits(array $snapshot): bool
    {
        $paidFor = ($snapshot['mode'] ?? '') !== 'monthly' || (int) ($snapshot['extra_chars'] ?? 0) > 0;

        return (int) ($snapshot['remaining_chars'] ?? 0) < ($paidFor ? Credits::PER_SECOND : self::FEW_CREDITS);
    }

    /**
     * Notes the browser and device the member uses their free voices from, so that a new
     * account in a private window on the same device shares this one's (DemoLinkedAccounts).
     */
    public static function rememberDevice(User $user, Request $request): void
    {
        app(DemoLinkedAccounts::class)->record($user, $request);

        $deviceId = DeviceCookie::idFrom($request);
        if ($deviceId === null) {
            return;
        }

        $updates = [];
        if ((string) $user->last_seen_device_id !== $deviceId) {
            $updates['last_seen_device_id'] = $deviceId;
        }
        if (! filled($user->registration_device_id)) {
            $updates['registration_device_id'] = $deviceId;
        }
        if ($updates === []) {
            return;
        }

        $user->forceFill($updates)->saveQuietly();
        Cache::forget("demo:ip_linked_users:{$user->id}");
        Cache::forget('admin:suspicious_users_count');
    }
}
