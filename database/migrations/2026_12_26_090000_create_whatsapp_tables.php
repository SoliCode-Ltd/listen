<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agent answering on WhatsApp (App\Services\WhatsApp): the business's WhatsApp number, each
 * customer who writes to it, and every message both ways.
 *
 *   whatsapp_numbers   a business number connected to Listen (Meta's phone number id), the
 *                      agent that answers on it, and whether it answers now
 *   whatsapp_threads   one customer of one number: Meta's id for them (and their phone number
 *                      when Meta sends it), when they last wrote (replies are allowed for 24
 *                      hours after that), and whether the agent is paused for them
 *   whatsapp_messages  each message in and out, with Meta's message id (each is handled once)
 *                      and where it stands (waiting for an answer, answered, sent, delivered, read)
 *
 * Only new tables: nothing that exists changes. The code does nothing with WhatsApp until they
 * are here (App\Support\WhatsApp\WhatsAppAccess::ready), so it can be uploaded before this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_numbers')) {
            Schema::create('whatsapp_numbers', function (Blueprint $t): void {
                $t->id();
                // Whose number it is: only an admin's answers until members are let in (WhatsAppAccess).
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                // The agent that answers on it; none (deleted, or not chosen yet) answers nothing.
                $t->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
                // Meta's ids: the number's own (what messages arrive for and are sent from) and its account's.
                $t->string('phone_number_id', 40)->unique();
                $t->string('waba_id', 40)->nullable();
                $t->string('display_phone_number', 32)->nullable();
                $t->string('verified_name', 160)->nullable();
                // The number's own access token (encrypted); none: the site's (services.whatsapp.token).
                $t->text('token')->nullable();
                // on: the agent answers; off: messages are kept, nothing is sent.
                $t->string('status', 8)->default('off');
                // manual: entered by the admin; signup: connected by its owner through Meta's sign-up.
                $t->string('connected_via', 16)->default('manual');
                $t->json('settings')->nullable();
                $t->timestamp('last_message_at')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('whatsapp_threads')) {
            Schema::create('whatsapp_threads', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('whatsapp_number_id')->constrained()->cascadeOnDelete();
                // Meta's id for this customer (business-scoped user id, sent with every message) and
                // their phone number (not sent for a customer who uses a username): one at least.
                $t->string('bsuid', 160)->nullable();
                $t->string('wa_id', 32)->nullable();
                $t->string('name', 160)->nullable();
                $t->string('username', 80)->nullable();
                // When they last wrote: the agent may answer for 24 hours after it.
                $t->timestamp('last_in_at')->nullable();
                // The agent is paused for them until then (the owner answered, or asked for it).
                $t->timestamp('paused_until')->nullable();
                $t->string('paused_by', 16)->nullable();
                // The agent's conversation it is in now (AgentConversation, channel whatsapp).
                $t->unsignedBigInteger('agent_conversation_id')->nullable()->index();
                $t->timestamps();
                $t->unique(['whatsapp_number_id', 'bsuid']);
                $t->unique(['whatsapp_number_id', 'wa_id']);
                $t->index(['whatsapp_number_id', 'last_in_at']);
            });
        }

        if (! Schema::hasTable('whatsapp_messages')) {
            Schema::create('whatsapp_messages', function (Blueprint $t): void {
                $t->id();
                $t->foreignId('whatsapp_thread_id')->constrained()->cascadeOnDelete();
                // in: the customer wrote; out: sent to them.
                $t->string('direction', 3);
                // Meta's message id: a message delivered twice is kept once. Empty for one not sent.
                $t->string('wamid', 191)->nullable()->unique();
                // text, image, audio, interactive... as Meta names it.
                $t->string('type', 24)->default('text');
                $t->text('body')->nullable();
                // Who sent one going out: agent, owner (from Listen) or phone (the business's own phone).
                $t->string('sent_by', 8)->nullable();
                // in: pending, answering, answered, skipped, failed. out: queued, sent, delivered, read, failed.
                $t->string('status', 12);
                // Why it was skipped or failed (a word, or Meta's error code), never the message itself.
                $t->string('reason', 40)->nullable();
                $t->unsignedTinyInteger('attempts')->default(0);
                $t->timestamp('claimed_at')->nullable();
                // When Meta says it was written (in) or sent (out).
                $t->timestamp('sent_at')->nullable();
                $t->unsignedBigInteger('agent_conversation_id')->nullable();
                // An agent's reply: the conversation's own id for it (AgentChats::reply), so one
                // that never reaches the customer is not charged (AgentChats::unsent).
                $t->string('reply_key', 40)->nullable();
                $t->timestamps();
                $t->index(['whatsapp_thread_id', 'direction', 'status']);
                $t->index(['status', 'created_at']);
                // The agent's replies in the last hour or day, for the ceilings (WhatsAppReplies::blocked).
                $t->index(['direction', 'sent_by', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_threads');
        Schema::dropIfExists('whatsapp_numbers');
    }
};
