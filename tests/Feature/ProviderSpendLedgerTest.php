<?php

namespace Tests\Feature;

use App\Support\GeminiSpend;
use App\Support\ProviderSpendLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The site's record of everything it asks a paid provider for
 * (App\Support\ProviderSpendLedger): each answered request once, with or without
 * a voice's meter open, by the hour, the model and where it was asked from.
 */
class ProviderSpendLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://generativelanguage.googleapis.com/v1beta';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        ProviderSpendLedger::forgetTable();
        Carbon::setTestNow('2026-12-09 10:20:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ProviderSpendLedger::forgetTable();
        parent::tearDown();
    }

    private function fakeGoogle(): void
    {
        Http::fake([
            self::BASE.'/models/gemini-3.8-flash-tts:generateContent' => Http::response([
                'usageMetadata' => ['promptTokenCount' => 40, 'candidatesTokenCount' => 2500,
                    'candidatesTokensDetails' => [['modality' => 'AUDIO', 'tokenCount' => 2500]]],
            ]),
            self::BASE.'/models/gemini-3.6-flash:generateContent' => Http::sequence()
                ->push(['usageMetadata' => ['promptTokenCount' => 600, 'candidatesTokenCount' => 300, 'thoughtsTokenCount' => 200, 'cachedContentTokenCount' => 100]])
                // An error is not billed.
                ->push(['error' => ['message' => 'busy']], 503)
                // A reply with no counts adds nothing.
                ->push(['candidates' => []]),
            self::BASE.'/models/gemini-3.5-flash:generateContent' => Http::response([
                'usageMetadata' => ['promptTokenCount' => 1300, 'candidatesTokenCount' => 200,
                    'promptTokensDetails' => [['modality' => 'TEXT', 'tokenCount' => 300], ['modality' => 'AUDIO', 'tokenCount' => 1000]]],
            ]),
            self::BASE.'/models/gemini-2.5-flash:generateContent' => Http::response([
                'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 1000],
            ]),
            'https://texttospeech.googleapis.com/*' => Http::response(['audioContent' => 'AAAA']),
        ]);
    }

    public function test_every_answered_request_is_written_once_whether_or_not_a_voice_is_being_made(): void
    {
        $this->fakeGoogle();
        $speech = (40 * 0.50 + 2500 * 9.00) / 1e6;
        $text = (500 * 0.75 + 100 * 0.075 + 500 * 3.75) / 1e6;

        // No meter open: a voice being designed, a command, the check before a voice starts.
        ProviderSpendLedger::within('route:voice-design.design', function (): void {
            Http::post(self::BASE.'/models/gemini-3.8-flash-tts:generateContent', ['contents' => []]);
        });

        // A voice: two meters open inside one another, three requests together.
        ProviderSpendLedger::within('job:GenerateAudioJob', function (): void {
            $outer = GeminiSpend::start();
            $inner = GeminiSpend::start();
            Http::pool(fn ($pool) => [
                $pool->post(self::BASE.'/models/gemini-3.8-flash-tts:generateContent', ['contents' => []]),
                $pool->post(self::BASE.'/models/gemini-3.8-flash-tts:generateContent', ['contents' => []]),
                $pool->post(self::BASE.'/models/gemini-3.6-flash:generateContent', ['contents' => []]),
            ]);
            $inner->stop();
            Http::post(self::BASE.'/models/gemini-3.6-flash:generateContent', ['contents' => []]); // the 503
            Http::post(self::BASE.'/models/gemini-3.6-flash:generateContent', ['contents' => []]); // no counts
            $outer->stop();

            // The meters still count what they did before.
            $this->assertSame(3, $outer->calls());
            $this->assertSame(3, $inner->calls());
        });

        $rows = DB::table('provider_spend')->orderBy('source')->orderBy('model')->get();
        $this->assertCount(3, $rows);

        $voiceText = $rows->where('source', 'job:GenerateAudioJob')->firstWhere('model', 'gemini-3.6-flash');
        $this->assertSame(1, (int) $voiceText->calls);
        $this->assertSame([600, 100, 500], [(int) $voiceText->input_tokens, (int) $voiceText->cached_tokens, (int) $voiceText->output_tokens]);
        $this->assertEqualsWithDelta($text, (float) $voiceText->cost_usd, 1e-8);

        // Two open meters do not write a reply twice.
        $voiceSpeech = $rows->where('source', 'job:GenerateAudioJob')->firstWhere('model', 'gemini-3.8-flash-tts');
        $this->assertSame(2, (int) $voiceSpeech->calls);
        $this->assertSame(5000, (int) $voiceSpeech->output_tokens);
        $this->assertEqualsWithDelta(2 * $speech, (float) $voiceSpeech->cost_usd, 1e-8);

        $design = $rows->firstWhere('source', 'route:voice-design.design');
        $this->assertSame(1, (int) $design->calls);
        $this->assertEqualsWithDelta($speech, (float) $design->cost_usd, 1e-8);
        $this->assertSame('2026-12-09 10:00:00', (string) $design->hour);

        $this->assertEqualsWithDelta(3 * $speech + $text, (float) DB::table('provider_spend')->sum('cost_usd'), 1e-8);
    }

    public function test_audio_listened_to_a_model_with_no_price_and_a_standard_voice(): void
    {
        $this->fakeGoogle();

        ProviderSpendLedger::within('job:TranscribeJob', fn () => Http::post(self::BASE.'/models/gemini-3.5-flash:generateContent', ['contents' => []]));
        ProviderSpendLedger::within('command:tts:sync-sample-text', fn () => Http::post(self::BASE.'/models/gemini-2.5-flash:generateContent', ['contents' => []]));
        // A standard voice is billed by the character it is sent, each time it is sent.
        ProviderSpendLedger::within('job:GenerateAudioJob', function (): void {
            Http::post('https://texttospeech.googleapis.com/v1/text:synthesize', ['input' => ['text' => str_repeat('م', 2000)], 'voice' => ['name' => 'ar-XA-Wavenet-B']]);
            Http::post('https://texttospeech.googleapis.com/v1/text:synthesize', ['input' => ['ssml' => '<speak>'.str_repeat('a', 986).'</speak>'], 'voice' => ['name' => 'en-US-Standard-C']]);
        });
        // Listing the voices costs nothing and is not a row.
        Http::get('https://texttospeech.googleapis.com/v1/voices');

        $heard = DB::table('provider_spend')->where('source', 'job:TranscribeJob')->first();
        $this->assertSame([1300, 1000, 200], [(int) $heard->input_tokens, (int) $heard->audio_input_tokens, (int) $heard->output_tokens]);
        $this->assertEqualsWithDelta((300 * 0.50 + 1000 * 1.00 + 200 * 3.00) / 1e6, (float) $heard->cost_usd, 1e-8);
        $this->assertSame(0, (int) $heard->fallback_priced_calls);

        // No price for this model: priced as the dearer text model, and marked.
        $unpriced = DB::table('provider_spend')->where('model', 'gemini-2.5-flash')->first();
        $this->assertEqualsWithDelta((1000 * 0.75 + 1000 * 3.75) / 1e6, (float) $unpriced->cost_usd, 1e-8);
        $this->assertSame(1, (int) $unpriced->fallback_priced_calls);

        $standard = DB::table('provider_spend')->where('provider', ProviderSpendLedger::CLOUD_TTS)->orderBy('model')->get();
        $this->assertSame(['standard', 'wavenet'], $standard->pluck('model')->all());
        $this->assertSame(1001, (int) $standard[0]->characters);
        $this->assertEqualsWithDelta(1001 / 1e6 * 4, (float) $standard[0]->cost_usd, 1e-8);
        $this->assertSame(2000, (int) $standard[1]->characters);
        $this->assertEqualsWithDelta(2000 / 1e6 * 16, (float) $standard[1]->cost_usd, 1e-8);
    }

    public function test_requests_in_another_hour_start_a_new_row_and_the_same_hour_adds_to_its_own(): void
    {
        $this->fakeGoogle();
        $ask = fn () => ProviderSpendLedger::within('route:demo.run', fn () => Http::post(self::BASE.'/models/gemini-3.8-flash-tts:generateContent', ['contents' => []]));

        $ask();
        Carbon::setTestNow('2026-12-09 10:59:59');
        $ask();
        Carbon::setTestNow('2026-12-09 11:00:00');
        $ask();

        $rows = DB::table('provider_spend')->orderBy('hour')->get();
        $this->assertSame(['2026-12-09 10:00:00', '2026-12-09 11:00:00'], $rows->pluck('hour')->map(fn ($h) => (string) $h)->all());
        $this->assertSame([2, 1], $rows->pluck('calls')->map(fn ($n) => (int) $n)->all());
    }

    public function test_a_voice_is_never_held_up_when_the_record_cannot_be_written(): void
    {
        $this->fakeGoogle();
        Schema::drop('provider_spend');
        ProviderSpendLedger::forgetTable();

        $meter = GeminiSpend::start();
        $reply = Http::post(self::BASE.'/models/gemini-3.8-flash-tts:generateContent', ['contents' => []]);
        $meter->stop();

        $this->assertTrue($reply->successful());
        // The voice's own meter counted it all the same.
        $this->assertSame(1, $meter->calls());
        $this->assertFalse(ProviderSpendLedger::ready());
    }

    public function test_each_part_of_the_site_has_a_name_on_the_dashboard(): void
    {
        $names = [
            'job:GenerateAudioJob' => 'Member voices',
            'route:v1.speech' => 'Member voices',
            'route:demo.run' => 'Free demo',
            'route:demo.preview' => 'Free demo',
            'route:demo.voice-design' => 'Free demo',
            'route:demo.agent-call' => 'Voice agents',
            'route:voice-design.design' => 'Voice design and cloning',
            'job:ProcessVoiceCloningJob' => 'Voice design and cloning',
            'job:TranscribeJob' => 'Speech to text',
            'route:transcribe.translate' => 'Speech to text',
            'route:dub.store' => 'Video dubbing',
            'route:agent-api.chat-message' => 'Voice agents',
            'job:ReadAgentWebsite' => 'Voice agents',
            'job:SummarizeAgentCall' => 'Voice agents',
            'command:tts:showcase' => 'The team (admin, commands and tests)',
            'script:stt_check.php' => 'The team (admin, commands and tests)',
            'route:something.new' => 'Other',
            'unknown' => 'Other',
        ];
        foreach ($names as $source => $name) {
            $this->assertSame($name, ProviderSpendLedger::feature($source), $source);
        }
    }
}
