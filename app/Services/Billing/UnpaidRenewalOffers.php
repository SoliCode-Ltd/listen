<?php

namespace App\Services\Billing;

use App\Models\BillingSubscription;
use App\Models\CancelOffer;
use App\Models\Subscription;
use App\Models\SubscriptionCancellation;
use App\Models\User;
use App\Services\BillingLifecycleService;
use App\Support\LiveServer;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;

/**
 * The offer a member sees when they press "Cancel subscription" in a failed renewal's grace
 * days (RenewalGrace): pay the renewal now with a share off, and keep the plan. "Cancel anyway"
 * is beside it, and leads to the reason and the cancellation as before (the plan ends now).
 *
 * Who sees it: a member paying monthly by card whose renewal (never a first payment) did not
 * go through, still in its grace days, with nothing off that renewal already and no other
 * discount. Once per member in CancelOffers::ONCE_EVERY_MONTHS, the two kinds together, so a
 * card left to fail is never a way to a share off every month. Never from a server that is
 * not the live site (LiveServer: staging runs the live Stripe keys).
 *
 * A plan's standing offer the member holds (StandingDiscount) is not "another discount": it is
 * what they pay, and it is on the renewal already. The share comes off what they owe after it.
 *
 * Taking it, at Stripe: a credit note lowers the open renewal invoice by the share (no email
 * of its own), then the invoice is paid with the card on file. Declined again, the lower
 * amount stays on the invoice: the member can pay it with another card on its payment page,
 * and Stripe's own retries ask for the lower amount too. A second press only tries the
 * payment again; the invoice is never lowered twice.
 */
class UnpaidRenewalOffers
{
    /**
     * The offer this member would see now, or null when they see none. 'retry': the invoice
     * was lowered already by this member's own offer, and only the payment is left.
     *
     * @return array{percent:int, due_cents:int, off_cents:int, pay_cents:int, price_cents:int, currency:string,
     *     renews_at:Carbon, invoice_id:string, line_id:string, pay_url:string, stripe_subscription_id:string,
     *     plan_id:?int, plan_name:?string, retry:bool, standing:bool}|null standing: the renewal
     *     carries the plan's standing offer the member holds
     */
    public function termsFor(User $user): ?array
    {
        if (! LiveServer::allowsCustomerActions() || ! CancelOffer::kindsReady()) {
            return null;
        }

        $plan = Subscription::query()->with('plan')->where('user_id', $user->id)->latest('id')->first();
        if (! RenewalGrace::keeps($plan)) {
            return null;
        }
        $subscription = $this->subscriptionOf($user);
        if (! $subscription || $subscription->ended()
            || ! in_array(strtolower((string) $subscription->stripe_status), ['past_due', 'unpaid'], true)
            || trim((string) $subscription->stripe_id) === '') {
            return null;
        }

        try {
            $stripe = Cashier::stripe()->subscriptions->retrieve((string) $subscription->stripe_id, ['expand' => ['latest_invoice', 'discounts']]);
        } catch (\Throwable $e) {
            // Stripe cannot say: the dialog is the one it always was.
            Log::warning('Unpaid renewal offer: could not read the subscription at Stripe.', [
                'user_id' => $user->id, 'error' => $e->getMessage(),
            ]);

            return null;
        }

        $items = (array) ($stripe->items->data ?? []);
        $item = $items[0] ?? null;
        $price = $item->price ?? null;
        $monthly = (string) ($price->recurring->interval ?? '') === 'month' && (int) ($price->recurring->interval_count ?? 1) === 1;
        $priceCents = (int) ($price->unit_amount ?? 0) * max(1, (int) ($item->quantity ?? 1));
        $invoice = is_object($stripe->latest_invoice ?? null) ? $stripe->latest_invoice : null;

        if (! in_array((string) ($stripe->status ?? ''), ['past_due', 'unpaid'], true)
            || ! empty($stripe->cancel_at_period_end) || ! empty($stripe->cancel_at)
            || ! empty($stripe->schedule) || ! empty($stripe->pause_collection)
            || count($items) !== 1 || ! $monthly || $priceCents <= 0 || ! $invoice) {
            return null;
        }
        // Any discount but the plan's standing offer: no offer on top of it.
        $standing = StandingDiscount::on($stripe);
        if ($standing === false) {
            return null;
        }

        // The renewal that did not go through: a renewal (never a first payment), still open,
        // nothing paid on it, nothing off it, and one line, the plan's month.
        $lines = (array) ($invoice->lines->data ?? []);
        $due = (int) ($invoice->amount_due ?? 0);
        $credited = (int) ($invoice->pre_payment_credit_notes_amount ?? 0);
        // What is off the renewal already: nothing, or the standing offer the member holds alone.
        $offAlready = $this->standingOffInvoice($invoice, $standing);
        if ($offAlready === null) {
            return null;
        }
        if ((string) ($invoice->status ?? '') !== 'open'
            || (string) ($invoice->billing_reason ?? '') !== 'subscription_cycle'
            || (string) ($invoice->collection_method ?? 'charge_automatically') !== 'charge_automatically'
            || (int) ($invoice->amount_paid ?? 0) !== 0
            || count($lines) !== 1 || trim((string) ($lines[0]->id ?? '')) === '' || $due <= 0
            // Only the plan's month on it: no tax and no account balance, so the share taken off
            // the line is the share taken off what is owed.
            || (array) ($invoice->total_taxes ?? []) !== [] || (int) ($invoice->starting_balance ?? 0) !== 0
            || (int) ($invoice->total ?? 0) !== (int) ($lines[0]->amount ?? -1) - $offAlready
            || $due + $credited !== (int) ($invoice->total ?? 0)) {
            return null;
        }

        $invoiceId = (string) $invoice->id;
        $mine = $this->offerOnInvoice($user, $invoiceId);
        // Lowered by this member's own offer: only the payment is left (also when Stripe made
        // the credit note but its answer was lost). Lowered by anything else (a credit note
        // made by hand): no offer.
        $retry = $mine !== null && $mine->paid_at === null
            && $credited > 0 && $credited === (int) $mine->off_cents;
        if ($credited > 0 && ! $retry) {
            return null;
        }
        if (! $retry && app(CancelOffers::class)->usedLately($user)) {
            return null;
        }

        $full = $due + $credited;
        $off = $retry ? (int) $mine->off_cents : (int) round($full * CancelOffers::PERCENT / 100);
        if ($off <= 0 || $off >= $full) {
            return null;
        }

        return [
            'percent' => CancelOffers::PERCENT,
            'due_cents' => $full,
            'off_cents' => $off,
            'pay_cents' => $full - $off,
            // A month of the plan as this member pays it.
            'price_cents' => $standing ? StandingDiscount::priceAfter($priceCents, $standing['percent']) : $priceCents,
            'currency' => strtolower((string) ($invoice->currency ?? $price->currency ?? 'usd')),
            // The month the renewal pays for ends here: the next payment, at the full price.
            'renews_at' => Carbon::createFromTimestamp((int) ($item->current_period_end ?? $stripe->current_period_end ?? 0)),
            'invoice_id' => $invoiceId,
            'line_id' => (string) $lines[0]->id,
            'pay_url' => (string) ($invoice->hosted_invoice_url ?? ''),
            'stripe_subscription_id' => (string) $subscription->stripe_id,
            'plan_id' => $plan?->plan?->id,
            'plan_name' => $plan?->plan?->name,
            'retry' => $retry,
            'standing' => $offAlready > 0,
        ];
    }

    /**
     * What the plan's standing offer took off this renewal, in cents: 0 for a renewal with no
     * discount. Null when the renewal carries anything else (another discount, or the standing
     * offer beside one), which means no offer.
     *
     * @param  array{id:string, coupon:string, percent:float}|null  $standing  the standing offer on the subscription
     */
    private function standingOffInvoice(object $invoice, ?array $standing): ?int
    {
        $id = static fn (mixed $value): string => is_object($value) ? (string) ($value->id ?? '') : trim((string) $value);
        $discounts = array_values(array_filter(array_map($id, (array) ($invoice->discounts ?? []))));
        $amounts = array_values((array) ($invoice->total_discount_amounts ?? []));

        if ($discounts === [] && $amounts === []) {
            // An invoice made before the member's standing offer could not be this renewal.
            return $standing === null ? 0 : null;
        }
        if ($standing === null || $discounts !== [$standing['id']] || count($amounts) !== 1
            || $id($amounts[0]->discount ?? null) !== $standing['id']) {
            return null;
        }
        $off = (int) ($amounts[0]->amount ?? 0);

        return $off > 0 ? $off : null;
    }

    /** The member opened the dialog and saw the offer: noted once for this renewal. */
    public function shown(User $user): ?CancelOffer
    {
        $terms = $this->termsFor($user);

        return $terms ? $this->record($user, $terms) : null;
    }

    /**
     * "Pay … and keep my plan": the renewal is lowered by the share (once), then paid with the
     * card on file.
     *
     * @return array{paid:bool, offer:CancelOffer, terms:array, invoice:?object}
     *
     * @throws DomainException when the offer is not this member's to take (any more)
     */
    public function pay(User $user): array
    {
        try {
            return Cache::lock('cancel-offer:'.$user->id, 30)->block(8, function () use ($user): array {
                $terms = $this->termsFor($user);
                if (! $terms) {
                    throw new DomainException('The unpaid renewal offer is not available to this member.');
                }

                $offer = $this->record($user, $terms);
                if (! $terms['retry']) {
                    $creditNote = $this->lowerInvoice($user, $terms);
                    $offer->update([
                        'accepted_at' => now(),
                        'stripe_credit_note_id' => $creditNote,
                    ]);
                } elseif ($offer->accepted_at === null) {
                    // The invoice was lowered on an earlier press whose answer from Stripe was lost.
                    $offer->update(['accepted_at' => now()]);
                }

                $invoice = $this->chargeInvoice($user, $terms['invoice_id']);
                if ($invoice && (string) ($invoice->status ?? '') === 'paid') {
                    $offer->update(['paid_at' => now()]);
                    // As the "invoice paid" notice from Stripe does: the plan is on again, with
                    // the month just paid, before the dialog says so.
                    rescue(fn () => app(BillingLifecycleService::class)->handlePaymentRecovered($invoice), null, false);

                    return ['paid' => true, 'offer' => $offer->fresh(), 'terms' => $terms, 'invoice' => $invoice];
                }

                return ['paid' => false, 'offer' => $offer->fresh(), 'terms' => $terms, 'invoice' => $invoice];
            });
        } catch (LockTimeoutException) {
            throw new DomainException('The unpaid renewal offer is being taken already.');
        }
    }

    /** The member cancelled all the same: their open offer on this renewal is marked with it. */
    public function declined(User $user, string $stripeSubscriptionId, ?SubscriptionCancellation $cancellation = null): void
    {
        if (! CancelOffer::kindsReady()) {
            return;
        }

        CancelOffer::query()->unpaidOffers()
            ->where('user_id', $user->id)
            ->where('stripe_subscription_id', $stripeSubscriptionId)
            ->whereNull('paid_at')
            ->whereNull('declined_at')
            ->update([
                'declined_at' => now(),
                'subscription_cancellation_id' => $cancellation?->id,
                'updated_at' => now(),
            ]);
    }

    /** Stripe says the renewal was paid (on its payment page, or by a retry): the offer was taken. */
    public function invoicePaid(object $invoice): void
    {
        $id = trim((string) ($invoice->id ?? ''));
        if ($id === '' || ! CancelOffer::kindsReady()) {
            return;
        }

        CancelOffer::query()->unpaidOffers()
            ->where('stripe_invoice_id', $id)
            ->whereNotNull('accepted_at')
            ->whereNull('paid_at')
            ->update(['paid_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The renewal invoice is lowered by the share: a credit note on its one line, sent to no
     * one. Keyed on the invoice, so a request sent twice lowers it once. The credit note's id.
     *
     * On a renewal that carries a standing offer the credit note has a line of its own instead:
     * Stripe takes the invoice's discount off whatever is credited on the plan's line too, so
     * the share would come out smaller than the member was told.
     *
     * @param  array<string, mixed>  $terms
     */
    protected function lowerInvoice(User $user, array $terms): string
    {
        $memo = __('ui.backend.billing_unpaid_offer_memo', ['percent' => $terms['percent']]);
        $line = empty($terms['standing'])
            ? ['type' => 'invoice_line_item', 'invoice_line_item' => $terms['line_id'], 'amount' => $terms['off_cents']]
            : ['type' => 'custom_line_item', 'description' => $memo, 'quantity' => 1, 'unit_amount' => $terms['off_cents']];

        $creditNote = Cashier::stripe()->creditNotes->create([
            'invoice' => $terms['invoice_id'],
            'lines' => [$line],
            'reason' => 'order_change',
            'memo' => $memo,
            'email_type' => 'none',
            'metadata' => ['listen' => 'unpaid renewal offer', 'listen_user_id' => (string) $user->id],
        ], ['idempotency_key' => 'listen-unpaid-offer-'.$terms['invoice_id']]);

        return (string) $creditNote->id;
    }

    /**
     * The lowered invoice is paid with the card on file. Declined, or the bank asking the member
     * to confirm, is not paid: the invoice is read again, and its state is what counts.
     */
    protected function chargeInvoice(User $user, string $invoiceId): ?object
    {
        $stripe = Cashier::stripe();
        try {
            return $stripe->invoices->pay($invoiceId, []);
        } catch (\Throwable $e) {
            Log::info('Unpaid renewal offer: the lower amount was not paid.', [
                'user_id' => $user->id, 'invoice' => $invoiceId, 'error' => $e->getMessage(),
            ]);
        }

        try {
            return $stripe->invoices->retrieve($invoiceId, []);
        } catch (\Throwable) {
            return null;
        }
    }

    private function subscriptionOf(User $user): ?BillingSubscription
    {
        return BillingSubscription::query()
            ->where('user_id', $user->id)
            ->where('type', 'default')
            ->latest('id')
            ->first();
    }

    private function offerOnInvoice(User $user, string $invoiceId): ?CancelOffer
    {
        return CancelOffer::query()->unpaidOffers()
            ->where('user_id', $user->id)
            ->where('stripe_invoice_id', $invoiceId)
            ->whereNull('declined_at')
            ->latest('id')
            ->first();
    }

    /**
     * One row for the offer on this renewal while it is open: seen again, it is the same one.
     *
     * @param  array<string, mixed>  $terms
     */
    private function record(User $user, array $terms): CancelOffer
    {
        $facts = [
            'plan_id' => $terms['plan_id'],
            'plan_name' => $terms['plan_name'],
            'percent' => $terms['percent'],
            'price_cents' => $terms['due_cents'],
            'off_cents' => $terms['off_cents'],
            'currency' => $terms['currency'],
            'locale' => app()->getLocale(),
        ];
        $offer = $this->offerOnInvoice($user, $terms['invoice_id']);
        if ($offer) {
            $offer->update($facts);

            return $offer;
        }

        return CancelOffer::create($facts + [
            'kind' => CancelOffer::KIND_UNPAID,
            'user_id' => $user->id,
            'stripe_subscription_id' => $terms['stripe_subscription_id'],
            'stripe_invoice_id' => $terms['invoice_id'],
            'applies_at' => $terms['renews_at'],
            'shown_at' => now(),
        ]);
    }
}
