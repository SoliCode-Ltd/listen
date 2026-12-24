<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the site keeps from Amazon's returned-email notices (App\Support\Mail\AmazonNotices), and
 * which service each newsletter email leaves through:
 *
 * - never_email_entries: the addresses the site stopped writing to by itself, because an email to
 *   them came back for good or its reader reported it as spam (App\Support\Mail\AutomaticNeverEmail).
 *   The owner's own Never email list stays where it is, in the settings.
 * - email_notices: one line for each notice taken, so the same notice is never counted twice and
 *   the Mailbox page can count the last seven days. No address and no text of a notice is kept here.
 * - newsletter_deliveries.via: "mailbox" (every row so far) or "amazon", so each service's own
 *   limits count only its own emails (App\Services\Newsletter\AmazonShare). And .returned, with
 *   .returned_at: set when an email sent through Amazon came back for good ("bounce") or was
 *   reported as spam ("complaint"), and when the site learned of it, which is what the stop
 *   rule counts.
 *
 * - an index on newsletter_deliveries for "has this address already been sent this newsletter?",
 *   asked for every member each time a batch is lined up (App\Services\Newsletter\NewsletterAudience).
 *   Without it that question reads the newsletter's whole send log for each member: unnoticed at
 *   500 a day, minutes at several thousand.
 *
 * Until this has run the site behaves as before: nothing is read from Amazon, nothing is added,
 * and every newsletter email leaves through the mailbox. Each step is skipped when it is already
 * done, so a run that stopped half way can simply be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('never_email_entries')) {
            Schema::create('never_email_entries', function (Blueprint $table): void {
                $table->id();
                // Lower case, one line for each address.
                $table->string('email')->unique();
                // "bounce" (came back for good) or "complaint" (reported as spam).
                $table->string('kind', 20);
                $table->string('detail', 120)->nullable();
                $table->unsignedInteger('times')->default(1);
                $table->timestamp('noticed_at')->nullable()->index();
                // Set when the owner lets the address be emailed again; cleared if it comes back once more.
                $table->timestamp('allowed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('email_notices')) {
            Schema::create('email_notices', function (Blueprint $table): void {
                $table->id();
                // Amazon's own id for the notice: the same notice delivered twice is taken once.
                $table->string('message_id', 100)->unique();
                $table->string('kind', 30);
                $table->unsignedSmallInteger('recipients')->default(0);
                $table->timestamp('received_at')->index();
            });
        }

        if (Schema::hasTable('newsletter_deliveries')) {
            if (! Schema::hasColumn('newsletter_deliveries', 'via')) {
                Schema::table('newsletter_deliveries', function (Blueprint $table): void {
                    $table->string('via', 10)->default('mailbox')->after('status');
                });
            }
            if (! Schema::hasColumn('newsletter_deliveries', 'returned')) {
                Schema::table('newsletter_deliveries', function (Blueprint $table): void {
                    $table->string('returned', 12)->nullable()->after('via');
                });
            }
            if (! Schema::hasColumn('newsletter_deliveries', 'returned_at')) {
                Schema::table('newsletter_deliveries', function (Blueprint $table): void {
                    $table->timestamp('returned_at')->nullable()->after('returned');
                });
            }
            if (! Schema::hasIndex('newsletter_deliveries', 'newsletter_deliveries_via_status_sent_at_index')) {
                Schema::table('newsletter_deliveries', function (Blueprint $table): void {
                    // What a service sent lately, and what waits for it, with no newsletter named.
                    $table->index(['via', 'status', 'sent_at'], 'newsletter_deliveries_via_status_sent_at_index');
                });
            }
            if (! Schema::hasIndex('newsletter_deliveries', 'newsletter_deliveries_sent_lookup_index')) {
                Schema::table('newsletter_deliveries', function (Blueprint $table): void {
                    // "Was this address already sent this newsletter?", answered without reading the whole log.
                    $table->index(['newsletter_id', 'is_test', 'status', 'email'], 'newsletter_deliveries_sent_lookup_index');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('newsletter_deliveries')) {
            foreach (['newsletter_deliveries_sent_lookup_index', 'newsletter_deliveries_via_status_sent_at_index'] as $index) {
                if (Schema::hasIndex('newsletter_deliveries', $index)) {
                    Schema::table('newsletter_deliveries', function (Blueprint $table) use ($index): void {
                        $table->dropIndex($index);
                    });
                }
            }
            foreach (['returned_at', 'returned', 'via'] as $column) {
                if (Schema::hasColumn('newsletter_deliveries', $column)) {
                    Schema::table('newsletter_deliveries', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }
        Schema::dropIfExists('email_notices');
        Schema::dropIfExists('never_email_entries');
    }
};
