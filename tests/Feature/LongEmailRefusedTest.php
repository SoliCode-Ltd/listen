<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\PasswordResetRequest;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A made-up "email" of a megabyte, sent to a form anyone can reach signed out (sign in,
 * sign up, forgot password, new password, contact), is refused for its length before the
 * address itself is checked: that check is slow on such a value and could tie up the server.
 * The form shows the usual "too long" message under the email field, and nothing is saved.
 */
class LongEmailRefusedTest extends TestCase
{
    use RefreshDatabase;

    private string $huge;

    private string $hugeBeforeAt;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        // About a megabyte, in the shape that makes the address check slowest: a domain of many parts.
        $this->huge = 'a@'.str_repeat('é.', 350000).'com';
        // Sign-up also looks each part of the domain up in the throwaway-address list, which is far
        // slower on many parts, so it gets a megabyte before the @ and a short, broken domain instead.
        $this->hugeBeforeAt = str_repeat('a', 1000000).'@example..com';

        // A first, ordinary request, so starting the app is not counted in the times below.
        $this->postLocalizedRoute('password.email', ['email' => 'not-an-email']);
    }

    protected function tearDown(): void
    {
        app()->setLocale('en');

        parent::tearDown();
    }

    public function test_sign_in_refuses_it_at_once(): void
    {
        $this->assertOnlyTooLong($this->quickly(fn () => $this->postLocalizedRoute('login.submit', ['email' => $this->huge, 'password' => 'whatever-1'])));

        $this->assertGuest();
    }

    public function test_sign_up_refuses_it_at_once_and_makes_no_account(): void
    {
        $this->assertOnlyTooLong($this->quickly(fn () => $this->postLocalizedRoute('register.submit', [
            'name' => 'Someone',
            'email' => $this->hugeBeforeAt,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])));

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_forgot_password_refuses_it_at_once_and_keeps_no_request(): void
    {
        $this->assertOnlyTooLong($this->quickly(fn () => $this->postLocalizedRoute('password.email', ['email' => $this->huge])));

        $this->assertSame(0, PasswordResetRequest::query()->count());
    }

    public function test_the_new_password_page_refuses_it_at_once(): void
    {
        $this->assertOnlyTooLong($this->quickly(fn () => $this->postLocalizedRoute('password.update', [
            'token' => str_repeat('a', 40),
            'email' => $this->huge,
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])));

        $this->assertGuest();
    }

    public function test_the_contact_form_refuses_it_at_once_and_sends_nothing(): void
    {
        Mail::spy();
        $message = ['name' => 'Someone', 'email' => $this->huge, 'subject' => 'Hello', 'message' => 'A question.'];

        $this->assertOnlyTooLong($this->quickly(fn () => $this->postLocalizedRoute('contact.submit', $message)));
        $json = $this->quickly(fn () => $this->postJsonLocalizedRoute('contact.submit', $message))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
        $this->assertSame([$this->tooLongMessage()], $json->json('errors.email'));

        $this->assertSame(0, Contact::query()->count());
        Mail::shouldNotHaveReceived('raw');
    }

    public function test_on_arabic_pages_the_message_is_the_arabic_too_long_one(): void
    {
        app()->setLocale('ar');

        $this->quickly(fn () => $this->postLocalizedRoute('password.email', ['email' => $this->huge]))
            ->assertSessionHasErrors(['email' => 'يجب ألا يزيد طول البريد الإلكتروني على 255 حرفًا.']);
        $this->assertSame(['يجب ألا يزيد طول البريد الإلكتروني على 255 حرفًا.'], session('errors')->get('email'));
    }

    public function test_an_ordinary_wrong_address_still_gets_the_usual_message(): void
    {
        $this->postLocalizedRoute('password.email', ['email' => 'not-an-email'])
            ->assertSessionHasErrors(['email' => 'The email field must be a valid email address.']);
    }

    /** The email field carries one message only, the "too long" one: the address itself was never checked. */
    private function assertOnlyTooLong(TestResponse $response): void
    {
        $response->assertSessionHasErrors('email');
        $this->assertSame([$this->tooLongMessage()], session('errors')->get('email'));
    }

    /** The framework's own "too long" message for the email field, in the current language. */
    private function tooLongMessage(): string
    {
        return Validator::make(['email' => str_repeat('a', 256)], ['email' => 'max:255'])->errors()->first('email');
    }

    /** The request, timed on its own: well under a second, where checking the address took seconds. */
    private function quickly(callable $send): TestResponse
    {
        $started = microtime(true);
        $response = $send();
        $seconds = microtime(true) - $started;

        $this->assertLessThan(1.0, $seconds, sprintf('The request took %.2f s.', $seconds));

        return $response;
    }
}
