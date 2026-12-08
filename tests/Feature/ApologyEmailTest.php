<?php

namespace Tests\Feature;

use App\Exceptions\TranslationFailedException;
use App\Filament\Pages\ApologyEmailPage;
use App\Mail\ApologyMail;
use App\Models\GenerationError;
use App\Models\User;
use App\Models\VoiceApology;
use App\Services\Newsletter\ApologyEmail;
use App\Services\Newsletter\NewsletterPace;
use App\Services\Tts\PremiumVoiceUnavailableException;
use App\Support\GenerationMessage;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * A member whose voice failed twice on a fault of ours is told sorry by email, once, when
 * the voices are seen working again (App\Services\Newsletter\ApologyEmail). Never for a
 * text that was refused, never to a member who got their voice meanwhile, never twice.
 */
class ApologyEmailTest extends TestCase
{
    use RefreshDatabase;

    private const BUSY = 'ui.backend.premium_voices_busy';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->email()->save(['enabled' => true]);
    }

    public function test_two_failures_of_ours_get_one_apology_in_both_languages_once_the_voices_work_again(): void
    {
        $member = User::factory()->create(['name' => 'Huda Salem']);
        $this->failed($member, 45);
        $this->failed($member, 44);
        $this->made(User::factory()->create(), 20);

        $this->assertSame(['sent' => 1, 'left_out' => 0, 'failed' => 0, 'waiting' => 0], $this->email()->run());

        Mail::assertSent(ApologyMail::class, 1);
        Mail::assertSent(ApologyMail::class, function (ApologyMail $mail) use ($member): bool {
            $html = $mail->render();

            return $mail->hasTo($member->email)
                && str_contains($mail->subjectLine, "Sorry, your voice didn't come through")
                && str_contains($mail->subjectLine, 'نعتذر، لم يكتمل صوتك في إسمع')
                && str_contains($html, 'Hi Huda,')
                && str_contains($html, 'أهلاً Huda،')
                && str_contains($html, 'Our voices were in very high demand at that moment')
                && str_contains($html, 'شهدت أصواتنا إقبالاً كبيراً في تلك اللحظة')
                // Formatted: the bold words and the three points, never the stars or dashes themselves.
                && str_contains($html, 'No credits were used.</strong>')
                && str_contains($html, 'لم يُخصم أي رصيد من حسابك.</strong>')
                && ! str_contains($html, '**')
                && ! str_contains($html, '- <strong')
                && str_contains($mail->textBody, '- No credits were used. Your balance is exactly as it was.')
                && str_contains($html, '/en/dashboard')
                && str_contains($html, '/ar/dashboard')
                && str_contains($html, 'Create my voice')
                && str_contains($html, 'أنشئ صوتي')
                // An account message: nothing to unsubscribe from.
                && ! str_contains(strtolower($html), 'unsubscribe');
        });

        $row = VoiceApology::query()->sole();
        $this->assertSame([$member->id, 2, VoiceApology::SENT, 'premium', $member->email, 1], [$row->user_id, $row->failures, $row->status, $row->kinds, $row->email, $row->tries]);
        $this->assertNotNull($row->sent_at);

        // The next passes find it answered.
        $this->email()->run();
        $this->artisan('listen:apology-emails')->assertSuccessful();
        Mail::assertSent(ApologyMail::class, 1);
        $this->assertSame(1, VoiceApology::query()->count());
    }

    public function test_it_is_off_until_it_is_switched_on_and_then_keeps_nothing(): void
    {
        $this->assertSame('0', ApologyEmail::defaults()['enabled']);
        $this->email()->save(['enabled' => false]);
        $this->owedOne();

        $this->assertSame(0, array_sum($this->email()->run()));
        $this->artisan('listen:apology-emails')->expectsOutputToContain('is off')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame(0, VoiceApology::query()->count());
        // The admin still sees who would get it.
        $this->assertSame([ApologyEmail::STATE_DUE], array_column($this->email()->cases(), 'state'));
    }

    public function test_a_server_that_is_not_the_live_site_never_sends_it(): void
    {
        config(['listen.live_actions' => false]);
        $this->owedOne();

        $this->assertSame(0, array_sum($this->email()->run()));

        Mail::assertNothingSent();
        $this->assertSame(0, VoiceApology::query()->count());
        $this->assertSame('This is not the live site: it never emails members.', $this->email()->blocker());
    }

    public function test_one_failure_is_not_enough_and_neither_are_two_more_than_a_day_apart(): void
    {
        $once = User::factory()->create();
        $this->failed($once, 45);

        $apart = User::factory()->create();
        $this->failed($apart, 60 * 30);
        $this->failed($apart, 45);
        $this->made(User::factory()->create(), 20);

        $this->assertSame([], $this->email()->cases());
        $this->email()->run();
        Mail::assertNothingSent();
    }

    public function test_a_failure_that_was_about_the_text_is_never_apologised_for(): void
    {
        $member = User::factory()->create();
        // Refused by Listen, not read by the premium voices, and a translation that could not be made.
        $this->failed($member, 50, 'ui.backend.generation_content_refused');
        $this->failed($member, 49, 'ui.backend.premium_text_refused');
        $this->failed($member, 48, 'ui.backend.translation_failed');
        // The sentence kept when nothing else explains it, with an error that is about the text.
        $unexplained = $this->failed($member, 47, 'ui.backend.dashboard_voice_generation_failed_try_again', ['voice_tier' => 'standard']);
        $this->error($member, 47, ['subject_type' => 'audio_generation', 'subject_id' => $unexplained, 'source' => 'dashboard', 'message' => 'Google TTS HTTP 400: INVALID_ARGUMENT sentences that are too long']);
        // One of ours, which alone is not enough.
        $this->failed($member, 46);
        $this->made(User::factory()->create(), 20);

        $this->assertSame([], $this->email()->cases());
        $this->email()->run();
        Mail::assertNothingSent();
    }

    public function test_an_unexplained_failure_counts_when_its_error_is_not_about_the_text(): void
    {
        $member = User::factory()->create();
        $first = $this->failed($member, 47, 'ui.backend.dashboard_voice_generation_failed_try_again', ['voice_tier' => 'standard']);
        $this->error($member, 47, ['subject_type' => 'audio_generation', 'subject_id' => $first, 'source' => 'dashboard', 'message' => 'cURL error 28: Operation timed out']);
        // A voice that took too long and was stopped keeps no error at all.
        $this->failed($member, 46, 'ui.backend.generation_stuck_refunded', ['voice_tier' => 'standard']);
        $this->made(User::factory()->create(), 20, ['voice_tier' => 'standard']);

        $this->assertSame(1, $this->email()->run()['sent']);
        $this->assertSame('standard', VoiceApology::query()->sole()->kinds);
    }

    public function test_requests_made_with_a_developer_key_do_not_count(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 45, self::BUSY, ['api_key_id' => 7]);
        $this->failed($member, 44, self::BUSY, ['api_key_id' => 7]);
        $this->made(User::factory()->create(), 20);

        $this->assertSame([], $this->email()->cases());
    }

    public function test_it_waits_half_an_hour_after_the_last_failure(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 12);
        $this->failed($member, 10);

        $case = $this->email()->cases()[0];
        $this->assertSame(ApologyEmail::STATE_WAITING, $case['state']);
        $this->assertStringContainsString('less than 30 minutes ago', $case['why']);
        $this->assertSame(['sent' => 0, 'left_out' => 0, 'failed' => 0, 'waiting' => 1], $this->email()->run());
        $this->assertSame(0, VoiceApology::query()->count());

        $this->travel(25)->minutes();
        $this->made(User::factory()->create(), 5);

        $this->assertSame(1, $this->email()->run()['sent']);
        Mail::assertSent(ApologyMail::class, 1);
    }

    public function test_a_member_who_made_a_voice_after_the_failures_gets_no_email(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 45);
        $this->failed($member, 44);
        $this->made($member, 40);

        $this->assertSame(['sent' => 0, 'left_out' => 1, 'failed' => 0, 'waiting' => 0], $this->email()->run());

        Mail::assertNothingSent();
        $row = VoiceApology::query()->sole();
        $this->assertSame([VoiceApology::SKIPPED, 'they made a voice after it failed'], [$row->status, $row->note]);

        // Kept once: the next pass has nothing left to say about it.
        $this->assertSame(0, array_sum($this->email()->run()));
        $this->assertSame(1, VoiceApology::query()->count());
    }

    public function test_a_voice_made_in_the_free_demo_counts_as_having_their_voice(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 45);
        $this->failed($member, 44);
        $this->madeInDemo($member, 40);

        $this->assertSame(1, $this->email()->run()['left_out']);
        Mail::assertNothingSent();
    }

    public function test_it_waits_until_the_same_kind_of_voice_has_been_made_again(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 45);
        $this->failed($member, 44);
        // A standard voice, a premium one made before the failures, and a cloned one say nothing about premium voices now.
        $other = User::factory()->create();
        $this->made($other, 20, ['voice_tier' => 'standard']);
        $this->made($other, 50);
        $this->made($other, 20, ['voice_name' => 'cloned_3']);

        $case = $this->email()->cases()[0];
        $this->assertSame(ApologyEmail::STATE_WAITING, $case['state']);
        $this->assertStringContainsString('no premium voice has been made since', $case['why']);
        $this->assertSame(1, $this->email()->run()['waiting']);
        Mail::assertNothingSent();

        $this->madeInDemo($other, 5);
        $this->assertSame(1, $this->email()->run()['sent']);
    }

    public function test_a_designed_voice_waits_for_a_designed_voice_and_a_cloned_one_for_a_cloned_one(): void
    {
        $designed = User::factory()->create();
        $this->failed($designed, 45, 'ui.backend.designed_voices_our_limit', ['voice_name' => 'designed_12']);
        $this->failed($designed, 44, 'ui.backend.designed_voices_our_limit', ['voice_name' => 'designed_12']);
        $cloned = User::factory()->create();
        $this->failed($cloned, 45, 'ui.backend.cloned_voices_our_limit', ['voice_name' => 'cloned_5']);
        $this->failed($cloned, 44, 'ui.backend.cloned_voices_our_limit', ['voice_name' => 'cloned_5']);
        $other = User::factory()->create();
        $this->made($other, 20);

        $this->assertSame(['designed', 'cloned'], array_map(fn (array $case): string => $case['kinds'][0], $this->email()->cases()));
        $this->assertSame(2, $this->email()->run()['waiting']);

        $this->made($other, 10, ['voice_name' => 'designed_40']);
        $this->assertSame(['sent' => 1, 'left_out' => 0, 'failed' => 0, 'waiting' => 1], $this->email()->run());
        Mail::assertSent(ApologyMail::class, fn (ApologyMail $mail): bool => $mail->hasTo($designed->email));

        $this->made($other, 5, ['voice_name' => 'cloned_9']);
        $this->assertSame(1, $this->email()->run()['sent']);
        Mail::assertSent(ApologyMail::class, 2);
    }

    public function test_it_waits_while_that_kind_of_voice_is_still_failing_for_someone(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 45);
        $this->failed($member, 44);
        $other = User::factory()->create();
        $this->made($other, 20);
        $this->failed($other, 5);

        $case = collect($this->email()->cases())->firstWhere('user_id', $member->id);
        $this->assertSame(ApologyEmail::STATE_WAITING, $case['state']);
        $this->assertStringContainsString('may still be failing', $case['why']);

        // A standard voice failing says nothing about premium ones.
        DB::table('audio_generations')->where('user_id', $other->id)->where('status', 'failed')->update(['voice_tier' => 'standard']);
        $this->assertSame(1, $this->email()->run()['sent']);
    }

    public function test_after_a_day_without_seeing_the_voices_work_the_moment_has_passed(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 60 * 25 + 5);
        $this->failed($member, 60 * 25);

        $this->assertSame(1, $this->email()->run()['left_out']);

        Mail::assertNothingSent();
        $this->assertStringContainsString('more than 24 hours passed', (string) VoiceApology::query()->sole()->note);
    }

    public function test_a_member_gets_at_most_one_apology_in_a_week(): void
    {
        $member = User::factory()->create();
        $this->owedOne($member);
        $this->assertSame(1, $this->email()->run()['sent']);

        $this->travel(3)->days();
        $this->owedOne($member);
        $this->assertSame(['sent' => 0, 'left_out' => 1, 'failed' => 0, 'waiting' => 0], $this->email()->run());
        $this->assertStringContainsString('they were sent an apology on', (string) VoiceApology::query()->latest('id')->first()->note);

        $this->travel(5)->days();
        $this->owedOne($member);
        $this->assertSame(1, $this->email()->run()['sent']);
        Mail::assertSent(ApologyMail::class, 2);
    }

    public function test_failures_already_answered_are_never_answered_again(): void
    {
        $member = User::factory()->create();
        $ids = [$this->failed($member, 45), $this->failed($member, 44)];
        $this->made(User::factory()->create(), 20);
        $this->assertSame(1, $this->email()->run()['sent']);

        // One more failure alone is one, not three.
        $this->travel(8)->days();
        $this->failed($member, 40);
        // And an old failed voice saved again later (hidden by an admin, say) did not fail again.
        DB::table('audio_generations')->whereIn('id', $ids)->update(['updated_at' => now()]);
        $this->made(User::factory()->create(), 20);

        $this->assertSame([], $this->email()->cases());
        $this->assertSame(0, array_sum($this->email()->run()));
        Mail::assertSent(ApologyMail::class, 1);
    }

    public function test_a_long_run_of_failures_is_one_apology(): void
    {
        $member = User::factory()->create();
        foreach (range(1, 67) as $i) {
            $this->failed($member, 40 + $i);
        }
        $this->made(User::factory()->create(), 20);

        $this->assertSame(1, $this->email()->run()['sent']);

        Mail::assertSent(ApologyMail::class, 1);
        $this->assertSame(67, VoiceApology::query()->sole()->failures);
    }

    public function test_team_accounts_blocked_members_and_members_without_an_address_are_left_out(): void
    {
        $this->owedOne(User::factory()->create(['is_admin' => true]));
        $this->owedOne(User::factory()->create(['is_blocked' => true]));
        $this->owedOne(User::factory()->create(['email' => '201001234567@users.listen.local']));

        $this->assertSame(['sent' => 0, 'left_out' => 3, 'failed' => 0, 'waiting' => 0], $this->email()->run());

        Mail::assertNothingSent();
        $this->assertEqualsCanonicalizing(
            ['a team account', 'their account is blocked', 'they signed up without an email address'],
            VoiceApology::query()->pluck('note')->all(),
        );
    }

    public function test_the_free_demos_failures_count_too_but_not_the_ones_about_the_text(): void
    {
        $member = User::factory()->create();
        // The same failure twice within the hour is kept on one row.
        $this->error($member, 45, ['occurrences' => 2, 'created_at' => now()->subMinutes(47)]);
        $refused = User::factory()->create();
        $this->error($refused, 45, ['occurrences' => 3, 'message' => 'Premium voice failed: Gemini TTS refused the text (finishReason SAFETY).']);
        $translation = User::factory()->create();
        $this->error($translation, 45, ['occurrences' => 2, 'exception_class' => TranslationFailedException::class, 'message' => 'The translation could not be made.']);
        $this->madeInDemo(User::factory()->create(), 20);

        $cases = $this->email()->cases();
        $this->assertSame([$member->id], array_column($cases, 'user_id'));
        $this->assertSame([2, ['premium']], [$cases[0]['failures'], $cases[0]['kinds']]);
        $this->assertSame(1, $this->email()->run()['sent']);
        Mail::assertSent(ApologyMail::class, fn (ApologyMail $mail): bool => $mail->hasTo($member->email));
    }

    public function test_a_demo_error_already_answered_and_seen_once_more_is_one_new_failure(): void
    {
        $member = User::factory()->create();
        $this->error($member, 45, ['occurrences' => 3, 'created_at' => now()->subMinutes(50)]);
        $this->madeInDemo(User::factory()->create(), 20);
        $this->assertSame(1, $this->email()->run()['sent']);
        $this->assertSame(3, VoiceApology::query()->sole()->failures);

        // The same error once more, kept on the same row: one failure, long after the quiet week.
        $this->travel(8)->days();
        GenerationError::query()->where('user_id', $member->id)->update(['occurrences' => 4, 'last_seen_at' => now()->subMinutes(40)]);
        $this->madeInDemo(User::factory()->create(), 20);

        $this->assertSame([], $this->email()->cases());
        Mail::assertSent(ApologyMail::class, 1);
    }

    public function test_a_failure_in_the_studio_and_one_in_the_demo_make_two(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 50);
        $this->error($member, 45);
        $this->made(User::factory()->create(), 20);

        $this->assertSame(1, $this->email()->run()['sent']);
    }

    public function test_only_a_few_go_out_in_one_pass_and_none_while_the_mailbox_is_held(): void
    {
        foreach (range(1, 5) as $i) {
            $this->owedOne();
        }

        app(NewsletterPace::class)->hold('The mailbox refused the last email.', now()->addHour());
        $this->assertSame(['sent' => 0, 'left_out' => 0, 'failed' => 0, 'waiting' => 5], $this->email()->run());

        app(NewsletterPace::class)->clearHold();
        $this->assertSame(['sent' => 3, 'left_out' => 0, 'failed' => 0, 'waiting' => 2], $this->email()->run());
        $this->assertSame(['sent' => 2, 'left_out' => 0, 'failed' => 0, 'waiting' => 0], $this->email()->run());
        Mail::assertSent(ApologyMail::class, 5);
    }

    public function test_an_email_that_could_not_be_sent_is_tried_again_three_times_at_most(): void
    {
        $member = User::factory()->create();
        $this->owedOne($member);
        $broken = $this->brokenMailbox();

        $this->assertSame(['sent' => 0, 'left_out' => 0, 'failed' => 1, 'waiting' => 0], $broken->run());
        $row = VoiceApology::query()->sole();
        $this->assertSame([VoiceApology::FAILED, 1, 'The mailbox said no.'], [$row->status, $row->tries, $row->note]);

        // Not again at once, and never as a second case.
        $this->assertSame(0, array_sum($broken->run()));

        $this->travel(61)->minutes();
        $this->assertSame(1, $broken->run()['failed']);
        $this->travel(61)->minutes();
        $this->assertSame(1, $broken->run()['failed']);
        $this->assertSame(3, $row->refresh()->tries);

        // Three tries were made: it is left for the owner to see.
        $this->travel(61)->minutes();
        $this->assertSame(0, array_sum($this->email()->run()));
        $this->assertSame([VoiceApology::FAILED, 3], [$row->refresh()->status, $row->tries]);
        $this->assertSame(1, VoiceApology::query()->count());
        Mail::assertNothingSent();
    }

    public function test_a_second_try_goes_through_and_is_dropped_when_they_made_a_voice_meanwhile(): void
    {
        $sent = User::factory()->create();
        $this->owedOne($sent);
        $back = User::factory()->create();
        $this->owedOne($back);
        $this->assertSame(1, $this->brokenMailbox()->run()['failed']);
        $this->assertSame(1, $this->brokenMailbox()->run()['failed']);

        $this->travel(61)->minutes();
        $this->made($back, 10);
        $this->assertSame(['sent' => 1, 'left_out' => 1, 'failed' => 0, 'waiting' => 0], $this->email()->run());

        Mail::assertSent(ApologyMail::class, fn (ApologyMail $mail): bool => $mail->hasTo($sent->email));
        Mail::assertSent(ApologyMail::class, 1);
        $this->assertSame([VoiceApology::SENT, 2], [VoiceApology::query()->where('user_id', $sent->id)->sole()->status, VoiceApology::query()->where('user_id', $sent->id)->sole()->tries]);
        $this->assertSame(VoiceApology::SKIPPED, VoiceApology::query()->where('user_id', $back->id)->sole()->status);
    }

    public function test_one_interrupted_while_it_was_being_sent_is_never_sent_again_by_itself(): void
    {
        $member = User::factory()->create();
        $this->failed($member, 45);
        $last = $this->failed($member, 44);
        $this->made(User::factory()->create(), 20);
        VoiceApology::query()->create([
            'user_id' => $member->id,
            'failures' => 2,
            'last_failed_at' => DB::table('audio_generations')->where('id', $last)->value('created_at'),
            'status' => VoiceApology::SENDING,
            'tries' => 1,
        ]);

        $this->travel(3)->hours();
        $this->assertSame(0, array_sum($this->email()->run()));
        Mail::assertNothingSent();
        $this->assertSame(VoiceApology::SENDING, VoiceApology::query()->sole()->status);
    }

    public function test_a_member_with_no_name_is_greeted_without_one_and_the_owners_words_are_used(): void
    {
        $this->email()->save(['subject_en' => 'Sorry, {name}', 'body_en' => "Dear {name}, sorry about that.\n\nThe Listen team"]);
        $member = User::factory()->create(['name' => '']);
        $this->owedOne($member);
        $this->email()->run();

        Mail::assertSent(ApologyMail::class, function (ApologyMail $mail): bool {
            $html = $mail->render();

            return str_contains($mail->subjectLine, 'Sorry,')
                && ! str_contains($mail->subjectLine, '{name}')
                && str_contains($html, 'Dear, sorry about that.')
                && str_contains($html, 'أهلاً،')
                && ! str_contains($html, '{name}');
        });
    }

    public function test_the_words_are_neutral_and_blame_nobody(): void
    {
        $words = implode(' ', ApologyEmail::defaults());

        foreach (['fault', 'our side', 'on us', 'mistake', 'error', 'problem', 'من جهتنا', 'خلل', 'خطأ', 'مشكلة', 'عطل'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $words);
        }
    }

    public function test_the_words_name_no_other_company(): void
    {
        $words = implode(' ', ApologyEmail::defaults());

        // No other company, and no signature: nobody's name, and no team line.
        foreach (['Gemini', 'Google', 'ElevenLabs', 'OpenAI', 'Titan', 'جوجل', 'جيميني', 'Waleed', 'Founder', 'م. وليد', 'مؤسس', 'The Listen team', 'فريق'] as $name) {
            $this->assertStringNotContainsStringIgnoringCase($name, $words);
        }
    }

    public function test_it_is_looked_for_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'listen:apology-emails'));

        $this->assertNotNull($event);
        $this->assertSame('4-59/5 * * * *', $event->expression);
    }

    public function test_the_server_switch_turns_it_on_and_off_and_sends_nothing_itself(): void
    {
        $this->email()->save(['enabled' => false]);
        $member = $this->owedOne();

        $this->artisan('listen:apology-switch')
            ->expectsOutput('Apology email: off.')
            ->expectsOutput('Members owed one now: 1 can go, 0 waiting, 0 left out.')
            ->expectsOutput('The last 30 days: 0 sent, 0 left out, 0 could not be sent, 0 being sent.')
            ->doesntExpectOutputToContain($member->email)
            ->doesntExpectOutputToContain($member->name)
            ->assertSuccessful();
        $this->assertFalse($this->email()->enabled());

        $this->artisan('listen:apology-switch', ['action' => 'on'])->expectsOutput('Apology email: on.')->assertSuccessful();
        $this->assertTrue($this->email()->enabled());
        $this->assertNull($this->email()->blocker());
        // The switch only switches: the five-minute pass is what sends.
        Mail::assertNothingSent();
        $this->assertSame(0, VoiceApology::query()->count());

        $this->artisan('listen:apology-emails')->assertSuccessful();
        Mail::assertSent(ApologyMail::class, 1);
        $this->artisan('listen:apology-switch', ['action' => 'status'])
            ->expectsOutput('Members owed one now: 0 can go, 0 waiting, 0 left out.')
            ->expectsOutput('The last 30 days: 1 sent, 0 left out, 0 could not be sent, 0 being sent.')
            ->assertSuccessful();

        $this->artisan('listen:apology-switch', ['action' => 'off'])->expectsOutput('Apology email: off.')->assertSuccessful();
        $this->assertFalse($this->email()->enabled());
        $this->artisan('listen:apology-switch', ['action' => 'maybe'])->assertFailed();
    }

    public function test_the_server_switch_says_why_nothing_goes_out_on_a_server_that_is_not_live(): void
    {
        config(['listen.live_actions' => false]);

        $this->artisan('listen:apology-switch', ['action' => 'on'])
            ->expectsOutput('Apology email: on.')
            ->expectsOutput('Nothing goes out by itself: This is not the live site: it never emails members.')
            ->assertSuccessful();
    }

    public function test_the_deploy_workflow_can_switch_it_on_and_off(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/server-deploy.yml'));

        $this->assertStringContainsString('apology-on, apology-off, apology-status', $workflow);
        $this->assertStringContainsString('php artisan listen:apology-switch', $workflow);
    }

    public function test_the_admin_page_shows_who_is_owed_one_saves_the_words_and_sends_a_test(): void
    {
        $this->email()->save(['enabled' => false]);
        $admin = User::factory()->create(['is_admin' => true, 'email' => 'owner@example.com']);
        $due = User::factory()->create(['email' => 'due@example.com']);
        $this->owedOne($due);
        $waiting = User::factory()->create(['email' => 'waiting@example.com']);
        $this->failed($waiting, 12, 'ui.backend.designed_voices_our_limit', ['voice_name' => 'designed_2']);
        $this->failed($waiting, 10, 'ui.backend.designed_voices_our_limit', ['voice_name' => 'designed_2']);
        VoiceApology::query()->create(['user_id' => $due->id, 'failures' => 4, 'kinds' => 'premium', 'last_failed_at' => now()->subDays(9), 'status' => VoiceApology::SENT, 'sent_at' => now()->subDays(9), 'email' => 'due@example.com', 'tries' => 1, 'created_at' => now()->subDays(9)]);
        VoiceApology::query()->create(['user_id' => $waiting->id, 'failures' => 2, 'kinds' => 'premium', 'last_failed_at' => now()->subDays(8), 'status' => VoiceApology::SKIPPED, 'note' => 'they made a voice after it failed', 'created_at' => now()->subDays(8)]);

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ApologyEmailPage::class)
            ->assertFormSet(['enabled' => false, 'order' => 'ar_en'])
            ->assertSee('due@example.com')
            ->assertSee('Would be sent')
            ->assertSee('2 failures: premium voice')
            ->assertSee('waiting@example.com')
            ->assertSee('Their last failure was less than 30 minutes ago')
            ->assertSee('2 failures: designed voice')
            ->assertSee('1 sent, 1 left out, 0 not sent, in the last 30 days.')
            ->assertSee('They made a voice after it failed')
            ->fillForm(['enabled' => true, 'headline_en' => 'Sorry about that'])
            ->call('save')
            ->assertNotified('Email saved')
            ->assertSee('Goes out within five minutes')
            ->mountAction('preview')
            ->assertMountedActionModalSee('Sorry about that')
            ->unmountAction()
            ->callAction('sendTest', ['email' => 'inbox@example.com'])
            ->assertNotified('Test sent');

        $this->assertTrue($this->email()->enabled());
        $this->assertSame('Sorry about that', $this->email()->settings()['headline_en']);
        // The test went to the address given, and nothing was recorded or sent to a member.
        Mail::assertSent(ApologyMail::class, 1);
        Mail::assertSent(ApologyMail::class, fn (ApologyMail $mail): bool => $mail->hasTo('inbox@example.com'));
        $this->assertSame(2, VoiceApology::query()->count());
    }

    public function test_only_the_team_opens_the_admin_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/apology-email')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/admin/apology-email')->assertOk()->assertSee('Apology when a voice fails twice');
    }

    // ---------- helpers

    private function email(): ApologyEmail
    {
        return app(ApologyEmail::class);
    }

    /** A service whose mailbox refuses every email. */
    private function brokenMailbox(): ApologyEmail
    {
        return new class(app(NewsletterPace::class)) extends ApologyEmail
        {
            public function send(User $user, ?string $testTo = null): void
            {
                throw new RuntimeException('The mailbox said no.');
            }
        };
    }

    /** A member owed an apology now: two premium failures of ours, and a premium voice made by someone since. */
    private function owedOne(?User $member = null): User
    {
        $member ??= User::factory()->create();
        $this->failed($member, 45);
        $this->failed($member, 44);
        $this->made(User::factory()->create(), 20);

        return $member;
    }

    /**
     * A voice of the member's that failed that many minutes ago, with the sentence it keeps.
     *
     * @param  array<string, mixed>  $extra
     */
    private function failed(User $member, int $minutesAgo, string $sentence = self::BUSY, array $extra = []): int
    {
        return $this->voice($member, $minutesAgo, ['status' => 'failed', 'error_message' => GenerationMessage::stored($sentence)] + $extra);
    }

    /**
     * A voice made that many minutes ago.
     *
     * @param  array<string, mixed>  $extra
     */
    private function made(User $member, int $minutesAgo, array $extra = []): int
    {
        return $this->voice($member, $minutesAgo, ['status' => 'done'] + $extra);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function voice(User $member, int $minutesAgo, array $fields): int
    {
        $at = now()->subMinutes($minutesAgo);

        return (int) DB::table('audio_generations')->insertGetId($fields + [
            'user_id' => $member->id,
            'input_text' => 'مرحباً',
            'target_language' => 'ar',
            'voice_name' => 'Zephyr',
            'voice_tier' => 'hd',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function madeInDemo(User $member, int $minutesAgo, string $tier = 'hd'): void
    {
        $at = now()->subMinutes($minutesAgo);
        DB::table('demo_voice_generations')->insert([
            'user_id' => $member->id,
            'primary_identity_hash' => 'h'.$member->id,
            'input_text' => 'مرحباً',
            'target_language' => 'ar',
            'voice_tier' => $tier,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /**
     * A kept error (the free demo's, unless told otherwise) last seen that many minutes ago.
     *
     * @param  array<string, mixed>  $fields
     */
    private function error(User $member, int $minutesAgo, array $fields = []): void
    {
        $at = now()->subMinutes($minutesAgo);
        GenerationError::query()->forceCreate($fields + [
            'source' => GenerationError::SOURCE_DEMO,
            'severity' => GenerationError::SEVERITY_ERROR,
            'user_id' => $member->id,
            'voice_name' => 'Zephyr',
            'voice_tier' => 'hd',
            'exception_class' => PremiumVoiceUnavailableException::class,
            'message' => 'Premium voice failed: Gemini TTS HTTP 503: The model is overloaded.',
            'occurrences' => 1,
            'created_at' => $at,
            'last_seen_at' => $at,
        ]);
    }
}
