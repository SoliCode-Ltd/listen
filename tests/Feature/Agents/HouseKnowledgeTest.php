<?php

namespace Tests\Feature\Agents;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Voice;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\HouseAgent;
use App\Support\Agents\HouseGuide;
use App\Support\ArabicDialects;
use App\Support\EnglishAccents;
use Database\Seeders\PlanSeeder;
use Database\Seeders\VoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Listen's own agent knows the whole product, so a caller who asks for something Listen has (a
 * child's voice, a dialect, a sound place) is told it is there: the real voice library by age with
 * the children's voices by name, every dialect and accent, the sound places, and every plan's row.
 */
class HouseKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PlanSeeder::class, VoiceSeeder::class]);
    }

    public function test_it_knows_the_childrens_voices_by_name_in_both_languages(): void
    {
        $this->assertGreaterThan(0, Voice::query()->where('is_active', true)->count());
        $ar = HouseAgent::knowledge('ar');
        $en = HouseAgent::knowledge('en');

        $this->assertStringContainsString('أصوات أطفال', $ar);
        $this->assertStringContainsString("children's voices", $en);
        $this->assertStringContainsString('Hessa (girl)', $en);
        $this->assertStringContainsString('Max (boy)', $en);
        $this->assertStringContainsString("Elders' voices", $en);
    }

    public function test_it_knows_every_dialect_accent_sound_place_and_plan(): void
    {
        $en = HouseAgent::knowledge('en');
        $ar = HouseAgent::knowledge('ar');
        foreach (ArabicDialects::ALL as $row) {
            $this->assertStringContainsString($row['en'], $en);
            $this->assertStringContainsString($row['ar'], $ar);
        }
        foreach (EnglishAccents::ALL as $row) {
            $this->assertStringContainsString($row['en'], $en);
        }
        $this->assertStringContainsString('# Sound places', $en);
        $this->assertStringContainsString('# Every plan in detail', $en);
        $this->assertStringContainsString('# الأماكن الصوتية', $ar);
    }

    public function test_in_arabic_every_plan_has_its_arabic_name(): void
    {
        // The Basic plan, with the Arabic name its admin wrote, on offer.
        $basic = Plan::query()->updateOrCreate(['slug' => 'basic'], ['name' => 'Basic', 'name_ar' => 'الأساسية', 'price_cents' => 400, 'monthly_chars' => 30000, 'is_active' => true,
            'kind' => 'subscription', 'discount_percentage' => 25, 'discount_ends_at' => now()->addMonth()]);
        $this->assertTrue($basic->fresh()->hasActiveDiscount());

        foreach ([HouseAgent::offers('ar'), HouseAgent::knowledge('ar')] as $said) {
            $this->assertStringContainsString('الباقة الأساسية:', $said);
            $this->assertStringNotContainsString('Basic', $said);
            $this->assertStringNotContainsString('باقة الأساسية: ', str_replace('الباقة الأساسية', '', $said));
        }
        // The plans Listen names itself keep their names ("باقة مبتدئ"), and none is left in English.
        $ar = HouseAgent::knowledge('ar');
        $this->assertStringContainsString('- باقة مبتدئ:', $ar);
        foreach (['Starter', 'Creator', 'Studio Max'] as $english) {
            $this->assertStringNotContainsString($english, $ar);
        }
        // English stays English.
        $this->assertStringContainsString('- Basic plan:', HouseAgent::offers('en'));

        // The admin wrote the whole name, or none: said as written, or as the pricing page has it.
        $basic->update(['name_ar' => 'الباقة الأساسية']);
        $this->assertSame('الباقة الأساسية', HouseAgent::arabicPlan($basic->fresh()));
        $basic->update(['name_ar' => null]);
        $this->assertSame('الباقة الأساسية', HouseAgent::arabicPlan($basic->fresh()));
    }

    public function test_it_fits_in_what_goes_into_a_call_and_never_names_the_engine(): void
    {
        foreach (['ar', 'en'] as $language) {
            $sheet = HouseAgent::knowledge($language);
            $this->assertLessThanOrEqual(HouseAgent::MAX_KNOWLEDGE_CHARS, mb_strlen($sheet));
            $this->assertStringNotContainsStringIgnoringCase('gemini', $sheet);
            $this->assertStringNotContainsString('✓', $sheet);
        }
    }

    public function test_it_is_told_never_to_say_listen_lacks_something_before_looking(): void
    {
        $this->assertStringContainsString("children's and elders' voices", implode(' ', HouseAgent::texts('en', null)['script']['never']));
        $this->assertStringContainsString('أصوات الأطفال', implode(' ', HouseAgent::texts('ar', null)['script']['never']));
    }

    /**
     * Asked whether an agent can answer in a chat, the agent said agents are voice only. They answer
     * by call and in a written chat, on the website and on their own page: the facts and the guide
     * say so in both languages, with what a written reply uses, and a written reply is never free.
     */
    public function test_it_knows_agents_answer_in_a_written_chat_too(): void
    {
        SiteSetting::set('agents_audience', AgentAccess::AUDIENCE_EVERYONE);
        SiteSetting::set('agents_chat_credits_per_reply', 85);
        $en = HouseAgent::knowledge('en');
        $ar = HouseAgent::knowledge('ar');

        $this->assertStringContainsString('by voice call and in a written chat, on its website and on its own page', $en);
        $this->assertStringContainsString('Agents are not voice only', $en);
        $this->assertStringContainsString('a written reply from 85 credits', $en);
        $this->assertStringContainsString('On the agent\'s Setup tab the owner chooses how customers reach it', $en);
        $this->assertStringNotContainsString('A voice agent for a business', $en);

        $this->assertStringContainsString('بالمكالمة الصوتية وبالمحادثة الكتابية، في موقعه وفي صفحته الخاصة', $ar);
        $this->assertStringContainsString('الوكلاء ليسوا صوتيين فقط', $ar);
        $this->assertStringContainsString('والرد في المحادثة الكتابية من 85 نقطة رصيد', $ar);
        $this->assertStringNotContainsString('وكيل صوتي للنشاط التجاري', $ar);

        // The free test minutes are for calls: nothing says a chat is free.
        $this->assertDoesNotMatchRegularExpression('/free[^.\n]*(chat|written)|(chat|written)[^.\n]*free/i', $en);

        // The guide: where the switches are and how the chat reaches a website, as the studio names them.
        $guide = HouseGuide::for('en');
        $this->assertStringContainsString('# Agents for businesses (voice calls and written chat)', $guide);
        $this->assertStringContainsString('under "Chat and calls", switch "Written chat" and "Voice calls" on or off', $guide);
        $this->assertStringContainsString('opens on the chat, and with "Voice calls" on too, a call starts from it', $guide);
        $guideAr = HouseGuide::for('ar');
        $this->assertStringContainsString('# الوكلاء لأصحاب الأعمال (مكالمات صوتية ومحادثة كتابية)', $guideAr);
        $this->assertStringContainsString('تحت «المحادثة والمكالمات»، مفتاحا «المحادثة الكتابية» و«المكالمات الصوتية»', $guideAr);
    }

    /**
     * Their saved facts never name WhatsApp beyond the site's own support number when it is set:
     * WhatsApp for agents is told in each conversation, and only while members can connect a
     * number (CLAUDE.md, twelfth exception; HouseNamesTest), as facts saved every hour could be
     * an hour behind.
     */
    public function test_it_never_names_whatsapp_beyond_the_support_number(): void
    {
        SiteSetting::set('agents_audience', AgentAccess::AUDIENCE_EVERYONE);
        SiteSetting::set('whatsapp_number', '');
        foreach (['en', 'ar'] as $language) {
            $this->assertDoesNotMatchRegularExpression('/whats\s*app|واتس/iu', HouseAgent::knowledge($language), $language);
        }

        SiteSetting::set('whatsapp_number', '+20 100 000 0000');
        $this->assertSame(1, preg_match_all('/whats\s*app/iu', HouseAgent::knowledge('en')));
        $this->assertStringContainsString("\n- WhatsApp: +20 100 000 0000", HouseAgent::knowledge('en'));
        $this->assertSame(1, preg_match_all('/واتس/u', HouseAgent::knowledge('ar')));
    }
}
