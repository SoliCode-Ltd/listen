<?php

namespace App\Support\WhatsApp;

use App\Models\Agent;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Who may have an agent answer on WhatsApp, and the site's switches and ceilings for it
 * (Agents → WhatsApp in the admin).
 *
 * Until Meta approves Listen to serve other businesses' numbers, only an admin's numbers are
 * answered: a number whose owner is not an admin is kept and never answered, whatever its
 * switch says. The check is made each time a message is answered, not only in the admin pages.
 */
class WhatsAppAccess
{
    public const GROUP = 'whatsapp';

    private const READY_CACHE = 'whatsapp.tables.ready';

    /**
     * Whether the tables are there. Migrations are run by hand after the code is uploaded:
     * until they are, a message from Meta is accepted and nothing else happens. Only a yes is
     * remembered, so the first request after the migration sees it.
     */
    public static function ready(): bool
    {
        if (Cache::get(self::READY_CACHE) === true) {
            return true;
        }
        try {
            $ready = Schema::hasTable('whatsapp_numbers') && Schema::hasTable('whatsapp_threads') && Schema::hasTable('whatsapp_messages');
        } catch (\Throwable) {
            $ready = false;
        }
        if ($ready) {
            Cache::put(self::READY_CACHE, true, now()->addMinutes(10));
        }

        return $ready;
    }

    /** Whether this account's numbers may be answered: an admin's, until members are let in. */
    public static function allows(?User $owner): bool
    {
        return $owner !== null && $owner->is_admin === true && ! $owner->isBlocked();
    }

    /**
     * Whether $agent may answer on a number $owner connected: the owner's own agent or one of
     * Listen's, with an admin behind it. Never a member's agent on an admin's number, which
     * would answer on the member's credits.
     */
    public static function agentAllowed(?User $owner, Agent $agent): bool
    {
        return self::allows($owner) && self::allows($agent->user)
            && ((int) $agent->user_id === (int) $owner->id || (bool) $agent->setting('house'));
    }

    /** "Stop all WhatsApp replies now": every number stays connected, nothing is sent. */
    public static function stopped(): bool
    {
        return (bool) self::setting('whatsapp_stopped', false);
    }

    /** Replies the agent may send one customer in 24 hours, and in one hour. */
    public static function customerDailyReplies(): int
    {
        return max(1, min(500, (int) self::setting('whatsapp_customer_daily_replies', 40)));
    }

    public static function customerHourlyReplies(): int
    {
        return max(1, min(self::customerDailyReplies(), (int) self::setting('whatsapp_customer_hourly_replies', 20)));
    }

    /** Replies all agents may send on WhatsApp in 24 hours, every number together. */
    public static function dailyReplies(): int
    {
        return max(1, min(100000, (int) self::setting('whatsapp_daily_replies', 1000)));
    }

    /** Hours the agent stays quiet for a customer after the business answers them itself. */
    public static function pauseHours(): int
    {
        return max(1, min(168, (int) self::setting('whatsapp_pause_hours', 12)));
    }

    public static function setting(string $key, mixed $default = null): mixed
    {
        return rescue(fn () => SiteSetting::get($key, $default), $default, false);
    }

    /** What the webhook needs from the server's settings (.env), by name: never their values. */
    public static function missingSecrets(): array
    {
        return array_keys(array_filter([
            'WHATSAPP_APP_SECRET' => trim((string) config('services.whatsapp.app_secret', '')) === '',
            'WHATSAPP_VERIFY_TOKEN' => trim((string) config('services.whatsapp.verify_token', '')) === '',
            'WHATSAPP_TOKEN' => trim((string) config('services.whatsapp.token', '')) === '',
        ]));
    }
}
