<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An agent's link page (/talk/{slug}) is public, and its business name is chosen by the
 * member. A name written to end a script tag must stay plain text on that page, in Arabic
 * and in English, while the page's search data still reads the name as it was typed.
 */
class AgentTalkPageScriptTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '</script><script>alert(1)</script>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini_tts.api_key' => 'test-key']);
        Plan::factory()->free()->create();
    }

    private function agent(string $language): Agent
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd',
            'agents_enabled' => true, 'agent_concurrent_calls' => 20]);
        $owner = User::factory()->create();
        Subscription::create(['user_id' => $owner->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return Agent::create([
            'user_id' => $owner->id, 'name' => self::NAME, 'business_name' => self::NAME, 'business_type' => 'healthcare',
            'jobs' => ['answer'], 'language' => $language, 'dialect' => $language === 'en' ? 'en-US' : 'ar-EG',
            'live_voice' => 'Achernar', 'status' => Agent::LIVE, 'max_call_seconds' => 600,
        ]);
    }

    public function test_a_business_name_cannot_end_a_script_tag_on_the_link_page(): void
    {
        foreach (['ar', 'en'] as $language) {
            $agent = $this->agent($language);
            $html = (string) $this->get('/talk/'.$agent->mainWidget()->slug)->assertOk()->getContent();

            $this->assertStringNotContainsString('</script><script>alert(1)', $html, $language);

            // The search data is still there and still gives the name exactly as typed.
            $this->assertSame(1, preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $match), $language);
            $data = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
            $names = array_column($data['@graph'], 'name');
            $this->assertNotEmpty(array_filter($names, fn ($name) => is_string($name) && str_contains($name, self::NAME)), $language);
        }
    }
}
