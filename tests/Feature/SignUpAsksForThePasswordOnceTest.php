<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The sign-up page asks for the password once, with an eye that shows what was typed (a second
 * field is one more thing to type on a phone). A page that still sends the second copy, one
 * opened before this or kept by a browser, has it checked as before.
 */
class SignUpAsksForThePasswordOnceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
    }

    public function test_the_page_has_one_password_field_and_an_eye_to_see_it(): void
    {
        foreach (['en' => 'Show password', 'ar' => 'إظهار كلمة المرور'] as $locale => $label) {
            app()->setLocale($locale);
            $page = $this->getLocalizedRoute('register')->assertOk()->getContent();

            $this->assertSame(1, substr_count($page, '<input type="password"'), $locale);
            $this->assertStringNotContainsString('name="password_confirmation"', $page, $locale);
            $this->assertStringContainsString('data-password-eye', $page, $locale);
            $this->assertStringContainsString('aria-label="'.$label.'"', $page, $locale);
        }
    }

    public function test_an_account_is_made_from_the_password_typed_once(): void
    {
        $this->postLocalizedRoute('register.submit', [
            'name' => 'New Member',
            'email' => 'once@example.test',
            'password' => 'password123',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $member = User::query()->where('email', 'once@example.test')->first();
        $this->assertNotNull($member);
        $this->assertTrue(Hash::check('password123', (string) $member->password));
        $this->assertAuthenticatedAs($member);
    }

    public function test_a_short_password_is_still_refused(): void
    {
        $this->postLocalizedRoute('register.submit', [
            'name' => 'New Member',
            'email' => 'short@example.test',
            'password' => 'short',
        ])->assertSessionHasErrors('password');

        $this->assertNull(User::query()->where('email', 'short@example.test')->first());
    }

    public function test_a_page_that_still_sends_the_second_copy_has_it_checked(): void
    {
        $this->postLocalizedRoute('register.submit', [
            'name' => 'New Member',
            'email' => 'twice@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password124',
        ])->assertSessionHasErrors('password');
        $this->assertNull(User::query()->where('email', 'twice@example.test')->first());

        $this->postLocalizedRoute('register.submit', [
            'name' => 'New Member',
            'email' => 'twice@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasNoErrors();
        $this->assertNotNull(User::query()->where('email', 'twice@example.test')->first());
    }
}
