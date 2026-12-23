<?php

namespace Tests\Support;

use App\Models\Agent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsAppNumber;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * What a test of an agent on WhatsApp needs to stand in for Meta and the text model: copies of
 * WhatsAppAgentTest's own private helpers (that class stays as it is), for the tests that are not
 * in it. Meta's webhook is called signed with SECRET; Graph and the model go through Http::fake.
 * The test sets services.whatsapp.app_secret to SECRET in its setUp, as WhatsAppAgentTest does.
 */
trait WhatsAppFakes
{
    private const SECRET = 'test-app-secret';

    private const PNID = '106540352242922';

    private const PHONE = '966501234567';

    private const BSUID = 'SA.13491208655302741918';

    private function owner(bool $admin = true, int $credits = 500000): User
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => $credits, 'allow_overage' => false,
            'agents_enabled' => true, 'agent_concurrent_calls' => 20]);
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => $admin])->save();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }

    /** A number that answers with $agent (a new live agent of its owner when none is given). */
    private function number(?User $owner = null, ?Agent $agent = null): WhatsAppNumber
    {
        $owner ??= $agent?->user ?? $this->owner();
        $agent ??= Agent::create([
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare',
            'jobs' => ['answer', 'leads'], 'language' => 'ar', 'dialect' => 'ar-EG', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'أهلًا بيك',
        ]);

        return WhatsAppNumber::query()->create([
            'user_id' => $owner->id, 'agent_id' => $agent->id, 'phone_number_id' => self::PNID,
            'waba_id' => '102290129340398', 'display_phone_number' => '+1 555 000 1111', 'status' => WhatsAppNumber::ON,
        ])->load('agent');
    }

    /** A text message from the customer, as Meta sends it. */
    private function text(string $body, string $wamid, ?int $at = null, string $from = self::PHONE, ?string $bsuid = self::BSUID): array
    {
        return [
            'contacts' => [array_filter(['profile' => ['name' => 'Ahmed'], 'wa_id' => $from, 'user_id' => $bsuid])],
            'messages' => [array_filter(['from' => $from, 'from_user_id' => $bsuid, 'id' => $wamid, 'timestamp' => (string) ($at ?? now()->getTimestamp()), 'type' => 'text', 'text' => ['body' => $body]])],
        ];
    }

    private function payload(array $value, string $field = 'messages'): string
    {
        return (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '102290129340398', 'changes' => [[
            'field' => $field,
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => self::PNID]] + $value,
        ]]]]]);
    }

    /** One delivery from Meta, signed as Meta signs it; its messages are answered once it has its reply. */
    private function deliver(array $value, string $field = 'messages'): TestResponse
    {
        $json = $this->payload($value, $field);

        return $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, self::SECRET),
        ], $json);
    }

    /**
     * The text model answers these, in order; Meta takes every reply (or answers as $graph says).
     *
     * @param  list<array<string, mixed>>  $answers
     */
    private function fake(array $answers, ?\Closure $graph = null): void
    {
        $sequence = new ResponseSequence([]);
        foreach ($answers as $answer) {
            $sequence->push($answer);
        }
        $sequence->dontFailWhenEmpty();
        $sent = 0;
        Http::fake([
            '*:generateContent' => $sequence,
            'graph.facebook.com/*' => $graph ?? function (HttpRequest $r) use (&$sent) {
                if (($r->data()['status'] ?? null) === 'read') {
                    return Http::response(['success' => true]);
                }
                // A photo's or voice message's file is not given here.
                if ($r->method() === 'GET' && ! str_contains($r->url(), 'fields=')) {
                    return Http::response(['error' => ['code' => 100, 'message' => 'Unsupported get request.']], 400);
                }
                $sent++;

                return Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['input' => self::PHONE, 'wa_id' => self::PHONE]], 'messages' => [['id' => 'wamid.OUT'.$sent]]]);
            },
        ]);
    }

    /** @return list<HttpRequest> */
    private function graphRequests(): array
    {
        return Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), 'graph.facebook.com'))->map(fn (array $pair) => $pair[0])->values()->all();
    }

    private static function says(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 30, 'thoughtsTokenCount' => 10]];
    }

    private static function calls(string $tool, array $args): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => $tool, 'args' => $args]]]]]], 'usageMetadata' => ['promptTokenCount' => 1100, 'candidatesTokenCount' => 15]];
    }
}
