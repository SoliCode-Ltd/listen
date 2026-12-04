<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing → Cancel offers, a second kind: a member whose renewal did not go through presses
 * "Cancel subscription" in its grace days and is offered 30% off the amount they owe, paid now
 * (App\Services\Billing\UnpaidRenewalOffers). The offers before a renewal stay "renewal".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cancel_offers') || Schema::hasColumn('cancel_offers', 'kind')) {
            return;
        }

        Schema::table('cancel_offers', function (Blueprint $table) {
            $table->string('kind', 20)->default('renewal')->after('user_id')->index();
            // The unpaid renewal's invoice, the credit note that lowered it, and when it was paid.
            $table->string('stripe_invoice_id', 120)->nullable()->after('stripe_coupon_id')->index();
            $table->string('stripe_credit_note_id', 120)->nullable()->after('stripe_invoice_id');
            $table->timestamp('paid_at')->nullable()->after('stripe_credit_note_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cancel_offers') || ! Schema::hasColumn('cancel_offers', 'kind')) {
            return;
        }

        Schema::table('cancel_offers', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropIndex(['stripe_invoice_id']);
            $table->dropColumn(['kind', 'stripe_invoice_id', 'stripe_credit_note_id', 'paid_at']);
        });
    }
};
