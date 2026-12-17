<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\Voice;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\HouseAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What Listen's own agents know is rewritten every hour from the plans and features as they are
 * (agents:house --knowledge), with the owner's corrections kept, and nothing else of theirs
 * touched; all of it goes into their calls, while a member's agent keeps its own limit.
 */
class HouseKnowledgeRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini_tts.api_key' => 'test-key']);
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/house-key'])]);
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'monthly_chars' => 180000, 'is_active' => true]);
        Voice::query()->create(['language' => 'ar', 'gender' => 'female', 'tier' => 'hd', 'display_name' => 'Sumaya', 'dialect' => 'ar-EG',
            'internal_voice_id' => 'ar-Gemini-HD-Achernar', 'provider' => 'gemini', 'provider_voice_id' => 'Achernar', 'is_active' => true]);
        User::factory()->create(['is_admin' => true]);
    }

    private function house(string $language): Agent
    {
        return Agent::query()->where('public_id', json_decode((string) SiteSetting::get(HouseAgent::SETTING), true)[$language]['agent'])->firstOrFail();
    }

    public function test_a_price_change_reaches_what_they_know_within_the_hour_and_nothing_else_changes(): void
    {
        $this->artisan('agents:house')->assertSuccessful();
        $en = $this->house('en');
        $en->update(['status' => Agent::PAUSED, 'name' => 'Nora', 'first_message' => 'Hello from Nora.']);
        $widget = $en->mainWidget();
        $widget->forceFill(['enabled' => false])->save();

        Plan::query()->where('slug', 'creator')->update(['price_cents' => 2500]);
        $this->artisan('agents:house --knowledge')->assertSuccessful();

        $en->refresh();
        $this->assertStringContainsString('$25 a month', $en->knowledge);
        $this->assertStringNotContainsString('$22 a month', $en->knowledge);
        // Its state, words and call button are the owner's: untouched.
        $this->assertSame(Agent::PAUSED, $en->status);
        $this->assertSame('Nora', $en->name);
        $this->assertSame('Hello from Nora.', $en->first_message);
        $this->assertFalse((bool) $en->mainWidget()->enabled);
    }

    public function test_the_owners_corrections_are_kept_when_the_guide_is_rewritten(): void
    {
        $this->artisan('agents:house')->assertSuccessful();
        $ar = $this->house('ar');
        $ar->update(['knowledge' => $ar->knowledge."\n\n# Corrected by the owner\nQ: فيه خصم للطلبة؟\nA: لا."]);

        $this->artisan('agents:house --knowledge')->assertSuccessful();
        $this->assertStringEndsWith("# Corrected by the owner\nQ: فيه خصم للطلبة؟\nA: لا.", $this->house('ar')->knowledge);
        $this->assertSame(1, substr_count($this->house('ar')->knowledge, '# Corrected by the owner'));

        // The whole set-up keeps them too.
        $this->artisan('agents:house')->assertSuccessful();
        $this->assertStringEndsWith("# Corrected by the owner\nQ: فيه خصم للطلبة؟\nA: لا.", $this->house('ar')->knowledge);
        $this->assertSame(1, substr_count($this->house('ar')->knowledge, '# Corrected by the owner'));
    }

    public function test_agents_taken_off_the_pages_or_never_set_up_stay_as_they_are(): void
    {
        // Never set up: the hourly run makes none.
        $this->artisan('agents:house --knowledge')->assertSuccessful();
        $this->assertSame(0, Agent::query()->count());

        $this->artisan('agents:house')->assertSuccessful();
        $this->artisan('agents:house --off')->assertSuccessful();
        $this->artisan('agents:house --knowledge')->assertSuccessful();
        $this->assertNull(HouseAgent::for('ar'));
        $this->assertNull(HouseAgent::for('en'));

        // Deleted: not brought back.
        $this->artisan('agents:house')->assertSuccessful();
        $ar = $this->house('ar');
        $ar->delete();
        $this->artisan('agents:house --knowledge')->assertSuccessful();
        $this->assertTrue(Agent::withTrashed()->find($ar->id)->trashed());
    }

    public function test_a_guide_read_only_in_part_is_not_saved_over_the_whole_one(): void
    {
        $this->artisan('agents:house')->assertSuccessful();
        $en = $this->house('en');
        $whole = $en->knowledge."\n\n# More\n".str_repeat('A fact that is true. ', 400);
        $en->update(['knowledge' => $whole]);

        $this->artisan('agents:house --knowledge')->assertSuccessful();
        $this->assertSame($whole, $en->fresh()->knowledge, 'a guide far shorter than the saved one looks like a failed read');
    }

    public function test_all_of_their_guide_goes_into_a_call_and_a_members_agent_keeps_its_limit(): void
    {
        $this->artisan('agents:house')->assertSuccessful();
        $en = $this->house('en');
        $this->assertSame(HouseAgent::MAX_KNOWLEDGE_CHARS, AgentInstructions::knowledgeLimit($en));
        $long = str_repeat('x', AgentInstructions::MAX_KNOWLEDGE_CHARS).'THE-LAST-FACT';
        $en->knowledge = $long;
        $this->assertStringContainsString('THE-LAST-FACT', AgentInstructions::build($en));
        $this->assertStringContainsString('# Questions about using Listen', AgentInstructions::build($en));
        $this->assertStringContainsString('# Questions about using Listen', AgentInstructions::build($en, chat: true));

        $member = Agent::create(['user_id' => User::factory()->create()->id, 'name' => 'Fatima', 'business_name' => 'Riyadh Dental', 'business_type' => 'healthcare',
            'jobs' => ['answer'], 'language' => 'en', 'live_voice' => 'Achernar', 'knowledge' => $long]);
        $this->assertSame(AgentInstructions::MAX_KNOWLEDGE_CHARS, AgentInstructions::knowledgeLimit($member));
        $this->assertStringNotContainsString('THE-LAST-FACT', AgentInstructions::build($member));
        $this->assertStringNotContainsString('# Questions about using Listen', AgentInstructions::build($member));
    }
}
