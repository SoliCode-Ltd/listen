<?php

namespace App\Services\Tts;

/**
 * Every Gemini key that can still speak today is at its limit for the minute:
 * the same request goes through once the minute is over.
 */
class GeminiMinuteLimitException extends \RuntimeException {}
