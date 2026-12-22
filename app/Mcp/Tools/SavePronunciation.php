<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Api\V1\PronunciationController;
use App\Mcp\McpCaller;
use App\Support\Api\ApiScopes;
use App\Support\Pronunciations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * Saves how one word is said (POST /v1/pronunciations): a new word, or the new pronunciation of
 * a word already saved. It changes every recording the member makes from now on, wherever they
 * make it, so an assistant uses it only when asked. Not marked as adding only: saving a word
 * again replaces how it was said.
 */
#[Name('save_pronunciation')]
#[Title('Save a pronunciation')]
#[Description('Save how a word is said in every new Listen recording the person makes, here and in the studio. Use it only when the person asks to save or correct how a word is said: it changes all their future recordings (earlier ones stay as they are). Saving a word that is already saved replaces how it is said.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SavePronunciation extends PronunciationTool
{
    protected function scope(): string
    {
        return ApiScopes::PRONUNCIATIONS_WRITE;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'word' => $schema->string()->max(Pronunciations::WORD_MAX)->required()
                ->description('The word as it is written in the person\'s texts, without vowel marks: a word, a name or a brand, up to '.Pronunciations::WORD_TOKENS.' words.'),
            'spoken' => $schema->string()->max(Pronunciations::SPOKEN_MAX)->required()
                ->description('How it is said. Arabic: the same word with its vowel marks, on every letter for the most exact result (علم as عِلْم). English, or a name: spelled the way it sounds ("Nguyen" as "Win").'),
            'joined_letters' => $schema->boolean()
                ->description('Arabic only: true to say it this way also when و ف ب ل ك or ال is joined to its front (ومحمد). Default false.'),
        ];
    }

    protected function run(Request $request, McpCaller $caller): Response|ResponseFactory
    {
        $input = $request->validate([
            'word' => ['required', 'string'],
            'spoken' => ['required', 'string'],
            'joined_letters' => ['nullable', 'boolean'],
        ]);
        $saved = $caller->call(PronunciationController::class, 'store', 'POST', '/pronunciations', [
            'word' => $input['word'],
            'spoken' => $input['spoken'],
            'joined_letters' => (bool) ($input['joined_letters'] ?? false),
        ]);

        $text = ($saved['created'] ? 'Saved' : 'Changed').': "'.$saved['word'].'" is now said "'.$saved['spoken'].'"'
            .($saved['joined_letters'] ? ', also with a letter joined to its front' : '')
            .', in every new recording (#'.$saved['pronunciation_id'].'). Earlier recordings stay as they are.';

        return Response::make([Response::text($text)])->withStructuredContent($saved);
    }
}
