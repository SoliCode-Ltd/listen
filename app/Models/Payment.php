<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A payment a member made, and how they paid (App\Services\Billing\PaymentLedger).
 */
class Payment extends Model
{
    public const METHOD_APPLE_PAY = 'apple_pay';

    public const METHOD_GOOGLE_PAY = 'google_pay';

    public const METHOD_CARD = 'card';

    public const METHOD_LINK = 'link';

    public const METHOD_INSTAPAY = 'instapay';

    public const METHOD_VODAFONE_CASH = 'vodafone_cash';

    /** @var array<string, string> */
    public const METHODS = [
        self::METHOD_APPLE_PAY => 'Apple Pay',
        self::METHOD_GOOGLE_PAY => 'Google Pay',
        self::METHOD_CARD => 'Card',
        self::METHOD_LINK => 'Link',
        self::METHOD_INSTAPAY => 'InstaPay',
        self::METHOD_VODAFONE_CASH => 'Vodafone Cash',
    ];

    protected $fillable = [
        'user_id',
        'reference',
        'method',
        'card_brand',
        'card_last4',
        'card_country',
        'amount_minor',
        'refunded_minor',
        'currency',
        'description',
        'paid_at',
        'stripe_customer_id',
        'stripe_payment_method_id',
        'card_exp_month',
        'card_exp_year',
        'card_funding',
        'card_fingerprint',
        'card_cvc_check',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'refunded_minor' => 'integer',
        'paid_at' => 'datetime',
        'card_exp_month' => 'integer',
        'card_exp_year' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The card kept on file for the member's renewals and trials, when this payment's card is one. */
    public function savedCard(): BelongsTo
    {
        return $this->belongsTo(SavedPaymentMethod::class, 'stripe_payment_method_id', 'stripe_payment_method_id');
    }

    public static function methodLabel(?string $method): string
    {
        $method = (string) $method;

        return self::METHODS[$method] ?? ($method !== '' ? Str::headline($method) : '—');
    }

    public static function methodColor(?string $method): string
    {
        return match ((string) $method) {
            self::METHOD_APPLE_PAY => 'gray',
            self::METHOD_GOOGLE_PAY => 'info',
            self::METHOD_CARD => 'primary',
            self::METHOD_INSTAPAY => 'success',
            self::METHOD_VODAFONE_CASH => 'danger',
            default => 'gray',
        };
    }

    /** "Visa •••• 6753 · SA" for a card or a phone wallet's card. */
    public function cardLabel(): ?string
    {
        if (! $this->card_brand && ! $this->card_last4) {
            return null;
        }

        return trim(Str::headline((string) $this->card_brand).($this->card_last4 ? ' •••• '.$this->card_last4 : '').($this->card_country ? ' · '.$this->card_country : ''));
    }

    /**
     * Payments added up, each currency apart (they are never added together):
     * [currency => ['count' => 3, 'paid' => 2700, 'refunded' => 0]], the currency paid in most often first.
     *
     * @param  iterable<Payment>  $payments
     * @return array<string, array{count:int, paid:int, refunded:int}>
     */
    public static function totalsByCurrency(iterable $payments): array
    {
        $totals = [];
        foreach ($payments as $payment) {
            $currency = strtoupper((string) $payment->currency);
            $totals[$currency] ??= ['count' => 0, 'paid' => 0, 'refunded' => 0];
            $totals[$currency]['count']++;
            $totals[$currency]['paid'] += (int) $payment->amount_minor;
            $totals[$currency]['refunded'] += min((int) $payment->amount_minor, (int) $payment->refunded_minor);
        }
        // The currency paid in most often first; never ordered by amounts of different currencies.
        uksort($totals, fn (string $a, string $b): int => [$totals[$b]['count'], $a] <=> [$totals[$a]['count'], $b]);

        return $totals;
    }

    /**
     * "27.00 USD", or "27.00 USD + 450.00 EGP" for a member who paid in two currencies.
     * $which: 'paid', 'refunded' (empty when nothing was) or 'net' (paid less refunded).
     *
     * @param  iterable<Payment>  $payments
     */
    public static function totalsLabel(iterable $payments, string $which = 'paid'): string
    {
        $parts = [];
        foreach (self::totalsByCurrency($payments) as $currency => $total) {
            $minor = match ($which) {
                'refunded' => $total['refunded'],
                'net' => $total['paid'] - $total['refunded'],
                default => $total['paid'],
            };
            if ($which === 'refunded' && $minor <= 0) {
                continue;
            }
            $parts[] = number_format($minor / 100, 2).' '.$currency;
        }

        return implode(' + ', $parts);
    }

    public function netMinor(): int
    {
        return max(0, $this->amount_minor - $this->refunded_minor);
    }
}
