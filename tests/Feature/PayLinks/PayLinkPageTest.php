<?php

namespace Tests\Feature\PayLinks;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * The pay link page (App\Http\Controllers\PayLinkController, resources/views/pay-link): what a
 * visitor sees when they open a "Pay now" link, and that opening it changes nothing.
 */
class PayLinkPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The wallet button is shared with the checkout, the plan pack, the card update and the
     * extra-credits dialog. The pay page's two options were added to it; for every page that
     * passes neither, it must draw and run exactly as it did before (8f02c658, kept in
     * tests/fixtures). Its rendered output, with the new lines taken out of today's and the
     * two lines they replace taken out of the old one, is the same, line for line.
     */
    public function test_the_checkout_and_the_extra_credits_dialog_draw_the_wallet_as_before(): void
    {
        Blade::anonymousComponentPath(base_path('tests/fixtures/wallet-button-8f02c658'), 'before');

        // The props each page gives it: the checkout, the plan pack, the card update, the extra-credits dialog.
        foreach ([['wallet', 'subscription'], ['pack-wallet', 'subscription'], ['card-wallet', 'setup'], ['xc-wallet', 'payment']] as [$id, $mode]) {
            $now = $this->lines(Blade::render('<x-wallet-button :id="$id" :mode="$mode" />', ['id' => $id, 'mode' => $mode]));
            $before = $this->lines(Blade::render('<x-before::wallet-button :id="$id" :mode="$mode" />', ['id' => $id, 'mode' => $mode]));

            $this->assertNotSame($before, $now, 'The fixture is the component as it was, not as it is.');
            $now = $this->without($now, [
                "if (typeof options.onOpen === 'function' && !options.emailRequired) button.on('click', function (event) { options.onOpen(); event.resolve(); });",
                "// emailRequired: the wallet's sheet asks for the payer's email (a page with no account to take it from).",
                'if (options.emailRequired) {',
                "button.on('click', function (event) {",
                "if (typeof options.onOpen === 'function') options.onOpen();",
                'event.resolve({ emailRequired: true });',
                '});',
                '}',
            ]);
            $now = $this->without($now, [
                "// What the wallet handed over (with emailRequired, the payer's email).",
                'var wallet = event.billingDetails || {};',
            ]);
            $now = $this->without($now, [
                "params: { billing_details: typeof options.billingDetails === 'function' ? options.billingDetails(wallet) : (options.billingDetails || {}) },",
            ]);
            $now = $this->without($now, [
                "if (typeof options.billingDetails === 'function') {",
                "return options.onConfirm(String(result.paymentMethod.id || ''), null, { email: String(wallet.email || ''), name: String(wallet.name || '') });",
                '}',
            ]);
            $before = $this->without($before, ["if (typeof options.onOpen === 'function') button.on('click', function (event) { options.onOpen(); event.resolve(); });"]);
            $before = $this->without($before, ['params: { billing_details: options.billingDetails || {} },']);

            $this->assertSame($before, $now, "The wallet button for #{$id} draws something else than before.");
        }

        // No page but the pay page passes either new option: each keeps the old paths.
        foreach (['billing', 'billing-pack', 'manage-subscription', 'components/extra-credits-dialog'] as $view) {
            $source = (string) file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringContainsString('window.ListenWalletButton(', $source, $view);
            $this->assertStringNotContainsString('emailRequired', $source, $view);
            $this->assertDoesNotMatchRegularExpression('/billingDetails:\s*(function|\(|[A-Za-z_$][\w$]*\s*=>)/', $source, $view);
        }

        // The checkout as a member sees it: today's component, called as before.
        config(['services.stripe.key' => 'pk_test_fake', 'services.stripe.secret' => 'sk_test_fake']);
        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'is_active' => true]);
        Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'is_active' => true,
            'stripe_price_monthly' => 'price_starter_m', 'stripe_price_yearly' => 'price_starter_y']);
        \Illuminate\Support\Facades\Cache::put('stripe_price_meta:price_starter_m', ['amount_cents' => 900, 'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1], now()->addHour());
        \Illuminate\Support\Facades\Cache::put('stripe_price_meta:price_starter_y', ['amount_cents' => 9000, 'currency' => 'USD', 'interval' => 'year', 'interval_count' => 1], now()->addHour());
        $checkout = (string) $this->actingAs(User::factory()->create(['subscription_status_checked_at' => now()]))
            ->getLocalizedRoute('billing.page')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="wallet-pay" id="wallet" hidden>', $checkout);
        $call = \Illuminate\Support\Str::between($checkout, "window.ListenWalletButton(stripe, 'wallet', {", 'onConfirm:');
        $this->assertStringContainsString('billingDetails: { name: userName || undefined, email: userEmail || undefined },', $call);
        $this->assertStringNotContainsString('emailRequired', $call);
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
