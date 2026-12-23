<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\ListenServer;
use App\Models\Plan;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Api\ApiScopes;
use App\Support\Pronunciations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\InteractsWithDeveloperApi;
use Tests\TestCase;

/**
 * The MCP server's tools on a member's saved pronunciations: list_pronunciations,
 * save_pronunciation and delete_pronunciation, through the API's own endpoints, so the same
 * checks and limit. Offered only where the feature is on for the key's member and the key has
 * the permission; the docs name them only once it is on for everyone.
 */
class McpPronunciationsTest extends TestCase
{
    use InteractsWithDeveloperApi;
    use RefreshDatabase;

    private const TOOLS = ['list_pronunciations', 'save_pronunciation', 'delete_pronunciation'];

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeveloperApi();
        $this->plan = $this->apiPlan();
    }

    public function test_the_tools_are_offered_only_where_the_feature_is_on_and_the_key_allows_them(): void
    {
        $member = $this->issueKey($this->member())['plain'];
        $adminUser = $this->member(admin: true);
        $admin = $this->issueKey($adminUser)['plain'];
        $offered = fn (string $key): array => array_values(array_intersect(array_column($this->mcp($key, 'tools/list')->assertOk()->json('result.tools'), 'name'), self::TOOLS));
        $told = fn (string $key): string => (string) $this->mcp($key, 'initialize', ['protocolVersion' => '2025-06-18'])->json('result.instructions');

        // Off: nobody, and nothing is said of it.
        $this->assertSame([[], []], [$offered($member), $offered($admin)]);
        $this->assertStringNotContainsString('pronunciation', $told($admin));
        $this->assertSame([], array_values(array_intersect(ListenServer::toolNames(), self::TOOLS)));

        // Admin accounts only, as live is today: the admin's own app, and the public docs still silent.
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ADMINS, 'tts');
        $this->assertSame([], $offered($member));
        $this->assertStringNotContainsString('pronunciation', $told($member));
        $this->assertSame(self::TOOLS, $offered($admin));
        $this->assertStringContainsString('save_pronunciation only when the person asks', $told($admin));
        $this->assertSame([], array_values(array_intersect(ListenServer::toolNames(), self::TOOLS)));
        $this->callTool($member, 'save_pronunciation', ['word' => 'Nguyen', 'spoken' => 'Win'])
            ->assertJsonPath('error.message', 'Tool [save_pronunciation] not found.');

        // Each key sees what its permissions allow.
        $readOnly = $this->issueKey($adminUser, [ApiScopes::TEXT_TO_SPEECH, ApiScopes::PRONUNCIATIONS_READ])['plain'];
        $this->assertSame(['list_pronunciations'], $offered($readOnly));
        $this->assertSame([], $offered($this->issueKey($adminUser, [ApiScopes::TEXT_TO_SPEECH])['plain']));

        // What each does to the account.
        $tools = collect($this->mcp($admin, 'tools/list')->json('result.tools'))->keyBy('name');
        $this->assertTrue($tools['list_pronunciations']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['save_pronunciation']['annotations']['readOnlyHint'] ?? false);
        $this->assertTrue($tools['delete_pronunciation']['annotations']['destructiveHint']);
        $this->assertSame(['word', 'spoken'], $tools['save_pronunciation']['inputSchema']['required']);

        // On for everyone: every member, and the docs name the tools.
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON, 'tts');
        $this->assertSame(self::TOOLS, $offered($member));
        $this->assertSame(self::TOOLS, array_values(array_intersect(ListenServer::toolNames(), self::TOOLS)));
    }

    public function test_an_assistant_saves_lists_and_deletes_a_word_as_the_api_does(): void
    {
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON, 'tts');
        $user = $this->member();
        $plain = $this->issueKey($user)['plain'];

        $this->callTool($plain, 'list_pronunciations')->assertOk()->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.content.0.text', 'No saved pronunciations yet.');

        $saved = $this->callTool($plain, 'save_pronunciation', ['word' => 'Nguyen', 'spoken' => 'Win'])->assertOk()->assertJsonPath('result.isError', false);
        $row = Pronunciation::query()->where('user_id', $user->id)->sole();
        $this->assertSame(['Nguyen', 'Win'], [$row->word, $row->spoken]);
        $this->assertSame($row->id, $saved->json('result.structuredContent.pronunciation_id'));
        $this->assertStringStartsWith('Saved: "Nguyen" is now said "Win"', (string) $saved->json('result.content.0.text'));

        // The same word again changes it; the studio's checks refuse as tool errors.
        $this->assertStringStartsWith('Changed: "Nguyen" is now said "Wen"', (string) $this->callTool($plain, 'save_pronunciation', ['word' => 'Nguyen', 'spoken' => 'Wen'])->json('result.content.0.text'));
        $refused = $this->callTool($plain, 'save_pronunciation', ['word' => 'Nguyen', 'spoken' => 'Nguyen'])->assertOk()->assertJsonPath('result.isError', true);
        $this->assertStringStartsWith('validation_failed: ', (string) $refused->json('result.content.0.text'));
        $this->assertSame(1, Pronunciation::query()->count());

        $list = $this->callTool($plain, 'list_pronunciations')->assertJsonPath('result.isError', false);
        $this->assertSame([1, Pronunciations::LIMIT], [$list->json('result.structuredContent.count'), $list->json('result.structuredContent.limit')]);
        $this->assertStringContainsString('#'.$row->id.' "Nguyen" is said "Wen"', (string) $list->json('result.content.0.text'));

        // Deleted for good; a second time there is nothing to delete.
        $this->callTool($plain, 'delete_pronunciation', ['pronunciation_id' => $row->id])->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.deleted', true);
        $this->assertSame(0, Pronunciation::query()->count());
        $gone = $this->callTool($plain, 'delete_pronunciation', ['pronunciation_id' => $row->id])->assertJsonPath('result.isError', true);
        $this->assertStringStartsWith('pronunciation_not_found: ', (string) $gone->json('result.content.0.text'));
    }

    private function member(bool $admin = false): User
    {
        $user = $this->apiMember($this->plan);
        if ($admin) {
            $user->forceFill(['is_admin' => true])->save();
        }

        return $user;
    }

    /** @param  array<string, mixed>  $params */
    private function mcp(?string $key, string $method, array $params = []): TestResponse
    {
        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'];
        if ($key !== null) {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $headers);
    }

    /** @param  array<string, mixed>  $arguments */
    private function callTool(string $key, string $tool, array $arguments = []): TestResponse
    {
        return $this->mcp($key, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
    }
}
