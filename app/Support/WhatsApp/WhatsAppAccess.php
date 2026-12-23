<?php

namespace App\Support\WhatsApp;

use App\Models\Agent;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Agents\AgentAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Who may have an agent answer on WhatsApp, and the site's switches and ceilings for it
 * (Agents → WhatsApp in the admin).
 *
 * "Who can use it" (audience()): only admins, until Meta approves Listen to serve other
 * businesses' numbers, and the default; or all members. With only admins, a number whose owner
 * is not an admin is kept and never answered, whatever its switch says. The check is made each
 * time a message is answered, not only in the admin pages.
 */
class WhatsAppAccess
{
    public const GROUP = 'whatsapp';

    /** "Who can use it": only admins (the default), or all members. */
    public const ADMINS = 'admins';

    public const MEMBERS = 'members';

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

    /**
     * Who can use it: self::ADMINS (the default, and anything not understood) or self::MEMBERS.
     * Only the word "members" opens it, so a missing or mistyped setting keeps it to admins.
     */
    public static function audience(): string
    {
        return self::setting('whatsapp_audience', self::ADMINS) === self::MEMBERS ? self::MEMBERS : self::ADMINS;
    }

    /**
     * Whether this account's numbers may be answered: an admin's always, a member's only once
     * "Who can use it" says all members; a blocked account's never.
     */
    public static function allows(?User $owner): bool
    {
        if ($owner === null || $owner->isBlocked()) {
            return false;
        }

        return $owner->is_admin === true || self::audience() === self::MEMBERS;
    }

    /**
     * Whether this account sees WhatsApp on its agents' pages (Go live, Conversations): an
     * admin always, a member once "Who can use it" says all members; a blocked account never.
     */
    public static function shownTo(?User $user): bool
    {
        return self::ready() && self::allows($user);
    }

    /**
     * Whether $agent may answer on a number $owner connected: the owner's own agent, or on an
     * admin's number one of Listen's with an admin behind it. Never another member's agent,
     * which would answer on that member's credits, and never Listen's on a member's number.
     */
    public static function agentAllowed(?User $owner, Agent $agent): bool
    {
        if (! self::allows($owner) || ! self::allows($agent->user)) {
            return false;
        }
        if ((int) $agent->user_id === (int) $owner->id) {
            return true;
        }

        return $owner->is_admin === true && $agent->user?->is_admin === true && (bool) $agent->setting('house');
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

    /**
     * What Meta's sign-up needs from the server's settings (.env), by name: never their values.
     * Without them no member can connect a number (the button says so to an admin).
     */
    public static function missingSignup(): array
    {
        return array_keys(array_filter([
            'WHATSAPP_APP_ID' => preg_match('/^\d{5,25}$/', trim((string) config('services.whatsapp.app_id', ''))) !== 1,
            'WHATSAPP_SIGNUP_CONFIG_ID' => preg_match('/^\d{5,25}$/', trim((string) config('services.whatsapp.signup_config_id', ''))) !== 1,
            'WHATSAPP_APP_SECRET' => trim((string) config('services.whatsapp.app_secret', '')) === '',
        ]));
    }

    public static function signupReady(): bool
    {
        return self::missingSignup() === [];
    }

    /**
     * Whether the public site may say that an agent answers WhatsApp (the owner's rule, CLAUDE.md):
     * only while any member can really connect a number of their own. That is: "Who can use it" is
     * "All members", the sign-up keys are set, the tables are here, and agents are open to everyone.
     * Read afresh each time: an admin's change shows on the next page.
     */
    public static function advertised(): bool
    {
        return self::audience() === self::MEMBERS
            && AgentAccess::audience() === AgentAccess::AUDIENCE_EVERYONE
            && self::signupReady()
            && AgentAccess::tablesReady()
            && self::ready();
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
