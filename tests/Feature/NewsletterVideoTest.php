<?php

namespace Tests\Feature;

use App\Models\Newsletter;
use App\Services\Newsletter\NewsletterRenderer;
use App\Support\SiteVideos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A newsletter can show one of Listen's own films ({video:pronunciation} on a line of its own)
 * as a picture that opens the film on the site, and the site has a page that plays it.
 */
class NewsletterVideoTest extends TestCase
{
    use RefreshDatabase;

    private function newsletter(array $attributes = []): Newsletter
    {
        return Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'language' => Newsletter::LANGUAGE_BOTH,
            'body_en' => "Before.\n\n{video:pronunciation}\n\nAfter.",
            'body_ar' => "قبل.\n\n{video:pronunciation}\n\nبعد.",
            'cta_label_en' => '',
            'cta_url_en' => '',
            'cta_label_ar' => '',
            'cta_url_ar' => '',
        ], $attributes));
    }

    public function test_the_film_shows_as_a_picture_that_opens_it_on_the_site(): void
    {
        config(['app.url' => 'https://listenai.studio']);
        $renderer = app(NewsletterRenderer::class);
        $html = $renderer->html($this->newsletter(['language' => 'ar']), 'ar', [], true);

        // The picture is the link, and the only one: no words under it.
        $this->assertSame(1, substr_count($html, 'href="https://listenai.studio/ar/watch/pronunciation"'));
        $this->assertMatchesRegularExpression('#<a href="https://listenai\.studio/ar/watch/pronunciation"[^>]*><img src="[^"]*pronunciation-email-ar\.png#', $html);
        $this->assertStringNotContainsString('شاهد الفيديو (30 ثانية)', $html);
        $this->assertMatchesRegularExpression('#<img src="[^"]*/images/videos/pronunciation-email-ar\.png\?v=\d+"#', $html);
        $this->assertStringContainsString('width="528"', $html);
        $this->assertStringContainsString('alt="'.e(SiteVideos::text('pronunciation', 'alt', 'ar')).'"', $html);
        $this->assertStringContainsString('«'.__('ui.dashboard.pron.button', [], 'ar').'»', SiteVideos::text('pronunciation', 'alt', 'ar'));
        $this->assertStringNotContainsString('{video:', $html);
        // No film inside the email itself: mail apps play none, and it is too heavy to send.
        $this->assertStringNotContainsString('<video', $html);
        $this->assertStringNotContainsString('.mp4', $html);

        $text = $renderer->text($this->newsletter(['language' => 'ar']), 'ar', [], true);
        $this->assertStringContainsString('شاهد الفيديو (30 ثانية): https://listenai.studio/ar/watch/pronunciation', $text);
        $this->assertStringNotContainsString('{video:', $text);
    }

    public function test_in_english_the_words_say_the_film_is_in_arabic(): void
    {
        config(['app.url' => 'https://listenai.studio']);
        $renderer = app(NewsletterRenderer::class);
        $html = $renderer->html($this->newsletter(['language' => 'en']), 'en', [], true);

        $this->assertStringContainsString('href="https://listenai.studio/en/watch/pronunciation"', $html);
        // The film has no English picture: its own is shown.
        $this->assertStringContainsString('images/videos/pronunciation-email-ar.png', $html);
        $this->assertStringContainsString('alt="'.e(SiteVideos::text('pronunciation', 'alt', 'en')).'"', $html);
        // Only the plain-text email has the link in words: there they say the film is in Arabic.
        $this->assertStringNotContainsString('Watch the video', $html);
        $this->assertStringContainsString(
            'Watch the video (30 seconds, in Arabic): https://listenai.studio/en/watch/pronunciation',
            $renderer->text($this->newsletter(['language' => 'en']), 'en', [], true)
        );
    }

    public function test_a_film_the_site_does_not_have_shows_nothing_and_its_line_reaches_nobody(): void
    {
        $renderer = app(NewsletterRenderer::class);
        $newsletter = $this->newsletter(['language' => 'en', 'body_en' => "Before.\n\n{video:no-such-film}\n\nAfter."]);
        $html = $renderer->html($newsletter, 'en', [], true);

        $this->assertStringContainsString('Before.', $html);
        $this->assertStringContainsString('After.', $html);
        $this->assertStringNotContainsString('{video', $html);
        $this->assertStringNotContainsString('no-such-film', $html);
        $this->assertStringNotContainsString('no-such-film', $renderer->text($newsletter, 'en', [], true));
        $this->assertNull(SiteVideos::find('no-such-film'));
    }

    public function test_the_words_are_left_alone_inside_a_sentence(): void
    {
        $html = app(NewsletterRenderer::class)->html($this->newsletter([
            'language' => 'en',
            'body_en' => 'Write {video:pronunciation} on its own line.',
        ]), 'en', [], true);

        $this->assertStringContainsString('Write {video:pronunciation} on its own line.', $html);
        $this->assertStringNotContainsString('pronunciation-email', $html);
    }

    public function test_the_films_files_are_there_sharp_enough_for_email_and_start_without_waiting(): void
    {
        foreach (SiteVideos::names() as $name) {
            $film = SiteVideos::find($name);
            $this->assertNotNull($film, $name.': every file is on the site');

            foreach ($film['email'] as $lang => $picture) {
                $size = getimagesize(public_path($picture));
                $this->assertGreaterThanOrEqual($film['email_width'] * 2, $size[0], $picture.' is at least twice the width it is shown at');
                $this->assertLessThan(200 * 1024, filesize(public_path($picture)), $picture.' is light enough for an email');
            }
            foreach (['wide', 'tall'] as $cut) {
                $poster = getimagesize(public_path($film[$cut]['poster']));
                $this->assertEqualsWithDelta($film[$cut]['width'] / $film[$cut]['height'], $poster[0] / $poster[1], 0.01, $cut.' poster has its film\'s shape');

                // The index of the file comes before its pictures and sound, so it plays as it arrives.
                $start = (string) file_get_contents(public_path($film[$cut]['file']), false, null, 0, 256 * 1024);
                $this->assertSame(4, strpos($start, 'ftyp'), $cut);
                $this->assertNotFalse(strpos($start, 'moov'), $cut);
                $this->assertLessThan(strpos($start, 'mdat'), strpos($start, 'moov'), $cut);
                $this->assertLessThan(8 * 1024 * 1024, filesize(public_path($film[$cut]['file'])), $cut.' is a web-sized file');
                // H.264 High at level 4.0 (the two bytes after "avcC" and its version): what older phones decode.
                $this->assertSame(1, preg_match('/avcC\x01\x64.\x28/s', $start), $cut.' is encoded at level 4.0');
            }
        }
    }

    public function test_the_page_plays_the_film_in_both_languages_and_stays_out_of_search(): void
    {
        $arabic = $this->page('ar')->assertOk();
        $arabic->assertSee('<meta name="robots" content="noindex">', false);
        $arabic->assertSee('<video id="film"', false);
        $arabic->assertSee('controls playsinline preload="none"', false);
        $page = $arabic->getContent();
        $this->assertMatchesRegularExpression('#<source src="[^"]*/videos/pronunciation-wide\.mp4\?v=\d+" type="video/mp4">#', $page);
        $this->assertMatchesRegularExpression('#data-tall="[^"]*/videos/pronunciation-tall\.mp4\?v=\d+"#', $page);
        $this->assertMatchesRegularExpression('#poster="[^"]*/images/videos/pronunciation-wide\.jpg\?v=\d+"#', $page);
        $arabic->assertSee('نقدّم لك ميزة «'.__('ui.dashboard.pron.button', [], 'ar').'»', false);
        $arabic->assertSee('href="'.url('/ar/dashboard#generateVoiceSection').'"', false);
        // The film is in Arabic: only a page in another language says so.
        $arabic->assertDontSee(__('ui.watch.spoken_note.ar', [], 'ar'));
        // Listen's own file, played by the browser: no outside player.
        $this->assertStringNotContainsString('<iframe', $page);
        $this->assertSame(0, preg_match_all('#<script\b[^>]*\bsrc=#', $page));

        $english = $this->page('en')->assertOk();
        $english->assertSee('Introducing '.__('ui.dashboard.pron.button', [], 'en'));
        $english->assertSee('The video is in Arabic.');
        $english->assertSee('href="'.url('/en/dashboard#generateVoiceSection').'"', false);

        $this->page('ar', 'no-such-film')->assertNotFound();
    }

    /** The page as a visitor in that language gets it (tests register the pages without the language in the address). */
    private function page(string $locale, string $video = 'pronunciation'): TestResponse
    {
        app()->setLocale($locale);

        return $this->getLocalizedRoute('watch', ['video' => $video]);
    }

    public function test_the_announcement_draft_shows_the_film_once_as_the_last_thing_in_the_arabic_part(): void
    {
        $script = (string) file_get_contents(base_path('scripts/support/newsletter_draft_pronunciations.php'));

        // Once, and last in the Arabic part: the member reads the whole email before the film.
        $this->assertSame(1, substr_count($script, "'{video:pronunciation}',"));
        $this->assertSame(1, preg_match("/'body_ar' => implode\\(.*?\\n    \\]\\),\\n/s", $script, $arabic));
        $this->assertMatchesRegularExpression("/'\\{video:pronunciation\\}',\\n    \\]\\),\\n\$/", $arabic[0]);
        // The film is in Arabic: the English part neither repeats it nor links to it in words.
        $this->assertSame(1, preg_match("/'body_en' => implode\\(.*?\\n    \\]\\),\\n/s", $script, $english));
        $this->assertStringNotContainsString('video', $english[0]);
        $this->assertStringNotContainsString('watch', strtolower($english[0]));
        // It never saves a draft whose picture is not on the site.
        $this->assertStringContainsString("SiteVideos::find('pronunciation') === null", $script);
    }
}
