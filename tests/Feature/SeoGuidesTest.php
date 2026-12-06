<?php

namespace Tests\Feature;

use App\Support\SeoGuides;
use App\Support\SeoHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Guides (/guides and /guides/{slug}): how-to articles in Arabic and English.
 */
class SeoGuidesTest extends TestCase
{
    use RefreshDatabase;

    /** A page in one language, as the other SEO tests open it (the tests' routes have no language prefix). */
    private function page(string $locale, string $route, array $parameters = []): TestResponse
    {
        app()->setLocale($locale);

        return $this->getLocalizedRoute($route, $parameters);
    }

    private function guide(string $locale, string $slug): TestResponse
    {
        return $this->page($locale, 'seo.guide', ['guide' => $slug]);
    }

    public function test_the_list_and_every_guide_open_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $list = $this->page($locale, 'seo.guides')->assertOk();
            foreach (SeoGuides::slugs() as $slug) {
                $list->assertSee(route('seo.guide', ['guide' => $slug]), false);
                $list->assertSee(SeoGuides::title($slug, $locale));

                $page = $this->guide($locale, $slug)->assertOk();
                $key = SeoGuides::pageKey($slug);
                $page->assertSee('<title>'.e(SeoGuides::title($slug, $locale)), false);
                $page->assertSee('<meta name="description" content="'.e(SeoGuides::description($slug, $locale)).'"', false);
                $page->assertSee('<link rel="canonical" href="'.SeoHelper::pageUrl($key, $locale).'"', false);
                $page->assertSee('hreflang="ar" href="'.SeoHelper::pageUrl($key, 'ar').'"', false);
                $page->assertSee('hreflang="en" href="'.SeoHelper::pageUrl($key, 'en').'"', false);
                $this->assertStringEndsWith('/ar/guides/'.$slug, SeoHelper::pageUrl($key, 'ar'));
                $page->assertDontSee('ui.dashboard.', false);
                // An article: one h1, numbered steps, and the way back to the list.
                $this->assertSame(1, substr_count((string) $page->getContent(), '<h1'), "{$locale} {$slug}");
                $page->assertSee('class="gd-steps"', false);
                $page->assertSee(route('seo.guides').'"', false);
            }
        }

        app()->setLocale('en');
        $this->get('/guides/no-such-guide')->assertNotFound();
    }

    public function test_the_steps_name_the_studios_own_buttons(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (SeoGuides::slugs() as $slug) {
                $html = (string) $this->guide($locale, $slug)->getContent();
                foreach (['generate_new_voice', 'voice_language', 'dialect', 'generate_voice_now', 'tab_history', 'history_download'] as $key) {
                    $this->assertStringContainsString(e(__('ui.dashboard.'.$key, [], $locale)), $html, "{$locale} {$slug} {$key}");
                }
            }
        }
    }

    public function test_a_guide_is_an_article_for_search_engines_with_its_dates(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $html = (string) $this->guide($locale, 'egyptian-arabic-voice-over')->getContent();
            preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m);
            $graph = collect(json_decode($m[1], true)['@graph']);
            $article = $graph->firstWhere('@type', 'Article');
            $this->assertNotNull($article, $locale);
            $this->assertSame(SeoGuides::title('egyptian-arabic-voice-over', $locale), $article['headline']);
            $this->assertSame(SeoGuides::PAGES['egyptian-arabic-voice-over']['published'], $article['datePublished']);
            $this->assertSame($locale === 'ar' ? 'ar' : 'en', $article['inLanguage']);
            $crumbs = array_column($graph->firstWhere('@type', 'BreadcrumbList')['itemListElement'], 'item');
            $this->assertSame([SeoHelper::pageUrl('home', $locale), SeoHelper::pageUrl(SeoGuides::HUB_PAGE, $locale), SeoHelper::pageUrl(SeoGuides::pageKey('egyptian-arabic-voice-over'), $locale)], $crumbs);
            $this->assertNotNull($graph->firstWhere('@type', 'FAQPage'), $locale);
        }
    }

    public function test_guides_are_in_the_sitemap_and_llms_txt_and_linked_from_the_search_pages(): void
    {
        $sitemap = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
        foreach (SeoGuides::slugs() as $slug) {
            $this->assertStringContainsString(SeoHelper::pageUrl(SeoGuides::pageKey($slug), 'en'), $sitemap);
            $this->assertStringContainsString(SeoHelper::pageUrl(SeoGuides::pageKey($slug), 'ar'), $sitemap);
            $this->assertStringContainsString('/en/guides/'.$slug, $llms);
            $this->assertStringContainsString('/ar/guides/'.$slug, $llms);
        }
        $this->assertStringContainsString(SeoHelper::pageUrl(SeoGuides::HUB_PAGE, 'ar'), $sitemap);

        // The Egyptian dialect page links to its guide, and the guide back to it.
        $this->page('ar', 'seo.dialect', ['dialect' => 'egyptian'])->assertOk()
            ->assertSee(route('seo.guide', ['guide' => 'egyptian-arabic-voice-over']), false);
        $this->guide('ar', 'egyptian-arabic-voice-over')
            ->assertSee(route('seo.dialect', ['dialect' => 'egyptian']).'"', false);
    }

    public function test_a_guide_names_no_price_and_does_not_lead_to_the_plans(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (SeoGuides::slugs() as $slug) {
                $html = (string) $this->guide($locale, $slug)->getContent();
                preg_match('/<main\b.*?<\/main>/s', $html, $main);
                $this->assertStringNotContainsString(route('pricing'), $main[0], "{$locale} {$slug}");
                $this->assertDoesNotMatchRegularExpression('/[$€£]\s?\d/', strip_tags($main[0]), "{$locale} {$slug}");
            }
        }
    }

    public function test_titles_and_descriptions_are_the_guides_own_and_fit_a_search_result(): void
    {
        $seen = [];
        foreach (['en', 'ar'] as $locale) {
            foreach (SeoGuides::slugs() as $slug) {
                $title = SeoHelper::title('', SeoGuides::pageKey($slug), $locale);
                $description = SeoGuides::description($slug, $locale);
                $this->assertStringContainsString(SeoGuides::title($slug, $locale), $title);
                $this->assertLessThanOrEqual(70, mb_strlen($title), $title);
                $this->assertLessThanOrEqual(170, mb_strlen($description), $description);
                $this->assertNotContains($title, $seen);
                $seen[] = $title;
            }
        }
    }

    public function test_the_pictures_of_the_studio_are_there_in_both_languages(): void
    {
        foreach (['settings', 'script', 'script-egyptian'] as $name) {
            foreach (['en', 'ar'] as $locale) {
                $this->assertFileExists(public_path("images/guides/studio-{$name}-{$locale}.webp"));
            }
        }
        $this->guide('ar', 'egyptian-arabic-voice-over')->assertSee('images/guides/studio-script-egyptian-ar.webp', false);
    }
}
