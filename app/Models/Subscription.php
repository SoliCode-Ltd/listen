<?php

namespace App\Models;

use App\Services\Billing\CharPackService;
use App\Services\Billing\ExtraCredits;
use App\Services\Newsletter\PaidWelcomeEmail;
use App\Services\PlanAccessService;
use App\Services\Referral\ReferralQualificationService;
use App\Support\CreditPeriod;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class Subscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'plan_id',
        'status',
        'billing_payment_state',
        'current_period_start',
        'current_period_end',
        'kept_plan_id',
        'kept_monthly_chars',
        'kept_period_chars',
        'kept_period_start',
        'kept_left_at',
        'billing_grace_ends_at',
        'billing_reminder_7d_sent_at',
        'billing_reminder_1d_sent_at',
        'billing_failed_notice_sent_at',
        'billing_downgraded_at',
    ];

    protected $casts = [
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'kept_period_start' => 'datetime',
        'kept_left_at' => 'datetime',
        'billing_grace_ends_at' => 'datetime',
        'billing_reminder_7d_sent_at' => 'datetime',
        'billing_reminder_1d_sent_at' => 'datetime',
        'billing_failed_notice_sent_at' => 'datetime',
        'billing_downgraded_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    protected static function booted(): void
    {
        // A change of plan carries the member's credits on (App\Support\CreditPeriod).
        // Before the row is written, so nothing sees the new period without them.
        static::saving(function (Subscription $subscription): void {
            try {
                CreditPeriod::carryOverPlanChange($subscription);
            } catch (\Throwable $e) {
                Log::warning('Carrying credits over a plan change failed.', [
                    'subscription_id' => $subscription->id,
                    'user_id' => $subscription->user_id,
                    'exception' => $e->getMessage(),
                ]);
            }
        });

        // When any subscription row transitions into an active paid plan
        // (whether through Stripe webhook, manual payment approval, admin
        // edit, or programmatic assignment), evaluate the referral program.
        // evaluate() is idempotent: it only promotes a pending conversion
        // once, and is a no-op if no pending conversion exists.
        // Extra credits are counted beside the plan's own credits for the period
        // (App\Services\Billing\ExtraCredits): a change of plan that keeps the period
        // changes those.
        static::saved(function (Subscription $subscription): void {
            if (! $subscription->wasChanged(['plan_id', 'status', 'current_period_start', 'current_period_end']) && ! $subscription->wasRecentlyCreated) {
                return;
            }
            try {
                app(ExtraCredits::class)->refreshBase((int) $subscription->user_id);
            } catch (\Throwable $e) {
                Log::warning('Updating extra credits after a plan change failed.', [
                    'subscription_id' => $subscription->id,
                    'user_id' => $subscription->user_id,
                    'exception' => $e->getMessage(),
                ]);
            }
        });

        static::saved(function (Subscription $subscription): void {
            try {
                if (! in_array((string) $subscription->status, ['active', 'trialing'], true)) {
                    return;
                }

                $plan = $subscription->plan()->first();
                if (! $plan || (int) $plan->price_cents <= 0) {
                    return;
                }

                $user = $subscription->user()->first();
                if (! $user) {
                    return;
                }

                if (app(PlanAccessService::class)->userHasUnpaidTrialWindow((int) $user->id)) {
                    return;
                }

                app(ReferralQualificationService::class)
                    ->evaluate($user, 'paid_plan');
            } catch (\Throwable $e) {
                Log::warning('Referral qualification evaluation failed on subscription save.', [
                    'subscription_id' => $subscription->id,
                    'user_id' => $subscription->user_id,
                    'exception' => $e->getMessage(),
                ]);
            }
        });

        // The welcome email for paid members: each time a member starts a paid plan
        // (paid online or set by an admin), never on renewals or during an unpaid trial.
        static::saved(function (Subscription $subscription): void {
            try {
                if ((string) $subscription->status !== 'active') {
                    return;
                }
                // Only the moment someone becomes paid; renewals and other saves of
                // existing members never send it.
                if (! $subscription->wasRecentlyCreated && ! $subscription->wasChanged(['plan_id', 'status'])) {
                    return;
                }
                $plan = $subscription->plan()->first();
                $user = $subscription->user()->first();
                if (! $plan || (int) $plan->price_cents <= 0 || ! $user) {
                    return;
                }
                if (app(PlanAccessService::class)->userHasUnpaidTrialWindow((int) $user->id)) {
                    return;
                }
                // A move down from a dearer paid plan (a downgrade at the renewal, for one)
                // is no welcome: the member was already paid. ("saved" still has the old row.)
                // One that ran out days ago and comes back on a cheaper plan is welcomed.
                $endedBefore = $subscription->getOriginal('current_period_end');
                if (! $subscription->wasRecentlyCreated && $subscription->wasChanged('plan_id')
                    && (string) $subscription->getOriginal('status') === 'active'
                    && ($endedBefore === null || Carbon::parse($endedBefore)->gte(now()->subDays(2)))) {
                    $before = Plan::query()->find((int) $subscription->getOriginal('plan_id'));
                    if ($before && (int) $before->price_cents > (int) $plan->price_cents) {
                        return;
                    }
                }
                app(PaidWelcomeEmail::class)->queueWelcome($user);
            } catch (\Throwable $e) {
                Log::warning('Paid welcome email check failed on subscription save.', [
                    'subscription_id' => $subscription->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        });

        // A member with pack characters left who starts a paid plan keeps them:
        // they are added to this month's allowance. Not during an unpaid trial;
        // that waits until the trial is paid (BillingTrial).
        static::saved(function (Subscription $subscription): void {
            try {
                if ((string) $subscription->status !== 'active') {
                    return;
                }
                if (! $subscription->wasRecentlyCreated && ! $subscription->wasChanged(['plan_id', 'status'])) {
                    return;
                }
                $plan = $subscription->plan()->first();
                if (! $plan || $plan->isPack() || (int) $plan->price_cents <= 0) {
                    return;
                }
                if (app(PlanAccessService::class)->userHasUnpaidTrialWindow((int) $subscription->user_id)) {
                    return;
                }
                app(CharPackService::class)->moveLeftoverToPlan($subscription);
            } catch (\Throwable $e) {
                Log::warning('Moving pack characters to the new plan failed.', [
                    'subscription_id' => $subscription->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        });
    }
}
