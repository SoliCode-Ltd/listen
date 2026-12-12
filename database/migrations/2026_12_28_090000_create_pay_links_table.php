<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A pay link Listen's own agent sends (App\Services\Billing\PayLinks): one plan, paid for
 * without an account, the account made once the payment succeeds.
 *
 * The code works without this table until it is here (PayLink::ready): no link is made and
 * the agent is not offered the tool, so the files can be uploaded before this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pay_links')) {
            return;
        }

        Schema::create('pay_links', function (Blueprint $table): void {
            $table->id();
            // The token is in the link's path; only its hash finds the row.
            $table->char('token_hash', 64)->unique();
            // The same token, encrypted (Crypt::encryptString): a reply sent again, or a WhatsApp
            // button sent again, gets the same address back. Never written anywhere in clear.
            $table->text('token_encrypted');
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->string('plan_slug', 60);
            $table->string('billing_cycle', 10);          // monthly | yearly
            $table->string('locale', 5)->default('ar');   // the link's language (ar | en)
            $table->string('channel', 16);                // chat | chat_link | whatsapp
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('agent_conversation_id')->nullable();
            $table->unsignedBigInteger('whatsapp_thread_id')->nullable();
            $table->char('visitor_hash', 64)->nullable(); // agent_conversations.visitor_hash
            $table->string('country', 2)->nullable();     // the conversation's, for the agent's quote
            $table->json('quoted')->nullable();           // what the agent was told: amount_formatted, currency, base_usd_cents, coupon, at
            // open | paying | paid | claimed | paid_unclaimed | expired | locked
            $table->string('status', 20)->default('open');
            // why: expired | declines | attempts | email_taken | create_failed | paid_after_cancel | mismatch | two_subscriptions
            $table->string('reason', 40)->nullable();
            $table->string('email', 255)->nullable();     // typed or from the wallet, set on Pay
            $table->string('name', 120)->nullable();      // the wallet's name, if any
            $table->char('session_hash', 64)->nullable(); // sha256 of the paying session's nonce
            $table->timestamp('bound_at')->nullable();    // when this session took the link (shown in the admin; the busy window uses touched_at)
            $table->string('stripe_customer_id', 80)->nullable();
            $table->string('stripe_subscription_id', 80)->nullable();
            $table->string('stripe_payment_method_id', 80)->nullable();
            $table->unsignedInteger('amount_cents')->nullable(); // base_usd_cents shown and charged
            $table->string('currency', 3)->nullable();           // charge currency (USD)
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('declines')->default(0);
            $table->unsignedSmallInteger('email_checks')->default(0);
            $table->unsignedTinyInteger('email_changes')->default(0);
            // ip, device, referral, visits, gclid(+at), chatgpt, user_agent: what the account needs, kept here
            // because the webhook or the sweep may make it later, with no visitor request.
            $table->text('capture')->nullable();          // cast encrypted:array
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('created_account')->default(false);
            // sha256 of users.password as finish() set it: the payer's one sign-in is refused once it changed.
            $table->char('password_check', 64)->nullable();
            $table->string('claimed_via', 10)->nullable(); // browser | webhook | sweep
            $table->timestamp('touched_at')->nullable();   // the paying browser's last pay/finish
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('signed_in_at')->nullable(); // the payer's one sign-in by the session nonce
            $table->timestamp('handed_over_at')->nullable();
            $table->unsignedSmallInteger('renewals')->default(0); // renewals Stripe charged while paid_unclaimed
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['status', 'touched_at']);
            $table->index('stripe_customer_id');
            $table->index('stripe_subscription_id');
            $table->index(['visitor_hash', 'plan_slug', 'billing_cycle']);
            $table->index('agent_conversation_id');
            $table->index('user_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pay_links');
    }
};
