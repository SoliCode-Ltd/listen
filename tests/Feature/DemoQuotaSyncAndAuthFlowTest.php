<?php

namespace Tests\Feature;

use App\Models\DemoGuestUsage;
use App\Models\DemoIdentityLink;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\FreeAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoQuotaSyncAndAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dashboard_and_the_quota_address_say_the_same_even_if_fingerprint_matches_another_user(): void
    {
        $this->seedFreePlan();

        $existingUser = User::factory()->create();
        $newUser = User::factory()->create();

        $sharedCanvas = 'shared-canvas-fingerprint-for-demo-sync';
        $sharedWebgl = 'shared-webgl-fingerprint-for-demo-sync';

        $this->storeDemoUsage($existingUser, $sharedCanvas, $sharedWebgl, 260);

        // The page load cannot see the browser's fingerprint, so the page asks for the true
        // number at the address below as it opens.
        $this->actingAs($newUser)->getLocalizedRoute('dashboard')->assertOk()
            ->assertViewHas('demoInvite', fn (?array $invite): bool => ($invite['left'] ?? null) === 300);

        $quota = $this->actingAs($newUser)->postJsonLocalizedRoute('demo.quota', [
            'fp_canvas' => $sharedCanvas,
            'fp_webgl' => $sharedWebgl,
        ]);

        $quota->assertOk();
        $quota->assertJsonPath('ok', true);
        $quota->assertJsonPath('quota.used_chars', 0);
        $quota->assertJsonPath('quota.remaining_chars', 300);
        $quota->assertJsonPath('quota.verification_source', 'user_only');
        $quota->assertJsonPath('quota.requires_client_sync', false);
    }

    public function test_a_guest_at_the_old_demo_address_signs_in_and_lands_on_the_dashboard(): void
    {
        $this->seedFreePlan();

        $password = 'Password123!';
        $user = User::factory()->create([
            'password' => Hash::make($password),
        ]);

        $this->getLocalizedRoute('demo.page')->assertRedirect(url('/en/login'));

        $this->postLocalizedRoute('login.submit', [
            'email' => $user->email,
            'password' => $password,
        ])->assertRedirect(url('/en/dashboard'));
    }

    private function seedFreePlan(): Plan
    {
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');

        return Plan::query()->create([
            'slug' => 'free',
            'name' => 'Free',
            'price_cents' => 0,
            'monthly_minutes' => 10,
            'monthly_chars' => 10000,
            'monthly_requests' => 60,
            'max_chars_per_request' => 1200,
            'voice_tier' => 'standard',
            'tts_provider_policy' => 'google_cloud',
            'dialogue_enabled' => false,
            'custom_prompt_enabled' => false,
            'is_active' => true,
        ]);
    }

    private function storeDemoUsage(User $user, string $canvasFingerprint, string $webglFingerprint, int $billableChars): void
    {
        $canvasIdentity = 'cv:'.hash('sha256', $canvasFingerprint);
        $webglIdentity = 'gl:'.hash('sha256', $webglFingerprint);

        DemoVoiceGeneration::query()->create([
            'user_id' => $user->id,
            'primary_identity_hash' => $canvasIdentity,
            'input_text' => str_repeat('x', max(1, $billableChars)),
            'speech_text' => str_repeat('x', max(1, $billableChars)),
            'source_language' => 'en',
            'target_language' => 'en',
            'translate' => false,
            'voice_name' => 'en-US-Wavenet-C',
            'voice_provider' => 'google_cloud',
            'voice_tier' => 'standard',
            'billable_chars' => $billableChars,
        ]);

        DemoGuestUsage::query()->updateOrCreate(
            ['identity_hash' => $canvasIdentity],
            [
                'link_group' => 'sg:test-demo-sync',
                'used_chars' => $billableChars,
                'last_seen_at' => now(),
            ]
        );

        DemoGuestUsage::query()->updateOrCreate(
            ['identity_hash' => $webglIdentity],
            [
                'link_group' => 'sg:test-demo-sync',
                'used_chars' => $billableChars,
                'last_seen_at' => now(),
            ]
        );

        DemoIdentityLink::query()->create([
            'identity_hash' => $canvasIdentity,
            'link_group' => 'sg:test-demo-sync',
            'identity_type' => 'canvas',
            'confidence' => 1.0,
        ]);

        DemoIdentityLink::query()->create([
            'identity_hash' => $webglIdentity,
            'link_group' => 'sg:test-demo-sync',
            'identity_type' => 'webgl',
            'confidence' => 1.0,
        ]);
    }
}
