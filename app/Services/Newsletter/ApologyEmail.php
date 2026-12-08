<?php

namespace App\Services\Newsletter;

use App\Mail\ApologyMail;
use App\Models\DesignedVoice;
use App\Models\GenerationError;
use App\Models\Newsletter;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\VoiceApology;
use App\Support\LiveServer;
use App\Support\TitanMailbox;
use App\Support\VoiceTier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use RuntimeException;

/**
 * The apology a member gets after their voice failed twice and the fault was ours: the
 * voices were too busy, a limit on our side held them back, or a voice took too long and
 * was stopped. Never for a text that was refused or that the voices would not read, and
 * never for a translation that could not be made: those are not ours to apologise for,
 * and the email puts the failure down to how busy the voices were, which would not be true
 * of them. Its words stay neutral: an apology, no credits used, it works again.
 *
 * It is worked out from what is already kept, every few minutes (listen:apology-emails):
 * the voices marked failed in the studio, the apps and the browser extension, with the
 * sentence their member was shown, and the free demo's failures. Nothing is added to the
 * making of a voice, so it cannot slow one down or break one.
 *
 * A member is written to when all of this holds:
 *  - two or more such failures within a day of each other (a developer key's requests and
 *    AI apps do not count: programs fail twice in a second);
 *  - half an hour has passed since the last one, and they have not made a voice since
 *    (a member who got their voice on the next try needs no email);
 *  - the same kind of voice has been made since, and nobody's has failed in the last half
 *    hour: the email says it is working again, so it waits until that is true;
 *  - not more than a day has passed, and they were not written to in the last week.
 *
 * Every case is kept (voice_apologies): sent, or left out and why. In Arabic and English,
 * in the newsletter's email design; its words and its switch are in Emails → Apology. Off
 * until the owner has read the words and switched it on, and only ever from the live site.
 */
class ApologyEmail
{
    public const GROUP = 'apology';

    /** Failures of ours it takes, within WITHIN_HOURS of each other. */
    public const FAILURES_NEEDED = 2;

    public const WITHIN_HOURS = 24;

    /** How long after the last failure before anything is sent: time to try again, and for the voices to settle. */
    public const WAIT_MINUTES = 30;

    /** A failure by anyone this lately means the voices may still be failing. */
    public const STILL_FAILING_MINUTES = 30;

    /** After this long without seeing the voices work again, the moment has passed. */
    public const TOO_LATE_HOURS = 24;

    /** A member gets at most one apology in this many days. */
    public const QUIET_DAYS = 7;

    /** How far back failures are read: the day they may be in, and the day an apology may wait. */
    private const LOOK_BACK_HOURS = 48;

    /** An email that could not be sent is tried again after this long, MAX_TRIES times in all. */
    private const RETRY_MINUTES = 60;

    private const MAX_TRIES = 3;

    /** One left "sending" this long was interrupted: the owner is shown it, and it is not sent again. */
    public const INTERRUPTED_MINUTES = 15;

    private const LOCK = 'apology-emails';

    public const STATE_DUE = 'due';

    public const STATE_WAITING = 'waiting';

    public const STATE_LEFT_OUT = 'left_out';

    public const KIND_PREMIUM = 'premium';

    public const KIND_STANDARD = 'standard';

    public const KIND_CLONED = 'cloned';

    public const KIND_DESIGNED = 'designed';

    /** The sentences a failed voice keeps when the fault was ours (App\Support\GenerationMessage). */
    private const OUR_FAULT = [
        'ui.backend.dashboard_voice_generation_failed_try_again',
        'ui.backend.premium_voices_busy',
        'ui.backend.premium_voices_our_limit',
        'ui.backend.cloned_voices_our_limit',
        'ui.backend.designed_voices_our_limit',
        'ui.backend.generation_stuck_refunded',
    ];

    /** The one of those kept for any failure nothing else explains: counted only when its error is not about the text. */
    private const UNEXPLAINED = 'ui.backend.dashboard_voice_generation_failed_try_again';

    public function __construct(private readonly NewsletterPace $pace) {}

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            // Off until the owner has read the words and turned it on.
            'enabled' => '0',
            'order' => 'ar_en',
            'subject_en' => "Sorry, your voice didn't come through",
            'subject_ar' => 'نعتذر، لم يكتمل صوتك في إسمع',
            'headline_en' => "Sorry, your voice didn't come through",
            'headline_ar' => 'نعتذر، لم يكتمل صوتك',
            // Formatted as a newsletter is: **bold**, and lines that start "- " are a list.
            'body_en' => "Hi {name},\n\nYou tried to create a voice in Listen and it didn't come through. **We're sorry about that.**\n\nOur voices were in very high demand at that moment, and your request couldn't be completed in time.\n\n- **No credits were used.** Your balance is exactly as it was.\n- **Everything is running smoothly again**, and your voice is ready to be created.\n- **Need a hand?** Just reply to this email and we will help you ourselves.\n\nThank you for your patience, and for being part of Listen.\n\nWaleed\nFounder of Listen",
            'body_ar' => "أهلاً {name}،\n\nحاولت إنشاء صوت في «إسمع» ولم يكتمل طلبك، **ونعتذر لك عن ذلك.**\n\nشهدت أصواتنا إقبالاً كبيراً في تلك اللحظة، فلم يكتمل طلبك في وقته.\n\n- **لم يُخصم أي رصيد من حسابك.** رصيدك كما هو تماماً.\n- **عادت الخدمة إلى العمل بسلاسة**، وصوتك جاهز للإنشاء الآن.\n- **تحتاج إلى مساعدة؟** ردّ على هذه الرسالة وسنساعدك بأنفسنا.\n\nشكراً لصبرك، ولكونك جزءاً من «إسمع».\n\nم. وليد\nمؤسس «إسمع»",
            'cta_label_en' => 'Create my voice',
            'cta_label_ar' => 'أنشئ صوتي',
            'footer_en' => "You are getting this email because a voice you tried to create in Listen wasn't completed. Questions? Just reply to this email.",
            'footer_ar' => 'تصلك هذه الرسالة لأن صوتاً حاولت إنشاءه في «إسمع» لم يكتمل. لديك سؤال؟ ردّ على هذه الرسالة.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function settings(): array
    {
        $settings = [];
        foreach (self::defaults() as $key => $default) {
            $value = SiteSetting::get(self::GROUP.'_'.$key);
            $settings[$key] = is_string($value) && trim($value) !== '' ? $value : $default;
        }

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(array $data): void
    {
        foreach (array_keys(self::defaults()) as $key) {
            if (array_key_exists($key, $data)) {
                $value = is_bool($data[$key]) ? ($data[$key] ? '1' : '0') : trim((string) $data[$key]);
                SiteSetting::set(self::GROUP.'_'.$key, $value, self::GROUP);
            }
        }
    }

    public function enabled(): bool
    {
        return $this->settings()['enabled'] === '1';
    }

    /**
     * Why nothing goes out by itself now, in the admin's words, or null when it does.
     */
    public function blocker(): ?string
    {
        return match (true) {
            ! VoiceApology::ready() => 'Run the migrations first.',
            ! LiveServer::allowsCustomerActions() => 'This is not the live site: it never emails members.',
            ! $this->enabled() => '"Send the email automatically" is off.',
            default => null,
        };
    }

    // ---------- who is owed one

    /**
     * Every member with two or more failures of ours lately that no apology covers yet,
     * and where each stands: due (it can go now), waiting (and for what), or left out (and
     * why). Nothing is sent or written: the run and the admin's list both read this.
     *
     * @return list<array{user_id:int, user:?User, failures:int, first_failed_at:Carbon, last_failed_at:Carbon, kinds:list<string>, state:string, why:string}>
     */
    public function cases(): array
    {
        if (! VoiceApology::ready()) {
            return [];
        }

        $now = now();
        $byMember = $this->failures($now->copy()->subHours(self::LOOK_BACK_HOURS));
        if ($byMember === []) {
            return [];
        }

        // The latest failure of ours by anyone, for each kind of voice: while it is fresh,
        // that kind may still be failing.
        $latest = [];
        foreach ($byMember as $failures) {
            foreach ($failures as $failure) {
                if (! isset($latest[$failure['kind']]) || $failure['at']->gt($latest[$failure['kind']])) {
                    $latest[$failure['kind']] = $failure['at'];
                }
            }
        }
        $freshFrom = $now->copy()->subMinutes(self::STILL_FAILING_MINUTES);
        $stillFailing = array_keys(array_filter($latest, fn (Carbon $at): bool => $at->gt($freshFrom)));

        $ids = array_keys($byMember);
        $covered = VoiceApology::query()
            ->whereIn('user_id', $ids)
            ->selectRaw('user_id, max(last_failed_at) as covered_until')
            ->groupBy('user_id')
            ->pluck('covered_until', 'user_id');
        $users = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        $worksAgain = [];

        $cases = [];
        foreach ($byMember as $userId => $failures) {
            $coveredUntil = isset($covered[$userId]) ? Carbon::parse($covered[$userId]) : null;
            // Only what no apology covers yet: an old run of failures is never answered twice.
            $failures = array_values(array_filter($failures, fn (array $f): bool => $coveredUntil === null || $f['at']->gt($coveredUntil)));
            // A demo error that an apology already answered and that was seen again since
            // is one new failure, however many it stands for.
            $failures = array_map(fn (array $f): array => $coveredUntil !== null && $f['from'] !== null && $f['from']->lte($coveredUntil) ? ['times' => 1] + $f : $f, $failures);
            if ($failures === []) {
                continue;
            }
            usort($failures, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

            $last = end($failures)['at'];
            $near = array_filter($failures, fn (array $f): bool => $f['at']->gte($last->copy()->subHours(self::WITHIN_HOURS)));
            $moments = (int) array_sum(array_column($near, 'times'));
            if ($moments < self::FAILURES_NEEDED) {
                continue;
            }

            $user = $users->get($userId);
            if (! $user) {
                continue;
            }

            $kinds = array_values(array_unique(array_column($near, 'kind')));
            sort($kinds);
            [$state, $why] = $this->standing($user, $last, $kinds, $now, $stillFailing, $worksAgain);

            $cases[] = [
                'user_id' => (int) $userId,
                'user' => $user,
                'failures' => (int) array_sum(array_column($failures, 'times')),
                'first_failed_at' => $failures[0]['at'],
                'last_failed_at' => $last,
                'kinds' => $kinds,
                'state' => $state,
                'why' => $why,
            ];
        }

        // What can go first, then what waits, then what is left out; the oldest failure first.
        $order = [self::STATE_DUE => 0, self::STATE_WAITING => 1, self::STATE_LEFT_OUT => 2];
        usort($cases, fn (array $a, array $b): int => [$order[$a['state']], $a['last_failed_at']->getTimestamp(), $a['user_id']] <=> [$order[$b['state']], $b['last_failed_at']->getTimestamp(), $b['user_id']]);

        return $cases;
    }

    /**
     * Where one member's case stands, with the reason in the admin's words.
     *
     * @param  list<string>  $kinds
     * @param  list<string>  $stillFailing  the kinds of voice that failed for someone in the last half hour
     * @param  array<string, bool>  $worksAgain  what was already looked up in this pass
     * @return array{0: string, 1: string}
     */
    private function standing(User $user, Carbon $last, array $kinds, Carbon $now, array $stillFailing, array &$worksAgain): array
    {
        if ($last->gt($now->copy()->subMinutes(self::WAIT_MINUTES))) {
            return [self::STATE_WAITING, 'their last failure was less than '.self::WAIT_MINUTES.' minutes ago'];
        }
        if ($this->madeVoiceSince((int) $user->id, $last)) {
            return [self::STATE_LEFT_OUT, 'they made a voice after it failed'];
        }
        if ($user->is_admin) {
            return [self::STATE_LEFT_OUT, 'a team account'];
        }
        if ($user->isBlocked()) {
            return [self::STATE_LEFT_OUT, 'their account is blocked'];
        }
        if (! filter_var((string) $user->email, FILTER_VALIDATE_EMAIL) || PaidWelcomeEmail::isPhoneSignupAddress((string) $user->email)) {
            return [self::STATE_LEFT_OUT, 'they signed up without an email address'];
        }

        $lately = VoiceApology::query()
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query
                ->where(fn ($sent) => $sent->where('status', VoiceApology::SENT)->where('sent_at', '>=', $now->copy()->subDays(self::QUIET_DAYS)))
                // One on its way, or waiting for another try, counts as written to.
                ->orWhere(fn ($open) => $open->whereIn('status', [VoiceApology::SENDING, VoiceApology::FAILED])->where('created_at', '>=', $now->copy()->subDays(self::QUIET_DAYS))))
            ->latest('id')
            ->first();
        if ($lately) {
            return [self::STATE_LEFT_OUT, $lately->status === VoiceApology::SENT
                ? 'they were sent an apology on '.$lately->sent_at?->format('j M').', less than '.self::QUIET_DAYS.' days before'
                : 'an apology from '.$lately->created_at?->format('j M').' is still being sent to them'];
        }

        if ($last->lt($now->copy()->subHours(self::TOO_LATE_HOURS))) {
            return [self::STATE_LEFT_OUT, 'more than '.self::TOO_LATE_HOURS.' hours passed before the voices were seen working again'];
        }
        foreach ($kinds as $kind) {
            if (in_array($kind, $stillFailing, true)) {
                return [self::STATE_WAITING, 'a '.self::kindLabel($kind).' failed in the last '.self::STILL_FAILING_MINUTES.' minutes, so it may still be failing'];
            }
            $key = $kind.'|'.$last->getTimestamp();
            $worksAgain[$key] ??= $this->madeSince($kind, $last);
            if (! $worksAgain[$key]) {
                return [self::STATE_WAITING, 'no '.self::kindLabel($kind).' has been made since, so it is not known to work again yet'];
            }
        }

        return [self::STATE_DUE, ''];
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::KIND_CLONED => 'cloned voice',
            self::KIND_DESIGNED => 'designed voice',
            self::KIND_STANDARD => 'standard voice',
            default => 'premium voice',
        };
    }

    /**
     * The failures of ours since then, by member: when each happened and what kind of voice
     * it was. Members' own voices only (no developer key), and the free demo's.
     *
     * @return array<int, list<array{at: Carbon, kind: string, times: int, from: ?Carbon}>>
     */
    private function failures(Carbon $since): array
    {
        $sentences = [];
        foreach (self::OUR_FAULT as $key) {
            foreach (['en', 'ar'] as $locale) {
                $sentences[trim((string) trans($key, [], $locale))] = $key;
            }
        }

        // "Last changed" only narrows the search (it has an index): when a voice failed is
        // when it was made, which nothing changes afterwards.
        $rows = DB::table('audio_generations')
            ->where('status', 'failed')
            ->where('updated_at', '>=', $since)
            ->where('created_at', '>=', $since)
            ->whereNull('api_key_id')
            ->whereNotNull('user_id')
            ->whereIn('error_message', array_keys($sentences))
            ->get(['id', 'user_id', 'voice_name', 'voice_tier', 'error_message', 'created_at']);

        // The sentence kept when nothing else explains a failure says nothing about its
        // cause: its error is read, and one about the text is not ours.
        $unexplained = $rows->filter(fn ($row): bool => $sentences[trim((string) $row->error_message)] === self::UNEXPLAINED)->pluck('id');
        $aboutText = $unexplained->isEmpty() ? [] : GenerationError::query()
            ->where('subject_type', 'audio_generation')
            ->whereIn('subject_id', $unexplained->all())
            ->get(['subject_id', 'exception_class', 'message'])
            ->filter(fn (GenerationError $error): bool => self::aboutTheText($error->exception_class, $error->message))
            ->pluck('subject_id')
            ->flip()
            ->all();

        $byMember = [];
        foreach ($rows as $row) {
            if (isset($aboutText[$row->id])) {
                continue;
            }
            $byMember[(int) $row->user_id][] = [
                'at' => Carbon::parse($row->created_at),
                'kind' => self::kindOf($row->voice_name, $row->voice_tier),
                'times' => 1,
                'from' => null,
            ];
        }

        // The free demo keeps no failed voice, only its error: the same one again within
        // the hour is counted on its row, so the row stands for that many failures.
        $demo = GenerationError::query()
            ->where('source', GenerationError::SOURCE_DEMO)
            ->whereNotNull('user_id')
            ->where('last_seen_at', '>=', $since)
            ->get(['user_id', 'voice_name', 'voice_tier', 'exception_class', 'message', 'occurrences', 'created_at', 'last_seen_at']);
        foreach ($demo as $error) {
            if (self::aboutTheText($error->exception_class, $error->message)) {
                continue;
            }
            $kind = self::kindOf($error->voice_name, $error->voice_tier);
            $lastSeen = Carbon::parse($error->last_seen_at);
            $firstSeen = $error->created_at ? Carbon::parse($error->created_at) : $lastSeen;
            $times = max(1, (int) $error->occurrences);
            if ($times > 1 && $firstSeen->gte($since) && $firstSeen->lt($lastSeen)) {
                $byMember[(int) $error->user_id][] = ['at' => $firstSeen, 'kind' => $kind, 'times' => 1, 'from' => null];
                $times--;
            }
            // When the ones in between happened is not kept: they stand at the last, with
            // the moment the row began (so a row already answered is not counted again).
            $byMember[(int) $error->user_id][] = ['at' => $lastSeen, 'kind' => $kind, 'times' => $times, 'from' => $firstSeen];
        }

        return $byMember;
    }

    /**
     * Whether a stored error is about the member's text (refused, not read, not translated,
     * or turned down as invalid): never ours to apologise for.
     */
    public static function aboutTheText(?string $class, ?string $message): bool
    {
        return preg_match('/TextRefused|ContentRefused|TranslationFailed|ValidationException/', (string) $class) === 1
            || preg_match('/blocked the prompt|refused the text|INVALID_ARGUMENT|HTTP 400\b/i', (string) $message) === 1;
    }

    private static function kindOf(?string $voiceName, ?string $tier): string
    {
        $voiceName = (string) $voiceName;

        return match (true) {
            str_starts_with($voiceName, 'cloned_') => self::KIND_CLONED,
            DesignedVoice::isKey($voiceName) => self::KIND_DESIGNED,
            VoiceTier::normalize($tier) === VoiceTier::HD => self::KIND_PREMIUM,
            default => self::KIND_STANDARD,
        };
    }

    /** Whether the member has made a voice after that moment, in the studio or in the free demo. */
    private function madeVoiceSince(int $userId, Carbon $after): bool
    {
        return DB::table('audio_generations')->where('user_id', $userId)->where('status', 'done')->where('created_at', '>', $after)->exists()
            || (bool) rescue(fn (): bool => DB::table('demo_voice_generations')->where('user_id', $userId)->where('created_at', '>', $after)->exists(), false, false);
    }

    /** Whether anyone has made a voice of that kind after that moment: it works again. */
    private function madeSince(string $kind, Carbon $after): bool
    {
        // "Last changed" narrows the search by its index; a voice is never changed before it is made.
        $voices = DB::table('audio_generations')->where('status', 'done')->where('updated_at', '>', $after)->where('created_at', '>', $after);
        // "_" stands for any one letter here, which is close enough: no other voice is named like these.
        $cloned = 'cloned_%';
        $designed = DesignedVoice::KEY_PREFIX.'%';

        $made = match ($kind) {
            self::KIND_CLONED => $voices->where('voice_name', 'like', $cloned)->exists(),
            self::KIND_DESIGNED => $voices->where('voice_name', 'like', $designed)->exists(),
            self::KIND_STANDARD => $voices->where('voice_tier', VoiceTier::STANDARD)->exists(),
            default => $voices->where('voice_tier', VoiceTier::HD)->where('voice_name', 'not like', $cloned)->where('voice_name', 'not like', $designed)->exists(),
        };
        if ($made || in_array($kind, [self::KIND_CLONED, self::KIND_DESIGNED], true)) {
            return $made;
        }

        // The free demo's voices are made by the same engines.
        return (bool) rescue(fn (): bool => DB::table('demo_voice_generations')
            ->where('created_at', '>', $after)
            ->where('voice_tier', $kind === self::KIND_STANDARD ? VoiceTier::STANDARD : VoiceTier::HD)
            ->exists(), false, false);
    }

    // ---------- sending

    /**
     * One pass (listen:apology-emails): keeps the cases that are left out, sends the ones
     * that are due (a few at most, and none while the mailbox is held), and tries again the
     * ones that could not be sent. Does nothing while the email is off or on a server that
     * is not the live site.
     *
     * @return array{sent:int, left_out:int, failed:int, waiting:int}
     */
    public function run(): array
    {
        $done = ['sent' => 0, 'left_out' => 0, 'failed' => 0, 'waiting' => 0];
        if ($this->blocker() !== null) {
            return $done;
        }

        $lock = Cache::lock(self::LOCK, 300);
        if (! $lock->get()) {
            return $done;
        }

        try {
            $held = $this->pace->holdReason() !== null;
            $room = $this->pace->perMinute();
            $mailboxDown = false;

            foreach ($this->toRetry() as $row) {
                if ($held || $mailboxDown || $done['sent'] >= $room) {
                    break;
                }
                $result = $this->retry($row);
                $done[$result] = ($done[$result] ?? 0) + 1;
                $mailboxDown = $result === 'failed';
            }

            foreach ($this->cases() as $case) {
                if ($case['state'] === self::STATE_WAITING) {
                    $done['waiting']++;

                    continue;
                }
                if ($case['state'] === self::STATE_LEFT_OUT) {
                    $done['left_out'] += $this->keep($case, VoiceApology::SKIPPED, $case['why']) ? 1 : 0;

                    continue;
                }
                // Due, but the mailbox cannot take it now: it waits for the next pass.
                if ($held || $mailboxDown || $done['sent'] >= $room) {
                    $done['waiting']++;

                    continue;
                }

                $row = $this->keep($case, VoiceApology::SENDING, null);
                if (! $row) {
                    continue;
                }
                $result = $this->attempt($row, $case['user']);
                $done[$result]++;
                $mailboxDown = $result === 'failed';
            }
        } finally {
            $lock->release();
        }

        return $done;
    }

    /**
     * Keeps a case: claimed first, so two passes at the same moment keep (and send) one.
     * Returns null when it was already kept.
     *
     * @param  array{user_id:int, user:?User, failures:int, first_failed_at:Carbon, last_failed_at:Carbon, kinds:list<string>, state:string, why:string}  $case
     */
    private function keep(array $case, string $status, ?string $note): ?VoiceApology
    {
        try {
            return VoiceApology::query()->create([
                'user_id' => $case['user_id'],
                'failures' => $case['failures'],
                'first_failed_at' => $case['first_failed_at'],
                'last_failed_at' => $case['last_failed_at'],
                'kinds' => implode(',', $case['kinds']),
                'status' => $status,
                'note' => $note !== null ? mb_substr($note, 0, 300) : null,
                'email' => $status === VoiceApology::SENDING ? strtolower(trim((string) $case['user']?->email)) : null,
                'tries' => $status === VoiceApology::SENDING ? 1 : 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** Sends a claimed apology and keeps how it went: 'sent' or 'failed'. */
    private function attempt(VoiceApology $row, ?User $user): string
    {
        try {
            if (! $user) {
                throw new InvalidArgumentException('The member no longer exists.');
            }
            $this->send($user);
        } catch (\Throwable $e) {
            $row->update(['status' => VoiceApology::FAILED, 'note' => mb_substr($e->getMessage(), 0, 300)]);
            Log::warning('The apology email could not be sent.', ['user_id' => $row->user_id, 'error' => $e->getMessage()]);

            return 'failed';
        }

        $row->update(['status' => VoiceApology::SENT, 'sent_at' => now(), 'note' => null]);
        Log::info('Apology email sent.', ['user_id' => $row->user_id, 'failures' => $row->failures]);

        return 'sent';
    }

    /**
     * The apologies that could not be sent and are due another try: within the day, a few times at most.
     *
     * @return \Illuminate\Support\Collection<int, VoiceApology>
     */
    private function toRetry()
    {
        return VoiceApology::query()
            ->with('user')
            ->where('status', VoiceApology::FAILED)
            ->where('tries', '<', self::MAX_TRIES)
            ->where('updated_at', '<=', now()->subMinutes(self::RETRY_MINUTES))
            ->where('created_at', '>=', now()->subHours(self::TOO_LATE_HOURS))
            ->orderBy('id')
            ->get();
    }

    /** Another try for one that could not be sent: 'sent', 'failed' or 'left_out'. */
    private function retry(VoiceApology $row): string
    {
        $user = $row->user;
        if (! $user || ($row->last_failed_at && $this->madeVoiceSince((int) $user->id, $row->last_failed_at))) {
            $row->update(['status' => VoiceApology::SKIPPED, 'note' => $user ? 'they made a voice before it could be sent' : 'the member no longer exists']);

            return 'left_out';
        }

        // Claimed again first: only the pass that moves it on sends it.
        $claimed = VoiceApology::query()
            ->whereKey($row->id)
            ->where('status', VoiceApology::FAILED)
            ->where('tries', $row->tries)
            ->update(['status' => VoiceApology::SENDING, 'tries' => $row->tries + 1, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return 'left_out';
        }

        return $this->attempt($row->refresh(), $user);
    }

    /**
     * Sends the email. With $testTo it goes to that address instead (a test copy can go
     * from any server). Throws when it could not be sent.
     */
    public function send(User $user, ?string $testTo = null): void
    {
        $to = strtolower(trim((string) ($testTo ?? $user->email)));
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('There is no valid email address to send to.');
        }

        $newsletter = $this->asNewsletter($this->settings(), (string) $user->name);
        $renderer = app(NewsletterRenderer::class);
        // An account message, not a newsletter: no unsubscribe link, and the greeting is in the words.
        $recipient = ['name' => (string) $user->name, 'no_greeting' => true];

        $fromAddress = TitanMailbox::ADDRESS;
        if (! app()->environment('testing')) {
            TitanMailbox::apply();
            TitanMailbox::requirePassword();
            $fromAddress = TitanMailbox::username();
        }

        $mail = new ApologyMail(
            htmlBody: $renderer->html($newsletter, Newsletter::LANGUAGE_BOTH, $recipient),
            textBody: $renderer->text($newsletter, Newsletter::LANGUAGE_BOTH, $recipient),
            subjectLine: $renderer->subject($newsletter, Newsletter::LANGUAGE_BOTH),
            fromAddress: $fromAddress,
            fromName: TitanMailbox::fromName(),
            replyToAddress: TitanMailbox::ADDRESS,
        );

        try {
            (app()->environment('testing') ? Mail::mailer() : Mail::mailer('titan'))->to($to)->send($mail);
        } catch (\Throwable $e) {
            throw new RuntimeException(TitanMailbox::explainFailure($e->getMessage()), 0, $e);
        }
    }

    /**
     * The email shown in the admin preview, for a sample member.
     *
     * @param  array<string, string>|null  $settings
     */
    public function previewHtml(?array $settings = null): string
    {
        $newsletter = $this->asNewsletter($settings ?? $this->settings(), '');

        return app(NewsletterRenderer::class)->html($newsletter, Newsletter::LANGUAGE_BOTH, ['preview' => true, 'no_greeting' => true]);
    }

    /** Where the email's button leads: the studio (on a phone with the app, the app). */
    public static function studioUrl(string $lang): string
    {
        return rtrim((string) config('app.url', ''), '/').'/'.$lang.'/dashboard';
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function asNewsletter(array $settings, string $memberName): Newsletter
    {
        $fields = [
            'language' => Newsletter::LANGUAGE_BOTH,
            'bilingual_order' => ($settings['order'] ?? 'ar_en') === 'en_ar' ? 'en_ar' : 'ar_en',
        ];

        // {name} is the first name; with none, the greeting closes up ("Hi, ...").
        $first = trim((string) (preg_split('/\s+/u', trim($memberName))[0] ?? ''));
        $fill = function (string $text) use ($first): string {
            $text = $first !== '' ? str_replace('{name}', $first, $text) : preg_replace('/\s*\{name\}/u', '', $text);

            return preg_replace('/[ \t]{2,}/', ' ', (string) $text) ?? (string) $text;
        };

        foreach (['en', 'ar'] as $lang) {
            foreach (['subject', 'headline', 'body', 'cta_label', 'footer'] as $field) {
                $fields[$field.'_'.$lang] = $fill((string) ($settings[$field.'_'.$lang] ?? ''));
            }
            $fields['preheader_'.$lang] = $fields['headline_'.$lang];
            $fields['cta_url_'.$lang] = self::studioUrl($lang);
        }

        return new Newsletter($fields);
    }
}
