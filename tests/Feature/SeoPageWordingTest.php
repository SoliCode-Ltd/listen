<?php

namespace Tests\Feature;

use App\Support\SeoDialectPages;
use App\Support\SeoEnglishPages;
use App\Support\SeoFeaturePages;
use App\Support\SeoHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The search pages' own words: no empty lists, no broken words, no other companies' names. */
class SeoPageWordingTest extends TestCase
{
    use RefreshDatabase;

    private function page(string $locale, string $route, array $parameters = []): TestResponse
    {
        app()->setLocale($locale);

        return $this->getLocalizedRoute($route, $parameters);
    }

    public function test_a_dialect_page_with_no_words_shows_no_words_block(): void
    {
        $this->assertSame([], SeoDialectPages::content('anatolian', 'ar')['words']);

        foreach (['ar' => 'مثل:', 'en' => 'such as:'] as $locale => $lead) {
            $content = SeoDialectPages::content('anatolian', $locale);
            $this->page($locale, 'seo.dialect', ['dialect' => 'anatolian'])
                ->assertOk()
                ->assertDontSee($content['words_title'], false)
                ->assertDontSee($lead, false);
        }

        // A page with words still shows them.
        $saudi = SeoDialectPages::content('saudi', 'ar');
        $this->page('ar', 'seo.dialect', ['dialect' => 'saudi'])
            ->assertOk()
            ->assertSee($saudi['words_title'], false)
            ->assertSee('<li>وش</li>', false);
    }

    public function test_word_lists_hold_words_not_letters_or_words_to_avoid(): void
    {
        $saudi = SeoDialectPages::content('saudi', 'ar')['words'];
        foreach (['ال', 'ام', 'تس'] as $piece) {
            $this->assertNotContains($piece, $saudi);
        }
        $this->assertContains('وش', $saudi);
        $this->assertContains('امبحر', $saudi);

        $fusha = SeoDialectPages::content('fusha', 'ar')['words'];
        foreach (['مش', 'هيك', 'كتير'] as $colloquial) {
            $this->assertNotContains($colloquial, $fusha);
        }
        $this->assertContains('ليس', $fusha);
    }

    public function test_english_accent_titles_use_a_before_a_u_said_as_you(): void
    {
        $this->assertSame('English Text to Speech with a Ukrainian Accent', SeoEnglishPages::title('ukrainian-accent', 'en'));
        $this->assertSame('English Text to Speech with an Italian Accent', SeoEnglishPages::title('italian-accent', 'en'));

        $ugandan = (string) json_encode(SeoEnglishPages::content('ugandan', 'en'));
        $this->assertStringContainsString('a Ugandan accent', $ugandan);
        $this->assertStringNotContainsString('an Ugandan', $ugandan);
        $this->assertStringContainsString('an American accent', (string) json_encode(SeoEnglishPages::content('american', 'en')));
    }

    public function test_the_home_page_no_longer_shows_the_link_chips_or_the_wherever_you_work_cards(): void
    {
        // The owner had the two chip sections (dialects, features and uses) taken off the home page;
        // those pages stay reachable from the footer, the related pages and the sitemap.
        foreach (['ar', 'en'] as $locale) {
            $html = (string) $this->page($locale, 'home')->assertOk()->getContent();
            $this->assertStringNotContainsString('class="section explore', $html, $locale);
            $this->assertStringNotContainsString('exploreTitle', $html, $locale);
            // Nor the "Use Listen wherever you work" cards (web studio, browser extension).
            $this->assertStringNotContainsString('class="apps-shell"', $html, $locale);
            $this->assertStringNotContainsString(__('ui.landing.section1_title', [], $locale), $html, $locale);
            // Nor the "Everything you need to sound professional" cards that followed them.
            $this->assertStringNotContainsString('class="premium-grid"', $html, $locale);
            $this->assertStringNotContainsString(__('ui.landing.section2_title', [], $locale), $html, $locale);
        }
    }

    public function test_dialect_pages_use_the_short_phrases_people_type(): void
    {
        $this->page('ar', 'seo.dialect', ['dialect' => 'saudi'])
            ->assertOk()
            ->assertSee('تعليق صوتي سعودي', false)
            ->assertSee('استخدامات التعليق الصوتي السعودي', false)
            ->assertSee('هل يوجد صوت سعودي رجالي ونسائي؟', false)
            ->assertSee('كيف أحوّل الكتابة إلى صوت سعودي؟', false);

        $this->assertStringContainsString('تعليق صوتي مصري', SeoDialectPages::content('egyptian', 'ar')['intro']);
        $this->assertStringContainsString('تعليق صوتي خليجي', SeoDialectPages::regionContent('gulf', 'ar')['intro']);

        // Fusha is asked about Fusha, not "Fusha or Fusha with an accent".
        $fusha = SeoDialectPages::content('fusha', 'ar');
        $this->assertSame('هل ينطق الصوت الفصحى نطقاً سليماً؟', $fusha['faqs'][0]['question']);
        $this->assertStringNotContainsString('فصيح طبيعي', $fusha['intro']);

        $this->page('en', 'seo.dialect', ['dialect' => 'saudi'])
            ->assertOk()
            ->assertSee('Are there male and female Saudi Arabic voices?', false);
    }

    public function test_search_pages_name_no_video_platform_and_keep_their_arabic_right(): void
    {
        $texts = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (SeoDialectPages::slugs() as $slug) {
                $texts["dialect {$slug} {$locale}"] = SeoDialectPages::content($slug, $locale);
            }
            foreach (SeoDialectPages::regionSlugs() as $slug) {
                $texts["region {$slug} {$locale}"] = SeoDialectPages::regionContent($slug, $locale);
            }
            foreach (SeoEnglishPages::slugs() as $slug) {
                $texts["accent {$slug} {$locale}"] = SeoEnglishPages::content($slug, $locale);
            }
            foreach (SeoFeaturePages::slugs() as $slug) {
                $texts["feature {$slug} {$locale}"] = SeoFeaturePages::content($slug, $locale);
            }
            foreach (SeoHelper::landingPageContentDefaults() as $key => $locales) {
                $texts["landing {$key} {$locale}"] = $locales[$locale] ?? [];
            }
        }

        foreach ($texts as $where => $content) {
            $text = (string) json_encode($content, JSON_UNESCAPED_UNICODE);
            $this->assertDoesNotMatchRegularExpression('/YouTube|TikTok|Instagram|Reels|يوتيوب|تيك ?توك|إنستغرام|انستغرام|الريلز/u', $text, $where);
            $this->assertStringNotContainsString('أكثر نتيجة طبيعية', $text, $where);
        }
    }
}
