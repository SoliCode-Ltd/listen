<?php

namespace App\Http\Controllers;

use App\Services\WhatsApp\WhatsAppInbox;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\WhatsApp\WhatsAppAccess;
use App\Support\WhatsApp\WhatsAppLog;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta's webhook for agents on WhatsApp, at /api/whatsapp/webhook (Admin → Agents → WhatsApp
 * shows the address to give Meta):
 *
 * - GET: Meta checks the address once, with the verify token typed in its dashboard
 *   (WHATSAPP_VERIFY_TOKEN); the number it sent comes back, and nothing else ever does.
 * - POST: what happened on the numbers (a customer's message, where a reply stands). Meta signs
 *   each delivery with the app's secret (X-Hub-Signature-256): one unsigned or wrongly signed is
 *   refused before it is read. It is kept, Meta gets its answer at once, and the messages are
 *   answered after that (WhatsAppReplies::afterResponse).
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $token = (string) config('services.whatsapp.verify_token', '');
        // PHP reads "hub.mode" as "hub_mode". Only plain text is read: anything else (a list sent
        // as hub_mode[]) is refused like a wrong token.
        $read = function (string $key) use ($request): string {
            $value = $request->query($key) ?? $request->query(str_replace('hub_', 'hub.', $key));

            return is_string($value) ? $value : '';
        };
        $mode = $read('hub_mode');
        $given = $read('hub_verify_token');
        $challenge = $read('hub_challenge');
        if ($token === '' || $mode !== 'subscribe' || ! hash_equals($token, $given) || preg_match('/^[A-Za-z0-9_-]{1,128}$/', $challenge) !== 1) {
            return response('', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, WhatsAppInbox $inbox): Response
    {
        $secret = (string) config('services.whatsapp.app_secret', '');
        $raw = (string) $request->getContent();
        $signature = strtolower(trim((string) $request->header('X-Hub-Signature-256', '')));
        if ($secret === '' || $raw === '' || ! hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $signature)) {
            return response('', 403);
        }
        // Before its tables are made (the migration is run by hand after a deploy): taken, and
        // nothing more happens.
        if (! WhatsAppAccess::ready()) {
            return response('', 200);
        }
        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response('', 200);
        }
        try {
            $threads = $inbox->receive($payload);
        } catch (\Throwable $e) {
            // Never the error's own words: they may hold the customer's message or number.
            WhatsAppLog::error('WhatsApp: a delivery from Meta could not be kept.', $e);

            // Meta delivers it again a little later; what was kept is kept once.
            return response('', 500);
        }
        WhatsAppReplies::afterResponse($threads);

        return response('', 200);
    }
}
