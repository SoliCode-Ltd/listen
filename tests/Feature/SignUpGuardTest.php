<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Support\Auth\SignUpGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * The sign-up guard (App\Support\Auth\SignUpGuard): a script that makes accounts with addresses
 * nobody has must not make the site send them confirmation links, which bounce and close the
 * mailbox the site sends from. A person's sign-up is sent its link as before; a sign-up that
 * does not look like a person's, or from a network already waiting on a confirmation, is made
 * and signed in all the same, and the page it lands on has the button that sends the link.
 * Nobody is ever refused. Mail is the test mailer's in-memory transport.
 */
class SignUpGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        // The other tests post the form without opening it; here the guard is on, as on the site.
        SignUpGuard::assumePassedInTests(false);
    }

    // ──────────────────────────────────────────────────────────────────
    //  A person
    // ──────────────────────────────────────────────────────────────────

    public function test_a_person_who_fills_in_the_form_is_sent_the_link_as_before(): void
    {
        $this->signUpAsAPerson('member@example.com')->assertRedirect(route('demo.page'));

        $member = $this->member('member@example.com');
        $this->assertAuthenticatedAs($member);
        $this->assertCount(1, $this->sentEmails());
        $this->assertSame('member@example.com', $this->sentEmails()->first()->getOriginalMessage()->getTo()[0]->getAddress());
        $this->assertTrue(EmailVerificationMailer::linkSentRecently($member));

        $this->getLocalizedRoute('demo.page')->assertOk()
            ->assertSee('We sent a confirmation link to <bdi>member@example.com</bdi>. Open it to start making free voices.', false);
    }

    public function test_the_form_carries_the_hidden_field_and_the_value_its_script_turns_round(): void
    {
        $page = $this->getLocalizedRoute('register')->assertOk();

        $value = (string) session('signup_guard.value');
        $this->assertSame(32, strlen($value));
        $page->assertSee('<input type="hidden" name="form_ready" value="" data-sign-up-ready="'.$value.'">', false)
            ->assertSee("field.getAttribute('data-sign-up-ready')", false);
        $this->assertSame(strrev($value), SignUpGuard::expected($value));

        // A second tab of the page carries the same value: neither spoils the other.
        $this->getLocalizedRoute('register')->assertOk()->assertSee('data-sign-up-ready="'.$value.'"', false);
    }

    public function test_the_arabic_page_carries_it_too(): void
    {
        app()->setLocale('ar');
        try {
            $this->getLocalizedRoute('register')->assertOk()
                ->assertSee('name="form_ready" value="" data-sign-up-ready="'.session('signup_guard.value').'"', false);
        } finally {
            app()->setLocale('en');
        }
    }

    public function test_a_wrong_password_first_does_not_cost_the_person_their_link(): void
    {
        $value = $this->openTheForm();
        $this->travel(5)->seconds();
        $this->post($this->localizedRoute('register.submit'), [
            'name' => 'Sara', 'email' => 'member@example.com', 'password' => 'short', SignUpGuard::FIELD => strrev($value),
        ])->assertSessionHasErrors('password');
        $this->assertCount(0, $this->sentEmails());
        $this->assertSame(0, User::query()->count());

        // Back on the form, which is drawn again; they type the password once more and send it.
        $this->assertSame($value, $this->openTheForm());
        $this->travel(4)->seconds();
        $this->submit('member@example.com', [SignUpGuard::FIELD => strrev($value)])->assertRedirect(route('demo.page'));

        $this->assertCount(1, $this->sentEmails());
    }

    // ──────────────────────────────────────────────────────────────────
    //  A script
    // ──────────────────────────────────────────────────────────────────

    public function test_a_form_posted_without_opening_the_page_makes_the_account_and_sends_no_email(): void
    {
        Log::spy();

        $this->submit('made-up@example.com')->assertRedirect(route('demo.page'));

        $member = $this->member('made-up@example.com');
        $this->assertAuthenticatedAs($member);
        $this->assertNull($member->email_verified_at);
        $this->assertCount(0, $this->sentEmails(), 'no link to an address nobody may have');
        $this->assertFalse(EmailVerificationMailer::linkSentRecently($member));
        $this->assertHeld($member, SignUpGuard::NO_FORM);
    }

    public function test_a_form_that_no_browser_filled_in_sends_no_email(): void
    {
        Log::spy();
        $this->openTheForm();
        $this->travel(5)->seconds();

        // The page was fetched (for its form token), but its script never ran.
        $this->submit('made-up@example.com')->assertRedirect(route('demo.page'));

        $this->assertCount(0, $this->sentEmails());
        $this->assertHeld($this->member('made-up@example.com'), SignUpGuard::NO_SCRIPT);
    }

    public function test_an_empty_a_copied_or_a_made_up_value_sends_no_email(): void
    {
        $value = $this->openTheForm();
        $this->travel(5)->seconds();

        foreach (['', $value, strrev($value).'x', 'ready', ['a' => 'b']] as $i => $sent) {
            $this->submit("made-up{$i}@example.com", [SignUpGuard::FIELD => $sent], '198.51.'.$i.'.7')->assertRedirect();
            $this->assertNotNull($this->member("made-up{$i}@example.com"), 'the account is made all the same');
            auth()->logout();
            $this->openTheForm();
            $this->travel(5)->seconds();
        }

        $this->assertCount(0, $this->sentEmails());
    }

    public function test_a_form_sent_faster_than_a_person_types_sends_no_email(): void
    {
        Log::spy();
        // The clock stands still while the form is drawn: otherwise a second that ticks over in
        // between makes this one second look like two, and the form a person's.
        $this->freezeSecond();
        $value = $this->openTheForm();
        $this->travel(1)->seconds();

        $this->submit('made-up@example.com', [SignUpGuard::FIELD => strrev($value)])->assertRedirect(route('demo.page'));

        $this->assertCount(0, $this->sentEmails());
        $this->assertHeld($this->member('made-up@example.com'), SignUpGuard::TOO_FAST);
    }

    // ──────────────────────────────────────────────────────────────────
    //  The network
    // ──────────────────────────────────────────────────────────────────

    public function test_a_network_already_waiting_on_a_confirmation_gets_no_second_link_by_itself(): void
    {
        Log::spy();

        // The first sign-up of the network is sent its link.
        $this->signUpAsAPerson('first@example.com', '203.0.113.20')->assertRedirect(route('demo.page'));
        $this->assertCount(1, $this->sentEmails());
        auth()->logout();

        // The next ones, from the same address or a neighbouring one, are made and signed in, without a link.
        $this->signUpAsAPerson('second@example.com', '203.0.113.20')->assertRedirect(route('demo.page'));
        $second = $this->member('second@example.com');
        $this->assertAuthenticatedAs($second);
        $this->assertHeld($second, SignUpGuard::NETWORK);
        auth()->logout();
        $this->signUpAsAPerson('third@example.com', '203.0.113.250')->assertRedirect(route('demo.page'));
        $this->assertHeld($this->member('third@example.com'), SignUpGuard::NETWORK);
        auth()->logout();

        $this->assertCount(1, $this->sentEmails(), 'one link for the whole network');

        // Another network is not touched by it.
        $this->signUpAsAPerson('elsewhere@example.com', '203.0.114.20')->assertRedirect(route('demo.page'));
        $this->assertCount(2, $this->sentEmails());
    }

    public function test_once_the_first_confirms_the_next_of_the_network_is_sent_its_link(): void
    {
        $this->signUpAsAPerson('first@example.com', '203.0.113.20');
        $this->member('first@example.com')->forceFill(['email_verified_at' => now()])->save();
        auth()->logout();

        $this->signUpAsAPerson('second@example.com', '203.0.113.21')->assertRedirect(route('demo.page'));

        $this->assertCount(2, $this->sentEmails());
    }

    public function test_only_email_accounts_of_the_last_day_that_still_wait_count(): void
    {
        // Confirmed when made (Google, Apple, a phone number), confirmed since, or older than a day.
        User::factory()->create(['registration_ip' => '203.0.113.1', 'google_id' => 'g-1']);
        User::factory()->create(['registration_ip' => '203.0.113.2']);
        User::factory()->unverified()->create(['registration_ip' => '203.0.113.3', 'phone_verified_at' => now()]);
        User::factory()->unverified()->create(['registration_ip' => '203.0.113.4', 'created_at' => now()->subHours(25)]);
        // Other networks, however alike their numbers look.
        User::factory()->unverified()->create(['registration_ip' => '203.0.11.3']);
        User::factory()->unverified()->create(['registration_ip' => '203.0.1130.3']);
        User::factory()->unverified()->create(['registration_ip' => '20.3.0.113']);
        User::factory()->unverified()->create(['registration_ip' => null]);
        $this->assertFalse(SignUpGuard::networkIsWaiting('203.0.113.99'));

        User::factory()->unverified()->create(['registration_ip' => '203.0.113.5', 'created_at' => now()->subHours(23)]);
        $this->assertTrue(SignUpGuard::networkIsWaiting('203.0.113.99'));
        $this->assertTrue(SignUpGuard::networkIsWaiting('203.0.113.5'));
        $this->assertFalse(SignUpGuard::networkIsWaiting('203.0.112.5'));

        $this->travel(2)->hours();
        $this->assertFalse(SignUpGuard::networkIsWaiting('203.0.113.99'), 'a day later the network starts afresh');
    }

    public function test_an_address_of_another_kind_is_matched_as_it_is_and_none_is_never_held(): void
    {
        $this->assertSame(['match' => '203.0.113.', 'exact' => false], SignUpGuard::block('203.0.113.77'));
        $this->assertSame(['match' => '2001:db8::7', 'exact' => true], SignUpGuard::block(' 2001:db8::7 '));
        $this->assertNull(SignUpGuard::block(''));
        $this->assertNull(SignUpGuard::block('not an address'));
        $this->assertNull(SignUpGuard::block('203.0.113.%'));

        User::factory()->unverified()->create(['registration_ip' => '2001:db8::7']);
        $this->assertTrue(SignUpGuard::networkIsWaiting('2001:db8::7'));
        $this->assertFalse(SignUpGuard::networkIsWaiting('2001:db8::8'));
        $this->assertFalse(SignUpGuard::networkIsWaiting(''));
        $this->assertFalse(SignUpGuard::networkIsWaiting('%'));
    }

    // ──────────────────────────────────────────────────────────────────
    //  The member whose link waits
    // ──────────────────────────────────────────────────────────────────

    public function test_the_page_they_land_on_offers_the_link_and_the_button_sends_it(): void
    {
        User::factory()->unverified()->create(['registration_ip' => '203.0.113.9']);

        $this->signUpAsAPerson('member@example.com', '203.0.113.20')->assertRedirect(route('demo.page'));
        $member = $this->member('member@example.com');
        $this->assertCount(0, $this->sentEmails());

        // Never "we sent a link": there is none yet.
        $this->getLocalizedRoute('demo.page')->assertOk()
            ->assertSee('Send yourself a confirmation link at <bdi>member@example.com</bdi>, then open it to start making free voices.', false)
            ->assertSee('Send me a confirmation link')
            ->assertDontSee('We sent a confirmation link');

        $this->actingAs($member)->from($this->localizedRoute('demo.page'))->postLocalizedRoute('verification.send')
            ->assertRedirect($this->localizedRoute('demo.page'))
            ->assertSessionHas('verify_email_notice', ['type' => 'success', 'message' => 'We sent a confirmation link to member@example.com. It works for 3 days.']);

        $this->assertCount(1, $this->sentEmails());
        $this->assertSame('member@example.com', $this->sentEmails()->first()->getOriginalMessage()->getTo()[0]->getAddress());
        $this->assertTrue(EmailVerificationMailer::linkSentRecently($member));
    }

    public function test_a_hundred_scripted_sign_ups_from_a_few_addresses_send_almost_nothing(): void
    {
        // As on 22 December 2026: a script posting the form, each time as a new visitor, from four addresses of two networks.
        foreach (range(1, 100) as $i) {
            $ip = ['203.0.113.10', '203.0.113.11', '198.51.100.4', '198.51.100.5'][$i % 4];
            $this->flushSession();
            auth()->logout();
            // Even a script that runs the page as a browser does.
            $this->signUpAsAPerson("made-up{$i}@example.com", $ip)->assertRedirect(route('demo.page'));
            $this->travel(20)->seconds();
        }

        $this->assertSame(100, User::query()->count(), 'nobody is refused');
        $this->assertCount(2, $this->sentEmails(), 'one link for each network, not one for each account');
    }

    // ──────────────────────────────────────────────────────────────────
    //  Off, and faults
    // ──────────────────────────────────────────────────────────────────

    public function test_switched_off_every_sign_up_is_sent_its_link_as_before(): void
    {
        config(['listen.signup.guard' => false]);
        User::factory()->unverified()->create(['registration_ip' => '127.0.0.9']);

        $this->submit('member@example.com')->assertRedirect(route('demo.page'));

        $this->assertCount(1, $this->sentEmails());
        $this->assertNull(SignUpGuard::holds(Request::create('/register', 'POST')));
    }

    public function test_it_is_on_unless_switched_off(): void
    {
        $this->assertTrue(SignUpGuard::enabled());
        $this->assertTrue((bool) (require base_path('config/listen.php'))['signup']['guard']);
    }

    public function test_a_fault_in_the_check_never_stands_in_the_way_of_a_sign_up(): void
    {
        $value = $this->openTheForm();
        $this->travel(5)->seconds();
        User::factory()->unverified()->create(['registration_ip' => '203.0.113.9']);
        $request = Request::create('/register', 'POST', [SignUpGuard::FIELD => strrev($value)], server: ['REMOTE_ADDR' => '203.0.113.20']);
        $request->setLaravelSession(app('session')->driver());
        $this->assertSame(SignUpGuard::NETWORK, SignUpGuard::holds($request));

        // The members table cannot be asked about the network: the link goes out as before.
        User::addGlobalScope('broken', fn () => throw new \RuntimeException('The table cannot be read.'));
        try {
            $this->assertNull(SignUpGuard::holds($request));
        } finally {
            User::clearBootedModels();
        }
        $this->assertSame(SignUpGuard::NETWORK, SignUpGuard::holds($request));
    }

    public function test_a_request_without_a_visit_is_held_and_never_fails(): void
    {
        $this->assertSame(SignUpGuard::NO_FORM, SignUpGuard::holds(Request::create('/register', 'POST')));
        $this->assertSame('', SignUpGuard::draw(Request::create('/register')));
    }

    public function test_the_other_tests_post_the_form_as_before(): void
    {
        SignUpGuard::assumePassedInTests();

        $this->submit('member@example.com')->assertRedirect(route('demo.page'));

        $this->assertCount(1, $this->sentEmails());
    }

    // ──────────────────────────────────────────────────────────────────

    /** Opens the sign-up page, as a browser does, and gives the value its form carries. */
    private function openTheForm(): string
    {
        $this->getLocalizedRoute('register')->assertOk();

        return (string) session('signup_guard.value');
    }

    /** Opens the page, takes a few seconds over the form, and sends it with what the page's script fills in. */
    private function signUpAsAPerson(string $email, string $ip = '203.0.113.7'): TestResponse
    {
        $value = $this->openTheForm();
        $this->travel(6)->seconds();

        return $this->submit($email, [SignUpGuard::FIELD => strrev($value)], $ip);
    }

    private function submit(string $email, array $more = [], string $ip = '127.0.0.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postLocalizedRoute('register.submit', [
            'name' => 'New Member',
            'email' => $email,
            'password' => 'password123',
        ] + $more);
    }

    private function member(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    private function assertHeld(User $member, string $reason): void
    {
        $this->assertFalse(EmailVerificationMailer::linkSentRecently($member), 'the page does not say a link was sent');
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === SignUpGuard::LOG_LINE
            && $context === ['user_id' => $member->id, 'reason' => $reason])->once();
    }

    /**
     * @return Collection<int, SentMessage>
     */
    private function sentEmails(): Collection
    {
        return app('mailer')->getSymfonyTransport()->messages();
    }
}
