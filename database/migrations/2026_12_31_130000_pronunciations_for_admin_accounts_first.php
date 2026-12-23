<?php

use App\Models\SiteSetting;
use App\Support\Pronunciations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Members' pronunciations (the «النطق» button) start on admin accounts only: the owner tries the
 * rebuilt panel on their own voices before members see it. Only a saved "Off" moves; a
 * choice the admin made on purpose (test accounts, or on for everyone) is left as it is.
 * TTS Settings switches it to everyone, or back off, at any time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_settings')) {
            return;
        }

        // Only a saved "Off" moves: a fresh database (and every test) keeps the plain default, off.
        $current = SiteSetting::query()->where('key', Pronunciations::SETTING)->value('value');
        if ($current !== null && trim((string) $current) === Pronunciations::OFF) {
            SiteSetting::set(Pronunciations::SETTING, Pronunciations::ADMINS, 'tts');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('site_settings')) {
            return;
        }

        if (trim((string) SiteSetting::query()->where('key', Pronunciations::SETTING)->value('value')) === Pronunciations::ADMINS) {
            SiteSetting::set(Pronunciations::SETTING, Pronunciations::OFF, 'tts');
        }
    }
};
