<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Share this voice": one link per voice a member made (in the studio or the free demo), opened by
 * anyone who has it at /{locale}/s/{token} (App\Services\Sharing\VoiceShares). Stopping a link
 * ends it for good; sharing the voice again makes a new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('voice_shares')) {
            return;
        }

        Schema::create('voice_shares', function (Blueprint $table) {
            $table->id();
            $table->string('token', 16)->unique();
            // The voice: audio (audio_generations) or demo (demo_voice_generations). One link each.
            $table->string('clip_kind', 10);
            $table->unsignedBigInteger('clip_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The language of the page and its link card: the member's, when they shared it.
            $table->string('locale', 5);
            // The voice as it was made, so the page reads right without looking it up again.
            $table->string('voice_name', 120)->nullable();
            $table->string('language', 10)->nullable();
            $table->string('dialect', 16)->nullable();
            // A studio voice's portrait (public/images/speakers/{avatar}.webp); null: the orb.
            $table->string('avatar', 80)->nullable();
            $table->boolean('is_own_voice')->default(false);
            $table->boolean('is_dialogue')->default(false);
            $table->unsignedInteger('duration_seconds')->nullable();
            // Real plays (a visitor listened, not a chat app reading the link) and the accounts made after opening it.
            $table->unsignedInteger('plays')->default(0);
            $table->unsignedInteger('signups')->default(0);
            $table->timestamp('last_played_at')->nullable();
            // Null: no end date (the member's plan keeps voices always).
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamps();

            $table->unique(['clip_kind', 'clip_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_shares');
    }
};
