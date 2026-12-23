<?php

namespace App\Support\Auth;

use App\Http\Middleware\CaptureReferralVisit;
use Illuminate\Http\Request;

/**
 * What a new email account is made from, besides its name, email and password: the
 * visitor's address and browser, the referral code they came with, the page's language,
 * and how they found the site.
 *
 * Most often it is the visitor's own request (fromRequest: the sign-up form). When the
 * account is made without the visitor's request in hand, it is what was read from that
 * visitor's request earlier (fromCapture), so the account still records the visitor,
 * never the server that happens to make it.
 */
final readonly class SignUpContext
{
    /**
     * @param  ?array<string, mixed>  $visits  how the visitor found the site (VisitSources::read), when it is saved
     *                                         at once; null leaves it to the new account's own hook (User::created)
     * @param  bool  $fromVisitor  whether the visitor's own browser is making this request (its cookies may be changed)
     */
    public function __construct(
        public ?string $ip,
        public ?string $deviceId,
        public ?string $referralCode,
        public string $locale,
        public ?array $visits,
        public bool $fromVisitor,
        public ?Request $request = null,
    ) {}

    /** The visitor's own request: the account's hooks read how they found the site from it. */
    public static function fromRequest(Request $request, string $locale): self
    {
        return new self(
            ip: $request->ip(),
            deviceId: DeviceCookie::idFrom($request),
            referralCode: self::clean($request->cookie(CaptureReferralVisit::COOKIE_NAME, '')),
            locale: $locale,
            visits: null,
            fromVisitor: true,
            request: $request,
        );
    }

    /**
     * What was read from the visitor's request earlier: ip, device, referral and visits.
     * $fromVisitor is true only when the visitor's own browser runs this request (its
     * referral cookie is then let go).
     *
     * @param  array<string, mixed>  $capture
     */
    public static function fromCapture(array $capture, string $locale, bool $fromVisitor = false): self
    {
        $visits = $capture['visits'] ?? null;

        return new self(
            ip: self::clean($capture['ip'] ?? null),
            deviceId: self::clean($capture['device'] ?? null),
            referralCode: self::clean($capture['referral'] ?? null),
            locale: $locale,
            visits: is_array($visits) ? $visits : null,
            fromVisitor: $fromVisitor,
        );
    }

    /**
     * The request the referral is matched on (ReferralService reads its address, its
     * device cookie and its session). The visitor's own request when there is one; else
     * one rebuilt from what was read, with no session, so the referral falls back to the
     * visitor's device and then their address, never the server's.
     */
    public function request(): Request
    {
        if ($this->request !== null) {
            return $this->request;
        }

        // An address not known stays unknown (null), rather than the made-up request's 127.0.0.1.
        return Request::create('/', 'POST', [], array_filter([
            DeviceCookie::NAME => $this->deviceId,
            CaptureReferralVisit::COOKIE_NAME => $this->referralCode,
        ], static fn ($value) => $value !== null), [], ['REMOTE_ADDR' => $this->ip]);
    }

    private static function clean(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }
}
