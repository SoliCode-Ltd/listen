<?php

namespace Tests\Support;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;

/**
 * What a test of an agent's written chat needs to stand in for the text model and the owner's
 * plan: copies of AgentChatTest's own private helpers (that class stays as it is), for the tests
 * that are not in it. The model's answers go through Http::fake on "*:generateContent".
 */
trait AgentChatFakes
{
    /** An owner on a plan with agents and the credits given (an admin when $admin). */
    private function owner(int $credits = 500000, bool $admin = false): User
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => $credits, 'allow_overage' => false,
            'agents_enabled' => true, 'agent_concurrent_calls' => 20]);
        $user = User::factory()->create();
        if ($admin) {
            $user->forceFill(['is_admin' => true])->save();
        }
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }

    /** What the text model answers: words, with the tokens it counted. */
    private static function says(string $text, int $in = 1200, int $out = 40): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out, 'thoughtsTokenCount' => 10]];
    }

    /** The text model calls one of its tools. */
    private static function calls(string $tool, array $args): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => $tool, 'args' => $args]]]]]], 'usageMetadata' => ['promptTokenCount' => 1100, 'candidatesTokenCount' => 15]];
    }
}
