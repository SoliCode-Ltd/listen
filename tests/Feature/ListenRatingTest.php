<?php

namespace Tests\Feature;

use App\Filament\Resources\ListenRatingResource\Pages\ListListenRatings;
use App\Filament\Widgets\ListenRatingPanel;
use App\Models\AudioGeneration;
use App\Models\ListenRating;
use App\Models\Plan;
use App\Models\User;
use App\Support\PageCopies;
use App\Support\Ratings\ListenRatings;
use App\Support\VoiceRatingStats;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * Members rate Listen itself (App\Support\Ratings\ListenRatings): who is asked and when, what is
 * kept, what counts, what the home page and search engines are shown, and the owner's switches.
 */
class ListenRatingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        VoiceRatingStats::forget();
        ListenRatings::forgetReady();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ListenRatings::forgetReady();

        parent::tearDown();
    }

    // ── Who is asked, and when ───────────────────────────────────────────────

    public function test_a_member_is_asked_once_after_three_finished_voices_and_not_in_their_first_day(): void
    {
        $new = $this->member(voices: 3, age: 2);
        $two = $this->member(voices: 2);
        $ready = $this->member(voices: 3);
        // A failed voice is not a finished one.
        $failed = $this->member(voices: 2);
        $this->voice($failed, 'failed');

        $this->ask($new)->assertOk()->assertExactJson(['ask' => false]);
        $this->ask($two)->assertOk()->assertExactJson(['ask' => false]);
        $this->ask($failed)->assertOk()->assertExactJson(['ask' => false]);
        $this->assertSame(0, ListenRating::query()->count());

        $this->ask($ready)->assertOk()->assertExactJson(['ask' => true]);
        $row = ListenRating::query()->where('user_id', $ready->id)->sole();
        $this->assertSame([1, null], [$row->asked_times, $row->stars]);
        // Shown once: the next voice they hear does not bring it back.
        $this->ask($ready)->assertExactJson(['ask' => false]);
    }

    public function test_not_now_waits_fourteen_days_and_a_second_no_is_final(): void
    {
        $member = $this->member(voices: 3);
        $this->ask($member)->assertExactJson(['ask' => true]);

        Carbon::setTestNow(now()->addDays(13));
        $this->ask($member)->assertExactJson(['ask' => false]);
        Carbon::setTestNow(now()->addDays(2));
        $this->ask($member)->assertExactJson(['ask' => true]);
        $this->assertSame(2, ListenRating::query()->where('user_id', $member->id)->value('asked_times'));

        Carbon::setTestNow(now()->addDays(60));
        $this->ask($member)->assertExactJson(['ask' => false]);
    }

    public function test_nobody_is_asked_with_the_switch_off_everything_off_or_no_table(): void
    {
        $member = $this->member(voices: 3);

        ListenRatings::set(ListenRatings::ASK, false);
        $this->ask($member)->assertExactJson(['ask' => false]);
        // A member can still not be made to rate through the address alone once everything is off.
        ListenRatings::set(ListenRatings::ASK, true);
        ListenRatings::set(ListenRatings::ENABLED, false);
        $this->ask($member)->assertExactJson(['ask' => false]);
        $this->rate($member, 5)->assertStatus(409)->assertJson(['ok' => false]);
        $this->assertSame(0, ListenRating::query()->rated()->count());

        // The files are uploaded before the table is made: nobody is asked, nothing breaks.
        ListenRatings::set(ListenRatings::ENABLED, true);
        Schema::drop('listen_ratings');
        ListenRatings::forgetReady();
        $this->ask($member)->assertOk()->assertExactJson(['ask' => false]);
        $this->studio($member)->assertOk()->assertDontSee('listenRatingPanel', false);
        $this->getLocalizedRoute('home')->assertOk()->assertDontSee('homeRatingsTitle', false);
        $this->assertSame(['count' => 0, 'average' => null], array_intersect_key(ListenRatings::stats(), ['count' => 0, 'average' => 0]));
    }

    // ── What a member gives ──────────────────────────────────────────────────

    public function test_the_stars_are_kept_at_once_and_the_comment_added_to_the_same_rating(): void
    {
        $member = $this->member(voices: 3, plan: 'creator');
        $this->ask($member);

        $this->rate($member, 4)->assertOk()->assertExactJson(['ok' => true, 'stars' => 4]);
        // They change their mind while the sheet is open, then write a comment: one rating.
        $this->rate($member, 5, "  The <b>Egyptian</b> dialect\n sounds real.  ")->assertOk()->assertJson(['stars' => 5]);

        $row = ListenRating::query()->sole();
        $this->assertSame([5, 'The Egyptian dialect sounds real.', 'en', 'creator', 'web'], [$row->stars, $row->comment, $row->locale, $row->plan_slug, $row->made_in]);
        $this->assertNotNull($row->rated_at);
        // Rated: never asked again, and the studio no longer carries the sheet.
        $this->ask($member)->assertExactJson(['ask' => false]);
        $this->studio($member)->assertOk()->assertDontSee('listenRatingPanel', false);

        // Later it cannot be rewritten through the address.
        Carbon::setTestNow(now()->addMinutes(11));
        $this->rate($member, 1, 'changed')->assertOk()->assertJson(['stars' => 5]);
        $this->assertSame([5, 'The Egyptian dialect sounds real.'], [$row->fresh()->stars, $row->fresh()->comment]);
    }

    public function test_only_one_to_five_stars_and_a_short_comment_are_taken_and_only_from_a_member(): void
    {
        $member = $this->member(voices: 3);

        foreach ([0, 6, 'x', null] as $bad) {
            $this->rate($member, $bad)->assertStatus(422);
        }
        $this->rate($member, 5, str_repeat('a', 501))->assertStatus(422);
        // A member the studio has not asked cannot rate through the address alone.
        $this->rate($member, 5)->assertStatus(409);
        $this->rate($this->member(age: 1), 5)->assertStatus(409);
        $this->assertSame(0, ListenRating::query()->count());

        auth()->logout();
        $this->flushSession();
        $this->withoutMiddleware([ValidateCsrfToken::class, LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->postJson($this->localizedRoute('listen-rating.store'), ['stars' => 5])->assertStatus(401);
    }

    public function test_a_rating_from_the_apps_is_kept_with_where_it_was_made(): void
    {
        $member = $this->member(voices: 3);
        $this->ask($member);

        $this->actingAs($member)
            ->withoutMiddleware([ValidateCsrfToken::class, LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) ListenApp/1.2.0 (iOS)')
            ->postJson($this->localizedRoute('listen-rating.store'), ['stars' => 5])->assertOk();

        $this->assertSame('ios', ListenRating::query()->sole()->made_in);
    }

    public function test_the_studio_carries_the_sheet_only_for_a_member_who_may_still_be_asked(): void
    {
        $member = $this->member(voices: 3);

        $this->studio($member)->assertOk()
            ->assertSee('id="listenRatingPanel"', false)
            ->assertSee(__('ui.listen_rating.question'))
            ->assertSee(__('ui.listen_rating.may_show'))
            // Hidden until its moment: it is never on the page from the start.
            ->assertSee('<div class="lr-panel" id="listenRatingPanel" hidden', false);

        ListenRatings::set(ListenRatings::ASK, false);
        $this->studio($member)->assertOk()->assertDontSee('listenRatingPanel', false);
    }

    // ── The owner's direct link ──────────────────────────────────────────────

    /**
     * A member who works through the API is never asked in the studio. The owner sends them
     * /dashboard/rate: the studio opens with the question, even after two askings or with asking
     * switched off, and opening it does not count as an asking.
     */
    public function test_the_owners_link_opens_the_question_for_a_member_the_studio_would_not_ask(): void
    {
        $member = $this->member(voices: 3);
        ListenRating::query()->create(['user_id' => $member->id, 'asked_times' => ListenRatings::ASK_TIMES, 'asked_at' => now()]);
        ListenRatings::set(ListenRatings::ASK, false);
        $this->studio($member)->assertOk()->assertDontSee('listenRatingPanel', false);

        $this->link($member)->assertRedirect($this->localizedRoute('dashboard'));
        $page = $this->studio($member)->assertOk()
            ->assertSee('<div class="lr-panel" id="listenRatingPanel" hidden', false)
            ->getContent();
        $this->assertStringContainsString('"open":true', $page);
        $this->assertStringContainsString('if (cfg.open) { window.setTimeout(show, 700); }', $page);
        // Opened once: the next studio page does not open it again by itself.
        $this->assertStringNotContainsString('"open":true', $this->studio($member)->getContent());

        $this->rate($member, 5)->assertOk()->assertJson(['ok' => true, 'stars' => 5]);
        $this->rate($member, 5, 'The Gulf dialects sound natural.')->assertOk();
        $row = ListenRating::query()->sole();
        $this->assertSame(5, (int) $row->stars);
        $this->assertSame('The Gulf dialects sound natural.', $row->comment);
        $this->assertSame(ListenRatings::ASK_TIMES, (int) $row->asked_times);
    }

    public function test_the_owners_link_works_for_a_member_never_asked_and_does_not_count_as_an_asking(): void
    {
        $member = $this->member(voices: 3);

        $this->link($member)->assertRedirect($this->localizedRoute('dashboard'));
        $this->assertSame(0, ListenRating::query()->count());
        $this->assertStringContainsString('"open":true', $this->studio($member)->getContent());

        $this->rate($member, 4)->assertOk();
        $this->assertSame(0, (int) ListenRating::query()->sole()->asked_times);
        $this->assertSame(4, (int) ListenRating::query()->sole()->stars);
    }

    public function test_the_owners_link_keeps_the_guards_that_protect_the_average(): void
    {
        $refused = [
            'a new account' => $this->member(voices: 3, age: 2),
            'under three finished voices' => $this->member(voices: 2),
        ];
        $rated = $this->member(voices: 3);
        ListenRating::query()->create(['user_id' => $rated->id, 'stars' => 2, 'rated_at' => now()->subDay(), 'asked_times' => 1, 'locale' => 'en', 'made_in' => 'web']);
        $refused['already rated'] = $rated;

        foreach ($refused as $why => $member) {
            $this->link($member)->assertRedirect($this->localizedRoute('dashboard'));
            $this->assertStringNotContainsString('"open":true', $this->studio($member)->getContent(), $why);
            if ($why !== 'already rated') {
                $this->rate($member, 5)->assertStatus(409);
            }
        }
        // A rating once given is not changed through the link.
        $this->rate($rated, 5)->assertOk();
        $this->assertSame(2, (int) ListenRating::query()->where('user_id', $rated->id)->value('stars'));

        // With the whole feature off, the link opens nothing and nothing is taken.
        $member = $this->member(voices: 3);
        ListenRatings::set(ListenRatings::ENABLED, false);
        $this->link($member)->assertRedirect($this->localizedRoute('dashboard'));
        $this->rate($member, 5)->assertStatus(409);
        $this->assertSame(1, ListenRating::query()->count());
    }

    public function test_without_the_link_an_eligible_member_still_cannot_rate_through_the_address_alone(): void
    {
        $this->rate($this->member(voices: 3), 5)->assertStatus(409);
        $this->assertSame(0, ListenRating::query()->count());
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in_and_brought_back_to_the_link(): void
    {
        $response = $this->getLocalizedRoute('listen-rating.open');
        $response->assertRedirect();
        $this->assertStringContainsString('/login', (string) $response->headers->get('Location'));
        $this->assertSame(route('listen-rating.open'), session('url.intended'));
        $this->assertStringEndsWith('/dashboard/rate', route('listen-rating.open'));
    }

    // ── What counts ──────────────────────────────────────────────────────────

    /**
     * The studio's pickers (voice, dialect, emotion) stay in the page after they close, folded
     * inside a hidden box: a member who had opened one was never asked, because the page took the
     * folded picker for an open dialog. Only a dialog that is on screen makes the question wait.
     */
    public function test_a_closed_picker_left_in_the_page_does_not_stop_the_question(): void
    {
        $page = $this->studio($this->member(voices: 3))->assertOk()->getContent();

        $this->assertStringContainsString('function onScreen(el) { return el.getClientRects().length > 0; }', $page);
        $this->assertStringContainsString("document.querySelectorAll('.ls-sheet, dialog[open], [aria-modal=\"true\"]:not([hidden])'), onScreen)", $page);
        $this->assertStringNotContainsString("Boolean(document.querySelector('.ls-sheet, dialog[open]", $page);
    }

    public function test_the_figures_leave_out_staff_and_what_the_owner_left_out(): void
    {
        $this->rated(5);
        $this->rated(4);
        $spam = $this->rated(1, 'buy my course');
        $admin = User::factory()->create(['is_admin' => true]);
        ListenRating::query()->create(['user_id' => $admin->id, 'stars' => 1, 'rated_at' => now()]);
        // Asked, not answered: not a rating.
        ListenRating::query()->create(['user_id' => $this->member()->id, 'asked_times' => 1, 'asked_at' => now()]);
        VoiceRatingStats::forget();
        ListenRatings::changed();

        $this->assertSame(['count' => 3, 'average' => 3.3], array_intersect_key(ListenRatings::stats(), ['count' => 0, 'average' => 0]));

        ListenRatings::leaveOut($spam, true);
        $stats = ListenRatings::stats();
        $this->assertSame([2, 4.5, 1, 1, 0], [$stats['count'], $stats['average'], $stats['stars'][5], $stats['stars'][4], $stats['stars'][1]]);

        ListenRatings::leaveOut($spam->fresh(), false);
        $this->assertSame(3, ListenRatings::stats()['count']);
    }

    // ── The home page and search engines ─────────────────────────────────────

    public function test_the_home_page_shows_nothing_by_default_however_many_ratings_there_are(): void
    {
        $this->enoughForHome();

        $this->assertFalse(ListenRatings::homeSwitch());
        $this->assertNull(ListenRatings::home('en'));
        $this->assertNull(ListenRatings::forSearchEngines('en'));
        $this->getLocalizedRoute('home')->assertOk()
            ->assertDontSee('homeRatingsTitle', false)
            ->assertDontSee('aggregateRating', false);
    }

    public function test_switched_on_the_last_section_shows_the_real_figures_and_chosen_comments_and_search_engines_are_told(): void
    {
        $featured = $this->enoughForHome();
        ListenRatings::set(ListenRatings::HOME, true);

        $home = ListenRatings::home('en');
        $this->assertNotNull($home);
        $this->assertSame([8, 4.8, 6], [$home['count'], $home['average'], count($home['comments'])]);

        $html = (string) $this->getLocalizedRoute('home')->assertOk()
            ->assertSee('id="homeRatingsTitle"', false)
            ->assertSee(__('ui.listen_rating.home_title'))
            ->assertSee('from 8 ratings')
            ->assertSee('<strong dir="ltr">4.8</strong>', false)
            ->getContent();
        // A member is shown by first name and last initial, never the whole name or the email.
        $this->assertStringContainsString('<b><bdi>Mona A.</bdi></b>', $html);
        $this->assertStringNotContainsString('Mona Ahmed', $html);
        $this->assertStringNotContainsString((string) $featured[0]->user->email, $html);
        $this->assertStringContainsString('Great voices number 1', $html);
        // The rating search engines are given is the one on the page.
        $this->assertMatchesRegularExpression('/"aggregateRating":\{"@type":"AggregateRating","ratingValue":"4\.8","ratingCount":8,"bestRating":"5","worstRating":"1"\}/', $html);
        // The section is after the page's main part, before the footer.
        $this->assertGreaterThan(strpos($html, '</main>'), strpos($html, 'homeRatingsTitle'));
        // Only the home page says it.
        $this->getLocalizedRoute('pricing')->assertOk()->assertDontSee('aggregateRating', false)->assertDontSee('homeRatingsTitle', false);

        // In Arabic, with Arabic words around the same figures.
        app()->setLocale('ar');
        $this->getLocalizedRoute('home')->assertOk()->assertSee('ماذا يقول الأعضاء')->assertSee('<strong dir="ltr">4.8</strong>', false);
        app()->setLocale('en');
    }

    public function test_the_section_waits_for_enough_ratings_and_six_chosen_comments_and_goes_with_any_switch(): void
    {
        $featured = $this->enoughForHome();
        ListenRatings::set(ListenRatings::HOME, true);
        $this->assertNotNull(ListenRatings::home('en'));

        // Fewer ratings than the owner's number.
        ListenRatings::set(ListenRatings::MINIMUM, 9);
        $this->assertNull(ListenRatings::home('en'));
        $this->assertNull(ListenRatings::forSearchEngines('en'));
        $this->assertSame([false, true, 8, 9, 6, 6], array_values(ListenRatings::homeStatus()));
        ListenRatings::set(ListenRatings::MINIMUM, 8);
        $this->assertNotNull(ListenRatings::home('en'));

        // One chosen comment taken off: five are too few.
        ListenRatings::feature($featured[0], false);
        $this->assertNull(ListenRatings::home('en'));
        $this->getLocalizedRoute('home')->assertOk()->assertDontSee('homeRatingsTitle', false)->assertDontSee('aggregateRating', false);
        ListenRatings::feature($featured[0]->fresh(), true);
        $this->assertNotNull(ListenRatings::home('en'));

        // Everything off: the section and the search engines' rating go with it.
        ListenRatings::set(ListenRatings::ENABLED, false);
        $this->assertNull(ListenRatings::home('en'));
        $this->getLocalizedRoute('home')->assertOk()->assertDontSee('homeRatingsTitle', false)->assertDontSee('aggregateRating', false);
    }

    public function test_only_a_counted_rating_with_a_comment_and_a_name_can_be_shown_and_leaving_out_takes_it_off(): void
    {
        $plain = $this->rated(5);
        $nameless = $this->rated(5, 'Nice', name: 'someone@example.com');
        $good = $this->rated(5, 'Nice', name: 'Omar Tariq');

        ListenRatings::feature($plain, true);
        ListenRatings::feature($nameless, true);
        ListenRatings::feature($good, true);
        $this->assertSame([null, null, true], [$plain->fresh()->featured_at, $nameless->fresh()->featured_at, $good->fresh()->featured_at !== null]);
        $this->assertSame('Omar T.', $good->fresh()->publicName());

        ListenRatings::leaveOut($good->fresh(), true);
        $this->assertNull($good->fresh()->featured_at);
    }

    // ── The admin ────────────────────────────────────────────────────────────

    public function test_the_admin_lists_ratings_with_the_figures_and_the_switches_work(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $a = $this->rated(5, 'Love it', name: 'Mona Ahmed');
        $b = $this->rated(2, 'Too slow', name: 'Rania Hassan');
        $asked = ListenRating::query()->create(['user_id' => $this->member()->id, 'asked_times' => 1, 'asked_at' => now()]);
        VoiceRatingStats::forget();
        ListenRatings::changed();

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListListenRatings::class)->assertOk()
            ->assertCanSeeTableRecords([$a, $b])
            ->assertCanNotSeeTableRecords([$asked])
            ->assertSee('Love it')->assertSee('Too slow')
            ->callTableAction('feature', $a)
            ->callTableAction('leave_out', $b);
        $this->assertNotNull($a->fresh()->featured_at);
        $this->assertNotNull($b->fresh()->left_out_at);

        Livewire::test(ListenRatingPanel::class)->assertOk()
            ->assertSee('Ask members to rate Listen')
            ->assertSee('Show the rating on the home page')
            ->assertSee('Ratings switched on')
            // One counted rating now: 5.0.
            ->assertSee('5.0')
            // Off by default on the home page; the rest on.
            ->assertSee('Switched off by you.')
            ->call('flip', 'home')
            ->assertSee('Waiting')
            ->set('minimum', 1)->call('saveMinimum')
            ->call('flip', 'ask');
        $this->assertSame([true, false, 1, true], [ListenRatings::homeSwitch(), ListenRatings::asks(), ListenRatings::minimum(), ListenRatings::enabled()]);

        Livewire::test(ListenRatingPanel::class)->call('flip', 'enabled');
        $this->assertFalse(ListenRatings::enabled());
    }

    public function test_a_member_cannot_use_the_admins_switches(): void
    {
        $member = $this->member();
        $this->actingAs($member);

        Livewire::test(ListenRatingPanel::class)->call('flip', 'home')->set('minimum', 1)->call('saveMinimum')->call('flip', 'enabled');

        $this->assertSame([false, ListenRatings::DEFAULT_MINIMUM, true], [ListenRatings::homeSwitch(), ListenRatings::minimum(), ListenRatings::enabled()]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function member(int $voices = 0, int $age = 72, ?string $plan = null, string $name = 'Test Member'): User
    {
        $member = User::factory()->create(['name' => $name, 'created_at' => now()->subHours($age), 'subscription_status_checked_at' => now()]);
        if ($plan !== null) {
            $p = Plan::query()->where('slug', $plan)->first() ?? Plan::factory()->create(['slug' => $plan, 'name' => ucfirst($plan), 'price_cents' => 2200, 'is_active' => true]);
            \App\Models\Subscription::query()->create(['user_id' => $member->id, 'plan_id' => $p->id, 'status' => 'active']);
        }
        for ($i = 0; $i < $voices; $i++) {
            $this->voice($member);
        }

        return $member;
    }

    private function voice(User $member, string $status = 'done'): AudioGeneration
    {
        static $n = 0;

        return AudioGeneration::query()->create([
            'user_id' => $member->id, 'user_sequence_number' => ++$n, 'input_text' => 'هلا والله، حياكم.', 'source_language' => 'ar',
            'target_language' => 'ar', 'voice_tier' => 'hd', 'voice_name' => 'Zephyr', 'status' => $status, 'dialect' => 'ar-SA',
            'audio_path' => 'audio/lr'.$n.'.mp3',
        ]);
    }

    private function rated(int $stars, ?string $comment = null, string $name = 'Test Member'): ListenRating
    {
        $rating = ListenRating::query()->create(['user_id' => $this->member(name: $name)->id, 'stars' => $stars, 'comment' => $comment, 'rated_at' => now(), 'locale' => 'en', 'made_in' => 'web']);
        ListenRatings::changed();

        return $rating;
    }

    /**
     * Eight counted ratings (six fives with comments, shown on the home page; two fours), with
     * the owner's number set to eight: all the section needs but its switch.
     *
     * @return list<ListenRating>
     */
    private function enoughForHome(): array
    {
        $featured = [];
        foreach (['Mona Ahmed', 'Khalid Saleh', 'Rania Hassan', 'Omar Tariq', 'Sara Mansour', 'Yousef Karim'] as $i => $name) {
            $r = $this->rated(5, 'Great voices number '.($i + 1), name: $name);
            $r->forceFill(['featured_at' => now()->subMinutes($i)])->save();
            $featured[] = $r->load('user');
        }
        // 6 × 5 and 2 × 4: 4.75, shown as 4.8.
        $this->rated(4);
        $this->rated(4);
        ListenRatings::set(ListenRatings::MINIMUM, 8);
        rescue(fn () => PageCopies::forget(), null, false);

        return $featured;
    }

    private function ask(User $member): TestResponse
    {
        return $this->actingAs($member)
            ->withoutMiddleware([ValidateCsrfToken::class, LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->postJson($this->localizedRoute('listen-rating.ask'));
    }

    private function rate(User $member, mixed $stars, ?string $comment = null): TestResponse
    {
        return $this->actingAs($member)
            ->withoutMiddleware([ValidateCsrfToken::class, LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->postJson($this->localizedRoute('listen-rating.store'), array_filter(['stars' => $stars, 'comment' => $comment], fn ($v) => $v !== null));
    }

    private function link(User $member): TestResponse
    {
        return $this->actingAs($member)
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('listen-rating.open'));
    }

    private function studio(User $member): TestResponse
    {
        return $this->actingAs($member)
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('dashboard'));
    }
}
