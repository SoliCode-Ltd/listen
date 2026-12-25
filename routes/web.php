<?php

use App\Http\Controllers\AccountDeletionController;
use App\Http\Controllers\AdminAgentRecordingController;
use App\Http\Controllers\AdminClonedVoiceAudioController;
use App\Http\Controllers\AdminDriveController;
use App\Http\Controllers\AdminHiddenAudioController;
use App\Http\Controllers\AdminManualPaymentProofController;
use App\Http\Controllers\AdminTranscriptionAudioController;
use App\Http\Controllers\AdminVideoDubFileController;
use App\Http\Controllers\AgentCallController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\AgentFileController;
use App\Http\Controllers\AgentWhatsAppController;
use App\Http\Controllers\AppShellController;
use App\Http\Controllers\AudioDownloadController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CharPackController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemoAgentController;
use App\Http\Controllers\DeveloperController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\ExtensionController;
use App\Http\Controllers\ExtraCreditsController;
use App\Http\Controllers\FavoriteVoicesController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LandedController;
use App\Http\Controllers\ListenRatingController;
use App\Http\Controllers\ManualPaymentController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\NewsletterUnsubscribeController;
use App\Http\Controllers\OpenDashboardController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PayLinkController;
use App\Http\Controllers\PronunciationController;
use App\Http\Controllers\PurchaseFollowUpLinkController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\StartController;
use App\Http\Controllers\TranscribeController;
use App\Http\Controllers\TrialBillingController;
use App\Http\Controllers\VideoDubController;
use App\Http\Controllers\VisitCheckController;
use App\Http\Controllers\VoiceCloningController;
use App\Http\Controllers\VoiceDesignController;
use App\Http\Controllers\VoiceRatingController;
use App\Http\Controllers\VoiceShareController;
use App\Http\Controllers\WatchVideoController;
use App\Http\Middleware\CaptureAdClickId;
use App\Http\Middleware\EnsureAgentsOpen;
use App\Http\Middleware\EnsureUserIsNotBlocked;
use App\Http\Middleware\InAppMode;
use App\Models\SiteSetting;
use App\Services\PlanAccessService;
use App\Support\AgentDiscovery;
use App\Support\SeoClaudePage;
use App\Support\SeoComparePages;
use App\Support\SeoDialectPages;
use App\Support\SeoEnglishPages;
use App\Support\SeoFeaturePages;
use App\Support\SeoGuides;
use App\Support\SeoHelper;
use App\Support\SeoWhatsAppPage;
use App\Support\VoiceCloningAccess;
use Carbon\Carbon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

// "Sign in with Apple" on the website: Apple posts its answer here from its own page (the return
// address set in the Apple developer account), with no session cookie and no form token, so none
// is asked for and none is started (a new session would push the visitor's own aside). The answer
// waits under a ticket for /{locale}/auth/apple/finish, back in the visitor's session
// (AuthController::appleWebCallback).
Route::post('/auth/apple/callback', [AuthController::class, 'appleWebCallback'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
        InAppMode::class,
    ])
    ->middleware('throttle:30,1')
    ->name('auth.apple.callback');

// A page opened from outside the site says where the visitor came from (App\Services\Acquisition\VisitSources).
// No session, no form token: a visitor who only reads the public pages is given no session by it, so
// Cloudflare can keep answering their pages. Only the visitor's own source cookie is read and set.
Route::post('/landed', LandedController::class)
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        // Laravel 13's name, and 12's: the servers run either for a minute while a deploy's packages go in.
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
        InAppMode::class,
    ])
    ->middleware('throttle:30,1')
    ->name('landed');

// Whether this visitor may be recorded (App\Support\Clarity), asked by the page before it loads the
// recorder: only the server knows their country. No session, no form token, no cookies, as above.
Route::get('/visit-check', VisitCheckController::class)
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
        InAppMode::class,
    ])
    ->middleware('throttle:60,1')
    ->name('visit-check');

// Audio files need no session, cookies or form token: playing one starts
// sooner, a player or the extension asking without cookies no longer makes
// a new session each time, and caches keep the file (a reply that sets a
// cookie is never cached).
Route::get('/media/{path}', [MediaController::class, 'show'])
    ->where('path', '.*')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        // Laravel 13's name, and 12's: the servers run either for a minute while a deploy's packages go in.
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
    ])
    ->name('media.file');

// A shared voice's audio and the picture chat apps show for its link (VoiceShareController):
// no session, cookies or form token, as /media. No file ending in the address, so the server
// never looks for a file of that name first.
Route::get('/s/{token}/audio', [VoiceShareController::class, 'audio'])
    ->where('token', '[A-Za-z0-9]{10,16}')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
    ])
    ->middleware('throttle:240,1')
    ->name('share.audio');
Route::get('/s/{token}/card', [VoiceShareController::class, 'card'])
    ->where('token', '[A-Za-z0-9]{10,16}')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
    ])
    ->middleware('throttle:120,1')
    ->name('share.card');
// A real play of a shared voice (its page tells once). Signed in or not; never the owner's own.
Route::post('/s/{token}/played', [VoiceShareController::class, 'played'])
    ->where('token', '[A-Za-z0-9]{10,16}')
    ->middleware('throttle:20,1')
    ->name('share.played');

// A member's own audio in a file type the browser cannot make (M4A, OGG, FLAC).
Route::middleware('auth')->get('/audio-download', AudioDownloadController::class)
    ->name('audio.download');

// The admin-only addresses outside /admin: after the admin's authenticator code too, as the
// admin's own pages (App\Http\Middleware\RequireAdminAuthenticator). Members get the 403 they got.
Route::middleware(['auth', 'admin.authenticator'])->get('/manual-payment-proof/{email}/{proof_token}', AdminManualPaymentProofController::class)
    ->name('admin.manual-payments.proof');

Route::middleware(['auth', 'admin.authenticator'])->get('/admin-audio/cloned-voices/{voice}/{kind}', AdminClonedVoiceAudioController::class)
    ->whereNumber('voice')
    ->whereIn('kind', ['sample', 'consent'])
    ->name('admin.cloned-voices.audio');

// A voice agent's call recording (CallRecordings), for the admin's call page.
Route::middleware(['auth', 'admin.authenticator'])->get('/admin-audio/agent-calls/{call}', AdminAgentRecordingController::class)
    ->where('call', 'cnv_[a-z0-9]{24}')
    ->name('admin.agent-calls.recording');

// A voice hidden from its member (Audio Generations → Hide from member), for admins only.
Route::middleware(['auth', 'admin.authenticator'])->get('/admin-audio/hidden/{generation}', AdminHiddenAudioController::class)
    ->whereNumber('generation')
    ->name('admin.hidden-audio');

// A transcript's recording, for the admin's transcript page (Speech to text → Transcripts).
Route::middleware(['auth', 'admin.authenticator'])->get('/admin-audio/transcripts/{code}', AdminTranscriptionAudioController::class)
    ->where('code', 'tr_[a-z0-9]{24}')
    ->name('admin.transcripts.audio');

Route::middleware(['auth', 'admin.authenticator'])->get('/admin-video/dubs/{dub}/{kind}', AdminVideoDubFileController::class)
    ->whereNumber('dub')
    ->whereIn('kind', ['clean', 'preview'])
    ->name('admin.video-dubs.file');

// Video Dubbing → Settings: connect the site's Google Drive, where the dubbed videos are kept.
// The callback's address is the one added to the Google client's redirect addresses.
Route::middleware(['auth', 'admin.authenticator'])->get('/admin-drive/google/connect', [AdminDriveController::class, 'connect'])
    ->name('admin.drive.connect');
Route::middleware(['auth', 'admin.authenticator'])->get('/admin-drive/google/callback', [AdminDriveController::class, 'callback'])
    ->name('admin.drive.callback');

// SEO: Sitemap. Building it reads every public page (about 170 addresses) and takes seconds,
// longer than search engines and AI crawlers wait, so the finished file is kept for an hour
// (or until a setting changes).
Route::get('/sitemap.xml', function () {
    $xml = Cache::remember(SeoHelper::SITEMAP_CACHE, now()->addHour(), function (): string {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $xsl = $dom->createProcessingInstruction('xml-stylesheet', 'type="text/xsl" href="/sitemap.xsl"');
        $dom->appendChild($xsl);

        $urlset = $dom->createElementNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'urlset');
        $urlset->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
        $dom->appendChild($urlset);

        foreach (SeoHelper::publicSitemapEntries() as $entry) {
            $urlNode = $dom->createElement('url');
            $urlset->appendChild($urlNode);

            $locNode = $dom->createElement('loc');
            $locNode->appendChild($dom->createTextNode((string) $entry['url']));
            $urlNode->appendChild($locNode);

            foreach ((array) ($entry['alternates'] ?? []) as $locale => $alternateUrl) {
                $alternateNode = $dom->createElementNS('http://www.w3.org/1999/xhtml', 'xhtml:link');
                $alternateNode->setAttribute('rel', 'alternate');
                $alternateNode->setAttribute('hreflang', (string) $locale);
                $alternateNode->setAttribute('href', (string) $alternateUrl);
                $urlNode->appendChild($alternateNode);
            }

            $lastmodNode = $dom->createElement('lastmod');
            $lastmodValue = $entry['lastmod'] instanceof Carbon
                ? $entry['lastmod']->toAtomString()
                : Carbon::parse((string) $entry['lastmod'])->toAtomString();
            $lastmodNode->appendChild($dom->createTextNode($lastmodValue));
            $urlNode->appendChild($lastmodNode);

            $changeFreqNode = $dom->createElement('changefreq');
            $changeFreqNode->appendChild($dom->createTextNode((string) $entry['change_frequency']));
            $urlNode->appendChild($changeFreqNode);

            $priorityNode = $dom->createElement('priority');
            $priorityNode->appendChild($dom->createTextNode(number_format((float) $entry['priority'], 1, '.', '')));
            $urlNode->appendChild($priorityNode);
        }

        return (string) $dom->saveXML();
    });

    return response($xml, 200, [
        'Content-Type' => 'application/xml; charset=UTF-8',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->name('sitemap');

// SEO: robots.txt
Route::get('/robots.txt', function () {
    $content = (string) SiteSetting::get('robots_txt', SeoHelper::defaultRobotsTxt());

    return response($content, 200)->header('Content-Type', 'text/plain');
})->name('robots');

// SEO: IndexNow key file (Bing, Yandex, Naver, Seznam). The key is made by `php artisan seo:indexnow`.
Route::get('/indexnow-key.txt', function () {
    $key = trim((string) SiteSetting::get('indexnow_key', ''));
    abort_if($key === '', 404);

    return response($key, 200)->header('Content-Type', 'text/plain; charset=UTF-8');
})->name('indexnow.key');

// SEO: llms.txt
Route::get('/llms.txt', function () {
    if (! SeoHelper::llmsTxtEnabled()) {
        abort(404);
    }

    return response(SeoHelper::llmsTxtContent()."\n", 200)
        ->header('Content-Type', 'text/plain; charset=UTF-8');
})->name('llms');

// AI agents: the API catalog (RFC 9727), the agent skill for the developer API (listed in the
// skills index with its digest), the ARD catalog of all of these, and auth.md, which says how
// a person gets an agent its key (App\Support\AgentDiscovery).
Route::get('/.well-known/api-catalog', function () {
    return response()->json(AgentDiscovery::apiCatalog(), 200, [
        'Content-Type' => 'application/linkset+json; profile="'.AgentDiscovery::CATALOG_PROFILE.'"',
        'Link' => '<'.url('/.well-known/api-catalog').'>; rel="api-catalog"',
        'Access-Control-Allow-Origin' => '*',
        'Cache-Control' => 'public, max-age=3600',
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
})->name('agents.api-catalog');

Route::get('/.well-known/agent-skills/index.json', function () {
    return response()->json(AgentDiscovery::skillsIndex(), 200, [
        'Access-Control-Allow-Origin' => '*',
        'Cache-Control' => 'public, max-age=3600',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
})->name('agents.skills');

Route::get('/.well-known/agent-skills/'.AgentDiscovery::SKILL.'/SKILL.md', function () {
    return response(AgentDiscovery::skillMarkdown(), 200, [
        'Content-Type' => 'text/markdown; charset=UTF-8',
        'Access-Control-Allow-Origin' => '*',
        'Cache-Control' => 'public, max-age=3600',
    ]);
})->name('agents.skill');

Route::get('/.well-known/ai-catalog.json', function () {
    return response()->json(AgentDiscovery::aiCatalog(), 200, [
        'Access-Control-Allow-Origin' => '*',
        'Cache-Control' => 'public, max-age=3600',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
})->name('agents.ai-catalog');

Route::get('/auth.md', function () {
    return response(AgentDiscovery::authMarkdown(), 200, [
        'Content-Type' => 'text/markdown; charset=UTF-8',
        'Access-Control-Allow-Origin' => '*',
        'Cache-Control' => 'public, max-age=3600',
    ]);
})->name('agents.auth');

Route::get('/site.webmanifest', function () {
    return response()->json(
        SeoHelper::siteWebmanifest(),
        200,
        ['Content-Type' => 'application/manifest+json; charset=UTF-8']
    );
})->name('site.webmanifest');

Route::get('/favicon.ico', function () {
    $target = SeoHelper::versionedPrimaryFaviconUrl();

    abort_if($target === '', 404);

    return redirect()->away($target, 301);
})->name('favicon');

// A signed link: the controller checks the signature itself, so the https links
// in emails still work when the proxy hands the request over as http.
// Also by POST, with no form token: a mail program's own "Unsubscribe" button posts to this same
// link (one-click unsubscribe, RFC 8058), from its servers and without the reader's browser. The
// link's signature is what proves the request, as it does for the GET.
Route::match(['get', 'post'], '/newsletter/unsubscribe', NewsletterUnsubscribeController::class)
    ->withoutMiddleware([
        // Laravel 13's name, and 12's: the servers run either for a minute while a deploy's packages go in.
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
    ])
    ->name('newsletter.unsubscribe');

// The button in the email after a declined first payment: on to Stripe's page for that
// payment while it is open, else to the checkout (a signed link, checked by the controller).
Route::get('/billing/pay/{followUp}', PurchaseFollowUpLinkController::class)
    ->whereNumber('followUp')
    ->middleware('throttle:30,1')
    ->name('billing.follow-up');

// The Listen Android app (mobile/, App\Http\Controllers\AppShellController): where it starts,
// signing in through the phone's browser, the phone's messaging token, and the file that lets
// links to the site open in the app.
Route::get('/.well-known/assetlinks.json', [AppShellController::class, 'assetLinks'])
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        // Laravel 13's name, and 12's: the servers run either for a minute while a deploy's packages go in.
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
        InAppMode::class,
    ])
    ->name('app.assetlinks');
// The same for the iPhone app (Apple asks for this address, without an ending).
Route::get('/.well-known/apple-app-site-association', [AppShellController::class, 'appleAppSiteAssociation'])
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        // Laravel 13's name, and 12's: the servers run either for a minute while a deploy's packages go in.
        PreventRequestForgery::class,
        ValidateCsrfToken::class,
        EnsureUserIsNotBlocked::class,
        CaptureAdClickId::class,
        InAppMode::class,
    ])
    ->name('app.apple-links');
Route::prefix('app')->group(function (): void {
    Route::get('/start', [AppShellController::class, 'start'])->name('app.start');
    Route::get('/signin/start', [AppShellController::class, 'signInStart'])->middleware('throttle:20,1,app-signin-start')->name('app.signin.start');
    // A purchase page asked for in the app opens here, in the phone's browser, signed in.
    Route::get('/continue', [AppShellController::class, 'continueOnWeb'])->middleware('throttle:20,1,app-continue')->name('app.continue');
    Route::get('/signin/complete', [AppShellController::class, 'signInComplete'])->middleware('throttle:10,1,app-signin-complete')->name('app.signin.complete');
    Route::middleware(['auth', 'throttle:30,1,app-devices'])->group(function (): void {
        Route::post('/devices', [AppShellController::class, 'registerDevice'])->name('app.devices.register');
        Route::delete('/devices', [AppShellController::class, 'forgetDevice'])->name('app.devices.forget');
    });
});

// Short links to the apps' pages on the stores, for posts, stories and printed material:
// /ios and /android (and /iphone). Each sends the visitor to the store page set in
// config/services.php, so the link in a post stays right if a store address ever changes.
// Not permanent (302): nothing keeps the old address. Any ?utm_... on the link is dropped.
foreach (['ios' => 'ios_app', 'iphone' => 'ios_app', 'android' => 'android_app'] as $short => $app) {
    Route::get('/'.$short, fn () => redirect()->away((string) config("services.{$app}.store_url"), 302, ['Cache-Control' => 'no-store']))
        ->withoutMiddleware([
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            PreventRequestForgery::class,
            ValidateCsrfToken::class,
            EnsureUserIsNotBlocked::class,
            CaptureAdClickId::class,
            InAppMode::class,
        ])
        ->name('app.store.'.$short);
}

// Listen Agents: an agent's link page (and QR code), in the agent's language.
Route::get('/talk/{slug}', [AgentCallController::class, 'talk'])
    ->where('slug', '[a-z0-9-]{3,90}')->name('agent-talk');

Route::group([
    'prefix' => LaravelLocalization::setLocale(),
    'middleware' => ['localize', 'rememberedLocale', 'localeSessionRedirect', 'localizationRedirect'],
], function (): void {
    Route::get('/', [HomeController::class, 'index'])->name('home');
    Route::get('/pricing', [HomeController::class, 'pricingPage'])->name('pricing');
    Route::get('/voice-samples', [HomeController::class, 'samplesPage'])->name('samples');
    // Listen Agents, for visitors: what a voice agent does, shown working.
    Route::view('/voice-agents', 'agents.landing')->middleware(EnsureAgentsOpen::class)->name('agents-landing');
    Route::get('/free-trial', [HomeController::class, 'startFreeTrial'])->name('trial.start');
    Route::get('/premium-pack', [CharPackController::class, 'start'])->name('pack.start');
    Route::get('/ai-text-to-speech', [HomeController::class, 'seoLandingPage'])->defaults('page', 'ai_text_to_speech')->name('seo.ai-text-to-speech');
    Route::get('/ai-voice-generator', [HomeController::class, 'seoLandingPage'])->defaults('page', 'ai_voice_generator')->name('seo.ai-voice-generator');
    Route::get('/text-to-speech-arabic', [HomeController::class, 'seoLandingPage'])->defaults('page', 'text_to_speech_arabic')->name('seo.text-to-speech-arabic');
    Route::get('/text-to-speech', [HomeController::class, 'seoLandingPage'])->defaults('page', 'text_to_speech')->name('seo.text-to-speech');
    Route::get('/arabic-dialects', [HomeController::class, 'dialectHubPage'])->name('seo.arabic-dialects');
    Route::get('/arabic-dialects/{region}', [HomeController::class, 'dialectRegionPage'])
        ->whereIn('region', SeoDialectPages::regionSlugs())
        ->name('seo.dialect-region');
    Route::get('/arabic-dialects/{dialect}', [HomeController::class, 'dialectPage'])
        ->whereIn('dialect', SeoDialectPages::slugs())
        ->name('seo.dialect');
    Route::get('/english-accents', [HomeController::class, 'accentHubPage'])->name('seo.english-accents');
    // Guides: how-to articles (App\Support\SeoGuides).
    Route::get('/guides', [HomeController::class, 'guidesPage'])->name('seo.guides');
    Route::get('/guides/{guide}', [HomeController::class, 'guidePage'])
        ->whereIn('guide', SeoGuides::slugs())
        ->name('seo.guide');
    Route::get('/'.SeoComparePages::SLUG, [HomeController::class, 'comparePage'])->name('seo.compare');
    // One of Listen's own films, where the picture in a newsletter leads (App\Support\SiteVideos).
    Route::get('/watch/{video}', WatchVideoController::class)->where('video', '[a-z0-9-]{1,60}')->name('watch');
    // Text to speech in Claude (App\Support\SeoClaudePage).
    Route::get('/'.SeoClaudePage::SLUG, [HomeController::class, 'claudePage'])->name('seo.claude');
    // An AI agent for WhatsApp (App\Support\SeoWhatsAppPage): there only while members can connect a number.
    Route::get('/'.SeoWhatsAppPage::SLUG, [HomeController::class, 'whatsappPage'])->name('seo.whatsapp');
    Route::get('/{feature}', [HomeController::class, 'featurePage'])
        ->whereIn('feature', SeoFeaturePages::slugs())
        ->name('seo.feature');
    Route::get('/english-accents/{accent}', [HomeController::class, 'accentPage'])
        ->whereIn('accent', SeoEnglishPages::slugs())
        ->name('seo.accent');
    Route::view('/privacy-policy', 'legal.privacy')->name('legal.privacy');
    Route::view('/terms-of-service', 'legal.terms')->name('legal.terms');
    Route::view('/cookie-policy', 'legal.cookies')->name('legal.cookies');
    Route::get('/browsers-extension', [ExtensionController::class, 'show'])->name('browsers-extension.page');
    Route::get('/developers', [DeveloperController::class, 'docs'])->name('developers');
    // The addresses people guess for the API docs lead to them, as /contact does to /contact-us.
    foreach (['/api', '/api-docs', '/docs'] as $guess) {
        Route::get($guess, fn () => redirect()->route('developers', status: 301));
    }

    // A shared voice's page: anyone holding the link (VoiceShareController).
    Route::get('/s/{token}', [VoiceShareController::class, 'show'])->where('token', '[A-Za-z0-9]{1,40}')->name('share.show');

    // A pay link from Listen's own agent (App\Services\Billing\PayLinks): a plan paid for before there
    // is an account. Named billing.* so the apps never serve it (InApp::sellsRoute). Neither guest nor
    // auth: a signed-in member who opens one is sent to the checkout, and a visitor pays here.
    Route::prefix('pay/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->name('billing.pay-link.')->group(function (): void {
        Route::get('/', [PayLinkController::class, 'show'])->middleware('throttle:30,1,pay-link-view')->name('show');
        Route::post('/email', [PayLinkController::class, 'email'])->middleware('throttle:pay-link-email')->name('email');
        Route::post('/sign-in', [PayLinkController::class, 'signIn'])->middleware('throttle:pay-link-email')->name('sign-in');
        Route::post('/pay', [PayLinkController::class, 'pay'])->middleware('throttle:pay-link-pay')->name('pay');
        Route::post('/finish', [PayLinkController::class, 'finish'])->middleware('throttle:pay-link-finish')->name('finish');
        Route::post('/email/change', [PayLinkController::class, 'changeEmail'])->middleware('throttle:pay-link-email')->name('change-email');
    });

    Route::get('/contact-us', [ContactController::class, 'show'])->name('contact');
    Route::post('/contact-us', [ContactController::class, 'submit'])->middleware('throttle:contact')->name('contact.submit');
    Route::get('/contact', fn () => redirect()->route('contact', status: 301));
    Route::post('/contact', [ContactController::class, 'submit'])->middleware('throttle:contact');

    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware(['auth.method:email', 'throttle:login'])
            ->name('login.submit');

        // An invitation (/register?ref=CODE) is recorded here, as at the old demo address below.
        Route::get('/register', [AuthController::class, 'showRegister'])->middleware('referral.capture')->name('register');
        Route::post('/register', [AuthController::class, 'register'])
            ->middleware(['auth.method:email', 'throttle:register'])
            ->name('register.submit');

        Route::get('/auth/social/redirect', [AuthController::class, 'redirectToGoogle'])
            ->middleware('auth.method:google')
            ->name('auth.social.redirect');
        // "Sign in with Apple" on the website (browsers): off to Apple's page, and back.
        Route::get('/auth/apple/redirect', [AuthController::class, 'appleWebRedirect'])
            ->middleware('throttle:30,1')
            ->name('auth.apple.web');
        Route::get('/auth/apple/finish', [AuthController::class, 'appleWebFinish'])
            ->middleware('throttle:30,1')
            ->name('auth.apple.finish');
        Route::get('/auth/social/callback', [AuthController::class, 'handleGoogleCallback'])
            ->middleware('auth.method:google')
            ->name('auth.social.callback');
        // Backward-compatible aliases for existing OAuth app callback URLs.
        Route::get('/auth/google/redirect', [AuthController::class, 'redirectToGoogle'])
            ->middleware('auth.method:google');
        Route::get('/auth/google/callback', [AuthController::class, 'handleGoogleCallback'])
            ->middleware('auth.method:google');

        Route::post('/auth/phone/verify', [AuthController::class, 'phoneAuthenticate'])
            ->middleware(['auth.method:phone', 'throttle:auth-bridge'])
            ->name('auth.phone.verify');

        Route::post('/auth/firebase-google/verify', [AuthController::class, 'firebaseGoogleAuthenticate'])
            ->middleware(['auth.method:firebase_google', 'throttle:auth-bridge'])
            ->name('auth.firebase-google.verify');
        // "Sign in with Apple", from the iPhone app (AuthController::appleAuthenticate).
        Route::post('/auth/apple/verify', [AuthController::class, 'appleAuthenticate'])
            ->middleware('throttle:auth-bridge')
            ->name('auth.apple.verify');
    });

    // "Forgot your password?" on the sign-in page: ask for the link (a few an hour), then the
    // link from the email and the new password it sets. All of it works whether or not anyone
    // is signed in (a member who is signed in on one device may have forgotten it too); the
    // link works once, for an hour.
    Route::get('/forgot-password', [PasswordResetController::class, 'showForgot'])
        ->middleware('auth.method:email')
        ->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])
        ->middleware(['auth.method:email', 'throttle:password-reset'])
        ->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showReset'])
        ->where('token', '[A-Za-z0-9]{20,128}')
        ->middleware(['auth.method:email', 'throttle:30,1'])
        ->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware(['auth.method:email', 'throttle:10,1'])
        ->name('password.update');

    // Confirming the email of an account made with an email and a password. The
    // link works whether or not the member is signed in, and confirms only the
    // account it was made for; a new link is a few an hour.
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->whereNumber('id')
        ->where('hash', '[0-9a-f]{40}')
        ->middleware('throttle:10,1')
        ->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware(['auth', 'throttle:verify-email'])
        ->name('verification.send');

    // The Listen app: the plan page that stands in for every purchase page there, and the page
    // that hands a member who signed in through the browser back to the app.
    Route::middleware('auth')->group(function (): void {
        Route::get('/app/plan', [AppShellController::class, 'plan'])->name('app.plan');
        Route::get('/app/upgrade', [AppShellController::class, 'upgrade'])->name('app.upgrade');
        // Extra credits from the Android app: bought in the phone's browser, signed in.
        Route::get('/app/extra-credits', [AppShellController::class, 'extraCredits'])->middleware('throttle:30,1')->name('app.extra-credits');
        Route::get('/app/signin/done', [AppShellController::class, 'signInDone'])->name('app.signin.done');
        // The old address of a page that is gone; its two buttons too, for a phone that still has it open.
        Route::match(['get', 'post'], '/app/consent', [AppShellController::class, 'pastConsent'])->name('app.consent');
        Route::post('/app/consent/withdraw', [AppShellController::class, 'pastConsent'])->name('app.consent.withdraw');
    });

    // "Delete my account": a member deletes their own account, on the site and in the apps
    // (App\Http\Controllers\AccountDeletionController). The last page is for someone who no
    // longer has an account, so it asks for no sign-in.
    Route::middleware('auth')->group(function (): void {
        Route::get('/account/delete', [AccountDeletionController::class, 'show'])->name('account.delete');
        Route::post('/account/delete', [AccountDeletionController::class, 'destroy'])->middleware('throttle:6,1')->name('account.delete.confirm');
    });
    Route::get('/account/deleted', [AccountDeletionController::class, 'done'])->name('account.deleted');

    // The old address of the free demo page: one step to the dashboard, by sign-up or sign-in for a
    // visitor. It works for ever (ads, newsletters, invitations already sent, the phone apps). The
    // language redirects are skipped, so /demo without a language is one step too; an invitation's
    // code is kept on the way. Nothing that waits for another service runs here.
    Route::get('/demo', OpenDashboardController::class)
        ->middleware('referral.capture')
        ->withoutMiddleware(['localeSessionRedirect', 'localizationRedirect'])
        ->name('demo.page');

    // What the free characters, the free designed voice and the sample call are used through.
    Route::middleware(['referral.capture'])->group(function () {
        Route::middleware(['auth', 'subscription.sync', 'demo.free'])->group(function () {
            Route::post('/demo/quota', [HomeController::class, 'demoQuota'])->name('demo.quota');
            // Spending the demo needs a confirmed email (Google and phone sign-ins have one).
            Route::post('/demo', [HomeController::class, 'demo'])->middleware('demo.verified')->name('demo.run');
            Route::post('/preview', [HomeController::class, 'preview'])->middleware('demo.verified')->name('demo.preview');
            // Voice Design's one take, beside the text studio (App\Support\VoiceDesign).
            Route::post('/demo/voice-design', [HomeController::class, 'designVoice'])->middleware(['demo.verified', 'throttle:6,1,demo-voice-design'])->name('demo.voice-design');
            // The Voice agents tab: a live call with a sample business's agent, from the member's free
            // test seconds, and the time left after it (App\Support\Agents\DemoAgent).
            Route::post('/demo/agent-call', [DemoAgentController::class, 'start'])->middleware(['demo.verified', 'throttle:6,1,demo-agent-call'])->name('demo.agent-call');
            Route::get('/demo/agent-call', [DemoAgentController::class, 'left'])->middleware('throttle:30,1,demo-agent-left')->name('demo.agent-left');
        });
    });

    // Dub my video: the page for everyone it is open to; the rest needs an account.
    Route::get('/dub-my-video', [VideoDubController::class, 'show'])->name('dub.page');
    Route::middleware(['auth', 'subscription.sync'])->prefix('dub-my-video')->group(function (): void {
        Route::post('/', [VideoDubController::class, 'store'])->middleware('throttle:10,1,dub-store')->name('dub.store');
        // The video itself, sent in pieces before the dub is asked for.
        Route::post('/upload', [VideoDubController::class, 'startUpload'])->middleware('throttle:10,1,dub-upload')->name('dub.upload.start');
        Route::get('/{code}/status', [VideoDubController::class, 'status'])->where('code', '[A-Za-z0-9]{32}')->name('dub.status');
        Route::get('/{code}/watch', [VideoDubController::class, 'watch'])->where('code', '[A-Za-z0-9]{32}')->name('dub.watch');
        Route::get('/{code}/download', [VideoDubController::class, 'download'])->where('code', '[A-Za-z0-9]{32}')->name('dub.download');
    });
    // Each piece of a video: kept light (no plan check), many a minute for a large one.
    // Each limit counts on its own (the third part names it): the pieces never use up the dub's.
    Route::middleware(['auth', 'throttle:600,1,dub-piece'])->post('/dub-my-video/upload/{id}', [VideoDubController::class, 'uploadChunk'])
        ->where('id', '[A-Za-z0-9]{40}')->name('dub.upload.chunk');

    // Transcribe on the dashboard (App\Http\Controllers\TranscribeController): checking a file,
    // sending it, starting it, and what a member does with a transcript.
    Route::middleware(['auth', 'subscription.sync'])->prefix('dashboard/transcribe')->group(function (): void {
        Route::post('/check', [TranscribeController::class, 'check'])->middleware('throttle:60,1,transcribe-check')->name('transcribe.check');
        Route::post('/upload', [TranscribeController::class, 'startUpload'])->middleware('throttle:20,1,transcribe-upload')->name('transcribe.upload.start');
        Route::post('/', [TranscribeController::class, 'store'])->middleware('throttle:20,1,transcribe-store')->name('transcribe.store');
        Route::patch('/{code}', [TranscribeController::class, 'update'])->where('code', 'tr_[a-z0-9]{24}')->middleware('throttle:120,1,transcribe-edit')->name('transcribe.update');
        Route::delete('/{code}', [TranscribeController::class, 'destroy'])->where('code', 'tr_[a-z0-9]{24}')->name('transcribe.destroy');
        Route::post('/{code}/translate', [TranscribeController::class, 'translate'])->where('code', 'tr_[a-z0-9]{24}')->middleware('throttle:20,1,transcribe-translate')->name('transcribe.translate');
    });
    // Each piece of a file: kept light (no plan check), many a minute for a large one.
    Route::middleware(['auth', 'throttle:600,1,transcribe-piece'])->post('/dashboard/transcribe/upload/{id}', [TranscribeController::class, 'uploadChunk'])
        ->where('id', '[A-Za-z0-9]{40}')->name('transcribe.upload.chunk');
    // What the page reads while it works, and the files it downloads: these skip the billing sync.
    Route::middleware(['auth', 'throttle:240,1,transcribe-read'])->prefix('dashboard/transcribe')->group(function (): void {
        Route::get('/', [TranscribeController::class, 'index'])->name('transcribe.index');
        Route::get('/{code}', [TranscribeController::class, 'show'])->where('code', 'tr_[a-z0-9]{24}')->name('transcribe.show');
        Route::get('/{code}/audio', [TranscribeController::class, 'audio'])->where('code', 'tr_[a-z0-9]{24}')->name('transcribe.audio');
        Route::get('/{code}/peaks', [TranscribeController::class, 'peaks'])->where('code', 'tr_[a-z0-9]{24}')->name('transcribe.peaks');
        Route::get('/{code}/export/{format}', [TranscribeController::class, 'export'])->where(['code' => 'tr_[a-z0-9]{24}', 'format' => 'txt|srt|vtt|docx'])->name('transcribe.export');
    });

    Route::middleware(['auth'])->group(function () {
        Route::get('/referral/stats', [ReferralController::class, 'stats'])->name('referral.stats');
        Route::post('/referral/share', [ReferralController::class, 'share'])->name('referral.share');
    });

    // What an open studio page asks while it works, every few seconds: these only
    // read, so they skip the billing sync the pages run.
    Route::middleware(['auth'])->group(function () {
        Route::get('/dashboard/jobs/latest', [DashboardController::class, 'latest'])->name('dashboard.jobs.latest');
        Route::get('/dashboard/jobs/older', [DashboardController::class, 'older'])->name('dashboard.jobs.older');
        Route::get('/dashboard/jobs/{job}', [DashboardController::class, 'show'])->whereNumber('job')->name('dashboard.jobs.show');
        Route::get('/dashboard/usage-breakdown', [DashboardController::class, 'usageBreakdown'])->name('dashboard.usage-breakdown');
        Route::get('/dashboard/csrf-token', [DashboardController::class, 'csrfToken'])->name('dashboard.csrf-token');
    });

    Route::middleware(['auth', 'subscription.sync'])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::post('/dashboard/hand-over', [DashboardController::class, 'handOver'])->middleware('throttle:studio-generate')->name('dashboard.hand-over');
        Route::post('/dashboard/queue', [DashboardController::class, 'queue'])->middleware('throttle:studio-generate')->name('dashboard.queue');
        // The member's pronunciations, from the studio's panel.
        Route::post('/dashboard/pronunciations', [PronunciationController::class, 'store'])->middleware('throttle:60,1')->name('dashboard.pronunciations.save');
        // "Did this sound right?" on a voice the member made, in the studio or the free demo.
        // "Share this voice": a voice's link, made or stopped from the member's Share panel.
        Route::post('/voice-shares', [VoiceShareController::class, 'store'])->middleware('throttle:30,1,voice-shares')->name('voice-shares.store');
        Route::post('/voice-shares/stop', [VoiceShareController::class, 'stop'])->middleware('throttle:30,1,voice-shares-stop')->name('voice-shares.stop');
        Route::post('/voice-shares/sent', [VoiceShareController::class, 'sent'])->middleware('throttle:60,1,voice-shares-sent')->name('voice-shares.sent');
        Route::post('/voice-ratings', [VoiceRatingController::class, 'store'])->middleware('throttle:60,1,voice-ratings')->name('voice-ratings.store');
        // "How is Listen so far?": a member's stars for Listen itself, from the studio's sheet.
        Route::post('/listen-rating/ask', [ListenRatingController::class, 'ask'])->middleware('throttle:30,1,listen-rating-ask')->name('listen-rating.ask');
        Route::post('/listen-rating', [ListenRatingController::class, 'store'])->middleware('throttle:20,1,listen-rating')->name('listen-rating.store');
        // The owner's direct link to the same question, for a member the studio does not ask (one who works through the API).
        Route::get('/dashboard/rate', [ListenRatingController::class, 'open'])->middleware('throttle:30,1,listen-rating-open')->name('listen-rating.open');
        Route::delete('/dashboard/pronunciations/{pronunciation}', [PronunciationController::class, 'destroy'])->whereNumber('pronunciation')->middleware('throttle:60,1')->name('dashboard.pronunciations.delete');
        Route::post('/dashboard/generate', [DashboardController::class, 'queue'])->middleware('throttle:studio-generate')->name('dashboard.generate');
        Route::delete('/dashboard/jobs/{job}', [DashboardController::class, 'destroy'])->name('dashboard.jobs.destroy');
        Route::delete('/dashboard/demo-jobs/{generation}', [DashboardController::class, 'destroyDemo'])->name('dashboard.demo-jobs.destroy');
        Route::put('/dashboard/favorite-voices', [FavoriteVoicesController::class, 'update'])->name('dashboard.favorite-voices');

        Route::get('/billing', [BillingController::class, 'index'])->name('billing.page');
        Route::get('/billing/pack', [CharPackController::class, 'show'])->name('billing.pack');
        Route::post('/billing/pack/card', [CharPackController::class, 'payByCard'])->middleware('throttle:billing-card')->name('billing.pack.card');
        Route::post('/billing/pack/card/confirm', [CharPackController::class, 'confirmCard'])->middleware('throttle:20,1')->name('billing.pack.card.confirm');
        // Extra credits for paid plans, from the studio's dialog (App\Services\Billing\ExtraCredits).
        Route::get('/billing/extra-credits', [ExtraCreditsController::class, 'offer'])->middleware('throttle:60,1')->name('billing.extra-credits');
        Route::post('/billing/extra-credits/card', [ExtraCreditsController::class, 'payByCard'])->middleware('throttle:billing-card')->name('billing.extra-credits.card');
        Route::post('/billing/extra-credits/card/confirm', [ExtraCreditsController::class, 'confirmCard'])->middleware('throttle:20,1')->name('billing.extra-credits.card.confirm');
        Route::post('/billing/extra-credits/transfer', [ExtraCreditsController::class, 'transfer'])->middleware('throttle:6,1')->name('billing.extra-credits.transfer');
        Route::get('/billing/manual', [ManualPaymentController::class, 'instructions'])->name('billing.manual.instructions');
        Route::post('/billing/manual/confirm', [ManualPaymentController::class, 'confirm'])->name('billing.manual.confirm');
        Route::get('/manage-subscription', [BillingController::class, 'manage'])->name('manage-subscription.page');
        Route::post('/billing/subscribe', [BillingController::class, 'subscribe'])->middleware('throttle:billing-card')->name('billing.subscribe');
        Route::post('/billing/plan-change/preview', [BillingController::class, 'planChangePreview'])->middleware('throttle:30,1')->name('billing.plan-change.preview');
        Route::post('/billing/trial/setup', [TrialBillingController::class, 'setup'])->middleware('throttle:billing-card')->name('billing.trial.setup');
        Route::post('/billing/trial/confirm', [TrialBillingController::class, 'confirm'])->middleware('throttle:billing-card')->name('billing.trial.confirm');
        Route::post('/billing/payment-method/intent', [BillingController::class, 'paymentMethodIntent'])->middleware('throttle:billing-card')->name('billing.payment-method.intent');
        Route::post('/billing/payment-method', [BillingController::class, 'updatePaymentMethod'])->middleware('throttle:billing-card')->name('billing.payment-method');
        Route::post('/billing/cancel', [BillingController::class, 'cancel'])->name('billing.cancel');
        // The offer shown before the reason, when a member presses "Cancel subscription" (CancelOffers).
        Route::post('/billing/cancel-offer/shown', [BillingController::class, 'cancelOfferShown'])->middleware('throttle:20,1')->name('billing.cancel-offer.shown');
        Route::post('/billing/cancel-offer/accept', [BillingController::class, 'acceptCancelOffer'])->middleware('throttle:10,1')->name('billing.cancel-offer.accept');
        Route::post('/billing/cancel-offer/pay', [BillingController::class, 'payUnpaidOffer'])->middleware('throttle:10,1')->name('billing.cancel-offer.pay');
        Route::post('/billing/resume', [BillingController::class, 'resume'])->name('billing.resume');
        // "Keep my plan": the lower plan waiting for the renewal is called off.
        Route::post('/billing/plan-change/keep', [BillingController::class, 'keepPlan'])->middleware('throttle:10,1')->name('billing.plan-change.keep');
        Route::post('/billing/sync', [BillingController::class, 'sync'])->name('billing.sync');
        Route::get('/billing/invoices/{invoiceId}/view', [BillingController::class, 'viewInvoice'])->name('billing.invoice.view');
        Route::get('/billing/invoices/{invoiceId}/download', [BillingController::class, 'downloadInvoice'])->name('billing.invoice.download');

        Route::post('/browsers-extension/api-key/regenerate', [ExtensionController::class, 'regenerateApiKey'])->name('browsers-extension.key.regenerate');
        Route::post('/browsers-extension/api-key/revoke', [ExtensionController::class, 'revokeApiKey'])->name('browsers-extension.key.revoke');
        Route::get('/browsers-extension/download', [ExtensionController::class, 'download'])->name('browsers-extension.download');

        // Developer API keys (the API itself is routes/v1.php).
        Route::get('/dashboard/api-keys', [DeveloperController::class, 'keys'])->name('developers.keys');
        Route::post('/dashboard/api-keys', [DeveloperController::class, 'store'])->middleware('throttle:20,1')->name('developers.keys.store');
        Route::put('/dashboard/api-keys/{apiKey}', [DeveloperController::class, 'update'])->middleware('throttle:30,1')->name('developers.keys.update');
        Route::delete('/dashboard/api-keys/{apiKey}', [DeveloperController::class, 'revoke'])->middleware('throttle:30,1')->name('developers.keys.revoke');

        // Voice Cloning lives under dashboard for signed-in users.
        Route::prefix('dashboard/voice-cloning')->group(function (): void {
            // Page accessible to all auth users (free users see upgrade prompt).
            Route::get('/', [VoiceCloningController::class, 'index'])->name('voice-cloning.index');
            // Actions require paid plan (enforced in controller).
            Route::post('/', [VoiceCloningController::class, 'store'])->name('voice-cloning.store');
            Route::get('/status/{id}', [VoiceCloningController::class, 'status'])->name('voice-cloning.status');
            Route::post('/{id}/retry', [VoiceCloningController::class, 'retry'])->name('voice-cloning.retry');
            Route::post('/{id}/consent', [VoiceCloningController::class, 'replaceConsent'])->name('voice-cloning.consent');
            Route::delete('/{id}', [VoiceCloningController::class, 'destroy'])->name('voice-cloning.destroy');
        });

        // Voice Design: its own section of the dashboard. Who sees it and who may design: App\Support\VoiceDesign.
        Route::prefix('dashboard/voice-design')->group(function (): void {
            Route::get('/', [VoiceDesignController::class, 'index'])->name('voice-design.index');
            // "Write it for me" is text only, so the demo's members may use it too.
            Route::post('/enhance', [VoiceDesignController::class, 'enhance'])->middleware('throttle:20,1,voice-design-enhance')->name('voice-design.enhance');
            Route::post('/', [VoiceDesignController::class, 'design'])->middleware('throttle:10,1,voice-design')->name('voice-design.design');
            Route::post('/{id}/keep', [VoiceDesignController::class, 'keep'])->whereNumber('id')->middleware('throttle:30,1')->name('voice-design.keep');
            Route::delete('/{id}', [VoiceDesignController::class, 'destroy'])->whereNumber('id')->middleware('throttle:30,1')->name('voice-design.destroy');
        });

        // A new member's first page: voice-overs or a voice agent (shown once, after sign-up).
        Route::get('/start', StartController::class)->name('onboarding.start');

        // Listen Agents: the owner's side (App\Http\Controllers\AgentController). The names say
        // voice-agents because agents.* already names the AI-agent discovery files.
        Route::prefix('agents')->middleware(EnsureAgentsOpen::class)->group(function (): void {
            Route::get('/', [AgentController::class, 'index'])->name('voice-agents.index');
            Route::get('/new', [AgentController::class, 'create'])->name('voice-agents.create');
            Route::post('/', [AgentController::class, 'store'])->middleware('throttle:10,1,agent-write')->name('voice-agents.store');
            Route::get('/{agent}', [AgentController::class, 'show'])->where('agent', 'agt_[a-z0-9]{24}')->name('voice-agents.show');
            Route::get('/{agent}/setup', [AgentController::class, 'edit'])->where('agent', 'agt_[a-z0-9]{24}')->name('voice-agents.edit');
            Route::patch('/{agent}', [AgentController::class, 'update'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:60,1')->name('voice-agents.update');
            Route::post('/{agent}/write', [AgentController::class, 'write'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:10,1,agent-write')->name('voice-agents.write');
            Route::post('/{agent}/correct', [AgentController::class, 'correct'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:30,1')->name('voice-agents.correct');
            // Knowledge → Social media links: read the website again for its accounts.
            Route::post('/{agent}/links', [AgentController::class, 'findLinks'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:6,1,agent-links')->name('voice-agents.links');
            Route::get('/{agent}/links', [AgentController::class, 'linkReads'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:120,1')->name('voice-agents.links.reads');
            // A page already open asks whether the agent was changed on another device (AgentStamp).
            Route::get('/{agent}/stamp', [AgentController::class, 'stamp'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:120,1')->name('voice-agents.stamp');
            Route::get('/{agent}/site', [AgentController::class, 'siteState'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:120,1')->name('voice-agents.site');
            Route::post('/{agent}/site', [AgentController::class, 'siteRead'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:4,10,agent-site')->name('voice-agents.site.read');
            Route::post('/{agent}/test-call', [AgentController::class, 'testCall'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:10,1,agent-test')->name('voice-agents.test-call');
            Route::delete('/{agent}', [AgentController::class, 'destroy'])->where('agent', 'agt_[a-z0-9]{24}')->name('voice-agents.destroy');
            // What the agent knows from files: upload, list, see what it learned, read again, remove.
            Route::get('/{agent}/files', [AgentFileController::class, 'index'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:120,1')->name('voice-agents.files.index');
            Route::post('/{agent}/files', [AgentFileController::class, 'store'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:30,1,agent-files')->name('voice-agents.files.store');
            Route::get('/{agent}/files/{source}', [AgentFileController::class, 'show'])->where(['agent' => 'agt_[a-z0-9]{24}', 'source' => '[0-9]+'])->name('voice-agents.files.show');
            Route::post('/{agent}/files/{source}/retry', [AgentFileController::class, 'retry'])->where(['agent' => 'agt_[a-z0-9]{24}', 'source' => '[0-9]+'])->middleware('throttle:10,1')->name('voice-agents.files.retry');
            Route::delete('/{agent}/files/{source}', [AgentFileController::class, 'destroy'])->where(['agent' => 'agt_[a-z0-9]{24}', 'source' => '[0-9]+'])->name('voice-agents.files.destroy');
            Route::get('/{agent}/install-status', [AgentController::class, 'installStatus'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:30,1')->name('voice-agents.install-status');
            Route::get('/{agent}/plugin/{platform}', [AgentController::class, 'plugin'])->where(['agent' => 'agt_[a-z0-9]{24}', 'platform' => 'wordpress'])->middleware('throttle:20,1')->name('voice-agents.plugin');
            // WhatsApp: the owner's own number (App\Http\Controllers\AgentWhatsAppController), for
            // those WhatsAppAccess::shownTo() lets in.
            Route::post('/{agent}/whatsapp/connect', [AgentWhatsAppController::class, 'connect'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:10,1,agent-whatsapp-connect')->name('voice-agents.whatsapp.connect');
            Route::get('/{agent}/whatsapp/connect', [AgentWhatsAppController::class, 'openInBrowser'])->where('agent', 'agt_[a-z0-9]{24}')->middleware('throttle:20,1')->name('voice-agents.whatsapp.browser');
            Route::patch('/{agent}/whatsapp/numbers/{number}', [AgentWhatsAppController::class, 'update'])->where(['agent' => 'agt_[a-z0-9]{24}', 'number' => '[0-9]+'])->middleware('throttle:30,1')->name('voice-agents.whatsapp.update');
            // Five tries a minute, as Meta allows few registrations for a number (and a PIN is six digits).
            Route::post('/{agent}/whatsapp/numbers/{number}/pin', [AgentWhatsAppController::class, 'pin'])->where(['agent' => 'agt_[a-z0-9]{24}', 'number' => '[0-9]+'])->middleware('throttle:5,1,agent-whatsapp-pin')->name('voice-agents.whatsapp.pin');
            Route::delete('/{agent}/whatsapp/numbers/{number}', [AgentWhatsAppController::class, 'disconnect'])->where(['agent' => 'agt_[a-z0-9]{24}', 'number' => '[0-9]+'])->middleware('throttle:10,1')->name('voice-agents.whatsapp.disconnect');
            Route::post('/{agent}/whatsapp/chats/{thread}/write', [AgentWhatsAppController::class, 'write'])->where(['agent' => 'agt_[a-z0-9]{24}', 'thread' => '[0-9]+'])->middleware('throttle:20,1,agent-whatsapp-write')->name('voice-agents.whatsapp.write');
            Route::post('/{agent}/whatsapp/chats/{thread}/resume', [AgentWhatsAppController::class, 'resume'])->where(['agent' => 'agt_[a-z0-9]{24}', 'thread' => '[0-9]+'])->middleware('throttle:30,1')->name('voice-agents.whatsapp.resume');
        });

        // Connecting a WhatsApp number in the phone's browser, for the app's members: outside
        // /agents, which the phone hands back to the app (AgentWhatsAppController::openInBrowser).
        Route::get('/connect-whatsapp/{agent}', [AgentWhatsAppController::class, 'page'])->where('agent', 'agt_[a-z0-9]{24}')->middleware(EnsureAgentsOpen::class)->name('voice-agents.whatsapp.page');

        // Legacy user URL kept as redirect to dashboard voice-cloning section.
        Route::get('/voice-cloning', function () {
            $user = auth()->user();
            $plan = app(PlanAccessService::class)->resolveActivePlanForUserId((int) $user->id);

            if (! VoiceCloningAccess::allows($user, $plan) && ! VoiceCloningAccess::showsUpgrade($user, $plan)) {
                return redirect()->route('dashboard');
            }

            return redirect()->to(route('dashboard').'#voiceCloningSection', 301);
        });
    });
});
