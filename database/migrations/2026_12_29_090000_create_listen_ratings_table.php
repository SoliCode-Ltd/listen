<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A member's rating of Listen itself: one to five stars and an optional comment, asked once in
 * the studio (App\Support\Ratings\ListenRatings). One row per member: made when they are first
 * asked, filled when they answer.
 *
 * The code works without this table until it is here (ListenRatings::ready): nobody is asked and
 * nothing is shown, so the files can be uploaded before this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('listen_ratings')) {
            return;
        }

        Schema::create('listen_ratings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            // Null until the member answers.
            $table->unsignedTinyInteger('stars')->nullable();
            $table->string('comment', 500)->nullable();
            // How often they were asked (twice at most) and when last, so "Not now" waits its days.
            $table->unsignedTinyInteger('asked_times')->default(0);
            $table->timestamp('asked_at')->nullable();
            $table->timestamp('rated_at')->nullable();
            // The admin's two decisions: not counted (spam, abuse), and shown on the home page.
            $table->timestamp('left_out_at')->nullable();
            $table->timestamp('featured_at')->nullable();
            // As it was when they rated: the page's language, their plan, and where (web, android, ios).
            $table->string('locale', 5)->nullable();
            $table->string('plan_slug', 60)->nullable();
            $table->string('made_in', 12)->nullable();
            $table->timestamps();

            $table->index(['stars', 'left_out_at']);
            $table->index('featured_at');
            $table->index('rated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listen_ratings');
    }
};
