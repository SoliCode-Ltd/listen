<?php

namespace App\Support\Billing;

use App\Models\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;

/**
 * Stripe's fees by month, for "Money by month" (App\Support\Billing\MonthlyIncome), read from
 * the account's balance transactions:
 * - card fees: the fee on each charge (and refund) of one of our members' payments in the payment
 *   ledger. Charges of other businesses on a shared account are never counted;
 * - Stripe's own fees: what Stripe charges the account itself ("stripe_fee": its billing fee and
 *   the like), which belong to no single payment.
 * In the smallest unit of each currency, by the month the fee was taken. Kept for 15 minutes.
 * Null when Stripe is not set up here or could not be read: the sheet then says so.
 */
final class StripeFeesByMonth
{
    public const CACHE_KEY = 'billing:money_by_month:stripe_fees:v1';

    /** Never more than this many balance transactions are read (about twenty pages). */
    private const MAX_TRANSACTIONS = 2000;

    /**
     * @return array{months: array<string, array{card: array<string, int>, stripe: array<string, int>}>, read_at: string}|null
     */
    public static function get(): ?array
    {
        if (trim((string) config('cashier.secret', '')) === '') {
            return null;
        }
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        $fresh = self::read();
        if ($fresh !== null) {
            Cache::put(self::CACHE_KEY, $fresh, now()->addMinutes(15));
        }

        return $fresh;
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private static function read(): ?array
    {
        $first = Payment::query()->where('reference', 'like', 'charge:%')->min('paid_at');
        if ($first === null) {
            return ['months' => [], 'read_at' => now()->toIso8601String()];
        }
        // Our members' charges, as the ledger keeps them ("charge:ch_...").
        $ours = Payment::query()->where('reference', 'like', 'charge:%')->pluck('reference')
            ->map(fn (string $reference): string => substr($reference, 7))->flip()->all();

        try {
            $months = [];
            $seen = 0;
            $list = Cashier::stripe()->balanceTransactions->all([
                'limit' => 100,
                'created' => ['gte' => Carbon::parse($first)->startOfMonth()->subDay()->getTimestamp()],
                'expand' => ['data.source'],
            ]);
            foreach ($list->autoPagingIterator() as $txn) {
                if (++$seen > self::MAX_TRANSACTIONS) {
                    break;
                }
                $month = Carbon::createFromTimestamp((int) $txn->created)->format('Y-m');
                $currency = strtoupper((string) $txn->currency);
                $type = (string) $txn->type;
                if ($type === 'stripe_fee') {
                    $months[$month]['stripe'][$currency] = ($months[$month]['stripe'][$currency] ?? 0) - (int) $txn->amount;

                    continue;
                }
                $fee = (int) ($txn->fee ?? 0);
                if ($fee === 0) {
                    continue;
                }
                $source = $txn->source ?? null;
                $chargeId = match (true) {
                    is_string($source) => $source,
                    is_object($source) && ($source->object ?? '') === 'charge' => (string) $source->id,
                    is_object($source) && ($source->object ?? '') === 'refund' => (string) (is_object($source->charge ?? null) ? $source->charge->id : ($source->charge ?? '')),
                    default => '',
                };
                if ($chargeId === '' || ! isset($ours[$chargeId])) {
                    continue;
                }
                $months[$month]['card'][$currency] = ($months[$month]['card'][$currency] ?? 0) + $fee;
            }

            foreach ($months as $month => $row) {
                $months[$month] = ['card' => $row['card'] ?? [], 'stripe' => $row['stripe'] ?? []];
            }

            return ['months' => $months, 'read_at' => now()->toIso8601String()];
        } catch (\Throwable $exception) {
            Log::warning('Money by month: Stripe fees could not be read.', ['error' => $exception->getMessage()]);

            return null;
        }
    }
}
