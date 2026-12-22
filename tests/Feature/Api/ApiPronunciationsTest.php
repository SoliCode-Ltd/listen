<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\V1\PronunciationController;
use App\Mcp\ConnectedApps;
use App\Models\ApiKey;
use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Api\ApiError;
use App\Support\Api\ApiScopes;
use App\Support\Pronunciations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * /v1/pronunciations: a member's own saved pronunciations (the studio's «النطق» button) through
 * the developer API, with the studio's own checks and limit; a voice made through the API says a
 * saved word the saved way; and all of it only where the admin switched the feature on, with the
 * docs and the OpenAPI file silent until it is on for everyone.
 */
class ApiPronunciationsTest extends TestCase
{
    use InteractsWithDeveloperApi;
    use RefreshDatabase;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeveloperApi();
        $this->plan = $this->apiPlan();
    }

    private function member(bool $admin = false): User
    {
        $user = $this->apiMember($this->plan);
        if ($admin) {
            $user->forceFill(['is_admin' => true])->save();
        }

        return $user;
    }

    private function switchTo(string $mode): void
    {
        SiteSetting::set(Pronunciations::SETTING, $mode, 'tts');
    }

    public function test_a_member_lists_saves_changes_and_deletes_their_words(): void
    {
        $this->switchTo(Pronunciations::ON);
        $user = $this->member();
        $plain = $this->issueKey($user)['plain'];

        $this->apiGet($plain, '/pronunciations')->assertOk()
            ->assertExactJson(['pronunciations' => [], 'count' => 0, 'limit' => Pronunciations::LIMIT]);

        // A new word: 201, and it is the studio's own row.
        $saved = $this->apiPost($plain, '/pronunciations', ['word' => 'علم', 'spoken' => 'عِلْم', 'joined_letters' => true])->assertStatus(201);
        $row = Pronunciation::query()->where('user_id', $user->id)->sole();
        $this->assertSame(['pronunciation_id' => $row->id, 'word' => 'علم', 'spoken' => 'عِلْم', 'joined_letters' => true, 'created' => true],
            array_diff_key($saved->json(), ['updated_at' => 1]));
        $this->assertSame([$row->id, 'علم', 'عِلْم'], [$saved->json('pronunciation_id'), $row->word, $row->spoken]);
        $this->assertNotNull($saved->json('updated_at'));

        // The same word again takes the new pronunciation: one row still.
        $this->apiPost($plain, '/pronunciations', ['word' => 'علم', 'spoken' => 'عَلَم'])->assertOk()
            ->assertJsonPath('pronunciation_id', $row->id)->assertJsonPath('spoken', 'عَلَم')->assertJsonPath('created', false)->assertJsonPath('joined_letters', false);
        $this->apiPost($plain, '/pronunciations', ['word' => 'Nguyen', 'spoken' => 'Win', 'joined_letters' => true])->assertStatus(201)
            ->assertJsonPath('joined_letters', false);

        $list = $this->apiGet($plain, '/pronunciations')->assertOk();
        $this->assertSame(['Nguyen', 'علم'], array_column($list->json('pronunciations'), 'word'), 'newest first');
        $this->assertSame([2, Pronunciations::LIMIT], [$list->json('count'), $list->json('limit')]);

        // Deleted for good; a second time there is nothing to delete.
        $this->apiDelete($plain, '/pronunciations/'.$row->id)->assertOk()->assertExactJson(['pronunciation_id' => $row->id, 'deleted' => true]);
        $this->assertSame(['Nguyen'], Pronunciation::query()->where('user_id', $user->id)->pluck('word')->all());
        $this->assertApiError($this->apiDelete($plain, '/pronunciations/'.$row->id), 404, 'pronunciation_not_found', 'invalid_request_error', 'pronunciation_id');
        $this->assertApiError($this->apiDelete($plain, '/pronunciations/abc'), 404, 'pronunciation_not_found');
    }

    public function test_the_studios_own_checks_answer_as_api_errors(): void
    {
        $this->switchTo(Pronunciations::ON);
        $plain = $this->issueKey($this->member())['plain'];
        $refused = fn (array $body, string $param): TestResponse => $this->assertApiError($this->apiPost($plain, '/pronunciations', $body), 422, 'validation_failed', 'invalid_request_error', $param);

        $refused(['word' => 'علم'], 'spoken');
        $refused(['spoken' => 'عِلْم'], 'word');
        $refused(['word' => 'علم', 'spoken' => 'علم'], 'spoken');
        $refused(['word' => '<b>', 'spoken' => 'bee'], 'word');
        $refused(['word' => 'one two three four', 'spoken' => 'x'], 'word');
        $refused(['word' => 'علم', 'spoken' => 'عِلْم', 'joined_letters' => 'yes'], 'joined_letters');
        $this->assertSame(0, Pronunciation::query()->count());
    }

    public function test_a_full_list_has_a_code_of_its_own(): void
    {
        $this->switchTo(Pronunciations::ON);
        $user = $this->member();
        $plain = $this->issueKey($user)['plain'];
        foreach (range(1, Pronunciations::LIMIT) as $n) {
            Pronunciation::query()->create(['user_id' => $user->id, 'word' => "word{$n}", 'word_key' => "word{$n}", 'spoken' => "said{$n}"]);
        }

        $this->assertApiError($this->apiPost($plain, '/pronunciations', ['word' => 'extra', 'spoken' => 'ekstra']), 409, 'pronunciation_limit_reached', 'invalid_request_error', 'word');
        // A word already on the list can still be changed.
        $this->apiPost($plain, '/pronunciations', ['word' => 'word7', 'spoken' => 'seven'])->assertOk()->assertJsonPath('created', false);
        $this->assertSame(Pronunciations::LIMIT, Pronunciation::query()->where('user_id', $user->id)->count());
    }

    public function test_it_answers_only_where_the_admin_switched_it_on(): void
    {
        $member = $this->member();
        $plain = $this->issueKey($member)['plain'];
        $admin = $this->member(admin: true);
        $adminKey = $this->issueKey($admin)['plain'];
        $closed = function (string $key): void {
            $this->assertApiError($this->apiGet($key, '/pronunciations'), 403, 'pronunciations_not_available', 'permission_error');
            $this->assertApiError($this->apiPost($key, '/pronunciations', ['word' => 'علم', 'spoken' => 'عِلْم']), 403, 'pronunciations_not_available');
            $this->assertApiError($this->apiDelete($key, '/pronunciations/1'), 403, 'pronunciations_not_available');
        };

        // Off (as every site starts): nobody.
        $closed($plain);
        $closed($adminKey);
        // Admin accounts only, as live is today.
        $this->switchTo(Pronunciations::ADMINS);
        $closed($plain);
        $this->apiPost($adminKey, '/pronunciations', ['word' => 'علم', 'spoken' => 'عِلْم'])->assertStatus(201);
        $this->apiGet($adminKey, '/pronunciations')->assertOk()->assertJsonPath('count', 1);
        $this->assertSame(0, Pronunciation::query()->where('user_id', $member->id)->count());
    }

    public function test_each_permission_opens_only_its_own_part(): void
    {
        $this->switchTo(Pronunciations::ON);
        $user = $this->member();
        $read = $this->issueKey($user, [ApiScopes::PRONUNCIATIONS_READ])['plain'];
        $write = $this->issueKey($user, [ApiScopes::PRONUNCIATIONS_WRITE])['plain'];
        $speech = $this->issueKey($user, [ApiScopes::TEXT_TO_SPEECH])['plain'];

        $this->apiGet($read, '/pronunciations')->assertOk();
        $this->assertApiError($this->apiPost($read, '/pronunciations', ['word' => 'علم', 'spoken' => 'عِلْم']), 403, 'missing_permission');
        $this->assertApiError($this->apiDelete($read, '/pronunciations/1'), 403, 'missing_permission');

        $id = $this->apiPost($write, '/pronunciations', ['word' => 'علم', 'spoken' => 'عِلْم'])->assertStatus(201)->json('pronunciation_id');
        $this->assertApiError($this->apiGet($write, '/pronunciations'), 403, 'missing_permission');
        $this->apiDelete($write, '/pronunciations/'.$id)->assertOk();

        $this->assertApiError($this->apiGet($speech, '/pronunciations'), 403, 'missing_permission');
        $this->assertApiError($this->apiPost($speech, '/pronunciations', ['word' => 'علم', 'spoken' => 'عِلْم']), 403, 'missing_permission');
    }

    public function test_one_members_words_are_never_anothers(): void
    {
        $this->switchTo(Pronunciations::ON);
        $mine = $this->member();
        $theirs = $this->member();
        $myKey = $this->issueKey($mine)['plain'];
        $theirKey = $this->issueKey($theirs)['plain'];
        $id = $this->apiPost($myKey, '/pronunciations', ['word' => 'علم', 'spoken' => 'عِلْم'])->assertStatus(201)->json('pronunciation_id');

        $this->apiGet($theirKey, '/pronunciations')->assertOk()->assertJsonPath('count', 0);
        $this->assertApiError($this->apiDelete($theirKey, '/pronunciations/'.$id), 404, 'pronunciation_not_found');
        // The same word saved by the other member is a row of their own.
        $this->apiPost($theirKey, '/pronunciations', ['word' => 'علم', 'spoken' => 'عَلَم'])->assertStatus(201)->assertJsonPath('created', true);
        $this->apiGet($myKey, '/pronunciations')->assertJsonPath('pronunciations.0.spoken', 'عِلْم');
    }

    /**
     * "Sign in with Listen" promises a connected app cannot delete anything. Its sign-in is not an
     * API key (SignInWithListenTest), and were its key ever to reach this endpoint, it is refused here.
     */
    public function test_a_connected_apps_key_can_never_delete_a_word(): void
    {
        $this->switchTo(Pronunciations::ON);
        $user = $this->member();
        $row = Pronunciation::query()->create(['user_id' => $user->id, 'word' => 'Nguyen', 'word_key' => 'nguyen', 'spoken' => 'Win']);
        $appKey = ApiKey::forConnectedApp($user, 'An AI app', (string) Str::uuid(), ConnectedApps::scopesFor($user));
        $this->assertTrue($appKey->allows(ApiScopes::PRONUNCIATIONS_WRITE));
        $request = Request::create('/v1/pronunciations/'.$row->id, 'DELETE');
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('api_key', $appKey);

        try {
            app(PronunciationController::class)->destroy($request, (string) $row->id);
            $this->fail('A connected app deleted a word.');
        } catch (ApiError $e) {
            $this->assertSame([403, 'delete_not_allowed'], [$e->status, $e->errorCode]);
        }
        $this->assertNotNull($row->fresh());
    }

    public function test_a_voice_made_through_the_api_says_a_saved_word_the_saved_way(): void
    {
        // Admin accounts only: the admin's voice has their word, another member's has not.
        $this->switchTo(Pronunciations::ADMINS);
        $voice = $this->premiumVoice();
        $spoken = function (User $user) use ($voice): array {
            Pronunciation::query()->create(['user_id' => $user->id, 'word' => 'Nguyen', 'word_key' => 'nguyen', 'spoken' => 'Win']);
            $this->speak($this->issueKey($user)['plain'], $voice, ['text' => 'Please welcome Nguyen to the show.'])->assertOk();
            $generation = AudioGeneration::query()->where('user_id', $user->id)->sole();

            return [$generation->input_text, $generation->settings_snapshot['spoken_text'] ?? null];
        };
        $admin = $this->member(admin: true);
        $member = $this->member();

        $this->assertSame(['Please welcome Nguyen to the show.', 'Please welcome Win to the show.'], $spoken($admin));
        [$written, $read] = $spoken($member);
        $this->assertSame('Please welcome Nguyen to the show.', $written);
        $this->assertNotSame('Please welcome Win to the show.', $read);
    }

    public function test_the_docs_and_the_openapi_file_say_nothing_until_it_is_on_for_everyone(): void
    {
        $docs = function (string $locale): string {
            app()->setLocale($locale);

            return (string) $this->getLocalizedRoute('developers')->assertOk()->getContent();
        };
        $spec = fn (): array => $this->get('/v1/openapi.json')->assertOk()->json();

        foreach ([Pronunciations::OFF, Pronunciations::ADMINS] as $mode) {
            $this->switchTo($mode);
            foreach (['en', 'ar'] as $locale) {
                $page = $docs($locale);
                $this->assertStringNotContainsString('pronunciation', $page, "{$mode} {$locale}");
                $this->assertStringNotContainsString('نطق الكلمات', $page, "{$mode} {$locale}");
            }
            $this->assertStringNotContainsString('ronunciation', (string) json_encode($spec()));
            $this->assertNotContains(ApiScopes::PRONUNCIATIONS_READ, ApiScopes::offered());
        }

        $this->switchTo(Pronunciations::ON);
        foreach (['en' => 'Saved pronunciations', 'ar' => 'نطق الكلمات المحفوظ'] as $locale => $title) {
            $page = $docs($locale);
            foreach ([$title, '/v1/pronunciations', 'id="list-pronunciations"', 'id="save-pronunciation"', 'id="delete-pronunciation"', 'pronunciation_limit_reached', 'pronunciations_not_available', 'pronunciations_read', 'pronunciations_write', 'list_pronunciations', 'save_pronunciation', 'delete_pronunciation', 'joined_letters'] as $part) {
                $this->assertStringContainsString($part, $page, "{$locale}: {$part}");
            }
            $this->assertStringNotContainsString('developers.docs.', $page, "{$locale}: no text shown as its key");
        }
        $paths = $spec()['paths'];
        $this->assertSame(['get', 'post'], array_keys($paths['/pronunciations']));
        $this->assertSame(['delete'], array_keys($paths['/pronunciations/{pronunciation_id}']));
        $this->assertContains('Pronunciations', array_column($spec()['tags'], 'name'));
        $this->assertSame(['word', 'spoken'], $spec()['components']['schemas']['PronunciationRequest']['required']);
        $this->assertSame([ApiScopes::PRONUNCIATIONS_READ, ApiScopes::PRONUNCIATIONS_WRITE], array_values(array_intersect(ApiScopes::offered(), [ApiScopes::PRONUNCIATIONS_READ, ApiScopes::PRONUNCIATIONS_WRITE])));
    }

    /** A member choosing a key's permissions sees these two only when the feature is on for them. */
    public function test_a_key_is_offered_these_permissions_only_by_a_member_who_has_the_feature(): void
    {
        $member = $this->member();
        $admin = $this->member(admin: true);
        $this->switchTo(Pronunciations::ADMINS);

        $this->assertNotContains(ApiScopes::PRONUNCIATIONS_WRITE, ApiScopes::offered($member));
        $this->assertContains(ApiScopes::PRONUNCIATIONS_READ, ApiScopes::offered($admin));
        $this->assertContains(ApiScopes::PRONUNCIATIONS_WRITE, ApiScopes::offered($admin));
        $this->assertNotContains(ApiScopes::PRONUNCIATIONS_READ, ApiScopes::offered());
    }
}
