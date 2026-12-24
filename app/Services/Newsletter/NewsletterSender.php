<?php

namespace App\Services\Newsletter;

use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterSuppression;
use App\Models\User;
use App\Support\LiveServer;
use App\Support\Mail\AmazonSes;
use App\Support\Mail\EmailsSent;
use App\Support\Mail\NeverEmail;
use App\Support\Mail\Outgoing;
use App\Support\Mail\SendingService;
use App\Support\TitanMailbox;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class NewsletterSender
{
    private const RUNNER_LOCK = 'newsletter_sender_lock';

    private const RUNNER_HEARTBEAT = 'newsletter_sender_heartbeat';

    private const SPAWN_ERROR = 'newsletter_sender_spawn_error';

    // One lock for every sender (the admin page, newsletter:work and
    // newsletter:send-queued), so two never go through the queue at once.
    private const DRAIN_LOCK = 'newsletter_drain_lock';

    private const DRAIN_LOCK_SECONDS = 120;

    // Its own lock for the part of a newsletter that leaves through Amazon (drainAmazon()): the
    // two services send side by side, each from its own rows.
    private const AMAZON_LOCK = 'newsletter_amazon_drain_lock';

    // When "Stop this batch" was last pressed for a newsletter (+ its id).
    private const STOPPED_AT = 'newsletter_stopped_at.';

    // How many rows are written, or read, at a time: a batch can be thousands.
    private const ROWS_AT_A_TIME = 500;

    // Through Amazon, a newsletter's counts are worked out again after this many emails, and the
    // holds are read again: not after each one, which a long batch could not afford.
    private const RECOUNT_EVERY = 25;

    // Through Amazon, this many emails failing one after the other is no longer about one
    // address: the share waits an hour instead of failing the whole batch row by row.
    private const FAILURES_IN_A_ROW = 10;

    private ?string $drainOwner = null;

    private ?string $amazonOwner = null;

    public function __construct(
        private readonly NewsletterAudience $audience,
        private readonly NewsletterRenderer $renderer,
        private readonly NewsletterPace $pace,
        private readonly AmazonShare $share,
    ) {}

    /**
     * Send one preview copy. This never selects the saved audience.
     */
    public function sendExample(Newsletter $newsletter, string $email, string $locale): void
    {
        $email = strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\s,;]/', $email)) {
            throw new InvalidArgumentException('Enter one email address for the example.');
        }

        $locale = in_array($locale, [
            Newsletter::LANGUAGE_EN,
            Newsletter::LANGUAGE_AR,
            Newsletter::LANGUAGE_BOTH,
        ], true) ? $locale : Newsletter::LANGUAGE_EN;

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        $delivered = $this->deliver($newsletter, [
            'email' => $email,
            'name' => $user ? (string) $user->name : '',
            'user_id' => $user?->id,
        ], $locale, true);

        if (! $delivered) {
            $error = (string) $newsletter->deliveries()
                ->where('email', $email)
                ->where('is_test', true)
                ->latest('id')
                ->value('error');

            throw new RuntimeException($error !== '' ? $error : 'The example email could not be sent.');
        }

        $newsletter->forceFill([
            'last_test_sent_at' => now(),
            'last_test_email' => $email,
        ])->save();
    }

    /**
     * Queue the next batch and, in tests, send it immediately.
     *
     * @return array{sent: int, failed: int, queued: int}
     */
    public function sendToAudience(Newsletter $newsletter, bool $confirmed = false): array
    {
        $result = $this->sendNow($newsletter, max(1, $this->pace->availableNow()), $confirmed);

        return [
            'sent' => $result['sent'],
            'failed' => $result['failed'],
            'queued' => $result['queued'],
        ];
    }

    /**
     * Line up the next people who have not received this newsletter.
     *
     * $batchSize is how many for the mailbox. While newsletters have an Amazon share
     * (AmazonShare::open()), $amazonSize is how many for Amazon (not given: the same number), and
     * each person goes to one or the other: Amazon for a proved address, the mailbox for everyone
     * else. A proved address is never moved to the mailbox because Amazon has no room, is held
     * or was given 0: it waits for a later batch.
     *
     * The mailbox's part goes out through sendNow() or newsletter:work, Amazon's through
     * newsletter:amazon-share (every minute, from the schedule).
     *
     * @return array{queued: int, sent: int, failed: int, waiting: int, mailbox?: int, amazon?: int}
     */
    public function queueNextBatch(Newsletter $newsletter, int $batchSize, bool $confirmed = false, bool $startRunner = true, ?int $amazonSize = null): array
    {
        if (! $confirmed) {
            throw new RuntimeException('Audience send must be confirmed in the Newsletter admin.');
        }

        $this->ensureLiveSite();

        if (! $newsletter->getKey()) {
            throw new RuntimeException('Save the newsletter before sending it.');
        }

        $amazonOpen = $this->share->open();
        $amazonSize = $amazonOpen ? max(0, min($amazonSize ?? $batchSize, $this->share->roomToQueue())) : 0;
        // Without an Amazon share this is the mailbox's batch as it always was: at least one.
        // With one, 0 means nothing for the mailbox this time.
        $batchSize = max($amazonOpen ? 0 : 1, min($batchSize, $this->pace->dailyLimit()));

        // The lock outlasts lining up several thousand people; the row lock below is what keeps
        // two clicks on one newsletter apart.
        $result = Cache::lock('newsletter-batch', 300)->block(10, function () use ($newsletter, $batchSize, $amazonSize, $amazonOpen): array {
            return DB::transaction(function () use ($newsletter, $batchSize, $amazonSize, $amazonOpen): array {
                $locked = Newsletter::query()->whereKey($newsletter->getKey())->lockForUpdate()->firstOrFail();
                // What waits for Amazon does not stand in the mailbox's way: it may be waiting on a hold.
                $alreadyQueued = $this->mailboxQueued($locked);

                if ($batchSize > 0 && $alreadyQueued > 0) {
                    throw new RuntimeException('A batch is already going out for this newsletter ('.$alreadyQueued.' still queued). The next click continues after this batch finishes.');
                }

                $remainingToday = $this->pace->dailyRemaining();
                if ($batchSize > 0 && $remainingToday < 1 && $amazonSize < 1) {
                    throw new RuntimeException('The mailbox has already used its '.$this->pace->dailyLimit().' sends for today. The next batch can start tomorrow.');
                }

                $recipients = $amazonOpen
                    ? $this->audience->pendingByRoute($locked, min($batchSize, $remainingToday), $amazonSize, true)
                    : $this->audience->pending($locked, min($batchSize, $remainingToday));

                $routesKnown = AmazonShare::routesKnown();
                $now = now();
                $rows = [];
                $amazonQueued = 0;
                foreach ($recipients as $recipient) {
                    $via = (string) ($recipient['via'] ?? AmazonShare::MAILBOX);
                    $amazonQueued += $via === AmazonShare::AMAZON ? 1 : 0;
                    $rows[] = [
                        'newsletter_id' => $locked->getKey(),
                        'user_id' => $recipient['user_id'],
                        'email' => $recipient['email'],
                        'locale' => (string) $locked->language,
                        'is_test' => false,
                        'status' => NewsletterDelivery::STATUS_QUEUED,
                        'error' => null,
                        'sent_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ] + ($routesKnown ? ['via' => $via] : []);
                }
                foreach (array_chunk($rows, self::ROWS_AT_A_TIME) as $chunk) {
                    NewsletterDelivery::query()->insert($chunk);
                }

                if ($recipients !== []) {
                    $locked->forceFill(['status' => Newsletter::STATUS_SENDING])->save();
                }

                $fresh = $locked->fresh() ?? $locked;
                $progress = $this->progress($fresh);

                return [
                    'queued' => count($recipients),
                    'sent' => $progress['sent'],
                    'failed' => $progress['failed'],
                    'waiting' => $this->audience->waitingCount($fresh),
                    'mailbox' => count($recipients) - $amazonQueued,
                    'amazon' => $amazonQueued,
                ];
            });
        });

        if ($startRunner && ($result['mailbox'] ?? 0) > 0) {
            $this->ensureRunning();
        }

        return $result;
    }

    /**
     * Send the next messages before the admin request ends.
     * Uses the same mail call as an example send. Does not touch the scheduler.
     *
     * That is the mailbox's part ($count people). While newsletters have an Amazon share,
     * $amazonCount more people (not given: the same number) are lined up for Amazon, and those go
     * out in the background, within a minute (drainAmazon()): this request does not wait for them.
     *
     * @return array{sent: int, failed: int, queued: int, waiting: int, hold: ?string, amazon_queued: int, amazon_hold: ?string}
     */
    public function sendNow(Newsletter $newsletter, int $count, bool $confirmed = false, ?int $amazonCount = null): array
    {
        if (! $confirmed) {
            throw new RuntimeException('Audience send must be confirmed in the Newsletter admin.');
        }

        $this->ensureLiveSite();

        if (! $this->takeDrainLock()) {
            throw new RuntimeException('A batch is already going out, from another page or the background sender. Wait a minute, then press send again.');
        }

        try {
            if (! app()->environment('testing')) {
                ignore_user_abort(true);
                set_time_limit(0);
            }

            // How many more to line up for Amazon: none unless newsletters have an Amazon share,
            // and none while it is held or its 24 hours are used.
            $amazonOpen = $this->share->open();
            $forAmazon = $amazonOpen ? max(0, min($amazonCount ?? $count, $this->share->roomToQueue())) : 0;

            if ($forAmazon < 1 && $this->pace->hourlyRemaining() < 1) {
                throw new RuntimeException(
                    'Titan allows '.$this->pace->hourlyLimit().' an hour from this mailbox. '
                    .$this->pace->sentThisHour().' already went out in the last hour. Try again when that hour has passed.'
                );
            }

            $queued = $this->mailboxQueued($newsletter);
            if ($queued < 1) {
                if ($forAmazon < 1 && $this->pace->dailyRemaining() < 1) {
                    throw new RuntimeException('The mailbox has already used its '.$this->pace->dailyLimit().' sends for today. The next batch can start tomorrow.');
                }

                // Without an Amazon share, at least one, as always; with one, 0 means nothing for the mailbox this time.
                $count = max($amazonOpen ? 0 : 1, min($count, $this->pace->availableNow()));
                $this->queueNextBatch($newsletter, $count, true, false, $forAmazon);
            } else {
                $count = max(1, min($count, $this->pace->hourlyRemaining()));
                if ($forAmazon > 0) {
                    // The mailbox still has its part of an earlier batch to send: only Amazon's part grows.
                    $this->queueNextBatch($newsletter, 0, true, false, $forAmazon);
                }
            }

            // Only this newsletter's queue: another one's leftovers wait for their own send.
            $sent = $this->drainLocked($count, true, null, (int) $newsletter->getKey());
            $fresh = $newsletter->fresh() ?? $newsletter;
            $progress = $this->progress($fresh);
            $amazonQueued = $this->share->queued((int) $fresh->getKey());

            return [
                'sent' => $sent,
                'failed' => $progress['failed'],
                'queued' => $progress['queued'],
                'waiting' => $this->audience->waitingCount($fresh),
                'hold' => $this->pace->holdReason(),
                'amazon_queued' => $amazonQueued,
                'amazon_hold' => $amazonQueued > 0 ? $this->share->waitingReason() : null,
            ];
        } finally {
            $this->releaseDrainLock();
        }
    }

    /**
     * The batch is only a queue until a process sends it. Start that process
     * when the scheduler is not already doing it.
     */
    public function ensureRunning(): bool
    {
        if (app()->environment('testing')) {
            return false;
        }

        if ($this->pace->queued() < 1 || $this->pace->holdReason() !== null) {
            return false;
        }

        if ($this->runnerIsAlive()) {
            return true;
        }

        return $this->spawn();
    }

    public function runnerIsAlive(): bool
    {
        if (! Cache::has(self::RUNNER_LOCK)) {
            return false;
        }

        $beat = Cache::get(self::RUNNER_HEARTBEAT);
        if (! is_string($beat) || $beat === '') {
            return true;
        }

        try {
            return Carbon::parse($beat)->greaterThan(now()->subSeconds(90));
        } catch (\Throwable) {
            return false;
        }
    }

    public function spawnError(): ?string
    {
        $error = Cache::get(self::SPAWN_ERROR);

        return is_string($error) && $error !== '' ? $error : null;
    }

    public function claimRunner(): bool
    {
        return Cache::add(self::RUNNER_LOCK, (string) getmypid(), 90);
    }

    public function refreshRunner(): void
    {
        Cache::put(self::RUNNER_LOCK, (string) getmypid(), 90);
        Cache::put(self::RUNNER_HEARTBEAT, now()->toIso8601String(), 120);
    }

    public function releaseRunner(): void
    {
        Cache::forget(self::RUNNER_LOCK);
        Cache::forget(self::RUNNER_HEARTBEAT);
    }

    private function spawn(): bool
    {
        if (! function_exists('exec') || $this->functionDisabled('exec')) {
            Cache::put(self::SPAWN_ERROR, 'The server cannot start the newsletter sender in the background. Queued mail stays waiting until the scheduler runs.', now()->addHour());

            return false;
        }

        $php = $this->phpBinary();
        $log = storage_path('logs/newsletter-sender.log');
        $command = 'nohup '.escapeshellarg($php).' '.escapeshellarg(base_path('artisan')).' newsletter:work >> '.escapeshellarg($log).' 2>&1 &';
        exec($command, $output, $code);

        if ($code !== 0) {
            Cache::put(self::SPAWN_ERROR, 'The newsletter sender did not start (exit '.$code.').', now()->addHour());

            return false;
        }

        Cache::forget(self::SPAWN_ERROR);

        return true;
    }

    private function phpBinary(): string
    {
        $candidates = [];
        if (PHP_SAPI === 'cli') {
            $candidates[] = PHP_BINARY;
        }
        $candidates[] = PHP_BINDIR.DIRECTORY_SEPARATOR.'php';
        $candidates[] = '/usr/bin/php';
        $candidates[] = '/usr/local/bin/php';

        foreach ($candidates as $path) {
            if ($path !== '' && is_executable($path)) {
                return $path;
            }
        }

        return 'php';
    }

    private function functionDisabled(string $name): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return in_array($name, $disabled, true);
    }

    /**
     * Send up to $limit queued messages, of one newsletter or of all of them.
     * Mailbox-wide Titan errors pause the rest. Returns 0 while another sender
     * is going through the queue.
     */
    public function drain(int $limit, bool $respectPace = true, ?callable $tick = null, ?int $newsletterId = null): int
    {
        if ($limit < 1 || ! $this->takeDrainLock()) {
            return 0;
        }

        try {
            return $this->drainLocked($limit, $respectPace, $tick, $newsletterId);
        } finally {
            $this->releaseDrainLock();
        }
    }

    public function cancelQueued(Newsletter $newsletter): int
    {
        // A sender going through this batch right now stops before its next message.
        Cache::put(self::STOPPED_AT.$newsletter->getKey(), microtime(true), now()->addDay());

        $deleted = $newsletter->queuedDeliveries()->delete();
        $this->refreshProgress($newsletter->fresh() ?? $newsletter);

        return $deleted;
    }

    /**
     * Sends what waits for Amazon, for at most $seconds, and returns how many went. Run every
     * minute by newsletter:amazon-share, so a batch of thousands goes out as a row of short runs
     * and none of them outlives its lock or a time limit; a run that stops (the server restarts,
     * the time is up) is simply followed by the next, which takes the rows still queued.
     *
     * Its limits are Amazon's share's own (AmazonShare): so many in any 24 hours, so many a
     * second. Nothing is sent while the share is closed (Newsletters not ticked, Amazon's details
     * missing, the site not listening to Amazon's notices), held by the stop rule, or waiting
     * after Amazon refused an email: the rows stay queued for Amazon and are never sent by the
     * mailbox instead.
     */
    public function drainAmazon(int $seconds = 45, ?callable $tick = null): int
    {
        if (! AmazonShare::routesKnown()) {
            return 0;
        }

        $this->share->failStuck();
        if ($this->share->queued() < 1) {
            return 0;
        }

        // Mail queued on the live site comes along when its members are copied to
        // staging: only the live site sends it.
        if (! LiveServer::allowsCustomerActions()) {
            // Asked every minute: said once an hour.
            if (Cache::add('newsletter_amazon_skipped_logged', 1, now()->addHour())) {
                LiveServer::skipped('queued newsletter emails through Amazon');
            }

            return 0;
        }

        if (! $this->share->open() || $this->share->judge() !== null || $this->share->holdReason() !== null) {
            return 0;
        }

        $room = $this->share->sendRoom();
        $seconds = max(1, min(55, $seconds));
        $this->amazonOwner = Str::random(20);
        if ($room < 1 || ! Cache::add(self::AMAZON_LOCK, $this->amazonOwner, self::DRAIN_LOCK_SECONDS)) {
            return 0;
        }

        try {
            return $this->drainAmazonLocked(min($room, $this->share->perSecond() * $seconds), $seconds, $tick);
        } finally {
            if (Cache::get(self::AMAZON_LOCK) === $this->amazonOwner) {
                Cache::forget(self::AMAZON_LOCK);
            }
        }
    }

    /**
     * drainAmazon() once its lock is held: at most $most emails, at most $seconds. One connection
     * to Amazon serves the whole run, and each email waits its turn so no more than the typed
     * number leave in a second.
     */
    private function drainAmazonLocked(int $most, int $seconds, ?callable $tick): int
    {
        $startedAt = microtime(true);
        $deadline = $startedAt + $seconds;
        $gap = 1 / $this->share->perSecond();
        $nextAt = 0.0;
        $via = SendingService::for(SendingService::NEWSLETTER);
        if (! $via->amazon) {
            return 0;
        }

        $mailer = null;
        $sent = 0;
        $handled = 0;
        $failedInARow = 0;
        /** @var array<int, Newsletter> $touched */
        $touched = [];

        try {
            while ($sent < $most && microtime(true) < $deadline) {
                $rows = NewsletterDelivery::query()
                    ->where('is_test', false)
                    ->where('status', NewsletterDelivery::STATUS_QUEUED)
                    ->where('via', AmazonShare::AMAZON)
                    ->orderBy('id')
                    ->limit(min(100, $most - $sent))
                    ->get();
                $moved = 0;

                foreach ($rows as $row) {
                    if ($sent >= $most || microtime(true) >= $deadline) {
                        break 2;
                    }
                    if ($tick !== null) {
                        $tick();
                    }
                    Cache::put(self::AMAZON_LOCK, $this->amazonOwner, self::DRAIN_LOCK_SECONDS);

                    if ($this->stoppedSince((int) $row->newsletter_id, $startedAt)) {
                        continue;
                    }

                    $claimed = NewsletterDelivery::query()
                        ->whereKey($row->getKey())
                        ->where('status', NewsletterDelivery::STATUS_QUEUED)
                        ->update(['status' => NewsletterDelivery::STATUS_SENDING, 'updated_at' => now()]);
                    if ($claimed !== 1) {
                        continue;
                    }
                    $moved++;
                    $row->forceFill(['status' => NewsletterDelivery::STATUS_SENDING])->syncOriginalAttribute('status');

                    $newsletter = $touched[(int) $row->newsletter_id] ?? $row->newsletter;
                    if (! $newsletter) {
                        $row->delete();

                        continue;
                    }
                    $touched[(int) $newsletter->getKey()] = $newsletter;

                    // Fresh, because an account can be blocked or deleted while its message waits.
                    $user = $row->user_id ? User::query()->find($row->user_id) : null;
                    if ($this->releaseIfNoLongerWanted($row, $newsletter, $user)) {
                        continue;
                    }

                    // No more than the typed number in a second.
                    $this->pause($nextAt - microtime(true));
                    $nextAt = microtime(true) + $gap;

                    try {
                        $this->transmit($newsletter, [
                            'email' => strtolower((string) $row->email),
                            'name' => (string) ($user->name ?? ''),
                            'user_id' => $user ? (int) $user->id : null,
                        ], (string) ($row->locale ?: $newsletter->language), $via, $mailer);

                        $row->forceFill([
                            'status' => NewsletterDelivery::STATUS_SENT,
                            'error' => null,
                            'sent_at' => now(),
                        ])->save();
                        $sent++;
                        $failedInARow = 0;
                    } catch (\Throwable $exception) {
                        // Amazon's answers arrive already in plain words and marked as Amazon's (transmit()).
                        $message = $exception->getMessage();

                        if (AmazonSes::said($message) && AmazonSes::stopsABatch($message)) {
                            // It did not go out, and the next would meet the same answer: back in
                            // Amazon's queue, and the share waits. Never sent by the mailbox instead.
                            $row->forceFill(['status' => NewsletterDelivery::STATUS_QUEUED])->save();
                            $this->share->hold($message, $this->share->holdUntilFor($message));

                            break 2;
                        }

                        $row->forceFill([
                            'status' => NewsletterDelivery::STATUS_FAILED,
                            'error' => $message,
                            'sent_at' => null,
                        ])->save();

                        if (++$failedInARow >= self::FAILURES_IN_A_ROW) {
                            // Not one address's fault any more: the rest wait instead of failing one by one.
                            $this->share->hold(self::FAILURES_IN_A_ROW.' newsletter emails in a row could not be sent through Amazon. The last answer: '.$message, now()->addHour());

                            break 2;
                        }
                    }

                    if (++$handled % self::RECOUNT_EVERY === 0) {
                        foreach ($touched as $one) {
                            $this->refreshProgress($one);
                        }
                        // The news about what came back arrives while the batch goes out.
                        if ($this->share->holdReason() !== null || ! $this->share->open()) {
                            break 2;
                        }
                    }
                }

                if ($moved === 0) {
                    // Nothing left that this run can take.
                    break;
                }
            }
        } finally {
            foreach ($touched as $one) {
                rescue(fn () => $this->refreshProgress($one), null, false);
            }
        }

        return $sent;
    }

    /** Waits before the next email through Amazon. Not in tests, which only count. */
    protected function pause(float $seconds): void
    {
        if ($seconds > 0 && ! app()->environment('testing')) {
            usleep((int) round(min(1.0, $seconds) * 1_000_000));
        }
    }

    /**
     * drain() once the lock is held. Each message is claimed (queued to
     * sending) just before it goes out, and only the sender whose claim
     * changed the row sends it, so nothing goes out twice and a message
     * "Stop this batch" took out of the queue is never sent.
     *
     * This is the mailbox's part: what waits for Amazon is left for drainAmazon().
     */
    private function drainLocked(int $limit, bool $respectPace, ?callable $tick, ?int $newsletterId): int
    {
        // Mail queued on the live site comes along when its members are copied to
        // staging: only the live site sends it.
        if (! LiveServer::allowsCustomerActions()) {
            LiveServer::skipped('queued newsletter emails');

            return 0;
        }

        if ($respectPace) {
            if ($this->pace->holdReason() !== null) {
                return 0;
            }

            $limit = min($limit, $this->pace->hourlyRemaining());
        }

        if ($limit < 1) {
            return 0;
        }

        $startedAt = microtime(true);
        $rows = NewsletterDelivery::query()
            ->where('is_test', false)
            ->where('status', NewsletterDelivery::STATUS_QUEUED)
            ->when(AmazonShare::routesKnown(), fn ($query) => $query->where('via', AmazonShare::MAILBOX))
            ->when($newsletterId !== null, fn ($query) => $query->where('newsletter_id', $newsletterId))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $sent = 0;
        // Decided when the batch was queued: these are the mailbox's, whatever is ticked now.
        $via = null;

        foreach ($rows as $row) {
            if ($tick !== null) {
                $tick();
            }
            $this->refreshDrainLock();

            if ($this->stoppedSince((int) $row->newsletter_id, $startedAt)) {
                continue;
            }

            $claimed = NewsletterDelivery::query()
                ->whereKey($row->getKey())
                ->where('status', NewsletterDelivery::STATUS_QUEUED)
                ->update(['status' => NewsletterDelivery::STATUS_SENDING]);
            if ($claimed !== 1) {
                continue;
            }
            $row->forceFill(['status' => NewsletterDelivery::STATUS_SENDING])->syncOriginalAttribute('status');

            $newsletter = $row->newsletter;
            if (! $newsletter) {
                $row->delete();

                continue;
            }

            // Fresh, because an account can be blocked or deleted while its message waits.
            $user = $row->user_id ? User::query()->find($row->user_id) : null;
            if ($this->releaseIfNoLongerWanted($row, $newsletter, $user)) {
                $this->refreshProgress($newsletter);

                continue;
            }

            try {
                $via ??= SendingService::mailbox(SendingService::NEWSLETTER);
                $this->transmit($newsletter, [
                    'email' => strtolower((string) $row->email),
                    'name' => (string) ($user->name ?? ''),
                    'user_id' => $user ? (int) $user->id : null,
                ], (string) ($row->locale ?: $newsletter->language), $via);

                $row->forceFill([
                    'status' => NewsletterDelivery::STATUS_SENT,
                    'error' => null,
                    'sent_at' => now(),
                ])->save();
                $sent++;
            } catch (\Throwable $exception) {
                $message = $this->pace->explainedHold($exception->getMessage());

                if ($this->pace->isMailboxFailure($exception->getMessage())) {
                    // It did not go out: back in the queue for when the mailbox accepts mail again.
                    $row->forceFill(['status' => NewsletterDelivery::STATUS_QUEUED])->save();
                    $this->pace->hold($message, $this->pace->holdUntilFor($exception->getMessage()));
                    $this->refreshProgress($newsletter);

                    break;
                }

                $row->forceFill([
                    'status' => NewsletterDelivery::STATUS_FAILED,
                    'error' => $message,
                    'sent_at' => null,
                ])->save();
            }

            $this->refreshProgress($newsletter);
        }

        return $sent;
    }

    /**
     * Members are emailed from the live site only: staging runs on a copy of live
     * members. An example (sendExample()), to the one address typed, goes out anywhere.
     */
    private function ensureLiveSite(): void
    {
        if (! LiveServer::allowsCustomerActions()) {
            LiveServer::skipped('newsletter to members');

            throw new RuntimeException('Not sent: this is not the live site, and only the live site emails members. An example to your own address works here.');
        }
    }

    /**
     * "Stop this batch" was pressed for this newsletter after this sender started.
     */
    private function stoppedSince(int $newsletterId, float $startedAt): bool
    {
        $stoppedAt = Cache::get(self::STOPPED_AT.$newsletterId);

        return is_numeric($stoppedAt) && (float) $stoppedAt >= $startedAt;
    }

    private function takeDrainLock(): bool
    {
        $this->drainOwner = Str::random(20);

        return Cache::add(self::DRAIN_LOCK, $this->drainOwner, self::DRAIN_LOCK_SECONDS);
    }

    // Each message renews it, so a long batch keeps it and a dead sender's lapses.
    private function refreshDrainLock(): void
    {
        Cache::put(self::DRAIN_LOCK, $this->drainOwner, self::DRAIN_LOCK_SECONDS);
    }

    private function releaseDrainLock(): void
    {
        if (Cache::get(self::DRAIN_LOCK) === $this->drainOwner) {
            Cache::forget(self::DRAIN_LOCK);
        }
    }

    /**
     * @return array{sent: int, failed: int, queued: int}
     */
    public function progress(Newsletter $newsletter): array
    {
        $sent = [];
        $failed = [];
        $queued = [];

        // Plain rows, not models: a newsletter can have tens of thousands.
        foreach ($newsletter->deliveries()->where('is_test', false)->toBase()->get(['email', 'status']) as $row) {
            $email = strtolower((string) $row->email);
            if ($row->status === NewsletterDelivery::STATUS_SENT) {
                $sent[$email] = true;
            } elseif ($row->status === NewsletterDelivery::STATUS_QUEUED) {
                $queued[$email] = true;
            } elseif ($row->status === NewsletterDelivery::STATUS_FAILED) {
                $failed[$email] = true;
            }
        }

        foreach (array_keys($sent + $queued) as $email) {
            unset($failed[$email]);
        }

        return [
            'sent' => count($sent),
            'failed' => count($failed),
            'queued' => count($queued),
        ];
    }

    /**
     * @param  array{email: string, name: string, user_id: int|null}  $recipient
     */
    private function deliver(Newsletter $newsletter, array $recipient, string $locale, bool $isTest): bool
    {
        $amazon = false;
        try {
            // An example leaves the way that address's newsletter would: through Amazon for a
            // proved address while newsletters have an Amazon share that is not held, otherwise
            // through the mailbox.
            $amazon = $this->share->open() && $this->share->holdReason() === null && $this->audience->provedAddress($recipient['email']);
            $via = $amazon ? SendingService::for(SendingService::NEWSLETTER) : SendingService::mailbox(SendingService::NEWSLETTER);
            $amazon = $via->amazon;

            $this->transmit($newsletter, $recipient, $locale, $via);
            $this->log($newsletter, $recipient, $locale, $isTest, NewsletterDelivery::STATUS_SENT, null, $amazon);

            return true;
        } catch (\Throwable $exception) {
            $this->log(
                $newsletter,
                $recipient,
                $locale,
                $isTest,
                NewsletterDelivery::STATUS_FAILED,
                TitanMailbox::explainFailure($exception->getMessage()),
                $amazon,
            );

            return false;
        }
    }

    /**
     * Sends one newsletter email through the service given: the mailbox, or Amazon for an address
     * of Amazon's share. $mailer keeps that service's connection between the emails of one run.
     *
     * @param  array{email: string, name: string, user_id: int|null}  $recipient
     */
    private function transmit(Newsletter $newsletter, array $recipient, string $locale, Outgoing $via, ?Mailer &$mailer = null): void
    {
        $html = $this->renderer->html($newsletter, $locale, $recipient, false);
        $text = $this->renderer->text($newsletter, $locale, $recipient, false);
        $subject = $this->renderer->subject($newsletter, $locale);
        if ($subject === '') {
            throw new RuntimeException('Add a subject before sending.');
        }

        $fromName = filled($newsletter->from_name)
            ? (string) $newsletter->from_name
            : TitanMailbox::fromName();
        $replyTo = filter_var((string) $newsletter->reply_to, FILTER_VALIDATE_EMAIL)
            ? (string) $newsletter->reply_to
            : null;
        $unsubscribeUrl = $this->renderer->unsubscribeUrl($recipient['email'], $locale);
        $fromAddress = filter_var((string) $newsletter->from_address, FILTER_VALIDATE_EMAIL)
            ? (string) $newsletter->from_address
            : TitanMailbox::ADDRESS;

        if ($via->pinsFrom) {
            $fromAddress = $via->fromAddress;
        }

        $pending = new NewsletterMail(
            htmlBody: $html,
            textBody: $text,
            subjectLine: $subject,
            fromAddress: $fromAddress,
            fromName: $fromName,
            replyToAddress: $replyTo,
            unsubscribeUrl: $unsubscribeUrl !== '' ? $unsubscribeUrl : null,
        );

        try {
            $mailer ??= $via->mailer();
            EmailsSent::sending($via->kind, fn () => $mailer->to($recipient['email'], $recipient['name'] !== '' ? $recipient['name'] : null)
                ->send($pending));
        } catch (\Throwable $exception) {
            if (! $via->amazon) {
                throw $exception;
            }

            // Amazon's answer in plain words and marked as Amazon's, so the batch waits for the
            // reasons it should and fails one row for the others (NewsletterPace::isMailboxFailure).
            throw new RuntimeException($via->explain($exception->getMessage()), 0, $exception);
        }
    }

    /**
     * Checked again just before sending, since people change while a batch
     * waits: an address that unsubscribed or was left out by hand, an account
     * deleted or blocked since, or a phone sign-in's internal address is not emailed.
     */
    private function releaseIfNoLongerWanted(NewsletterDelivery $row, Newsletter $newsletter, ?User $user): bool
    {
        $email = strtolower((string) $row->email);
        $reason = null;

        if (NeverEmail::holds($email)) {
            $reason = 'This address is on the never-email list.';
        } elseif (NewsletterSuppression::query()->where('email', $email)->exists()) {
            $reason = 'This address unsubscribed before the message was sent.';
        } elseif (in_array($email, $this->audience->excludedEmails($newsletter), true)) {
            $reason = 'Left out of this newsletter by hand.';
        } elseif (NewsletterAudience::isPhonePlaceholder($email)) {
            $reason = 'Phone sign-in accounts have no real email address.';
        } elseif (! $user && $newsletter->audience !== Newsletter::AUDIENCE_CUSTOM) {
            // Only a typed address list can hold people without an account.
            $reason = 'This account was deleted before the message was sent.';
        } elseif ($user && $user->isBlocked() && $newsletter->exclude_blocked) {
            $reason = 'This account was blocked before the message was sent.';
        }

        if ($reason === null) {
            return false;
        }

        $row->forceFill([
            'status' => NewsletterDelivery::STATUS_FAILED,
            'error' => $reason,
            'sent_at' => null,
        ])->save();

        return true;
    }

    private function refreshProgress(Newsletter $newsletter): void
    {
        $sent = $newsletter->deliveries()
            ->where('is_test', false)
            ->where('status', NewsletterDelivery::STATUS_SENT)
            ->count();
        $failed = $newsletter->deliveries()
            ->where('is_test', false)
            ->where('status', NewsletterDelivery::STATUS_FAILED)
            ->count();
        $queued = $newsletter->queuedDeliveries()->count();

        $newsletter->forceFill([
            'status' => $queued > 0
                ? Newsletter::STATUS_SENDING
                : ($sent > 0 ? Newsletter::STATUS_SENT : Newsletter::STATUS_DRAFT),
            'sent_at' => $sent > 0 ? ($newsletter->sent_at ?? now()) : $newsletter->sent_at,
            'sent_count' => $sent,
            'failed_count' => $failed,
        ])->save();
    }

    /**
     * @param  array{email: string, name: string, user_id: int|null}  $recipient
     */
    private function log(
        Newsletter $newsletter,
        array $recipient,
        string $locale,
        bool $isTest,
        string $status,
        ?string $error,
        bool $amazon = false,
    ): void {
        if (! $newsletter->getKey()) {
            return;
        }

        NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->getKey(),
            'user_id' => $recipient['user_id'],
            'email' => $recipient['email'],
            'locale' => $locale,
            'is_test' => $isTest,
            'status' => $status,
            'error' => $error,
            'sent_at' => $status === NewsletterDelivery::STATUS_SENT ? now() : null,
        ] + (AmazonShare::routesKnown() ? ['via' => $amazon ? AmazonShare::AMAZON : AmazonShare::MAILBOX] : []));
    }

    /** How many of this newsletter's emails wait for the mailbox (before the rows can say, all of them). */
    private function mailboxQueued(Newsletter $newsletter): int
    {
        return $newsletter->queuedDeliveries()
            ->when(AmazonShare::routesKnown(), fn ($query) => $query->where('via', AmazonShare::MAILBOX))
            ->count();
    }
}
