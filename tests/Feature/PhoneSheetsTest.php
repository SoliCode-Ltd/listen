<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * On a phone every list to choose from opens as one sheet from the foot of the screen, the same as
 * History's ⋯ menu: the download formats (in History, inside the ⋯ sheet itself), the studio's
 * dropdowns and speech to text's menus. Wider screens keep their small menus by their buttons.
 */
class PhoneSheetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_studio_and_the_demo_carry_the_one_phone_sheet(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        foreach (['dashboard', 'demo.page'] as $page) {
            $html = $this->actingAs($user)->getLocalizedRoute($page)->getContent();
            if (! str_contains($html, 'listen-shared-scripts')) {
                continue;
            }
            // The sheet itself: phones only, the list moved in while open and back after, every way out.
            $this->assertStringContainsString('window.ListenSheet = window.ListenSheet ||', $html, $page);
            $this->assertStringContainsString("matchMedia('(max-width: 640px)')", $html, $page);
            $this->assertStringContainsString("handle.close(false, 'escape')", $html, $page);
            $this->assertStringContainsString("handle.close(false, 'outside')", $html, $page);
            $this->assertStringContainsString("handle.close(false, 'swipe')", $html, $page);
            $this->assertStringContainsString('.ls-sheet {', $html, $page);
            $this->assertStringContainsString('.ls-backdrop {', $html, $page);
            // The player's download formats open in it on a phone, and offer themselves to History's ⋯.
            $this->assertStringContainsString('formatSheet = window.ListenSheet.open({', $html, $page);
            $this->assertStringContainsString('menuBtn.listenFormatChoice = function()', $html, $page);
        }
    }

    public function test_history_shows_the_formats_in_the_same_sheet_as_its_menu(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $html = $this->actingAs($user)->getLocalizedRoute('dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('function hxMenuFormats(m)', $html);
        $this->assertStringContainsString("if (choice) { m.formats = choice; hxMenuShow(m, 'formats', true); return; }", $html);
        $this->assertStringContainsString("} else if (action === 'format') {", $html);
        // A finger's last place lights no row on a touch screen.
        $this->assertStringContainsString('@media (hover: hover) { .hx-menu-item:hover', $html);
    }

    public function test_the_studio_dropdowns_and_speech_to_text_menus_open_in_it_on_a_phone(): void
    {
        $studio = file_get_contents(public_path('js/voice-studio.js'));
        $this->assertStringContainsString('sheet = window.ListenSheet.open({', $studio);
        $this->assertStringContainsString("e.target.closest('.vs-select, .ls-sheet')", $studio);
        $this->assertStringContainsString('.ls-sheet .vs-select-list {', file_get_contents(public_path('css/voice-studio.css')));

        $transcribe = file_get_contents(public_path('js/transcribe.js'));
        $this->assertStringContainsString('m.__trSheet = window.ListenSheet.open({', $transcribe);
        $this->assertStringContainsString('function menuOf(node)', $transcribe);
        $this->assertStringContainsString('var languageItems = $(\'[data-tr-language-items]\');', $transcribe);
        $css = file_get_contents(public_path('css/transcribe.css'));
        $this->assertStringContainsString('.ls-sheet .tr-menu-list {', $css);
        $this->assertStringNotContainsString('.tr-ed-bar .tr-menu.is-open::before', $css, 'the old sheet of its own is gone');
    }
}
