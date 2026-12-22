<?php

namespace App\Http\Controllers;

use App\Models\PayLink;
use App\Services\Billing\CharPackCardPayment;
use App\Services\Billing\PayLinkCheckout;
use App\Services\Billing\TrialOutcomeService;
use App\Services\Billing\UnpaidRenewalOffers;
use App\Services\BillingLifecycleService;
use App\Services\StripeWebhookEmailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

class StripeWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        BillingLifecycleService $billingLifecycleService,
        StripeWebhookEmailService $stripeWebhookEmailService,
        TrialOutcomeService $trialOutcomeService,
    )
    {
        $payload = $request->getContent();
        $signature = (string) $request->header('Stripe-Signature', '');
        $secret = trim((string) config('services.stripe.webhook_secret', ''));

        if ($secret === '' && ! app()->environment(['local', 'testing'])) {
            Log::error('Stripe webhook secret is missing in a non-local environment.');

            return response('Webhook secret is not configured.', 503);
        }

        try {
            if ($secret !== '') {
                $event = Webhook::constructEvent($payload, $signature, $secret);
            } else {
                $event = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
            }
        } catch (SignatureVerificationException $exception) {
            Log::warning('Stripe webhook signature verification failed.', [
                'error' => $exception->getMessage(),
            ]);

            return response('Invalid signature.', 400);
        } catch (\Throwable $exception) {
            Log::warning('Stripe webhook payload parse failed.', [
                'error' => $exception->getMessage(),
            ]);

            return response('Invalid payload.', 400);
        }

        $type = (string) ($event->type ?? '');
        $eventId = trim((string) ($event->id ?? ''));
        // An event counts as handled only once it has been. While one delivery is
        // being handled, others are turned away for a few minutes (Stripe sends them
        // again), so a worker that dies halfway never has Stripe's retries ignored.
        $eventCacheKey = $eventId !== '' ? "stripe_webhook_event_processed:{$eventId}" : null;
        $handlingCacheKey = $eventId !== '' ? "stripe_webhook_event_processing:{$eventId}" : null;

        if ($eventCacheKey !== null) {
            if (! Cache::add($handlingCacheKey, now()->timestamp, now()->addMinutes(10))) {
                return response('Webhook is being handled', 409);
            }

            if (Cache::has($eventCacheKey)) {
                Cache::forget($handlingCacheKey);

                return response('Webhook already handled', 200);
            }
        }

        $customerId = trim((string) ($event->data->object->customer ?? ''));

        // A pay link's payment (App\Services\Billing\PayLinkCheckout): its account is made first, so
        // the handlers below find the member by the Stripe customer, as for any other purchase.
        // Whatever happens there, the event is handled below as it always was: a failure is
        // logged by ids only (an error's own words can hold an email) and never stops the rest.
        // Nothing at all before the pay_links table exists (files uploaded ahead of the migration).
        if (in_array($type, PayLinkCheckout::WEBHOOK_EVENTS, true) && PayLink::ready()) {
            try {
                app(PayLinkCheckout::class)->fromWebhook($event);
            } catch (\Throwable $exception) {
                Log::error('Stripe webhook: the pay link step failed.', [
                    'event_id' => $eventId,
                    'type' => $type,
                    'error' => class_basename($exception),
                ]);
            }
        }

        try {
            match ($type) {
                'checkout.session.completed' => $billingLifecycleService->syncUserByStripeCustomerId($customerId),
                'invoice.payment_failed' => $billingLifecycleService->handlePaymentFailed($event->data->object),
                'invoice.paid', 'invoice.payment_succeeded' => $this->invoicePaid($event->data->object, $billingLifecycleService),
                'customer.subscription.created',
                'customer.subscription.updated',
                'customer.subscription.deleted',
                'customer.deleted' => $billingLifecycleService->syncUserByStripeCustomerId(
                    $type === 'customer.deleted'
                        ? trim((string) ($event->data->object->id ?? ''))
                        : $customerId
                ),
                // A schedule that carried a lower plan ended in Stripe (let go, cancelled or done):
                // the change is settled, and the sync reads the subscription it left.
                'subscription_schedule.released',
                'subscription_schedule.canceled',
                'subscription_schedule.completed',
                'subscription_schedule.aborted' => $this->scheduleEnded($event->data->object, $billingLifecycleService, $customerId),
                // One-time character packs.
                'payment_intent.succeeded' => app(CharPackCardPayment::class)->handlePaymentSucceeded($event->data->object),
                'charge.refunded' => app(CharPackCardPayment::class)->handleChargeRefunded($event->data->object),
                default => null,
            };

            // A first payment the bank declined: noted for its follow-up email, with the bank's reason
            // when Stripe sends it (Newsletter → Purchase follow-ups). Renewals have their own path above.
            if ($type === 'invoice.payment_failed') {
                app(\App\Services\Billing\PurchaseFollowUps::class)->paymentFailed($event->data->object);
            } elseif ($type === 'payment_intent.payment_failed' || $type === 'charge.failed') {
                app(\App\Services\Billing\PurchaseFollowUps::class)->declineReason($event->data->object);
            }

            $trialOutcomeService->handleStripeEvent($event);
            app(\App\Services\Billing\AdsPurchases::class)->handleStripeEvent($event);
            // A report: it never stops what follows.
            rescue(fn () => app(\App\Services\Billing\ChatGptAdsConversions::class)->handleStripeEvent($event));
            // How the member paid, for Billing → Payments and the dashboard.
            app(\App\Services\Billing\PaymentLedger::class)->handleStripeEvent($event);
            $stripeWebhookEmailService->sendForEvent($event);

            // A subscription or a payment changed: the dashboard's income figures are read again.
            if (str_starts_with($type, 'customer.subscription.') || str_starts_with($type, 'invoice.') || $type === 'charge.refunded') {
                app(\App\Services\Analytics\BusinessStatsService::class)->forget();
            }
        } catch (\Throwable $exception) {
            if ($handlingCacheKey !== null) {
                Cache::forget($handlingCacheKey);
            }

            Log::warning('Stripe webhook business handling failed.', [
                'event_id' => $eventId,
                'type' => $type,
                'customer_id' => $customerId,
                'error' => $exception->getMessage(),
            ]);

            return response('Webhook processing failed.', 500);
        }

        if ($eventCacheKey !== null) {
            Cache::put($eventCacheKey, now()->timestamp, now()->addDays(14));
            Cache::forget($handlingCacheKey);
        }

        return response('Webhook Handled', 200);
    }

    /**
     * A paid invoice: the plan is settled as before. A renewal lowered by the cancel dialog's
     * offer and paid later (on its payment page, or by Stripe's retry) marks that offer taken.
     */
    private function invoicePaid(object $invoice, BillingLifecycleService $billingLifecycleService): void
    {
        $billingLifecycleService->handlePaymentRecovered($invoice);
        rescue(fn () => app(UnpaidRenewalOffers::class)->invoicePaid($invoice), null, false);
    }

    private function scheduleEnded(object $schedule, BillingLifecycleService $billingLifecycleService, string $customerId): void
    {
        app(\App\Services\Billing\PlanChanges::class)->scheduleEnded($schedule);
        if ($customerId !== '') {
            $billingLifecycleService->syncUserByStripeCustomerId($customerId);
        }
    }
}
