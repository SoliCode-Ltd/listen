<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The offer a member sees when they press "Cancel subscription" (a share off their next
 * renewal), and what came of it: accepted, or cancelled anyway. Billing → Cancel offers.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cancel_offers')) {
            return;
        }

        Schema::create('cancel_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained()->nullOnDelete();
            $table->string('plan_name', 120)->nullable();
            $table->string('stripe_subscription_id', 120)->nullable()->index();
            $table->unsignedTinyInteger('percent');
            // The renewal as it is charged, what comes off it, and the charge's own currency.
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('off_cents');
            $table->string('currency', 3)->default('usd');
            $table->string('locale', 5)->nullable();
            $table->timestamp('shown_at')->nullable()->index();
            $table->timestamp('accepted_at')->nullable()->index();
            // Cancelled anyway: the cancellation it led to.
            $table->timestamp('declined_at')->nullable();
            $table->foreignId('subscription_cancellation_id')->nullable()->constrained()->nullOnDelete();
            // The renewal the lower price is for.
            $table->timestamp('applies_at')->nullable();
            $table->string('stripe_coupon_id', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cancel_offers');
    }
};
