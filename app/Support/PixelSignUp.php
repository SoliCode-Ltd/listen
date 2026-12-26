<?php

namespace App\Support;

use App\Http\Middleware\CaptureAdClickId;
use App\Models\User;
use App\Support\InApp\InApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Js;

/**
 * A new account, told once to the Meta pixel (SEO Settings → Facebook Pixel Code) as its
 * standard "CompleteRegistration" event, so an ad there can be judged, and aimed, by the
 * members it brings and not by its clicks alone.
 *
 * "New" is decided where the account is made (User::created → joined), never by the page: the
 * account is remembered for an hour, and the first page it opens in a browser tells the pixel
 * and forgets it. So a member who signs in again, reloads or opens another tab is never
 * counted twice. An account made inside the Listen app (which declares no trackers) is not
 * remembered at all, so it is never counted from a browser afterwards. Nothing about the
 * member is sent: no name, no address, only a one-time code that names the sign-up.
 *
 * Not told: inside the Listen app, for an admin, where the consent rules apply or the
 * visitor's country is not known (CaptureAdClickId::mayTrack), or when no pixel is set.
 * Google Ads counts sign-ups its own way (SeoHelper::freeArrivalForAds): this changes none of it.
 */
final class PixelSignUp
{
    /** How long a new account waits for its first page in a browser. */
    public const MINUTES = 60;

    /** Meta's own name for a finished sign-up. */
    public const EVENT = 'CompleteRegistration';

    /**
     * An account was just made. Only one a visitor made themselves in a browser is remembered:
     * in a page's request, with nobody signed in yet. Not one made inside the Listen app, one an
     * admin made in the panel, nor one made by a command or a job.
     */
    public static function joined(User $user): void
    {
        if (request()->route() === null || Auth::guard('web')->check() || InApp::active()) {
            return;
        }

        Cache::put(self::key($user), 1, now()->addMinutes(self::MINUTES));
    }

    /**
     * The pixel's event for the member opening this page, when they have just joined: once,
     * and gone. Printed after the pixel's own code (components.seo).
     */
    public static function script(?Request $request = null): string
    {
        $request ??= request();
        $member = Auth::guard('web')->user();

        // A page a person opens: not a part of one fetched by a script, nor a browser's look ahead.
        if (! $member instanceof User || $member->is_admin || InApp::active()
            || ! $request->isMethod('GET') || $request->ajax() || $request->prefetch()) {
            return '';
        }
        // An older account asks the cache nothing: this runs on every page a member opens.
        if ($member->created_at === null || $member->created_at->lt(now()->subMinutes(self::MINUTES))) {
            return '';
        }
        if (! str_contains(SeoHelper::facebookPixelScript(), 'fbq(') || ! CaptureAdClickId::mayTrack($request)) {
            return '';
        }
        // Used up only here, where the event is really printed.
        if (! Cache::pull(self::key($member))) {
            return '';
        }

        $event = Js::from(self::EVENT);
        // Names this sign-up: should the page be printed twice at once, the browser still sends it once.
        $once = Js::from('join-'.substr(hash_hmac('sha256', 'pixel-sign-up:'.$member->id, (string) config('app.key')), 0, 32));

        return <<<HTML
<script>
(() => {
  try {
    if (typeof fbq !== 'function') return;
    let told = false;
    try { told = localStorage.getItem('listen_pixel_joined') === {$once}; localStorage.setItem('listen_pixel_joined', {$once}); } catch (e) {}
    if (!told) fbq('track', {$event}, {}, { eventID: {$once} });
  } catch (e) {}
})();
</script>
HTML;
    }

    private static function key(User $user): string
    {
        return 'pixel_sign_up:'.$user->id;
    }
}
