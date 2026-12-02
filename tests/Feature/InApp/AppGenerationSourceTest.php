<?php

namespace Tests\Feature\InApp;

use App\Models\AudioGeneration;
use App\Support\GenerationSource;
use App\Support\InApp\InApp;
use App\Support\VoiceCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\InteractsWithDeveloperApi;
use Tests\TestCase;

/**
 * A voice made in the studio inside an app is recorded as that app's ("Android app" or
 * "iPhone app" in the admin), not as the website's studio; a demo voice keeps the same.
 */
class AppGenerationSourceTest extends TestCase
{
    use InteractsWithDeveloperApi;
    use RefreshDatabase;

    private const APP_UA = 'Mozilla/5.0 (Linux; Android 14; SM-A546E Build/UP1A; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/130.0.0.0 Mobile Safari/537.36 ListenApp/1.0.0';

    private const IPHONE_APP_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 ListenApp/1.0.0 (iOS)';

    private const BROWSER_UA = 'Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpDeveloperApi();
    }

    public function test_a_voice_made_in_the_app_is_recorded_as_the_apps_and_one_made_on_the_website_as_the_studios(): void
    {
        $member = $this->apiMember($this->apiPlan(['max_chars_per_request' => 1000]));
        $voiceKey = VoiceCatalog::keyFromId((int) $this->premiumVoice()->id);
        $source = function (array $headers, array $cookies = []) use ($member, $voiceKey): ?string {
            $this->actingAs($member)->withHeaders($headers)->withCredentials()->withUnencryptedCookies($cookies)->postJsonLocalizedRoute('dashboard.queue', [
                'content' => 'Hello from the studio.',
                'target_language' => 'en',
                'voice_tier' => 'hd',
                'voice_key' => $voiceKey,
            ])->assertOk();
            $this->flushHeaders();
            $this->defaultCookies = [];
            $this->unencryptedCookies = [];

            return AudioGeneration::query()->where('user_id', $member->id)->latest('id')->firstOrFail()->textItem?->source_type;
        };

        $this->assertSame(GenerationSource::APP, $source(['User-Agent' => self::APP_UA]));
        // A request of the app's that does not carry its name is still the app's (InApp::COOKIE).
        $this->assertSame(GenerationSource::APP, $source(['User-Agent' => self::BROWSER_UA], [InApp::COOKIE => '1']));
        $this->assertSame(GenerationSource::STUDIO, $source(['User-Agent' => self::BROWSER_UA]));
        // The iPhone app is its own source, by its name or by its cookie (it asks first whether
        // text may go to the AI provider: this member has agreed).
        $member->forceFill([\App\Support\InApp\AiConsent::COLUMN => now()])->save();
        $this->assertSame(GenerationSource::APP_IOS, $source(['User-Agent' => self::IPHONE_APP_UA]));
        $this->assertSame(GenerationSource::APP_IOS, $source(['User-Agent' => self::BROWSER_UA], [InApp::COOKIE => InApp::COOKIE_IOS]));
    }

    public function test_a_demo_voice_is_told_apart_by_app_too(): void
    {
        $request = fn (string $ua) => \Illuminate\Http\Request::create('/en/demo', 'POST', server: ['HTTP_USER_AGENT' => $ua]);
        $this->assertSame(GenerationSource::APP_IOS, GenerationSource::studio($request(self::IPHONE_APP_UA)));
        $this->assertSame(GenerationSource::APP, GenerationSource::studio($request(self::APP_UA)));
        $this->assertSame(GenerationSource::STUDIO, GenerationSource::studio($request(self::BROWSER_UA)));
        $this->assertSame('iPhone app', GenerationSource::demoLabel(GenerationSource::APP_IOS));
        $this->assertSame('Android app', GenerationSource::demoLabel(GenerationSource::APP));
        $this->assertSame('Website', GenerationSource::demoLabel(GenerationSource::STUDIO));
        $this->assertSame('Not recorded', GenerationSource::demoLabel(null));
        // The demo saves it with the voice.
        $this->assertStringContainsString("'made_in' => \\App\\Support\\GenerationSource::studio(\$request)", (string) file_get_contents(app_path('Http/Controllers/HomeController.php')));
    }

    public function test_the_admin_names_the_app_as_its_own_source(): void
    {
        $this->assertSame('Android app', GenerationSource::label(GenerationSource::APP));
        $this->assertSame('iPhone app', GenerationSource::label(GenerationSource::APP_IOS));
        $this->assertArrayHasKey(GenerationSource::APP_IOS, GenerationSource::labels());
        $this->assertTrue(GenerationSource::isStudio(GenerationSource::APP_IOS));
        $this->assertSame('Studio', GenerationSource::label(GenerationSource::STUDIO));
        $this->assertArrayHasKey(GenerationSource::APP, GenerationSource::labels(), 'the admin can filter by it');
        $this->assertTrue(GenerationSource::isStudio(GenerationSource::APP));
        $this->assertFalse(GenerationSource::isStudio(GenerationSource::EXTENSION));
    }
}
