<?php

namespace Tests\Feature;

use App\Filament\Resources\AudioGenerationResource\Pages\ListAudioGenerations;
use App\Filament\Resources\VoiceRatingResource;
use App\Filament\Resources\VoiceRatingResource\Pages\ListVoiceRatings;
use App\Filament\Resources\VoiceRatingResource\Pages\ViewVoiceRatings;
use App\Filament\Widgets\VoiceRatingSummary;
use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VoiceRating;
use App\Models\VoiceRatingEvent;
use App\Support\VoiceRatingLabels;
use App\Support\VoiceRatingStats;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * "Did this sound right?" (App\Services\Ratings\VoiceRatings): one rating per voice, only by the
 * member who made it and only once it is made; every change kept; what the voice and member were
 * kept with it; the studio and the demo carry it; the admin reads it per member.
 */
class VoiceRatingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Staff ids are kept for the request; an earlier test's (ids are reused) must not count here.
        VoiceRatingStats::forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Rating a voice ───────────────────────────────────────────────────────

    public function test_a_member_rates_their_voice_and_each_tap_updates_the_same_one_rating(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();

        $this->rate($member, $voice, 'down')->assertOk()
            ->assertJson(['ok' => true, 'rating' => ['value' => 'down', 'reason' => null, 'note' => null]]);
        // "What was off?": the reason and the note are sent together, as one change.
        $this->rate($member, $voice, 'down', reason: 'wrong_dialect', note: 'The Najdi accent sounds Egyptian.')->assertOk()
            ->assertJson(['rating' => ['value' => 'down', 'reason' => 'wrong_dialect', 'note' => 'The Najdi accent sounds Egyptian.']]);

        $this->assertSame(1, VoiceRating::query()->count());
        $rating = VoiceRating::query()->firstOrFail();
        $this->assertSame([VoiceRating::KIND_AUDIO, $voice->id, $member->id, 'down', 'wrong_dialect'], [$rating->clip_kind, $rating->clip_id, $rating->user_id, $rating->rating, $rating->reason]);
        // What the voice and the member were, kept with it.
        $this->assertSame(['ar-SA', 'ar', 'Zephyr', 'creator', true, false], [$rating->dialect, $rating->language, $rating->voice_name, $rating->plan_slug, $rating->paid, $rating->is_dialogue]);
        $this->assertSame(['down', 'reason'], $rating->events()->pluck('action')->all());
        $this->assertSame('Reason: Wrong dialect, with a note', $rating->events()->get()->last()->label());
    }

    public function test_only_the_member_who_made_the_voice_can_rate_it(): void
    {
        [, $voice] = $this->paidMemberWithVoice();
        $stranger = User::factory()->create(['subscription_status_checked_at' => now()]);

        $this->rate($stranger, $voice, 'up')->assertNotFound();
        $this->assertSame(0, VoiceRating::query()->count());
    }

    public function test_a_voice_being_made_or_one_that_failed_cannot_be_rated(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $voice->update(['status' => 'processing']);
        $this->rate($member, $voice, 'up')->assertStatus(409);

        $voice->update(['status' => 'failed', 'audio_path' => null]);
        $this->rate($member, $voice, 'up')->assertStatus(409);
        $this->assertSame(0, VoiceRating::query()->count());
    }

    public function test_a_wrong_reason_or_a_note_too_long_is_refused(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();

        $this->rate($member, $voice, 'down', reason: 'bad_vibes')->assertUnprocessable();
        $this->rate($member, $voice, 'down', note: str_repeat('a', 201))->assertUnprocessable();
        $this->rate($member, $voice, 'sideways')->assertUnprocessable();
        $this->assertSame(0, VoiceRating::query()->count());
    }

    public function test_changing_ones_mind_counts_the_new_thumb_and_keeps_the_old_one_in_the_history(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->rate($member, $voice, 'down', reason: 'mispronounced')->assertOk();

        Carbon::setTestNow('2026-12-02 10:02:00');
        $this->rate($member, $voice, 'up')->assertOk()->assertJson(['rating' => ['value' => 'up', 'reason' => null, 'note' => null]]);

        $rating = VoiceRating::query()->firstOrFail();
        $this->assertSame(['up', null], [$rating->rating, $rating->reason]);
        $this->assertSame(['down', 'reason', 'up'], $rating->events()->pluck('action')->all());
        $this->assertSame('mispronounced', $rating->events()->where('action', 'reason')->value('reason'));
    }

    public function test_quick_taps_are_one_change_and_a_tap_taken_straight_back_leaves_nothing(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->rate($member, $voice, 'up')->assertOk();
        Carbon::setTestNow('2026-12-02 10:00:02');
        $this->rate($member, $voice, 'down')->assertOk();
        Carbon::setTestNow('2026-12-02 10:00:03');
        $this->rate($member, $voice, 'up')->assertOk();

        $this->assertSame(['up'], VoiceRating::query()->firstOrFail()->events()->pluck('action')->all());

        Carbon::setTestNow('2026-12-02 10:00:04');
        $this->rate($member, $voice, null)->assertOk()->assertJson(['rating' => null]);
        $this->assertSame(0, VoiceRatingEvent::query()->count());
        $this->assertNull(VoiceRating::query()->firstOrFail()->rating);
    }

    public function test_a_thumb_taken_back_and_given_again_with_the_same_reason_is_one_entry(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->rate($member, $voice, 'down')->assertOk();
        $this->rate($member, $voice, 'down', reason: 'robotic')->assertOk();
        Carbon::setTestNow('2026-12-02 10:00:03');
        $this->rate($member, $voice, null)->assertOk();
        Carbon::setTestNow('2026-12-02 10:00:05');
        $this->rate($member, $voice, 'down')->assertOk();
        $this->rate($member, $voice, 'down', reason: 'robotic')->assertOk();

        $this->assertSame(['down', 'reason'], VoiceRating::query()->firstOrFail()->events()->pluck('action')->all());
    }

    public function test_a_rating_changed_on_a_later_visit_is_saved_and_the_last_tap_wins(): void
    {
        // As the owner saw on staging: rated up, the page opened again, changed to down with a
        // reason and a note. The change is saved, and it is what the page shows after a reload.
        [$member, $voice] = $this->paidMemberWithVoice();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->rate($member, $voice, 'up')->assertOk();

        Carbon::setTestNow('2026-12-02 11:00:00');
        $this->rate($member, $voice, 'down')->assertOk()->assertJson(['rating' => ['value' => 'down']]);
        $this->rate($member, $voice, 'down', reason: 'mispronounced', note: 'كلمة الكبسة')->assertOk()
            ->assertJson(['rating' => ['value' => 'down', 'reason' => 'mispronounced', 'note' => 'كلمة الكبسة']]);

        $this->app->forgetScopedInstances();
        $this->actingAs($member)->getJson($this->localizedRoute('dashboard.jobs.show', ['job' => $voice->id]))->assertOk()
            ->assertJsonPath('job.rating.value', 'down')
            ->assertJsonPath('job.rating.reason', 'mispronounced')
            ->assertJsonPath('job.rating.note', 'كلمة الكبسة');

        // A second tab still showing "up", tapped later: the last tap is the rating.
        Carbon::setTestNow('2026-12-02 11:05:00');
        $this->rate($member, $voice, 'up')->assertOk();
        $this->assertSame(['up', null, null], [VoiceRating::query()->firstOrFail()->rating, VoiceRating::query()->firstOrFail()->reason, VoiceRating::query()->firstOrFail()->note]);
        $this->assertSame(1, VoiceRating::query()->count());
    }

    public function test_what_was_said_with_thumbs_down_is_kept_for_when_it_is_given_again(): void
    {
        // Thumbs down with a reason and a note, then thumbs up: the rating counts as up, with no
        // problem in the admin, yet the page still knows what was said, to bring it back.
        [$member, $voice] = $this->paidMemberWithVoice();
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->rate($member, $voice, 'down', reason: 'wrong_dialect', note: 'Sounds Egyptian.')->assertOk()
            ->assertJson(['rating' => ['last_reason' => 'wrong_dialect', 'last_note' => 'Sounds Egyptian.']]);
        Carbon::setTestNow('2026-12-02 10:05:00');
        $this->rate($member, $voice, 'up')->assertOk()
            ->assertJson(['rating' => ['value' => 'up', 'reason' => null, 'note' => null, 'last_reason' => 'wrong_dialect', 'last_note' => 'Sounds Egyptian.']]);
        $this->assertSame([null, null], [VoiceRating::query()->firstOrFail()->reason, VoiceRating::query()->firstOrFail()->note]);

        // After a reload the page has it too, and thumbs down given again brings it back.
        $this->app->forgetScopedInstances();
        $this->actingAs($member)->getJson($this->localizedRoute('dashboard.jobs.show', ['job' => $voice->id]))->assertOk()
            ->assertJsonPath('job.rating.last_reason', 'wrong_dialect')
            ->assertJsonPath('job.rating.last_note', 'Sounds Egyptian.');
        Carbon::setTestNow('2026-12-02 10:10:00');
        $this->rate($member, $voice, 'down', reason: 'wrong_dialect', note: 'Sounds Egyptian.')->assertOk()
            ->assertJson(['rating' => ['value' => 'down', 'reason' => 'wrong_dialect', 'note' => 'Sounds Egyptian.']]);
    }

    public function test_a_dialogue_counts_as_dialogue_and_no_dialect_counts_as_auto(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice([
            'is_dialogue' => true,
            'dialogue_metadata' => ['speakers' => [['name' => 'A', 'voice' => 'Zephyr'], ['name' => 'B', 'voice' => 'Kore']]],
        ]);
        $this->rate($member, $voice, 'down', reason: 'robotic')->assertOk();
        $dialogue = VoiceRating::query()->firstOrFail();
        $this->assertSame('dialogue', $dialogue->group());
        $this->assertSame(['Zephyr', 'Kore'], $dialogue->dialogue_voices);
        $this->assertSame('Dialogue', VoiceRatingLabels::group($dialogue));

        $auto = $this->voiceFor($member, ['dialect' => null]);
        $this->rate($member, $auto, 'up')->assertOk();
        $this->assertSame('auto', VoiceRating::query()->where('clip_id', $auto->id)->firstOrFail()->group());

        $own = $this->voiceFor($member, ['voice_name' => 'cloned_12']);
        $this->rate($member, $own, 'up')->assertOk();
        $this->assertSame('own_voice', VoiceRating::query()->where('clip_id', $own->id)->firstOrFail()->group());
    }

    public function test_a_free_member_rates_a_demo_voice_and_is_shown_as_free_from_the_demo(): void
    {
        $member = User::factory()->create(['subscription_status_checked_at' => now()]);
        $demo = DemoVoiceGeneration::query()->create([
            'user_id' => $member->id, 'primary_identity_hash' => 'h', 'input_text' => 'هلا والله', 'target_language' => 'ar',
            'voice_name' => 'Zephyr', 'voice_tier' => 'hd', 'audio_path' => 'demo/a.mp3', 'dialect' => 'ar-EG', 'metadata' => ['made_in' => 'app_ios'],
        ]);

        $this->send($member, ['kind' => 'demo', 'id' => $demo->id, 'value' => 'down', 'reason' => 'robotic'])->assertOk();

        $rating = VoiceRating::query()->firstOrFail();
        $this->assertSame([VoiceRating::KIND_DEMO, false, 'ar-EG', 'app_ios'], [$rating->clip_kind, $rating->paid, $rating->dialect, $rating->made_in]);
        $this->assertSame('Free · demo', VoiceRatingResource::memberType($member));
        $this->assertSame('Demo · iphone app', VoiceRatingLabels::madeIn($rating));
    }

    // ── The studio and the demo carry it ─────────────────────────────────────

    public function test_the_studio_page_and_its_voices_carry_the_members_rating(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $this->rate($member, $voice, 'down', reason: 'wrong_dialect')->assertOk();
        $this->app->forgetScopedInstances();

        $html = $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk()->getContent();
        $this->assertStringContainsString('&quot;rating&quot;:{&quot;value&quot;:&quot;down&quot;,&quot;reason&quot;:&quot;wrong_dialect&quot;', $html);
        $this->assertStringContainsString('js/voice-rating.js', $html);
        $this->assertStringContainsString('id="generatedAudioRating"', $html);
        $this->assertStringContainsString('Did this sound right?', $html);

        $this->app->forgetScopedInstances();
        $this->actingAs($member)->getJson($this->localizedRoute('dashboard.jobs.show', ['job' => $voice->id]))->assertOk()
            ->assertJsonPath('job.rating.value', 'down');
        $this->app->forgetScopedInstances();
        $this->actingAs($member)->getJson($this->localizedRoute('dashboard.jobs.older').'?before='.($voice->id + 1))->assertOk()
            ->assertJsonPath('jobs.0.rating.reason', 'wrong_dialect');
        $this->app->forgetScopedInstances();
        $this->actingAs($member)->getJson($this->localizedRoute('dashboard.jobs.latest').'?after=0')->assertOk()
            ->assertJsonPath('jobs.0.rating.value', 'down');
    }

    public function test_the_studio_opens_as_it_always_did_while_the_ratings_tables_are_not_there_yet(): void
    {
        [$member] = $this->paidMemberWithVoice();
        Schema::drop('voice_rating_events');
        Schema::drop('voice_ratings');

        $this->actingAs($member)->getLocalizedRoute('dashboard')->assertOk();
        $this->assertFalse(VoiceRatingLabels::ready());
    }

    public function test_the_words_are_there_in_english_and_arabic(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['question', 'up', 'down', 'thanks', 'what_off', 'note_placeholder', 'note_label', 'send', 'sent', 'save_failed', 'close'] as $key) {
                $this->assertNotSame('ui.rating.'.$key, __('ui.rating.'.$key, [], $locale), "{$locale}: {$key}");
            }
            foreach (VoiceRating::REASONS as $reason) {
                $this->assertNotSame('ui.rating.reasons.'.$reason, __('ui.rating.reasons.'.$reason, [], $locale));
            }
        }
        $this->assertSame('هل الصوت كما أردت؟', __('ui.rating.question', [], 'ar'));
    }

    // ── The admin ────────────────────────────────────────────────────────────

    public function test_the_admin_lists_one_entry_per_member_with_their_history_inside(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $second = $this->voiceFor($member);
        $this->rate($member, $voice, 'down', reason: 'wrong_dialect', note: 'Sounds Egyptian.')->assertOk();
        $this->rate($member, $second, 'up')->assertOk();

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListVoiceRatings::class)->assertOk()
            ->assertCanSeeTableRecords([$member])
            ->assertSee('Paid · Creator')
            ->assertSee('Wrong dialect (1)');
        $this->assertSame(1, VoiceRatingResource::getEloquentQuery()->count());

        Livewire::test(ViewVoiceRatings::class, ['record' => $member->getKey()])->assertOk()
            ->assertSee('Sounds Egyptian.')
            ->assertSee('Reason: Wrong dialect, with a note')
            ->assertSee('Thumbs down')
            ->assertSee('Saudi');

        Livewire::test(ListAudioGenerations::class)->assertOk()
            ->filterTable('member_rating', 'down')
            ->assertCanSeeTableRecords([$voice])
            ->assertCanNotSeeTableRecords([$second]);
    }

    public function test_every_admin_number_matches_what_members_did(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $creator = Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'voice_tier' => 'hd', 'is_active' => true,
            'monthly_chars' => 100000, 'max_chars_per_request' => 5000, 'monthly_requests' => 0]);
        $paid = function () use ($creator): User {
            $u = User::factory()->create(['subscription_status_checked_at' => now()]);
            Subscription::query()->create(['user_id' => $u->id, 'plan_id' => $creator->id, 'status' => 'active']);

            return $u;
        };
        $sara = $paid();
        $omar = $paid();
        $layla = User::factory()->create(['subscription_status_checked_at' => now()]);
        $admin = User::factory()->create(['is_admin' => true, 'subscription_status_checked_at' => now()]);

        // Sara: Najdi down with a reason and a note; Egyptian down with a note only; a dialogue up.
        $s1 = $this->voiceFor($sara, ['dialect' => 'ar-SA']);
        $s2 = $this->voiceFor($sara, ['dialect' => 'ar-EG']);
        $s3 = $this->voiceFor($sara, ['is_dialogue' => true, 'dialogue_metadata' => ['speakers' => [['name' => 'A', 'voice' => 'Zephyr'], ['name' => 'B', 'voice' => 'Kore']]]]);
        $this->rate($sara, $s1, 'down', reason: 'wrong_dialect', note: 'Sounds Egyptian.')->assertOk();
        $this->rate($sara, $s2, 'down', note: 'Too fast.')->assertOk();
        $this->rate($sara, $s3, 'up')->assertOk();
        // Omar: Najdi down with no reason; an Auto voice up, down, then up again; a cloned voice down, robotic.
        $o1 = $this->voiceFor($omar, ['dialect' => 'ar-SA']);
        $o2 = $this->voiceFor($omar, ['dialect' => null]);
        $o3 = $this->voiceFor($omar, ['voice_name' => 'cloned_7']);
        $this->rate($omar, $o1, 'down')->assertOk();
        $this->rate($omar, $o2, 'up')->assertOk();
        Carbon::setTestNow('2026-12-02 10:01:00');
        $this->rate($omar, $o2, 'down', reason: 'robotic')->assertOk();
        Carbon::setTestNow('2026-12-02 10:02:00');
        $this->rate($omar, $o2, 'up')->assertOk();
        $this->rate($omar, $o3, 'down', reason: 'robotic')->assertOk();
        // Layla, free, from the demo: Najdi down, wrong dialect.
        $demo = DemoVoiceGeneration::query()->create(['user_id' => $layla->id, 'primary_identity_hash' => 'h', 'input_text' => 'هلا', 'target_language' => 'ar',
            'voice_name' => 'Zephyr', 'voice_tier' => 'hd', 'audio_path' => 'demo/x.mp3', 'dialect' => 'ar-SA']);
        $this->send($layla, ['kind' => 'demo', 'id' => $demo->id, 'value' => 'down', 'reason' => 'wrong_dialect'])->assertOk();
        // The admin's own test: listed, never counted.
        $a1 = $this->voiceFor($admin, ['dialect' => 'ar-SA']);
        $this->rate($admin, $a1, 'down', reason: 'mispronounced')->assertOk();
        VoiceRatingStats::forget();

        // By hand: 7 member ratings standing (Sara 3, Omar 3, Layla 1); up: s3, o2 = 2; down: 5.
        $s = VoiceRatingStats::summary(30);
        $this->assertSame([7, 2, 5, 29, 3, 2, 1, 2], [$s['total'], $s['up'], $s['down'], $s['right_percent'], $s['members'], $s['paid_members'], $s['demo_members'], $s['with_note']]);
        $this->assertSame(['wrong_dialect' => 2, 'mispronounced' => 0, 'robotic' => 1, 'other' => 0], $s['reasons']);
        $this->assertSame(2, $s['no_reason']);
        // Wrong dialect for Saudi (Najdi), twice: the reason and the dialect counted together.
        $this->assertSame('Wrong dialect · '.VoiceRatingLabels::groupLabel('ar-SA').' (2)', $s['top_problem']);

        $rows = collect($s['rows'])->keyBy(fn ($r) => $r['dialect'].' / '.$r['voice']);
        $najdi = $rows[VoiceRatingLabels::groupLabel('ar-SA').' / Zephyr'];
        $this->assertSame([3, 0, 3, 0, 2, 0, 0, 0, 1], [$najdi['rated'], $najdi['up'], $najdi['down'], $najdi['right'], $najdi['wrong_dialect'], $najdi['mispronounced'], $najdi['robotic'], $najdi['other'], $najdi['no_reason']]);
        $egyptian = $rows[VoiceRatingLabels::groupLabel('ar-EG').' / Zephyr'];
        $this->assertSame([1, 1, 0], [$egyptian['down'], $egyptian['no_reason'], $egyptian['other']]);
        $this->assertSame(1, $rows['Dialogue / Zephyr + Kore']['up']);
        $this->assertSame([1, 100], [$rows['Auto / Zephyr']['up'], $rows['Auto / Zephyr']['right']]);
        $this->assertSame(1, $rows["Member's own voice / Own voice"]['robotic']);
        $this->assertSame(7, collect($s['rows'])->sum('rated'));
        $this->assertSame(['Not recorded' => ['rated' => 6, 'down' => 4], 'Demo · not recorded' => ['rated' => 1, 'down' => 1]], $s['made_in']);

        // Each member, as the list shows them.
        $this->assertSame(['rated' => 3, 'up' => 1, 'down' => 2, 'main_problem' => 'Wrong dialect (1)', 'paid' => true, 'type' => 'Paid · Creator'], VoiceRatingStats::member($sara));
        $this->assertSame(['rated' => 3, 'up' => 1, 'down' => 2, 'main_problem' => 'Sounds robotic (1)', 'paid' => true, 'type' => 'Paid · Creator'], VoiceRatingStats::member($omar));
        $this->assertSame('Free · demo', VoiceRatingStats::member($layla)['type']);
        $this->assertSame('Staff / test', VoiceRatingStats::member($admin)['type']);
        $this->assertEqualsCanonicalizing([$sara->id, $omar->id], VoiceRatingStats::paidNow());

        // Omar's Auto voice, in his history: up, down with the reason, up.
        $this->assertSame(['up', 'down', 'reason', 'up'], VoiceRating::query()->where('clip_id', $o2->id)->firstOrFail()->events()->pluck('action')->all());

        // The admin pages read the same numbers.
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(VoiceRatingSummary::class)->assertOk()
            ->assertSee('Wrong dialect · '.VoiceRatingLabels::groupLabel('ar-SA').' (2)')
            ->assertSee('29%')
            ->assertSee('No reason');
        Livewire::test(ListVoiceRatings::class)->assertOk()
            ->assertCanSeeTableRecords([$sara, $omar, $layla, $admin])
            ->set('activeTab', 'paid')->assertCanSeeTableRecords([$sara, $omar])->assertCanNotSeeTableRecords([$layla, $admin])
            ->set('activeTab', 'free')->assertCanSeeTableRecords([$layla])->assertCanNotSeeTableRecords([$sara, $omar, $admin])
            ->set('activeTab', 'staff')->assertCanSeeTableRecords([$admin])->assertCanNotSeeTableRecords([$sara, $layla]);
        Livewire::test(ListAudioGenerations::class)->assertOk()
            ->filterTable('member_rating', 'up')->assertCanSeeTableRecords([$s3, $o2])->assertCanNotSeeTableRecords([$s1, $o1, $o3])
            ->filterTable('member_rating', 'none')->assertCanNotSeeTableRecords([$s1, $s2, $s3, $o1, $o2, $o3]);

        // And so does the every-two-days check, run as the server runs it.
        $out = VoiceRatingStats::report(30);
        $this->assertStringContainsString("Voices rated                                7\n", $out);
        $this->assertStringContainsString("Sounds right                                2 (29%)\n", $out);
        $this->assertStringContainsString("No reason given                             2 (40%)\n", $out);
        $this->assertStringContainsString('Left out: staff and test accounts           1 rating(s)', $out);
        $this->assertStringNotContainsString('Sounds Egyptian.', $out);
        $this->assertStringNotContainsString('Too fast.', $out);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return array{0: User, 1: AudioGeneration} */
    private function paidMemberWithVoice(array $voice = []): array
    {
        $plan = Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'voice_tier' => 'hd', 'is_active' => true,
            'monthly_chars' => 100000, 'max_chars_per_request' => 5000, 'monthly_requests' => 0]);
        $member = User::factory()->create(['subscription_status_checked_at' => now()]);
        Subscription::query()->create(['user_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return [$member, $this->voiceFor($member, $voice)];
    }

    private function voiceFor(User $member, array $values = []): AudioGeneration
    {
        static $n = 0;

        return AudioGeneration::query()->create($values + [
            'user_id' => $member->id, 'user_sequence_number' => ++$n, 'input_text' => 'هلا والله، حياكم.', 'source_language' => 'ar',
            'target_language' => 'ar', 'voice_tier' => 'hd', 'voice_name' => 'Zephyr', 'status' => 'done', 'dialect' => 'ar-SA',
            'audio_path' => 'audio/v'.$n.'.mp3',
        ]);
    }

    private function rate(User $member, AudioGeneration $voice, ?string $value, ?string $reason = null, ?string $note = null): TestResponse
    {
        return $this->send($member, array_filter(['kind' => 'audio', 'id' => $voice->id, 'value' => $value, 'reason' => $reason, 'note' => $note], fn ($v) => $v !== null));
    }

    private function send(User $member, array $body): TestResponse
    {
        return $this->actingAs($member)
            ->withoutMiddleware([ValidateCsrfToken::class, LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->postJson($this->localizedRoute('voice-ratings.store'), $body);
    }
}
