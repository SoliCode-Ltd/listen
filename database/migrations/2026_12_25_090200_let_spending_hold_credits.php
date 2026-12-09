<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spending can be a credit: money a supplier gave back or took off its bill (an
 * advertising credit, a refund), kept as an amount below zero so the month it
 * belongs to adds up to what was really paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('expenses')) {
            return;
        }

        Schema::table('expenses', function (Blueprint $table) {
            $table->bigInteger('amount_minor')->change();
        });
    }

    public function down(): void
    {
        // Left as it is: taking the sign away again would lose the credits kept since.
    }
};
