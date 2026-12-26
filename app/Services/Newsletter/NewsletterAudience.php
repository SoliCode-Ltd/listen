<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterSuppression;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\RenewalGrace;
use App\Support\EmailVerification;
use App\Support\Mail\AutomaticNeverEmail;
use App\Support\Mail\NeverEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class NewsletterAudience
{
    /**
     * @param  callable(array{email: string, name: string, user_id: int|null, proved?: bool}): (void|bool)  $callback
     * @param  bool  $withProof  also say, for each person, whether their address is proved (provedAddress())
     */
    public function each(Newsletter $newsletter, callable $callback, bool $withProof = false): void
    {
        if ($newsletter->audience === Newsletter::AUDIENCE_CUSTOM) {
            $recipients = $this->customRecipients($newsletter);
            $proved = $withProof ? $this->provedAmong(array_column($recipients, 'email')) : [];
            foreach ($recipients as $recipient) {
                if ($withProof) {
                    $recipient['proved'] = isset($proved[$recipient['email']]);
                }
                if ($callback($recipient) === false) {
                    return;
                }
            }

            return;
        }

        $this->userQuery($newsletter)
            ->select(['id', 'name', 'email'])
            ->orderBy('id')
            ->chunkById(200, function ($users) use ($callback, $withProof) {
                // One question to the database for each 200 people, never one each.
                $proved = $withProof
                    ? User::query()->whereIn('id', $users->modelKeys())->where(fn (Builder $query) => $this->proved($query))->pluck('id')->flip()->all()
                    : [];

                foreach ($users as $user) {
                    $email = strtolower(trim((string) $user->email));
                    if (! $this->isDeliverableEmail($email)) {
                        continue;
                    }

                    $recipient = [
                        'email' => $email,
                        'name' => (string) $user->name,
                        'user_id' => (int) $user->id,
                    ];
                    if ($withProof) {
                        $recipient['proved'] = isset($proved[$user->id]);
                    }

                    if ($callback($recipient) === false) {
                        return false;
                    }
                }
            });
    }

    /**
     * The next people for one batch, each with the service their email leaves through ("via"):
     * Amazon for a proved address while newsletters have an Amazon share, the mailbox for everyone
     * else. Each service takes only as many as it has room for. Someone whose service has no room
     * left is passed over and waits for a later batch: never moved to the other service.
     *
     * @return list<array{email: string, name: string, user_id: int|null, via: string}>
     */
    public function pendingByRoute(Newsletter $newsletter, int $mailboxRoom, int $amazonRoom, bool $amazonOpen): array
    {
        $mailboxRoom = max(0, $mailboxRoom);
        $amazonRoom = $amazonOpen ? max(0, $amazonRoom) : 0;
        if ($mailboxRoom + $amazonRoom < 1) {
            return [];
        }

        $skip = $this->queuedAddresses($newsletter) + $this->sentThisRound($newsletter);
        $found = [];

        $this->each($newsletter, function (array $recipient) use (&$found, &$mailboxRoom, &$amazonRoom, $amazonOpen, $skip): bool {
            if (isset($skip[$recipient['email']])) {
                return true;
            }

            $amazon = $amazonOpen && ($recipient['proved'] ?? false);
            unset($recipient['proved']);
            if ($amazon && $amazonRoom > 0) {
                $amazonRoom--;
                $found[] = $recipient + ['via' => AmazonShare::AMAZON];
            } elseif (! $amazon && $mailboxRoom > 0) {
                $mailboxRoom--;
                $found[] = $recipient + ['via' => AmazonShare::MAILBOX];
            }

            return $mailboxRoom + $amazonRoom > 0;
        }, $amazonOpen);

        return $found;
    }

    /**
     * Whether a person has proved this address or pays with it: the email was confirmed by its
     * link, the account signs in with Google or Apple (they confirm it), or the member holds a
     * paid plan or has paid. Only such an address gets a newsletter through Amazon; every other
     * one (an older account that was never asked to confirm, a typed address with no account)
     * gets it from the mailbox.
     */
    public function provedAddress(string $email): bool
    {
        $email = strtolower(trim($email));

        return $email !== '' && isset($this->provedAmong([$email])[$email]);
    }

    /**
     * @param  list<string>  $emails  lower case
     * @return array<string, true>
     */
    public function provedAmong(array $emails): array
    {
        $proved = [];
        foreach (array_chunk(array_values(array_unique($emails)), 500) as $chunk) {
            $found = User::query()
                ->whereIn(DB::raw('lower(email)'), $chunk)
                ->where(fn (Builder $query) => $this->proved($query))
                ->pluck('email');
            foreach ($found as $email) {
                $proved[strtolower((string) $email)] = true;
            }
        }

        return $proved;
    }

    /**
     * People who have not been successfully sent this newsletter and are not already queued.
     * Lowest account id first, so the next batch continues where the last one stopped.
     *
     * @return list<array{email: string, name: string, user_id: int|null}>
     */
    public function pending(Newsletter $newsletter, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $skip = $this->queuedAddresses($newsletter) + $this->sentThisRound($newsletter);
        $found = [];

        $this->each($newsletter, function (array $recipient) use (&$found, $limit, $skip): bool {
            if (isset($skip[$recipient['email']])) {
                return true;
            }

            $found[] = $recipient;

            return count($found) < $limit;
        });

        return $found;
    }

    public function waitingCount(Newsletter $newsletter): int
    {
        $skip = $this->queuedAddresses($newsletter) + $this->sentThisRound($newsletter);
        $count = 0;

        $this->each($newsletter, function (array $recipient) use (&$count, $skip): void {
            if (! isset($skip[$recipient['email']])) {
                $count++;
            }
        });

        return $count;
    }

    /**
     * A phone sign-in's internal address (PhoneAuthBridgeService), not a real mailbox.
     */
    public static function isPhonePlaceholder(string $email): bool
    {
        return str_ends_with(strtolower(trim($email)), '@users.listen.local');
    }

    /**
     * Addresses already in line for this newsletter: queued, or going out right now.
     *
     * @return array<string, true>
     */
    private function queuedAddresses(Newsletter $newsletter): array
    {
        if (! $newsletter->getKey()) {
            return [];
        }

        return NewsletterDelivery::query()
            ->where('newsletter_id', $newsletter->getKey())
            ->where('is_test', false)
            ->whereIn('status', [NewsletterDelivery::STATUS_QUEUED, NewsletterDelivery::STATUS_SENDING])
            ->pluck('email')
            ->map(fn ($email): string => strtolower((string) $email))
            ->flip()
            ->all();
    }

    /**
     * With "skip people who already received this newsletter" off, people who
     * had it before that was turned off can get it again, but only once: those
     * sent it since are skipped, so each batch moves on instead of mailing the
     * first people again. When that moment is not known, everyone sent counts.
     * (With it on, the audience itself already leaves out everyone sent.)
     *
     * @return array<string, true>
     */
    private function sentThisRound(Newsletter $newsletter): array
    {
        if ($newsletter->exclude_already_sent || ! $newsletter->getKey()) {
            return [];
        }

        $from = $newsletter->resendFrom();

        return NewsletterDelivery::query()
            ->where('newsletter_id', $newsletter->getKey())
            ->where('is_test', false)
            ->where('status', NewsletterDelivery::STATUS_SENT)
            ->when($from !== null, fn ($query) => $query->where('sent_at', '>=', $from))
            ->pluck('email')
            ->map(fn ($email): string => strtolower((string) $email))
            ->flip()
            ->all();
    }

    public function count(Newsletter $newsletter): int
    {
        $count = 0;
        $this->each($newsletter, function () use (&$count): void {
            $count++;
        });

        return $count;
    }

    /**
     * @return list<array{email: string, name: string, user_id: int|null}>
     */
    public function customRecipients(Newsletter $newsletter): array
    {
        $emails = $this->parseEmails((string) $newsletter->custom_emails);
        if ($emails === []) {
            return [];
        }

        $users = User::query()
            ->whereIn(DB::raw('lower(email)'), $emails)
            ->get(['id', 'name', 'email', 'is_blocked', 'is_admin'])
            ->keyBy(fn (User $user): string => strtolower((string) $user->email));

        $suppressed = [];
        if ($newsletter->exclude_unsubscribed) {
            $suppressed = NewsletterSuppression::query()
                ->whereIn('email', $emails)
                ->pluck('email')
                ->map(fn ($email): string => strtolower((string) $email))
                ->flip()
                ->all();
        }

        $sent = [];
        if ($newsletter->exclude_already_sent && $newsletter->getKey()) {
            $sent = NewsletterDelivery::query()
                ->where('newsletter_id', $newsletter->getKey())
                ->where('is_test', false)
                ->where('status', NewsletterDelivery::STATUS_SENT)
                ->whereIn('email', $emails)
                ->pluck('email')
                ->map(fn ($email): string => strtolower((string) $email))
                ->flip()
                ->all();
        }

        $excluded = array_flip($this->excludedEmails($newsletter));
        $recipients = [];
        foreach ($emails as $email) {
            if (! $this->isDeliverableEmail($email) || isset($excluded[$email]) || NeverEmail::holds($email)) {
                continue;
            }
            if (isset($suppressed[$email]) || isset($sent[$email])) {
                continue;
            }

            /** @var User|null $user */
            $user = $users->get($email);
            if ($user && $newsletter->exclude_blocked && $user->is_blocked) {
                continue;
            }
            if ($user && $newsletter->exclude_admins && $user->is_admin) {
                continue;
            }

            $recipients[] = [
                'email' => $email,
                'name' => $user ? (string) $user->name : '',
                'user_id' => $user?->id,
            ];
        }

        return $recipients;
    }

    /**
     * The addresses this newsletter never goes to, whatever its audience.
     *
     * @return list<string>
     */
    public function excludedEmails(Newsletter $newsletter): array
    {
        return $this->parseEmails((string) $newsletter->excluded_emails);
    }

    /**
     * @return list<string>
     */
    public function parseEmails(string $raw): array
    {
        $parts = preg_split('/[\s,;]+/', strtolower($raw)) ?: [];
        $emails = [];
        foreach ($parts as $part) {
            $email = trim($part);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[$email] = $email;
            }
        }

        return array_values($emails);
    }

    /**
     * @return Builder<User>
     */
    private function userQuery(Newsletter $newsletter): Builder
    {
        $query = User::query()
            ->whereNotNull('email')
            ->where('email', 'like', '%@%.%');

        if ($newsletter->exclude_blocked) {
            $query->where(function (Builder $blocked): void {
                $blocked->where('is_blocked', false)->orWhereNull('is_blocked');
            });
        }

        // Phone sign-ins' internal addresses are never emailed (they bounce).
        $query->whereRaw('lower(email) not like ?', ['%@users.listen.local']);

        // People the owner left out of this newsletter by hand.
        $excluded = $this->excludedEmails($newsletter);
        if ($excluded !== []) {
            $query->whereNotIn(DB::raw('lower(email)'), $excluded);
        }

        if ($newsletter->exclude_admins) {
            $query->where(function (Builder $admins): void {
                $admins->where('is_admin', false)->orWhereNull('is_admin');
            });
        }

        // Addresses the site never writes to, whatever the newsletter's own choices.
        $never = NeverEmail::addresses();
        if ($never !== []) {
            $query->whereNotIn(DB::raw('lower(email)'), $never);
        }
        foreach (NeverEmail::domains() as $domain) {
            // "@example.com": nobody at that domain. The wildcard characters are taken literally.
            $query->whereRaw("lower(email) not like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $domain)]);
        }

        // An address nobody confirmed is not written to either: an email-and-password account
        // made since confirmation links began that never pressed its link, holds no paid plan
        // and never paid (the site never asks a paying member to confirm: App\Support\PaidMember).
        // It may be a stranger's address or nobody's (a script's sign-ups), and each of those is
        // a bounce or a spam report against the mailbox every email leaves from.
        $query->where(function (Builder $known): void {
            $known->where('users.created_at', '<', EmailVerification::SINCE)
                ->orWhereNotNull('users.phone_verified_at')
                ->orWhere(fn (Builder $proved) => $this->proved($proved));
        });

        // Addresses the site stopped writing to by itself: an email came back for good, or its
        // reader reported one as spam (asked of the database, the list is never read into memory).
        AutomaticNeverEmail::leaveOut($query);

        if ($newsletter->exclude_unsubscribed) {
            $query->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('newsletter_suppressions')
                    ->whereRaw('lower(newsletter_suppressions.email) = lower(users.email)');
            });
        }

        if ($newsletter->exclude_already_sent && $newsletter->getKey()) {
            $newsletterId = $newsletter->getKey();
            $query->whereNotExists(function ($sub) use ($newsletterId): void {
                $sub->selectRaw('1')
                    ->from('newsletter_deliveries')
                    ->where('newsletter_deliveries.newsletter_id', $newsletterId)
                    ->where('newsletter_deliveries.is_test', false)
                    ->where('newsletter_deliveries.status', NewsletterDelivery::STATUS_SENT)
                    // The send log keeps every address in lower case (each(), customRecipients()), so
                    // only the member's side is lowered: the log's index on the address can answer.
                    // Lowering both sides made each member's check read the newsletter's whole log,
                    // which a newsletter sent to thousands cannot afford.
                    ->whereRaw('newsletter_deliveries.email = lower(users.email)');
            });
        }

        $audience = (string) ($newsletter->audience ?: Newsletter::AUDIENCE_FREE);

        if ($audience === Newsletter::AUDIENCE_PAID) {
            $query->whereIn('id', $this->paidUserIdsQuery());
        } elseif ($audience === Newsletter::AUDIENCE_PLAN) {
            $planIds = $newsletter->chosenPlanIds();
            if ($planIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('id', $this->userIdsOnPlansQuery($planIds));
            }
        } elseif ($audience === Newsletter::AUDIENCE_MONTHLY_CARD) {
            $query->whereIn('id', \App\Support\YearlyInvite::memberIds());
        } elseif ($audience === Newsletter::AUDIENCE_FORMER_PAID) {
            $query->whereIn('id', $this->formerPaidUserIdsQuery())
                ->whereNotIn('id', $this->paidUserIdsQuery());
        } elseif ($audience === Newsletter::AUDIENCE_ALL) {
            // Every registered account that passed the filters above.
        } elseif ($audience === Newsletter::AUDIENCE_CUSTOM) {
            $query->whereRaw('1 = 0');
        } else {
            $query->whereNotIn('id', $this->paidUserIdsQuery());
        }

        return $query;
    }

    /**
     * The conditions of a proved address (provedAddress()), as one group of "or"s.
     *
     * @param  Builder<User>  $query
     */
    private function proved(Builder $query): void
    {
        $query->whereNotNull('users.email_verified_at')
            ->orWhereNotNull('users.google_id')
            ->orWhereNotNull('users.apple_id')
            // A paid plan now, also one given by the team or still in its trial.
            ->orWhereIn('users.id', $this->paidUserIdsQuery())
            ->orWhereExists(function ($paid): void {
                $paid->selectRaw('1')->from('payments')->whereColumn('payments.user_id', 'users.id');
            });
    }

    private function paidUserIdsQuery(): Builder
    {
        return Subscription::query()
            ->select('subscriptions.user_id')
            ->whereIn('subscriptions.id', $this->latestActiveSubscriptionIdsQuery())
            ->whereHas('plan', fn (Builder $plan) => $plan->where('price_cents', '>', 0));
    }

    /**
     * Everyone who has paid: a payment in the ledger (App\Services\Billing\PaymentLedger), card
     * or manual, that was not refunded in full. Members' subscriptions keep one row that is
     * rewritten when a plan ends, so the ledger is what remembers who paid.
     */
    private function formerPaidUserIdsQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('payments')
            ->select('payments.user_id')
            ->whereNotNull('payments.user_id')
            ->whereColumn('payments.amount_minor', '>', 'payments.refunded_minor');
    }

    /** @param  list<int>  $planIds */
    private function userIdsOnPlansQuery(array $planIds): Builder
    {
        return Subscription::query()
            ->select('subscriptions.user_id')
            ->whereIn('subscriptions.id', $this->latestActiveSubscriptionIdsQuery())
            ->whereIn('subscriptions.plan_id', $planIds);
    }

    private function latestActiveSubscriptionIdsQuery(): Builder
    {
        return Subscription::query()
            ->selectRaw('MAX(subscriptions.id)')
            ->whereIn('status', ['active', 'trialing'])
            ->where(function (Builder $period): void {
                $period->whereNull('current_period_end')
                    ->orWhere('current_period_end', '>=', now())
                    // A paid plan kept on through a failed renewal's grace days.
                    ->orWhere(fn (Builder $grace) => RenewalGrace::whereKept($grace, now()));
            })
            ->groupBy('user_id');
    }

    private function isDeliverableEmail(string $email): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return ! self::isPhonePlaceholder($email);
    }
}
