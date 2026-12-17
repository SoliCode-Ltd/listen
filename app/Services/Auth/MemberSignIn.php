<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\MultiAccountEnforcementService;
use App\Support\Auth\DeviceCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Signing a new member in on the spot, right after their account is made, and noting the
 * address and browser every sign-in comes from.
 *
 * It was the end of the sign-up form's own steps (AuthController::register), moved here
 * so that every page that signs a new member in does it in the same order, with the same
 * check for accounts made on one browser.
 */
class MemberSignIn
{
    public function __construct(private readonly MultiAccountEnforcementService $multiAccountEnforcement) {}

    /**
     * Signs the member in (remembered), notes where from, starts a new session, and runs
     * the check for accounts made on one browser. When that check blocks the account, the
     * member is signed out again and the session is ended: false. True when signed in.
     */
    public function complete(Request $request, User $user): bool
    {
        Auth::login($user, true);
        $this->stampLoginIp($user, $request);
        $request->session()->regenerate();

        $user->refresh();
        $this->multiAccountEnforcement->enforceAfterAuth($user);

        if ($user->isBlocked()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return false;
        }

        return true;
    }

    /**
     * The address and browser this sign-in came from (and, when the account has none yet,
     * the ones it was made from): the linked-accounts check and the free demo read them.
     */
    public function stampLoginIp(User $user, Request $request): void
    {
        $updates = [];
        $ip = trim((string) $request->ip());

        if ($ip !== '' && (string) $user->last_login_ip !== $ip) {
            $updates['last_login_ip'] = $ip;
        }

        if ($ip !== '' && ! filled($user->registration_ip)) {
            $updates['registration_ip'] = $ip;
        }

        $deviceId = DeviceCookie::idFrom($request);
        if ($deviceId !== null && (string) $user->last_seen_device_id !== $deviceId) {
            $updates['last_seen_device_id'] = $deviceId;
        }

        if ($deviceId !== null && ! filled($user->registration_device_id)) {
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
