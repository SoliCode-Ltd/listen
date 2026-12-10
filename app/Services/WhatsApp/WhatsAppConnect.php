<?php

namespace App\Services\WhatsApp;

use App\Models\Agent;
use App\Models\User;
use App\Models\WhatsAppNumber;
use App\Support\WhatsApp\AgentWhatsApp;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A member connects their own WhatsApp Business number to their agent, through Meta's sign-up
 * (Embedded Signup) on the agent's page: the browser hands over a one-time code and the number
 * the business chose, and everything here is done and checked with Meta from the server.
 *
 *  1. The code (it lives five minutes) becomes the business's own token.
 *  2. Meta says the token is this app's and covers the account the browser named.
 *  3. The number is in that account (its number and name as Meta knows them). When the browser
 *     did not hear which account or number was chosen, Meta's own list says it, but only when
 *     it holds just one: otherwise the business is asked to try again.
 *  4. A number another Listen account holds is refused.
 *  5. The account sends this app its messages (subscribed_apps).
 *  6. A number that left the WhatsApp Business app is registered for the Cloud API; one the
 *     business keeps on the app on its phone (Meta's "coexistence") never is, and its contacts and
 *     recent chats are synced once, as Meta asks within a day (nothing of them is kept here:
 *     WhatsAppInbox reads only messages and the business's own replies).
 *
 * Nothing here writes a token, a code or a PIN to the logs: only Meta's error codes.
 */
class WhatsAppConnect
{
    /** Each call to Meta waits at most this long (the code lives five minutes). */
    private const TIMEOUT = 15;

    /** Meta's answers when a number has a two-step verification PIN of its own. */
    private const WRONG_PIN = ['133005', '131031'];

    /**
     * @return array{ok: bool, message: string, number?: WhatsAppNumber}
     */
    public function connect(User $user, Agent $agent, string $code, string $phoneId, string $wabaId, bool $appKept): array
    {
        if (! WhatsAppAccess::signupReady()) {
            return self::fail('not_ready');
        }
        $token = $this->exchange($code);
        if ($token === null) {
            return self::fail('failed');
        }
        // The account and the number the business chose, as the browser said; or, when the
        // browser did not hear them, as Meta says (only when there is one of each to choose).
        $scope = $this->tokenScope($token);
        if ($scope === null) {
            return self::fail('not_found');
        }
        if ($wabaId === '') {
            if (count($scope) !== 1) {
                return self::fail($scope === [] ? 'not_found' : 'which');
            }
            $wabaId = $scope[0];
        } elseif ($scope !== [] && ! in_array($wabaId, $scope, true)) {
            return self::fail('not_found');
        }
        $listed = $this->numbersIn($token, $wabaId);
        if ($phoneId === '') {
            if (count($listed) !== 1) {
                return self::fail($listed === [] ? 'no_number' : 'which');
            }
            $phoneId = (string) array_key_first($listed);
        }
        $info = $listed[$phoneId] ?? null;
        if ($info === null) {
            return self::fail('not_found');
        }
        $held = WhatsAppNumber::query()->where('phone_number_id', $phoneId)->first();
        if ($held !== null && (int) $held->user_id !== (int) $user->id) {
            Log::notice('WhatsApp: a member tried to connect a number another account holds.', ['user' => $user->id, 'number' => $held->id]);

            // Still connected there, or left there by its owner (Listen's team can free it).
            return self::fail($held->isDisconnected() ? 'taken_before' : 'taken');
        }
        // Whether the business keeps the WhatsApp Business app: Meta's word when it gives it, the
        // sign-up's otherwise. Registering a number that stays on the app is never tried.
        $onApp = $this->onBusinessApp($token, $phoneId) ?? $appKept;
        if (! $this->call($token, 'post', $wabaId.'/subscribed_apps')['ok']) {
            return self::fail('failed');
        }

        $settings = (array) ($held?->settings ?? []);
        unset($settings['disconnected_at'], $settings['left_agent_id'], $settings['needs_pin']);
        $settings['app_kept'] = $onApp;
        $status = WhatsAppNumber::ON;
        if (! $onApp) {
            $pin = self::pinOf($held) ?? (string) random_int(100000, 999999);
            $registered = $this->register($token, $phoneId, $pin);
            if ($registered === 'pin') {
                // The number has a PIN of its own: kept, off, until the business gives it.
                $settings['needs_pin'] = true;
                $status = WhatsAppNumber::OFF;
            } elseif ($registered !== 'ok') {
                // Not connected after all: Meta stops sending the account's messages here again,
                // unless another number of that account is connected here.
                if (! self::sharesAccount($wabaId, $phoneId)) {
                    $this->call($token, 'delete', $wabaId.'/subscribed_apps');
                }

                return self::fail('failed');
            } else {
                $settings['pin'] = Crypt::encryptString($pin);
            }
        }

        $number = DB::transaction(function () use ($held, $user, $agent, $phoneId, $wabaId, $info, $token, $status, $settings): WhatsAppNumber {
            $number = $held !== null ? WhatsAppNumber::query()->lockForUpdate()->find($held->id) : null;
            $number ??= new WhatsAppNumber(['phone_number_id' => $phoneId, 'user_id' => $user->id]);
            $number->forceFill([
                'user_id' => $user->id,
                'agent_id' => $agent->id,
                'waba_id' => $wabaId,
                'display_phone_number' => $info['display_phone_number'] !== '' ? $info['display_phone_number'] : $number->display_phone_number,
                'verified_name' => $info['verified_name'] !== '' ? $info['verified_name'] : $number->verified_name,
                'token' => $token,
                'status' => $status,
                'connected_via' => WhatsAppNumber::SIGNUP,
                'settings' => $settings,
            ])->save();

            return $number;
        });

        if ($onApp && empty($settings['synced_at'])) {
            $this->sync($number, $token);
        }
        Log::info('WhatsApp: a member connected a number.', ['user' => $user->id, 'agent' => $agent->id, 'number' => $number->id, 'app_kept' => $onApp, 'needs_pin' => ! empty($settings['needs_pin'])]);

        return ['ok' => true, 'number' => $number, 'message' => ! empty($settings['needs_pin'])
            ? (string) __('agents.whatsapp.pin.needed', ['number' => $number->labelInText()])
            : AgentWhatsApp::connectedLine($number, $agent)];
    }

    /**
     * The business gives its number's two-step verification PIN, and the number is registered
     * with it. Returns null when it worked, or what to tell them.
     */
    public function registerWithPin(WhatsAppNumber $number, string $pin): ?string
    {
        $token = $number->accessToken();
        if ($token === '') {
            return (string) __('agents.whatsapp.errors.reconnect');
        }
        $registered = $this->register($token, (string) $number->phone_number_id, $pin);
        if ($registered === 'pin') {
            return (string) __('agents.whatsapp.pin.wrong');
        }
        if ($registered !== 'ok') {
            return (string) __('agents.whatsapp.errors.failed');
        }
        $settings = (array) $number->settings;
        unset($settings['needs_pin']);
        $settings['pin'] = Crypt::encryptString($pin);
        $number->forceFill(['settings' => $settings, 'status' => WhatsAppNumber::ON])->save();
        $this->resubscribe($number);

        return null;
    }

    /**
     * Meta sends this number's account's messages here (again): asked each time a number its
     * owner connected starts answering, in case another number of the account stopped them.
     * Meta's answer changes nothing here: the number answers as soon as messages come.
     */
    public function resubscribe(WhatsAppNumber $number): void
    {
        $token = $number->accessToken();
        if ($number->isSignup() && $token !== '' && (string) $number->waba_id !== '') {
            $this->call($token, 'post', $number->waba_id.'/subscribed_apps');
        }
    }

    /**
     * Whether another number of this WhatsApp account is connected here (switched on or off, by
     * a member or by Listen's team): Meta keeps sending the account's messages while one is.
     */
    public static function sharesAccount(string $wabaId, string $exceptPhoneId): bool
    {
        if ($wabaId === '') {
            return false;
        }

        return WhatsAppNumber::query()->where('waba_id', $wabaId)->where('phone_number_id', '!=', $exceptPhoneId)->get()
            ->contains(fn (WhatsAppNumber $other): bool => ! $other->isDisconnected());
    }

    /**
     * The member disconnects a number from their agent: the agent's replies there that wait to go
     * out never will (their credits go back), and the number and its chats stay, for
     * Conversations and for connecting it again. For a number they connected themselves, Meta
     * also stops sending its messages here (unless another of their numbers in the same account
     * is still connected) and its token is forgotten. A number Listen's team added only leaves
     * the agent: it is sent with the site's own token, so nothing is asked of Meta with it (that
     * would stop the messages of Listen's own WhatsApp account), and whatever token it has stays,
     * for the team to give it an agent again in the admin (WhatsAppNumber::booted).
     */
    public function disconnect(WhatsAppNumber $number): void
    {
        $own = $number->isSignup();
        $token = $number->accessToken();
        if ($own && $token !== '' && ! self::sharesAccount((string) $number->waba_id, (string) $number->phone_number_id)) {
            $this->call($token, 'delete', $number->waba_id.'/subscribed_apps');
        }
        $settings = (array) $number->settings;
        // Synced again when it is connected again (Meta asks for it within a day of each connecting).
        unset($settings['needs_pin'], $settings['synced_at']);
        $settings['disconnected_at'] = now()->toIso8601String();
        // Its chats stay in this agent's Conversations (AgentWhatsApp::chats).
        $settings['left_agent_id'] = $number->agent_id;
        $number->forceFill(['status' => WhatsAppNumber::OFF, 'agent_id' => null, 'settings' => $settings] + ($own ? ['token' => null] : []))->save();
        app(WhatsAppReplies::class)->numberGone($number);
        Log::info('WhatsApp: a member disconnected a number.', ['user' => $number->user_id, 'number' => $number->id, 'via' => $number->connected_via]);
    }

    /** The one-time code from the sign-up, for the business's own token. */
    private function exchange(string $code): ?string
    {
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(self::TIMEOUT)->get($this->url('oauth/access_token'), [
                'client_id' => trim((string) config('services.whatsapp.app_id')),
                'client_secret' => (string) config('services.whatsapp.app_secret'),
                'code' => $code,
            ]);
        } catch (ConnectionException) {
            Log::warning('WhatsApp: Meta could not be reached to finish a sign-up.');

            return null;
        }
        $token = trim((string) $response->json('access_token', ''));
        if (! $response->successful() || $token === '') {
            Log::warning('WhatsApp: Meta refused a sign-up code.', ['status' => $response->status(), 'error' => self::errorOf($response)]);

            return null;
        }

        return $token;
    }

    /**
     * The WhatsApp accounts the token covers, as Meta lists them ([] when Meta does not list
     * them), or null when the token is not this app's or not valid.
     *
     * @return list<string>|null
     */
    private function tokenScope(string $token): ?array
    {
        $app = trim((string) config('services.whatsapp.app_id'));
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(self::TIMEOUT)->get($this->url('debug_token'), [
                'input_token' => $token,
                'access_token' => $app.'|'.config('services.whatsapp.app_secret'),
            ]);
        } catch (ConnectionException) {
            return null;
        }
        $data = (array) $response->json('data', []);
        if (! $response->successful() || empty($data['is_valid']) || (string) ($data['app_id'] ?? '') !== $app) {
            Log::warning('WhatsApp: a sign-up token was not this app\'s, or not valid.', ['status' => $response->status(), 'error' => self::errorOf($response)]);

            return null;
        }
        foreach ((array) ($data['granular_scopes'] ?? []) as $scope) {
            if (is_array($scope) && ($scope['scope'] ?? '') === 'whatsapp_business_management' && is_array($scope['target_ids'] ?? null)) {
                return array_values(array_unique(array_filter(array_map('strval', $scope['target_ids']), fn (string $id): bool => preg_match('/^\d{5,25}$/', $id) === 1)));
            }
        }

        return [];
    }

    /**
     * The account's numbers as Meta lists them, by their id.
     *
     * @return array<string, array{display_phone_number: string, verified_name: string}>
     */
    private function numbersIn(string $token, string $wabaId): array
    {
        $answer = $this->call($token, 'get', $wabaId.'/phone_numbers', ['fields' => 'id,display_phone_number,verified_name', 'limit' => 100]);
        $numbers = [];
        foreach ((array) ($answer['json']['data'] ?? []) as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : '';
            if (preg_match('/^\d{5,25}$/', $id) === 1) {
                $numbers[$id] = [
                    'display_phone_number' => mb_substr(trim((string) ($row['display_phone_number'] ?? '')), 0, 40),
                    'verified_name' => mb_substr(trim(strip_tags((string) ($row['verified_name'] ?? ''))), 0, 120),
                ];
            }
        }

        return $numbers;
    }

    /** Whether the number stays on the WhatsApp Business app, as Meta says; null when it did not say. */
    private function onBusinessApp(string $token, string $phoneId): ?bool
    {
        $answer = $this->call($token, 'get', $phoneId, ['fields' => 'is_on_biz_app,platform_type']);
        $value = $answer['json']['is_on_biz_app'] ?? null;

        return $answer['ok'] && is_bool($value) ? $value : null;
    }

    /** "ok", "pin" (the number has a PIN of its own, or it was wrong), or "failed". */
    private function register(string $token, string $phoneId, string $pin): string
    {
        $answer = $this->call($token, 'post', $phoneId.'/register', ['messaging_product' => 'whatsapp', 'pin' => $pin]);
        if ($answer['ok']) {
            return 'ok';
        }

        return in_array($answer['error'], self::WRONG_PIN, true) ? 'pin' : 'failed';
    }

    /**
     * A number kept on the WhatsApp Business app: its contacts, then its recent chats, synced
     * once, as Meta asks within a day of connecting it. Their webhooks are not kept here.
     */
    private function sync(WhatsAppNumber $number, string $token): void
    {
        $done = true;
        foreach (['smb_app_state_sync', 'history'] as $type) {
            $done = $this->call($token, 'post', $number->phone_number_id.'/smb_app_data', ['messaging_product' => 'whatsapp', 'sync_type' => $type])['ok'] && $done;
        }
        if ($done) {
            $settings = (array) $number->settings;
            $settings['synced_at'] = now()->toIso8601String();
            $number->forceFill(['settings' => $settings])->save();
        }
    }

    /**
     * One call to Meta with the business's token.
     *
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, json: array<string, mixed>, error: string}
     */
    private function call(string $token, string $method, string $path, array $data = []): array
    {
        try {
            $response = $this->client($token)->{$method}($this->url($path), $data);
        } catch (ConnectionException) {
            Log::warning('WhatsApp: Meta could not be reached while connecting a number.', ['call' => self::named($path)]);

            return ['ok' => false, 'json' => [], 'error' => 'unreachable'];
        }
        if (! $response->successful()) {
            Log::warning('WhatsApp: Meta refused a call while connecting a number.', ['call' => self::named($path), 'status' => $response->status(), 'error' => self::errorOf($response)]);

            return ['ok' => false, 'json' => (array) $response->json(), 'error' => self::errorOf($response)];
        }

        return ['ok' => true, 'json' => (array) $response->json(), 'error' => ''];
    }

    /** What a call was, for the logs, without its ids ("phone_numbers", "register"). */
    private static function named(string $path): string
    {
        $last = basename($path);

        return preg_match('/^\d+$/', $last) === 1 ? 'number' : $last;
    }

    /** The PIN this number was registered with before, if it was here. */
    private static function pinOf(?WhatsAppNumber $number): ?string
    {
        $sealed = (string) (((array) ($number?->settings ?? []))['pin'] ?? '');
        if ($sealed === '') {
            return null;
        }
        try {
            $pin = Crypt::decryptString($sealed);
        } catch (\Throwable) {
            return null;
        }

        return preg_match('/^\d{6}$/', $pin) === 1 ? $pin : null;
    }

    /** @return array{ok: false, message: string} */
    private static function fail(string $why): array
    {
        return ['ok' => false, 'message' => (string) __('agents.whatsapp.errors.'.$why)];
    }

    private static function errorOf(Response $response): string
    {
        $code = $response->json('error.code');

        return is_numeric($code) ? (string) (int) $code : 'http_'.$response->status();
    }

    private function client(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->asJson()->connectTimeout(5)->timeout(self::TIMEOUT);
    }

    private function url(string $path): string
    {
        $base = rtrim((string) config('services.whatsapp.graph_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('services.whatsapp.graph_version', 'v27.0'), '/');

        return $base.'/'.$version.'/'.ltrim($path, '/');
    }
}
