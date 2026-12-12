<?php

namespace App\Services\Auth;

use App\Http\Middleware\CaptureReferralVisit;
use App\Models\MemberSource;
use App\Models\User;
use App\Services\PlanAccessService;
use App\Services\Referral\ReferralQualificationService;
use App\Services\Referral\ReferralService;
use App\Support\Auth\SignUpContext;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * What every new email account gets, whichever page makes it: the account itself (with
 * the address and browser it was made from), the free plan, the referral it came with,
 * and how its member found the site; then the email that confirms the address.
 *
 * It was the sign-up form's own steps (AuthController::register), moved here so that
 * every way of making an email account makes it the same way.
 */
class MemberSignUp
{
    public function __construct(
        private readonly PlanAccessService $planAccessService,
        private readonly ReferralService $referralService,
        private readonly EmailVerificationMailer $emailVerificationMailer,
    ) {}

    /**
     * Makes the account (User::create's way, so User::created's hooks run: the free plan,
     * VisitSources::recordSignUp, VoiceShares), gives it the free plan, binds its referral,
     * and, when the context carries how its member found the site, keeps that at once: the
     * hook's own deferred record then sees it and is skipped (VisitSources::recordSignUp),
     * so a request that is not the visitor's is never kept as the source.
     *
     * With $then, only the INSERT and $then share a transaction. The rest comes after it, so
     * a failure there never undoes the account, nor leaves an account that $then did not see.
     * Without $then there is no transaction, as on the sign-up form before: the INSERT alone
     * is already whole, and a failed query in one of User::created's hooks (which carry on
     * past their own errors) then never takes the new account with it.
     *
     * @param  array{name: string, email: string, password: string}  $attributes  password already hashed
     * @param  ?string  $stripeId  a Stripe customer made for this account beforehand, written in the same INSERT
     * @param  ?\Closure(User): void  $then  run in the same transaction as the INSERT
     */
    public function create(array $attributes, SignUpContext $context, ?string $stripeId = null, ?\Closure $then = null): User
    {
        $payload = [
            'name' => $attributes['name'],
            'email' => $attributes['email'],
            'password' => $attributes['password'],
            'registration_ip' => $context->ip,
            'registration_device_id' => $context->deviceId,
            'last_seen_device_id' => $context->deviceId,
        ];

        $insert = static function () use ($payload, $stripeId, $then): User {
            $user = new User($payload);
            if ($stripeId !== null) {
                // Not fillable: only ever set by the site itself.
                $user->forceFill(['stripe_id' => $stripeId]);
            }
            $user->save();

            if ($then !== null) {
                $then($user);
            }

            return $user;
        };

        $user = $then !== null ? DB::transaction($insert) : $insert();

        $this->planAccessService->ensureFreePlanForUser($user);
        $this->bindReferral($user, $context);
        $this->keepSource($user, $context);

        return $user;
    }

    /**
     * The link that confirms the address, in the page's language. On a visitor's request it
     * goes out after the reply, so sign-up never waits for the mail server; $now sends it at
     * once (no reply to wait for). A failure is logged, and the member can send a new one.
     */
    public function sendConfirmation(User $user, string $locale, bool $now = false): void
    {
        if ($now) {
            $this->emailVerificationMailer->send($user, $locale);

            return;
        }

        $this->emailVerificationMailer->sendAfterResponse($user, $locale);
    }

    /** The referral the visitor came with, if any; never fails the sign-up. */
    private function bindReferral(User $user, SignUpContext $context): void
    {
        try {
            $code = trim((string) $context->referralCode);
            if ($code === '') {
                $this->referralService->ensureProfile($user);

                return;
            }

            $this->referralService->attachReferrerOnRegister($user, $code, $context->request());
            // A campaign that rewards the sign-up itself decides it now (the abuse guard
            // can hold it for review); other steps are decided when they happen.
            app(ReferralQualificationService::class)->evaluate($user, 'signup');
            // Only the visitor's own browser can let its referral cookie go.
            if ($context->fromVisitor) {
                Cookie::queue(Cookie::forget(CaptureReferralVisit::COOKIE_NAME));
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to bind referral on registration.', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * How the member found the site, kept now when the context carries it, or when the
     * request is not the visitor's own (the hook would keep nothing, or the wrong source).
     * The sign-up form leaves it to the hook, which also notes the phone app.
     */
    private function keepSource(User $user, SignUpContext $context): void
    {
        if ($context->visits === null && $context->fromVisitor) {
            return;
        }

        try {
            if (! MemberSource::ready() || MemberSource::query()->where('user_id', $user->id)->exists()) {
                return;
            }
            MemberSource::fromVisits((int) $user->id, $context->visits, null)->save();
        } catch (\Throwable $e) {
            Log::warning('Could not keep how a new member found the site.', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
