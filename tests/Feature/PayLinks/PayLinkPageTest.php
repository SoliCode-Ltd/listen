<?php

namespace Tests\Feature\PayLinks;

use App\Models\PayLink;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Billing\CheckoutPlans;
use App\Services\LocalizedPricingService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Stripe\ApiRequestor;
use Tests\Feature\InApp\InAppTestCase;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * The pay link page (App\Http\Controllers\PayLinkController, resources/views/pay-link): what a
 * visitor sees when they open a "Pay now" link, and that opening it changes nothing.
 */
class PayLinkPageTest extends TestCase
{
    use RefreshDatabase;

    /** Another company or product, as the page's own words would name it (CLAUDE.md; the Egypt line names no way to pay). */
    private const COMPANIES = '/stripe|whatsapp|واتساب|apple|google|visa|mastercard|instapay|vodafone|إنستاباي|فودافون/iu';

    private FakeStripeHttpClient $stripe;

    private Plan $pro;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.key' => 'pk_test_fake',
            'services.stripe.secret' => 'sk_test_fake',
            'cashier.key' => 'pk_test_fake',
            'cashier.secret' => 'sk_test_fake',
            'listen.pay_links.enabled' => true,
        ]);
        $this->stripe = new FakeStripeHttpClient;
        ApiRequestor::setHttpClient($this->stripe);

        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'is_active' => true]);
        $this->pro = Plan::factory()->create([
            'slug' => 'pro', 'name' => 'Pro', 'price_cents' => 1000, 'is_active' => true,
            'stripe_price_monthly' => 'price_pro_m', 'stripe_price_yearly' => 'price_pro_y',
            'discount_percentage' => 30, 'discount_duration' => 'forever', 'discount_ends_at' => null,
            'stripe_coupon_id' => 'listen_pro_discount_30_forever',
        ]);
        // The checkout's own price read, warm: opening a page then asks Stripe nothing at all.
        Cache::put('stripe_price_meta:price_pro_m', ['amount_cents' => 1000, 'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1], now()->addHours(12));
        Cache::put('stripe_price_meta:price_pro_y', ['amount_cents' => 10000, 'currency' => 'USD', 'interval' => 'year', 'interval_count' => 1], now()->addHours(12));
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_opening_a_link_creates_nothing(): void
    {
        [$link, $token] = $this->link();
        $before = $link->fresh()->getAttributes();
        $this->travel(5)->minutes();

        $response = $this->page($token, ['User-Agent' => 'WhatsApp/2.24.1 A'])->assertOk()
            ->assertSee('<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">', false)
            ->assertSee('<meta name="referrer" content="strict-origin">', false)
            ->assertSee(e(__('pay_link.plan_monthly', ['plan' => 'Pro'])), false)
            ->assertCookie('listen_demo_device');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
        $this->assertSame('strict-origin', $response->headers->get('Referrer-Policy'));

        // Nothing written, nothing made: not the row, not a session value, not a user, nothing at Stripe.
        $this->assertSame($before, $link->fresh()->getAttributes());
        $response->assertSessionMissing('pay_links');
        $this->assertSame(1, PayLink::query()->count());
        $this->assertSame(0, User::query()->count());
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_the_page_loads_no_script_but_stripes(): void
    {
        [, $token] = $this->link();

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $html = (string) $this->page($token)->assertOk()->getContent();

            $this->assertStringContainsString('<script src="https://js.stripe.com/v3/"></script>', $html);
            preg_match_all('/<script\b[^>]*\bsrc="([^"]+)"/i', $html, $sources);
            $this->assertSame(['https://js.stripe.com/v3/'], array_values(array_unique($sources[1])), 'A script from somewhere else.');
            foreach (['googletagmanager', 'gtag(', 'fbq(', 'clarity', '/landed', 'listen-agent.js', 'agent-widget', 'wa.me', 'whatsappWidget', 'purchase_event_code'] as $tracker) {
                $this->assertStringNotContainsStringIgnoringCase($tracker, $html, $tracker);
            }

            // The page's own words, and every word its script may show, name no other company.
            $this->assertDoesNotMatchRegularExpression(self::COMPANIES, $this->visibleText($html), $locale);
            $config = $this->scriptConfig($html);
            foreach ($config['i18n'] as $key => $words) {
                $this->assertDoesNotMatchRegularExpression(self::COMPANIES, (string) $words, "i18n.{$key}");
            }
            $this->assertArrayNotHasKey('url', $config);
        }
    }

    public function test_the_page_shows_the_checkouts_own_price_and_offer(): void
    {
        SiteSetting::set('pricing_forced_country_code', 'EG', 'billing');
        SiteSetting::set('manual_instapay_enabled', '1', 'billing');
        SiteSetting::set('manual_instapay_number', '0123456789', 'billing');
        [, $token] = $this->link();
        $register = route('register', ['plan' => 'pro', 'billing_cycle' => 'monthly', 'payment_method' => 'instapay']);

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $plan = app(CheckoutPlans::class)->plan('pro', app(LocalizedPricingService::class)->resolveCountryContext());
            $html = (string) $this->page($token)->assertOk()
                ->assertSee('<bdi dir="ltr" id="pay-amount">'.e($plan['monthly']['amount_formatted']).'</bdi>', false)
                ->assertSee(e($plan['discount_terms']['monthly']), false)
                // Local currency only: no "charged as" dollars line.
                ->assertDontSee('id="pay-charged"', false)
                // The full price, crossed out beside the offer price, in the same currency.
                ->assertSee('<s class="pay-was" id="pay-was" ><bdi dir="ltr">'.e(app(LocalizedPricingService::class)->convertedQuoteFromUsd((int) \App\Models\Plan::query()->where('slug', 'pro')->value('price_cents'), 'monthly', app(LocalizedPricingService::class)->resolveCountryContext(), 'stripe', $locale)['amount_formatted']).'</bdi></s>', false)
                ->assertSee('<a href="'.e($register).'">'.e(__('pay_link.egypt', ['methods' => __('ui.billing.payment_method_instapay')])).'</a>', false)
                ->getContent();
            $this->assertTrue($plan['monthly']['is_converted']);
            $this->assertStringNotContainsString($plan['monthly']['base_usd_formatted'], $this->visibleText($html));

            // It names only the way to pay that is on, and only on that line.
            $this->assertStringNotContainsString($locale === 'ar' ? 'فودافون' : 'Vodafone', $html);
            $this->assertSame(1, substr_count($html, (string) __('ui.billing.payment_method_instapay')));
            // The wallet is charged the dollars the card is.
            $this->assertSame((int) $plan['monthly']['base_usd_cents'], $this->scriptConfig($html)['walletCents']);
        }

        // Outside Egypt, or with the other ways to pay off, there is no such line.
        SiteSetting::set('manual_instapay_enabled', '0', 'billing');
        app()->setLocale('en');
        $this->page($token)->assertOk()->assertDontSee('class="pay-egypt"', false);

        // Both on: both named, joined by the page's own "or".
        SiteSetting::set('manual_instapay_enabled', '1', 'billing');
        SiteSetting::set('manual_vodafone_cash_enabled', '1', 'billing');
        SiteSetting::set('manual_vodafone_cash_number', '0123456780', 'billing');
        $this->page($token)->assertOk()->assertSee('Or pay by InstaPay or Vodafone Cash', false);
    }

    public function test_a_signed_in_member_is_sent_to_the_checkout(): void
    {
        [$link, $token] = $this->link();
        $before = $link->fresh()->getAttributes();

        $this->actingAs(User::factory()->create())
            ->getLocalizedRoute('billing.pay-link.show', ['token' => $token])
            ->assertRedirect(route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'monthly']));
        $this->assertSame($before, $link->fresh()->getAttributes());

        // Every step answers the same: pay from the account's own checkout, never a second account.
        $this->postJsonLocalizedRoute('billing.pay-link.email', ['email' => 'new@example.com'], ['token' => $token])
            ->assertStatus(409)->assertJson(['ok' => false, 'state' => 'signed_in', 'redirect' => route('billing.page', ['plan' => 'pro', 'billing_cycle' => 'monthly'])]);
        $this->postJsonLocalizedRoute('billing.pay-link.pay', $this->payBody(), ['token' => $token])
            ->assertStatus(409)->assertJson(['state' => 'signed_in']);
        $this->assertSame($before, $link->fresh()->getAttributes());
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_each_state_says_what_to_do_and_shows_no_email(): void
    {
        $email = 'payer@example.com';
        $member = User::factory()->create(['email' => $email]);
        $states = [
            'expired' => $this->link(['status' => PayLink::OPEN, 'expires_at' => now()->subDay()]),
            'used' => $this->link(['status' => PayLink::CLAIMED, 'email' => $email, 'user_id' => $member->id, 'created_account' => true, 'claimed_at' => now()]),
            'unclaimed' => $this->link(['status' => PayLink::UNCLAIMED, 'email' => $email]),
            'locked' => $this->link(['status' => PayLink::LOCKED, 'reason' => 'declines', 'email' => $email]),
        ];
        $expect = [
            'expired' => ['expired_title', 'expired_body', 'see_plans', route('pricing')],
            // Without the paying browser's session, a paid link is only "used", whatever became of it.
            'used' => ['used_title', 'used_body', 'sign_in', route('login')],
            'unclaimed' => ['used_title', 'used_body', 'sign_in', route('login')],
            'locked' => ['locked_title', 'locked_body', 'see_plans', route('pricing')],
        ];

        foreach ($states as $state => [, $token]) {
            [$title, $body, $button, $href] = $expect[$state];
            $this->assertFinal($this->page($token)->assertOk(), $title, $body, $button, $href, $email);
        }

        // A token no link has (or none at all): "missing", with a 404.
        $this->assertFinal($this->page(Str::random(48))->assertNotFound(), 'missing_title', 'unavailable_body', 'see_plans', route('pricing'), $email);

        // Switched off: a link not paid yet is "unavailable".
        [, $token] = $this->link(['email' => $email, 'status' => PayLink::PAYING]);
        config(['listen.pay_links.enabled' => false]);
        $this->assertFinal($this->page($token)->assertOk(), 'unavailable_title', 'unavailable_body', 'see_plans', route('pricing'), $email);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_the_apps_never_serve_a_pay_link(): void
    {
        [$link, $token] = $this->link();
        $before = $link->fresh()->getAttributes();
        // By their own addresses: inside the app the site's own links to them already lead to the plan page.
        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
            ValidateCsrfToken::class,
        ]);

        $response = $this->withHeaders(['User-Agent' => InAppTestCase::IPHONE_APP_UA])->get('/pay/'.$token);
        $response->assertRedirect();
        $this->assertStringEndsWith('/app/plan', (string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));

        foreach (['pay' => $this->payBody(), 'email' => ['email' => 'new@example.com'], 'finish' => [], 'email/change' => ['email' => 'new@example.com']] as $step => $body) {
            $this->withHeaders(['User-Agent' => InAppTestCase::IPHONE_APP_UA])->postJson('/pay/'.$token.'/'.$step, $body)
                ->assertForbidden()->assertJson(['ok' => false]);
        }
        // Android, with plans hidden (the default): the same.
        $this->withHeaders(['User-Agent' => InAppTestCase::APP_UA])->postJson('/pay/'.$token.'/email', ['email' => 'new@example.com'])
            ->assertForbidden();

        $this->assertSame($before, $link->fresh()->getAttributes());
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_the_page_reads_right_in_arabic(): void
    {
        [, $token] = $this->link(['locale' => 'ar']);
        app()->setLocale('ar');
        $plan = app(CheckoutPlans::class)->plan('pro', app(LocalizedPricingService::class)->resolveCountryContext());
        $amount = $plan['monthly']['amount_formatted'];

        $this->page($token)->assertOk()
            ->assertSee('<html lang="ar" dir="rtl"', false)
            ->assertSee(e(__('pay_link.email_label', [], 'ar')), false)
            ->assertSee(e(__('pay_link.continue', [], 'ar')), false)
            ->assertSee(e(__('pay_link.renews_monthly', [], 'ar')), false)
            ->assertSee('type="email" id="pay-email" name="email" inputmode="email" autocomplete="email" dir="ltr"', false)
            ->assertSee('<bdi dir="ltr" id="pay-amount">'.e($amount).'</bdi>', false)
            // Amounts inside a sentence keep their own direction.
            ->assertSee(e(__('pay_link.pay', ['amount' => "\u{2066}".$amount."\u{2069}"], 'ar')), false)
            ->assertSee(e(__('pay_link.plan_monthly', ['plan' => $this->pro->getLocalizedName('ar')], 'ar')), false);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', __('pay_link.email_label', [], 'ar'));
    }

    /**
     * "This email already has a Listen account" shows, under its title, the email the visitor typed
     * (as text, from their own input), in a cell of the page's direction; "Use another email" stays below.
     */
    public function test_the_existing_account_panel_shows_the_email_typed_under_its_title(): void
    {
        [, $token] = $this->link();

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $html = (string) $this->page($token)->assertOk()->getContent();
            $this->assertSame(1, preg_match('#<section class="pay-existing pay-box pay-section" id="pay-existing" hidden>(.*?)</section>#s', $html, $panel), $locale);
            $this->assertMatchesRegularExpression('#^\s*<h2>[^<]+</h2>\s*<p class="pay-existing-email"><bdi dir="ltr" id="pay-existing-shown"></bdi></p>\s*<p>#', $panel[1], $locale);
            $this->assertLessThan(strpos($panel[1], 'id="pay-other-email"'), strpos($panel[1], 'id="pay-existing-shown"'));
            $this->assertStringContainsString("if ($('pay-existing-shown')) $('pay-existing-shown').textContent = email;", $html);
            $this->assertStringContainsString('.pay-body .pay-existing .pay-existing-email { text-align: start;', $html);
        }
    }

    public function test_a_paid_link_says_in_arabic_that_the_plan_it_was_sent_for_is_paid(): void
    {
        [, $token] = $this->link(['locale' => 'ar', 'status' => PayLink::CLAIMED, 'email' => 'payer@example.com', 'claimed_at' => now()]);
        app()->setLocale('ar');

        $this->page($token)->assertOk()
            ->assertSee('<p>الباقة التي أُرسل لها هذا الرابط مدفوعة بالفعل. سجّل الدخول لاستخدامها.</p>', false);
    }

    public function test_every_pay_link_string_exists_in_both_languages_and_names_no_company(): void
    {
        $en = $this->flatten(require lang_path('en/pay_link.php'));
        $ar = $this->flatten(require lang_path('ar/pay_link.php'));

        $this->assertSame(array_keys($en), array_keys($ar));
        foreach ($en + array_combine(array_map(fn ($k) => 'ar.'.$k, array_keys($ar)), $ar) as $key => $words) {
            $this->assertDoesNotMatchRegularExpression(self::COMPANIES, $words, $key);
        }
        foreach (array_keys($ar) as $key) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ar[$key], "ar.{$key}");
        }
        // The Egypt line takes the ways to pay from the checkout's own names, never written here.
        $this->assertDoesNotMatchRegularExpression(self::COMPANIES, $en['egypt']);
        $this->assertDoesNotMatchRegularExpression(self::COMPANIES, $ar['egypt']);
        // The page also shows these words of the checkout's own.
        foreach (['ui.billing.decline_no_funds', 'ui.billing.decline_card_details', 'ui.billing.decline_try_again', 'ui.billing.decline_refused',
            'ui.billing.invalid_card_details', 'ui.billing.card_form_unavailable', 'ui.billing.wallet_or_card', 'ui.auth.phone_too_many_requests'] as $key) {
            foreach (['en', 'ar'] as $locale) {
                $this->assertDoesNotMatchRegularExpression(self::COMPANIES, __($key, [], $locale), "{$locale}: {$key}");
            }
        }
    }

    /**
     * The day it is deployed: the files are on the server before the migrations are run by
     * hand. Every link is "missing", and every step answers cleanly, with no error and no write.
     */
    public function test_before_the_migration_every_link_is_missing_and_nothing_breaks(): void
    {
        [, $token] = $this->link();
        Schema::drop('pay_links');
        Once::flush();

        try {
            $this->assertFalse(PayLink::ready());

            $this->assertFinal($this->page($token)->assertNotFound(), 'missing_title', 'unavailable_body', 'see_plans', route('pricing'), null);
            foreach (['email' => ['email' => 'a@example.com'], 'pay' => $this->payBody(), 'finish' => [], 'change-email' => ['email' => 'a@example.com']] as $step => $body) {
                $this->postJsonLocalizedRoute('billing.pay-link.'.$step, $body, ['token' => $token])
                    ->assertNotFound()->assertExactJson(['ok' => false, 'state' => 'missing']);
            }
            $this->postLocalizedRoute('billing.pay-link.sign-in', ['email' => 'a@example.com'], ['token' => $token])
                ->assertRedirect(route('billing.pay-link.show', ['token' => $token]));
            // A member who is signed in is not sent anywhere either: there is no link to send them by.
            $this->actingAs(User::factory()->create())->getLocalizedRoute('billing.pay-link.show', ['token' => $token])->assertNotFound();
            $this->assertSame([], $this->stripe->requests);
            $this->assertSame(1, User::query()->count());
        } finally {
            // On MySQL a dropped table is not given back by the test's transaction: make it again.
            if (! Schema::hasTable('pay_links')) {
                (require database_path('migrations/2026_12_28_090000_create_pay_links_table.php'))->up();
            }
            Once::flush();
        }
    }

    /** Switched off (the default): the page says so, and no step takes a payment or makes anything. */
    public function test_with_the_switch_off_every_step_answers_unavailable(): void
    {
        [$link, $token] = $this->link();
        $before = $link->fresh()->getAttributes();
        config(['listen.pay_links.enabled' => false]);

        $this->assertFinal($this->page($token)->assertOk(), 'unavailable_title', 'unavailable_body', 'see_plans', route('pricing'), null);
        $this->postJsonLocalizedRoute('billing.pay-link.email', ['email' => 'new@example.com'], ['token' => $token])
            ->assertStatus(410)->assertJson(['ok' => false, 'state' => 'unavailable', 'message' => __('pay_link.unavailable_body')]);
        $this->postJsonLocalizedRoute('billing.pay-link.pay', $this->payBody(), ['token' => $token])
            ->assertStatus(410)->assertJson(['ok' => false, 'state' => 'unavailable']);
        // finish and Change belong to a browser that paid: this one did not.
        $this->postJsonLocalizedRoute('billing.pay-link.finish', [], ['token' => $token])->assertForbidden()->assertJson(['state' => 'used']);
        $this->postJsonLocalizedRoute('billing.pay-link.change-email', ['email' => 'new@example.com'], ['token' => $token])->assertForbidden();
        // "Sign in to continue", posted by hand with an email that has an account: back to the page, which says why.
        $member = User::factory()->create(['email' => 'member@example.com']);
        $this->postLocalizedRoute('billing.pay-link.sign-in', ['email' => 'member@example.com'], ['token' => $token])
            ->assertRedirect(route('billing.pay-link.show', ['token' => $token]));
        $this->assertNull(session('url.intended'));

        $this->assertSame([], $this->stripe->requests);
        $this->assertSame([$member->id], User::query()->pluck('id')->all());
        $this->assertSame($before, $link->fresh()->getAttributes());

        // The same for a link that has expired while switched on: no hand-over from a page that no longer pays.
        config(['listen.pay_links.enabled' => true]);
        [$expired, $expiredToken] = $this->link(['expires_at' => now()->subMinute()]);
        $this->postLocalizedRoute('billing.pay-link.sign-in', ['email' => 'member@example.com'], ['token' => $expiredToken])
            ->assertRedirect(route('billing.pay-link.show', ['token' => $expiredToken]));
        $this->assertNull(session('url.intended'));
        $this->assertNull($expired->fresh()->handed_over_at);
    }

    /**
     * The wallet button is shared with the checkout, the plan pack, the card update and the
     * extra-credits dialog. The pay page's two options were added to it; for every page that
     * passes neither, it must draw and run exactly as it did before. The checkout and the
     * extra-credits dialog are rendered twice for the same member and data: with today's
     * component, and with the component as it was at 8f02c658 (kept in tests/fixtures). With
     * the new lines taken out of today's and the two lines they replace taken out of the old,
     * the two pages are the same, line for line.
     */
    public function test_the_checkout_and_the_extra_credits_dialog_draw_the_wallet_as_before(): void
    {
        $member = User::factory()->create(['subscription_status_checked_at' => now()]);
        $pages = [
            'the checkout' => fn (): string => (string) $this->actingAs($member)->getLocalizedRoute('billing.page')->assertOk()->getContent(),
            'the extra-credits dialog' => fn (): string => view('components.extra-credits-dialog', ['canBuyExtraCredits' => true])->render(),
        ];

        $now = array_map(fn (\Closure $render): array => $this->lines($render()), $pages);
        // The same pages with the component as it was: its old file is found first.
        View::getFinder()->prependLocation(base_path('tests/fixtures/wallet-button-8f02c658'));
        View::getFinder()->flush();
        $before = array_map(fn (\Closure $render): array => $this->lines($render()), $pages);

        foreach (array_keys($pages) as $page) {
            $this->assertNotSame($before[$page], $now[$page], "{$page}: the fixture is the component as it was, not as it is.");
            $this->assertContains('<div class="wallet-pay" id="'.($page === 'the checkout' ? 'wallet' : 'xc-wallet').'" hidden>', $now[$page], $page);

            $today = $this->without($now[$page], [
                "if (typeof options.onOpen === 'function' && !options.emailRequired) button.on('click', function (event) { options.onOpen(); event.resolve(); });",
                "// emailRequired: the wallet's sheet asks for the payer's email (a page with no account to take it from).",
                'if (options.emailRequired) {',
                "button.on('click', function (event) {",
                "if (typeof options.onOpen === 'function') options.onOpen();",
                'event.resolve({ emailRequired: true });',
                '});',
                '}',
            ]);
            $today = $this->without($today, [
                "// What the wallet handed over (with emailRequired, the payer's email).",
                'var wallet = event.billingDetails || {};',
            ]);
            $today = $this->without($today, [
                "params: { billing_details: typeof options.billingDetails === 'function' ? options.billingDetails(wallet) : (options.billingDetails || {}) },",
            ]);
            $today = $this->without($today, [
                "if (typeof options.billingDetails === 'function') {",
                "return options.onConfirm(String(result.paymentMethod.id || ''), null, { email: String(wallet.email || ''), name: String(wallet.name || '') });",
                '}',
            ]);
            $old = $this->without($before[$page], ["if (typeof options.onOpen === 'function') button.on('click', function (event) { options.onOpen(); event.resolve(); });"]);
            $old = $this->without($old, ['params: { billing_details: options.billingDetails || {} },']);

            $this->assertSame($old, $today, "{$page} draws or runs the wallet differently from before.");
        }

        // No page but the pay page passes either new option: each keeps the old paths.
        foreach (['billing', 'billing-pack', 'manage-subscription', 'components/extra-credits-dialog'] as $view) {
            $source = (string) file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString('window.ListenWalletButton(', $source, $view);
            $this->assertStringNotContainsString('emailRequired', $source, $view);
            $this->assertDoesNotMatchRegularExpression('/billingDetails:\s*(function|\(|[A-Za-z_$][\w$]*\s*=>)/', $source, $view);
        }
    }

    /** A link to Pro, monthly, with a known token. @return array{0: PayLink, 1: string} */
    private function link(array $attributes = []): array
    {
        $token = Str::random(48);
        $link = PayLink::query()->forceCreate(array_merge([
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => Crypt::encryptString($token),
            'plan_id' => $this->pro->id,
            'plan_slug' => 'pro',
            'billing_cycle' => 'monthly',
            'locale' => 'en',
            'channel' => 'chat',
            'status' => PayLink::OPEN,
            'expires_at' => now()->addDays(7),
        ], $attributes));

        return [$link, $token];
    }

    private function page(string $token, array $headers = []): TestResponse
    {
        return $this->withHeaders($headers)->getLocalizedRoute('billing.pay-link.show', ['token' => $token]);
    }

    /** @return array<string, mixed> */
    private function payBody(): array
    {
        return ['email' => 'new@example.com', 'payment_method' => 'pm_card_x', 'quote' => str_repeat('a', 40), 'amount' => 700];
    }

    /** A final state: its title, one sentence, one button, the theme switch working, and never an email. */
    private function assertFinal(TestResponse $response, string $title, string $body, string $button, string $href, ?string $email): void
    {
        $html = (string) $response->getContent();
        $response->assertSee('<h1>'.e(__('pay_link.'.$title)).'</h1>', false)
            ->assertSee(e(__('pay_link.'.$body)), false)
            ->assertSee('<a class="pay-btn" href="'.e($href).'">'.e(__('pay_link.'.$button)).'</a>', false)
            ->assertSee('data-theme-toggle', false)
            ->assertSee("document.querySelectorAll('[data-theme-toggle]')", false)
            ->assertDontSee('id="pay-form"', false)
            ->assertDontSee('js.stripe.com', false);
        $this->assertStringNotContainsString('var cfg', $html);
        if ($email !== null) {
            $this->assertStringNotContainsString($email, $html);
        }
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /** The words a person reads: the text, and the alt, aria-label, placeholder and title attributes. */
    private function visibleText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        preg_match_all('/\s(?:alt|aria-label|placeholder|title)="([^"]*)"/i', $html, $attributes);

        return html_entity_decode(strip_tags($html).' '.implode(' ', $attributes[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return array<string, mixed> the page script's settings (pay-link/script) */
    private function scriptConfig(string $html): array
    {
        $this->assertSame(1, preg_match('/var cfg = (\{.*?\});\n/', $html, $match), 'No page script.');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    private function flatten(array $words, string $prefix = ''): array
    {
        $flat = [];
        foreach ($words as $key => $value) {
            if (is_array($value)) {
                $flat += $this->flatten($value, $prefix.$key.'.');
            } else {
                $flat[$prefix.$key] = (string) $value;
            }
        }

        return $flat;
    }

    /** @return list<string> the rendered output's lines, trimmed, without the empty ones */
    private function lines(string $html): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $html)), fn (string $line) => $line !== ''));
    }

    /**
     * The lines with one run of $block taken out (the first place the whole run stands together).
     *
     * @param  list<string>  $lines
     * @param  list<string>  $block
     * @return list<string>
     */
    private function without(array $lines, array $block): array
    {
        $size = count($block);
        for ($i = 0; $i + $size <= count($lines); $i++) {
            if (array_slice($lines, $i, $size) === $block) {
                array_splice($lines, $i, $size);

                return $lines;
            }
        }
        $this->fail("These lines were not found together:\n".implode("\n", $block));
    }
}
