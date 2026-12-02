<?php

namespace Tests\Feature;

use App\Filament\Resources\NewsletterResource\Pages\EditNewsletter;
use App\Models\Newsletter;
use App\Models\User;
use App\Services\Newsletter\NewsletterRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A newsletter can show the apps' store badges ({store_badges} on a line of its own), as the
 * footer does, and can be saved with no button.
 */
class NewsletterStoreBadgesTest extends TestCase
{
    use RefreshDatabase;

    private function newsletter(array $attributes = []): Newsletter
    {
        return Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'language' => Newsletter::LANGUAGE_BOTH,
            'body_en' => "## Get the app\n\n{store_badges}\n\nThanks.",
            'body_ar' => "## حمّل التطبيق\n\n{store_badges}\n\nشكراً.",
            'cta_label_en' => '',
            'cta_url_en' => '',
            'cta_label_ar' => '',
            'cta_url_ar' => '',
        ], $attributes));
    }

    public function test_the_badges_show_in_each_language_google_play_first_as_pictures_email_shows(): void
    {
        config(['app.url' => 'https://listenai.studio']);
        $renderer = app(NewsletterRenderer::class);
        $newsletter = $this->newsletter();

        foreach (['en', 'ar'] as $lang) {
            $only = $this->newsletter(['language' => $lang]);
            $html = $renderer->html($only, $lang, [], true);

            $this->assertStringContainsString('images/partners/google-play-badge-'.$lang.'.png', $html, $lang);
            $this->assertStringContainsString('images/partners/app-store-badge-'.$lang.'.png', $html, $lang);
            $this->assertStringNotContainsString('.svg', $html, $lang);
            $this->assertLessThan(strpos($html, 'app-store-badge-'), strpos($html, 'google-play-badge-'), $lang);
            $this->assertStringContainsString('href="https://listenai.studio/android"', $html, $lang);
            $this->assertStringContainsString('href="https://listenai.studio/ios"', $html, $lang);
            $this->assertStringNotContainsString('{store_badges}', $html, $lang);
            $this->assertStringContainsString('alt="'.e(__('ui.footer.play_badge', [], $lang)).'"', $html, $lang);
            $this->assertStringContainsString('alt="'.e(__('ui.footer.app_store_badge', [], $lang)).'"', $html, $lang);
            // No button when none is set.
            $this->assertStringNotContainsString('border-radius:999px', $html, $lang);
        }

        $text = $renderer->text($newsletter, 'en', [], true);
        $this->assertStringContainsString("Android: https://listenai.studio/android\niPhone: https://listenai.studio/ios", $text);
        $this->assertStringNotContainsString('{store_badges}', $text);
        $textAr = $renderer->text($newsletter, 'ar', [], true);
        $this->assertStringContainsString("الأندرويد: https://listenai.studio/android\nالآيفون: https://listenai.studio/ios", $textAr);
        $this->assertStringNotContainsString('{store_badges}', $textAr);
    }

    public function test_the_badge_pictures_are_there_and_sharp_enough_for_email(): void
    {
        foreach (['en', 'ar'] as $lang) {
            foreach (['google-play-badge-'.$lang.'.png' => 62, 'app-store-badge-'.$lang.'.png' => 43] as $file => $shownHeight) {
                $size = getimagesize(public_path('images/partners/'.$file));
                $this->assertNotFalse($size, $file);
                $this->assertGreaterThanOrEqual($shownHeight * 3, $size[1], $file.' is at least three times the height it is shown at');
            }
        }
    }

    public function test_the_words_are_left_alone_inside_a_sentence(): void
    {
        $html = app(NewsletterRenderer::class)->html($this->newsletter([
            'language' => 'en',
            'body_en' => 'Write {store_badges} on its own line.',
        ]), 'en', [], true);

        $this->assertStringContainsString('Write {store_badges} on its own line.', $html);
        $this->assertStringNotContainsString('google-play-badge', $html);
    }

    public function test_an_email_with_no_button_can_be_saved_in_the_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newsletter = $this->newsletter(['cta_label_en' => 'Old', 'cta_url_en' => 'https://listenai.studio/en/billing']);

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->fillForm(['cta_label_en' => '', 'cta_url_en' => '', 'cta_label_ar' => '', 'cta_url_ar' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $newsletter->refresh();
        $this->assertSame('', (string) $newsletter->cta_label_en);
        $this->assertSame('', (string) $newsletter->cta_url_en);
    }

    public function test_a_button_label_still_needs_its_link_and_a_link_its_label(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newsletter = $this->newsletter();

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->fillForm(['cta_label_en' => 'Open the app', 'cta_url_en' => ''])
            ->call('save')
            ->assertHasFormErrors(['cta_url_en' => 'required_with']);

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->fillForm(['cta_label_en' => '', 'cta_url_en' => 'https://listenai.studio/ios'])
            ->call('save')
            ->assertHasFormErrors(['cta_label_en' => 'required_with']);
    }
}
