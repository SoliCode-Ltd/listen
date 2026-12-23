<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Support\Agents\CardNumbers;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * What Meta's webhook sends, kept (App\Http\Controllers\WhatsAppWebhookController):
 *
 * - a customer's message: their thread (found by Meta's id for them, or their phone number) and
 *   the message, kept once however often Meta delivers it, waiting for the agent's answer;
 * - where a message sent to them stands (sent, delivered, read, failed);
 * - a message the business sent from its own WhatsApp app (an echo): kept, and the agent stays
 *   quiet for that customer for a while, since the business is answering them itself.
 *
 * Messages for a number Listen does not know are ignored. Returns the threads that have a new
 * message to answer.
 */
class WhatsAppInbox
{
    /** Characters of a message that are kept (WhatsApp's own limit). */
    private const MAX_CHARS = 4096;

    /** Statuses in the order they come: one never goes back (read, then a late "delivered"). */
    private const STEPS = [WhatsAppMessage::SENT => 1, WhatsAppMessage::DELIVERED => 2, WhatsAppMessage::READ => 3];

    /** @var array<string, ?WhatsAppNumber> */
    private array $numbers = [];

    /**
     * Every message in a delivery is kept, however many it holds: one Meta signed is Meta's, which
     * batches up to 1,000 updates in one, and never sends again one it was told it was taken.
     *
     * @param  array<string, mixed>  $payload
     * @return list<int> ids of the threads with a new message waiting for an answer
     */
    public function receive(array $payload): array
    {
        if (($payload['object'] ?? null) !== 'whatsapp_business_account' || ! is_array($payload['entry'] ?? null)) {
            return [];
        }
        $threads = [];
        foreach ($payload['entry'] as $entry) {
            foreach ((array) (is_array($entry) ? ($entry['changes'] ?? []) : []) as $change) {
                if (! is_array($change) || ! is_array($change['value'] ?? null)) {
                    continue;
                }
                $value = $change['value'];
                $number = $this->number((string) data_get($value, 'metadata.phone_number_id', ''));
                if ($number === null) {
                    continue;
                }
                $field = (string) ($change['field'] ?? '');
                // A number its owner disconnected keeps nothing new (Meta may still send for a
                // while, or for another number in the same account); what became of the replies
                // sent before still counts (a reply that failed gives its credits back).
                $gone = $number->isDisconnected();
                if ($field === 'messages') {
                    foreach ($gone ? [] : (array) ($value['messages'] ?? []) as $message) {
                        if (is_array($message) && ($id = $this->message($number, $value, $message)) !== null) {
                            $threads[$id] = $id;
                        }
                    }
                    foreach ((array) ($value['statuses'] ?? []) as $status) {
                        if (is_array($status)) {
                            $this->status($status);
                        }
                    }
                } elseif ($field === 'smb_message_echoes' && ! $gone) {
                    foreach ((array) ($value['message_echoes'] ?? []) as $echo) {
                        if (is_array($echo)) {
                            $this->echo($number, $value, $echo);
                        }
                    }
                }
            }
        }

        return array_values($threads);
    }

    /**
     * A customer's message, kept once. Returns its thread's id when it waits for an answer.
     *
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $message
     */
    private function message(WhatsAppNumber $number, array $value, array $message): ?int
    {
        $wamid = trim((string) ($message['id'] ?? ''));
        if ($wamid === '') {
            return null;
        }
        $type = self::word((string) ($message['type'] ?? 'unknown'));
        $phone = self::digits((string) ($message['from'] ?? ''));
        $bsuid = self::bsuid((string) ($message['from_user_id'] ?? ''));
        $contact = self::contactFor((array) ($value['contacts'] ?? []), $phone, $bsuid);
        $bsuid ??= self::bsuid((string) ($contact['user_id'] ?? ''));
        $phone ??= self::digits((string) ($contact['wa_id'] ?? ''));

        // A customer who changed their number gets a new id from Meta: their thread follows it.
        if ($type === 'system') {
            $this->renamed($number, $message, $phone, $bsuid);

            return null;
        }

        $thread = $this->thread($number, $bsuid, $phone, $contact);
        if ($thread === null) {
            return null;
        }
        $at = self::time($message['timestamp'] ?? null);
        $late = $at->lt(now()->subHours(WhatsAppThread::WINDOW_HOURS));
        $answered = ! in_array($type, WhatsAppMessage::NOT_ANSWERED, true) && ! $late;

        try {
            $kept = WhatsAppMessage::query()->create([
                'whatsapp_thread_id' => $thread->id,
                'direction' => WhatsAppMessage::IN,
                'wamid' => mb_substr($wamid, 0, 191),
                'type' => $type,
                'body' => self::body($type, $message),
                'status' => $answered ? WhatsAppMessage::PENDING : WhatsAppMessage::SKIPPED,
                'reason' => $answered ? null : ($late ? 'late' : $type),
                'sent_at' => $at,
            ] + ($answered && WhatsAppMessage::keepsMedia() && ($media = self::media($type, $message)) !== null ? ['media' => $media] : []));
        } catch (UniqueConstraintViolationException) {
            // Delivered again by Meta: kept already, answered (or being answered) already.
            return null;
        }

        // The 24-hour window runs from their latest message, whatever its kind: never moved back by
        // an older one Meta delivers late, also while another of theirs is kept at the same moment.
        WhatsAppThread::query()->whereKey($thread->id)
            ->where(fn ($q) => $q->whereNull('last_in_at')->orWhere('last_in_at', '<', $at))
            ->update(['last_in_at' => $at]);
        $number->forceFill(['last_message_at' => now()])->saveQuietly();

        return $kept->status === WhatsAppMessage::PENDING ? $thread->id : null;
    }

    /**
     * Where a message sent to a customer stands. A status only moves forward; a failure is kept
     * with Meta's error code (never its words, which may quote the message), unless the message
     * had already reached the customer.
     *
     * @param  array<string, mixed>  $status
     */
    private function status(array $status): void
    {
        $wamid = trim((string) ($status['id'] ?? ''));
        $state = (string) ($status['status'] ?? '');
        if ($wamid === '' || ($state !== WhatsAppMessage::FAILED && ! isset(self::STEPS[$state]))) {
            return;
        }
        $sent = WhatsAppMessage::query()->where('wamid', mb_substr($wamid, 0, 191))->where('direction', WhatsAppMessage::OUT)->first();
        if ($sent === null) {
            return;
        }
        if ($state === WhatsAppMessage::FAILED) {
            $code = data_get($status, 'errors.0.code');
            // One that reached the customer (delivered, read) stays so: a failure after it changes nothing.
            $failed = WhatsAppMessage::query()->whereKey($sent->id)
                ->whereNotIn('status', [WhatsAppMessage::DELIVERED, WhatsAppMessage::READ, WhatsAppMessage::FAILED])
                ->update(['status' => WhatsAppMessage::FAILED, 'reason' => is_numeric($code) ? (string) (int) $code : 'failed']);
            if ($failed === 1) {
                $sent->refresh();
                // A "Pay now" button the customer's WhatsApp could not take: the same reply goes out
                // once as text after Meta has its answer, and is not charged only if that fails too.
                if (WhatsAppReplies::buttonMayGoAsText($sent, (string) $sent->reason)) {
                    WhatsAppReplies::buttonAsTextAfterResponse((int) $sent->id);

                    return;
                }
                // Meta took it and could not deliver it: an agent's reply that never arrived is not charged.
                app(WhatsAppReplies::class)->notCharged($sent);
            }

            return;
        }
        // Only forward, also when two statuses are handled at once (read, then delivered).
        $before = array_keys(array_filter(self::STEPS, fn (int $step): bool => $step < self::STEPS[$state]));
        if ($before !== []) {
            WhatsAppMessage::query()->whereKey($sent->id)->whereIn('status', $before)->update(['status' => $state]);
        }
    }

    /**
     * A message the business sent from its own WhatsApp app: kept in the thread and in the agent's
     * open conversation, and the agent stays quiet for that customer for WhatsAppAccess::pauseHours().
     *
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $echo
     */
    private function echo(WhatsAppNumber $number, array $value, array $echo): void
    {
        $wamid = trim((string) ($echo['id'] ?? ''));
        $phone = self::digits((string) ($echo['to'] ?? ''));
        $bsuid = self::bsuid((string) ($echo['to_user_id'] ?? ''));
        if ($wamid === '' || ($phone === null && $bsuid === null)) {
            return;
        }
        $thread = $this->thread($number, $bsuid, $phone, self::contactFor((array) ($value['contacts'] ?? []), $phone, $bsuid));
        if ($thread === null) {
            return;
        }
        $type = self::word((string) ($echo['type'] ?? 'text'));
        try {
            $kept = WhatsAppMessage::query()->create([
                'whatsapp_thread_id' => $thread->id,
                'direction' => WhatsAppMessage::OUT,
                'wamid' => mb_substr($wamid, 0, 191),
                'type' => $type,
                'body' => self::body($type, $echo),
                'sent_by' => 'phone',
                'status' => WhatsAppMessage::SENT,
                'sent_at' => self::time($echo['timestamp'] ?? null),
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $replies = app(WhatsAppReplies::class);
        $replies->pause($thread, WhatsAppReplies::PHONE);
        // The agent reads it when it answers again in this conversation.
        $replies->businessWrote($thread, $kept);
    }

    /**
     * The customer's thread on this number: found by Meta's id for them, then by their phone
     * number, and made the first time they write. What Meta newly tells about them is added.
     *
     * @param  array<string, mixed>  $contact
     */
    private function thread(WhatsAppNumber $number, ?string $bsuid, ?string $phone, array $contact): ?WhatsAppThread
    {
        if ($bsuid === null && $phone === null) {
            return null;
        }
        $find = fn (): ?WhatsAppThread => ($bsuid !== null ? WhatsAppThread::query()->where('whatsapp_number_id', $number->id)->where('bsuid', $bsuid)->first() : null)
            ?? ($phone !== null ? WhatsAppThread::query()->where('whatsapp_number_id', $number->id)->where('wa_id', $phone)->first() : null);

        $name = self::text((string) data_get($contact, 'profile.name', ''), 160);
        $username = self::text((string) data_get($contact, 'profile.username', ''), 80);
        $thread = $find();
        if ($thread === null) {
            try {
                return WhatsAppThread::query()->create([
                    'whatsapp_number_id' => $number->id,
                    'bsuid' => $bsuid,
                    'wa_id' => $phone,
                    'name' => $name,
                    'username' => $username,
                ]);
            } catch (UniqueConstraintViolationException) {
                // The same new customer's two messages, kept at the same moment by two requests.
                $thread = $find();
                if ($thread === null) {
                    return null;
                }
            }
        }
        $fill = array_filter([
            'bsuid' => $thread->bsuid === null ? $bsuid : null,
            'wa_id' => $thread->wa_id === null ? $phone : null,
            'name' => $name,
            'username' => $username,
        ], fn ($v): bool => $v !== null && $v !== '');
        if ($fill !== []) {
            try {
                $thread->forceFill($fill)->save();
            } catch (UniqueConstraintViolationException) {
                // Another thread already has that id or number (two threads for one customer,
                // before Meta sent both ids): this one keeps what it had.
                $thread->refresh();
            }
        }

        return $thread;
    }

    /**
     * A system message: the customer changed their number. Meta sends user_changed_number with
     * the new number (system.wa_id), or user_changed_user_id when it may not share it, and in both
     * a new id for them (system.user_id). It names them by
     * the id they had before (system.previous_user_id) and, when it may share it, the number they
     * left (from). Their thread takes what the notice gives and keeps nothing older: a reply never
     * goes to the number they left, which may be someone else's later. The conversation goes on.
     *
     * @param  array<string, mixed>  $message
     */
    private function renamed(WhatsAppNumber $number, array $message, ?string $phone, ?string $bsuid): void
    {
        if (! in_array((string) data_get($message, 'system.type', ''), ['user_changed_number', 'user_changed_user_id'], true)) {
            return;
        }
        $newBsuid = self::bsuid((string) data_get($message, 'system.user_id', ''));
        $newPhone = self::digits((string) data_get($message, 'system.wa_id', ''));
        if ($newBsuid === null && $newPhone === null) {
            return;
        }
        $oldBsuid = self::bsuid((string) data_get($message, 'system.previous_user_id', '')) ?? $bsuid;
        $thread = ($oldBsuid !== null ? WhatsAppThread::query()->where('whatsapp_number_id', $number->id)->where('bsuid', $oldBsuid)->first() : null)
            ?? ($phone !== null ? WhatsAppThread::query()->where('whatsapp_number_id', $number->id)->where('wa_id', $phone)->first() : null);
        if ($thread === null) {
            return;
        }
        $left = $thread->wa_id;
        try {
            $thread->forceFill(['bsuid' => $newBsuid, 'wa_id' => $newPhone])->save();
        } catch (UniqueConstraintViolationException) {
            // They wrote from the new number or id before Meta's notice came, which made another
            // thread: that one goes on, and this one lets go of the number they left.
            if ($left !== null && $left !== $newPhone) {
                WhatsAppThread::query()->whereKey($thread->id)->update(['wa_id' => null]);
            }
            Log::info('WhatsApp: a customer\'s new id is already another thread\'s.', ['thread' => $thread->id]);
        }
    }

    /**
     * The words kept for a message: a text's own, a button's label, a picture's caption, a
     * place's name. What it is (a photo, a voice message) is its type.
     *
     * @param  array<string, mixed>  $message
     */
    private static function body(string $type, array $message): ?string
    {
        $words = match ($type) {
            'text' => (string) data_get($message, 'text.body', ''),
            'button' => (string) data_get($message, 'button.text', ''),
            'interactive' => trim((string) (data_get($message, 'interactive.button_reply.title') ?? data_get($message, 'interactive.list_reply.title') ?? '')
                .(($d = trim((string) data_get($message, 'interactive.list_reply.description', ''))) !== '' ? ' - '.$d : '')),
            'image', 'video', 'document' => (string) data_get($message, $type.'.caption', ''),
            'location' => trim(implode(', ', array_filter([(string) data_get($message, 'location.name', ''), (string) data_get($message, 'location.address', '')]))),
            'reaction' => (string) data_get($message, 'reaction.emoji', ''),
            default => '',
        };
        $words = self::text($words, self::MAX_CHARS);

        return $words === null ? null : CardNumbers::mask($words);
    }

    /**
     * A photo's or voice message's file, as Meta names it in the message: its id (to fetch it
     * when the agent answers: WhatsAppMedia), its kind and fingerprint, and whether a voice
     * message was recorded in WhatsApp. Null for any other message. The file stays on WhatsApp.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    private static function media(string $type, array $message): ?array
    {
        if (! in_array($type, WhatsAppMedia::READ, true)) {
            return null;
        }
        $id = trim((string) data_get($message, $type.'.id', ''));
        if (preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $id) !== 1) {
            return null;
        }
        $mime = strtolower(trim(explode(';', (string) data_get($message, $type.'.mime_type', ''))[0]));

        return array_filter([
            'id' => $id,
            'mime' => preg_match('#^[a-z]+/[a-z0-9.+-]{1,60}$#', $mime) === 1 ? $mime : null,
            'sha256' => self::text((string) data_get($message, $type.'.sha256', ''), 100),
            'voice' => $type === 'audio' ? (bool) data_get($message, 'audio.voice', false) : null,
        ], fn ($value): bool => $value !== null);
    }

    /**
     * The contact Meta sent with a message (their name and ids): the one for this sender, or the
     * only one.
     *
     * @param  array<int, mixed>  $contacts
     * @return array<string, mixed>
     */
    private static function contactFor(array $contacts, ?string $phone, ?string $bsuid): array
    {
        $contacts = array_values(array_filter($contacts, 'is_array'));
        foreach ($contacts as $contact) {
            if (($bsuid !== null && ($contact['user_id'] ?? null) === $bsuid) || ($phone !== null && self::digits((string) ($contact['wa_id'] ?? '')) === $phone)) {
                return $contact;
            }
        }

        return count($contacts) === 1 ? $contacts[0] : [];
    }

    private function number(string $phoneNumberId): ?WhatsAppNumber
    {
        if ($phoneNumberId === '' || ! WhatsAppAccess::ready()) {
            return null;
        }

        return $this->numbers[$phoneNumberId] ??= WhatsAppNumber::query()->where('phone_number_id', $phoneNumberId)->first();
    }

    /** A phone number as Meta writes it (digits only, with the country code), or null. */
    private static function digits(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return strlen($digits) >= 6 && strlen($digits) <= 20 ? $digits : null;
    }

    /** Meta's business-scoped user id ("US.13491208655302741918", "US.ENT.…"), or null. */
    private static function bsuid(string $id): ?string
    {
        $id = trim($id);

        return preg_match('/^[A-Z]{2}\.(?:ENT\.)?[A-Za-z0-9]{1,128}$/', $id) === 1 ? $id : null;
    }

    /** A short word Meta uses (a type), safe to keep. */
    private static function word(string $word): string
    {
        $word = strtolower(preg_replace('/[^a-z_]/i', '', $word) ?? '');

        return $word !== '' ? mb_substr($word, 0, 24) : 'unknown';
    }

    /** Text as it is kept: no control characters, trimmed, within a length; null when empty. */
    private static function text(string $text, int $limit): ?string
    {
        $text = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u', '', $text) ?? '';
        $text = trim(mb_substr($text, 0, $limit));

        return $text === '' ? null : $text;
    }

    /** Meta's timestamp (seconds), or now when it sent none or one in the future. */
    private static function time(mixed $timestamp): Carbon
    {
        if (! is_numeric($timestamp)) {
            return now();
        }
        $at = Carbon::createFromTimestamp((int) $timestamp, (string) config('app.timezone', 'UTC'));

        return $at->isFuture() ? now() : $at;
    }
}
