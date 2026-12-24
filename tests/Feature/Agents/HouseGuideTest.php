<?php

namespace Tests\Feature\Agents;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Support\Agents\HouseAgent;
use App\Support\Agents\HouseGuide;
use Database\Seeders\PlanSeeder;
use Database\Seeders\VoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Raed and Sara's how-to guide: every page, tab and button name comes from the site's own language
 * files (none left as a raw key), each tool is described only while it is open to members, and no
 * other company is named.
 */
class HouseGuideTest extends TestCase
{
    use RefreshDatabase;

    private const TOOLS = [
        'cloning' => ['# Voice cloning', '# استنساخ الصوت'],
        'design' => ['# Designing a voice', '# تصميم صوت من وصف'],
        'dubbing' => ['# Video dubbing', '# دبلجة الفيديو'],
        'stt' => ['# Speech to text', '# تحويل الكلام إلى نص'],
        'extra' => ['# Extra credits', '# رصيد إضافي'],
        'pron' => ['# Pronunciation', '# النُطق'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PlanSeeder::class, VoiceSeeder::class]);
    }

    private function openEverything(): void
    {
        foreach (['voice_cloning_audience', 'voice_design_audience', 'video_dubbing_audience', 'transcription_audience', 'agents_audience'] as $key) {
            SiteSetting::set($key, 'everyone');
        }
        SiteSetting::set('extra_credits_enabled', '1');
        SiteSetting::set('tts_pronunciations', '1');
        Plan::query()->where('slug', 'creator')->update(['voice_cloning_enabled' => true, 'voice_design_enabled' => true]);
    }

    public function test_every_label_is_found_in_both_languages_with_everything_open(): void
    {
        $this->openEverything();
        $open = HouseGuide::open();
        foreach (array_keys(self::TOOLS) as $tool) {
            $this->assertTrue($open[$tool], "{$tool} should be open");
        }

        foreach (['en', 'ar'] as $i => $language) {
            $guide = HouseGuide::for($language);
            $this->assertStringNotContainsString('[[', $guide, "A label key was not found ({$language}).");
            $this->assertStringNotContainsString('««', $guide);
            $this->assertStringNotContainsString('""', $guide);
            $this->assertDoesNotMatchRegularExpression('/(^|[\s«"])(ui|agents|voice_design|transcribe|account|developers)\.[a-z_]+\./m', $guide);
            $this->assertDoesNotMatchRegularExpression('/:[a-z_]{3,}\b/', $guide, "A label kept a :placeholder ({$language}).");
            foreach (self::TOOLS as [$en, $ar]) {
                $this->assertStringContainsString($language === 'en' ? $en : $ar, $guide);
            }
        }

        $en = HouseGuide::for('en');
        $this->assertStringContainsString('"Cancel Subscription"', $en);
        $this->assertStringContainsString('"Resume Subscription"', $en);
        $this->assertStringContainsString('«إدارة الاشتراك»', HouseGuide::for('ar'));
    }

    public function test_tools_that_are_not_open_to_members_are_left_out(): void
    {
        foreach (['voice_cloning_audience', 'video_dubbing_audience', 'transcription_audience', 'voice_design_audience'] as $key) {
            SiteSetting::set($key, 'preview');
        }
        SiteSetting::set('extra_credits_enabled', '0');
        SiteSetting::set('tts_pronunciations', '0');

        foreach (['en', 'ar'] as $language) {
            $guide = HouseGuide::for($language);
            foreach (self::TOOLS as [$en, $ar]) {
                $this->assertStringNotContainsString($language === 'en' ? $en : $ar, $guide);
            }
            $this->assertStringContainsString($language === 'en' ? '# The studio' : '# الاستوديو', $guide);
        }
        $this->assertStringNotContainsString('Voice cloning', HouseAgent::knowledge('en'));
        $this->assertStringNotContainsString('استنساخ الصوت', HouseAgent::knowledge('ar'));
    }

    public function test_pronunciation_is_mentioned_only_when_it_is_on_for_everyone(): void
    {
        // Test accounts only: members do not have the button, so Raed and Sara say nothing of it.
        SiteSetting::set('tts_pronunciations', 'test');
        SiteSetting::set('tts_pronunciations_members', '1, 2');
        $this->assertFalse(HouseGuide::open()['pron']);
        $this->assertStringNotContainsString('# Pronunciation', HouseGuide::for('en'));
        $this->assertStringNotContainsString('# النُطق', HouseGuide::for('ar'));

        SiteSetting::set('tts_pronunciations', '1');
        $this->assertTrue(HouseGuide::open()['pron']);
        $this->assertStringContainsString('# Pronunciation', HouseGuide::for('en'));
        $this->assertStringContainsString('# النُطق', HouseGuide::for('ar'));
    }

    /** Raed and Sara know the newest: own voices in a dialogue, saved pronunciations, the studio's starting dialect, one password. */
    public function test_the_newest_features_are_in_what_the_agents_know(): void
    {
        $this->openEverything();
        Plan::query()->where('is_active', true)->update(['dialogue_enabled' => true, 'voice_cloning_enabled' => true, 'voice_design_enabled' => true]);
        SiteSetting::set('tts_default_dialect_by_country', '1');
        $en = HouseAgent::knowledge('en');
        $ar = HouseAgent::knowledge('ar');
        $this->assertSame(2, substr_count($en, 'Either speaker can be a voice you designed or your own cloned voice'), 'in the facts and in the guide');
        $this->assertSame(2, substr_count($ar, 'بصوت صمّمته أو بصوتك المستنسخ'));
        $this->assertStringContainsString('up to 60 turns', $en);
        $this->assertStringContainsString('every new voice says it that way. On every plan.', $en);
        $this->assertStringContainsString('فيقولها كل صوت جديد كما حفظها', $ar);
        $this->assertStringContainsString("the dialect of the member's own country", $en);
        $this->assertStringContainsString('يبدأ الاستوديو بلهجة بلد العضو', $ar);
        $this->assertStringNotContainsString('typed twice', $en);

        // Closed to members: nothing of it.
        SiteSetting::set('tts_pronunciations', '0');
        SiteSetting::set('voice_cloning_audience', 'preview');
        SiteSetting::set('voice_design_audience', 'preview');
        SiteSetting::set('tts_default_dialect_by_country', '0');
        $en = HouseAgent::knowledge('en');
        $this->assertStringNotContainsString('Either speaker can be', $en);
        $this->assertStringNotContainsString('- Pronunciation:', $en);
        $this->assertStringNotContainsString("the member's own country", $en);
        $this->assertStringContainsString('Dialogue between two speakers', $en);
    }

    public function test_no_other_company_is_named_and_cancelling_is_not_on_the_pricing_page(): void
    {
        $this->openEverything();
        foreach (['en', 'ar'] as $language) {
            $text = HouseAgent::knowledge($language);
            foreach (['Gemini', 'Google Cloud', 'ElevenLabs', 'OpenAI', 'Claude', 'Anthropic', 'Facebook', 'Stripe', 'Chrome', 'WordPress', 'Firebase', 'Shopify', 'Firefox', 'Safari', 'جوجل', 'جيميني'] as $name) {
                $this->assertStringNotContainsStringIgnoringCase($name, HouseGuide::for($language), "{$name} in the {$language} guide");
            }
            $this->assertStringNotContainsString('cancel any time from the pricing page', $text);
            $this->assertStringContainsString($language === 'en' ? '# How to use Listen' : '# دليل استخدام إسمع', $text);
        }
    }

    public function test_the_whole_knowledge_fits_what_a_house_agent_takes(): void
    {
        $this->openEverything();
        foreach (['en', 'ar'] as $language) {
            $this->assertLessThan(HouseAgent::MAX_KNOWLEDGE_CHARS, mb_strlen(HouseAgent::knowledge($language)));
        }
    }
}
