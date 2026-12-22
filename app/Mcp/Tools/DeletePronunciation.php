<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Api\V1\PronunciationController;
use App\Mcp\McpCaller;
use App\Models\ApiKey;
use App\Support\Api\ApiError;
use App\Support\Api\ApiScopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * Deletes one saved pronunciation for good (DELETE /v1/pronunciations/{id}). Only for an app
 * that connects with the member's own API key: the page where a member allows an app with
 * "Sign in with Listen" promises it cannot delete anything (lang connect.cannot), so a connected
 * app is never offered this tool and cannot call it.
 */
#[Name('delete_pronunciation')]
#[Title('Delete a saved pronunciation')]
#[Description('Delete one of the person\'s saved pronunciations for good: the word is then said the usual way in new recordings. Use it only when the person asks to remove that word. Take the id from list_pronunciations.')]
#[IsDestructive]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class DeletePronunciation extends PronunciationTool
{
    protected function scope(): string
    {
        return ApiScopes::PRONUNCIATIONS_WRITE;
    }

    public function shouldRegister(): bool
    {
        $apiKey = request()->attributes->get('api_key');

        return parent::shouldRegister() && $apiKey instanceof ApiKey && ! $apiKey->isConnectedApp();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'pronunciation_id' => $schema->integer()->min(1)->required()
                ->description('The id of the saved word, from list_pronunciations.'),
        ];
    }

    protected function run(Request $request, McpCaller $caller): Response|ResponseFactory
    {
        if ($caller->apiKey->isConnectedApp()) {
            throw new ApiError(403, ApiError::TYPE_PERMISSION, 'delete_not_allowed',
                'An app connected with "Sign in with Listen" cannot delete anything. The person can delete the word in the Listen studio.');
        }
        $input = $request->validate(['pronunciation_id' => ['required', 'integer', 'min:1']]);
        $gone = $caller->call(PronunciationController::class, 'destroy', 'DELETE', '/pronunciations/'.$input['pronunciation_id'], [], [(string) $input['pronunciation_id']]);

        return Response::make([Response::text('Deleted saved pronunciation #'.$gone['pronunciation_id'].'. New recordings say that word the usual way.')])
            ->withStructuredContent($gone);
    }
}
