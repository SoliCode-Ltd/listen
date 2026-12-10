<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\WhatsApp\WhatsAppConnect;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\InApp\InApp;
use App\Support\WhatsApp\AgentWhatsApp;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * WhatsApp on its owner's agent page (agents/partials/whatsapp): connecting their own number
 * through Meta's sign-up, the number's switch, disconnecting it, and in Conversations writing to
 * a customer and letting the agent answer them again.
 *
 * Only for the agent's own owner, and only while WhatsAppAccess::shownTo() lets them in (admins,
 * and members once "Who can use it" says all members): anyone else gets "not found".
 */
class AgentWhatsAppController extends Controller
{
    public function __construct(private WhatsAppReplies $replies, private WhatsAppConnect $connector) {}

    /**
     * Meta's sign-up finished in the owner's browser: its code and the number it chose. The code
     * is exchanged for the business's own token, and everything the browser said is checked
     * with Meta before the number is kept (WhatsAppConnect).
     */
    public function connect(Request $request, Agent $agent): JsonResponse
    {
        $this->guard($request, $agent);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:2000'],
            // The number and account the sign-up's window named (sometimes the browser does not
            // hear them: then Meta's own list says which, when there is just one).
            'phone_number_id' => ['nullable', 'string', 'regex:/^\d{5,25}$/'],
            'waba_id' => ['nullable', 'string', 'regex:/^\d{5,25}$/'],
            // The business kept the WhatsApp Business app on its phone (Meta's "coexistence").
            'app_kept' => ['sometimes', 'boolean'],
        ]);
        $done = $this->connector->connect($request->user(), $agent, $data['code'], (string) ($data['phone_number_id'] ?? ''), (string) ($data['waba_id'] ?? ''), (bool) ($data['app_kept'] ?? false));
        if (! $done['ok']) {
            return response()->json(['message' => $done['message']], 422);
        }
        self::justConnected($request, $done['number'] ?? null);

        return response()->json(['ok' => true, 'message' => $done['message']]);
    }

    /** The number's switch: the agent answers on it, or not (it stays connected either way). */
    public function update(Request $request, Agent $agent, int $number): JsonResponse
    {
        $this->guard($request, $agent);
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        $row = $this->numberOf($agent, $number);
        if ($on && ! empty(((array) $row->settings)['needs_pin'])) {
            return response()->json(['message' => __('agents.whatsapp.pin.needed', ['number' => $row->labelInText()])], 422);
        }
        if ($on && $row->accessToken() === '') {
            return response()->json(['message' => __('agents.whatsapp.errors.reconnect')], 422);
        }
        $was = $row->isOn();
        $row->forceFill(['status' => $on ? WhatsAppNumber::ON : WhatsAppNumber::OFF])->save();
        if ($on && ! $was) {
            $this->connector->resubscribe($row);
        }
        $state = self::stateOf($row, $agent);

        // What the switch did, as it stands now: answering, or on but held back (the agent is not
        // live, no credits…: the row's reason says why).
        $said = ! $on ? 'turned_off' : ($state['state'] === 'answering' ? 'turned_on' : 'turned_on_held');

        return response()->json(['ok' => true, 'message' => AgentWhatsApp::say($said, $agent)] + $state);
    }

    /**
     * The number's own two-step verification PIN, when Meta asked for it to finish connecting:
     * the number is registered with it and the agent answers on it.
     */
    public function pin(Request $request, Agent $agent, int $number): JsonResponse
    {
        $this->guard($request, $agent);
        $pin = (string) $request->validate(['pin' => ['required', 'string', 'regex:/^\d{6}$/']])['pin'];
        $row = $this->numberOf($agent, $number);
        if (! empty(((array) $row->settings)['needs_pin'])) {
            $refused = $this->connector->registerWithPin($row, $pin);
            if ($refused !== null) {
                return response()->json(['message' => $refused], 422);
            }
            $row->refresh();
        }
        self::justConnected($request, $row);

        return response()->json(['ok' => true, 'message' => AgentWhatsApp::connectedLine($row, $agent)] + self::stateOf($row, $agent));
    }

    /**
     * The owner disconnects a number they connected: Meta stops sending its messages here, its
     * token is forgotten, and the agent's replies there that wait to go out never will (their
     * credits go back). Its chats stay, in Conversations. A number Listen's team added is
     * changed in the admin, not here.
     */
    public function disconnect(Request $request, Agent $agent, int $number): JsonResponse
    {
        $this->guard($request, $agent);
        $row = $this->numberOf($agent, $number);
        if (! $row->isSignup()) {
            return response()->json(['message' => __('agents.whatsapp.errors.added_by_team')], 422);
        }
        $this->connector->disconnect($row);

        return response()->json(['ok' => true, 'message' => __('agents.whatsapp.disconnected', ['number' => $row->labelInText()])]);
    }

    /**
     * The owner writes to a customer from Conversations: sent from their own number, kept in the
     * chat, and the agent stays quiet with that customer for a while (WhatsAppReplies::ownerReply).
     */
    public function write(Request $request, Agent $agent, int $thread): JsonResponse
    {
        $this->guard($request, $agent);
        $text = (string) $request->validate(['text' => ['required', 'string', 'max:4096']])['text'];
        $row = $this->threadOf($request, $agent, $thread);
        $sent = $this->replies->ownerReply($row, $text);
        if (! $sent['ok']) {
            $error = (string) ($sent['error'] ?? 'failed');

            return response()->json(['message' => __('agents.whatsapp.errors.'.(in_array($error, ['empty', 'long', 'window'], true) ? $error : 'not_sent'))], 422);
        }
        $row->refresh();

        return response()->json([
            'ok' => true,
            'text' => trim($text),
            'label' => __('agents.whatsapp.by.owner'),
            // When it was sent, as the chat's other messages say it (in the business's time zone).
            'at' => AgentWhatsApp::when(now(), $agent),
            'at_iso' => now()->toIso8601String(),
            'quiet' => $row->isPaused() ? AgentWhatsApp::say('quiet_until', $agent, ['time' => AgentWhatsApp::when($row->paused_until, $agent)]) : null,
            'message' => __('agents.whatsapp.sent'),
        ]);
    }

    /** The agent answers this customer again, from their next message. */
    public function resume(Request $request, Agent $agent, int $thread): JsonResponse
    {
        $this->guard($request, $agent);
        $this->replies->resume($this->threadOf($request, $agent, $thread));

        return response()->json(['ok' => true, 'message' => AgentWhatsApp::say('resumed', $agent)]);
    }

    /**
     * Connecting from the app: Meta's sign-up does not open inside an app, so the phone's browser
     * opens the connect page, signed in (AppShellController::openOnWeb). That page is outside
     * /agents, which the phone would hand straight back to the app.
     */
    public function openInBrowser(Request $request, Agent $agent): Response|RedirectResponse
    {
        $this->guard($request, $agent);
        $to = route('voice-agents.whatsapp.page', ['agent' => $agent], false);
        if (! InApp::fromApp($request)) {
            return redirect()->to($to);
        }

        return app(AppShellController::class)->openOnWeb($request, $to);
    }

    /** The connect page in a browser, for the app's members (and anyone who opens its link). */
    public function page(Request $request, Agent $agent): View|RedirectResponse
    {
        $this->guard($request, $agent);

        $whatsapp = ['page' => true] + (array) AgentWhatsApp::forPage($agent, collect(), $request->user());
        // Nothing to connect with yet (the sign-up is not set up) and nothing connected: not shown.
        abort_unless($whatsapp['section'] ?? false, 404);
        // "Connected: go back to the app", only just after a number was connected (and needs no PIN).
        $just = (int) $request->session()->get('wa_just_connected', 0);
        $whatsapp['just_connected'] = $just > 0 && $whatsapp['numbers']->contains(fn (WhatsAppNumber $n): bool => $n->id === $just && empty(((array) $n->settings)['needs_pin']));

        return view('agents.whatsapp-connect', ['agent' => $agent, 'whatsapp' => $whatsapp]);
    }

    /**
     * Where a number stands, for its row (AgentWhatsApp::row), with where the agent stands on
     * WhatsApp as a whole, for the card's pill.
     *
     * @return array<string, mixed>
     */
    private static function stateOf(WhatsAppNumber $number, Agent $agent): array
    {
        $overall = AgentWhatsApp::overall(AgentWhatsApp::numbers($agent), $agent);

        return AgentWhatsApp::row($number, $agent) + [
            'overall' => ['label' => AgentWhatsApp::say('state.'.$overall, $agent), 'pill' => AgentWhatsApp::pill($overall)],
        ];
    }

    /** The number connected (and needing no PIN), for the page the browser loads next. */
    private static function justConnected(Request $request, ?WhatsAppNumber $number): void
    {
        if ($number !== null && empty(((array) $number->settings)['needs_pin']) && $request->hasSession()) {
            $request->session()->flash('wa_just_connected', $number->id);
        }
    }

    private function guard(Request $request, Agent $agent): void
    {
        abort_unless((int) $agent->user_id === (int) $request->user()->id, 404);
        abort_unless(WhatsAppAccess::shownTo($request->user()), 404);
    }

    /** A number of this agent's, of its owner's, still connected. */
    private function numberOf(Agent $agent, int $id): WhatsAppNumber
    {
        $number = WhatsAppNumber::query()->whereKey($id)->where('agent_id', $agent->id)->where('user_id', $agent->user_id)->first();
        abort_if($number === null || $number->isDisconnected(), 404);

        return $number;
    }

    /**
     * A customer of the owner's own number, whose chats are with this agent (the number answers
     * for it, or the customer's chat is one of its conversations).
     */
    private function threadOf(Request $request, Agent $agent, int $id): WhatsAppThread
    {
        $thread = WhatsAppThread::query()->with(['number', 'conversation'])->find($id);
        $number = $thread?->number;
        abort_if($thread === null || $number === null || (int) $number->user_id !== (int) $request->user()->id, 404);
        abort_unless((int) $number->agent_id === (int) $agent->id || (int) $thread->conversation?->agent_id === (int) $agent->id, 404);
        abort_if($number->isDisconnected(), 404);

        return $thread;
    }
}
