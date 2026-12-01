<?php

namespace Tests\Feature;

use App\Support\MemberReach;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * NVIDIA Inception, the one other company the site names (CLAUDE.md): the strip right under the homepage
 * hero and the badge in the footer, in English and Arabic, with NVIDIA's own badge file.
 */
class HomeInceptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_strip_sits_right_under_the_hero_in_both_languages(): void
    {
        app()->setLocale('en');
        $en = $this->getLocalizedRoute('home')->assertOk();
        $en->assertSee('Listen is a member of <b>NVIDIA Inception</b>, a program for startups building AI solutions.', false)
            ->assertSee('images/partners/nvidia-inception.svg', false)
            ->assertSee('alt="NVIDIA Inception Program"', false);
        $html = $en->getContent();
        $hero = strpos($html, '<section class="hero">');
        $strip = strpos($html, '<section class="inception-strip"');
        $this->assertNotFalse($strip);
        $this->assertGreaterThan($hero, $strip);
        // Nothing between the hero's end and the strip (the reach section is off on a site this small).
        $this->assertSame(0, substr_count(substr($html, $hero + 1, $strip - $hero), '<section'));

        app()->setLocale('ar');
        $this->getLocalizedRoute('home')->assertOk()
            ->assertSee('إسمع عضو في برنامج <b>إنسبشن من إنفيديا</b> للشركات الناشئة في مجال الذكاء الاصطناعي.', false);
    }

    public function test_with_the_reach_section_the_strip_sits_right_under_it(): void
    {
        // Enough members in enough countries for the reach section to show, without making them all.
        cache()->put(MemberReach::CACHE_KEY, ['members' => 9483, 'countries' => ['EG' => 4623, 'SA' => 1019, 'US' => 120, 'DE' => 99, 'FR' => 74, 'GB' => 45]], 60);

        app()->setLocale('en');
        $html = $this->getLocalizedRoute('home')->assertOk()->getContent();
        $hero = strpos($html, '<section class="hero">');
        $reach = strpos($html, '<section class="reach"');
        $strip = strpos($html, '<section class="inception-strip"');
        $this->assertNotFalse($reach);
        $this->assertNotFalse($strip);
        // Hero, then the reach section, then the strip, with nothing else between them.
        $this->assertTrue($hero < $reach && $reach < $strip);
        $this->assertSame(1, substr_count(substr($html, $hero + 1, $strip - $hero), '<section'));
    }

    public function test_the_footer_shows_the_badge_on_every_page(): void
    {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->getLocalizedRoute('pricing')->assertOk()
                ->assertSee('class="footer-inception"', false)
                ->assertSee('images/partners/nvidia-inception.svg', false);
        }
    }

    public function test_the_footer_leads_to_the_app_on_google_play_with_googles_own_badge(): void
    {
        $store = 'https://play.google.com/store/apps/details?id=studio.listenai.app';
        foreach (['en' => 'Get it on Google Play', 'ar' => 'احصل عليه من Google Play'] as $locale => $alt) {
            app()->setLocale($locale);
            $this->getLocalizedRoute('pricing')->assertOk()
                // The badge in the page's language, leading to the app's page on the store.
                ->assertSee('<a class="footer-store" href="'.$store.'" target="_blank" rel="noopener">', false)
                ->assertSee('images/partners/google-play-badge-'.$locale.'.png', false)
                ->assertSee('alt="'.$alt.'"', false)
                // The badge alone: no line about Google under the copyright (the owner's choice).
                ->assertDontSee('footer-trademark', false)
                ->assertDontSee('Google LLC');
        }
        // Google's files as it publishes them: 646 by 250, clear space included.
        foreach (['en', 'ar'] as $locale) {
            [$width, $height] = getimagesize(public_path('images/partners/google-play-badge-'.$locale.'.png'));
            $this->assertSame([646, 250], [$width, $height]);
        }
    }

    public function test_the_footer_leads_to_the_app_on_the_app_store_first_with_apples_own_badge(): void
    {
        $store = 'https://apps.apple.com/app/id6840875093';
        foreach (['en' => 'Download on the App Store', 'ar' => 'تنزيل من App Store'] as $locale => $alt) {
            app()->setLocale($locale);
            $html = (string) $this->getLocalizedRoute('pricing')->assertOk()
                ->assertSee('<a class="footer-store footer-store--apple" href="'.$store.'" target="_blank" rel="noopener">', false)
                ->assertSee('images/partners/app-store-badge-'.$locale.'.svg', false)
                ->assertSee('alt="'.$alt.'"', false)
                // The badge alone: no line about Apple's marks (as for Google's, the owner's choice).
                ->assertDontSee('service mark')
                ->assertDontSee('Apple Inc.')
                ->getContent();
            // Apple asks for its badge first in a row of stores' badges, and only one of it.
            $this->assertLessThan(strpos($html, 'google-play-badge-'), strpos($html, 'app-store-badge-'), $locale);
            $this->assertSame(1, substr_count($html, 'app-store-badge-'), $locale);
        }
        // Apple's files as it publishes them: the black badge, English and its Arabic one, 40 high.
        foreach (['en' => 'Download_on_the_App_Store_Badge_US-UK_RGB_blk', 'ar' => 'Download_on_the_App_Store_Badge_AR_RGB_blk'] as $locale => $title) {
            $svg = (string) file_get_contents(public_path('images/partners/app-store-badge-'.$locale.'.svg'));
            $this->assertStringContainsString('<title>'.$title, $svg, $locale);
            $this->assertMatchesRegularExpression('/viewBox="0 0 119\.6640\d+ 40(\.\d+)?"/', $svg, $locale);
            $this->assertStringNotContainsString('<script', $svg, $locale);
        }
    }

    public function test_the_badge_is_nvidias_own_file_framed_to_its_outline(): void
    {
        $svg = (string) file_get_contents(public_path('images/partners/nvidia-inception.svg'));
        $this->assertStringContainsString('viewBox="25.4 25.3 449.6 165.4"', $svg);
        // NVIDIA's green, unchanged.
        $this->assertStringContainsString('#76b900', $svg);
    }

    public function test_search_engines_read_the_membership_on_every_page_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['home', 'pricing', 'agents-landing'] as $route) {
                app()->setLocale($locale);
                $organization = collect($this->jsonLd((string) $this->getLocalizedRoute($route)->assertOk()->getContent()))
                    ->firstWhere('@type', 'Organization');
                $membership = $organization['memberOf'][0] ?? null;
                $this->assertNotNull($membership, "{$locale} {$route}");
                $this->assertSame('ProgramMembership', $membership['@type']);
                $this->assertSame('NVIDIA Inception', $membership['programName']);
                $this->assertSame('https://www.nvidia.com/en-us/startups/', $membership['url']);
                $this->assertSame('NVIDIA', $membership['hostingOrganization']['name']);
            }
        }
    }

    public function test_ai_assistants_read_it_in_llms_txt_and_the_homes_markdown(): void
    {
        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
        $this->assertStringContainsString('Listen is a member of NVIDIA Inception, NVIDIA\'s program for startups building AI solutions.', $llms);
        $this->assertDoesNotMatchRegularExpression('/gemini|google/i', $llms, 'the speech provider is never named');

        app()->setLocale('en');
        $markdown = (string) $this->withHeaders(['Accept' => 'text/markdown'])->getLocalizedRoute('home')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Listen is a member of \*\*NVIDIA Inception\*\*, a program for startups building AI solutions\./', $markdown);
    }

    /**
     * Every node of the page's JSON-LD.
     *
     * @return array<int, array<string, mixed>>
     */
    private function jsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $nodes = [];
        foreach ($m[1] as $json) {
            $data = json_decode($json, true);
            foreach ($data['@graph'] ?? [$data] as $node) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }
}
