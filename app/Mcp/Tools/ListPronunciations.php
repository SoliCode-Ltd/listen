<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Api\V1\PronunciationController;
use App\Mcp\McpCaller;
use App\Support\Api\ApiScopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * The words the member saved a pronunciation for (GET /v1/pronunciations): each is said that
 * way in every new recording they make, the ones made here included.
 */
#[Name('list_pronunciations')]
#[Title('List saved pronunciations')]
#[Description('List the words the person saved a pronunciation for in Listen. Each is said that way in every new recording they make, including the ones made here, so there is no need to respell those words in the text.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListPronunciations extends PronunciationTool
{
    protected function scope(): string
    {
        return ApiScopes::PRONUNCIATIONS_READ;
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, McpCaller $caller): Response|ResponseFactory
    {
        $list = $caller->call(PronunciationController::class, 'index', 'GET', '/pronunciations');
        $items = (array) $list['pronunciations'];
        $lines = array_map(static fn (array $item): string => '- #'.$item['pronunciation_id'].' "'.$item['word'].'" is said "'.$item['spoken'].'"'
            .($item['joined_letters'] ? ' (also with a letter joined to its front)' : ''), $items);

        $text = $items === []
            ? 'No saved pronunciations yet.'
            : implode("\n", $lines)."\n".$list['count'].' of '.$list['limit'].' words saved.';

        return Response::make([Response::text($text)])->withStructuredContent([
            'pronunciations' => $items,
            'count' => (int) $list['count'],
            'limit' => (int) $list['limit'],
        ]);
    }
}
