<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Addresses a newsletter never goes to, whatever its audience: the owner leaves people out
 * by hand (Admin → Emails → Newsletter, "Leave these people out").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletters', function (Blueprint $table) {
            $table->text('excluded_emails')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('newsletters', function (Blueprint $table) {
            $table->dropColumn('excluded_emails');
        });
    }
};
