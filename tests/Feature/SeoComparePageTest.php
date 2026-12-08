<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Support\Credits;
use App\Support\SeoComparePages;
use App\Support\SeoHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The one page that sets Listen's plans beside another company's (App\Support\SeoComparePages).
 * Listen's side is the plans on sale, the other side is the figures read from that company's
 * own pricing page on a stated day, and the name stays on this page alone.
 */
class SeoComparePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(SeoComparePages::CHECKED_ON)->addDays(3));
        // Only these three are on sale. What a new member pays: the main price less the standing offer.
        Plan::query()->update(['is_active' => false]);
        foreach ([
            ['basic', 'Basic', 'الأساسية', 714, 20],
            ['creator', 'Creator', 'مُبدع', 3143, 300],
            ['studio_max', 'Studio Max', 'ستوديو ماكس', 14143, 1500],
        ] as [$slug, $en, $ar, $cents, $minutes]) {
            $plan = Plan::query()->firstWhere('slug', $slug) ?? Plan::factory()->create(['slug' => $slug]);
            $plan->forceFill(['name_en' => $en, 'name_ar' => $ar, 'price_cents' => $cents, 'discount_percentage' => 30,
                'discount_ends_at' => null, 'monthly_chars' => $minutes * Credits::PER_MINUTE, 'is_active' => true])->save();
        }
    }

    public function test_it_sets_the_plans_on_sale_beside_the_other_lists_figures(): void
    {
        $en = (string) $this->page('en')->assertOk()->getContent();
        $this->assertStringContainsString('<title>ElevenLabs Alternative for Arabic: Prices and Minutes Compared', $en);
        $main = $this->words($en);
        // The same price in both lists, and how many times the minutes.
        $this->assertStringContainsString('300 minutes against about 121, and 1,500 minutes against about 600', $main);
        $this->assertStringContainsString('2.5 times the minutes on Listen', $main);
        // Listen's rows are the plans themselves: the price a new member pays, the minutes, one minute's price.
        $this->assertStringContainsString('Basic $5 20 $0.25', $main);
        $this->assertStringContainsString('Creator $22 300 $0.07', $main);
        $this->assertStringContainsString('Studio Max $99 1,500 $0.07', $main);
        // The other list as it was read, the smallest plans said plainly, and where the figures come from.
        $this->assertStringContainsString('Creator $22 ≈ 121 $0.18', $main);
        $this->assertStringContainsString('Business $990 ≈ 6,000 $0.17', $main);
        $this->assertStringContainsString('Basic on Listen is $5 for 20 minutes, and Starter on ElevenLabs is $6 for about 30', $main);
        $this->assertStringContainsString('listed on elevenlabs.io/pricing on 8 December 2026', $main);
        $this->assertStringContainsString('Listen is not affiliated with ElevenLabs', $main);
        // Plain text only: no link to the other company and no picture of it.
        $this->assertDoesNotMatchRegularExpression('#href="[^"]*elevenlabs\.io#i', $en);
        $this->assertDoesNotMatchRegularExpression('#<img[^>]*eleven#i', $en);

        $ar = $this->words((string) $this->page('ar')->assertOk()->getContent());
        $this->assertStringContainsString('إسمع و ElevenLabs: ماذا تشتري بالسعر نفسه', $ar);
        $this->assertStringContainsString('300 دقيقة مقابل نحو 121', $ar);
        $this->assertStringContainsString('مُبدع $22 300 $0.07', $ar);
        $this->assertStringContainsString('بتاريخ 8 ديسمبر 2026', $ar);
    }

    public function test_a_changed_price_changes_the_page_and_drops_a_pair_that_no_longer_matches(): void
    {
        Plan::query()->where('slug', 'creator')->update(['price_cents' => 3500, 'discount_percentage' => 0]);

        $main = $this->words((string) $this->page('en')->assertOk()->getContent());
        $this->assertStringContainsString('Creator $35 300 $0.12', $main);
        $this->assertStringNotContainsString('300 minutes against about 121', $main);
        $this->assertStringContainsString('1,500 minutes against about 600', $main);
    }

    public function test_it_takes_itself_down_once_the_other_lists_figures_are_old(): void
    {
        Cache::forget(SeoHelper::SITEMAP_CACHE);
        $this->assertStringContainsString('/'.SeoComparePages::SLUG, (string) $this->get('/sitemap.xml')->getContent());

        Carbon::setTestNow(Carbon::parse(SeoComparePages::CHECKED_ON)->addDays(SeoComparePages::FRESH_DAYS + 1));
        $this->page('en')->assertNotFound();
        $this->page('ar')->assertNotFound();
        Cache::forget(SeoHelper::SITEMAP_CACHE);
        $this->assertStringNotContainsString('/'.SeoComparePages::SLUG, (string) $this->get('/sitemap.xml')->getContent());
    }

    public function test_the_other_company_is_named_in_no_other_pages_words(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['home', 'pricing', 'seo.arabic-dialects', 'seo.english-accents', 'seo.guides'] as $route) {
                app()->setLocale($locale);
                $html = (string) $this->getLocalizedRoute($route)->assertOk()->getContent();
                $words = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $html));
                $this->assertDoesNotMatchRegularExpression('/eleven ?labs/i', $words, "{$route} {$locale}");
            }
        }
    }

    public function test_search_pages_and_the_ai_index_lead_to_it_under_a_label_that_names_no_one(): void
    {
        app()->setLocale('en');
        $hub = (string) $this->getLocalizedRoute('seo.arabic-dialects')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/'.SeoComparePages::SLUG.'">Compare prices</a>#', $hub);
        app()->setLocale('ar');
        $hub = (string) $this->getLocalizedRoute('seo.arabic-dialects')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/'.SeoComparePages::SLUG.'">مقارنة الأسعار</a>#u', $hub);
        // Not from the home page or the pricing page.
        foreach (['home', 'pricing'] as $route) {
            $this->assertStringNotContainsString(SeoComparePages::SLUG, (string) $this->getLocalizedRoute($route)->assertOk()->getContent(), $route);
        }

        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
        $this->assertStringContainsString('- [Compare prices](', $llms);
        $this->assertStringContainsString('/ar/'.SeoComparePages::SLUG, $llms);
        // Its address aside, the name is in none of the words.
        $this->assertDoesNotMatchRegularExpression('/eleven ?labs/i', str_replace(SeoComparePages::SLUG, '', $llms));

        // Once the figures are old, the links go with the page.
        Carbon::setTestNow(Carbon::parse(SeoComparePages::CHECKED_ON)->addDays(SeoComparePages::FRESH_DAYS + 1));
        $this->assertStringNotContainsString(SeoComparePages::SLUG, (string) $this->getLocalizedRoute('seo.arabic-dialects')->assertOk()->getContent());
        $this->assertStringNotContainsString(SeoComparePages::SLUG, (string) $this->get('/llms.txt')->getContent());
    }

    private function page(string $locale): TestResponse
    {
        app()->setLocale($locale);

        return $this->getLocalizedRoute('seo.compare');
    }

    /** The page's own words, without tags, scripts or styles. */
    private function words(string $html): string
    {
        preg_match('#<main\b.*?</main>#s', $html, $main);
        $text = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $main[0] ?? ''));

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));
    }
}
