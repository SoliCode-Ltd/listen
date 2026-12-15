<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AgentSource;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\Voice;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\AgentLookup;
use App\Support\Agents\HouseAgent;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Once;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Listen's own agents may tell anything the website shows, naming what it names as their facts
 * write it, and never the AI models or the technology behind Listen (CLAUDE.md, twelfth exception):
 * WhatsApp for agents in each conversation only while members can really connect a number and
 * never inside the apps, how to connect Listen in the AI apps the developers page names, the rule
 * on names in every conversation, and Listen's new words given to the agents that still have its
 * earlier ones.
 */
class HouseNamesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.gemini_tts.api_key' => 'test-key']);
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/house-key'])]);
        Plan::query()->update(['is_active' => false]);
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        foreach ([['starter', 'Starter', 'المبتدئة', 1900, false], ['pro', 'Pro', 'الاحترافية', 4500, true]] as [$slug, $en, $ar, $cents, $agents]) {
            $plan = Plan::query()->firstWhere('slug', $slug) ?? Plan::factory()->create(['slug' => $slug]);
            $plan->forceFill(['name' => $en, 'name_en' => $en, 'name_ar' => $ar, 'price_cents' => $cents, 'voice_tier' => 'hd', 'monthly_chars' => 500000,
                'is_active' => true, 'agents_enabled' => $agents, 'agent_concurrent_calls' => 5])->save();
        }
        Voice::query()->create(['language' => 'ar', 'gender' => 'female', 'tier' => 'hd', 'display_name' => 'Sumaya', 'dialect' => 'ar-EG',
            'internal_voice_id' => 'ar-Gemini-HD-Achernar', 'provider' => 'gemini', 'provider_voice_id' => 'Achernar', 'is_active' => true]);
        User::factory()->create(['is_admin' => true]);
        SiteSetting::set('agents_audience', AgentAccess::AUDIENCE_EVERYONE, 'agents');
        SiteSetting::set('agents_chat_credits_per_reply', '70', 'agents');
        SiteSetting::flushGroupCache('agents');
    }

    /** What lets members connect a number: the sign-up keys, and "Who can use it" set to all members. */
    private function openWhatsApp(): void
    {
        config([
            'services.whatsapp.app_secret' => 'test-app-secret',
            'services.whatsapp.app_id' => '1219472326999392',
            'services.whatsapp.signup_config_id' => '884412093551207',
        ]);
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::MEMBERS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        Once::flush();
    }

    private function house(string $language): Agent
    {
        return Agent::query()->where('public_id', json_decode((string) SiteSetting::get(HouseAgent::SETTING), true)[$language]['agent'])->firstOrFail();
    }

    private function member(): Agent
    {
        return Agent::create(['user_id' => User::factory()->create()->id, 'name' => 'Fatima', 'business_name' => 'Riyadh Dental', 'business_type' => 'healthcare',
            'jobs' => ['answer'], 'language' => 'en', 'live_voice' => 'Achernar', 'knowledge' => 'Cleaning: 200 SAR.']);
    }

    public function test_they_tell_of_whatsapp_only_while_members_can_connect_and_never_inside_the_apps(): void
    {
        $this->artisan('agents:house')->assertSuccessful();
        $en = $this->house('en');
        $ar = $this->house('ar');

        // Members cannot connect a number yet: none of its facts, and the same answer every time.
        foreach ([AgentInstructions::build($en), AgentInstructions::build($en, true), AgentInstructions::build($ar, true)] as $instructions) {
            $this->assertStringNotContainsString('# Agents on WhatsApp (facts, true now)', $instructions);
            $this->assertDoesNotMatchRegularExpression('/whatsapp business|Connect WhatsApp/i', $instructions);
            $this->assertStringContainsString("# Agents on WhatsApp\nMembers' agents do not answer on WhatsApp at the moment.", $instructions);
        }

        $this->openWhatsApp();
        foreach (['call' => AgentInstructions::build($en), 'chat' => AgentInstructions::build($en, true)] as $kind => $instructions) {
            $this->assertStringContainsString('# Agents on WhatsApp (facts, true now)', $instructions, $kind);
            $this->assertStringContainsString('Your Listen agent answers the messages customers send to your WhatsApp Business number', $instructions, $kind);
            $this->assertStringContainsString('1. Press “Connect WhatsApp” on your agent\'s page.', $instructions, $kind);
            $this->assertStringContainsString('From 70 credits a reply', $instructions, $kind);
            $this->assertStringContainsString('It works with every plan that has agents: the Pro plan.', $instructions, $kind);
            // Its page by name, never its address: Listen's agents write no link of their own.
            $this->assertStringContainsString('All of it is on the "AI agent for WhatsApp" page of Listen\'s website.', $instructions, $kind);
            $this->assertStringNotContainsString('/whatsapp-ai-agent', $instructions, $kind);
            $this->assertStringContainsString("not about you or Listen's own help, which is as the facts say", $instructions, $kind);
            $this->assertStringNotContainsString('do not answer on WhatsApp at the moment', $instructions, $kind);
            if ($kind === 'chat') {
                // Before the date and time that close the chat's instructions, so the rest stays the same all day.
                $this->assertLessThan(strrpos($instructions, '# Today'), strpos($instructions, '# Agents on WhatsApp'));
            }
        }
        $arabic = AgentInstructions::build($ar, true);
        $this->assertStringContainsString('يرد وكيلك في إسمع على الرسائل التي يرسلها عملاؤك إلى رقمك في واتساب للأعمال', $arabic);
        $this->assertStringContainsString('1. اضغط «', $arabic);
        $this->assertStringContainsString('من 70 رصيد للرد', $arabic);
        $this->assertStringContainsString('كل هذا في صفحة «وكيل ذكي على واتساب» على موقع إسمع.', $arabic);

        // Its own lines name WhatsApp, never its maker, Facebook or what Listen runs on.
        foreach (['en', 'ar'] as $language) {
            $this->assertDoesNotMatchRegularExpression('/facebook|\bmeta\b|فيسبوك|ميتا|gemini|google|جيميني|جوجل/iu', HouseAgent::whatsApp($language), $language);
        }
        // Its saved facts stay without it: they could be an hour behind.
        $this->assertStringNotContainsString('Connect WhatsApp', (string) $en->knowledge);

        // A member's own agent is not told of it.
        $this->assertStringNotContainsString('# Agents on WhatsApp', AgentInstructions::build($this->member(), true));

        // Inside the apps, as on the pages there, not a word of it, open or not.
        request()->attributes->set('in_app', true);
        $this->assertStringNotContainsString('# Agents on WhatsApp', AgentInstructions::build($en, true));
        $this->assertStringNotContainsString('WhatsApp at the moment', AgentInstructions::build($en, true));
        request()->attributes->set('in_app', false);

        // Gone again once members cannot connect a number.
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::ADMINS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        Once::flush();
        $closed = AgentInstructions::build($en, true);
        $this->assertStringNotContainsString('# Agents on WhatsApp (facts, true now)', $closed);
        $this->assertStringContainsString("Members' agents do not answer on WhatsApp at the moment.", $closed);
        request()->attributes->set('in_app', true);
        $this->assertStringNotContainsString('WhatsApp at the moment', AgentInstructions::build($en, true));
        request()->attributes->set('in_app', false);
    }

    public function test_they_look_up_their_website_without_what_names_others_or_tells_of_whatsapp(): void
    {
        foreach (['https://listenai.studio/elevenlabs-alternative', 'https://listenai.studio/ar/elevenlabs-alternative/', 'https://listenai.studio/en/claude-text-to-speech',
            'https://listenai.studio/whatsapp-ai-agent?ref=x', 'https://listenai.studio/AR/WhatsApp-AI-Agent'] as $url) {
            $this->assertTrue(HouseAgent::keptFromLookUp($url), $url);
        }
        foreach (['https://listenai.studio/', 'https://listenai.studio/pricing', 'https://listenai.studio/ar/voice-agents', 'https://listenai.studio/blog/whatsapp-ai-agent-tips',
            'https://listenai.studio/developers'] as $url) {
            $this->assertFalse(HouseAgent::keptFromLookUp($url), $url);
        }

        $this->artisan('agents:house')->assertSuccessful();
        $house = $this->house('en');
        $member = $this->member();
        foreach ([$house, $member] as $agent) {
            foreach ([['Pricing', '/pricing', 'Plans and prices: the Pro plan has voice agents.'], ['Compare prices', '/elevenlabs-alternative', 'Plans and prices beside another company: its monthly prices.'],
                ['AI agent for WhatsApp', '/whatsapp-ai-agent', 'Plans and prices for agents on WhatsApp.']] as [$title, $path, $content]) {
                AgentSource::create(['agent_id' => $agent->id, 'kind' => AgentSource::PAGE, 'title' => $title, 'url' => 'https://listenai.studio'.$path,
                    'content' => $content, 'chars' => mb_strlen($content), 'status' => AgentSource::READY, 'read_at' => now()]);
            }
        }

        // Listen's own agent finds the pricing page only; a member's agent keeps every page of its own website.
        $this->assertSame(['Pricing'], array_values(array_unique(array_column(AgentLookup::search($house, 'plans prices'), 'page'))));
        $this->assertEqualsCanonicalizing(['Pricing', 'Compare prices', 'AI agent for WhatsApp'], array_values(array_unique(array_column(AgentLookup::search($member, 'plans prices'), 'page'))));

        // On the pages it does read, the lines that name what the site names only on its own narrow
        // page (Claude on the developers page, Microsoft Clarity in the policies) are left out for it.
        foreach ([$house, $member] as $agent) {
            foreach ([['Privacy policy', '/privacy-policy', "Visit recordings: we keep recordings of visits to the public pages.\nWe use Microsoft Clarity to see visit recordings of how visitors use our public pages.\nTurn visit recordings off for this browser."],
                ['Developers', '/developers', "Connect in Claude: open Customize, then Connectors, to add Listen.\nAI apps can connect to Listen with your Listen account."]] as [$title, $path, $content]) {
                AgentSource::create(['agent_id' => $agent->id, 'kind' => AgentSource::PAGE, 'title' => $title, 'url' => 'https://listenai.studio'.$path,
                    'content' => $content, 'chars' => mb_strlen($content), 'status' => AgentSource::READY, 'read_at' => now()]);
            }
        }
        $houseSaw = implode("\n", array_column(array_merge(AgentLookup::search($house, 'visit recordings'), AgentLookup::search($house, 'connect AI apps Claude')), 'text'));
        $this->assertStringContainsString('Turn visit recordings off for this browser.', $houseSaw);
        $this->assertStringContainsString('AI apps can connect to Listen', $houseSaw);
        $this->assertDoesNotMatchRegularExpression('/microsoft|clarity|claude/i', $houseSaw);
        $memberSaw = implode("\n", array_column(array_merge(AgentLookup::search($member, 'visit recordings'), AgentLookup::search($member, 'connect AI apps Claude')), 'text'));
        $this->assertStringContainsString('Microsoft Clarity', $memberSaw);
        $this->assertStringContainsString('Connect in Claude', $memberSaw);

        // Its own facts keep what the site names everywhere: the ways to pay and the stores.
        $this->assertSame("Pay by card, Apple Pay or Google Pay.\nThe Android app is on Google Play.", HouseAgent::withoutNarrowNames("Pay by card, Apple Pay or Google Pay.\nThe voices run on Gemini.\nThe Android app is on Google Play.\nأسعارنا أقل من إليفن لابز."));
    }

    /**
     * Asked how to connect Listen in an AI app, they tell it in the developers page's own words,
     * naming the apps that page names (CLAUDE.md, twelfth exception): only as places to use Listen,
     * never their makers, never as what Listen or they run on, and never inside the apps.
     */
    public function test_they_tell_how_to_connect_listen_in_the_ai_apps_the_developers_page_names(): void
    {
        $this->artisan('agents:house')->assertSuccessful();
        $address = url('/mcp');
        $expected = [
            'en' => ['Connect in Claude.', 'Connect in ChatGPT.', 'open Customize, then Connectors', 'then Add custom MCP server', 'In Claude Code:',
                'claude mcp add --transport http listen '.$address, 'All of it is on the developers page of Listen\'s website, under "AI apps (MCP)".'],
            'ar' => ['الربط في Claude.', 'الربط في ChatGPT.', 'إضافة موصّل مخصص (Add custom connector)', 'إضافة خادم MCP مخصص (Add custom MCP server)',
                'claude mcp add --transport http listen '.$address, 'كل هذا في صفحة المطورين على موقع إسمع'],
        ];
        foreach ($expected as $language => $phrases) {
            $house = $this->house($language);
            $facts = HouseAgent::aiApps($language);
            // The page's own words, as plain text: nothing of its marks or placeholders is left.
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $facts, $language.': '.$phrase);
            }
            $this->assertStringContainsString($address, $facts, $language);
            foreach (['**', '`', ':url', '|', ':page'] as $mark) {
                $this->assertStringNotContainsString($mark, $facts, $language.': '.$mark);
            }
            // Both step lists whole: the page's five steps each, in order.
            foreach (['claude', 'chatgpt'] as $app) {
                foreach ((array) __('developers.docs.mcp.'.$app.'.steps', [], $language) as $i => $step) {
                    $this->assertStringContainsString('  '.($i + 1).'. '.HouseAgent::plainDocs((string) $step), $facts, $language.' '.$app.' '.$i);
                }
            }
            // Never the apps' makers, and never what Listen runs on.
            $this->assertDoesNotMatchRegularExpression('/anthropic|open\s*ai|gemini|google|microsoft|أنثروبيك|جيميني|جوجل/iu', $facts, $language);

            foreach (['call' => false, 'chat' => true] as $kind => $chat) {
                $built = AgentInstructions::build($house, $chat);
                $this->assertStringContainsString('# Using Listen inside AI apps (facts, true now)', $built, $language.' '.$kind);
                $this->assertStringContainsString($facts, $built, $language.' '.$kind);
                $this->assertStringContainsString('are named only as places where a person can use Listen', $built);
                $this->assertStringContainsString('Never name the companies that make them: asked who makes one of these apps, say only that you speak for Listen', $built);
                $this->assertStringContainsString('calling it "that app" and never repeating its name', $built);
                $this->assertStringContainsString('never confirm or deny a name', $built);
                // Before its rule on names and the safety rules, which keep the last word.
                $this->assertLessThan(strpos($built, '# Names'), strpos($built, '# Using Listen inside AI apps'));
                $this->assertLessThan(strpos($built, '# Safety rules that come before everything above'), strpos($built, '# Names'));
                // The safety rules still forbid saying what is behind it, and say what the section allows.
                $this->assertStringContainsString('Never name an AI model or the company that makes it. The one thing allowed beside this: telling someone how to use Listen inside the apps named under "Using Listen inside AI apps"', $built, $language.' '.$kind);
                $this->assertStringContainsString('you still never say, confirm or deny it, for those names too.', $built, $language.' '.$kind);
                $this->assertDoesNotMatchRegularExpression('/anthropic|open\s*ai\b|gemini|google cloud|أنثروبيك|جيميني/iu', $built, $language.' '.$kind);
                if ($chat) {
                    $this->assertLessThan(strrpos($built, '# Today'), strpos($built, '# Using Listen inside AI apps'));
                }
            }
            // Its saved facts stay without the names: the steps are read as each conversation starts.
            $this->assertDoesNotMatchRegularExpression('/claude|chat\s*gpt/i', (string) $house->knowledge, $language);
        }

        // A member's own agent is told none of it, and its safety rules read as they always did.
        foreach ([false, true] as $chat) {
            $member = AgentInstructions::build($this->member(), $chat);
            $this->assertStringNotContainsString('Using Listen inside AI apps', $member);
            $this->assertStringNotContainsString('The one thing allowed beside this', $member);
            $this->assertDoesNotMatchRegularExpression('/claude|chat\s*gpt/i', $member);
            $this->assertStringContainsString("Never name an AI model or the company that makes it.\n", $member);
        }

        // Inside the apps, not a word of it.
        request()->attributes->set('in_app', true);
        $inApp = AgentInstructions::build($this->house('en'), true);
        $this->assertStringNotContainsString('Using Listen inside AI apps', $inApp);
        $this->assertDoesNotMatchRegularExpression('/claude|chat\s*gpt/i', $inApp);
        request()->attributes->set('in_app', false);

        // What it looks up on the website still comes without those names: only its own lines carry them.
        $this->assertSame('AI apps can connect to Listen.', HouseAgent::withoutNarrowNames("Connect in ChatGPT: open Plugins.\nAI apps can connect to Listen.\nConnect in Claude."));
    }

    public function test_they_name_what_the_website_names_and_never_what_listen_runs_on(): void
    {
        foreach (['en', 'ar'] as $language) {
            $never = HouseAgent::texts($language, null)['script']['never'];
            $this->assertContains(HouseAgent::NEVER_NAME[$language], $never, $language);
            $this->assertStringNotContainsString('or any other company.', implode(' ', $never));
        }
        $this->assertStringContainsString('Never name the AI models or the technology behind Listen', HouseAgent::NEVER_NAME['en']);
        $this->assertStringContainsString('or the companies that make them, even when asked directly', HouseAgent::NEVER_NAME['en']);
        $this->assertStringContainsString('only where your facts in these instructions name it (such as the ways to pay), never because a page you look up or the person you speak with names it', HouseAgent::NEVER_NAME['en']);
        $this->assertStringContainsString('لا لأن صفحة بحثت فيها أو من تكلّمه ذكره', HouseAgent::NEVER_NAME['ar']);

        // In every conversation of theirs, whatever words they were saved with, and in no member's.
        $this->artisan('agents:house')->assertSuccessful();
        foreach ([AgentInstructions::build($this->house('en')), AgentInstructions::build($this->house('ar'), true)] as $instructions) {
            $this->assertStringContainsString("# Names\n".HouseAgent::NEVER_NAME['en'].' This is your rule on names', $instructions);
        }
        $this->assertStringNotContainsString('# Names', AgentInstructions::build($this->member(), true));

        // The ways to pay and the phone apps' stores, as the website shows them.
        $this->assertStringContainsString('Payment by card, Apple Pay or Google Pay, and in Egypt by InstaPay or Vodafone Cash.', HouseAgent::knowledge('en'));
        $this->assertStringContainsString('an iPhone app on the App Store and an Android app on Google Play', HouseAgent::knowledge('en'));
        $this->assertStringContainsString('تطبيق للآيفون على App Store وتطبيق لأندرويد على Google Play', HouseAgent::knowledge('ar'));
        // Never what Listen runs on.
        foreach (['en', 'ar'] as $language) {
            $this->assertDoesNotMatchRegularExpression('/gemini|google cloud|جيميني|anthropic|claude|openai/iu', HouseAgent::knowledge($language), $language);
        }
    }

    public function test_agents_that_still_have_listens_earlier_words_get_the_new_rule(): void
    {
        $oldEn = 'Never name the companies or the technology behind Listen, or any other company.';
        $oldAr = 'لا تذكر أبدًا الشركات أو التقنيات التي يعمل بها إسمع، ولا أي شركة أخرى.';
        $this->artisan('agents:house')->assertSuccessful();

        // English: marked when the fingerprint still followed the keys' order (it no longer
        // matches), with Listen's earlier rule.
        $en = $this->house('en');
        $script = $en->script;
        $script['never'][0] = $oldEn;
        $en->script = $script;
        $en->settings = array_merge($en->settings, ['house_texts' => 'an-earlier-fingerprint']);
        $en->save();
        // Arabic: set up before the words were marked, with Listen's earlier rule.
        $ar = $this->house('ar');
        $first = HouseAgent::texts('ar', null);
        $first['script']['never'][0] = $oldAr;
        $settings = $ar->settings;
        unset($settings['house_texts']);
        $ar->forceFill(['name' => $first['name'], 'first_message' => $first['first_message'], 'script' => $first['script'], 'settings' => $settings])->save();
        $this->assertTrue(HouseAgent::textsUntouched($en->fresh()));
        $this->assertTrue(HouseAgent::textsUntouched($ar->fresh()));

        $this->artisan('agents:house --print')->expectsOutputToContain("words: Listen's")->assertSuccessful();
        $this->artisan('agents:house')->expectsOutputToContain("words: Listen's")->assertSuccessful();
        $this->assertSame(HouseAgent::NEVER_NAME['en'], $this->house('en')->script['never'][0]);
        $this->assertSame(HouseAgent::NEVER_NAME['ar'], $this->house('ar')->script['never'][0]);

        // Marked with today's fingerprint over the earlier words: still Listen's.
        $en = $this->house('en');
        $script = $en->script;
        $script['never'][0] = $oldEn;
        $en->script = $script;
        $hash = new ReflectionMethod(HouseAgent::class, 'textsHash');
        $en->settings = array_merge($en->settings, ['house_texts' => $hash->invoke(null, $en)]);
        $en->save();
        $this->artisan('agents:house')->assertSuccessful();
        $this->assertSame(HouseAgent::NEVER_NAME['en'], $this->house('en')->script['never'][0]);

        // Words the owner wrote stay theirs.
        $en = $this->house('en');
        $script = $en->script;
        $script['never'][1] = 'Never talk about prices before the caller asks.';
        $en->forceFill(['script' => $script])->save();
        $this->assertFalse(HouseAgent::textsUntouched($en->fresh()));
        $this->artisan('agents:house')->expectsOutputToContain("words: the owner's (kept)")->assertSuccessful();
        $this->assertSame('Never talk about prices before the caller asks.', $this->house('en')->script['never'][1]);
    }
}
