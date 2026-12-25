<?php

namespace App\Http\Controllers;

use App\Support\Acquisition\Touch;
use App\Support\HomeRedirect;
use App\Support\InApp\InApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * GET /demo: the address of the free demo page, whose work is done in the dashboard now. It only
 * sends people on, in one step: a member to their dashboard, a visitor to sign-up or sign-in and
 * from there to the dashboard. It has to answer for ever: ads, newsletters, invitations already
 * sent, bookmarks and the phone apps lead here.
 *
 * Always a temporary redirect (302). Where it leads depends on who asks, and a browser that had
 * kept a permanent one would skip counting invitations and go on sending a member to sign-up.
 */
final class OpenDashboardController extends Controller
{
    /** In the links of the site's old "Try the demo" buttons, which kept pages and open tabs still carry. */
    private const TRY_MARK = 'try';

    /** More names an ad's click goes by, which Touch does not list. */
    private const MORE_CLICK_MARKERS = ['ScCid', 'gclsrc', 'dclid'];

    /** The website tag's own parameter, which joins one visit across two sites. */
    private const VISIT_LINKER = '_gl';

    /** Longer than any real click marker. A longer value is left out whole: half of one is worth nothing. */
    private const LONGEST_VALUE = 1000;

    public function __invoke(Request $request): RedirectResponse
    {
        $locale = self::language($request);

        // A message meant for the next page (a new confirmation link was sent, say) is for the page
        // they land on, not for this step on the way.
        $request->session()->reflash();

        $campaign = self::carried($request, [
            ...Touch::CAMPAIGN_FIELDS, ...array_diff(Touch::CLICK_MARKERS, ['ref']), ...self::MORE_CLICK_MARKERS, self::VISIT_LINKER,
        ]);
        if ($request->user() !== null) {
            return $this->sendTo('dashboard', $locale, $campaign);
        }

        // Signing in or up leads to the dashboard. Only for someone who opens the address: a link
        // checker's HEAD leaves nothing behind.
        if ($request->isMethod('GET')) {
            redirect()->setIntendedUrl(AppShellController::localized('dashboard', $locale));
        }

        return $this->sendTo(
            self::startsAtSignUp($request) ? 'register' : 'login',
            $locale,
            $campaign + self::carried($request, ['ref']),
        );
    }

    /**
     * The language to go on in. The language redirects are skipped here (routes/web.php), so it is
     * chosen here: the address's own always (/en/demo is English, whatever was read before), else in
     * the apps the app's own rule, else the language last read on the site, else the browser's.
     */
    public static function language(Request $request): string
    {
        $named = InApp::pageLanguage($request);
        if ($named !== null) {
            return $named;
        }
        if (InApp::active($request)) {
            return InApp::language($request);
        }
        $last = $request->hasSession() ? HomeRedirect::locale($request->session()->get('locale')) : null;

        return $last ?? ($request->getPreferredLanguage(HomeRedirect::LOCALES) ?: 'ar');
    }

    /**
     * Whether a signed-out visitor starts at sign-up. The plain address is the one members keep (a
     * bookmark, a newsletter's button), so it leads to sign-in, as does one with only campaign names.
     * Someone who comes from the site's old demo button, a friend's invitation or an ad is most often
     * new. So is someone who taps a link on a social network: its marker (fbclid) is put on ordinary
     * shared links as well as on ads, and the two cannot be told apart. A wrong guess costs one tap,
     * as each page links to the other. The apps have their own sign-in screen.
     */
    private static function startsAtSignUp(Request $request): bool
    {
        if (InApp::active($request)) {
            return false;
        }
        if ($request->query->has(self::TRY_MARK)) {
            return true;
        }

        // Touch's markers include "ref", an invitation's code.
        foreach ([...Touch::CLICK_MARKERS, ...self::MORE_CLICK_MARKERS] as $marker) {
            if (self::filled($request->query($marker))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parameters that go along to the next page, whose scripts read them there. Only these names:
     * sign-up and the dashboard act on others (plan, next, reuse…), and an old link must not set them off.
     *
     * @param  array<string>  $names
     * @return array<string, string>
     */
    private static function carried(Request $request, array $names): array
    {
        $carried = [];
        foreach ($names as $name) {
            $value = $request->query($name);
            if (self::filled($value) && strlen($value) <= self::LONGEST_VALUE) {
                $carried[$name] = $value;
            }
        }

        return $carried;
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    /**
     * No "#…" is ever put in the address: the browser then keeps the one the visitor came with, and
     * the dashboard opens the section it names.
     *
     * @param  array<string, string>  $query
     */
    private function sendTo(string $route, string $locale, array $query): RedirectResponse
    {
        $url = AppShellController::localized($route, $locale);
        if ($query !== []) {
            // The visit linker's stars stay as they came: every other sign is written safely.
            $url .= '?'.str_replace('%2A', '*', http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        }

        return redirect()->to($url, 302, [
            // The answer is this visitor's own, and not a page for search engines.
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
