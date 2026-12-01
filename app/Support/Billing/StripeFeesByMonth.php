<?php

namespace App\Support\Billing;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;

/**
 * Stripe's fees by month, for Billing → Income (App\Support\Billing\MonthlyIncome), read from the
 * account's balance transactions one month at a time:
 * - card fees: the fee on each charge of one of our members' payments in the payment ledger
 *   (admins' own left out, as on the paid side). Charges of other businesses on a shared account
 *   are never counted;
 * - Stripe's own fees: what Stripe charges the account itself ("stripe_fee": its billing fee, the
 *   dollar settlement and the like), which belong to no single payment.
 * In the smallest unit of each currency, by the month Stripe recorded them.
 *
 * Kept, so the admin page never waits for Stripe: a month that has ended (a day after, for
 * anything Stripe records late) is read once and kept for good; the month still running is read
 * again every ten minutes on the live site (listen:warm-business-stats) and when the page finds
 * its figures more than half an hour old. If Stripe cannot be read, the last figures stay, with
 * their age. Everything is read afresh after "Fetch past payments" adds older payments.
 */
final class StripeFeesByMonth
{
    public const CACHE_KEY = 'billing:money_by_month:stripe_fees:v2';

    /** A month with more balance transactions than this is not counted (its fees show as unknown). */
    public const MAX_PER_MONTH = 2000;

    /** The page reads the running month again when its figures are older than this. */
    private const STALE_MINUTES = 30;

    /**
     * The stored figures; Stripe is read only when there are none yet or they are stale.
     *
     * @return array{months: array<string, array{card: array<string, int>, stripe: array<string, int>, complete: bool}>, settled: array<string, bool>, read_at: ?string, error: ?string}|null
     */
    public static function get(): ?array
    {
        if (! self::stripeReady()) {
            return null;
        }
        $stored = Cache::get(self::CACHE_KEY);
        if (is_array($stored) && $stored['read_at'] !== null && Carbon::parse($stored['read_at'])->gt(now()->subMinutes(self::STALE_MINUTES))) {
            return $stored;
        }

        return self::refresh();
    }

    /**
     * Reads from Stripe every month not yet kept for good (all of them the first time), and keeps
     * the result. On a failure the figures already kept stay, with the error noted.
     */
    public static function refresh(): ?array
    {
        if (! self::stripeReady()) {
            return null;
        }
        $stored = Cache::get(self::CACHE_KEY);
        $stored = is_array($stored) ? $stored : ['months' => [], 'settled' => [], 'read_at' => null, 'error' => null];

        $admins = User::query()->where('is_admin', true)->pluck('id')->all();
        $charges = Payment::query()->where('reference', 'like', 'charge:%')
            ->where(fn ($q) => $q->whereNull('user_id')->orWhereNotIn('user_id', $admins === [] ? [0] : $admins));
        $first = (clone $charges)->min('paid_at');
        if ($first === null) {
            $stored = ['months' => [], 'settled' => [], 'read_at' => now()->toIso8601String(), 'error' => null];
            Cache::forever(self::CACHE_KEY, $stored);

            return $stored;
        }
        $ours = $charges->pluck('reference')->map(fn (string $reference): string => substr($reference, 7))->flip()->all();

        $month = Carbon::parse($first)->startOfMonth();
        $now = now();
        try {
            while ($month->lte($now)) {
                $key = $month->format('Y-m');
                $next = $month->copy()->addMonthNoOverflow();
                if (! ($stored['settled'][$key] ?? false)) {
                    $stored['months'][$key] = self::readMonth($month, $next->lt($now) ? $next : $now, $ours);
                    // A day after the month ends nothing more is recorded in it: kept for good.
                    if ($now->gte($next->copy()->addDay()) && $stored['months'][$key]['complete']) {
                        $stored['settled'][$key] = true;
                    }
                }
                $month = $next;
            }
            $stored['read_at'] = $now->toIso8601String();
            $stored['error'] = null;
        } catch (\Throwable $exception) {
            Log::warning('Billing → Income: Stripe fees could not be read.', ['error' => $exception->getMessage()]);
            $stored['error'] = mb_substr($exception->getMessage(), 0, 200);
            if ($stored['read_at'] === null) {
                // Nothing was ever read: nothing to show, and nothing kept, so the next visit tries again.
                return null;
            }
        }
        Cache::forever(self::CACHE_KEY, $stored);

        return $stored;
    }

    /** Everything is read again on the next visit (after older payments were added to the ledger). */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * One month's fees: our charges' fees and Stripe's own, from the month's balance transactions.
     *
     * @param  array<string, int>  $ours
     * @return array{card: array<string, int>, stripe: array<string, int>, complete: bool}
     */
    private static function readMonth(Carbon $from, Carbon $until, array $ours): array
    {
        $result = ['card' => [], 'stripe' => [], 'complete' => true];
        $list = Cashier::stripe()->balanceTransactions->all([
            'limit' => 100,
            'created' => ['gte' => $from->getTimestamp(), 'lt' => $until->getTimestamp()],
        ]);
        $seen = 0;
        foreach ($list->autoPagingIterator() as $txn) {
            if (++$seen > self::MAX_PER_MONTH) {
                return ['card' => [], 'stripe' => [], 'complete' => false];
            }
            $currency = strtoupper((string) $txn->currency);
            if ((string) $txn->type === 'stripe_fee') {
                $result['stripe'][$currency] = ($result['stripe'][$currency] ?? 0) - (int) $txn->amount;

                continue;
            }
            $fee = (int) ($txn->fee ?? 0);
            // Unexpanded, the source is the charge's id (a refund's is the refund's, with no fee).
            $source = is_string($txn->source ?? null) ? $txn->source : (string) ($txn->source->id ?? '');
            if ($fee !== 0 && isset($ours[$source])) {
                $result['card'][$currency] = ($result['card'][$currency] ?? 0) + $fee;
            }
        }

        return $result;
    }

    private static function stripeReady(): bool
    {
        return trim((string) config('cashier.secret', '')) !== '';
    }
}
