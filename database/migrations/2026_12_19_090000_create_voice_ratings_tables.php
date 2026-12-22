<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Did this sound right?": one rating per voice a member made (in the studio or the free demo),
 * as it stands now, and every change to it. Content → Voice ratings, Audio Generations and the
 * demo's Voice Generations read them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('voice_ratings')) {
            Schema::create('voice_ratings', function (Blueprint $table) {
                $table->id();
                // The voice: audio (audio_generations) or demo (demo_voice_generations). One rating each.
                $table->string('clip_kind', 10);
                $table->unsignedBigInteger('clip_id');
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                // up, down, or null once taken back.
                $table->string('rating', 8)->nullable();
                $table->string('reason', 24)->nullable();
                $table->string('note', 200)->nullable();
                // As the voice and the member were when rated, so the admin still reads right after
                // the voice is deleted or the member changes plan.
                $table->string('dialect', 16)->nullable();
                $table->string('language', 10)->nullable();
                $table->string('voice_name', 120)->nullable();
                $table->string('voice_tier', 16)->nullable();
                $table->boolean('is_dialogue')->default(false);
                $table->json('dialogue_voices')->nullable();
                $table->boolean('is_own_voice')->default(false);
                $table->boolean('translated')->default(false);
                $table->string('made_in', 24)->nullable();
                $table->string('plan_slug', 60)->nullable();
                $table->boolean('paid')->default(false);
                $table->string('locale', 5)->nullable();
                // Not used: the page sends one tap at a time and the last saved wins (kept as staging has it).
                $table->unsignedInteger('client_seq')->default(0);
                $table->timestamp('rated_at')->nullable()->index();
                $table->timestamps();

                $table->unique(['clip_kind', 'clip_id']);
                $table->index(['user_id', 'rated_at']);
                $table->index(['dialect', 'voice_name']);
            });
        }

        if (! Schema::hasTable('voice_rating_events')) {
            Schema::create('voice_rating_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('voice_rating_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                // up, down, cleared, reason, note.
                $table->string('action', 12);
                $table->string('rating', 8)->nullable();
                $table->string('reason', 24)->nullable();
                $table->string('note', 200)->nullable();
                $table->timestamps();

                $table->index(['voice_rating_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_rating_events');
        Schema::dropIfExists('voice_ratings');
    }
};
