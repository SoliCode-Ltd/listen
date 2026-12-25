<?php

namespace App\Mcp\Tools;

use App\Models\ApiKey;
use App\Support\Pronunciations;

/**
 * A tool on the member's saved pronunciations (the studio's «النطق» button). Offered only where
 * the admin has switched the feature on for the key's member, besides the key's own permission.
 */
abstract class PronunciationTool extends ListenTool
{
    public function shouldRegister(): bool
    {
        $apiKey = request()->attributes->get('api_key');

        return parent::shouldRegister() && $apiKey instanceof ApiKey && Pronunciations::allowsMember((int) $apiKey->user_id);
    }
}
