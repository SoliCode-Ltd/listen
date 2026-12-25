<?php

namespace Tests\Feature;

use App\Filament\Pages\NeverEmailList;
use App\Filament\Pages\NewsletterMailbox;
use App\Models\EmailNotice;
use App\Models\NeverEmailEntry;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Newsletter\AmazonShare;
use App\Services\Newsletter\NewsletterAudience;
use App\Support\Mail\AmazonNotices;
use App\Support\Mail\AutomaticNeverEmail;
use App\Support\Mail\NeverEmail;
use App\Support\Mail\SendingService;
use App\Support\Mail\SnsMessage;
use App\Support\TitanMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Amazon tells the site when an email it sent came back or was reported as spam, by posting a
 * signed notice to /api/email/notices. The site checks the signature and the topic before it
 * believes anything, then stops writing to the address: every recipient of an email that came back
 * for good, and every reader who reported one as spam. An email that came back for now (a full
 * inbox) is counted and holds nobody.
 *
 * Nothing here reaches Amazon: the signing certificate and the confirmation address are answered
 * by Http::fake, and the notices are signed with a key made for the test. The topic carries the
 * account number Amazon's own documentation uses in its examples.
 */
class EmailNoticesTest extends TestCase
{
    use RefreshDatabase;

    private const TOPIC = 'arn:aws:sns:eu-central-1:123456789012:listen-email-notices';

    private const HOST = 'https://sns.eu-central-1.amazonaws.com';

    private const CERTIFICATE_URL = self::HOST.'/SimpleNotificationService-0123456789abcdef0123456789abcdef.pem';

    private const SUBSCRIBE_URL = self::HOST.'/?Action=ConfirmSubscription&TopicArn=arn:aws:sns:eu-central-1:123456789012:listen-email-notices&Token=2336412f37fb687f5d51e6e241d09c805a5a57b30d712f794cc5f6a988666d92';

    /** @var array{key: \OpenSSLAsymmetricKey, certificate: string}|null made once: a key takes a moment */
    private static ?array $signer = null;

    private int $messages = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach Amazon, or anywhere else.
        Http::preventStrayRequests();
        Http::fake([
            self::CERTIFICATE_URL => Http::response(self::signer()['certificate']),
            self::HOST.'/?Action=ConfirmSubscription*' => Http::response('<ConfirmSubscriptionResponse/>'),
        ]);
    }

    public function test_with_no_topic_saved_everything_is_refused_and_nothing_is_fetched(): void
    {
        $this->deliver($this->bounce(['gone@example.test']))->assertStatus(403);
        $this->deliver($this->subscription())->assertStatus(403);

        Http::assertNothingSent();
        $this->assertSame(0, NeverEmailEntry::query()->count());
        $this->assertSame(0, EmailNotice::query()->count());
        $this->assertFalse(AmazonNotices::listening());
    }

    public function test_a_notice_from_another_topic_is_refused_before_its_certificate_is_fetched(): void
    {
        $this->topicIsSaved();

        $other = 'arn:aws:sns:eu-central-1:999999999999:someone-elses-topic';
        $this->deliver($this->bounce(['gone@example.test'], topic: $other))->assertStatus(403);
        $this->deliver($this->subscription(topic: $other))->assertStatus(403);

        Http::assertNothingSent();
        $this->assertSame(0, NeverEmailEntry::query()->count());
        $this->assertFalse(AmazonNotices::listening());
    }

    public function test_a_good_signature_is_taken_in_both_of_amazons_versions(): void
    {
        $this->topicIsSaved();

        // Version 1 is SHA1 with RSA (a topic's default), version 2 is SHA256 with RSA.
        $this->deliver($this->bounce(['first@example.test'], version: '1'))->assertOk();
        $this->deliver($this->bounce(['second@example.test'], version: '2'))->assertOk();
        // A notification may carry a Subject, which is then part of what was signed.
        $this->deliver($this->bounce(['third@example.test'], subject: 'Amazon SES Email Event Notification'))->assertOk();

        $this->assertSame(['first@example.test', 'second@example.test', 'third@example.test'], $this->held());
        // The certificate was fetched once and kept.
        Http::assertSentCount(1);
    }

    public function test_a_bad_signature_is_refused(): void
    {
        $this->topicIsSaved();

        // Signed, then changed on the way: the address is not the one Amazon signed.
        $changed = $this->bounce(['gone@example.test']);
        $changed['Message'] = str_replace('gone@example.test', 'victim@example.test', $changed['Message']);
        $this->deliver($changed)->assertStatus(403);

        // Signed with someone else's key.
        $forged = $this->bounce(['victim@example.test'], key: $this->anotherKey());
        $this->deliver($forged)->assertStatus(403);

        // Version 1's signature offered as version 2, a version that does not exist, and no signature.
        $this->deliver(array_merge($this->bounce(['victim@example.test'], version: '1'), ['SignatureVersion' => '2']))->assertStatus(403);
        $this->deliver(array_merge($this->bounce(['victim@example.test']), ['SignatureVersion' => '3']))->assertStatus(403);
        $this->deliver(array_merge($this->bounce(['victim@example.test']), ['Signature' => '']))->assertStatus(400);

        // A subject slipped in after signing.
        $this->deliver(array_merge($this->bounce(['victim@example.test']), ['Subject' => 'Added later']))->assertStatus(403);

        // Not a notice at all.
        $this->deliver('{"hello":"world"}')->assertStatus(400);
        $this->deliver('not json')->assertStatus(400);
        $this->deliver(array_merge($this->bounce(['victim@example.test']), ['Message' => ['a list']]))->assertStatus(400);

        $this->assertSame([], $this->held());
        $this->assertSame(0, EmailNotice::query()->count());
    }

    public function test_the_signing_certificate_is_only_fetched_from_amazons_own_address(): void
    {
        $this->topicIsSaved();

        foreach ([
            'http://sns.eu-central-1.amazonaws.com/cert.pem',                  // not https
            'https://sns.eu-central-1.amazonaws.com.evil.example/cert.pem',    // another host
            'https://evil.example/sns.eu-central-1.amazonaws.com/cert.pem',
            'https://sns.us-east-1.amazonaws.com/cert.pem',                    // another region than the topic's
            'https://sns.eu-central-1.amazonaws.com:8443/cert.pem',            // a port
            'https://user@sns.eu-central-1.amazonaws.com/cert.pem',            // a sign-in
            'https://sns.eu-central-1.amazonaws.com/cert.pem?x=1',             // something after the file
            'https://sns.eu-central-1.amazonaws.com/cert.txt',                 // not a .pem file
            'https://sns.eu-central-1.amazonaws.com/a/../cert.pem',
        ] as $address) {
            $this->assertFalse(SnsMessage::trusted($address, 'eu-central-1', true), $address);
            $this->deliver($this->bounce(['gone@example.test'], certificateUrl: $address))->assertStatus(403);
        }
        $this->assertTrue(SnsMessage::trusted(self::CERTIFICATE_URL, 'eu-central-1', true));

        Http::assertNothingSent();
        $this->assertSame([], $this->held());
    }

    public function test_a_subscription_is_confirmed_only_for_the_owners_topic_and_on_amazons_address(): void
    {
        $this->topicIsSaved();
        $this->assertFalse(AmazonNotices::listening());

        // The address to fetch is on another host: refused, although Amazon's signature is good.
        $this->deliver($this->subscription(subscribeUrl: 'https://evil.example/?Action=ConfirmSubscription'))->assertStatus(403);
        $this->assertFalse(AmazonNotices::listening());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'evil.example'));

        // The owner's topic, Amazon's address: fetched, and the site is listening from then on.
        $this->deliver($this->subscription(timestamp: '2026-12-24T10:00:00.000Z'))->assertOk();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::SUBSCRIBE_URL && $request->method() === 'GET');
        $this->assertTrue(AmazonNotices::listening());
        $this->assertSame('2026-12-24 10:00', AmazonNotices::confirmedAt()?->utc()->format('Y-m-d H:i'));

        // Another topic typed later has to be confirmed again.
        AmazonNotices::saveTopic('arn:aws:sns:eu-central-1:123456789012:another-topic');
        $this->assertFalse(AmazonNotices::listening());
    }

    public function test_a_confirmation_amazon_does_not_take_leaves_the_site_not_listening(): void
    {
        $this->topicIsSaved();
        $expired = self::HOST.'/?Token=expired&Action=ConfirmSubscription';
        Http::fake([self::HOST.'/?Token=expired*' => Http::response('expired', 400)]);

        // 5xx: Amazon delivers the request again later.
        $this->deliver($this->subscription(subscribeUrl: $expired))->assertStatus(502);

        $this->assertFalse(AmazonNotices::listening());
    }

    public function test_when_amazon_says_the_subscription_was_removed_the_site_stops_listening(): void
    {
        $this->topicIsSaved();
        $this->deliver($this->subscription(timestamp: '2026-12-24T10:00:00.000Z'))->assertOk();
        $this->assertTrue(AmazonNotices::listening());
        $fetched = Http::recorded()->count();

        $this->deliver($this->subscription(type: SnsMessage::UNSUBSCRIBE, timestamp: '2026-12-24T11:00:00.000Z'))->assertOk();

        $this->assertFalse(AmazonNotices::listening());
        // The address in that message would subscribe again: it is never fetched.
        $this->assertSame($fetched, Http::recorded()->count());
        // A newsletter tick saved while listening counts for nothing now.
        $this->assertFalse(SendingService::offers(SendingService::NEWSLETTER));

        // An older request to subscribe, delivered late, changes nothing.
        $this->deliver($this->subscription(timestamp: '2026-12-24T10:30:00.000Z'))->assertOk();
        $this->assertFalse(AmazonNotices::listening());
        $this->assertSame($fetched, Http::recorded()->count());

        // Subscribed again later: listening again.
        $this->deliver($this->subscription(timestamp: '2026-12-24T12:00:00.000Z'))->assertOk();
        $this->assertTrue(AmazonNotices::listening());
    }

    public function test_an_email_that_came_back_for_good_and_a_spam_report_hold_their_addresses(): void
    {
        $this->topicIsSaved();

        $this->deliver($this->bounce(['Gone@Example.test', 'also-gone@example.test']))->assertOk();
        $this->deliver($this->complaint(['reporter@example.test']))->assertOk();

        $this->assertSame(['also-gone@example.test', 'gone@example.test', 'reporter@example.test'], $this->held());
        $this->assertSame(NeverEmailEntry::BOUNCE, NeverEmailEntry::query()->where('email', 'gone@example.test')->value('kind'));
        $this->assertSame('General 5.1.1', NeverEmailEntry::query()->where('email', 'gone@example.test')->value('detail'));
        $this->assertSame(NeverEmailEntry::COMPLAINT, NeverEmailEntry::query()->where('email', 'reporter@example.test')->value('kind'));

        foreach (['gone@example.test', 'GONE@example.test', 'also-gone@example.test', 'reporter@example.test'] as $address) {
            $this->assertTrue(NeverEmail::holds($address), $address);
        }
        $this->assertFalse(NeverEmail::holds('someone-else@example.test'));

        $this->assertSame(['permanent' => 1, 'complaints' => 1, 'temporary' => 0, 'other' => 0], AmazonNotices::counts());
    }

    public function test_an_email_that_came_back_for_now_is_counted_and_holds_nobody(): void
    {
        $this->topicIsSaved();

        // A full inbox, an automatic reply, a bounce Amazon could not sort, a delivery, a reader
        // saying "not spam", Amazon's own test message.
        $this->deliver($this->bounce(['full@example.test'], type: 'Transient', subType: 'MailboxFull'))->assertOk();
        $this->deliver($this->bounce(['away@example.test'], type: 'Transient', subType: 'AutoReply'))->assertOk();
        $this->deliver($this->bounce(['unknown@example.test'], type: 'Undetermined', subType: 'Undetermined'))->assertOk();
        $this->deliver($this->notification(['notificationType' => 'Delivery', 'delivery' => ['recipients' => ['fine@example.test']]]))->assertOk();
        $this->deliver($this->complaint(['friend@example.test'], feedback: 'not-spam'))->assertOk();
        $this->deliver($this->notification('Successfully validated SNS topic for Amazon SES event publishing.'))->assertOk();

        $this->assertSame([], $this->held());
        foreach (['full@example.test', 'away@example.test', 'unknown@example.test', 'fine@example.test', 'friend@example.test'] as $address) {
            $this->assertFalse(NeverEmail::holds($address), $address);
        }
        $this->assertSame(['permanent' => 0, 'complaints' => 0, 'temporary' => 3, 'other' => 3], AmazonNotices::counts());
    }

    public function test_the_same_notice_delivered_twice_is_taken_once(): void
    {
        $this->topicIsSaved();
        $notice = $this->bounce(['gone@example.test']);

        $this->deliver($notice)->assertOk();
        $this->deliver($notice)->assertOk();

        $this->assertSame(1, NeverEmailEntry::query()->count());
        $this->assertSame(1, (int) NeverEmailEntry::query()->value('times'));
        $this->assertSame(1, EmailNotice::query()->count());
        $this->assertSame(1, AmazonNotices::counts()['permanent']);

        // Another notice about the same address is one more line, and still one address.
        $this->deliver($this->bounce(['gone@example.test']))->assertOk();
        $this->assertSame(1, NeverEmailEntry::query()->count());
        $this->assertSame(2, (int) NeverEmailEntry::query()->value('times'));
        $this->assertSame(2, AmazonNotices::counts()['permanent']);
    }

    public function test_the_sites_own_mailbox_and_what_is_not_an_address_are_never_held(): void
    {
        $this->topicIsSaved();

        $this->deliver($this->bounce([TitanMailbox::ADDRESS, 'not an address', '', 'Someone <named@example.test>']))->assertOk();

        $this->assertSame(['named@example.test'], $this->held());
        $this->assertFalse(NeverEmail::holds(TitanMailbox::ADDRESS));
    }

    public function test_a_held_address_gets_no_newsletter_and_cannot_sign_up(): void
    {
        $this->topicIsSaved();
        User::factory()->create(['email' => 'gone@example.test']);
        User::factory()->create(['email' => 'Reporter@Example.test']);
        User::factory()->create(['email' => 'member@example.test']);

        $this->deliver($this->bounce(['gone@example.test']))->assertOk();
        $this->deliver($this->complaint(['reporter@example.test']))->assertOk();

        // Whatever the newsletter's own choices, and in a list typed by hand.
        $this->assertSame(['member@example.test'], $this->audience(['audience' => Newsletter::AUDIENCE_ALL, 'exclude_unsubscribed' => false]));
        $this->assertSame(['company@example.test'], $this->audience([
            'audience' => Newsletter::AUDIENCE_CUSTOM,
            'custom_emails' => "company@example.test\ngone@example.test\nreporter@example.test",
        ]));

        // Left out by the database, not by a list read into memory.
        $sql = strtolower((string) (new \ReflectionMethod(NewsletterAudience::class, 'userQuery'))
            ->invoke(app(NewsletterAudience::class), new Newsletter(Newsletter::defaultAttributes()))->toSql());
        $this->assertStringContainsString('not exists (select 1 from "never_email_entries"', $sql);

        // Nobody can sign up with an address that takes no mail.
        $this->deliver($this->bounce(['typo@example.test']))->assertOk();
        app()->setLocale('en');
        $this->postLocalizedRoute('register.submit', [
            'name' => 'Someone', 'email' => 'Typo@example.test', 'password' => 'password123',
        ])->assertSessionHasErrors('email');
        $this->assertSame(0, User::query()->where('email', 'typo@example.test')->count());
    }

    public function test_the_owner_can_let_an_address_be_emailed_again_and_it_is_held_again_if_it_comes_back(): void
    {
        $this->topicIsSaved();
        User::factory()->create(['email' => 'back@example.test']);
        $this->deliver($this->bounce(['back@example.test']))->assertOk();
        $this->assertTrue(NeverEmail::holds('back@example.test'));

        $this->assertTrue(AutomaticNeverEmail::allowAgain((int) NeverEmailEntry::query()->value('id')));

        $this->assertFalse(NeverEmail::holds('back@example.test'));
        $this->assertSame(['back@example.test'], $this->audience(['audience' => Newsletter::AUDIENCE_ALL]));
        $this->assertSame(0, AutomaticNeverEmail::count());
        $this->assertSame(1, AutomaticNeverEmail::allowedCount());

        // It came back once more: held again.
        $this->deliver($this->bounce(['back@example.test']))->assertOk();
        $this->assertTrue(NeverEmail::holds('back@example.test'));
        $this->assertSame([], $this->audience(['audience' => Newsletter::AUDIENCE_ALL]));
    }

    public function test_returned_newsletter_emails_are_marked_and_past_the_line_they_hold_newsletters_through_amazon(): void
    {
        $this->topicIsSaved();
        $share = app(AmazonShare::class);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());
        $row = fn (string $email, string $via, $sentAt) => NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id, 'email' => $email, 'locale' => 'en', 'is_test' => false,
            'status' => NewsletterDelivery::STATUS_SENT, 'sent_at' => $sentAt, 'via' => $via,
        ]);
        for ($i = 1; $i <= 30; $i++) {
            $row('reader-'.$i.'@example.test', AmazonShare::AMAZON, now()->subMinutes(10));
        }
        // An example sent to one of them afterwards is not what a notice answers: the real email is.
        NewsletterDelivery::query()->create([
            'newsletter_id' => $newsletter->id, 'email' => 'reader-1@example.test', 'locale' => 'en', 'is_test' => true,
            'status' => NewsletterDelivery::STATUS_SENT, 'sent_at' => now()->subMinutes(5), 'via' => AmazonShare::AMAZON,
        ]);
        // Not Amazon's share: a newsletter the mailbox sent, one sent through Amazon long ago, and
        // an address that never had a newsletter (a sign-up's confirmation link that came back).
        $row('by-mailbox@example.test', AmazonShare::MAILBOX, now()->subMinutes(10));
        $row('long-ago@example.test', AmazonShare::AMAZON, now()->subDays(AmazonNotices::MATCH_DAYS + 1));
        $this->deliver($this->bounce(['by-mailbox@example.test', 'long-ago@example.test', 'sign-up-typo@example.test']))->assertOk();
        $this->assertSame(0, NewsletterDelivery::query()->whereNotNull('returned')->count());
        $this->assertCount(3, $this->held());

        // Nine of the thirty come back for good: each is marked on its row, and nothing is held yet.
        for ($i = 1; $i <= 9; $i++) {
            $this->deliver($this->bounce(['reader-'.$i.'@example.test']))->assertOk();
        }
        $this->assertSame(9, NewsletterDelivery::query()->where('returned', NeverEmailEntry::BOUNCE)->where('is_test', false)->whereNotNull('returned_at')->count());
        $this->assertSame(0, NewsletterDelivery::query()->where('is_test', true)->whereNotNull('returned')->count());
        $this->assertFalse($share->stopped());

        // A spam report from one of them is the stronger news, and one report alone holds nothing.
        $this->deliver($this->complaint(['reader-1@example.test']))->assertOk();
        $this->assertSame(NeverEmailEntry::COMPLAINT, NewsletterDelivery::query()->where('email', 'reader-1@example.test')->where('is_test', false)->value('returned'));
        $this->assertFalse($share->stopped());

        // Two more returned: ten, a third of what went. The share is held as the notice arrives.
        $this->deliver($this->bounce(['reader-10@example.test', 'reader-11@example.test']))->assertOk();
        $this->assertTrue($share->stopped());
        $this->assertStringContainsString('10 of the 30 newsletter emails sent through Amazon in the last 24 hours came back for good', (string) $share->holdReason());
        // Sign-in and account emails are not part of it.
        $this->assertTrue(SendingService::offers(SendingService::SIGN_IN));

        $admin = User::factory()->create(['is_admin' => true]);
        $this->deliver($this->subscription())->assertOk();
        $this->actingAs($admin)->get(NewsletterMailbox::getUrl())->assertOk()
            ->assertSee('HELD: 10 of the 30 newsletter emails')
            ->assertSee('Release newsletters through Amazon');
    }

    public function test_nothing_of_a_notice_reaches_the_log(): void
    {
        $this->topicIsSaved();
        $logged = [];
        Log::listen(function ($event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $this->deliver($this->bounce(['private-person@example.test']))->assertOk();
        $this->deliver($this->bounce(['private-person@example.test'], key: $this->anotherKey()))->assertStatus(403);
        $this->deliver($this->bounce(['private-person@example.test'], topic: 'arn:aws:sns:eu-central-1:999999999999:other'))->assertStatus(403);
        // A fault on the site's side: the table is gone under a saved topic.
        Schema::drop('email_notices');
        $this->deliver($this->bounce(['private-person@example.test']))->assertStatus(500);

        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('private-person', $line);
            $this->assertStringNotContainsString('example.test', $line);
            $this->assertStringNotContainsString('123456789012', $line);
            $this->assertStringNotContainsString('Signature', $line);
        }
    }

    public function test_before_its_tables_are_made_the_site_behaves_as_before(): void
    {
        User::factory()->create(['email' => 'member@example.test']);
        $this->beforeTheMigration();

        $this->assertFalse(AutomaticNeverEmail::ready());
        // Nothing is held, and nothing fails.
        $this->assertFalse(NeverEmail::holds('member@example.test'));
        NeverEmail::save('listed@example.test');
        $this->assertTrue(NeverEmail::holds('listed@example.test'));
        $this->assertSame(['member@example.test'], $this->audience(['audience' => Newsletter::AUDIENCE_ALL]));
        $this->assertSame(0, AutomaticNeverEmail::count());
        $this->assertSame([], AutomaticNeverEmail::newest());
        $this->assertSame(['permanent' => 0, 'complaints' => 0, 'temporary' => 0, 'other' => 0], AmazonNotices::counts());
        $this->assertSame(0, AmazonNotices::prune());

        // Nothing is taken from Amazon: with no topic (it cannot be saved yet), and even with one.
        $this->deliver($this->bounce(['gone@example.test']))->assertStatus(403);
        SiteSetting::set(AmazonNotices::TOPIC, self::TOPIC, AmazonNotices::GROUP);
        $this->deliver($this->bounce(['gone@example.test']))->assertStatus(503);
        $this->deliver($this->subscription())->assertStatus(503);
        $this->assertFalse(AmazonNotices::listening());
        $this->assertFalse(SendingService::offers(SendingService::NEWSLETTER));
        Http::assertNothingSent();

        // Both admin pages open and say what is missing.
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get(NeverEmailList::getUrl())->assertOk()->assertSee('Addresses the site never writes to');
        $this->actingAs($admin)->get(NewsletterMailbox::getUrl())->assertOk()->assertSee('What goes through Amazon');
    }

    public function test_the_admin_pages_show_the_held_addresses_and_the_counts_and_members_cannot_open_them(): void
    {
        $this->topicIsSaved();
        $this->deliver($this->subscription())->assertOk();
        $this->deliver($this->bounce(['gone@example.test']))->assertOk();
        $this->deliver($this->complaint(['reporter@example.test']))->assertOk();
        $this->deliver($this->bounce(['full@example.test'], type: 'Transient', subType: 'MailboxFull'))->assertOk();

        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();

        $this->actingAs($admin)->get(NeverEmailList::getUrl())->assertOk()
            ->assertSee('Stopped by the site itself')
            ->assertSee('gone@example.test')->assertSee('An email came back')
            ->assertSee('reporter@example.test')->assertSee('Reported one of our emails as spam.')
            ->assertSee('2 addresses')
            ->assertDontSee('full@example.test');

        // Let one be emailed again from the page.
        $id = (int) NeverEmailEntry::query()->where('email', 'gone@example.test')->value('id');
        Livewire::actingAs($admin)->test(NeverEmailList::class)->call('allowAgain', $id)->assertHasNoErrors();
        $this->assertFalse(NeverEmail::holds('gone@example.test'));
        $this->assertTrue(NeverEmail::holds('reporter@example.test'));
        $this->actingAs($admin)->get(NeverEmailList::getUrl())->assertOk()->assertDontSee('gone@example.test')->assertSee('reporter@example.test');

        $this->actingAs($admin)->get(NewsletterMailbox::getUrl())->assertOk()
            ->assertSee('/api/email/notices')
            ->assertSee('The site is reading Amazon')
            ->assertSee('Came back for good')->assertSee('Spam reports')->assertSee('Came back for now')->assertSee('Addresses held')
            ->assertDontSee('data-mailbox-alert', false);
        // One of the two held addresses was let go above.
        $this->assertSame(['returned' => '1', 'spam' => '1', 'returned-for-now' => '1', 'held' => '1'], $this->figures($admin));

        $this->actingAs($member)->get(NeverEmailList::getUrl())->assertForbidden();
        $this->actingAs($member)->get(NewsletterMailbox::getUrl())->assertForbidden();
    }

    public function test_the_topic_is_typed_on_the_mailbox_page_and_only_an_amazon_topic_is_kept(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->fillForm(['amazon_notices_topic' => 'https://example.test/not-a-topic'])
            ->call('save')
            ->assertHasFormErrors(['amazon_notices_topic']);
        $this->assertSame('', AmazonNotices::topic());

        Livewire::actingAs($admin)->test(NewsletterMailbox::class)
            ->fillForm(['amazon_notices_topic' => '  '.self::TOPIC.' '])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(self::TOPIC, AmazonNotices::topic());
        $this->assertFalse(AmazonNotices::listening());

        // The page says what to do next, with the address to give Amazon.
        $this->actingAs($admin)->get(NewsletterMailbox::getUrl())->assertOk()
            ->assertSee(AmazonNotices::endpoint())
            ->assertSee('Not confirmed yet');
        // Nothing is being read, so there are no figures: noughts would say that nothing came back.
        $this->assertSame([], $this->figures($admin));
        $this->deliver($this->subscription())->assertOk();
        $this->assertSame(['returned' => '0', 'spam' => '0', 'returned-for-now' => '0', 'held' => '0'], $this->figures($admin));
        $this->actingAs($admin)->get(NewsletterMailbox::getUrl())->assertOk()->assertDontSee('Not confirmed yet');
        $this->assertStringStartsWith('https://', AmazonNotices::endpoint());
        $this->assertStringEndsWith('/api/email/notices', AmazonNotices::endpoint());
    }

    public function test_the_lines_kept_for_old_notices_are_removed_and_held_addresses_stay(): void
    {
        $this->topicIsSaved();
        $this->deliver($this->bounce(['gone@example.test']))->assertOk();
        EmailNotice::query()->update(['received_at' => now()->subDays(AmazonNotices::KEEP_DAYS + 1)]);
        $this->deliver($this->complaint(['reporter@example.test']))->assertOk();

        $this->assertSame(1, AmazonNotices::prune());

        $this->assertSame(1, EmailNotice::query()->count());
        $this->assertSame(['gone@example.test', 'reporter@example.test'], $this->held());
    }

    // ── Helpers ─────────────────────────────────────────────────────

    private function topicIsSaved(): void
    {
        AmazonNotices::saveTopic(self::TOPIC);
    }

    /** As on a server where the migration has not been run. */
    private function beforeTheMigration(): void
    {
        Schema::dropIfExists('email_notices');
        Schema::dropIfExists('never_email_entries');
        Schema::table('newsletter_deliveries', function ($table): void {
            $table->dropIndex('newsletter_deliveries_via_status_sent_at_index');
        });
        Schema::table('newsletter_deliveries', function ($table): void {
            $table->dropIndex('newsletter_deliveries_sent_lookup_index');
        });
        Schema::table('newsletter_deliveries', fn ($table) => $table->dropColumn(['via', 'returned', 'returned_at']));
        AutomaticNeverEmail::forgetReady();
    }

    /** @return list<string> */
    private function held(): array
    {
        return NeverEmailEntry::query()->whereNull('allowed_at')->orderBy('email')->pluck('email')->all();
    }

    /** @return list<string> */
    private function audience(array $attributes): array
    {
        $newsletter = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), $attributes));
        $emails = [];
        app(NewsletterAudience::class)->each($newsletter, function (array $recipient) use (&$emails): void {
            $emails[] = $recipient['email'];
        });
        sort($emails);

        return $emails;
    }

    /** @param  array<string, mixed>|string  $envelope */
    private function deliver(array|string $envelope): TestResponse
    {
        return $this->call('POST', '/api/email/notices', [], [], [], [
            'CONTENT_TYPE' => 'text/plain; charset=UTF-8',
            'HTTP_X_AMZ_SNS_MESSAGE_TYPE' => 'Notification',
        ], is_string($envelope) ? $envelope : json_encode($envelope));
    }

    /**
     * @param  list<string>  $addresses
     * @return array<string, mixed>
     */
    private function bounce(array $addresses, string $type = 'Permanent', string $subType = 'General', mixed ...$envelope): array
    {
        return $this->notification([
            'notificationType' => 'Bounce',
            'bounce' => [
                'bounceType' => $type,
                'bounceSubType' => $subType,
                'bouncedRecipients' => array_map(fn (string $address): array => [
                    'emailAddress' => $address, 'action' => 'failed', 'status' => '5.1.1', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown',
                ], $addresses),
                'timestamp' => '2026-12-24T09:00:00.000Z',
                'feedbackId' => '000001378603176d-5a4b5ad9-6f30-4198-a8c3-b1eb0c270a1d-000000',
            ],
            'mail' => ['source' => TitanMailbox::ADDRESS, 'destination' => $addresses],
        ], ...$envelope);
    }

    /**
     * @param  list<string>  $addresses
     * @return array<string, mixed>
     */
    private function complaint(array $addresses, string $feedback = 'abuse', mixed ...$envelope): array
    {
        return $this->notification([
            'notificationType' => 'Complaint',
            'complaint' => [
                'complainedRecipients' => array_map(fn (string $address): array => ['emailAddress' => $address], $addresses),
                'complaintFeedbackType' => $feedback,
                'timestamp' => '2026-12-24T09:00:00.000Z',
                'feedbackId' => '000001378603177f-18c07c78-fa81-4a58-9dd1-fedc3cb8f49a-000000',
            ],
            'mail' => ['source' => TitanMailbox::ADDRESS, 'destination' => $addresses],
        ], ...$envelope);
    }

    /**
     * A notification as Amazon's topic posts it, signed.
     *
     * @param  array<string, mixed>|string  $message
     * @return array<string, mixed>
     */
    private function notification(array|string $message, string $topic = self::TOPIC, string $version = '1', ?string $subject = null, string $certificateUrl = self::CERTIFICATE_URL, ?\OpenSSLAsymmetricKey $key = null): array
    {
        $fields = [
            'Type' => 'Notification',
            'MessageId' => $this->messageId(),
            'TopicArn' => $topic,
            'Message' => is_string($message) ? $message : json_encode($message),
            'Timestamp' => '2026-12-24T09:00:01.000Z',
            'SignatureVersion' => $version,
            'SigningCertURL' => $certificateUrl,
            'UnsubscribeURL' => self::HOST.'/?Action=Unsubscribe&SubscriptionArn='.$topic.':2bcfbf39-05c3-41de-beaa-fcfcc21c8f55',
        ];
        if ($subject !== null) {
            $fields['Subject'] = $subject;
        }

        return $this->signed($fields, ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'], $key);
    }

    /**
     * Amazon asking the endpoint to confirm (or saying it was removed), signed.
     *
     * @return array<string, mixed>
     */
    private function subscription(string $topic = self::TOPIC, string $subscribeUrl = self::SUBSCRIBE_URL, string $type = SnsMessage::SUBSCRIBE, string $timestamp = '2026-12-24T08:00:00.000Z'): array
    {
        return $this->signed([
            'Type' => $type,
            'MessageId' => $this->messageId(),
            'Token' => '2336412f37fb687f5d51e6e241d09c805a5a57b30d712f794cc5f6a988666d92',
            'TopicArn' => $topic,
            'Message' => "You have chosen to subscribe to the topic {$topic}.\nTo confirm the subscription, visit the SubscribeURL included in this message.",
            'SubscribeURL' => $subscribeUrl,
            'Timestamp' => $timestamp,
            'SignatureVersion' => '1',
            'SigningCertURL' => self::CERTIFICATE_URL,
        ], ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'], null);
    }

    /**
     * Signs as Amazon's documentation describes: each signed field's name and value on their own
     * lines, in the order given (Subject only when the message has one), SHA1 for version 1 and
     * SHA256 for version 2. Written out here on its own, not taken from the code under test.
     *
     * @param  array<string, string>  $fields
     * @param  list<string>  $signedNames
     * @return array<string, string>
     */
    private function signed(array $fields, array $signedNames, ?\OpenSSLAsymmetricKey $key): array
    {
        $text = '';
        foreach ($signedNames as $name) {
            if (isset($fields[$name])) {
                $text .= $name."\n".$fields[$name]."\n";
            }
        }
        openssl_sign($text, $signature, $key ?? self::signer()['key'], $fields['SignatureVersion'] === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1);
        $fields['Signature'] = base64_encode($signature);

        return $fields;
    }

    private function messageId(): string
    {
        return sprintf('22b80b92-fdea-4c2c-8f9d-%012d', ++$this->messages);
    }

    /** @return array{key: \OpenSSLAsymmetricKey, certificate: string} a key and its certificate, made for the tests */
    private static function signer(): array
    {
        if (self::$signer === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $request = openssl_csr_new(['commonName' => 'sns.test.invalid'], $key, ['digest_alg' => 'sha256']);
            openssl_x509_export(openssl_csr_sign($request, null, $key, 2, ['digest_alg' => 'sha256']), $certificate);
            self::$signer = ['key' => $key, 'certificate' => $certificate];
        }

        return self::$signer;
    }

    private function anotherKey(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    /**
     * The figures on the Mailbox page that come from Amazon's notices, by their place on it.
     *
     * @return array<string, string>
     */
    private function figures(User $admin): array
    {
        $html = (string) $this->actingAs($admin)->get(NewsletterMailbox::getUrl())->assertOk()->getContent();
        preg_match_all('/data-figure="(returned|spam|returned-for-now|held)">.*?<dd[^>]*>([^<]*)<\/dd>/s', $html, $found);

        return array_combine($found[1], $found[2]);
    }
}
