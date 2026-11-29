<?php

namespace App\Services\Tts;

/**
 * A Gemini request that is worth sending again: a 5xx, a reply that
 * finished without audio, or a connection that never opened. Rate limits
 * and bad requests are not transient.
 */
class TransientGeminiException extends \RuntimeException
{
}
