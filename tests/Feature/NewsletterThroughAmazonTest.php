<?php

namespace Tests\Feature;

use App\Filament\Pages\NewsletterMailbox;
use App\Filament\Resources\NewsletterResource\Pages\EditNewsletter;
use App\Models\NeverEmailEntry;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\Payment;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Auth\PasswordResetMailer;
use App\Services\Newsletter\AmazonShare;
use App\Services\Newsletter\NewsletterAudience;
use App\Services\Newsletter\NewsletterPace;
use App\Services\Newsletter\NewsletterSender;
use App\Support\EmailVerification;
use App\Support\Mail\AmazonNotices;
use App\Support\Mail\AmazonSes;
use App\Support\Mail\AutomaticNeverEmail;
use App\Support\Mail\EmailsSent;
use App\Support\Mail\SendingService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * With Newsletters ticked for Amazon, a newsletter leaves two ways, decided for each person when
 * the batch is queued: through Amazon for an address a person has proved or pays with, through
 * the mailbox for everyone else. Each way has its own limits and counts only what it sent itself:
 * the mailbox keeps its minute, hour and day; Amazon's share has the two limits the owner typed
 * and is not held to the mailbox's 500 a day. What is queued for Amazon is only ever sent through
 * Amazon. The safety is the stop rule: too many returned emails or spam reports hold Amazon's
 * share, and only that, until the owner releases it.
 *
 * In these tests Amazon's mailer keeps its messages in memory, apart from the default mailer's
 * (the mailbox's stand-in here), so each test can see which of the two took an email.
 */
class NewsletterThroughAmazonTest extends TestCase
{
    use RefreshDatabase;

    // The account number Amazon's own documentation uses in its examples.
    private const TOPIC = 'arn:aws:sns:eu-central-1:123456789012:listen-email-notices';

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        // The site is reading Amazon's notices, Amazon's details are saved, Newsletters is ticked.
        SiteSetting::set(AmazonNotices::TOPIC, self::TOPIC, AmazonNotices::GROUP);
        SiteSetting::set(AmazonNotices::CONFIRMED_TOPIC, self::TOPIC, AmazonNotices::GROUP);
        SiteSetting::set(AmazonNotices::CONFIRMED_AT, now()->subDay()->toIso8601String(), AmazonNotices::GROUP);
        AmazonSes::store('eu-central-1', 'test-sending-user-name', 'smtp-secret-pass-1234');
        SendingService::saveKinds([SendingService::NEWSLETTER]);
    }

    public function test_a_proved_address_goes_through_amazon_and_every_other_through_the_mailbox(): void
    {
        $this->assertTrue($this->share()->open());
        $recently = now()->subDays(2);

        // Proved: confirmed by the link, signs in with Google or Apple, or has paid.
        User::factory()->create(['email' => 'confirmed@example.test', 'created_at' => $recently]);
        User::factory()->unverified()->create(['email' => 'google@example.test', 'created_at' => $recently, 'google_id' => 'g-1']);
        User::factory()->unverified()->create(['email' => 'apple@example.test', 'created_at' => $recently, 'apple_id' => 'a-1']);
        $paid = User::factory()->unverified()->create(['email' => 'paid@example.test', 'created_at' => $recently]);
        Payment::query()->create([
            'user_id' => $paid->id, 'reference' => 'charge:ch_test_proved', 'method' => Payment::METHOD_CARD, 'amount_minor' => 900,
            'refunded_minor' => 0, 'currency' => 'usd', 'description' => 'Subscription creation', 'paid_at' => now()->subDay(),
        ]);
        // Not proved, and written to all the same: an account from before confirmation existed,
        // and one that only confirmed a phone number.
        User::factory()->unverified()->create(['email' => 'early@example.test', 'created_at' => now()->parse(EmailVerification::SINCE)->subDay()]);
        User::factory()->unverified()->create(['email' => 'phone@example.test', 'created_at' => $recently, 'phone_verified_at' => now()]);

        $audience = app(NewsletterAudience::class);
        foreach (['confirmed@example.test', 'GOOGLE@example.test', 'apple@example.test', 'paid@example.test'] as $address) {
            $this->assertTrue($audience->provedAddress($address), $address);
        }
        foreach (['early@example.test', 'phone@example.test', 'nobody@example.test', ''] as $address) {
            $this->assertFalse($audience->provedAddress($address), $address);
        }

        $newsletter = $this->newsletter();
        $result = app(NewsletterSender::class)->sendNow($newsletter, 50, true, 50);

        // The mailbox's part went before the request ended; Amazon's part is lined up.
        $this->assertSame(2, $result['sent']);
        $this->assertSame(4, $result['amazon_queued']);
        $this->assertNull($result['amazon_hold']);
        $this->assertSame(['early@example.test', 'phone@example.test'], $this->recipients($this->throughTheMailbox()));
        $this->assertCount(0, $this->throughAmazon());

        // It goes out by itself, in the background.
        $this->assertSame(4, app(NewsletterSender::class)->drainAmazon());
        $this->assertSame(['apple@example.test', 'confirmed@example.test', 'google@example.test', 'paid@example.test'], $this->recipients($this->throughAmazon()));
        $this->assertCount(2, $this->throughTheMailbox());

        // Each row says which way it went.
        $this->assertSame(4, NewsletterDelivery::query()->where('via', AmazonShare::AMAZON)->where('status', NewsletterDelivery::STATUS_SENT)->count());
        $this->assertSame(2, NewsletterDelivery::query()->where('via', AmazonShare::MAILBOX)->where('status', NewsletterDelivery::STATUS_SENT)->count());
        $this->assertSame(6, (int) $newsletter->fresh()->sent_count);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);

        // Every newsletter email carries the unsubscribe link and the one-click header, both ways.
        foreach ($this->throughAmazon()->merge($this->throughTheMailbox()) as $message) {
            $headers = $message->getOriginalMessage()->getHeaders();
            $this->assertStringContainsString('/newsletter/unsubscribe?', (string) $headers->get('List-Unsubscribe')?->getBodyAsString());
            $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')?->getBodyAsString());
        }
    }

    public function test_typed_addresses_and_examples_follow_the_same_rule(): void
    {
        User::factory()->create(['email' => 'member@example.test']);
        $newsletter = $this->newsletter(['audience' => Newsletter::AUDIENCE_CUSTOM, 'custom_emails' => "member@example.test\ncompany@example.test"]);

        // A list typed by hand: the member's confirmed address through Amazon, the address with no account through the mailbox.
        app(NewsletterSender::class)->sendNow($newsletter, 10, true, 10);
        app(NewsletterSender::class)->drainAmazon();
        $this->assertSame(['member@example.test'], $this->recipients($this->throughAmazon()));
        $this->assertSame(['company@example.test'], $this->recipients($this->throughTheMailbox()));

        // An example leaves the way its address's newsletter would, and is no part of either limit.
        $this->forgetSent();
        app(NewsletterSender::class)->sendExample($newsletter, 'member@example.test', Newsletter::LANGUAGE_EN);
        app(NewsletterSender::class)->sendExample($newsletter, 'owner-elsewhere@example.test', Newsletter::LANGUAGE_EN);
        $this->assertSame(['member@example.test'], $this->recipients($this->throughAmazon()));
        $this->assertSame(['owner-elsewhere@example.test'], $this->recipients($this->throughTheMailbox()));
        $this->assertSame(1, $this->share()->sentLastDay());
        $this->assertSame(1, app(NewsletterPace::class)->sentToday());
    }

    public function test_the_mailbox_keeps_its_limits_and_amazons_share_is_not_held_to_them(): void
    {
        config(['newsletter.daily_limit' => 3, 'newsletter.hourly_limit' => 2]);
        $this->unproved(5);
        $this->proved(8);
        $pace = app(NewsletterPace::class);
        $newsletter = $this->newsletter();

        $result = app(NewsletterSender::class)->sendNow($newsletter, 100, true, 100);

        // The mailbox took what its hour allows, as always; all eight proved addresses were lined up for Amazon.
        $this->assertSame(2, $result['sent']);
        $this->assertSame(8, $result['amazon_queued']);
        $this->assertSame(8, app(NewsletterSender::class)->drainAmazon());
        $this->assertCount(2, $this->throughTheMailbox());
        $this->assertCount(8, $this->throughAmazon());

        // Each counts only its own: ten went out today, and the mailbox's day shows two.
        $this->assertSame(2, $pace->sentToday());
        $this->assertSame(2, $pace->sentThisHour());
        $this->assertSame(1, $pace->dailyRemaining());
        $this->assertSame(0, $pace->hourlyRemaining());
        $this->assertSame(8, $this->share()->sentLastDay());
        // The Mailbox page counts all ten from their own rows, and nothing writes them a second time.
        $this->assertSame(['day' => 10, 'week' => 10, 'amazon' => 8, 'mailbox' => 2], EmailsSent::figures()['kinds'][SendingService::NEWSLETTER]);
        $this->assertDatabaseCount(EmailsSent::TABLE, 0);

        // The mailbox's hour is used: nothing more goes that way, and the unproved are not moved to Amazon.
        $this->proved(2);
        $result = app(NewsletterSender::class)->sendNow($newsletter, 100, true, 100);
        $this->assertSame(0, $result['sent']);
        $this->assertSame(2, $result['amazon_queued']);
        $this->assertSame(2, app(NewsletterSender::class)->drainAmazon());
        $this->assertCount(2, $this->throughTheMailbox());
        $this->assertCount(10, $this->throughAmazon());
        $this->assertSame(3, $result['waiting']);
    }

    public function test_with_amazon_not_ready_the_batch_is_the_mailboxs_and_is_held_to_its_limits(): void
    {
        // Ticked, but Amazon's details can no longer be read: nothing can leave through Amazon.
        SiteSetting::set(AmazonSes::PASSWORD, 'not-readable', AmazonSes::GROUP);
        $this->assertFalse(AmazonSes::ready());
        $this->assertFalse($this->share()->open());
        config(['newsletter.daily_limit' => 3, 'newsletter.hourly_limit' => 3]);
        $this->proved(6);
        $newsletter = $this->newsletter();

        $result = app(NewsletterSender::class)->sendNow($newsletter, 100, true, 100);

        // Proved or not, everyone is the mailbox's now: three, the mailbox's day, and they count against it.
        $this->assertSame(3, $result['sent']);
        $this->assertSame(0, $result['amazon_queued']);
        $this->assertCount(3, $this->throughTheMailbox());
        $this->assertSame(3, NewsletterDelivery::query()->where('via', AmazonShare::MAILBOX)->count());
        $this->assertSame(0, NewsletterDelivery::query()->where('via', AmazonShare::AMAZON)->count());
        $this->assertSame(3, app(NewsletterPace::class)->sentToday());
        $this->assertSame(0, app(NewsletterPace::class)->dailyRemaining());
        $this->assertSame(0, $this->share()->sentLastDay());

        // And the mailbox's day is the end of it: the other three wait for tomorrow.
        try {
            app(NewsletterSender::class)->sendNow($newsletter, 100, true, 100);
            $this->fail('The mailbox\'s limit was passed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Titan allows 3 an hour', $e->getMessage());
        }
        $this->assertCount(3, $this->throughTheMailbox());
        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());
    }

    public function test_what_was_queued_for_amazon_waits_when_amazon_stops_being_ready_and_is_never_sent_by_the_mailbox(): void
    {
        $this->proved(3);
        $newsletter = $this->newsletter();
        app(NewsletterSender::class)->sendNow($newsletter, 10, true, 10);
        $this->assertSame(3, $this->share()->queued());

        // Unticked, or the details gone, or the site no longer listening: the three wait.
        foreach ([
            'Newsletters is not ticked' => fn () => SendingService::saveKinds([]),
            'can no longer be read' => function (): void {
                SendingService::saveKinds([SendingService::NEWSLETTER]);
                SiteSetting::set(AmazonSes::PASSWORD, 'not-readable', AmazonSes::GROUP);
            },
            'not reading Amazon' => function (): void {
                AmazonSes::store('eu-central-1', 'test-sending-user-name', 'smtp-secret-pass-1234');
                SiteSetting::set(AmazonNotices::UNSUBSCRIBED_AT, now()->toIso8601String(), AmazonNotices::GROUP);
            },
        ] as $says => $happens) {
            $happens();
            $this->assertSame(0, app(NewsletterSender::class)->drainAmazon(), $says);
            // The mailbox's own senders do not take them either.
            $this->assertSame(0, app(NewsletterSender::class)->drain(10));
            $this->assertSame(0, app(NewsletterSender::class)->sendNow($newsletter, 10, true, 10)['sent']);
            $this->assertStringContainsString($says, (string) $this->share()->waitingReason());
        }
        $this->assertCount(0, $this->throughTheMailbox());
        $this->assertCount(0, $this->throughAmazon());
        $this->assertSame(3, NewsletterDelivery::query()->where('via', AmazonShare::AMAZON)->where('status', NewsletterDelivery::STATUS_QUEUED)->count());

        // The newsletter says what waits and why, and that "Stop this batch" is the way out.
        $admin = User::factory()->create(['is_admin' => true]);
        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->assertSee('waiting for Amazon: 3')
            ->assertSee('They are not sent by the mailbox instead');
        // So does the Mailbox page, in yellow above the figures.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertSeeHtmlInOrder(['data-mailbox-alert="warning"', 'Waiting because: ', 'data-newsletter-state', '3 queued earlier still wait for Amazon.'])
            ->assertDontSee('HELD:');

        // Listening again: they go, through Amazon.
        SiteSetting::set(AmazonNotices::UNSUBSCRIBED_AT, '', AmazonNotices::GROUP);
        $this->assertNull($this->share()->waitingReason());
        $this->assertSame(3, app(NewsletterSender::class)->drainAmazon());
        $this->assertCount(3, $this->throughAmazon());
        $this->assertCount(0, $this->throughTheMailbox());
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> Amazon's answer, what the page says, minutes until the next try */
    public static function refusals(): array
    {
        return [
            // Passing troubles are tried again within minutes.
            'too fast' => ['454 Throttling failure: Maximum sending rate exceeded.', 'Amazon says email is being sent too fast', 5],
            // Amazon's quota rolls, so room comes back by the hour: tried again in an hour, not tomorrow.
            'daily quota' => ['454 Throttling failure: Daily message quota exceeded.', "Amazon's daily sending limit", 60],
            // Someone has to do something in Amazon or in the admin first: half a day, or until released by hand.
            'paused' => ['554 Message rejected: Sending paused for this account.', 'Amazon has paused sending', 720],
            'try later' => ['454 Temporary authentication failure', 'Amazon could not check', 10],
            'sign-in refused' => ['535 Authentication Credentials Invalid', 'Amazon refused the sending username or password', 720],
            'not reachable' => ['Connection could not be established with host "ssl://email-smtp.eu-central-1.amazonaws.com:465"', 'The site could not connect to Amazon', 10],
        ];
    }

    #[DataProvider('refusals')]
    public function test_an_email_amazon_refuses_for_everyone_waits_and_is_tried_again_through_amazon(string $answer, string $says, int $minutes): void
    {
        $this->proved(3);
        $this->unproved(1);
        $newsletter = $this->newsletter();
        $this->amazonAnswers($answer);

        $result = app(NewsletterSender::class)->sendNow($newsletter, 10, true, 10);
        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());

        // Nothing is burned as failed and nothing spills: the three wait for Amazon, held, with the reason.
        $this->assertSame(3, NewsletterDelivery::query()->where('via', AmazonShare::AMAZON)->where('status', NewsletterDelivery::STATUS_QUEUED)->count());
        $this->assertStringContainsString($says, (string) $this->share()->holdReason());
        $this->assertSame(0, app(NewsletterSender::class)->drain(10));
        // The mailbox's own part went as usual, and the mailbox is not paused by Amazon's answer.
        $this->assertSame(1, $result['sent']);
        $this->assertSame(['unproved-1@example.test'], $this->recipients($this->throughTheMailbox()));
        $this->assertNull(app(NewsletterPace::class)->holdReason());

        // Still held just before the time is up, even though Amazon would take them now...
        $this->amazonTakesEmail();
        $this->travel($minutes - 1)->minutes();
        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());
        // ...and tried again after it: through Amazon, never by the mailbox.
        $this->travel(2)->minutes();
        $this->assertNull($this->share()->holdReason());
        $this->assertSame(3, app(NewsletterSender::class)->drainAmazon());
        $this->assertCount(3, $this->throughAmazon());
        $this->assertCount(1, $this->throughTheMailbox());
    }

    public function test_ten_failures_in_a_row_hold_the_share_instead_of_failing_the_whole_batch(): void
    {
        $this->proved(25);
        $newsletter = $this->newsletter();
        app(NewsletterSender::class)->sendNow($newsletter, 0, true, 100);
        // An answer the site does not recognise, the same for every email.
        $this->amazonAnswers('554 Transaction failed: something new');

        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());

        $this->assertSame(10, NewsletterDelivery::query()->where('status', NewsletterDelivery::STATUS_FAILED)->count());
        $this->assertSame(15, NewsletterDelivery::query()->where('status', NewsletterDelivery::STATUS_QUEUED)->where('via', AmazonShare::AMAZON)->count());
        $this->assertStringContainsString('10 newsletter emails in a row could not be sent through Amazon', (string) $this->share()->holdReason());
        $this->assertCount(0, $this->throughTheMailbox());
    }

    public function test_amazons_share_has_its_own_typed_limits_over_a_rolling_day(): void
    {
        $share = $this->share();
        $this->assertSame(40000, $share->dailyLimit());
        $this->assertSame(10, $share->perSecond());
        $admin = User::factory()->create(['is_admin' => true]);

        // Typed on the Mailbox page, inside sane bounds: at most 13 a second, never none.
        foreach ([
            ['amazon_newsletter_per_second' => 14], ['amazon_newsletter_per_second' => 0], ['amazon_newsletter_per_second' => 2.5],
            ['amazon_newsletter_daily' => 0], ['amazon_newsletter_daily' => 1000001], ['amazon_newsletter_daily' => ''],
        ] as $typed) {
            Livewire::actingAs($admin)->test(NewsletterMailbox::class)->fillForm($typed)->call('save')->assertHasFormErrors([array_key_first($typed)]);
        }
        $this->assertSame(40000, $share->dailyLimit());
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertSee('Newsletter emails through Amazon in 24 hours')
            ->assertSee('with room left for sign-in and account emails')
            ->fillForm(['amazon_newsletter_daily' => 5, 'amazon_newsletter_per_second' => 13, 'amazon_kinds' => [SendingService::NEWSLETTER]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(5, $share->dailyLimit());
        $this->assertSame(13, $share->perSecond());

        // Counted over the last 24 hours, not a calendar day: yesterday evening's still count this morning.
        $this->proved(9);
        $newsletter = $this->newsletter();
        $this->assertSame(5, $share->roomToQueue());
        $this->assertSame(4, app(NewsletterSender::class)->sendNow($newsletter, 0, true, 4)['amazon_queued']);
        $this->assertSame(4, app(NewsletterSender::class)->drainAmazon());
        $this->travel(23)->hours();
        $this->assertSame(4, $share->sentLastDay());
        $this->assertSame(1, $share->roomToQueue());

        // Asked for more than is left: only what is left is lined up, and nobody is moved to the mailbox.
        $this->assertSame(1, app(NewsletterSender::class)->sendNow($newsletter, 0, true, 50)['amazon_queued']);
        $this->assertSame(1, app(NewsletterSender::class)->drainAmazon());
        $this->assertSame(0, $share->roomToQueue());
        $this->assertSame(0, app(NewsletterSender::class)->sendNow($newsletter, 0, true, 50)['amazon_queued']);
        $this->assertCount(0, $this->throughTheMailbox());

        // An hour and a bit later the first four are more than 24 hours old: their room is back.
        $this->travel(2)->hours();
        $this->assertSame(1, $share->sentLastDay());
        $this->assertSame(4, $share->roomToQueue());
    }

    public function test_the_limit_is_kept_when_sending_too_and_what_does_not_fit_waits(): void
    {
        $this->proved(6);
        $newsletter = $this->newsletter();
        app(NewsletterSender::class)->sendNow($newsletter, 0, true, 6);
        // The owner lowers the limit while six wait.
        $this->share()->saveLimits(4, 10);

        $this->assertSame(4, app(NewsletterSender::class)->drainAmazon());
        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());

        $this->assertSame(2, $this->share()->queued());
        $this->assertStringContainsString('limit of 4 newsletter emails through Amazon in 24 hours is used', (string) $this->share()->waitingReason());
        $this->assertCount(0, $this->throughTheMailbox());
    }

    public function test_one_run_sends_no_more_than_the_typed_number_a_second_allows_and_the_next_run_goes_on(): void
    {
        $this->proved(20);
        $newsletter = $this->newsletter();
        $this->share()->saveLimits(40000, 2);
        app(NewsletterSender::class)->sendNow($newsletter, 0, true, 20);

        // Two a second for three seconds: six, however fast the test itself runs.
        $this->assertSame(6, app(NewsletterSender::class)->drainAmazon(3));
        $this->assertSame(14, $this->share()->queued());
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);
        $this->assertSame(6, (int) $newsletter->fresh()->sent_count);

        // The next run takes up where that one stopped.
        $this->assertSame(10, app(NewsletterSender::class)->drainAmazon(5));
        $this->assertSame(4, app(NewsletterSender::class)->drainAmazon(55));
        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());
        $this->assertCount(20, $this->throughAmazon());
        // Nobody twice.
        $this->assertCount(20, array_unique($this->recipients($this->throughAmazon())));
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
    }

    public function test_a_batch_of_hundreds_is_lined_up_at_once_and_goes_out_over_several_runs(): void
    {
        $now = now();
        $rows = [];
        for ($i = 1; $i <= 620; $i++) {
            $rows[] = ['name' => 'Member '.$i, 'email' => 'bulk-'.$i.'@example.test', 'password' => 'x', 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        $this->unproved(2);
        $newsletter = $this->newsletter();
        $this->share()->saveLimits(40000, 13);

        $result = app(NewsletterSender::class)->sendNow($newsletter, 10, true, 5000);

        $this->assertSame(620, $result['amazon_queued']);
        $this->assertSame(2, $result['sent']);
        $this->assertSame(620, NewsletterDelivery::query()->where('via', AmazonShare::AMAZON)->where('status', NewsletterDelivery::STATUS_QUEUED)->count());

        // Each run is bounded by its seconds: 13 a second for 20 seconds is 260.
        $this->assertSame(260, app(NewsletterSender::class)->drainAmazon(20));
        $this->assertSame(260, app(NewsletterSender::class)->drainAmazon(20));
        $this->assertSame(100, app(NewsletterSender::class)->drainAmazon(20));
        $this->assertCount(620, array_unique($this->recipients($this->throughAmazon())));
        $this->assertSame(622, (int) $newsletter->fresh()->sent_count);
        $this->assertSame(0, (int) $newsletter->fresh()->failed_count);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
        $this->assertSame(['sent' => 622, 'failed' => 0, 'queued' => 0], app(NewsletterSender::class)->progress($newsletter->fresh()));
    }

    public function test_someone_already_sent_a_newsletter_is_skipped_whatever_the_case_of_their_address(): void
    {
        User::factory()->create(['email' => 'MiXed.Case@Example.test']);
        $this->proved(1);
        $newsletter = $this->newsletter();
        $sender = app(NewsletterSender::class);
        $sender->sendNow($newsletter, 0, true, 10);
        $this->assertSame(2, $sender->drainAmazon());
        $this->assertSame(['mixed.case@example.test', 'proved-1@example.test'], $this->recipients($this->throughAmazon()));

        // Lined up again: nobody is left, and nobody gets it twice.
        $this->assertSame(0, $sender->sendNow($newsletter, 0, true, 10)['amazon_queued']);
        $this->assertSame(0, app(NewsletterAudience::class)->waitingCount($newsletter));
        $this->assertSame(0, $sender->drainAmazon());
        $this->assertCount(2, $this->throughAmazon());

        // The check is asked for every member each time a batch is lined up, so it must be one the
        // send log's index can answer: lowering the log's own column would make each member's
        // check read the newsletter's whole log (measured: minutes at 50,000 members with 10,000 sent).
        $sql = strtolower((string) (new \ReflectionMethod(NewsletterAudience::class, 'userQuery'))->invoke(app(NewsletterAudience::class), $newsletter)->toSql());
        $this->assertStringContainsString('newsletter_deliveries.email = lower(users.email)', $sql);
        $this->assertStringNotContainsString('lower(newsletter_deliveries.email)', $sql);
        $this->assertTrue(Schema::hasIndex('newsletter_deliveries', 'newsletter_deliveries_sent_lookup_index'));
    }

    public function test_the_stop_rules_lines(): void
    {
        // Returned for good: at least 10, and at least 2% of what was sent.
        $this->assertNull(AmazonShare::passed(10, 1, 0), 'one dead address among the first ten stops nothing');
        $this->assertNull(AmazonShare::passed(100, 9, 0));
        $this->assertNotNull(AmazonShare::passed(100, 10, 0));
        $this->assertNotNull(AmazonShare::passed(500, 10, 0));
        $this->assertNull(AmazonShare::passed(501, 10, 0), 'under 2%');
        $this->assertNull(AmazonShare::passed(40000, 799, 0));
        $this->assertNotNull(AmazonShare::passed(40000, 800, 0));

        // Reported as spam: at least 2, and at least 0.02% (1 in 5,000).
        $this->assertNull(AmazonShare::passed(50, 0, 1), 'one report alone stops nothing');
        $this->assertNotNull(AmazonShare::passed(50, 0, 2));
        $this->assertNotNull(AmazonShare::passed(10000, 0, 2));
        $this->assertNull(AmazonShare::passed(10001, 0, 2), 'under 0.02%');
        $this->assertNull(AmazonShare::passed(40000, 0, 7));
        $this->assertNotNull(AmazonShare::passed(40000, 0, 8));

        // Well under the levels at which Amazon itself reviews an account (5% and 0.1%).
        $this->assertLessThan(0.05, AmazonShare::BOUNCE_RATE);
        $this->assertLessThan(0.001, AmazonShare::COMPLAINT_RATE);

        $this->assertStringContainsString('12 of the 480 newsletter emails sent through Amazon in the last 24 hours came back for good (2.5%)', (string) AmazonShare::passed(480, 12, 0));
        $this->assertStringContainsString('3 of the 9,000 newsletter emails sent through Amazon in the last 7 days were reported as spam (0.033%)', (string) AmazonShare::passed(9000, 0, 3, 168));
    }

    public function test_the_stop_rule_holds_amazons_share_and_only_that_until_the_owner_releases_it(): void
    {
        $this->proved(40);
        $this->unproved(2);
        $newsletter = $this->newsletter();
        $sender = app(NewsletterSender::class);
        $share = $this->share();
        SendingService::saveKinds([SendingService::NEWSLETTER, SendingService::SIGN_IN]);

        $sender->sendNow($newsletter, 1, true, 30);
        $this->assertSame(30, $sender->drainAmazon());
        $this->assertNull($share->judge());

        // Nine of the thirty came back: under ten, nothing is held.
        $this->cameBack(9);
        $this->assertNull($share->judge());
        $this->assertFalse($share->stopped());
        // The tenth: held.
        $this->cameBack(1);
        $this->assertStringContainsString('10 of the 30 newsletter emails sent through Amazon in the last 24 hours came back for good', (string) $share->judge());
        $this->assertTrue($share->stopped());

        // A held share lines nothing up and sends nothing: the ten proved addresses still waiting
        // are not queued for Amazon, and not moved to the mailbox. The mailbox's own part goes on.
        $this->forgetSent();
        $result = $sender->sendNow($newsletter, 5, true, 100);
        $this->assertSame(0, $result['amazon_queued']);
        $this->assertSame(1, $result['sent']);
        $this->assertSame(['unproved-2@example.test'], $this->recipients($this->throughTheMailbox()));
        $this->assertSame(10, $result['waiting']);
        $this->assertSame(0, $sender->drainAmazon());
        $this->assertCount(0, $this->throughAmazon());

        // Sign-in emails are not held by it: a password reset still leaves through Amazon.
        $member = User::factory()->create(['email' => 'forgot@example.test']);
        $this->assertTrue(app(PasswordResetMailer::class)->send($member, 'https://listen.test/en/reset-password/token', 'en'));
        $this->assertSame(['forgot@example.test'], $this->recipients($this->throughAmazon()));

        // Both pages show the hold and its reason, and either releases it.
        $this->travel(5)->minutes();
        $admin = User::factory()->create(['is_admin' => true]);
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertSee('HELD: 10 of the 30 newsletter emails')
            // Above the figures, in red: what went in the last 24 hours, and what waits (nothing: a held share lines nothing up).
            ->assertSeeHtmlInOrder(['data-mailbox-alert="danger"', 'data-figure="newsletters-sent"', '>30</dd>', 'data-figure="newsletters-waiting"', '>0</dd>'])
            ->assertActionVisible('releaseAmazonShare');
        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->assertSee('Newsletters through Amazon are HELD')
            ->assertActionVisible('releaseAmazonShare')
            ->callAction('releaseAmazonShare')
            ->assertNotified('Released');

        // Released: what came back before is not counted again, and the rest goes through Amazon.
        $this->assertFalse($share->stopped());
        $this->assertNull($share->judge());
        $this->forgetSent();
        $result = $sender->sendNow($newsletter, 0, true, 100);
        // The ten proved addresses that were waiting, and the member who asked for a new password.
        $this->assertSame(11, $result['amazon_queued']);
        $this->assertSame(11, $sender->drainAmazon());
        $this->assertCount(11, $this->throughAmazon());
        $this->assertCount(0, $this->throughTheMailbox());
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)->assertDontSee('HELD:')->assertActionHidden('releaseAmazonShare');

        // After the release it is judged afresh: ten of the eleven sent since came back, and it holds again.
        $this->cameBack(10, newest: true);
        $this->assertNotNull($share->judge());
        $this->assertTrue($share->stopped());
    }

    public function test_what_was_already_queued_for_amazon_stays_waiting_while_the_share_is_held(): void
    {
        $this->proved(60);
        $newsletter = $this->newsletter();
        $sender = app(NewsletterSender::class);
        $sender->sendNow($newsletter, 0, true, 60);

        // The news arrives while the batch goes out: the run reads the hold again every 25 emails.
        $handled = 0;
        $sent = $sender->drainAmazon(55, function () use (&$handled): void {
            if (++$handled === 31) {
                $this->share()->stop('Stopped for the test.');
            }
        });
        $this->assertSame(50, $sent);
        $this->assertSame(10, $this->share()->queued());

        // Held: nothing more through Amazon, and nothing by the mailbox instead.
        $this->assertSame(0, $sender->drainAmazon());
        $this->assertSame(0, $sender->drain(100));
        $this->assertSame(0, $sender->sendNow($newsletter, 10, true, 10)['sent']);
        $this->assertCount(50, $this->throughAmazon());
        $this->assertCount(0, $this->throughTheMailbox());
        $this->assertSame(10, NewsletterDelivery::query()->where('via', AmazonShare::AMAZON)->where('status', NewsletterDelivery::STATUS_QUEUED)->count());

        $this->share()->release();
        $this->assertSame(10, $sender->drainAmazon());
        $this->assertCount(60, $this->throughAmazon());
    }

    public function test_what_comes_back_after_a_release_counts_even_for_an_email_sent_before_it(): void
    {
        $this->proved(40);
        $newsletter = $this->newsletter();
        $sender = app(NewsletterSender::class);
        $share = $this->share();
        $sender->sendNow($newsletter, 0, true, 40);
        $this->assertSame(40, $sender->drainAmazon());

        // Two readers report it: held. The owner looks and releases.
        $this->cameBack(2, NeverEmailEntry::COMPLAINT);
        $this->assertNotNull($share->judge());
        $this->travel(1)->hours();
        $share->release();
        $this->assertNull($share->judge());

        // One more report for that same batch, after the release: seen, and one alone holds nothing.
        $this->travel(1)->hours();
        $this->cameBack(1, NeverEmailEntry::COMPLAINT);
        $this->assertNull($share->judge());
        // A second one: the rule is not blind to it because its email went out before the release.
        $this->cameBack(1, NeverEmailEntry::COMPLAINT);
        $this->assertStringContainsString('2 of the 40 newsletter emails sent through Amazon in the last 24 hours were reported as spam', (string) $share->judge());
        $this->assertTrue($share->stopped());

        // The same two days later, when only the 7-day look still holds that batch.
        $this->travel(1)->hours();
        $share->release();
        $this->travel(2)->days();
        $this->assertNull($share->judge());
        $this->cameBack(2, NeverEmailEntry::COMPLAINT);
        $this->assertStringContainsString('2 of the 40 newsletter emails sent through Amazon in the last 7 days were reported as spam', (string) $share->judge());
    }

    public function test_spam_reports_that_arrive_days_later_hold_the_next_send(): void
    {
        $this->proved(12);
        $newsletter = $this->newsletter();
        $sender = app(NewsletterSender::class);
        $sender->sendNow($newsletter, 0, true, 8);
        $this->assertSame(8, $sender->drainAmazon());

        // Three days on, two of those readers have reported it: the last 24 hours show nothing, the last 7 days do.
        $this->travel(3)->days();
        $this->cameBack(2, NeverEmailEntry::COMPLAINT);
        $this->assertSame(0, $this->share()->sentLastDay());
        $reason = (string) $this->share()->judge();
        $this->assertStringContainsString('2 of the 8 newsletter emails sent through Amazon in the last 7 days were reported as spam', $reason);

        // The next newsletter's proved addresses are not sent to until the owner has looked.
        $this->assertSame(0, $sender->sendNow($this->newsletter(), 0, true, 100)['amazon_queued'] ?? 0);
        $this->assertSame(0, $sender->drainAmazon());
        $this->assertCount(8, $this->throughAmazon());
    }

    public function test_a_row_left_going_out_by_a_sender_that_died_is_marked_failed_after_a_while(): void
    {
        $this->proved(2);
        $newsletter = $this->newsletter();
        $sender = app(NewsletterSender::class);
        $sender->sendNow($newsletter, 0, true, 2);
        // One was claimed by a run that then died.
        $stuck = NewsletterDelivery::query()->orderBy('id')->first();
        NewsletterDelivery::query()->whereKey($stuck->id)->update(['status' => NewsletterDelivery::STATUS_SENDING, 'updated_at' => now()]);

        // Not yet: it may still be going out.
        $this->assertSame(1, $sender->drainAmazon());
        $this->assertSame(NewsletterDelivery::STATUS_SENDING, $stuck->fresh()->status);

        $this->travel(AmazonShare::STUCK_MINUTES + 1)->minutes();
        $this->assertSame(0, $sender->drainAmazon());
        $this->assertSame(NewsletterDelivery::STATUS_FAILED, $stuck->fresh()->status);
        $this->assertStringContainsString('not known whether it went', (string) $stuck->fresh()->error);
        // This run did not send it again by itself; like any failed email, the owner's next batch lines the address up again.
        $this->assertCount(1, $this->throughAmazon());
        $this->assertSame(1, $sender->sendNow($newsletter, 0, true, 5)['amazon_queued']);
    }

    public function test_only_the_live_site_sends_what_waits_for_amazon(): void
    {
        $this->proved(2);
        $newsletter = $this->newsletter();
        app(NewsletterSender::class)->sendNow($newsletter, 0, true, 2);

        // Staging holds a copy of live's queue and the same sending details.
        config(['listen.live_actions' => false]);
        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());
        $this->assertCount(0, $this->throughAmazon());
        $this->assertSame(2, $this->share()->queued());
    }

    public function test_the_schedule_runs_the_background_sender_every_minute_without_holding_up_anything_else(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'newsletter:amazon-share'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
        // Each run stops well inside its minute, so one never meets the next.
        $this->assertStringContainsString('--seconds=45', (string) $event->command);

        $this->proved(3);
        app(NewsletterSender::class)->sendNow($this->newsletter(), 0, true, 3);
        $this->artisan('newsletter:amazon-share', ['--seconds' => 5])
            ->expectsOutputToContain('Sent 3 newsletter emails through Amazon.')
            ->assertSuccessful();
        $this->share()->stop('Stopped for the test.');
        $this->proved(1);
        NewsletterDelivery::query()->create(['newsletter_id' => Newsletter::query()->value('id'), 'email' => 'waits@example.test', 'locale' => 'en', 'is_test' => false, 'status' => NewsletterDelivery::STATUS_QUEUED, 'via' => AmazonShare::AMAZON]);
        $this->artisan('newsletter:amazon-share')
            ->expectsOutputToContain('Sent 0 newsletter emails through Amazon.')
            ->expectsOutputToContain('1 waiting. Stopped for the test.')
            ->assertSuccessful();
    }

    public function test_before_the_migration_newsletters_leave_exactly_as_before(): void
    {
        Schema::dropIfExists('email_notices');
        Schema::dropIfExists('never_email_entries');
        Schema::table('newsletter_deliveries', fn ($table) => $table->dropIndex('newsletter_deliveries_via_status_sent_at_index'));
        Schema::table('newsletter_deliveries', fn ($table) => $table->dropIndex('newsletter_deliveries_sent_lookup_index'));
        Schema::table('newsletter_deliveries', fn ($table) => $table->dropColumn(['via', 'returned', 'returned_at']));
        AutomaticNeverEmail::forgetReady();
        config(['newsletter.daily_limit' => 3, 'newsletter.hourly_limit' => 3]);
        $this->proved(4);
        $this->unproved(1);
        $newsletter = $this->newsletter();
        $sender = app(NewsletterSender::class);

        // Ticked or not, there is no Amazon share: everyone is the mailbox's, inside the mailbox's limits.
        $this->assertFalse($this->share()->open());
        $result = $sender->sendNow($newsletter, 100, true, 100);
        $this->assertSame(3, $result['sent']);
        $this->assertSame(0, $result['amazon_queued']);
        $this->assertCount(3, $this->throughTheMailbox());
        $this->assertCount(0, $this->throughAmazon());
        $this->assertSame(3, app(NewsletterPace::class)->sentToday());
        $this->assertSame(0, app(NewsletterPace::class)->dailyRemaining());

        // The background sender has nothing to do, the command runs, and the pages open.
        $this->assertSame(0, $sender->drainAmazon());
        $this->assertSame(0, $this->share()->sentLastDay());
        $this->assertSame(0, $this->share()->queued());
        $this->assertNull($this->share()->judge());
        $this->assertSame(0, $this->share()->failStuck());
        $this->artisan('newsletter:amazon-share')->assertSuccessful();
        $sender->sendExample($newsletter, 'proved-1@example.test', Newsletter::LANGUAGE_EN);
        $this->assertCount(4, $this->throughTheMailbox());

        $admin = User::factory()->create(['is_admin' => true]);
        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])->assertSee('Mailbox today: 3 of 3');
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertSee('Not available yet: the database step for this has not been run on this server.')
            ->fillForm(['amazon_kinds' => []])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_the_newsletter_page_asks_for_each_services_number_and_shows_what_waits(): void
    {
        $this->proved(5);
        $this->unproved(2);
        $newsletter = $this->newsletter();
        $admin = User::factory()->create(['is_admin' => true]);

        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->mountAction('sendToAudience')
            ->assertMountedActionModalSee('How many through Amazon this time')
            ->assertMountedActionModalSee('How many through the mailbox this time')
            ->assertMountedActionModalSee('not held to the mailbox\'s daily limit')
            ->assertMountedActionModalSee('send a small number through Amazon');

        // Neither number can pass its own service's room: five proved addresses fit Amazon's 40,000, 500 do not fit the mailbox's day.
        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->callAction('sendToAudience', data: ['confirm' => true, 'batch_size' => 100000, 'amazon_size' => 100000])
            ->assertHasActionErrors(['batch_size', 'amazon_size']);
        $this->assertSame(0, NewsletterDelivery::query()->count());

        // The owner starts small: three through Amazon, one through the mailbox.
        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->callAction('sendToAudience', data: ['confirm' => true, 'batch_size' => 1, 'amazon_size' => 3])
            ->assertNotified();
        $this->assertCount(1, $this->throughTheMailbox());
        $this->assertSame(3, $this->share()->queued());
        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->assertSee('waiting for Amazon: 3')
            ->assertSee('They go out by themselves in the background');
        $this->assertSame(3, app(NewsletterSender::class)->drainAmazon());

        // Nothing through Amazon this time: only the mailbox's part goes, and no proved address with it.
        Livewire::actingAs($admin)->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->callAction('sendToAudience', data: ['confirm' => true, 'batch_size' => 10, 'amazon_size' => 0])
            ->assertNotified();
        $this->assertSame(['unproved-1@example.test', 'unproved-2@example.test'], $this->recipients($this->throughTheMailbox()));
        $this->assertCount(3, $this->throughAmazon());
        $this->assertSame(0, $this->share()->queued());
    }

    // ── Helpers ─────────────────────────────────────────────────────

    private function share(): AmazonShare
    {
        return app(AmazonShare::class);
    }

    /** @param  array<string, mixed>  $attributes */
    private function newsletter(array $attributes = []): Newsletter
    {
        return Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'audience' => Newsletter::AUDIENCE_ALL,
            'language' => Newsletter::LANGUAGE_EN,
            'subject_en' => 'News',
            'body_en' => 'Hello',
        ], $attributes));
    }

    /** Members whose address is confirmed: proved-1@example.test, proved-2@... */
    private function proved(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            User::factory()->create(['email' => 'proved-'.(++$this->made).'@example.test']);
        }
    }

    /** Accounts from before confirmation existed, never confirmed: unproved-1@example.test, ... */
    private function unproved(int $count): void
    {
        $before = now()->parse(EmailVerification::SINCE)->subDay();
        for ($i = 1; $i <= $count; $i++) {
            User::factory()->unverified()->create(['email' => 'unproved-'.$i.'@example.test', 'created_at' => $before]);
        }
    }

    /** As after Amazon's notices named that many of the emails sent through Amazon (App\Support\Mail\AmazonNotices). */
    private function cameBack(int $count, string $why = NeverEmailEntry::BOUNCE, bool $newest = false): void
    {
        $ids = NewsletterDelivery::query()
            ->where('via', AmazonShare::AMAZON)
            ->where('status', NewsletterDelivery::STATUS_SENT)
            ->whereNull('returned')
            ->orderBy('id', $newest ? 'desc' : 'asc')
            ->limit($count)
            ->pluck('id');
        $this->assertCount($count, $ids);
        NewsletterDelivery::query()->whereKey($ids)->update(['returned' => $why, 'returned_at' => now()]);
    }

    private function amazonAnswers(string $failure): void
    {
        Mail::extend('amazon-says-no', fn () => new class($failure) extends AbstractTransport
        {
            public function __construct(private readonly string $failure)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                throw new TransportException($this->failure);
            }

            public function __toString(): string
            {
                return 'amazon-says-no://';
            }
        });
        config(['mail.mailers.'.AmazonSes::MAILER.'_in_tests' => ['transport' => 'amazon-says-no']]);
    }

    private function amazonTakesEmail(): void
    {
        config(['mail.mailers.'.AmazonSes::MAILER.'_in_tests' => ['transport' => 'array']]);
    }

    /** Both mailers start again with nothing kept. */
    private function forgetSent(): void
    {
        Mail::purge();
        Mail::purge(AmazonSes::MAILER);
        config(['mail.mailers.'.AmazonSes::MAILER => null]);
    }

    private function throughAmazon(): Collection
    {
        $transport = AmazonSes::mailer()->getSymfonyTransport();

        return method_exists($transport, 'messages') ? $transport->messages() : collect();
    }

    private function throughTheMailbox(): Collection
    {
        return Mail::mailer()->getSymfonyTransport()->messages();
    }

    /** @return list<string> sorted */
    private function recipients(Collection $messages): array
    {
        $all = [];
        foreach ($messages as $message) {
            foreach ($message->getOriginalMessage()->getTo() as $address) {
                $all[] = $address->getAddress();
            }
        }
        sort($all);

        return $all;
    }
}
