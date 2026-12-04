<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A link an admin made for a member's voice (Audio Generations → Share link): the admin who made it.
 * Empty for the links members make themselves. Not tied to the users table, so a link stays
 * marked as an admin's even if that admin's account goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('voice_shares') && ! Schema::hasColumn('voice_shares', 'made_by')) {
            Schema::table('voice_shares', function (Blueprint $table) {
                $table->unsignedBigInteger('made_by')->nullable()->after('user_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('voice_shares') && Schema::hasColumn('voice_shares', 'made_by')) {
            Schema::table('voice_shares', function (Blueprint $table) {
                $table->dropIndex(['made_by']);
                $table->dropColumn('made_by');
            });
        }
    }
};
