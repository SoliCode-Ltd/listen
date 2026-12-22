<?php

namespace App\Support\WhatsApp;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Errors on WhatsApp's way to the log, without anything a customer or the business wrote and
 * without a phone number: a database error's message holds the values it was given (a
 * customer's words, their number), so only the kind of error and where it was raised are kept.
 */
final class WhatsAppLog
{
    /** @param  array<string, int|string|null>  $context  ids only, never words or numbers */
    public static function error(string $what, \Throwable $e, array $context = []): void
    {
        Log::error($what, $context + [
            'error' => class_basename($e),
            'code' => $e instanceof QueryException ? (string) ($e->errorInfo[0] ?? $e->getCode()) : (string) $e->getCode(),
            'at' => basename($e->getFile()).':'.$e->getLine(),
        ]);
    }
}
