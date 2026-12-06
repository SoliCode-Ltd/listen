<?php

namespace Tests\Feature;

use App\Support\SeoDialectPages;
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
                foreach (['generate_new_voice', 'voice_language', 'dialect', 'generate_voice_now', 'recent_voices', 'history_more', 'history_download'] as $key) {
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

        // Each dialect guide's dialect page links to it, and the guide back to its dialect page.
        foreach (SeoGuides::PAGES as $slug => $guide) {
            if (! isset($guide['dialect'])) {
                continue;
            }
            foreach (['en', 'ar'] as $locale) {
                $this->page($locale, 'seo.dialect', ['dialect' => $guide['dialect']])->assertOk()
                    ->assertSee(route('seo.guide', ['guide' => $slug]), false);
                $this->guide($locale, $slug)
                    ->assertSee(route('seo.dialect', ['dialect' => $guide['dialect']]).'"', false);
            }
        }
    }

    public function test_a_dialect_guide_counts_the_studios_own_accents_and_shows_its_search_tip(): void
    {
        foreach (['saudi-arabic-voice-over' => 'saudi', 'moroccan-darija-voice-over' => 'moroccan'] as $slug => $dialect) {
            $count = count(SeoDialectPages::accents($dialect));
            foreach (['en', 'ar'] as $locale) {
                $content = SeoGuides::content($slug, $locale);
                // The third fact is the number of the dialect's accents in the studio.
                $this->assertSame((string) $count, $content['facts'][2][0], "{$locale} {$slug}");
                $this->assertCount(9, $content['steps']);
                $html = html_entity_decode((string) $this->guide($locale, $slug)->getContent(), ENT_QUOTES);
                $this->assertStringContainsString((string) $content['steps'][2]['tip'], $html);
                $this->assertStringContainsString((string) $content['steps'][3]['tip'], $html);
            }
        }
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

    public function test_every_step_shows_the_studios_own_screen_in_the_pages_language_dark_and_light(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (SeoGuides::slugs() as $slug) {
                $content = SeoGuides::content($slug, $locale);
                $html = (string) $this->guide($locale, $slug)->getContent();
                foreach ($content['steps'] as $number => $step) {
                    $this->assertTrue(isset($step['image']) || isset($step['example']), "{$locale} {$slug} step {$number}");
                    if (! isset($step['image'])) {
                        continue;
                    }
                    foreach (['dark', 'light'] as $look) {
                        $file = "images/guides/{$content['shots']}/{$step['image']}-{$locale}-{$look}.webp";
                        $this->assertFileExists(public_path($file));
                        [$width, $height] = getimagesize(public_path($file));
                        // Sized in the page, so nothing jumps while it loads.
                        $this->assertMatchesRegularExpression(
                            '/<img class="gd-shot-'.$look.'" src="[^"]*'.preg_quote($file, '/').'[^"]*" width="'.$width.'" height="'.$height.'" loading="lazy"/',
                            $html,
                            "{$locale} {$slug} {$file}"
                        );
                    }
                }
                $this->assertSame(count($content['steps']), substr_count($html, 'class="gd-step"'));
            }
        }
    }

    public function test_the_contents_lead_to_every_part_of_the_guide(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (SeoGuides::slugs() as $slug) {
                $html = (string) $this->guide($locale, $slug)->getContent();
                preg_match('/<nav class="gd-contents".*?<\/nav>/s', $html, $contents);
                preg_match_all('/href="#([^"]+)"/', $contents[0] ?? '', $anchors);
                $this->assertGreaterThanOrEqual(4, count($anchors[1]), "{$locale} {$slug}");
                foreach ($anchors[1] as $anchor) {
                    $this->assertStringContainsString('id="'.$anchor.'"', $html, "{$locale} {$slug} #{$anchor}");
                }
            }
        }
    }

    public function test_a_guide_names_no_other_company_or_product(): void
    {
        $names = ['YouTube', 'TikTok', 'Instagram', 'Facebook', 'Snapchat', 'WhatsApp', 'Google', 'Gemini', 'Apple', 'iPhone', 'Android', 'Microsoft', 'Amazon', 'Spotify', 'ElevenLabs', 'OpenAI', 'ChatGPT',
            'يوتيوب', 'تيك توك', 'تيكتوك', 'إنستغرام', 'انستجرام', 'فيسبوك', 'سناب', 'واتساب', 'جوجل', 'غوغل', 'آبل', 'أبل', 'آيفون', 'أندرويد', 'مايكروسوفت', 'أمازون'];
        foreach (['en', 'ar'] as $locale) {
            foreach (SeoGuides::slugs() as $slug) {
                preg_match('/<article\b.*?<\/article>/s', (string) $this->guide($locale, $slug)->getContent(), $article);
                $text = strip_tags(preg_replace('/<script\b.*?<\/script>/s', '', $article[0]));
                foreach ($names as $name) {
                    $this->assertFalse(mb_stripos($text, $name), "{$locale} {$slug} names {$name}");
                }
            }
        }
    }
}
