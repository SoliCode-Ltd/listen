<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The studio's text box runs the way its text runs, and a language chosen for a text that will not be
 * translated is explained before Generate is pressed (resources/views/dashboard.blade.php: followText).
 */
class StudioTextLanguageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_says_which_language_will_be_read_and_how_to_change_it(): void
    {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]));

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = $this->getLocalizedRoute('dashboard')->assertOk()->assertSee('id="languageNote"', false);
            // A text in the other language, and one with only a few words of it.
            foreach (['data-pattern' => 'language_follows_text', 'data-pattern-few' => 'language_follows_few_words'] as $attribute => $key) {
                $note = __('ui.dashboard.'.$key, ['translate' => __('ui.dashboard.translate_before_speaking', [], $locale)], $locale);
                $this->assertStringContainsString(':written', $note);
                $this->assertStringContainsString(':chosen', $note);
                $page->assertSee($attribute.'="'.e($note).'"', false);
            }
        }
    }

    /** One rule that names the page's language here, and an English text on the Arabic page runs backwards. */
    public function test_no_style_forces_the_text_box_to_the_pages_direction(): void
    {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]));
        app()->setLocale('ar');
        $css = preg_replace('~/\*.*?\*/~s', '', $this->getLocalizedRoute('dashboard')->assertOk()->getContent().file_get_contents(public_path('css/voice-studio.css')));

        preg_match_all('/([^{}]*(?:textarea\[name="content"\]|\.tag-editor-backdrop)[^{}]*)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);
        $this->assertNotEmpty($rules);
        foreach ($rules as [, $selector, $body]) {
            if (! str_contains($selector, '::placeholder')) {
                $this->assertDoesNotMatchRegularExpression('/(^|[;\s])(direction\s*:|text-align\s*:\s*(left|right))/', $body, trim($selector));
            }
        }
    }
}
