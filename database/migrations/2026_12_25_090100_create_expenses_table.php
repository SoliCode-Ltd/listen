<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the business spends that the site cannot count by itself (Billing →
 * Spending, App\Models\Expense): advertising, subscriptions and tools, the app
 * stores' accounts, servers, and what an AI provider's own bill says a month
 * cost. A day's advertising arrives by itself (App\Http\Controllers\AdSpendController);
 * the rest is typed in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('expenses')) {
            return;
        }

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            // ai_provider, ads, software, stores, hosting, other.
            $table->string('category', 30);
            $table->string('label', 160);
            // Below zero for a credit or a refund.
            $table->bigInteger('amount_minor');
            $table->string('currency', 3);
            // The day it was spent; for a provider's bill, any day of the month it is for.
            $table->date('spent_on');
            // Paid again on the same day of every month after, until ends_on (or still).
            $table->boolean('repeats_monthly')->default(false);
            $table->date('ends_on')->nullable();
            // manual, or the name of what sent it (google_ads).
            $table->string('source', 30)->default('manual');
            // google_ads:1234567890:2026-12-08:987, so a day sent again replaces itself.
            $table->string('reference', 191)->nullable()->unique();
            $table->json('meta')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['category', 'spent_on']);
            $table->index('spent_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
