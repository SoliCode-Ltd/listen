<?php

namespace App\Console\Commands;

use App\Services\Billing\CheckoutPlans;
use App\Services\Billing\PayLinks;
use App\Services\LocalizedPricingService;
use Illuminate\Console\Command;
use Laravel\Cashier\Cashier;

/**
 * Read only, run by hand on live before pay links are switched on (E12): for each plan and
 * billing a pay link sells, the first payment Stripe would charge (its price, less the offer's
 * coupon) beside the amount the pay page shows and checks the invoice against (the plan's
 * amount in the database). A pay link refuses to charge when the two differ, so any drift is
 * found here first, never by a customer.
 *
 * It asks Stripe directly (never the checkout's kept copy of a price) and changes nothing,
 * here or in Stripe.
 */
class CheckPayLinkPricesCommand extends Command
{
    protected $signature = 'pay-links:check-prices';

    protected $description = 'Compare each plan\'s Stripe price and offer with what pay links show (read only)';

    /** The cents a pay link lets the invoice differ by (PayLinkCheckout's own price check). */
    private const TOLERANCE_CENTS = 1;

    public function handle(PayLinks $links, CheckoutPlans $plans, LocalizedPricingService $pricing): int
    {
        if (! CheckoutPlans::stripeReady()) {
            $this->error('Stripe\'s keys are not set: nothing to compare.');

            return self::FAILURE;
        }

        $sellable = $links->sellable();
        if ($sellable === []) {
            $this->warn('No plan is sold by card: pay links would offer nothing.');

            return self::SUCCESS;
        }

        // The amount the page shows does not depend on the visitor's country (the charge is in
        // dollars); any country gives the same base amount.
        $context = $pricing->contextForCountry('US');
        $stripe = Cashier::stripe();
        $rows = [];
        $allOk = true;

        foreach ($sellable as $slug => $sold) {
            foreach ($sold['cycles'] as $cycle) {
                $quote = $links->quote($slug, $cycle, $context, 'en');
                $priceId = $plans->priceId($slug, $cycle);
                $listen = $quote['base_usd_cents'] ?? null;
                $couponId = $quote['coupon_id'] ?? $plans->couponId($sold['plan'], $cycle);

                [$stripeCents, $problem] = $this->firstInvoiceCents($stripe, $priceId, $couponId, $cycle);
                $ok = $problem === null && $listen !== null && $stripeCents !== null
                    && abs($stripeCents - (int) $listen) <= self::TOLERANCE_CENTS;
                $allOk = $allOk && $ok;

                $rows[] = [
                    $slug,
                    $cycle,
                    $priceId !== '' ? $priceId : '—',
                    $couponId ?? '—',
                    $listen !== null ? self::dollars((int) $listen) : 'not sold',
                    $stripeCents !== null ? self::dollars($stripeCents) : '—',
                    $ok ? 'ok' : ($problem ?? 'DIFFERENT'),
                ];
            }
        }

        $this->table(['Plan', 'Billing', 'Stripe price', 'Offer coupon', 'Pay page (Listen)', 'Stripe first payment', 'Result'], $rows);
        if ($allOk) {
            $this->info('Every plan and billing matches.');

            return self::SUCCESS;
        }
        $this->error('Fix each row that is not "ok" before switching pay links on: such a link refuses to charge.');

        return self::FAILURE;
    }

    /**
     * What Stripe charges on a subscription's first invoice for this price and coupon, in cents,
     * or why it cannot be said.
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function firstInvoiceCents(object $stripe, string $priceId, ?string $couponId, string $cycle): array
    {
        if ($priceId === '') {
            return [null, 'NO PRICE'];
        }

        try {
            $price = $stripe->prices->retrieve($priceId, []);
        } catch (\Throwable $e) {
            return [null, 'PRICE UNREADABLE ('.class_basename($e).')'];
        }

        $cents = (int) ($price->unit_amount ?? 0);
        if (strtolower((string) ($price->currency ?? '')) !== 'usd') {
            return [$cents, 'NOT IN DOLLARS'];
        }
        $interval = (string) ($price->recurring->interval ?? '');
        if ($interval !== ($cycle === 'yearly' ? 'year' : 'month')) {
            return [$cents, 'WRONG INTERVAL ('.($interval !== '' ? $interval : 'none').')'];
        }
        if (! ($price->active ?? true)) {
            return [$cents, 'PRICE INACTIVE'];
        }

        if ($couponId === null || $couponId === '') {
            return [$cents, null];
        }

        try {
            $coupon = $stripe->coupons->retrieve($couponId, []);
        } catch (\Throwable $e) {
            return [null, 'COUPON UNREADABLE ('.class_basename($e).')'];
        }
        if (! ($coupon->valid ?? true)) {
            return [null, 'COUPON NOT VALID'];
        }

        // Stripe rounds a percentage off to the nearest cent, on the whole line.
        if (($coupon->percent_off ?? null) !== null) {
            return [$cents - (int) round($cents * (float) $coupon->percent_off / 100), null];
        }
        if (($coupon->amount_off ?? null) !== null) {
            if (strtolower((string) ($coupon->currency ?? '')) !== 'usd') {
                return [null, 'COUPON NOT IN DOLLARS'];
            }

            return [max(0, $cents - (int) $coupon->amount_off), null];
        }

        return [$cents, null];
    }

    private static function dollars(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}
