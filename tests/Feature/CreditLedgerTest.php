<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\TextItem;
use App\Models\UsageCounter;
use App\Models\User;
use App\Models\Voice;
use App\Services\PlanAccessService;
use App\Services\TranslationService;
use App\Services\TtsService;
use App\Support\CreditPeriod;
use App\Support\Credits;
use App\Support\CreditUsage;
use App\Support\UsageEstimator;
use App\Support\VoiceTier;
use App\Support\VoiceCatalog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The member's credit counter always equals what they were given: after a
 * mix of voices made, voices that failed, a voice that got stuck and was
 * swept (twice), and a finished voice deleted, the counter holds exactly the
 * real length of the voices delivered — nothing for failures, nothing twice,
 * and deleting a voice never gives back what it cost.
 */
class CreditLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_counter_holds_exactly_what_was_delivered(): void
    {
        Storage::fake('public');
        $user = $this->member();

        $this->speech(seconds: [3.6, 7]);
        $this->generate($user)->assertOk();
        $this->generate($user)->assertOk();

        // "Credit usage" lists the voices with exactly what the counter took for them: nothing left for "Other".
        $taken = (int) CreditPeriod::counter((int) $user->id)->total_chars;
        $usage = CreditUsage::for($user);
        $this->assertSame([$taken, $taken, 0], [$usage['parts']['studio']['credits'], array_sum(array_column($usage['items'], 'credits')), $usage['parts']['other']['credits']]);

        $this->speech(fails: true);
        $this->generate($user)->assertStatus(422);
        $this->generate($user)->assertStatus(422);

        $this->stuckGeneration($user, minutesAgo: 31);
        $this->artisan('listen:expire-stuck-generations')->assertSuccessful();
        $this->artisan('listen:expire-stuck-generations')->assertSuccessful();

        $first = AudioGeneration::query()->where('user_id', $user->id)->where('status', 'done')->orderBy('id')->first();
        $this->deleteGeneration($user, $first)->assertOk();

        $counter = CreditPeriod::counter((int) $user->id);
        $this->assertSame(Credits::forSeconds(3) + Credits::forSeconds(7), (int) $counter->total_chars, 'credits: the two voices delivered');
        $this->assertSame(10, (int) $counter->total_seconds, 'seconds: their real length');
        $this->assertSame(2, (int) $counter->total_requests, 'requests: failures and the stuck voice gave theirs back');
        // The deleted voice's credits stay counted, with no item of their own.
        $usage = CreditUsage::for($user);
        $this->assertSame([Credits::forSeconds(7), Credits::forSeconds(3)], [$usage['parts']['studio']['credits'], $usage['parts']['other']['credits']]);
        $this->assertSame(['done', 'failed', 'failed', 'failed'], AudioGeneration::query()->where('user_id', $user->id)->orderBy('id')->pluck('status')->all());
    }

    /** A plan that ends in the middle of a month takes its use with it: the month that follows starts from nothing. */
    public function test_a_plan_that_ended_this_month_takes_its_use_with_it(): void
    {
        Storage::fake('public');
        SiteSetting::set(CreditPeriod::SWITCH_SETTING, '2026-01-01 00:00:00', 'billing');
        $this->travelTo('2026-11-12 10:00:00');
        $user = $this->member();
        $subscription = Subscription::query()->where('user_id', $user->id)->sole();
        $subscription->update(['current_period_start' => now(), 'current_period_end' => '2026-12-12 10:00:00']);

        // Made in December, on the plan's own credits.
        $this->travelTo('2026-12-05 09:00:00');
        $this->speech(seconds: [5, 7]);
        $this->generate($user)->assertOk();
        $this->talk($user, CreditPeriod::current((int) $user->id)['key'], 120);
        CreditPeriod::counter((int) $user->id)->increment('total_chars', 120);
        $this->assertAddsUp($user, ['studio' => 75, 'agent' => 120, 'other' => 0], items: 2);

        // The plan has ended: nothing of it is this month's use, so there is no box and no link to it.
        $this->travelTo('2026-12-15 09:00:00');
        $this->assertSame('2026-12', CreditPeriod::current((int) $user->id)['key']);
        $this->assertAddsUp($user, ['studio' => 0, 'agent' => 0, 'other' => 0], items: 0);
        $this->assertFalse(CreditUsage::hasUse(CreditUsage::for($user)));

        // A voice on gifted credits is the month's own.
        CreditPeriod::counter((int) $user->id)->update(['bonus_chars' => 5000]);
        $this->generate($user)->assertOk();
        $this->assertAddsUp($user, ['studio' => 105, 'agent' => 0, 'other' => 0], items: 1);
        // A call from before calls kept their period goes by its date.
        $this->talk($user, null, 30);
        CreditPeriod::counter((int) $user->id)->increment('total_chars', 30);
        $this->assertAddsUp($user, ['studio' => 105, 'agent' => 30, 'other' => 0], items: 2);
    }

    /** From plan to plan the use goes on, so it stays in "Credit usage": listed when made in the new dates, else under "Other". */
    public function test_use_carried_over_a_change_of_plan_still_adds_up(): void
    {
        Storage::fake('public');
        SiteSetting::set(CreditPeriod::SWITCH_SETTING, '2026-01-01 00:00:00', 'billing');
        $this->travelTo('2026-12-01 10:00:00');
        $user = $this->member();
        $subscription = Subscription::query()->where('user_id', $user->id)->sole();
        $subscription->update(['current_period_start' => now(), 'current_period_end' => '2027-01-01 10:00:00']);
        $this->speech(seconds: [5, 7, 4]);
        $this->travelTo('2026-12-05 10:00:00');
        $this->generate($user)->assertOk();
        $this->travelTo('2026-12-22 10:00:00');
        $this->generate($user)->assertOk();
        $this->assertAddsUp($user, ['studio' => 180, 'other' => 0], items: 2);

        // The plan's end is moved: its credit month now starts on 20 December, with what was used.
        $this->travelTo('2026-12-25 10:00:00');
        $subscription->fresh()->update(['current_period_end' => '2027-01-20 10:00:00']);
        $this->assertSame('2026-12-20 10:00', CreditPeriod::current((int) $user->id)['key']);
        $this->assertAddsUp($user, ['studio' => 105, 'other' => 75], items: 1);

        // Another plan from today.
        $plan = Plan::factory()->create(['voice_tier' => 'standard', 'price_cents' => 999, 'is_active' => true, 'monthly_chars' => 50000, 'max_chars_per_request' => 5000, 'monthly_requests' => 0]);
        $this->travelTo('2026-12-26 10:00:00');
        app(PlanAccessService::class)->assignPlan($user, $plan);
        $this->travelTo('2026-12-26 11:00:00');
        $this->assertAddsUp($user, ['studio' => 0, 'other' => 180], items: 0);
        $this->generate($user)->assertOk();
        $this->assertAddsUp($user, ['studio' => 60, 'other' => 180], items: 1);
    }

    /** "Credit usage" shows these credits, and its parts come to exactly what the counter holds. */
    private function assertAddsUp(User $user, array $credits, int $items): void
    {
        $usage = CreditUsage::for($user);
        $parts = array_column($usage['parts'], 'credits');
        $this->assertSame($credits, array_map(fn (string $kind): int => $usage['parts'][$kind]['credits'], array_combine(array_keys($credits), array_keys($credits))));
        $this->assertSame((int) CreditPeriod::counter((int) $user->id)->total_chars, array_sum($parts));
        $this->assertCount($items, $usage['items']);
    }

    /** An agent's paid call that ended now, kept with the credit period it was charged to. */
    private function talk(User $user, ?string $period, int $credits): void
    {
        $agent = Agent::query()->firstOrCreate(['user_id' => $user->id, 'name' => 'Sara'], ['business_name' => 'Cairo Smiles', 'business_type' => 'healthcare', 'language' => 'ar', 'status' => Agent::LIVE]);
        (new AgentConversation())->forceFill(['agent_id' => $agent->id, 'user_id' => $user->id, 'channel' => 'widget', 'status' => 'ended', 'free' => false, 'started_at' => now(), 'settled_at' => now(),
            'period_ym' => $period, 'billed_seconds' => 8, 'credits' => $credits, 'transcript' => [], 'public_id' => 'cnv_'.Str::random(20), 'call_key_hash' => hash('sha256', Str::random())])->save();
    }

    private function generate(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJsonLocalizedRoute('dashboard.queue', [
            'content' => 'Hello there, this is a short test.',
            'target_language' => 'en',
            'voice_tier' => 'standard',
            'voice_key' => VoiceCatalog::keyFromId((int) $this->voice()->id),
        ]);
    }

    private function deleteGeneration(User $user, AudioGeneration $generation): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)
            ->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class, ValidateCsrfToken::class])
            ->deleteJson($this->localizedRoute('dashboard.jobs.destroy', ['job' => $generation->id]));
    }

    /**
     * A generation whose web request died after reserving its credits.
     */
    private function stuckGeneration(User $user, int $minutesAgo): void
    {
        $text = 'A voice that never finished.';
        $item = TextItem::query()->create(['user_id' => $user->id, 'source_type' => 'message', 'content' => $text, 'language' => 'en', 'status' => 'processing']);
        $generation = AudioGeneration::query()->create([
            'user_id' => $user->id,
            'text_item_id' => $item->id,
            'user_sequence_number' => (int) AudioGeneration::query()->where('user_id', $user->id)->max('user_sequence_number') + 1,
            'input_text' => $text,
            'source_language' => 'en',
            'target_language' => 'en',
            'voice_tier' => 'standard',
            'voice_name' => 'en-US-ledger',
            'status' => 'processing',
        ]);
        $estimate = UsageEstimator::estimate($text, VoiceTier::STANDARD);
        $counter = CreditPeriod::counter((int) $user->id);
        $counter->increment('total_requests');
        $counter->increment('total_chars', $estimate['credits']);
        $counter->addSeconds($estimate['seconds']);
        AudioGeneration::query()->whereKey($generation->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);
    }

    /**
     * @param  array<int, int|float>  $seconds  the length of each voice made, in turn
     */
    private function speech(array $seconds = [], bool $fails = false): void
    {
        $translation = $this->createMock(TranslationService::class);
        $translation->method('maybeTranslate')->willReturnArgument(0);
        $this->app->instance(TranslationService::class, $translation);

        $tts = $this->createMock(TtsService::class);
        if ($fails) {
            $tts->method('synthesizeAdvanced')->willThrowException(new \RuntimeException('Speech service unavailable.'));
        } else {
            $results = [];
            foreach ($seconds as $index => $length) {
                $path = "audio/ledger-{$index}.mp3";
                Storage::disk('public')->put($path, 'not readable as audio, so the engine\'s length counts');
                $results[] = [
                    'audio_path' => $path, 'duration_seconds' => $length, 'provider' => 'google_cloud', 'model' => 'standard',
                    'latency_ms' => 10, 'fallback_used' => false, 'cost_estimate_usd' => 0.0, 'routing_mode' => 'hybrid', 'plan_slug' => 'test',
                ];
            }
            $tts->method('synthesizeAdvanced')->willReturnOnConsecutiveCalls(...$results);
        }
        $this->app->instance(TtsService::class, $tts);
    }

    private function member(): User
    {
        $plan = Plan::factory()->create(['voice_tier' => 'standard', 'price_cents' => 1999, 'is_active' => true,
            'monthly_chars' => 100000, 'max_chars_per_request' => 5000, 'monthly_requests' => 0]);
        $user = User::factory()->create(['subscription_status_checked_at' => now()]);
        Subscription::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }

    private function voice(): Voice
    {
        return Voice::query()->firstOrCreate(['internal_voice_id' => 'en-US-ledger'], [
            'language' => 'en', 'gender' => 'female', 'tier' => 'standard', 'display_name' => 'Ledger',
            'provider' => 'google_cloud', 'provider_voice_id' => 'en-US-ledger', 'is_active' => true,
        ]);
    }
}
