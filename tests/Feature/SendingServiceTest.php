<?php

namespace Tests\Feature;

use App\Filament\Pages\NewsletterMailbox;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\PurchaseFollowUp;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Auth\PasswordResetMailer;
use App\Services\Billing\BillingLifecycleMail;
use App\Services\Billing\PurchaseFollowUps;
use App\Services\Newsletter\AmazonShare;
use App\Services\Newsletter\ApologyEmail;
use App\Services\Newsletter\NewsletterPace;
use App\Services\Newsletter\NewsletterSender;
use App\Services\StripeWebhookEmailService;
use App\Support\Mail\AmazonNotices;
use App\Support\Mail\AmazonSes;
use App\Support\Mail\EmailsSent;
use App\Support\Mail\NeverEmail;
use App\Support\Mail\SendingService;
use App\Support\TitanMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

/**
 * The owner chooses, for each kind of automatic email, whether the help@ mailbox sends it (as
 * always) or Amazon's sending service does (Emails → Mailbox, part 2). With nothing ticked every
 * email leaves as it did before; a ticked kind leaves through Amazon under the same sender; and
 * the site never stops emailing because Amazon's details are missing or Amazon says no to a
 * sign-in email.
 *
 * In these tests Amazon's mailer keeps its messages in memory, apart from the default mailer's
 * (the mailbox's stand-in here), so each test can see which of the two took an email.
 */
class SendingServiceTest extends TestCase
{
    use RefreshDatabase;

    private const USERNAME = 'test-sending-user-name';

    private const PASSWORD = 'smtp-secret-pass-1234';

    // The account number Amazon's own documentation uses in its examples.
    private const TOPIC = 'arn:aws:sns:eu-central-1:123456789012:listen-email-notices';

    protected function setUp(): void
    {
        parent::setUp();

        // What a server's own settings might say: Amazon must not send under this.
        config(['mail.from.address' => 'server@elsewhere.example', 'mail.from.name' => 'Server']);

        // The site is reading Amazon's returned-email notices, which is what puts newsletters on
        // offer for Amazon. Before that (the tick cannot be used) is its own test below.
        $this->siteIsListening();
    }

    public function test_newsletters_cannot_be_ticked_for_amazon_until_the_site_is_reading_amazons_notices(): void
    {
        // A plain off switch that is on unless a server turns it off; what decides is below.
        $this->assertTrue((bool) (require base_path('config/mail.php'))['amazon_newsletters']);
        $this->siteIsListening(false);
        $this->amazonIsReady();

        // Not on offer, so a tick for it is not saved...
        $this->assertSame([SendingService::SIGN_IN, SendingService::ACCOUNT], SendingService::offered());
        SendingService::saveKinds([SendingService::SIGN_IN, SendingService::NEWSLETTER]);
        $this->assertSame([SendingService::SIGN_IN], SendingService::kinds());

        // ...and one saved some other way counts for nothing: the mailbox sends the newsletter.
        SiteSetting::set(SendingService::SETTING, json_encode([SendingService::NEWSLETTER, SendingService::ACCOUNT]), AmazonSes::GROUP);
        SiteSetting::flushGroupCache(AmazonSes::GROUP);
        $this->assertSame([SendingService::ACCOUNT], SendingService::kinds());
        $this->assertFalse(SendingService::usesAmazon(SendingService::NEWSLETTER));
        $this->assertFalse(SendingService::for(SendingService::NEWSLETTER)->amazon);
        $this->assertTrue(SendingService::for(SendingService::ACCOUNT)->amazon);
        $this->assertFalse(app(AmazonShare::class)->open());

        // The page shows the tick and says why it cannot be used. A browser cannot tick it; a save
        // that carries it all the same is refused whole, and nothing changes.
        $admin = User::factory()->create(['is_admin' => true]);
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertSee('Cannot be ticked yet: the site must be reading Amazon\'s returned-email notices first.')
            ->assertDontSee('Only to addresses a person has proved or pays with')
            ->fillForm(['password' => 'titan-secret-pass', 'amazon_kinds' => [SendingService::SIGN_IN, SendingService::NEWSLETTER]])
            ->call('save')
            ->assertHasFormErrors(['amazon_kinds.1']);
        $this->assertSame([SendingService::ACCOUNT], SendingService::kinds());

        // The ticks that are on offer save as usual.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->fillForm(['password' => 'titan-secret-pass', 'amazon_kinds' => [SendingService::SIGN_IN]])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Saved');
        $this->assertSame([SendingService::SIGN_IN], SendingService::kinds());
        $this->assertFalse(SendingService::usesAmazon(SendingService::NEWSLETTER));

        // A topic saved but not confirmed is still not listening.
        SiteSetting::set(AmazonNotices::TOPIC, self::TOPIC, AmazonNotices::GROUP);
        $this->assertFalse(SendingService::offers(SendingService::NEWSLETTER));

        // Once Amazon's subscription is confirmed, the tick can be used, and the page says what it does.
        $this->siteIsListening();
        $this->assertSame(SendingService::KINDS, SendingService::offered());
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertSee('Only to addresses a person has proved or pays with')
            ->assertSee('not held to the mailbox\'s daily limit', false)
            ->assertSee('still gets its newsletter from the mailbox, slowly')
            ->assertSee('The stop rule')
            ->assertDontSee('Cannot be ticked yet')
            ->fillForm(['amazon_kinds' => [SendingService::SIGN_IN, SendingService::NEWSLETTER]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([SendingService::SIGN_IN, SendingService::NEWSLETTER], SendingService::kinds());
        $this->assertTrue(SendingService::usesAmazon(SendingService::NEWSLETTER));
        $this->assertTrue(app(AmazonShare::class)->open());

        // Typing another topic means it is not confirmed any more: the same save drops the tick.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->fillForm(['amazon_notices_topic' => 'arn:aws:sns:eu-central-1:123456789012:another-topic'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormSet(['amazon_kinds' => [SendingService::SIGN_IN]])
            ->assertSee('Cannot be ticked yet');
        $this->assertSame([SendingService::SIGN_IN], SendingService::kinds());
        $this->assertFalse(SendingService::usesAmazon(SendingService::NEWSLETTER));

        // And the server's off switch wins over everything.
        $this->siteIsListening();
        config(['mail.amazon_newsletters' => false]);
        $this->assertFalse(SendingService::offers(SendingService::NEWSLETTER));
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertSee('newsletters through Amazon are switched off on this server');
    }

    public function test_the_reminder_to_someone_who_left_the_checkout_always_leaves_through_the_mailbox(): void
    {
        $this->amazonIsReady();
        SendingService::saveKinds([SendingService::ACCOUNT]);
        $member = User::factory()->create();
        $followUps = app(PurchaseFollowUps::class);
        $case = fn (string $kind): PurchaseFollowUp => PurchaseFollowUp::query()->create([
            'user_id' => $member->id, 'kind' => $kind, 'happened_at' => now(), 'email_status' => PurchaseFollowUp::WAITING,
        ]);

        // Not an email its reader asked for: the mailbox, though account emails are ticked for Amazon.
        $followUps->send($case(PurchaseFollowUp::KIND_CHECKOUT_LEFT), 'left@example.test');
        $this->assertDatabaseHas(EmailsSent::TABLE, ['kind' => EmailsSent::REMINDER, 'via' => 'mailbox']);
        $this->assertCount(0, $this->throughAmazon());
        $this->assertSame(['left@example.test'], $this->recipients($this->throughTheMailbox()->sole()));

        // A declined first payment is about the member's own payment: an account email, through Amazon.
        $this->forgetSent();
        $followUps->send($case(PurchaseFollowUp::KIND_PAYMENT_FAILED), 'declined@example.test');
        $this->assertSame(['declined@example.test'], $this->recipients($this->throughAmazon()->sole()));
        $this->assertCount(0, $this->throughTheMailbox());
    }

    public function test_with_nothing_ticked_every_email_leaves_as_before(): void
    {
        $this->amazonIsReady();

        $this->assertSame([], SendingService::kinds());
        foreach (SendingService::KINDS as $kind) {
            $this->assertFalse(SendingService::usesAmazon($kind));
        }

        $this->sendOneOfEach();

        $this->assertCount(0, $this->throughAmazon());
        $this->assertCount(6, $this->throughTheMailbox());
        // The sign-in emails still take their sender from the server's settings, as they did.
        $this->assertSame('server@elsewhere.example', $this->sender($this->throughTheMailbox()->first()));
    }

    public function test_a_ticked_kind_leaves_through_amazon_and_only_that_kind(): void
    {
        $this->amazonIsReady();

        // [ticked, the emails that must go through Amazon]
        $cases = [
            [SendingService::SIGN_IN, ['confirm', 'reset']],
            [SendingService::ACCOUNT, ['apology', 'billing-plain', 'billing-html']],
            [SendingService::NEWSLETTER, ['newsletter']],
        ];

        foreach ($cases as [$kind, $expected]) {
            $this->forgetSent();
            SendingService::saveKinds([$kind]);
            $this->assertSame([$kind], SendingService::kinds());

            $sent = $this->sendOneOfEach();

            $amazon = $this->throughAmazon();
            $this->assertCount(count($expected), $amazon, $kind);
            $this->assertCount(6 - count($expected), $this->throughTheMailbox(), $kind);
            $subjects = $amazon->map(fn (SentMessage $m): string => (string) $m->getOriginalMessage()->getSubject())->all();
            foreach ($expected as $which) {
                $this->assertContains($sent[$which], $subjects, $kind.': '.$which);
            }
            // Through Amazon the sender is always the mailbox's own, whatever the server's settings say.
            foreach ($amazon as $message) {
                $this->assertSame(TitanMailbox::ADDRESS, $this->sender($message), $kind);
                $this->assertSame('Listen', $message->getOriginalMessage()->getFrom()[0]->getName(), $kind);
            }
        }

        // The server's own sender is back in place for whatever the request does next.
        $this->assertSame('server@elsewhere.example', config('mail.from.address'));
        $this->assertSame('Server', config('mail.from.name'));
    }

    public function test_a_ticked_kind_without_amazons_details_goes_through_the_mailbox(): void
    {
        Log::spy();
        SendingService::saveKinds(SendingService::KINDS);

        $this->assertFalse(AmazonSes::ready());
        $this->assertFalse(SendingService::usesAmazon(SendingService::SIGN_IN));
        $this->sendOneOfEach();
        $this->assertCount(0, $this->throughAmazon());
        $this->assertCount(6, $this->throughTheMailbox());

        // Details saved under another app key can no longer be read: the same, and nothing breaks.
        $this->forgetSent();
        SiteSetting::set(AmazonSes::USERNAME, 'not-readable', AmazonSes::GROUP);
        SiteSetting::set(AmazonSes::PASSWORD, 'not-readable', AmazonSes::GROUP);
        $this->assertTrue(AmazonSes::unreadable());
        $this->assertFalse(AmazonSes::ready());
        $this->sendOneOfEach();
        $this->assertCount(0, $this->throughAmazon());
        $this->assertCount(6, $this->throughTheMailbox());

        // Said in the log once, not once for every email.
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'set to go through Amazon'))->once();
    }

    public function test_a_sign_in_email_goes_through_the_mailbox_when_amazon_does_not_take_it(): void
    {
        $this->amazonIsReady();
        SendingService::saveKinds([SendingService::SIGN_IN]);
        $this->amazonAnswers('Failed to authenticate on SMTP server with username "'.self::USERNAME.'" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 Authentication Credentials Invalid".".');

        $member = User::factory()->unverified()->create(['email' => 'newcomer@example.test']);
        $this->assertTrue(app(EmailVerificationMailer::class)->send($member, 'en'));

        $this->assertCount(1, $this->throughTheMailbox());
        $this->assertSame(['newcomer@example.test'], $this->recipients($this->throughTheMailbox()->first()));
        // Sent as it always was: under the server's own sender.
        $this->assertSame('server@elsewhere.example', $this->sender($this->throughTheMailbox()->first()));

        // And the admin page can say it happened, and why.
        $this->assertSame(1, SendingService::fallbacksToday());
        $this->assertSame(AmazonSes::AUTH, SendingService::lastFallback()['reason'] ?? null);
        // The Mailbox page says so above everything else.
        Livewire::actingAs(User::factory()->create(['is_admin' => true]))->test(NewsletterMailbox::class)
            ->assertSeeHtmlInOrder(['data-mailbox-alert="warning"', 'Today 1 sign-in email was sent by the mailbox because Amazon did not take it.']);
    }

    public function test_no_mailbox_fallback_when_amazon_refuses_the_address_itself(): void
    {
        $this->amazonIsReady();
        SendingService::saveKinds([SendingService::SIGN_IN]);
        $this->amazonAnswers('Expected response code "250/251/252" but got code "501", with message "501 Invalid RCPT TO address provided".');

        $member = User::factory()->unverified()->create(['email' => 'newcomer@example.test']);
        // The mailbox would only send the very email Amazon held back, and have it come back.
        $this->assertFalse(app(EmailVerificationMailer::class)->send($member, 'en'));
        $this->assertCount(0, $this->throughTheMailbox());
        $this->assertSame(0, SendingService::fallbacksToday());
    }

    public function test_an_account_email_does_not_fall_back_and_says_amazons_answer_in_plain_words(): void
    {
        $this->amazonIsReady();
        SendingService::saveKinds([SendingService::ACCOUNT]);
        $this->amazonAnswers('Expected response code "250" but got code "554", with message "554 Message rejected: Email address is not verified. The following identities failed the check in region EU-CENTRAL-1: copy@example.test".');

        try {
            app(ApologyEmail::class)->send(User::factory()->create(), 'copy@example.test');
            $this->fail('The email should not have been sent.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith(AmazonSes::MARK.'Amazon did not send this (554, address not verified).', $e->getMessage());
            $this->assertStringContainsString('test mode', $e->getMessage());
        }

        $this->assertCount(0, $this->throughTheMailbox());
        $this->assertSame(0, SendingService::fallbacksToday());
    }

    public function test_a_newsletter_batch_waits_when_amazon_fails_for_everyone_and_never_falls_back(): void
    {
        $this->amazonIsReady();
        SendingService::saveKinds([SendingService::NEWSLETTER]);
        $this->amazonAnswers('Expected response code "250" but got code "454", with message "454 Throttling failure: Maximum sending rate exceeded.".');
        $rows = $this->queueTwo(AmazonShare::AMAZON);

        $this->assertSame(0, app(NewsletterSender::class)->drainAmazon());

        // Nothing burned as failed: both wait for Amazon, and the page says why in plain words.
        $this->assertSame(2, NewsletterDelivery::query()->whereKey($rows)->where('status', NewsletterDelivery::STATUS_QUEUED)->where('via', AmazonShare::AMAZON)->count());
        $this->assertStringStartsWith(AmazonSes::MARK.'Amazon says email is being sent too fast (454).', (string) app(AmazonShare::class)->holdReason());
        // It is Amazon's share that waits: the mailbox's own sending is not paused, and it does not take these.
        $this->assertNull(app(NewsletterPace::class)->holdReason());
        $this->assertSame(0, app(NewsletterSender::class)->drain(3, true));
        $this->assertSame(2, NewsletterDelivery::query()->whereKey($rows)->where('status', NewsletterDelivery::STATUS_QUEUED)->count());
        $this->assertCount(0, $this->throughTheMailbox());
    }

    public function test_an_answer_about_one_newsletter_email_fails_that_row_and_the_batch_goes_on(): void
    {
        $this->amazonIsReady();
        SendingService::saveKinds([SendingService::NEWSLETTER]);
        // "421" and "452" in an answer the site does not recognise must not read as the mailbox's rate limits.
        $this->amazonAnswers('554 Transaction failed: odd thing 421 452 about this one message');
        $rows = $this->queueTwo(AmazonShare::AMAZON);

        app(NewsletterSender::class)->drainAmazon();

        $this->assertSame(2, NewsletterDelivery::query()->whereKey($rows)->where('status', NewsletterDelivery::STATUS_FAILED)->count());
        $this->assertNull(app(NewsletterPace::class)->holdReason());
        $this->assertNull(app(AmazonShare::class)->holdReason());
        $this->assertStringStartsWith(AmazonSes::MARK.'Amazon answered: ', (string) NewsletterDelivery::query()->whereKey($rows)->value('error'));
        $this->assertCount(0, $this->throughTheMailbox());
    }

    public function test_the_never_email_list_still_stops_mail_on_amazons_path(): void
    {
        $this->amazonIsReady();
        SendingService::saveKinds(SendingService::KINDS);
        NeverEmail::save("stranger@example.test\n@blocked.example.test");

        // Whatever sends it, and whatever it is: the listener sits before every mailer.
        AmazonSes::mailer()->raw('Hello', fn ($message) => $message->to('stranger@example.test')->subject('Direct'));
        app(ApologyEmail::class)->send(User::factory()->create(), 'anyone@blocked.example.test');
        app(BillingLifecycleMail::class)->send(User::factory()->create(['email' => 'stranger@example.test']), 'Billing', 'Body');

        $this->assertCount(0, $this->throughAmazon());
        $this->assertCount(0, $this->throughTheMailbox());

        // Someone not on the list still gets theirs, through Amazon.
        app(ApologyEmail::class)->send(User::factory()->create(), 'friend@example.test');
        $this->assertCount(1, $this->throughAmazon());
    }

    public function test_the_mailers_a_live_server_builds(): void
    {
        // Looked at, never sent: nothing here opens a connection.
        config(['mail.send_as_live_in_tests' => true]);
        $this->assertFalse(SendingService::inMemory());

        // The mailbox, as every sender set it up before: it refuses to go on without its password.
        try {
            SendingService::for(SendingService::ACCOUNT);
            $this->fail('The mailbox has no password yet.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('The Titan mailbox password', $e->getMessage());
        }

        TitanMailbox::storePassword('mailbox-pass');
        foreach ([SendingService::ACCOUNT, SendingService::NEWSLETTER] as $kind) {
            $via = SendingService::for($kind);
            $this->assertFalse($via->amazon);
            $this->assertTrue($via->pinsFrom);
            $this->assertSame(TitanMailbox::ADDRESS, $via->fromAddress);
            $this->assertSame('Listen', $via->fromName);
            $this->assertSmtp($via->mailer()->getSymfonyTransport(), TitanMailbox::HOST, 465, TitanMailbox::ADDRESS, 'mailbox-pass');
        }
        // The mailbox set itself up as the site's sender too, as before.
        $this->assertSame(TitanMailbox::ADDRESS, config('mail.from.address'));

        // Amazon, for a ticked kind only, and without needing the mailbox's password.
        $this->amazonIsReady('eu-west-1');
        SendingService::saveKinds([SendingService::NEWSLETTER]);
        $this->assertFalse(SendingService::for(SendingService::ACCOUNT)->amazon);

        $via = SendingService::for(SendingService::NEWSLETTER);
        $this->assertTrue($via->amazon);
        $this->assertTrue($via->pinsFrom);
        $this->assertSame(TitanMailbox::ADDRESS, $via->fromAddress);
        $this->assertSmtp($via->mailer()->getSymfonyTransport(), 'email-smtp.eu-west-1.amazonaws.com', 465, self::USERNAME, self::PASSWORD);
        $this->assertSame(['address' => TitanMailbox::ADDRESS, 'name' => 'Listen'], AmazonSes::config()['from']);

        // A new connection for each email, as the mailbox has always had, and the new details as soon as they change.
        $this->assertNotSame($via->mailer(), SendingService::for(SendingService::NEWSLETTER)->mailer());
        AmazonSes::store('eu-central-1');
        $this->assertSmtp(SendingService::for(SendingService::NEWSLETTER)->mailer()->getSymfonyTransport(), 'email-smtp.eu-central-1.amazonaws.com', 465, self::USERNAME, self::PASSWORD);
    }

    public function test_amazons_host_is_only_ever_built_from_a_known_region(): void
    {
        $this->assertSame('email-smtp.eu-central-1.amazonaws.com', AmazonSes::host());
        $this->assertSame('email-smtp.us-east-1.amazonaws.com', AmazonSes::host('us-east-1'));
        // Not on the list: the saved region, never the typed text.
        $this->assertSame('email-smtp.eu-central-1.amazonaws.com', AmazonSes::host('evil.example.com/x'));

        AmazonSes::store('evil.example.com/x', self::USERNAME, self::PASSWORD);
        $this->assertSame(AmazonSes::DEFAULT_REGION, AmazonSes::region());
    }

    public function test_amazons_answers_are_said_in_plain_words_and_never_name_the_username(): void
    {
        $this->amazonIsReady();

        $answers = [
            AmazonSes::AUTH => 'Failed to authenticate on SMTP server with username "'.self::USERNAME.'" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 Authentication Credentials Invalid".".',
            AmazonSes::TRY_LATER => 'Failed to authenticate on SMTP server with username "'.self::USERNAME.'": got code "454", with message "454 Temporary authentication failure".',
            AmazonSes::NOT_ALLOWED => 'Expected response code "250" but got code "554", with message "554 Access denied: User is not authorized to perform ses:SendRawEmail".',
            AmazonSes::NOT_CONFIRMED => '554 Message rejected: Email address is not verified. The following identities failed the check in region EU-CENTRAL-1: user535@example.test',
            AmazonSes::TOO_FAST => '454 Throttling failure: Maximum sending rate exceeded.',
            AmazonSes::DAILY_LIMIT => '454 Throttling failure: Daily message quota exceeded.',
            AmazonSes::PAUSED => '554 Message rejected: Sending paused for this account.',
            AmazonSes::CONNECT => 'Connection could not be established with host "ssl://email-smtp.eu-central-1.amazonaws.com:465": stream_socket_client(): Unable to connect',
            AmazonSes::RECIPIENT => 'Email "not an address" does not comply with addr-spec of RFC 2822.',
            AmazonSes::OTHER => 'Something new from '.self::USERNAME.' that nobody has seen 421 452 before',
        ];

        $pace = app(NewsletterPace::class);
        foreach ($answers as $category => $raw) {
            $this->assertSame($category, AmazonSes::category($raw), $category);

            $said = AmazonSes::explain($raw);
            $this->assertStringStartsWith(AmazonSes::MARK, $said);
            $this->assertStringNotContainsString(self::USERNAME, $said, $category);
            $this->assertStringNotContainsString(self::PASSWORD, $said, $category);
            // Known again later from its own words, and said only once.
            $this->assertSame($category, AmazonSes::category($said), $category);
            $this->assertSame($said, AmazonSes::explain($said));
            // The mailbox's explanation leaves Amazon's answer alone (it would turn any "535" into its own advice).
            $this->assertSame($said, TitanMailbox::explainFailure($said));

            $waits = ! in_array($category, [AmazonSes::RECIPIENT, AmazonSes::OTHER], true);
            $this->assertSame($waits, $pace->isMailboxFailure($said), $category);
        }

        $this->travelTo(now()->startOfDay()->addHours(10));
        $this->assertTrue($pace->holdUntilFor(AmazonSes::explain($answers[AmazonSes::AUTH]))->equalTo(now()->addHours(12)));
        $this->assertTrue($pace->holdUntilFor(AmazonSes::explain($answers[AmazonSes::DAILY_LIMIT]))->equalTo(now()->addDay()->startOfDay()));
        $this->assertTrue($pace->holdUntilFor(AmazonSes::explain($answers[AmazonSes::TOO_FAST]))->equalTo(now()->addHour()));

        // The mailbox's own failures are read as they always were.
        $this->assertTrue($pace->isMailboxFailure('421 4.7.1 rate limit exceeded'));
        $this->assertStringContainsString('Titan refused SMTP login', TitanMailbox::explainFailure('535 Authentication failed'));
    }

    public function test_the_owner_sets_it_on_the_mailbox_page_and_the_password_is_never_shown_again(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();

        // One page: the mailbox first, Amazon below it, and nothing ticked to begin with.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->assertFormSet(['username' => TitanMailbox::ADDRESS, 'amazon_kinds' => [], 'amazon_region' => 'eu-central-1', 'amazon_username' => '', 'amazon_password' => ''])
            ->assertSeeInOrder(['1. The help@ mailbox (Titan)', '2. Amazon sending service', 'What goes through Amazon'])
            ->assertSee('With nothing ticked, every email is sent by the mailbox in part 1, as always.')
            ->assertSee('Not ready: the username and the password are not saved yet.')
            ->assertSee('Nothing is ticked: every email is sent by the mailbox.')
            ->fillForm([
                'password' => 'titan-secret-pass',
                'amazon_kinds' => [SendingService::SIGN_IN],
                'amazon_region' => 'eu-west-1',
                'amazon_username' => ' '.self::USERNAME.' ',
                'amazon_password' => self::PASSWORD,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Saved')
            // Both password fields are empty again; nothing of either comes back to the browser.
            ->assertFormSet(['password' => '', 'amazon_kinds' => [SendingService::SIGN_IN], 'amazon_region' => 'eu-west-1', 'amazon_username' => self::USERNAME, 'amazon_password' => ''])
            ->assertDontSee(self::PASSWORD)
            ->assertDontSee('titan-secret-pass')
            ->assertSee('Ready: a username and a password are saved for Europe (Ireland).');

        // The mailbox's own settings are saved as they always were.
        $this->assertSame('titan-secret-pass', TitanMailbox::password());
        $this->assertSame(TitanMailbox::ADDRESS, TitanMailbox::username());

        $this->assertSame([SendingService::SIGN_IN], SendingService::kinds());
        $this->assertTrue(AmazonSes::ready());
        $this->assertTrue(SendingService::usesAmazon(SendingService::SIGN_IN));
        $this->assertFalse(SendingService::usesAmazon(SendingService::NEWSLETTER));

        // Kept encrypted, both of them.
        foreach ([AmazonSes::USERNAME => self::USERNAME, AmazonSes::PASSWORD => self::PASSWORD] as $key => $plain) {
            $stored = (string) SiteSetting::query()->where('key', $key)->value('value');
            $this->assertStringNotContainsString($plain, $stored);
            $this->assertSame($plain, Crypt::decryptString($stored));
        }

        // Saved again with both passwords left empty: the saved ones are kept, and the ticks change.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->fillForm(['amazon_kinds' => [SendingService::SIGN_IN, SendingService::ACCOUNT]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue(AmazonSes::ready());
        $this->assertSame('titan-secret-pass', TitanMailbox::password());
        $this->assertSame([SendingService::SIGN_IN, SendingService::ACCOUNT], SendingService::kinds());

        // Unticked again: back to the mailbox for everything, with Amazon's details kept for later.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->fillForm(['amazon_kinds' => []])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([], SendingService::kinds());
        $this->assertFalse(SendingService::usesAmazon(SendingService::SIGN_IN));
        $this->assertTrue(AmazonSes::ready());

        $this->actingAs($admin)->get(NewsletterMailbox::getUrl())->assertOk()
            ->assertSee('What goes through Amazon')->assertSee('Enable Titan on other apps')
            // Both password boxes are in folded parts: a browser is told not to fill either in.
            ->assertSeeInOrder(['autocomplete="new-password"', 'autocomplete="new-password"'], false)
            ->assertDontSee(self::PASSWORD)->assertDontSee('titan-secret-pass');
        $this->actingAs($member)->get(NewsletterMailbox::getUrl())->assertForbidden();
    }

    public function test_the_amazon_test_on_the_page_goes_through_amazon_and_says_what_amazon_answered(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        // Nothing typed yet: it says so and sends nothing.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->callAction('sendAmazonTest', data: ['email' => 'owner@example.test'])
            ->assertNotified('The Amazon test was not sent');
        $this->assertCount(0, $this->throughAmazon());

        // Typed, not yet saved: the test saves Amazon's details (never the ticks), then goes through
        // Amazon whatever is ticked, under the mailbox's own sender.
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->fillForm([
                'amazon_kinds' => [SendingService::NEWSLETTER],
                'amazon_username' => self::USERNAME,
                'amazon_password' => self::PASSWORD,
            ])
            ->callAction('sendAmazonTest', data: ['email' => 'Owner@Example.test'])
            ->assertNotified('Amazon took the test')
            ->assertFormSet(['amazon_password' => ''])
            ->assertDontSee(self::PASSWORD);
        $this->assertTrue(AmazonSes::ready());
        $this->assertSame([], SendingService::kinds());
        $this->assertCount(1, $this->throughAmazon());
        $this->assertSame(['owner@example.test'], $this->recipients($this->throughAmazon()->first()));
        $this->assertSame(TitanMailbox::ADDRESS, $this->sender($this->throughAmazon()->first()));
        $this->assertCount(0, $this->throughTheMailbox());

        // An address on the never-email list gets no test either.
        NeverEmail::save('stranger@example.test');
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->callAction('sendAmazonTest', data: ['email' => 'stranger@example.test'])
            ->assertNotified('The Amazon test was not sent');
        $this->assertCount(1, $this->throughAmazon());

        // Amazon says no: its answer, in plain words, and never the sending username or password.
        $this->amazonAnswers('Failed to authenticate on SMTP server with username "'.self::USERNAME.'": "535 Authentication Credentials Invalid".');
        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->callAction('sendAmazonTest', data: ['email' => 'owner@example.test'])
            ->assertNotified('The Amazon test was not sent')
            ->assertDontSee(self::PASSWORD);
    }

    public function test_the_two_billing_senders_get_amazons_answer_in_plain_words(): void
    {
        // They write a failure in the log as it comes, and the mail library's own text names the username.
        $this->amazonIsReady();
        SendingService::saveKinds([SendingService::ACCOUNT]);
        $this->amazonAnswers('Failed to authenticate on SMTP server with username "'.self::USERNAME.'": "535 Authentication Credentials Invalid".');
        Log::spy();

        $member = User::factory()->create();
        $this->assertFalse(app(BillingLifecycleMail::class)->send($member, 'Billing plain', 'Hello'));
        (new ReflectionMethod(StripeWebhookEmailService::class, 'sendMail'))
            ->invoke(app(StripeWebhookEmailService::class), $member, 'Billing html', '<p>Hello</p>');

        Log::shouldHaveReceived('warning')->twice()->withArgs(function (string $message, array $context = []): bool {
            $error = (string) ($context['error'] ?? '');

            return str_starts_with($error, AmazonSes::MARK.'Amazon refused the sending username or password') && ! str_contains($error, self::USERNAME);
        });
        $this->assertCount(0, $this->throughTheMailbox());
    }

    // ---- helpers ----

    private function amazonIsReady(string $region = 'eu-central-1'): void
    {
        AmazonSes::store($region, self::USERNAME, self::PASSWORD);
    }

    /** From now on Amazon's mailer answers every email with this failure. */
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

    /**
     * One of each email the site sends by itself: two sign-in emails, three account emails
     * (one that prepares the mailbox itself, two that use the default mailer) and a newsletter.
     *
     * @return array<string, string> each one's subject
     */
    private function sendOneOfEach(): array
    {
        $newcomer = User::factory()->unverified()->create();
        $this->assertTrue(app(EmailVerificationMailer::class)->send($newcomer, 'en'));
        $this->assertTrue(app(PasswordResetMailer::class)->send($newcomer, 'https://listen.test/en/reset-password/token', 'en'));

        $member = User::factory()->create();
        app(ApologyEmail::class)->send($member, 'copy@example.test');
        $this->assertTrue(app(BillingLifecycleMail::class)->send($member, 'Billing plain', 'Hello'));
        (new ReflectionMethod(StripeWebhookEmailService::class, 'sendMail'))
            ->invoke(app(StripeWebhookEmailService::class), $member, 'Billing html', '<p>Hello</p>');

        $newsletter = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'language' => Newsletter::LANGUAGE_EN,
            'subject_en' => 'Newsletter example',
            'body_en' => 'Hello',
        ]));
        // A member whose address is confirmed: an example leaves the way that address's newsletter would.
        User::query()->where('email', 'reader@example.test')->first() ?? User::factory()->create(['email' => 'reader@example.test']);
        app(NewsletterSender::class)->sendExample($newsletter, 'reader@example.test', Newsletter::LANGUAGE_EN);

        $everything = $this->throughAmazon()->merge($this->throughTheMailbox());
        $this->assertCount(6, $everything);

        return [
            'confirm' => (string) __('ui.verify_email.mail_subject', [], 'en'),
            'reset' => (string) __('ui.reset_password.mail_subject', [], 'en'),
            'apology' => (string) $everything
                ->first(fn (SentMessage $m): bool => in_array('copy@example.test', $this->recipients($m), true))
                ?->getOriginalMessage()->getSubject(),
            'billing-plain' => 'Billing plain',
            'billing-html' => 'Billing html',
            'newsletter' => 'Newsletter example',
        ];
    }

    /** @return list<int> the two rows' ids */
    private function queueTwo(string $via = AmazonShare::MAILBOX): array
    {
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        $ids = [];
        foreach (['first@example.test', 'second@example.test'] as $email) {
            $ids[] = NewsletterDelivery::query()->create([
                'newsletter_id' => $newsletter->id,
                'user_id' => User::factory()->create(['email' => $email])->id,
                'email' => $email,
                'locale' => 'en',
                'is_test' => false,
                'status' => NewsletterDelivery::STATUS_QUEUED,
                'via' => $via,
            ])->id;
        }

        return $ids;
    }

    /** As after Amazon confirmed its subscription to the notices topic (or, with false, before any topic was saved). */
    private function siteIsListening(bool $listening = true): void
    {
        SiteSetting::set(AmazonNotices::TOPIC, $listening ? self::TOPIC : '', AmazonNotices::GROUP);
        SiteSetting::set(AmazonNotices::CONFIRMED_TOPIC, $listening ? self::TOPIC : '', AmazonNotices::GROUP);
        SiteSetting::set(AmazonNotices::CONFIRMED_AT, $listening ? now()->subDay()->toIso8601String() : '', AmazonNotices::GROUP);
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

    private function sender(SentMessage $message): string
    {
        return $message->getOriginalMessage()->getFrom()[0]->getAddress();
    }

    /** @return list<string> */
    private function recipients(SentMessage $message): array
    {
        return array_map(fn ($address): string => $address->getAddress(), $message->getOriginalMessage()->getTo());
    }

    private function assertSmtp(mixed $transport, string $host, int $port, string $username, string $password): void
    {
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertSame($host, $transport->getStream()->getHost());
        $this->assertSame($port, $transport->getStream()->getPort());
        $this->assertTrue($transport->getStream()->isTLS());
        $this->assertSame($username, $transport->getUsername());
        $this->assertSame($password, $transport->getPassword());
    }
}
