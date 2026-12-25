<?php

namespace Tests\Feature;

use App\Filament\Pages\NewsletterMailbox;
use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Newsletter\AmazonShare;
use App\Services\Newsletter\NewsletterSender;
use App\Support\Mail\AmazonNotices;
use App\Support\Mail\AmazonSes;
use App\Support\Mail\EmailsSent;
use App\Support\Mail\NeverEmail;
use App\Support\Mail\SendingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The count of every email the site sends, by kind and by the service that took it, shown at the
 * top of Emails → Mailbox (App\Support\Mail\EmailsSent). Nothing real is sent here: both services
 * keep their messages in memory.
 */
class EmailsSentTest extends TestCase
{
    use RefreshDatabase;

    // The account number Amazon's own documentation uses in its examples.
    private const TOPIC = 'arn:aws:sns:eu-central-1:123456789012:listen-email-notices';

    public function test_each_kind_is_counted_for_the_service_that_took_it(): void
    {
        $this->amazonSends([SendingService::SIGN_IN, SendingService::ACCOUNT]);

        // A sign-in email is the same mail class as a newsletter, and is still counted as what it is.
        SendingService::sendSignIn('member@example.test', 'Member', fn () => $this->mail());
        SendingService::for(SendingService::ACCOUNT)->send('member@example.test', $this->mail());
        SendingService::raw(SendingService::ACCOUNT, 'Words', fn ($message) => $message->to('member@example.test')->subject('Notice'));
        SendingService::html(SendingService::ACCOUNT, '<p>Words</p>', fn ($message) => $message->to('member@example.test')->subject('Notice'));
        SendingService::mailbox(EmailsSent::REMINDER)->send('visitor@example.test', $this->mail());

        $this->assertSame([
            [SendingService::SIGN_IN, 'amazon', 1],
            [SendingService::ACCOUNT, 'amazon', 3],
            [EmailsSent::REMINDER, 'mailbox', 1],
        ], $this->counted());

        // With nothing ticked, the same emails are the mailbox's.
        SendingService::saveKinds([]);
        SendingService::sendSignIn('member@example.test', 'Member', fn () => $this->mail());
        SendingService::raw(SendingService::ACCOUNT, 'Words', fn ($message) => $message->to('member@example.test')->subject('Notice'));
        SendingService::html(SendingService::ACCOUNT, '<p>Words</p>', fn ($message) => $message->to('member@example.test')->subject('Notice'));

        $this->assertSame(['day' => 2, 'week' => 2, 'amazon' => 1, 'mailbox' => 1], EmailsSent::figures()['kinds'][SendingService::SIGN_IN]);
        $this->assertSame(['day' => 5, 'week' => 5, 'amazon' => 3, 'mailbox' => 2], EmailsSent::figures()['kinds'][SendingService::ACCOUNT]);

        // Only the kind, the service and the time are kept: nothing about who or what.
        $this->assertSame(['id', 'kind', 'via', 'sent_at'], Schema::getColumnListing(EmailsSent::TABLE));
    }

    public function test_the_real_confirmation_email_counts_as_a_sign_in_email(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);

        $this->assertTrue(app(EmailVerificationMailer::class)->send($user, 'en'));

        $this->assertSame([[SendingService::SIGN_IN, 'mailbox', 1]], $this->counted());
    }

    public function test_what_did_not_leave_is_not_counted(): void
    {
        $this->amazonSends([SendingService::SIGN_IN, SendingService::ACCOUNT]);

        // Stopped by the Never email list.
        NeverEmail::save('stopped@example.test');
        SendingService::for(SendingService::ACCOUNT)->send('stopped@example.test', $this->mail());
        $this->assertSame([], $this->counted());

        // Amazon does not take it: a sign-in email counts once, for the mailbox that sent it, and an account email not at all.
        config(['mail.mailers.amazon_in_tests' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
        SendingService::sendSignIn('member@example.test', 'Member', fn () => $this->mail());
        try {
            SendingService::for(SendingService::ACCOUNT)->send('member@example.test', $this->mail());
            $this->fail('Amazon was meant to refuse this one.');
        } catch (\Throwable) {
            // As meant.
        }

        $this->assertSame([[SendingService::SIGN_IN, 'mailbox', 1]], $this->counted());
    }

    public function test_a_count_that_cannot_be_kept_never_makes_a_sent_email_look_unsent(): void
    {
        Schema::drop(EmailsSent::TABLE);

        SendingService::sendSignIn('member@example.test', 'Member', fn () => $this->mail());
        SendingService::for(SendingService::ACCOUNT)->send('member@example.test', $this->mail());

        $this->assertCount(2, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertSame(0, EmailsSent::prune());

        // The page still opens: dashes, not noughts, and a line that says why. Newsletters have their own rows.
        $this->newsletterRow(['sent_at' => now()->subHour()]);
        $page = Livewire::actingAs($this->admin())->test(NewsletterMailbox::class)->assertSee('the database step for the other emails has not been run');
        $this->assertSame(['–', '–'], $this->box($page->html(), 'sign_in'));
        $this->assertSame(['–', '–'], $this->box($page->html(), 'all'));
        $this->assertSame(['1', '1', 'Mailbox 1'], $this->box($page->html(), 'newsletter'));

        // Nor does a fault in reading the newsletters' own rows fail the page's figures.
        Schema::drop('newsletter_deliveries');
        $this->assertNull(EmailsSent::figures()['kinds'][SendingService::NEWSLETTER]);
        $this->assertNull(EmailsSent::figures()['all']);
    }

    public function test_newsletters_are_counted_from_their_own_rows_and_never_twice(): void
    {
        $this->amazonSends([SendingService::NEWSLETTER]);
        $member = User::factory()->create(['email' => 'member@example.test', 'email_verified_at' => now()]);
        $newsletter = $this->newsletter();

        // An example is sent for real, and is not one of the site's newsletters.
        app(NewsletterSender::class)->sendExample($newsletter, $member->email, 'en');
        $this->assertCount(1, AmazonSes::mailer()->getSymfonyTransport()->messages());
        $this->assertSame([], $this->counted());
        $this->assertSame(['day' => 0, 'week' => 0, 'amazon' => 0, 'mailbox' => 0], EmailsSent::figures()['kinds'][SendingService::NEWSLETTER]);

        $this->newsletterRow(['newsletter_id' => $newsletter->id, 'via' => 'amazon', 'sent_at' => now()->subHours(2)]);
        $this->newsletterRow(['newsletter_id' => $newsletter->id, 'via' => 'mailbox', 'sent_at' => now()->subDays(3)]);
        $this->newsletterRow(['newsletter_id' => $newsletter->id, 'via' => 'mailbox', 'sent_at' => now()->subDays(8)]);
        $this->newsletterRow(['newsletter_id' => $newsletter->id, 'via' => 'amazon', 'status' => NewsletterDelivery::STATUS_FAILED, 'sent_at' => null]);

        $this->assertSame(['day' => 1, 'week' => 2, 'amazon' => 1, 'mailbox' => 1], EmailsSent::figures()['kinds'][SendingService::NEWSLETTER]);
    }

    public function test_the_page_shows_every_kind_and_the_total(): void
    {
        foreach ([
            [SendingService::SIGN_IN, 'amazon', now()->subHour()],
            [SendingService::SIGN_IN, 'mailbox', now()->subDays(2)],
            [SendingService::ACCOUNT, 'amazon', now()->subDays(6)],
            [SendingService::ACCOUNT, 'amazon', now()->subDays(7)->subMinute()],
            [EmailsSent::REMINDER, 'mailbox', now()->subHours(23)],
        ] as [$kind, $via, $at]) {
            DB::table(EmailsSent::TABLE)->insert(['kind' => $kind, 'via' => $via, 'sent_at' => $at]);
        }
        $this->newsletterRow(['via' => 'amazon', 'sent_at' => now()->subHours(3)]);

        $page = Livewire::actingAs($this->admin())->test(NewsletterMailbox::class);
        $html = $page->html();
        $this->assertSame(['1', '2', 'Amazon 1', 'Mailbox 1'], $this->box($html, 'sign_in'));
        $this->assertSame(['0', '1', 'Amazon 1'], $this->box($html, 'account'));
        $this->assertSame(['1', '1', 'Amazon 1'], $this->box($html, 'newsletter'));
        $this->assertSame(['1', '1', 'Mailbox 1'], $this->box($html, 'reminder'));
        $this->assertSame(['3', '5', 'Amazon 3', 'Mailbox 2'], $this->box($html, 'all'));
        $this->assertSame([], $this->box($html, 'other'));
        // Counted for longer than the seven days shown: nothing to explain.
        $page->assertDontSee('counted since');

        // An email no sender named is not hidden: it has a box of its own.
        Mail::raw('Words', fn ($message) => $message->to('someone@example.test')->subject('Unnamed'));
        $html = Livewire::actingAs($this->admin())->test(NewsletterMailbox::class)->html();
        $this->assertSame(['1', '1', 'Mailbox 1'], $this->box($html, 'other'));
        $this->assertSame(['4', '6', 'Amazon 3', 'Mailbox 3'], $this->box($html, 'all'));
    }

    public function test_the_bar_is_drawn_from_the_whole_numbers_and_only_when_there_is_something_to_split(): void
    {
        $admin = $this->admin();

        // Nothing sent yet: noughts, no bar and nobody named as the sender.
        $html = Livewire::actingAs($admin)->test(NewsletterMailbox::class)->html();
        $this->assertSame(['0', '0'], $this->box($html, 'all'));
        $this->assertStringNotContainsString('style="flex:', $html);

        // Over a thousand: the figures are written with a comma, the bar is not measured from that.
        DB::table(EmailsSent::TABLE)->insert(array_fill(0, 1200, ['kind' => SendingService::ACCOUNT, 'via' => 'amazon', 'sent_at' => now()->subHour()]));
        DB::table(EmailsSent::TABLE)->insert(array_fill(0, 300, ['kind' => EmailsSent::REMINDER, 'via' => 'mailbox', 'sent_at' => now()->subHour()]));

        $page = Livewire::actingAs($admin)->test(NewsletterMailbox::class);
        $this->assertSame(['1,500', '1,500', 'Amazon 1,200', 'Mailbox 300'], $this->box($page->html(), 'all'));
        $page->assertSeeHtmlInOrder(['data-sent="all"', 'style="flex: 80 1 0"', 'style="flex: 20 1 0"', 'data-sent="sign_in"', 'data-sent="account"', 'data-sent="newsletter"', 'data-sent="reminder"']);
    }

    public function test_the_first_week_says_since_when_the_others_are_counted(): void
    {
        DB::table(EmailsSent::TABLE)->insert(['kind' => SendingService::SIGN_IN, 'via' => 'amazon', 'sent_at' => now()->subDays(2)]);

        Livewire::actingAs($this->admin())->test(NewsletterMailbox::class)
            ->assertSee('The other emails are counted since '.now()->subDays(2)->format('j F Y').'.');
    }

    public function test_the_admins_own_test_message_is_not_counted(): void
    {
        $this->amazonSends([]);

        Livewire::actingAs($this->admin())->test(NewsletterMailbox::class)
            ->callAction('sendAmazonTest', ['email' => 'owner@example.test'])
            ->assertHasNoActionErrors();

        $this->assertCount(1, AmazonSes::mailer()->getSymfonyTransport()->messages());
        $this->assertSame([], $this->counted());
    }

    public function test_old_lines_are_removed(): void
    {
        DB::table(EmailsSent::TABLE)->insert([
            ['kind' => SendingService::SIGN_IN, 'via' => 'amazon', 'sent_at' => now()->subDays(EmailsSent::KEEP_DAYS + 1)],
            ['kind' => SendingService::ACCOUNT, 'via' => 'amazon', 'sent_at' => now()->subDays(EmailsSent::KEEP_DAYS - 1)],
        ]);

        $this->assertSame(1, EmailsSent::prune());
        $this->assertSame([[SendingService::ACCOUNT, 'amazon', 1]], $this->counted());
    }

    // ── Helpers ─────────────────────────────────────────────────────

    /** @param  list<string>  $kinds */
    private function amazonSends(array $kinds): void
    {
        AmazonNotices::saveTopic(self::TOPIC);
        SiteSetting::set(AmazonNotices::CONFIRMED_TOPIC, self::TOPIC, AmazonNotices::GROUP);
        SiteSetting::set(AmazonNotices::CONFIRMED_AT, now()->toIso8601String(), AmazonNotices::GROUP);
        AmazonSes::store('eu-central-1', 'test-sending-user-name', 'smtp-secret-pass-1234');
        SendingService::saveKinds($kinds);
        $this->assertSame($kinds, SendingService::kinds());
    }

    private function mail(): NewsletterMail
    {
        return new NewsletterMail('<p>Words</p>', 'Words', 'A subject', 'help@listenai.studio', 'Listen');
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function newsletter(): Newsletter
    {
        return Newsletter::query()->create([
            'name' => 'News', 'language' => 'en', 'subject_en' => 'News', 'headline_en' => 'News', 'body_en' => 'Words',
            'audience' => Newsletter::AUDIENCE_ALL, 'status' => 'draft',
        ]);
    }

    /** @param  array<string, mixed>  $with */
    private function newsletterRow(array $with): void
    {
        NewsletterDelivery::query()->create($with + [
            'newsletter_id' => $with['newsletter_id'] ?? $this->newsletter()->id,
            'email' => uniqid('reader', true).'@example.test', 'locale' => 'en', 'is_test' => false,
            'status' => NewsletterDelivery::STATUS_SENT, 'via' => AmazonShare::MAILBOX,
        ]);
    }

    /** @return list<array{string, string, int}> */
    private function counted(): array
    {
        return DB::table(EmailsSent::TABLE)->selectRaw('kind, via, count(*) as emails, min(id) as first')
            ->groupBy('kind', 'via')->orderBy('first')->get()
            ->map(fn (object $row): array => [$row->kind, $row->via, (int) $row->emails])->all();
    }

    /** @return list<string> what one box says: 24 hours, 7 days, then who sent those of the 7 days */
    private function box(string $html, string $kind): array
    {
        $page = new \DOMDocument;
        @$page->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $find = new \DOMXPath($page);
        $box = $find->query('//*[@data-sent="'.$kind.'"]')->item(0);
        if ($box === null) {
            return [];
        }

        $said = [];
        foreach (['.//*[@data-day]', './/*[@data-week]', './/*[@data-by]'] as $path) {
            foreach ($find->query($path, $box) as $node) {
                $said[] = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            }
        }

        return $said;
    }
}
