<?php

namespace App\Support\Mail;

use App\Models\NeverEmailEntry;
use App\Support\TitanMailbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The addresses the site stopped writing to by itself: an email to them came back for good, or
 * their reader reported one as spam. Amazon tells the site (App\Support\Mail\AmazonNotices), and
 * the address is held from then on, exactly like one the owner typed on the Never email page
 * (App\Support\Mail\NeverEmail::holds asks here too): no email of any kind, and no sign-up.
 *
 * Kept in their own table, because the owner's list is one setting that holds 500 lines at most
 * and these can be many. Until that table is made (its migration is run by hand after a deploy)
 * nothing is held here and nothing is added: the site behaves as it did before.
 *
 * The owner can let one address be emailed again (Emails → Never email). It is held again if an
 * email to it comes back once more.
 */
final class AutomaticNeverEmail
{
    public const TABLE = 'never_email_entries';

    private const READY_CACHE = 'automatic-never-email:ready';

    /**
     * Whether everything its migration makes is there: the two tables, and the newsletter rows'
     * "via", "returned" and "returned_at" (App\Services\Newsletter\AmazonShare reads those). Asked for every
     * email, so the answer is kept for a while.
     */
    public static function ready(): bool
    {
        try {
            $known = Cache::get(self::READY_CACHE);
            if ($known === 'yes' || $known === 'no') {
                return $known === 'yes';
            }
            // Everything the one migration makes: a run that stopped half way counts as not there yet.
            $ready = Schema::hasTable(self::TABLE) && Schema::hasTable('email_notices')
                && Schema::hasColumn('newsletter_deliveries', 'via') && Schema::hasColumn('newsletter_deliveries', 'returned')
                && Schema::hasColumn('newsletter_deliveries', 'returned_at');
            // "Not yet" is asked again soon, so the list starts working within a minute of the migration.
            Cache::put(self::READY_CACHE, $ready ? 'yes' : 'no', $ready ? now()->addMinutes(10) : now()->addMinute());

            return $ready;
        } catch (\Throwable) {
            return false;
        }
    }

    /** For tests, and for the moment after the tables are made. */
    public static function forgetReady(): void
    {
        Cache::forget(self::READY_CACHE);
    }

    public static function holds(?string $email): bool
    {
        $email = self::clean((string) $email);
        if ($email === '') {
            return false;
        }

        // Asked for every email the site sends: a fault here stops none of them.
        return (bool) rescue(
            fn (): bool => self::ready() && self::held()->where('email', $email)->exists(),
            false,
            false,
        );
    }

    /**
     * Leaves the held addresses out of a query on the members' table, as a sub-question to the
     * database: the list can be long, so it is never read into memory.
     */
    public static function leaveOut(Builder $members): void
    {
        if (! self::ready()) {
            return;
        }

        $members->whereNotExists(function ($held): void {
            $held->selectRaw('1')
                ->from(self::TABLE)
                ->whereNull(self::TABLE.'.allowed_at')
                ->whereRaw(self::TABLE.'.email = lower(users.email)');
        });
    }

    /**
     * Holds an address Amazon reported. Returns false for what is not an address, and for the
     * site's own mailbox: it is where replies arrive and where the owner's tests go, so the site
     * never stops writing to it by itself.
     */
    public static function hold(string $email, string $kind, ?string $detail, ?Carbon $when = null): bool
    {
        $email = self::clean($email);
        // Longer than the column that keeps it: no address the site writes to is.
        if ($email === '' || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || self::isOurs($email)) {
            return false;
        }
        $when ??= now();

        $entry = NeverEmailEntry::query()->where('email', $email)->first();
        if ($entry === null) {
            NeverEmailEntry::query()->create([
                'email' => $email,
                'kind' => $kind,
                'detail' => $detail,
                'times' => 1,
                'noticed_at' => $when,
            ]);

            return true;
        }

        $entry->forceFill([
            // A spam report is the stronger reason: a later returned email does not hide it.
            'kind' => $entry->kind === NeverEmailEntry::COMPLAINT ? NeverEmailEntry::COMPLAINT : $kind,
            'detail' => $entry->kind === NeverEmailEntry::COMPLAINT && $kind !== NeverEmailEntry::COMPLAINT ? $entry->detail : $detail,
            'times' => (int) $entry->times + 1,
            'noticed_at' => $when,
            // Let through by the owner, and it came back again: held again.
            'allowed_at' => null,
        ])->save();

        return true;
    }

    /** The owner lets one address be emailed again. */
    public static function allowAgain(int $id): bool
    {
        if (! self::ready()) {
            return false;
        }

        return NeverEmailEntry::query()->whereKey($id)->whereNull('allowed_at')->update(['allowed_at' => now()]) > 0;
    }

    /** How many addresses are held now. */
    public static function count(?string $kind = null): int
    {
        return (int) rescue(
            fn (): int => self::ready() ? self::held()->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))->count() : 0,
            0,
            false,
        );
    }

    /** How many the owner let be emailed again. */
    public static function allowedCount(): int
    {
        return (int) rescue(
            fn (): int => self::ready() ? NeverEmailEntry::query()->whereNotNull('allowed_at')->count() : 0,
            0,
            false,
        );
    }

    /**
     * The newest held addresses, for the Never email page.
     *
     * @return list<NeverEmailEntry>
     */
    public static function newest(int $limit = 50): array
    {
        return rescue(
            fn (): array => self::ready()
                ? self::held()->orderByDesc('noticed_at')->orderByDesc('id')->limit(max(1, $limit))->get()->all()
                : [],
            [],
            false,
        );
    }

    /** Why an address is held, in plain words. */
    public static function reason(NeverEmailEntry $entry): string
    {
        if ($entry->kind === NeverEmailEntry::COMPLAINT) {
            return 'Reported one of our emails as spam.';
        }

        $detail = (string) $entry->detail;

        return match (true) {
            str_starts_with($detail, 'OnAccountSuppressionList'), str_starts_with($detail, 'Suppressed') => 'An email came back: Amazon already knew this address as one that takes no mail.',
            str_starts_with($detail, 'NoEmail') => 'An email came back, with no address named in the reply.',
            default => 'An email came back: the address does not exist or takes no mail.',
        };
    }

    /** @return Builder<NeverEmailEntry> */
    private static function held(): Builder
    {
        return NeverEmailEntry::query()->whereNull('allowed_at');
    }

    private static function isOurs(string $email): bool
    {
        return $email === strtolower(TitanMailbox::ADDRESS)
            || $email === strtolower((string) rescue(fn () => TitanMailbox::username(), '', false));
    }

    private static function clean(string $email): string
    {
        return strtolower(trim($email));
    }
}
