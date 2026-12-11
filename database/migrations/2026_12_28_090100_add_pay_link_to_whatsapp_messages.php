<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The "Pay now" button an agent's WhatsApp reply carries: the pay link it opens
 * (App\Services\Billing\PayLinks). The message's words never hold the link's address;
 * it is read back from the link when the message goes out.
 *
 * One new column, empty for every message there is, with no foreign key: a link deleted
 * later only loses the button. The code works without it until it is here
 * (WhatsAppMessage::keepsPayLink), so it can be uploaded before this runs. No after():
 * the media column comes from its own hand-run migration and may not be there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_messages') || Schema::hasColumn('whatsapp_messages', 'pay_link_id')) {
            return;
        }

        Schema::table('whatsapp_messages', function (Blueprint $t): void {
            $t->unsignedBigInteger('pay_link_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_messages') && Schema::hasColumn('whatsapp_messages', 'pay_link_id')) {
            Schema::table('whatsapp_messages', function (Blueprint $t): void {
                $t->dropIndex(['pay_link_id']);
                $t->dropColumn('pay_link_id');
            });
        }
    }
};
