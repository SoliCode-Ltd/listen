<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\TextItem;
use App\Models\User;
use App\Support\CreditPeriod;
use App\Support\CreditUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Where the credits went, in the studio's overview and on the Agents page, read from what was charged. */
class UsagePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_shows_where_the_credits_went_by_kind_and_item(): void
    {
        $plan = Plan::factory()->create(['slug' => 'pro-u', 'price_cents' => 4900, 'monthly_chars' => 4000000, 'agents_enabled' => true]);
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        $text = new TextItem();
        $text->forceFill(['user_id' => $user->id, 'source_type' => 'dashboard', 'title' => 'Friday offer', 'content' => 'Hello', 'status' => 'done', 'received_at' => now()])->save();
        $audio = new AudioGeneration();
        $audio->forceFill(['user_id' => $user->id, 'text_item_id' => $text->id, 'input_text' => 'Hello', 'target_language' => 'en', 'status' => 'done', 'billable_chars' => 12600, 'duration_seconds' => 840])->save();
        // A failed one used nothing and is not listed.
        $failed = new AudioGeneration();
        $failed->forceFill(['user_id' => $user->id, 'input_text' => 'Hi', 'target_language' => 'en', 'status' => 'failed', 'billable_chars' => 999])->save();

        $agent = Agent::create(['user_id' => $user->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare', 'language' => 'ar', 'status' => Agent::LIVE]);
        $call = new AgentConversation();
        $call->forceFill(['agent_id' => $agent->id, 'user_id' => $user->id, 'channel' => 'widget', 'status' => 'ended', 'free' => false,
            'started_at' => now()->subMinutes(5), 'settled_at' => now(), 'billed_seconds' => 187, 'credits' => 25300, 'transcript' => [],
            'public_id' => 'cnv_'.Str::random(20), 'call_key_hash' => hash('sha256', 'k')])->save();
        // A free test call used nothing and is not listed.
        $test = new AgentConversation();
        $test->forceFill(['agent_id' => $agent->id, 'user_id' => $user->id, 'channel' => 'test', 'status' => 'ended', 'free' => true,
            'started_at' => now()->subMinutes(2), 'settled_at' => now(), 'billed_seconds' => 60, 'credits' => 0, 'transcript' => [],
            'public_id' => 'cnv_'.Str::random(20), 'call_key_hash' => hash('sha256', 't')])->save();

        // In the studio's overview and on the Agents page: the same credits pay for both.
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach (['dashboard', 'voice-agents.index'] as $route) {
                $this->actingAs($user)->getLocalizedRoute($route)->assertOk()
                    ->assertSee('id="usage-breakdown"', false)
                    ->assertSee(__('usage.where'))
                    ->assertSee(__('usage.kinds.studio'))->assertSee(__('usage.kinds.agent'))
                    ->assertSee('Friday offer')->assertSee(__('usage.call_with', ['name' => 'Sara']))
                    ->assertSee('12,600')->assertSee('25,300')->assertSee('14:00')
                    ->assertDontSee('<b>999</b>', false);
            }
        }
        $usage = \App\Support\CreditUsage::for($user);
        $this->assertSame(12600, $usage['parts']['studio']['credits']);
        $this->assertSame(25300, $usage['parts']['agent']['credits']);
        $this->assertCount(2, $usage['items']);
    }

    public function test_it_opens_from_its_link_and_stays_out_of_the_way_until_then(): void
    {
        // Nothing used yet: no section and no link to it.
        $user = User::factory()->create();
        $this->actingAs($user)->getLocalizedRoute('dashboard')->assertOk()
            ->assertDontSee('href="#usage-breakdown"', false)->assertDontSee('id="usage-breakdown"', false)
            // The link waits, hidden and leading nowhere: a first voice brings the section and it together.
            ->assertSee('<a class="usage-chip usage-chip-link"  hidden  data-usage-jump>', false)
            ->assertSee('<div class="us-place" data-usage-box></div>', false);
        $this->getJson($this->localizedRoute('dashboard.usage-breakdown'))->assertOk()->assertExactJson(['ok' => true, 'html' => '']);

        // Once something was used: the link by the credits, and the section closed until it is chosen.
        $text = new TextItem();
        $text->forceFill(['user_id' => $user->id, 'source_type' => 'dashboard', 'title' => 'Hello', 'content' => 'Hello', 'status' => 'done', 'received_at' => now()])->save();
        $audio = new AudioGeneration();
        $audio->forceFill(['user_id' => $user->id, 'text_item_id' => $text->id, 'input_text' => 'Hello', 'target_language' => 'en', 'status' => 'done', 'billable_chars' => 900, 'duration_seconds' => 60])->save();
        $this->actingAs($user)->getLocalizedRoute('dashboard')->assertOk()
            ->assertSee('href="#usage-breakdown"', false)
            ->assertSee('id="usage-breakdown" aria-labelledby="us-where" hidden data-usage-breakdown', false);
    }

    public function test_the_studio_reads_it_again_after_a_voice_exactly_as_the_page_shows_it(): void
    {
        $plan = Plan::factory()->create(['slug' => 'pro-u', 'price_cents' => 4900, 'monthly_chars' => 40000]);
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);
        $voice = function (string $title, int $seconds) use ($user): AudioGeneration {
            $text = new TextItem();
            $text->forceFill(['user_id' => $user->id, 'source_type' => 'dashboard', 'title' => $title, 'content' => 'Hello', 'status' => 'done', 'received_at' => now()])->save();
            $audio = new AudioGeneration();
            $audio->forceFill(['user_id' => $user->id, 'text_item_id' => $text->id, 'input_text' => 'Hello', 'target_language' => 'en', 'status' => 'done', 'billable_chars' => 5, 'duration_seconds' => $seconds])->save();
            CreditPeriod::counter((int) $user->id)->increment('total_chars', $seconds * 15);

            return $audio;
        };
        $voice('First <b>one</b>', 60);

        $phones = ['browser' => [], 'Android app' => ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.0.0'], 'iPhone app' => ['User-Agent' => 'Mozilla/5.0 (iPhone) ListenApp/1.0.0 (iOS)']];
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach ($phones as $where => $headers) {
                $page = (string) $this->actingAs($user)->withHeaders($headers)->getLocalizedRoute('dashboard')->assertOk()->getContent();
                $again = $this->withHeaders($headers)->getJson($this->localizedRoute('dashboard.usage-breakdown'))->assertOk();
                $html = (string) $again->json('html');
                $this->assertStringStartsWith('<section class="us us-embed" id="usage-breakdown"', $html);
                $this->assertStringContainsString('<div class="us-place" data-usage-box>'.$html, $page, "$where, $locale: the same section, to the letter");
                $this->assertStringContainsString('no-store', (string) $again->headers->get('Cache-Control'));
                $this->assertStringNotContainsString('<script', $html);
                $this->flushHeaders();
            }
        }

        // One more voice: it is there with its credits, and what is left has gone down with it.
        app()->setLocale('en');
        $second = $voice('Second one', 100);
        $html = (string) $this->getJson($this->localizedRoute('dashboard.usage-breakdown'))->assertOk()->json('html');
        $this->assertStringContainsString('Second one', $html);
        $this->assertStringContainsString('First &lt;b&gt;one&lt;/b&gt;', $html);
        $this->assertStringContainsString('<b>2,400</b>', $html);
        $this->assertStringContainsString(__('usage.left').' <b>37,600</b>', $html);

        // A deleted voice leaves the list, and its credits stay counted; someone else's never was in it.
        $second->delete();
        $html = (string) $this->getJson($this->localizedRoute('dashboard.usage-breakdown'))->json('html');
        $this->assertStringNotContainsString('Second one', $html);
        $this->assertStringContainsString(__('usage.kinds.other').' <b>1,500</b>', $html);
        $this->actingAs(User::factory()->create())->getJson($this->localizedRoute('dashboard.usage-breakdown'))->assertOk()->assertJsonPath('html', '');
    }

    public function test_a_voice_counts_the_credits_its_audio_took_not_the_letters_of_its_text(): void
    {
        $plan = Plan::factory()->create(['slug' => 'pro-u', 'price_cents' => 4900, 'monthly_chars' => 40000]);
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);
        // 500 letters that make 56 seconds: 840 credits, 15 for each second.
        (new AudioGeneration())->forceFill(['user_id' => $user->id, 'input_text' => str_repeat('a', 500), 'target_language' => 'ar', 'status' => 'done', 'billable_chars' => 500, 'duration_seconds' => 56])->save();
        CreditPeriod::counter((int) $user->id)->increment('total_chars', 840);

        $usage = CreditUsage::for($user);
        $this->assertSame([840, 840, 39160], [$usage['parts']['studio']['credits'], $usage['items'][0]['credits'], $usage['left']]);
        $this->assertSame(0, $usage['parts']['other']['credits']);
        app()->setLocale('en');
        $this->actingAs($user)->getLocalizedRoute('dashboard')->assertOk()->assertDontSee(__('usage.kind_detail.other'));

        // A design and the like have no item: one line of their own, so the parts come to what was used.
        CreditPeriod::counter((int) $user->id)->increment('total_chars', 300);
        $usage = CreditUsage::for($user);
        $this->assertSame([300, 1140, 38860], [$usage['parts']['other']['credits'], array_sum(array_column($usage['parts'], 'credits')), $usage['left']]);
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->getLocalizedRoute('dashboard')->assertOk()
                ->assertSee(__('usage.kinds.other').' <b>300</b>', false)->assertSee(__('usage.kind_detail.other'));
        }
    }

    public function test_with_more_items_than_it_lists_the_sums_are_of_them_all(): void
    {
        $user = User::factory()->create();
        $row = ['user_id' => $user->id, 'input_text' => 'Hello', 'target_language' => 'en', 'status' => 'done', 'billable_chars' => 5, 'duration_seconds' => 2, 'created_at' => now(), 'updated_at' => now()];
        AudioGeneration::query()->insert(array_fill(0, 70, $row));
        $sara = Agent::create(['user_id' => $user->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare', 'language' => 'ar', 'status' => Agent::LIVE]);
        $raed = Agent::create(['user_id' => $user->id, 'name' => 'Raed', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare', 'language' => 'ar', 'status' => Agent::LIVE]);
        $talk = fn (Agent $agent, string $channel, int $credits, int $seconds, ?array $usage) => (new AgentConversation())->forceFill([
            'agent_id' => $agent->id, 'user_id' => $user->id, 'channel' => $channel, 'status' => 'ended', 'free' => false, 'started_at' => now(), 'settled_at' => now(),
            'billed_seconds' => $seconds, 'credits' => $credits, 'transcript' => [], 'usage' => $usage, 'public_id' => 'cnv_'.Str::random(20), 'call_key_hash' => hash('sha256', Str::random())])->save();
        for ($i = 0; $i < 65; $i++) {
            $talk($sara, 'widget', 100, 6, null);
        }
        $talk($raed, 'widget', 9000, 500, ['input' => 5]);
        $talk($sara, 'chat', 270, 0, ['replies' => 4, 'unsent' => 1]);
        $talk($raed, 'chat', 180, 0, ['replies' => 2]);
        $raed->delete();
        CreditPeriod::counter((int) $user->id)->increment('total_chars', 70 * 30 + 6500 + 9000 + 450 + 40);

        $usage = CreditUsage::for($user);
        $this->assertSame([
            'studio' => ['credits' => 2100, 'seconds' => 140, 'count' => 70, 'replies' => 0],
            'agent' => ['credits' => 15500, 'seconds' => 890, 'count' => 66, 'replies' => 0],
            'chat' => ['credits' => 450, 'seconds' => 0, 'count' => 2, 'replies' => 5],
            'other' => ['credits' => 40, 'seconds' => 0, 'count' => 1, 'replies' => 0],
        ], array_intersect_key($usage['parts'], array_flip(['studio', 'agent', 'chat', 'other'])));
        // A deleted agent keeps its name.
        $this->assertSame([['name' => 'Raed', 'credits' => 9000, 'seconds' => 500, 'count' => 1], ['name' => 'Sara', 'credits' => 6500, 'seconds' => 390, 'count' => 65]], $usage['agents']);
        $this->assertCount(CreditUsage::ITEMS, $usage['items']);
    }

    public function test_it_is_read_again_only_by_a_signed_in_member(): void
    {
        $this->getJson($this->localizedRoute('dashboard.usage-breakdown'))->assertUnauthorized();
    }
}
