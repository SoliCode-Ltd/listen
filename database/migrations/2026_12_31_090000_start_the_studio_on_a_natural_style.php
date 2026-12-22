<?php

use App\Models\SiteSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The studio's starting style for Arabic becomes a plain, natural reading ("neutral"). A member
 * who left the style on "Default" was given a high-energy TV advert read (or, before that, a
 * cinematic promo), so a story or a lesson came out as an advert. Only those two old defaults
 * are replaced: a style the admin chose on purpose is left as it is. The admin can change it at
 * any time in TTS settings.
 */
return new class extends Migration
{
    private const KEY = 'tts_default_performance_style_ar';

    public function up(): void
    {
        if (! Schema::hasTable('site_settings')) {
            return;
        }

        $current = trim((string) SiteSetting::query()->where('key', self::KEY)->value('value'));
        if (in_array($current, ['ad_style', 'promo'], true)) {
            SiteSetting::set(self::KEY, 'neutral', 'tts');
        }
    }

    public function down(): void
    {
        // Nothing to undo by hand: the style the admin had is not known here. TTS settings
        // sets any starting style.
    }
};
