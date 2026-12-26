<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One line for each sign-in, account and reminder email that left the site, for the figures at the
 * top of Emails → Mailbox (App\Support\Mail\EmailsSent): what kind it was, which service took it
 * and when. Never the address, the subject or the words. Newsletters are not written here: each
 * of their emails already has its own row in newsletter_deliveries.
 *
 * Until this has run every email is sent as before, and the page says these are not counted yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('emails_sent')) {
            return;
        }

        Schema::create('emails_sent', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            // "mailbox" or "amazon", as newsletter_deliveries.via.
            $table->string('via', 10);
            $table->timestamp('sent_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emails_sent');
    }
};
