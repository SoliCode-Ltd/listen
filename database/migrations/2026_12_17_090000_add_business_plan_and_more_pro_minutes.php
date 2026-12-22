<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The Business plan («شركات»), the sixth card on the pricing page, above Studio Max: $199 a
 * month for 3,500 minutes ($0.057 a minute, the lowest), for companies and apps on the API.
 * It is made from Studio Max's own settings, with more of what a company uses: 600 generations
 * a day, 15 cloned voices, 15 voice agents with up to 1,000 call minutes, and 1,500 minutes of
 * speech to text. Its card lists the same lines, in the same order, as the other cards.
 *
 * It is added switched off and without Stripe prices: Admin → Plans → Business → Active →
 * Save makes its Stripe product and prices, as for any plan, and shows it on the page.
 *
 * Pro gets 700 minutes for the same $49 ($0.070 a minute, between Creator and Studio Max), only
 * where it still has the 500 minutes it was set with.
 */
return new class extends Migration
{
    private const BUSINESS_LINES = [
        'en' => [
            ['label' => 'Generations per day', 'value' => '600', 'icon' => 'activity'],
            ['label' => 'Max text per generation', 'value' => '8,000 characters', 'icon' => 'type'],
            ['label' => 'Voice quality', 'value' => 'Premium', 'icon' => 'mic'],
            ['label' => 'Voice cloning', 'value' => '15 voices', 'icon' => 'check'],
            ['label' => 'Voice Design', 'value' => 'Unlimited', 'icon' => 'sliders'],
            ['label' => 'Emotion, style & accent', 'value' => 'Full control', 'icon' => 'heart'],
            ['label' => 'Sound environments', 'value' => 'Included', 'icon' => 'globe'],
            ['label' => 'Voice agents', 'value' => '{agents}', 'icon' => 'users'],
            ['label' => 'Commercial use', 'value' => 'Allowed', 'icon' => 'lock'],
            ['label' => 'Audio history', 'value' => 'No time limit', 'icon' => 'clock'],
            ['label' => 'Multi-speaker dialogue', 'value' => 'Included', 'icon' => 'users'],
            ['label' => 'Download formats', 'value' => 'MP3, WAV, M4A, OGG, FLAC', 'icon' => 'download'],
            ['label' => 'Developer API', 'value' => 'Included', 'icon' => 'check'],
        ],
        'ar' => [
            ['label' => 'التوليدات يوميًا', 'value' => '600', 'icon' => 'activity'],
            ['label' => 'أقصى نص في المرة الواحدة', 'value' => '8,000 حرف', 'icon' => 'type'],
            ['label' => 'جودة الصوت', 'value' => 'متميزة', 'icon' => 'mic'],
            ['label' => 'استنساخ الأصوات', 'value' => '15 صوتًا', 'icon' => 'check'],
            ['label' => 'تصميم الأصوات', 'value' => 'غير محدود', 'icon' => 'sliders'],
            ['label' => 'المشاعر والأسلوب واللهجة', 'value' => 'تحكم كامل', 'icon' => 'heart'],
            ['label' => 'البيئات الصوتية', 'value' => 'متاح', 'icon' => 'globe'],
            ['label' => 'الوكلاء الصوتيون', 'value' => '{agents}', 'icon' => 'users'],
            ['label' => 'الاستخدام التجاري', 'value' => 'مسموح', 'icon' => 'lock'],
            ['label' => 'سجل الأصوات', 'value' => 'بدون حد زمني', 'icon' => 'clock'],
            ['label' => 'حوار بأكثر من متحدث', 'value' => 'متاح', 'icon' => 'users'],
            ['label' => 'صيغ التحميل', 'value' => 'MP3, WAV, M4A, OGG, FLAC', 'icon' => 'download'],
            ['label' => 'واجهة المطورين', 'value' => 'متاح', 'icon' => 'check'],
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('plans')) {
            return;
        }

        $this->addBusiness();

        // Pro: 700 minutes for the same $49, where it still has the 500 it was set with.
        $pro = DB::table('plans')->where('slug', 'pro')->where('monthly_chars', 450000);
        $update = ['monthly_chars' => 630000];
        if (Schema::hasColumn('plans', 'monthly_minutes')) {
            $update['monthly_minutes'] = 700;
        }
        $pro->update($update);
    }

    public function down(): void
    {
        if (! Schema::hasTable('plans')) {
            return;
        }

        $business = DB::table('plans')->where('slug', 'business')->first();
        if ($business && ! DB::table('subscriptions')->where('plan_id', $business->id)->exists()) {
            DB::table('plans')->where('id', $business->id)->delete();
        }

        $update = ['monthly_chars' => 450000];
        if (Schema::hasColumn('plans', 'monthly_minutes')) {
            $update['monthly_minutes'] = 500;
        }
        DB::table('plans')->where('slug', 'pro')->where('monthly_chars', 630000)->update($update);
    }

    private function addBusiness(): void
    {
        if (DB::table('plans')->where('slug', 'business')->exists()) {
            return;
        }
        $studio = DB::table('plans')->where('slug', 'studio_max')->first();
        if (! $studio) {
            return;
        }

        $row = (array) $studio;
        unset($row['id']);
        foreach (array_keys($row) as $column) {
            if (str_starts_with($column, 'stripe_')) {
                $row[$column] = null;
            }
        }

        $business = [
            'slug' => 'business',
            'name' => 'Business',
            'name_en' => 'Business',
            'name_ar' => 'شركات',
            // The built-in line (ui.pricing.plan_desc_business) in each language.
            'description_en' => null,
            'description_ar' => null,
            'price_cents' => 19900,
            'discount_percentage' => null,
            'discount_ends_at' => null,
            // 3,500 minutes: 900 credits make a minute.
            'monthly_chars' => 3150000,
            'monthly_minutes' => 3500,
            'daily_requests' => 600,
            'monthly_requests' => 18000,
            'max_chars_per_request' => 8000,
            'voice_cloning_max_voices' => 15,
            'agents_max' => 15,
            'agent_minutes_per_month' => 1000,
            'agent_concurrent_calls' => 20,
            'transcription_minutes_month' => 1500,
            'pricing_use_custom_text' => true,
            'features_en' => json_encode(self::BUSINESS_LINES['en'], JSON_UNESCAPED_UNICODE),
            'features_ar' => json_encode(self::BUSINESS_LINES['ar'], JSON_UNESCAPED_UNICODE),
            'is_active' => false,
            'is_featured' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $columns = array_flip(Schema::getColumnListing('plans'));
        DB::table('plans')->insert(array_intersect_key(array_merge($row, $business), $columns));
    }
};
