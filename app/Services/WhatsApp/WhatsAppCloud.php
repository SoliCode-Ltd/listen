<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta's WhatsApp Cloud API, as Listen uses it: send a text reply (or the words with Listen's
 * own "Pay now" button, sendCtaUrl), mark a message read with the typing dots while the answer
 * is written, read a number's name, and fetch a customer's photo or voice message to be read for
 * the agent. Nothing here writes a message's words, a file or a customer's number to the logs.
 */
class WhatsAppCloud
{
    /** WhatsApp's longest text message. */
    public const MAX_TEXT = 4096;

    /** The longest words of a message with a button (Meta's cta_url body), and of its button. */
    public const MAX_BUTTON_BODY = 1024;

    public const MAX_BUTTON_LABEL = 20;

    /**
     * Errors that will not go away by sending again (Meta's list of error codes): the 24-hour
     * window closed (131047), the customer cannot get messages (131026) or is blocked by the
     * business (130403), a test number's recipient is not on its list (131030), the message
     * itself was refused (100, 131008, 131009, 131051, 135000), the token or the permission is
     * wrong (0, 3, 10, 190, 131005, and 200 to 299), the number is gone or not registered (33,
     * 131045, 133010), the account cannot pay (131042) or is restricted (368, 130497, 131031,
     * 131037, 131048, 131064). Anything else (Meta busy or in maintenance, too many messages at
     * once: 1, 2, 4, 80007, 130429, 131000, 131016, 131056, 131057) may be tried again.
     */
    private const FINAL = [0, 3, 10, 33, 100, 190, 368, 130403, 130472, 130497, 131005, 131008, 131009, 131021, 131026, 131030, 131031, 131037, 131042, 131045, 131047, 131048, 131051, 131064, 133010, 135000];

    /**
     * A message that went out with no clear answer back: no answer in time, or Meta's gateway
     * gave up waiting for its server (HTTP 502, 504, with no error of Meta's). It may have
     * reached the customer, so it is never sent again.
     */
    public const MAY_HAVE_ARRIVED = ['timeout', 'http_502', 'http_504'];

    /**
     * Sends a text to the customer of $thread (recipient(): their phone number, or their
     * business-scoped user id).
     *
     * @return array{ok: bool, id?: string, error?: string, final?: bool}
     */
    public function sendText(WhatsAppNumber $number, WhatsAppThread $thread, string $text, bool $preview = false): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['ok' => false, 'error' => 'empty', 'final' => true];
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT - 1).'…';
        }
        $to = $this->recipient($thread);
        if ($to === null) {
            return ['ok' => false, 'error' => 'no_recipient', 'final' => true];
        }

        $response = $this->post($number, ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $to + [
            'type' => 'text',
            'text' => ['preview_url' => $preview, 'body' => $text],
        ]);
        if ($response['ok']) {
            // Meta took it, with or without its id for it: never sent a second time.
            return ['ok' => true, 'id' => (string) data_get($response['json'], 'messages.0.id', '')];
        }

        return $response;
    }

    /**
     * Words with one button that opens a web page (Meta's cta_url message): Listen's own "Pay now". A
     * free-form message, so only inside the 24-hour window, like a text. The body is cut to Meta's 1024
     * characters and the button's words to 20; the address is never in the words, so no preview fetches it.
     *
     * @return array{ok: bool, id?: string, error?: string, final?: bool}
     */
    public function sendCtaUrl(WhatsAppNumber $number, WhatsAppThread $thread, string $body, string $label, string $url): array
    {
        $body = trim($body);
        if ($body === '') {
            return ['ok' => false, 'error' => 'empty', 'final' => true];
        }
        if (preg_match('#^https://\S+$#i', $url) !== 1) {
            return ['ok' => false, 'error' => 'bad_url', 'final' => true];
        }
        if (mb_strlen($body) > self::MAX_BUTTON_BODY) {
            $body = mb_substr($body, 0, self::MAX_BUTTON_BODY - 1).'…';
        }
        $label = mb_substr(trim($label), 0, self::MAX_BUTTON_LABEL);
        $to = $this->recipient($thread);
        if ($to === null) {
            return ['ok' => false, 'error' => 'no_recipient', 'final' => true];
        }

        $response = $this->post($number, ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual'] + $to + [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'cta_url',
                'body' => ['text' => $body],
                'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => $label, 'url' => $url]],
            ],
        ]);
        if ($response['ok']) {
            // Meta took it, with or without its id for it: never sent a second time.
            return ['ok' => true, 'id' => (string) data_get($response['json'], 'messages.0.id', '')];
        }

        return $response;
    }

    /**
     * Who a message goes to: the customer's phone number when Meta gave it, with its + (Meta's
     * advice: without it Meta may put the business number's country code in front, and the
     * message goes to another number), otherwise their business-scoped user id; null with neither.
     *
     * @return array{to: string}|array{recipient: string}|null
     */
    private function recipient(WhatsAppThread $thread): ?array
    {
        $phone = preg_replace('/\D+/', '', (string) $thread->wa_id) ?? '';
        $to = $phone !== '' ? ['to' => '+'.$phone] : ['recipient' => trim((string) $thread->bsuid)];

        return ($to['to'] ?? $to['recipient'] ?? '') === '' ? null : $to;
    }

    /**
     * The customer's message shows as read, with the typing dots until the reply is sent (or for
     * up to 25 seconds). Best effort: a failure here changes nothing else.
     */
    public function markRead(WhatsAppNumber $number, string $wamid, bool $typing = true): bool
    {
        if ($wamid === '') {
            return false;
        }

        return $this->post($number, ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $wamid]
            + ($typing ? ['typing_indicator' => ['type' => 'text']] : []), 8)['ok'];
    }

    /**
     * The number as Meta knows it, to check a connection works: its display number and name.
     *
     * @return array{ok: bool, display_phone_number?: string, verified_name?: string, error?: string}
     */
    public function numberInfo(WhatsAppNumber $number): array
    {
        $token = $number->accessToken();
        if ($token === '') {
            return ['ok' => false, 'error' => 'no_token'];
        }
        try {
            $response = $this->client($token, 10)->get($this->url($number->phone_number_id), ['fields' => 'display_phone_number,verified_name']);
        } catch (ConnectionException) {
            return ['ok' => false, 'error' => 'unreachable'];
        }
        if (! $response->successful()) {
            return ['ok' => false, 'error' => self::errorOf($response)];
        }

        return [
            'ok' => true,
            'display_phone_number' => (string) $response->json('display_phone_number', ''),
            'verified_name' => (string) $response->json('verified_name', ''),
        ];
    }

    /**
     * A customer's photo or voice message, fetched to be read for the agent (WhatsAppMedia), in
     * Meta's two steps, both with the number's token: the file's address from its id (the
     * address works for five minutes), then the file. Only a file of one of $types and of at most
     * $maxBytes; the token is only ever sent to Meta's own addresses. The file is never kept.
     *
     * @param  list<string>  $types  the kinds of file taken ("image/jpeg")
     * @return array{ok: bool, bytes?: string, mime?: string, error?: string}
     */
    public function media(WhatsAppNumber $number, string $id, array $types, int $maxBytes, int $timeout = 15): array
    {
        $token = $number->accessToken();
        if ($token === '') {
            return ['ok' => false, 'error' => 'no_token'];
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $id) !== 1) {
            return ['ok' => false, 'error' => 'no_id'];
        }
        try {
            $info = $this->client($token, max(3, min(10, $timeout)))->get($this->url(rawurlencode($id)));
        } catch (ConnectionException) {
            return ['ok' => false, 'error' => 'unreachable'];
        }
        if (! $info->successful()) {
            return ['ok' => false, 'error' => self::errorOf($info)];
        }
        $url = (string) $info->json('url', '');
        $mime = strtolower(trim(explode(';', (string) $info->json('mime_type', ''))[0]));
        if (! self::isMetaFile($url)) {
            return ['ok' => false, 'error' => 'no_url'];
        }
        if (! in_array($mime, $types, true)) {
            return ['ok' => false, 'error' => 'type'];
        }
        if ((int) $info->json('file_size', 0) > $maxBytes) {
            return ['ok' => false, 'error' => 'big'];
        }
        try {
            $file = Http::withToken($token)->connectTimeout(5)->timeout(max(3, $timeout))->withOptions(['allow_redirects' => false])->get($url);
        } catch (ConnectionException) {
            return ['ok' => false, 'error' => 'unreachable'];
        }
        $bytes = $file->successful() ? (string) $file->body() : '';
        // A page in place of the file (an address that ran out) is no file.
        if ($bytes === '' || str_starts_with(strtolower((string) $file->header('Content-Type')), 'text/')) {
            return ['ok' => false, 'error' => $file->successful() ? 'empty' : 'http_'.$file->status()];
        }
        if (strlen($bytes) > $maxBytes) {
            return ['ok' => false, 'error' => 'big'];
        }

        return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime];
    }

    /** An address of Meta's own (where its files are), over HTTPS: the only place the number's token goes. */
    private static function isMetaFile(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['port'])
            && preg_match('/(?:^|\.)(?:fbsbx\.com|facebook\.com|fbcdn\.net|whatsapp\.net)$/', $host) === 1;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, json?: array<string, mixed>, error?: string, final?: bool}
     */
    private function post(WhatsAppNumber $number, array $body, int $timeout = 15): array
    {
        $token = $number->accessToken();
        if ($token === '') {
            return ['ok' => false, 'error' => 'no_token', 'final' => true];
        }
        try {
            // A connection that never opened sent nothing, so it is tried once more; a request
            // that went out and timed out is not (the customer may already have the message).
            $response = $this->client($token, $timeout)
                ->retry(2, 300, fn (\Throwable $e): bool => self::neverSent($e), false)
                ->post($this->url($number->phone_number_id.'/messages'), $body);
        } catch (ConnectionException $e) {
            // Never sent: it may be sent again. Sent with no answer in time: it may have reached
            // the customer, so it is not sent again (a customer never gets a reply twice).
            $neverSent = self::neverSent($e);
            Log::warning('WhatsApp: Meta could not be reached.', ['number' => $number->id, 'sent' => ! $neverSent]);

            return ['ok' => false, 'error' => $neverSent ? 'unreachable' : 'timeout', 'final' => ! $neverSent];
        }
        if ($response->successful()) {
            return ['ok' => true, 'json' => (array) $response->json()];
        }
        $error = self::errorOf($response);
        Log::warning('WhatsApp: Meta refused a message.', ['number' => $number->id, 'status' => $response->status(), 'error' => $error]);

        return ['ok' => false, 'error' => $error, 'final' => self::isFinal($error)];
    }

    /**
     * Whether a request failed before anything reached Meta: its name was not found (cURL 6),
     * no connection opened (7), or opening one timed out (28 while connecting or resolving).
     * A connection lost after that (a reset, a read that timed out) may have delivered it.
     */
    public static function neverSent(\Throwable $e): bool
    {
        return $e instanceof ConnectionException
            && preg_match('/cURL error (?:6|7):|cURL error 28: (?:Connection|Resolving) timed out/i', $e->getMessage()) === 1;
    }

    /**
     * Whether the message is not sent again: Meta's error code says it would fail the same way,
     * or it may have arrived already.
     */
    public static function isFinal(string $error): bool
    {
        if (in_array($error, self::MAY_HAVE_ARRIVED, true)) {
            return true;
        }
        if (preg_match('/^\d+$/', $error) !== 1) {
            return false;
        }
        $code = (int) $error;

        return in_array($code, self::FINAL, true) || ($code >= 200 && $code <= 299);
    }

    /** Meta's error code ("131047"), or the HTTP status when it gave none ("http_500"). */
    private static function errorOf(Response $response): string
    {
        $code = $response->json('error.code');

        return is_numeric($code) ? (string) (int) $code : 'http_'.$response->status();
    }

    private function client(string $token, int $timeout): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->asJson()->connectTimeout(5)->timeout($timeout);
    }

    private function url(string $path): string
    {
        $base = rtrim((string) config('services.whatsapp.graph_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('services.whatsapp.graph_version', 'v27.0'), '/');

        return $base.'/'.$version.'/'.ltrim($path, '/');
    }
}
