<?php

namespace Tests\Feature;

use App\Filament\Pages\NeverEmailList;
use App\Models\Newsletter;
use App\Models\PasswordResetRequest;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Newsletter\NewsletterAudience;
use App\Support\EmailVerification;
use App\Support\Mail\NeverEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Someone who reported one of the site's emails as spam is never written to again, whatever the
 * email, and cannot be signed up again by a stranger. And a newsletter never goes to an address
 * nobody confirmed. Each of those is a bounce or a spam report against the one mailbox every
 * email leaves from.
 */
class NeverEmailTest extends TestCase
{
    use RefreshDatabase;

    private const LISTED = 'stranger@example.test';

    public function test_the_list_keeps_addresses_and_nothing_else(): void
    {
        $this->assertSame([], NeverEmail::all());
        $this->assertFalse(NeverEmail::holds(self::LISTED));

        $kept = NeverEmail::save(" Stranger@Example.test,\nsecond@example.test; not-an-address\n\nstranger@example.test ");

        $this->assertSame(2, $kept);
        $this->assertSame(['second@example.test', self::LISTED], NeverEmail::all());
        $this->assertTrue(NeverEmail::holds(' STRANGER@example.test'));
        $this->assertFalse(NeverEmail::holds('someone-else@example.test'));
        $this->assertFalse(NeverEmail::holds(null));

        // Emptied again.
        $this->assertSame(0, NeverEmail::save(''));
        $this->assertFalse(NeverEmail::holds(self::LISTED));
    }

    public function test_a_line_can_hold_a_whole_domain(): void
    {
        // One person receives whatever is sent to any address at their domain, and a script keeps
        // making up new ones there.
        $kept = NeverEmail::save("@Catch-All.example.test\nstranger@example.test\n@not a domain\n@nodot\n@\n");

        $this->assertSame(2, $kept);
        $this->assertSame(['@catch-all.example.test'], NeverEmail::domains());
        $this->assertSame([self::LISTED], NeverEmail::addresses());

        $this->assertTrue(NeverEmail::holds('4dbf00aa11@catch-all.example.test'));
        $this->assertTrue(NeverEmail::holds('Another.One@CATCH-ALL.example.test'));
        // Not a domain that merely ends the same way, nor one that contains it.
        $this->assertFalse(NeverEmail::holds('someone@not-catch-all.example.test'));
        $this->assertFalse(NeverEmail::holds('someone@catch-all.example.test.evil.test'));
        $this->assertFalse(NeverEmail::holds('someone@example.test'));

        // No email goes there, nobody signs up from there, and newsletters skip it.
        Mail::raw('Hello', fn ($message) => $message->to('made-up-1@catch-all.example.test')->subject('An account email'));
        $this->assertCount(0, $this->sentEmails());

        $this->postLocalizedRoute('register.submit', [
            'name' => 'A Script', 'email' => 'made-up-2@catch-all.example.test', 'password' => 'password123',
        ])->assertSessionHasErrors('email');
        $this->assertSame(0, User::query()->count());

        User::factory()->create(['email' => 'made-up-3@catch-all.example.test']);
        User::factory()->create(['email' => 'member@not-catch-all.example.test']);
        User::factory()->create(['email' => 'under_score@example.test']);
        $this->assertSame(
            ['member@not-catch-all.example.test', 'under_score@example.test'],
            $this->audience(['audience' => Newsletter::AUDIENCE_ALL]),
        );
        $this->assertSame(['company@example.test'], $this->audience([
            'audience' => Newsletter::AUDIENCE_CUSTOM,
            'custom_emails' => "company@example.test\nmade-up-4@catch-all.example.test",
        ]));
    }

    public function test_no_email_of_any_kind_goes_to_a_listed_address(): void
    {
        NeverEmail::save(self::LISTED);
        $listed = User::factory()->unverified()->create(['email' => self::LISTED]);
        $other = User::factory()->unverified()->create(['email' => 'member@example.test']);

        // The confirmation link, at sign-up or when asked for again.
        $this->assertFalse(app(EmailVerificationMailer::class)->send($listed, 'en'));
        $this->assertCount(0, $this->sentEmails());

        // Any other email, also one written later that knows nothing of the list.
        Mail::raw('Hello', fn ($message) => $message->to(strtoupper(self::LISTED))->subject('An account email'));
        Mail::raw('Hello', fn ($message) => $message->to('member@example.test')->cc(self::LISTED)->subject('A copy'));
        $this->assertCount(0, $this->sentEmails());

        // Everyone else is written to as before.
        $this->assertTrue(app(EmailVerificationMailer::class)->send($other, 'en'));
        Mail::raw('Hello', fn ($message) => $message->to('member@example.test')->subject('An account email'));
        $this->assertCount(2, $this->sentEmails());
    }

    public function test_a_password_reset_asked_for_a_listed_address_sends_nothing(): void
    {
        NeverEmail::save(self::LISTED);
        User::factory()->create(['email' => self::LISTED]);

        $this->postLocalizedRoute('password.email', ['email' => self::LISTED])->assertRedirect();

        $this->assertSame(PasswordResetRequest::NO_MAILBOX, PasswordResetRequest::query()->sole()->status);
        $this->assertCount(0, $this->sentEmails());
    }

    public function test_nobody_can_sign_up_with_a_listed_address(): void
    {
        NeverEmail::save(self::LISTED);

        foreach (['en' => "We can't send email to this address", 'ar' => 'لا يمكننا إرسال بريد إلى هذا العنوان'] as $locale => $words) {
            app()->setLocale($locale);
            $response = $this->postLocalizedRoute('register.submit', [
                'name' => 'A Script', 'email' => 'Stranger@example.test', 'password' => 'password123',
            ]);

            $response->assertSessionHasErrors('email');
            $this->assertStringContainsString($words, session('errors')->first('email'));
        }
        $this->assertSame(0, User::query()->count());
        $this->assertCount(0, $this->sentEmails());

        // Another address signs up as before.
        app()->setLocale('en');
        $this->postLocalizedRoute('register.submit', [
            'name' => 'A Member', 'email' => 'member@example.test', 'password' => 'password123',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, User::query()->where('email', 'member@example.test')->count());
    }

    public function test_newsletters_never_go_to_a_listed_address(): void
    {
        User::factory()->create(['email' => self::LISTED]);
        User::factory()->create(['email' => 'member@example.test']);
        NeverEmail::save(self::LISTED);

        // Also when the newsletter was told to include people who unsubscribed.
        $this->assertSame(['member@example.test'], $this->audience(['audience' => Newsletter::AUDIENCE_ALL, 'exclude_unsubscribed' => false]));

        // And in a list of addresses typed by hand.
        $this->assertSame(['company@example.test'], $this->audience([
            'audience' => Newsletter::AUDIENCE_CUSTOM,
            'custom_emails' => "company@example.test\n".self::LISTED,
        ]));
    }

    public function test_newsletters_skip_an_address_nobody_confirmed(): void
    {
        $recently = now()->subDays(2);
        $before = now()->parse(EmailVerification::SINCE)->subDay();

        // Made with an email and a password since links began, never confirmed, never paid:
        // maybe a stranger's address, maybe nobody's.
        User::factory()->unverified()->create(['email' => 'unconfirmed@example.test', 'created_at' => $recently]);

        User::factory()->create(['email' => 'confirmed@example.test', 'created_at' => $recently]);
        User::factory()->unverified()->create(['email' => 'google@example.test', 'created_at' => $recently, 'google_id' => 'g-1']);
        User::factory()->unverified()->create(['email' => 'apple@example.test', 'created_at' => $recently, 'apple_id' => 'a-1']);
        User::factory()->unverified()->create(['email' => 'phone@example.test', 'created_at' => $recently, 'phone_verified_at' => now()]);
        // From before confirmation existed: never asked, and written to all along.
        User::factory()->unverified()->create(['email' => 'early@example.test', 'created_at' => $before]);
        // A member who paid has shown the address is theirs.
        $paid = User::factory()->unverified()->create(['email' => 'paid@example.test', 'created_at' => $recently]);
        Payment::query()->create([
            'user_id' => $paid->id, 'reference' => 'charge:ch_test_never_email', 'method' => Payment::METHOD_CARD, 'amount_minor' => 900,
            'refunded_minor' => 0, 'currency' => 'usd', 'description' => 'Subscription creation', 'paid_at' => now()->subDay(),
        ]);

        // A member on a paid plan the team gave, or still in its trial: no payment yet, and the
        // site never asks a paying member to confirm.
        $plan = Plan::factory()->paid()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900]);
        foreach (['given@example.test' => 'active', 'trial@example.test' => 'trialing'] as $email => $status) {
            $member = User::factory()->unverified()->create(['email' => $email, 'created_at' => $recently]);
            Subscription::query()->where('user_id', $member->id)->delete();
            Subscription::query()->create([
                'user_id' => $member->id, 'plan_id' => $plan->id, 'status' => $status,
                'current_period_start' => now()->subDay(), 'current_period_end' => now()->addDays(20),
            ]);
        }

        $this->assertSame(
            ['apple@example.test', 'confirmed@example.test', 'early@example.test', 'given@example.test', 'google@example.test', 'paid@example.test', 'phone@example.test', 'trial@example.test'],
            $this->audience(['audience' => Newsletter::AUDIENCE_ALL]),
        );

        // The members on a paid plan are all in the newsletter for paying members, confirmed or not.
        $this->assertSame(['given@example.test', 'trial@example.test'], $this->audience(['audience' => Newsletter::AUDIENCE_PAID]));
    }

    public function test_the_list_has_a_limit_and_going_over_it_saves_nothing(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        NeverEmail::save(self::LISTED);

        $tooMany = implode("\n", array_map(fn (int $n): string => "someone{$n}@example.test", range(1, NeverEmail::MOST + 1)));

        Livewire::actingAs($admin)->test(NeverEmailList::class)
            ->set('addresses', $tooMany)
            ->call('save')
            ->assertHasErrors('addresses')
            ->assertSee('Nothing was saved.');

        $this->assertSame([self::LISTED], NeverEmail::all());

        // As many as the limit, of ordinary length, are kept.
        $atLimit = implode("\n", array_map(fn (int $n): string => "someone{$n}@example.test", range(1, NeverEmail::MOST)));
        $this->assertSame(NeverEmail::MOST, NeverEmail::save($atLimit));
        $this->assertTrue(NeverEmail::holds('someone'.NeverEmail::MOST.'@example.test'));

        // Fewer, but too long to be stored whole (the settings table's text value): refused too.
        $long = array_map(fn (int $n): string => str_repeat('a', 60)."{$n}@".str_repeat('b', 60).'.example.test', range(1, NeverEmail::MOST));
        $this->assertFalse(NeverEmail::fits($long));
        $this->expectException(\LengthException::class);
        NeverEmail::save(implode("\n", $long));
    }

    public function test_the_owner_keeps_the_list_in_the_admin_and_members_cannot_open_it(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = User::factory()->create();

        Livewire::actingAs($admin)->test(NeverEmailList::class)
            ->assertSet('addresses', '')
            ->set('addresses', "Stranger@example.test\nnot an address\n@Catch-All.example.test\n")
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('addresses', "@catch-all.example.test\n".self::LISTED)
            ->assertSee('2 lines on the list.');

        $this->assertTrue(NeverEmail::holds(self::LISTED));
        $this->assertTrue(NeverEmail::holds('anyone@catch-all.example.test'));

        $this->actingAs($admin)->get(NeverEmailList::getUrl())->assertOk()
            ->assertSee('Addresses the site never writes to')->assertSee(self::LISTED)->assertSee('@catch-all.example.test');
        $this->actingAs($member)->get(NeverEmailList::getUrl())->assertForbidden();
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

    private function sentEmails(): Collection
    {
        return app('mailer')->getSymfonyTransport()->messages();
    }
}
