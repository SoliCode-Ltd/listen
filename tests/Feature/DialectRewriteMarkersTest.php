<?php

namespace Tests\Feature;

use App\Services\VoiceCloningService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The dialect rewrite locks tags and saved words as [[0]], [[1]] … A marker the model adds by
 * itself stands for nothing: it is never handed to the voice to read.
 */
class DialectRewriteMarkersTest extends TestCase
{
    /** @var list<string> */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.gemini_tts.api_key' => 'test-key', 'services.gemini_tts.voice_retry_pause' => false]);
    }

    public function test_a_marker_the_model_adds_to_a_text_without_any_is_left_out(): void
    {
        $this->answer('كل شي تحت السيطرة وما فيه شي بيآخذك مني [[0]]');

        $this->assertSame('كل شي تحت السيطرة وما فيه شي بيآخذك مني', $this->rewrite('كل حاجة تحت السيطرة ومفيش حاجة هتاخدك مني'));
        $this->assertStringNotContainsString('[[', $this->prompts[0], 'a text without markers is not told about them');
    }

    public function test_one_in_the_middle_leaves_one_space_and_no_gap_before_the_comma(): void
    {
        $this->answer("هلا والله [[ 1 ]] كيف حالك [[2]]، بخير؟\nالسطر الثاني [[0]]");

        $this->assertSame("هلا والله كيف حالك، بخير؟\nالسطر الثاني", $this->rewrite("أهلاً، إزيك، كويس؟\nالسطر التاني"));
    }

    public function test_a_copy_saved_before_this_is_cleaned_when_it_is_used_again(): void
    {
        $text = 'إيه الأخبار النهارده';
        $this->answer('وش الأخبار اليوم');
        $this->rewrite($text);
        $saved = 'وش الأخبار اليوم [[0]]';
        $service = app(VoiceCloningService::class);
        $instruction = (new \ReflectionMethod($service, 'rewriteInstruction'))->invoke($service, 'ar-SA');
        $key = 'listen:clone-dialect:v3:'.sha1($instruction.'|'.$text);
        $this->assertSame('وش الأخبار اليوم', Cache::get($key), 'the key the site saves under');
        Cache::put($key, $saved, 600);

        $this->assertSame('وش الأخبار اليوم', $this->rewrite($text));
        $this->assertCount(1, $this->prompts, 'without asking again');
    }

    public function test_a_text_with_a_tag_and_a_saved_word_keeps_both_and_loses_only_the_extra_one(): void
    {
        $this->answer('وش [[1]] الحين [[0]] يا هلا [[2]]');

        $this->assertSame('وش عِلْم الحين <laugh> يا هلا', $this->rewrite('إيه <laugh> دلوقتي عِلْم أهلاً', ['عِلْم']));
        $this->assertStringContainsString('Keep every marker like [[0]]', $this->prompts[0]);
    }

    public function test_a_tag_that_went_missing_still_gives_the_members_own_text(): void
    {
        $this->answer('وش الأخبار الحين [[4]]');

        $this->assertSame('إيه الأخبار <laugh> دلوقتي', $this->rewrite('إيه الأخبار <laugh> دلوقتي'));
    }

    public function test_brackets_the_member_wrote_stay(): void
    {
        $this->answer('شوف المرجع [[5]] الحين');

        $this->assertSame('شوف المرجع [[5]] الحين', $this->rewrite('بص على المرجع [[5]] دلوقتي'));
    }

    /** @param list<string> $keep */
    private function rewrite(string $text, array $keep = []): string
    {
        return app(VoiceCloningService::class)->speakableText($text, 'ar-SA', $keep);
    }

    private function answer(string $rewritten): void
    {
        Http::fake(function ($request) use ($rewritten) {
            $this->prompts[] = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $rewritten]]]]]]);
        });
    }
}
