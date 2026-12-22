<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every answered request to a paid provider, added up by the hour
 * (App\Support\ProviderSpendLedger): the model, where in the site it was asked
 * from, what the provider counted and what that costs at its list price. Unlike
 * the cost kept on a voice, a row is written whether or not the request belonged
 * to one, so voice design, voice cloning, the agents' own reading, commands and
 * failed voices are all in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('provider_spend')) {
            return;
        }

        Schema::create('provider_spend', function (Blueprint $table) {
            $table->id();
            // The start of the hour of the reply, UTC.
            $table->dateTime('hour');
            // gemini, google_cloud_tts.
            $table->string('provider', 30);
            $table->string('model', 80);
            // job:GenerateAudioJob, route:demo.run, command:tts:showcase...
            $table->string('source', 120);
            $table->unsignedInteger('calls')->default(0);
            // What the prompt held, its audio and cached parts included.
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('audio_input_tokens')->default(0);
            $table->unsignedBigInteger('cached_tokens')->default(0);
            // What came back, thinking included.
            $table->unsignedBigInteger('output_tokens')->default(0);
            // A provider that bills by the character (Google Cloud voices).
            $table->unsignedBigInteger('characters')->default(0);
            $table->decimal('cost_usd', 18, 8)->default(0);
            // Calls for a model the price list does not have, priced as its nearest.
            $table->unsignedInteger('fallback_priced_calls')->default(0);
            $table->timestamps();

            $table->unique(['hour', 'provider', 'model', 'source'], 'provider_spend_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_spend');
    }
};
