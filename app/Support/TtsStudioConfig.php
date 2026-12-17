<?php

namespace App\Support;

use App\Models\SiteSetting;
use App\Models\User;
use App\Services\LocalizedPricingService;
use Illuminate\Http\Request;

class TtsStudioConfig
{
    // Where the style and emotion lists built in this request are kept (catalogFromSetting).
    private const CATALOG_MEMO = 'tts-studio-config.catalogs';

    /**
     * @var array<int, array{value:string,label:string,translation_key:?string}>
     */
    private const DEFAULT_PERFORMANCE_STYLES = [
        ['value' => 'neutral', 'label' => 'Neutral', 'translation_key' => 'ui.dashboard.emotion_neutral'],
        ['value' => 'educational', 'label' => 'Educational', 'translation_key' => 'ui.dashboard.style_educational'],
        ['value' => 'commercial', 'label' => 'Commercial', 'translation_key' => 'ui.dashboard.style_commercial'],
        ['value' => 'promo', 'label' => 'Promotional', 'translation_key' => 'ui.dashboard.style_promo'],
        ['value' => 'podcast', 'label' => 'Podcast', 'translation_key' => 'ui.dashboard.style_podcast'],
        ['value' => 'assistant', 'label' => 'Virtual Assistant', 'translation_key' => 'ui.dashboard.style_assistant'],
        ['value' => 'narrative', 'label' => 'Narrative', 'translation_key' => 'ui.dashboard.style_narrative'],
        ['value' => 'comedic', 'label' => 'Comedic', 'translation_key' => 'ui.dashboard.style_comedic'],
        ['value' => 'corporate', 'label' => 'Corporate', 'translation_key' => 'ui.dashboard.style_corporate'],
        ['value' => 'conversational', 'label' => 'Conversational', 'translation_key' => 'ui.dashboard.style_conversational'],
        ['value' => 'inspirational', 'label' => 'Inspirational', 'translation_key' => 'ui.dashboard.style_inspirational'],
        ['value' => 'cinematic', 'label' => 'Cinematic', 'translation_key' => 'ui.dashboard.style_cinematic'],
        ['value' => 'documentary', 'label' => 'Documentary', 'translation_key' => 'ui.dashboard.style_documentary'],
        ['value' => 'storytelling', 'label' => 'Storytelling', 'translation_key' => 'ui.dashboard.emotion_storytelling'],
        ['value' => 'ad_style', 'label' => 'Ad Style', 'translation_key' => 'ui.dashboard.emotion_ad_style'],
        ['value' => 'news', 'label' => 'News', 'translation_key' => 'ui.dashboard.emotion_news'],
        ['value' => 'sports_commentator', 'label' => 'Sports Commentator', 'translation_key' => 'ui.dashboard.style_sports_commentator'],
        ['value' => 'meditation', 'label' => 'Meditation', 'translation_key' => 'ui.dashboard.style_meditation'],
        ['value' => 'audiobook', 'label' => 'Audiobook', 'translation_key' => 'ui.dashboard.style_audiobook'],
        ['value' => 'children_story', 'label' => 'Children Story', 'translation_key' => 'ui.dashboard.style_children_story'],
        ['value' => 'radio_host', 'label' => 'Radio Host', 'translation_key' => 'ui.dashboard.style_radio_host'],
        ['value' => 'movie_trailer', 'label' => 'Movie Trailer', 'translation_key' => 'ui.dashboard.style_movie_trailer'],
        ['value' => 'poetry', 'label' => 'Poetry Recital', 'translation_key' => 'ui.dashboard.style_poetry'],
        ['value' => 'bedtime_story', 'label' => 'Bedtime Story', 'translation_key' => 'ui.dashboard.style_bedtime_story'],
        ['value' => 'customer_service', 'label' => 'Customer Service', 'translation_key' => 'ui.dashboard.style_customer_service'],
        ['value' => 'phone_system', 'label' => 'Phone System', 'translation_key' => 'ui.dashboard.style_phone_system'],
        ['value' => 'game_narrator', 'label' => 'Game Narrator', 'translation_key' => 'ui.dashboard.style_game_narrator'],
        ['value' => 'asmr', 'label' => 'ASMR', 'translation_key' => 'ui.dashboard.style_asmr'],
        ['value' => 'event_host', 'label' => 'Event Host', 'translation_key' => 'ui.dashboard.style_event_host'],
        ['value' => 'tour_guide', 'label' => 'Tour Guide', 'translation_key' => 'ui.dashboard.style_tour_guide'],
        ['value' => 'true_crime', 'label' => 'True Crime', 'translation_key' => 'ui.dashboard.style_true_crime'],
        ['value' => 'luxury_brand', 'label' => 'Luxury Brand', 'translation_key' => 'ui.dashboard.style_luxury_brand'],
        ['value' => 'social_media', 'label' => 'Social Media Creator', 'translation_key' => 'ui.dashboard.style_social_media'],
        ['value' => 'tutorial', 'label' => 'Tutorial', 'translation_key' => 'ui.dashboard.style_tutorial'],
        ['value' => 'stand_up', 'label' => 'Stand-up Comedy', 'translation_key' => 'ui.dashboard.style_stand_up'],
        ['value' => 'horror', 'label' => 'Horror Story', 'translation_key' => 'ui.dashboard.style_horror'],
        ['value' => 'dubbing', 'label' => 'Drama Dubbing', 'translation_key' => 'ui.dashboard.style_dubbing'],
        ['value' => 'oratory', 'label' => 'Oratory', 'translation_key' => 'ui.dashboard.style_oratory'],
        ['value' => 'reverent', 'label' => 'Reverent Reading', 'translation_key' => 'ui.dashboard.style_reverent'],
        ['value' => 'cartoon', 'label' => 'Cartoon Character', 'translation_key' => 'ui.dashboard.style_cartoon'],
        ['value' => 'announcer', 'label' => 'Public Announcer', 'translation_key' => 'ui.dashboard.style_announcer'],
        ['value' => 'interview', 'label' => 'Interview', 'translation_key' => 'ui.dashboard.style_interview'],
    ];

    /**
     * @var array<int, array{value:string,label:string,translation_key:?string}>
     */
    private const DEFAULT_EMOTIONS = [
        ['value' => 'neutral', 'label' => 'Neutral', 'translation_key' => 'ui.dashboard.emotion_neutral'],
        ['value' => 'warm', 'label' => 'Warm', 'translation_key' => 'ui.dashboard.emotion_warm'],
        ['value' => 'sad', 'label' => 'Sad', 'translation_key' => 'ui.dashboard.emotion_sad'],
        ['value' => 'excited', 'label' => 'Excited', 'translation_key' => 'ui.dashboard.emotion_excited'],
        ['value' => 'formal', 'label' => 'Formal', 'translation_key' => 'ui.dashboard.emotion_formal'],
        ['value' => 'calm', 'label' => 'Calm', 'translation_key' => 'ui.dashboard.emotion_calm'],
        ['value' => 'angry', 'label' => 'Angry', 'translation_key' => 'ui.dashboard.emotion_angry'],
        ['value' => 'hopeful', 'label' => 'Hopeful', 'translation_key' => 'ui.dashboard.emotion_hopeful'],
        ['value' => 'serious', 'label' => 'Serious', 'translation_key' => 'ui.dashboard.emotion_serious'],
        ['value' => 'playful', 'label' => 'Playful', 'translation_key' => 'ui.dashboard.emotion_playful'],
        ['value' => 'mysterious', 'label' => 'Mysterious', 'translation_key' => 'ui.dashboard.emotion_mysterious'],
        ['value' => 'confident', 'label' => 'Confident', 'translation_key' => 'ui.dashboard.emotion_confident'],
        ['value' => 'joyful', 'label' => 'Joyful', 'translation_key' => 'ui.dashboard.emotion_joyful'],
        ['value' => 'tender', 'label' => 'Tender', 'translation_key' => 'ui.dashboard.emotion_tender'],
        ['value' => 'empathetic', 'label' => 'Empathetic', 'translation_key' => 'ui.dashboard.emotion_empathetic'],
        ['value' => 'romantic', 'label' => 'Romantic', 'translation_key' => 'ui.dashboard.emotion_romantic'],
        ['value' => 'nostalgic', 'label' => 'Nostalgic', 'translation_key' => 'ui.dashboard.emotion_nostalgic'],
        ['value' => 'proud', 'label' => 'Proud', 'translation_key' => 'ui.dashboard.emotion_proud'],
        ['value' => 'grateful', 'label' => 'Grateful', 'translation_key' => 'ui.dashboard.emotion_grateful'],
        ['value' => 'determined', 'label' => 'Determined', 'translation_key' => 'ui.dashboard.emotion_determined'],
        ['value' => 'anxious', 'label' => 'Anxious', 'translation_key' => 'ui.dashboard.emotion_anxious'],
        ['value' => 'fearful', 'label' => 'Fearful', 'translation_key' => 'ui.dashboard.emotion_fearful'],
        ['value' => 'surprised', 'label' => 'Surprised', 'translation_key' => 'ui.dashboard.emotion_surprised'],
        ['value' => 'sarcastic', 'label' => 'Sarcastic', 'translation_key' => 'ui.dashboard.emotion_sarcastic'],
        ['value' => 'suspenseful', 'label' => 'Suspenseful', 'translation_key' => 'ui.dashboard.emotion_suspenseful'],
        ['value' => 'curious', 'label' => 'Curious', 'translation_key' => 'ui.dashboard.emotion_curious'],
        ['value' => 'relieved', 'label' => 'Relieved', 'translation_key' => 'ui.dashboard.emotion_relieved'],
        ['value' => 'disappointed', 'label' => 'Disappointed', 'translation_key' => 'ui.dashboard.emotion_disappointed'],
        ['value' => 'embarrassed', 'label' => 'Embarrassed', 'translation_key' => 'ui.dashboard.emotion_embarrassed'],
        ['value' => 'shy', 'label' => 'Shy', 'translation_key' => 'ui.dashboard.emotion_shy'],
        ['value' => 'bored', 'label' => 'Bored', 'translation_key' => 'ui.dashboard.emotion_bored'],
        ['value' => 'frustrated', 'label' => 'Frustrated', 'translation_key' => 'ui.dashboard.emotion_frustrated'],
        ['value' => 'disgusted', 'label' => 'Disgusted', 'translation_key' => 'ui.dashboard.emotion_disgusted'],
        ['value' => 'heartbroken', 'label' => 'Heartbroken', 'translation_key' => 'ui.dashboard.emotion_heartbroken'],
        ['value' => 'panicked', 'label' => 'Panicked', 'translation_key' => 'ui.dashboard.emotion_panicked'],
        ['value' => 'amazed', 'label' => 'Amazed', 'translation_key' => 'ui.dashboard.emotion_amazed'],
        ['value' => 'reassuring', 'label' => 'Reassuring', 'translation_key' => 'ui.dashboard.emotion_reassuring'],
        ['value' => 'apologetic', 'label' => 'Apologetic', 'translation_key' => 'ui.dashboard.emotion_apologetic'],
        ['value' => 'menacing', 'label' => 'Menacing', 'translation_key' => 'ui.dashboard.emotion_menacing'],
        ['value' => 'dreamy', 'label' => 'Dreamy', 'translation_key' => 'ui.dashboard.emotion_dreamy'],
        ['value' => 'sleepy', 'label' => 'Sleepy', 'translation_key' => 'ui.dashboard.emotion_sleepy'],
        ['value' => 'cheerful', 'label' => 'Cheerful', 'translation_key' => 'ui.dashboard.emotion_cheerful'],
        ['value' => 'triumphant', 'label' => 'Triumphant', 'translation_key' => 'ui.dashboard.emotion_triumphant'],
        ['value' => 'innocent', 'label' => 'Innocent', 'translation_key' => 'ui.dashboard.emotion_innocent'],
        ['value' => 'sincere', 'label' => 'Sincere', 'translation_key' => 'ui.dashboard.emotion_sincere'],
        ['value' => 'lonely', 'label' => 'Lonely', 'translation_key' => 'ui.dashboard.emotion_lonely'],
        ['value' => 'guilty', 'label' => 'Guilty', 'translation_key' => 'ui.dashboard.emotion_guilty'],
        ['value' => 'jealous', 'label' => 'Jealous', 'translation_key' => 'ui.dashboard.emotion_jealous'],
        ['value' => 'furious', 'label' => 'Furious', 'translation_key' => 'ui.dashboard.emotion_furious'],
        ['value' => 'defiant', 'label' => 'Defiant', 'translation_key' => 'ui.dashboard.emotion_defiant'],
        ['value' => 'resigned', 'label' => 'Resigned', 'translation_key' => 'ui.dashboard.emotion_resigned'],
    ];

    /**
     * @var array<string, array<int, array{value:string,label:string,translation_key:?string}>>
     */
    private const DEFAULT_DIALECTS_BY_LANGUAGE = [
        'ar' => [
            ['value' => 'ar-XA', 'label' => 'Modern Standard Arabic', 'translation_key' => 'ui.dialects.msa'],
            ['value' => 'ar-SA', 'label' => 'Saudi', 'translation_key' => 'ui.dialects.saudi'],
            ['value' => 'ar-AE', 'label' => 'Emirati', 'translation_key' => 'ui.dialects.emirati'],
            ['value' => 'ar-EG', 'label' => 'Egyptian', 'translation_key' => 'ui.dialects.egyptian'],
            ['value' => 'ar-LB', 'label' => 'Lebanese', 'translation_key' => 'ui.dialects.lebanese'],
            ['value' => 'ar-SY', 'label' => 'Syrian', 'translation_key' => 'ui.dialects.syrian'],
            ['value' => 'ar-JO', 'label' => 'Jordanian', 'translation_key' => 'ui.dialects.jordanian'],
            ['value' => 'ar-IQ', 'label' => 'Iraqi', 'translation_key' => 'ui.dialects.iraqi'],
            ['value' => 'ar-MA', 'label' => 'Moroccan', 'translation_key' => 'ui.dialects.moroccan'],
            ['value' => 'ar-KW', 'label' => 'Kuwaiti', 'translation_key' => 'ui.dialects.kuwaiti'],
            ['value' => 'ar-TN', 'label' => 'Tunisian', 'translation_key' => 'ui.dialects.tunisian'],
            ['value' => 'ar-OM', 'label' => 'Omani', 'translation_key' => 'ui.dialects.omani'],
        ],
        'en' => [
            ['value' => 'en-US', 'label' => 'American', 'translation_key' => 'ui.dialects.american'],
            ['value' => 'en-GB', 'label' => 'British', 'translation_key' => 'ui.dialects.british'],
            ['value' => 'en-AU', 'label' => 'Australian', 'translation_key' => 'ui.dialects.australian'],
        ],
    ];

    /**
     * @return array<int, string>
     */
    public static function performanceStyleValues(): array
    {
        return array_values(array_map(
            static fn (array $row): string => $row['value'],
            self::performanceStyleCatalog()
        ));
    }

    /**
     * @return array<int, string>
     */
    public static function emotionValues(): array
    {
        return array_values(array_map(
            static fn (array $row): string => $row['value'],
            self::emotionCatalog()
        ));
    }

    /**
     * @return array<int, string>
     */
    public static function dialectValues(?string $language = null): array
    {
        if ($language !== null && $language !== '') {
            return array_values(array_map(
                static fn (array $row): string => $row['value'],
                self::dialectCatalogForLanguage($language)
            ));
        }

        $values = [];
        foreach (self::dialectCatalogByLanguage() as $rows) {
            foreach ($rows as $row) {
                $values[] = $row['value'];
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * @return array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>
     */
    public static function performanceStyleCatalog(): array
    {
        return self::catalogFromSetting('tts_performance_styles_catalog', self::DEFAULT_PERFORMANCE_STYLES);
    }

    /**
     * @return array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>
     */
    public static function emotionCatalog(): array
    {
        return self::catalogFromSetting('tts_emotions_catalog', self::DEFAULT_EMOTIONS);
    }

    /**
     * The style or emotion list: the built-in rows with the admin's own (TTS Settings) on top.
     *
     * The studio asks for it many times on one page, and building it (reading the saved
     * list, then each label in both languages) is slow, so it is built once and kept for the
     * rest of the request or queued job. What it is built from is part of what it is kept
     * under: the saved list exactly as it reads now, and the page's language. So a saved
     * change, another language (GenerationChoiceLabels switches to English for a moment)
     * or the next request builds it again, and the answer is always what building it would
     * give. Nothing is kept across requests: the queue worker forgets it after each job,
     * and a new request starts with nothing.
     *
     * @param  array<int, array{value:string,label:string,translation_key:?string}>  $defaults
     * @return array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>
     */
    private static function catalogFromSetting(string $key, array $defaults): array
    {
        $raw = SiteSetting::get($key, '');
        $translator = app('translator');
        $memoKey = implode("\0", [$key, $translator->getLocale(), $translator->getFallback(), is_string($raw) ? 's'.$raw : 'none']);

        $memo = self::catalogMemo();
        if (! $memo->offsetExists($memoKey)) {
            $memo[$memoKey] = self::mergeCatalogRows($defaults, self::normalizeCatalogRows(self::decodeJsonArray($raw)));
        }

        return $memo[$memoKey];
    }

    /** The lists built so far in this request (catalogFromSetting). */
    private static function catalogMemo(): \ArrayObject
    {
        if (! app()->bound(self::CATALOG_MEMO)) {
            app()->scoped(self::CATALOG_MEMO, fn () => new \ArrayObject);
        }
        $memo = app(self::CATALOG_MEMO);

        // The tests send several requests through one app: each starts with nothing kept.
        $request = app('request');
        if (($memo['request'] ?? null) !== $request) {
            $memo->exchangeArray(['request' => $request]);
        }

        return $memo;
    }

    /**
     * @return array<string, array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>>
     */
    public static function dialectCatalogByLanguage(): array
    {
        return [
            'ar' => self::dialectCatalogForLanguage('ar'),
            'en' => self::dialectCatalogForLanguage('en'),
        ];
    }

    /**
     * @return array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>
     */
    public static function dialectCatalogForLanguage(string $language): array
    {
        $normalizedLanguage = self::normalizeLanguage($language);
        $customKey = "tts_dialects_catalog_{$normalizedLanguage}";
        $custom = self::normalizeCatalogRows(self::decodeJsonArraySetting($customKey));
        $defaults = match ($normalizedLanguage) {
            'ar' => ArabicDialects::catalogRows(),
            'en' => EnglishAccents::catalogRows(),
            default => self::DEFAULT_DIALECTS_BY_LANGUAGE[$normalizedLanguage] ?? [],
        };

        return self::mergeCatalogRows($defaults, $custom);
    }

    public static function defaultPerformanceStyle(string $language): string
    {
        $normalizedLanguage = self::normalizeLanguage($language);
        $setting = trim((string) SiteSetting::get(
            "tts_default_performance_style_{$normalizedLanguage}",
            'neutral'
        ));

        // A plain, natural reading unless the admin chose another (it used to be a promo read
        // for Arabic, which turned a story or a lesson into an advert).
        return in_array($setting, self::performanceStyleValues(), true) ? $setting : 'neutral';
    }

    /**
     * Style and emotion left on "Default" become the site's defaults for the language.
     *
     * @param  array<string, mixed>  $input
     * @return array{performance_style: string, emotion: string}
     */
    /**
     * The choices a member left on "Default" (empty), read before withDefaultChoices() fills
     * them, so that reusing the voice later brings back "Default" and not the value it stood for.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function leftOnDefault(array $input): array
    {
        return array_values(array_filter(['performance_style', 'emotion'], fn (string $field): bool => trim((string) ($input[$field] ?? '')) === ''));
    }

    /**
     * Settings to reuse, with a choice that was left on "Default" taken out, so the studio shows
     * "Default" again. Records made before this was kept ($onDefault null) don't say: a value
     * equal to the language's default today is taken as left on default, as it reads the same.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<string>|null  $onDefault
     * @return array<string, mixed>
     */
    public static function reusedAsChosen(array $settings, ?array $onDefault, ?string $language): array
    {
        $language = (string) ($language ?: 'ar');
        $defaults = ['performance_style' => self::defaultPerformanceStyle($language), 'emotion' => self::defaultEmotion($language)];
        foreach ($defaults as $field => $default) {
            $value = trim((string) ($settings[$field] ?? ''));
            if ($value !== '' && ($onDefault !== null ? in_array($field, $onDefault, true) : $value === $default)) {
                unset($settings[$field]);
            }
        }

        return $settings;
    }

    public static function withDefaultChoices(array $input, ?string $language): array
    {
        $language = (string) ($language ?: 'ar');
        $style = is_string($input['performance_style'] ?? null) ? trim($input['performance_style']) : '';
        $emotion = is_string($input['emotion'] ?? null) ? trim($input['emotion']) : '';

        return [
            'performance_style' => $style !== '' ? $style : self::defaultPerformanceStyle($language),
            'emotion' => $emotion !== '' ? $emotion : self::defaultEmotion($language),
        ];
    }

    public static function defaultEmotion(string $language): string
    {
        $normalizedLanguage = self::normalizeLanguage($language);
        $setting = trim((string) SiteSetting::get(
            "tts_default_emotion_{$normalizedLanguage}",
            $normalizedLanguage === 'ar' ? 'confident' : 'neutral'
        ));

        return in_array($setting, self::emotionValues(), true)
            ? $setting
            : ($normalizedLanguage === 'ar' ? 'confident' : 'neutral');
    }

    /** The admin's switch (TTS settings): each member's studio opens on their own country's dialect. */
    public const DIALECT_BY_COUNTRY_SETTING = 'tts_default_dialect_by_country';

    public static function dialectByCountry(): bool
    {
        return filter_var(SiteSetting::get(self::DIALECT_BY_COUNTRY_SETTING, '1'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The dialect a member's studio (and the demo, and the dub studio) opens on. For Arabic with
     * the admin's switch on: the everyday dialect of the member's country (kept at their first
     * sign-in, else where this request comes from), and Modern Standard Arabic for a member
     * anywhere else; the member can still pick any dialect. Otherwise the admin's default.
     *
     * It used to be Egyptian for everyone: a member in Riyadh who did not change it had their
     * text rewritten into Egyptian words and read in an Egyptian accent.
     */
    public static function startingDialect(string $language, ?User $user = null, ?Request $request = null): string
    {
        $normalizedLanguage = self::normalizeLanguage($language);
        if ($normalizedLanguage !== 'ar' || ! self::dialectByCountry()) {
            return self::defaultDialect($normalizedLanguage);
        }

        $available = self::dialectValues('ar');
        $dialect = ArabicDialects::forCountry(self::memberCountry($user, $request));
        if ($dialect !== null && in_array($dialect, $available, true)) {
            return $dialect;
        }

        return in_array('ar-XA', $available, true) ? 'ar-XA' : self::defaultDialect('ar');
    }

    /** The member's country: the one kept at their first sign-in, else the request's own. */
    private static function memberCountry(?User $user, ?Request $request): ?string
    {
        $saved = strtoupper(trim((string) ($user?->country_code ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $saved) === 1) {
            return $saved;
        }

        return $request !== null ? rescue(fn () => app(LocalizedPricingService::class)->headerCountry($request), null, false) : null;
    }

    public static function defaultDialect(string $language): string
    {
        $normalizedLanguage = self::normalizeLanguage($language);
        $fallback = $normalizedLanguage === 'ar' ? 'ar-EG' : '';
        $setting = trim((string) SiteSetting::get("tts_default_dialect_{$normalizedLanguage}", $fallback));

        return in_array($setting, self::dialectValues($normalizedLanguage), true) ? $setting : $fallback;
    }

    public static function defaultVoiceName(string $language): string
    {
        $normalizedLanguage = self::normalizeLanguage($language);

        return trim((string) SiteSetting::get("tts_default_voice_{$normalizedLanguage}", ''));
    }

    public static function performanceStyleInstruction(string $value, ?string $language = null): string
    {
        $targetValue = self::normalizeSlug($value);
        if ($targetValue === '') {
            return '';
        }

        foreach (self::performanceStyleCatalog() as $row) {
            if (self::normalizeSlug((string) ($row['value'] ?? '')) !== $targetValue) {
                continue;
            }

            return self::resolveInstruction($row, $language);
        }

        return '';
    }

    public static function emotionInstruction(string $value, ?string $language = null): string
    {
        $targetValue = self::normalizeSlug($value);
        if ($targetValue === '') {
            return '';
        }

        foreach (self::emotionCatalog() as $row) {
            if (self::normalizeSlug((string) ($row['value'] ?? '')) !== $targetValue) {
                continue;
            }

            return self::resolveInstruction($row, $language);
        }

        return '';
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>
     */
    private static function normalizeCatalogRows(array $rows): array
    {
        $normalized = [];
        $seen = [];

        foreach ($rows as $row) {
            if (is_string($row)) {
                $value = self::normalizeSlug($row);
                if ($value === '' || isset($seen[$value])) {
                    continue;
                }

                $seen[$value] = true;
                $normalized[] = [
                    'value' => $value,
                    'label' => self::humanizeValue($value),
                    'label_ar' => self::humanizeValue($value),
                    'instruction_en' => '',
                    'instruction_ar' => '',
                ];
                continue;
            }

            if (! is_array($row)) {
                continue;
            }

            $value = self::normalizeSlug((string) ($row['value'] ?? $row['code'] ?? ''));
            if ($value === '' || isset($seen[$value])) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? $row['name'] ?? ''));
            $labelAr = trim((string) ($row['label_ar'] ?? $row['name_ar'] ?? ''));
            $instructionEn = trim((string) ($row['instruction_en'] ?? $row['instruction'] ?? $row['description'] ?? $row['prompt'] ?? $row['prompt_en'] ?? ''));
            $instructionAr = trim((string) ($row['instruction_ar'] ?? $row['description_ar'] ?? $row['prompt_ar'] ?? ''));
            if ($label === '') {
                $label = self::humanizeValue($value);
            }
            if ($labelAr === '') {
                $labelAr = $label;
            }
            if ($instructionAr === '') {
                $instructionAr = $instructionEn;
            }

            $seen[$value] = true;
            $normalized[] = [
                'value' => $value,
                'label' => $label,
                'label_ar' => $labelAr,
                'instruction_en' => $instructionEn,
                'instruction_ar' => $instructionAr,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<int, array{value:string,label:string,translation_key:?string}>  $defaults
     * @param  array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>  $custom
     * @return array<int, array{value:string,label:string,label_ar:string,instruction_en:string,instruction_ar:string}>
     */
    private static function mergeCatalogRows(array $defaults, array $custom): array
    {
        $mergedByValue = [];

        foreach ($defaults as $row) {
            $value = self::normalizeSlug((string) ($row['value'] ?? ''));
            if ($value === '') {
                continue;
            }

            $fallback = trim((string) ($row['label'] ?? self::humanizeValue($value)));
            $translationKey = trim((string) ($row['translation_key'] ?? ''));
            $translated = $translationKey !== ''
                ? trim((string) __($translationKey, ['default' => $fallback]))
                : $fallback;
            if ($translated === '' || ($translationKey !== '' && $translated === $translationKey)) {
                $translated = $fallback !== '' ? $fallback : self::humanizeValue($value);
            }

            // Both languages, whatever the page's language (the extension switches on its own).
            $inLocale = function (string $locale) use ($translationKey, $translated): string {
                if ($translationKey === '') {
                    return $translated;
                }
                $text = trim((string) __($translationKey, [], $locale));

                return $text !== '' && $text !== $translationKey ? $text : $translated;
            };

            $mergedByValue[$value] = [
                'value' => $value,
                'label' => $translated,
                'label_en' => trim((string) ($row['label_en'] ?? '')) ?: $inLocale('en'),
                'label_ar' => trim((string) ($row['label_ar'] ?? '')) ?: $inLocale('ar'),
                'instruction_en' => '',
                'instruction_ar' => '',
                'region' => (string) ($row['region'] ?? ''),
            ];
        }

        foreach ($custom as $row) {
            $value = self::normalizeSlug((string) ($row['value'] ?? ''));
            if ($value === '') {
                continue;
            }

            $mergedByValue[$value] = [
                'value' => $value,
                'label' => trim((string) ($row['label'] ?? self::humanizeValue($value))),
                'label_en' => trim((string) ($row['label'] ?? self::humanizeValue($value))),
                'label_ar' => trim((string) ($row['label_ar'] ?? $row['label'] ?? self::humanizeValue($value))),
                'instruction_en' => trim((string) ($row['instruction_en'] ?? '')),
                'instruction_ar' => trim((string) ($row['instruction_ar'] ?? $row['instruction_en'] ?? '')),
                'region' => (string) ($mergedByValue[$value]['region'] ?? ''),
            ];
        }

        return array_values($mergedByValue);
    }

    /**
     * @return array<int, mixed>
     */
    private static function decodeJsonArraySetting(string $key): array
    {
        return self::decodeJsonArray(SiteSetting::get($key, ''));
    }

    /**
     * @return array<int, mixed>
     */
    private static function decodeJsonArray(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private static function normalizeLanguage(string $language): string
    {
        $language = strtolower(trim($language));
        if ($language === 'en') {
            return 'en';
        }

        // Languages other than Arabic and English have no dialect list and neutral defaults.
        return SpeechLanguages::premiumOnly($language) ? $language : 'ar';
    }

    private static function normalizeSlug(string $value): string
    {
        $normalized = trim($value);
        if ($normalized === '') {
            return '';
        }

        $normalized = str_replace([' ', '.'], ['_', '_'], $normalized);

        return preg_replace('/[^A-Za-z0-9\-_]/', '', $normalized) ?: '';
    }

    private static function humanizeValue(string $value): string
    {
        $normalized = trim((string) $value);
        if ($normalized === '') {
            return '';
        }

        return ucwords(str_replace(['_', '-'], ' ', $normalized));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function resolveInstruction(array $row, ?string $language = null): string
    {
        $normalizedLanguage = $language !== null && trim($language) !== ''
            ? self::normalizeLanguage($language)
            : self::normalizeLanguage((string) app()->getLocale());

        $instructionEn = trim((string) ($row['instruction_en'] ?? ''));
        $instructionAr = trim((string) ($row['instruction_ar'] ?? ''));

        if ($normalizedLanguage === 'ar') {
            return $instructionAr !== '' ? $instructionAr : $instructionEn;
        }

        return $instructionEn !== '' ? $instructionEn : $instructionAr;
    }
}
