<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The apology a member is owed after their voice failed twice on a fault of ours
 * (App\Services\Newsletter\ApologyEmail): one row for each time, with the failures it
 * covers and whether the email went (or why it did not). Emails → Apology.
 *
 * A new table only: nothing else changes, and nothing is sent until the email is
 * switched on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('voice_apologies')) {
            return;
        }

        Schema::create('voice_apologies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The failures this apology covers: how many, and the first and the last.
            $table->unsignedInteger('failures');
            $table->timestamp('first_failed_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            // What failed: premium, standard, cloned, designed (comma separated).
            $table->string('kinds', 60)->nullable();
            // sending, sent, skipped (left out, the note says why) or failed (could not be sent).
            $table->string('status', 12)->index();
            $table->string('note', 300)->nullable();
            $table->string('email', 190)->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();

            // One apology for one run of failures, whatever asks for it at the same moment.
            $table->unique(['user_id', 'last_failed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_apologies');
    }
};
