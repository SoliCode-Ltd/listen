<?php

namespace Tests\Feature;

use App\Filament\Resources\PronunciationResource;
use App\Filament\Resources\PronunciationResource\Pages\ListPronunciations;
use App\Filament\Widgets\PronunciationSummary;
use App\Models\AudioGeneration;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Pronunciations;
use App\Support\PronunciationStats;
use App\Support\VoiceRatingStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin → Content → Pronunciations: how much members use the «النُطق» button, added up from
 * what is already kept (the words they saved, and on each voice the saved words that were in
 * it), over the list of the words themselves. Staff and test accounts are counted apart.
 */
class PronunciationAdminPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sara;

    private User $omar;

    protected function setUp(): void
    {
        parent::setUp();
        VoiceRatingStats::forget();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->sara = User::factory()->create(['name' => 'Sara']);
        $this->omar = User::factory()->create(['name' => 'Omar']);
    }

    protected function tearDown(): void
    {
        VoiceRatingStats::forget();
        parent::tearDown();
    }

    private function word(User $member, string $word, string $spoken, ?Carbon $at = null): Pronunciation
    {
        $saved = Pronunciation::query()->create(['user_id' => $member->id, 'word' => $word, 'word_key' => Pronunciations::key($word), 'spoken' => $spoken]);
        if ($at) {
            $saved->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        }

        return $saved;
    }

    /** A voice the member made then; with $words, their saved words that were in its text. */
    private function voice(User $member, Carbon $at, array $words = []): AudioGeneration
    {
        $voice = AudioGeneration::create([
            'user_id' => $member->id, 'input_text' => 'A text.', 'source_language' => 'ar', 'target_language' => 'ar',
            'voice_tier' => 'standard', 'voice_name' => 'ar-XA-Wavenet-A', 'translate' => false, 'status' => 'done',
            'settings_snapshot' => $words === [] ? ['speed' => 1] : ['speed' => 1, 'pronounce' => $words],
        ]);
        $voice->forceFill(['created_at' => $at])->saveQuietly();

        return $voice;
    }

    private function seedUse(): void
    {
        $this->word($this->sara, 'علم', 'عَلَم');
        $this->word($this->sara, 'عمر', 'عُمَر', now()->subDays(10));
        $this->word($this->omar, 'ملك', 'مَلِك');
        $this->word($this->admin, 'كتب', 'كُتُب');

        $this->voice($this->sara, now(), ['عَلَم']);
        $this->voice($this->sara, now()->subDays(3), ['عَلَم', 'عُمَر']);
        $this->voice($this->omar, now()->subDays(20), ['مَلِك']);
        $this->voice($this->sara, now()->subDays(40), ['عَلَم']);   // older than the summary looks
        $this->voice($this->omar, now());                             // no saved word in it
        $this->voice($this->admin, now(), ['كُتُب']);                 // staff: counted apart
    }

    public function test_the_figures_add_up_what_members_saved_and_the_voices_that_used_it(): void
    {
        $this->seedUse();

        $this->assertSame([
            'members' => 2,
            'words' => 3,
            'words_week' => 2,
            'voices' => ['today' => 1, 'week' => 2, 'month' => 3],
            'voice_members' => 2,
            'staff' => ['words' => 1, 'voices' => 1],
        ], PronunciationStats::totals());
    }

    public function test_the_buttons_own_test_accounts_are_counted_with_staff(): void
    {
        $this->seedUse();
        SiteSetting::set(Pronunciations::MEMBERS_SETTING, (string) $this->omar->id);

        $totals = PronunciationStats::totals();
        $this->assertSame(1, $totals['members']);
        $this->assertSame(2, $totals['words']);
        $this->assertSame(['today' => 1, 'week' => 2, 'month' => 2], $totals['voices']);
        $this->assertSame(['words' => 2, 'voices' => 2], $totals['staff']);

        Livewire::actingAs($this->admin)->test(ListPronunciations::class)
            ->assertCanNotSeeTableRecords(Pronunciation::query()->where('user_id', $this->omar->id)->get())
            ->set('activeTab', 'staff')
            ->assertCanSeeTableRecords(Pronunciation::query()->where('user_id', $this->omar->id)->get());
    }

    public function test_with_nothing_saved_every_figure_is_zero(): void
    {
        $this->voice($this->sara, now());

        $totals = PronunciationStats::totals();
        $this->assertSame(0, $totals['members']);
        $this->assertSame(0, $totals['words']);
        $this->assertSame(['today' => 0, 'week' => 0, 'month' => 0], $totals['voices']);
    }

    public function test_the_summary_shows_the_figures_and_who_the_button_is_on_for(): void
    {
        $this->seedUse();
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ADMINS);

        Livewire::actingAs($this->admin)->test(PronunciationSummary::class)
            ->assertSee('Members who saved a word')
            ->assertSee('2 saved in the last 7 days')
            ->assertSee('Voices that used a saved word (30 days)')
            ->assertSee('Today 1 · last 7 days 2')
            ->assertSee('The button is on for: Admin accounts only.')
            ->assertSee('they have 1 saved word and made 1 voice with one in the last 30 days');

        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON);
        Livewire::actingAs($this->admin)->test(PronunciationSummary::class)->assertSee('The button is on for: Everyone.');
    }

    public function test_the_page_lists_members_words_and_keeps_staff_in_their_own_tab(): void
    {
        $this->seedUse();
        $members = Pronunciation::query()->whereIn('user_id', [$this->sara->id, $this->omar->id])->get();
        $staff = Pronunciation::query()->where('user_id', $this->admin->id)->get();

        Livewire::actingAs($this->admin)->test(ListPronunciations::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords($members)
            ->assertCanNotSeeTableRecords($staff)
            ->assertSee('عَلَم')
            ->assertSee('Sara')
            ->searchTable('ملك')
            ->assertCanSeeTableRecords($members->where('word', 'ملك'))
            ->assertCanNotSeeTableRecords($members->where('word', 'علم'));

        Livewire::actingAs($this->admin)->test(ListPronunciations::class)
            ->set('activeTab', 'staff')
            ->assertCanSeeTableRecords($staff)
            ->assertCanNotSeeTableRecords($members);
    }

    public function test_the_page_is_read_only_and_for_admins(): void
    {
        $this->actingAs($this->admin);
        $word = $this->word($this->sara, 'علم', 'عَلَم');

        $this->assertFalse(PronunciationResource::canCreate());
        $this->assertFalse(PronunciationResource::canEdit($word));
        $this->assertFalse(PronunciationResource::canDelete($word));
        $this->get(PronunciationResource::getUrl('index'))->assertOk();

        $this->actingAs($this->sara)->get(PronunciationResource::getUrl('index'))->assertForbidden();
    }
}
