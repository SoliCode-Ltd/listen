<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What happens to a shared voice (App\Services\Sharing\VoiceShares), for Content → Shared voices:
 * how its member sent it (copied the link, the phone's share sheet, the audio file), how often
 * the page was opened by people (not chat apps reading the link), who listened, and which
 * accounts were made after opening it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('voice_shares') && ! Schema::hasColumn('voice_shares', 'opens')) {
            Schema::table('voice_shares', function (Blueprint $table) {
                $table->unsignedInteger('opens')->default(0)->after('duration_seconds');
                $table->timestamp('last_opened_at')->nullable()->after('opens');
                $table->unsignedInteger('copies')->default(0)->after('signups');
                $table->unsignedInteger('sheet_shares')->default(0)->after('copies');
                $table->unsignedInteger('file_sends')->default(0)->after('sheet_shares');
            });
        }

        // One row per person who played it: a member ("u:<id>"), or a visitor known only by a keyed
        // hash of their connection and browser, never the address itself; none for a visitor from
        // where the consent rules for ads apply (their plays are counted, not who played).
        if (! Schema::hasTable('voice_share_listeners')) {
            Schema::create('voice_share_listeners', function (Blueprint $table) {
                $table->id();
                $table->foreignId('voice_share_id')->constrained()->cascadeOnDelete();
                $table->string('listener', 64);
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedInteger('plays')->default(1);
                $table->timestamp('first_played_at');
                $table->timestamp('last_played_at');

                $table->unique(['voice_share_id', 'listener']);
            });
        }

        // An account made after opening a link (its landing page within the sources' 90 days).
        if (! Schema::hasTable('voice_share_signups')) {
            Schema::create('voice_share_signups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('voice_share_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();

                $table->index(['voice_share_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_share_signups');
        Schema::dropIfExists('voice_share_listeners');
        if (Schema::hasTable('voice_shares') && Schema::hasColumn('voice_shares', 'opens')) {
            Schema::table('voice_shares', function (Blueprint $table) {
                $table->dropColumn(['opens', 'last_opened_at', 'copies', 'sheet_shares', 'file_sends']);
            });
        }
    }
};
