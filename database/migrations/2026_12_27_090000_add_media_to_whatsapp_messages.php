<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer's photo or voice message on WhatsApp: WhatsApp's id for the file and its kind (so
 * it can be fetched to be read), then what was read from it for the agent, once: a short
 * description of the photo, or the words said in the voice message (App\Services\WhatsApp\
 * WhatsAppMedia). The photo and the recording themselves are never kept.
 *
 * One new column, empty for every message there is. The code works without it until it is here
 * (WhatsAppMessage::keepsMedia), so it can be uploaded before this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_messages') && ! Schema::hasColumn('whatsapp_messages', 'media')) {
            Schema::table('whatsapp_messages', function (Blueprint $t): void {
                $t->json('media')->nullable()->after('body');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_messages') && Schema::hasColumn('whatsapp_messages', 'media')) {
            Schema::table('whatsapp_messages', function (Blueprint $t): void {
                $t->dropColumn('media');
            });
        }
    }
};
