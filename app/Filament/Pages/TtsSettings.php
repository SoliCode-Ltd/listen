<?php

namespace App\Filament\Pages;

use App\Models\SiteSetting;
use App\Models\Voice;
use App\Services\ContentSafety\TextContentCheck;
use App\Services\Tts\GeminiKeyManager;
use App\Support\GeminiTtsModel;
use App\Support\Pronunciations;
use App\Support\SpeechText;
use App\Support\StandardVoiceEngine;
use App\Support\Tashkeel\AutoReadings;
use App\Support\TtsStudioConfig;
use App\Support\VoiceCatalog;
use App\Support\VoiceTier;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class TtsSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-speaker-wave';

    protected static string|\UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'TTS Settings';

    protected string $view = 'filament.pages.tts-settings';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            // Global mode
            'tts_mode' => SiteSetting::get('tts_mode', config('listen.tts.mode', 'google')),
            StandardVoiceEngine::SETTING_KEY => StandardVoiceEngine::current(),
            SpeechText::SETTING => SpeechText::enabled(),
            Pronunciations::SETTING => Pronunciations::mode(),
            Pronunciations::MEMBERS_SETTING => implode(', ', Pronunciations::testMembers()),
            TextContentCheck::ENABLED_SETTING => TextContentCheck::enabled(),
            AutoReadings::SETTING => AutoReadings::mode(),
            AutoReadings::MEMBERS_SETTING => implode(', ', AutoReadings::testMembers()),

            // Gemini config
            'gemini_api_key_set' => count(app(GeminiKeyManager::class)->getAllKeys()) > 0,
            'gemini_default_voice' => SiteSetting::get('gemini_default_voice', config('services.gemini_tts.default_voice', 'Kore')),
            'gemini_timeout_seconds' => (int) SiteSetting::get('gemini_timeout_seconds', config('listen.tts.gemini_timeout_seconds', 30)),

            // Per-plan overrides

            // Studio defaults used by Dashboard + Demo
            'tts_default_voice_ar' => $this->resolveStoredOrFallbackDefaultVoice('ar'),
            'tts_default_voice_en' => $this->resolveStoredOrFallbackDefaultVoice('en'),
            'tts_default_performance_style_ar' => TtsStudioConfig::defaultPerformanceStyle('ar'),
            'tts_default_performance_style_en' => TtsStudioConfig::defaultPerformanceStyle('en'),
            'tts_default_emotion_ar' => TtsStudioConfig::defaultEmotion('ar'),
            'tts_default_emotion_en' => TtsStudioConfig::defaultEmotion('en'),
            'tts_default_dialect_ar' => TtsStudioConfig::defaultDialect('ar'),
            TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING => TtsStudioConfig::dialectByCountry(),
            'tts_default_dialect_en' => TtsStudioConfig::defaultDialect('en'),

            // Admin-extensible catalogs
            'tts_performance_styles_catalog' => $this->decodeJsonCatalogSetting('tts_performance_styles_catalog'),
            'tts_emotions_catalog' => $this->decodeJsonCatalogSetting('tts_emotions_catalog'),
            'tts_dialects_catalog_ar' => $this->decodeJsonCatalogSetting('tts_dialects_catalog_ar'),
            'tts_dialects_catalog_en' => $this->decodeJsonCatalogSetting('tts_dialects_catalog_en'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $performanceStyleOptions = collect(TtsStudioConfig::performanceStyleCatalog())
            ->mapWithKeys(fn (array $row): array => [$row['value'] => $row['label']])
            ->all();
        $emotionOptions = collect(TtsStudioConfig::emotionCatalog())
            ->mapWithKeys(fn (array $row): array => [$row['value'] => $row['label']])
            ->all();
        $arabicDialectOptions = collect(TtsStudioConfig::dialectCatalogForLanguage('ar'))
            ->mapWithKeys(fn (array $row): array => [$row['value'] => $row['label']])
            ->all();
        $englishDialectOptions = collect(TtsStudioConfig::dialectCatalogForLanguage('en'))
            ->mapWithKeys(fn (array $row): array => [$row['value'] => $row['label']])
            ->all();
        $arabicVoiceOptions = $this->voiceOptionsForLanguage('ar');
        $englishVoiceOptions = $this->voiceOptionsForLanguage('en');

        return $schema
            ->components([
                Section::make('Global TTS Mode')
                    ->description('Controls which TTS engine is used for audio generation across the platform.')
                    ->columns(2)
                    ->schema([
                        Select::make('tts_mode')
                            ->label('TTS Routing Mode')
                            ->options([
                                'google' => 'Google Cloud TTS (WaveNet & Chirp)',
                                'hybrid' => 'Hybrid (Standard → Google, HD → Gemini)',
                            ])
                            ->required()
                            ->helperText('Standard voices always use Google Cloud (the engine chosen here). HD voices always use the Gemini model selected below, in either mode, and never fall back to a standard voice: if Gemini is busy or down, the generation fails and the member gets their credits back. The mode only picks which voices the HD lists show (Hybrid: the Gemini voices).')
                            ->reactive(),
                        Select::make(StandardVoiceEngine::SETTING_KEY)
                            ->label('Standard voice engine')
                            ->options(StandardVoiceEngine::options())
                            ->default(StandardVoiceEngine::WAVENET)
                            ->required()
                            ->helperText('Reads Standard-quality generations only: the free plan, and the demo if a visitor switches it to Standard. Paid plans and the demo default use HD (Gemini) and are not affected. With Chirp 3 HD, each standard voice in the picker is read by a matching Chirp 3 HD voice of the same language and gender. Pitch is ignored by Chirp 3 HD. Switch back at any time.'),
                        Toggle::make(SpeechText::SETTING)
                            ->label('Smooth abbreviations and punctuation')
                            ->helperText('Before a voice is read, abbreviations that would pause like the end of a sentence are written out (د. أحمد → دكتور أحمد, الساعة ٩ م → الساعة ٩ مساءً, Dr. Lee → Dr Lee, e.g. → for example), and doubled marks (!!! ؟؟) become one. Only abbreviations with one meaning where they stand are changed. The member\'s text in their history is never changed.')
                            ->default(true)
                            ->columnSpanFull(),
                        Select::make(Pronunciations::SETTING)
                            ->label('Members\' pronunciations (the «النُطق» button)')
                            ->options([
                                Pronunciations::OFF => 'Off',
                                Pronunciations::ADMINS => 'Admin accounts only',
                                Pronunciations::TEST => 'Test accounts only',
                                Pronunciations::ON => 'On for everyone',
                            ])
                            ->default(Pronunciations::OFF)
                            ->required()
                            ->helperText('On: members save how a word should be said, from the «النُطق» button in the studio and the demo, and their new voices say it that way. Admin accounts only: just admin accounts, on their own voices. Test accounts only: just the members listed below. Off: the button is gone, nothing can be saved, and every voice is made from the text as written, exactly as before. Saved words are kept and work again when switched back on. Raed and Sara mention it only when it is on for everyone. Separate from smoothing above.'),
                        TextInput::make(Pronunciations::MEMBERS_SETTING)
                            ->label('Pronunciation test accounts (member ids)')
                            ->helperText('Used by "Test accounts only": the member ids who get the «النُطق» button, separated by commas.')
                            ->maxLength(500),
                        Select::make(AutoReadings::SETTING)
                            ->label('Automatic pronunciation of words with two readings')
                            ->options([
                                AutoReadings::OFF => 'Off',
                                AutoReadings::TEST => 'Test accounts only',
                                AutoReadings::ON => 'On for everyone',
                            ])
                            ->default(AutoReadings::OFF)
                            ->required()
                            ->helperText('Before a premium voice reads an Arabic text, the few words it could say as the wrong word (علم، عقد، a name like جدة) are marked and the voice is told what each means. The member\'s text, history and charge stay as written. Only for one premium voice set to Fusha or to no dialect, a text read in one piece and without tags; everything else is read as today. Off: exactly as today.'),
                        TextInput::make(AutoReadings::MEMBERS_SETTING)
                            ->label('Test accounts (member ids)')
                            ->helperText('Used by "Test accounts only": the member ids whose voices go through the step, separated by commas.')
                            ->maxLength(500),
                        Toggle::make(TextContentCheck::ENABLED_SETTING)
                            ->label('Read every text before a voice is made (content check)')
                            ->helperText('On: before any voice is made, the text and the member\'s own direction are read for their meaning, and sexual content is refused however it is spelled, for every member, paying or not. Nothing is charged for a refused text, and each one is listed under Content → Blocked generations. If the reader does not answer, the voice is still made and its text is read again within minutes; a voice that should not have been made is then hidden from the member. Off: only the word list checks texts. Leave this on.')
                            ->default(true)
                            ->columnSpanFull(),
                    ]),

                Section::make('Gemini TTS Configuration')
                    ->description('Every HD voice speaks with Gemini\'s latest speech model. Standard voices stay on Google Cloud.')
                    ->columns(2)
                    ->schema([
                        Placeholder::make('gemini_tts_model')
                            ->label('Gemini model')
                            ->content(GeminiTtsModel::LATEST.' (always the latest)'),
                        Placeholder::make('gemini_api_key_status')
                            ->label('Gemini API Key')
                            ->content(fn (Get $get): string => $get('gemini_api_key_set')
                                ? '✅ Configured (set via GEMINI_TTS_API_KEY env variable)'
                                : '❌ Not configured — set GEMINI_TTS_API_KEY in your .env file'),
                        Select::make('gemini_default_voice')
                            ->label('Default Gemini Voice')
                            ->options([
                                'Zephyr' => 'Zephyr (Bright)',
                                'Puck' => 'Puck (Upbeat)',
                                'Charon' => 'Charon (Informative)',
                                'Kore' => 'Kore (Firm)',
                                'Fenrir' => 'Fenrir (Excitable)',
                                'Leda' => 'Leda (Youthful)',
                                'Orus' => 'Orus (Firm)',
                                'Aoede' => 'Aoede (Breezy)',
                                'Callirrhoe' => 'Callirrhoe (Easy-going)',
                                'Autonoe' => 'Autonoe (Bright)',
                            ])
                            ->required()
                            ->helperText('Used when no specific voice is requested by the user.'),
                        TextInput::make('gemini_timeout_seconds')
                            ->label('Gemini Timeout (seconds)')
                            ->numeric()
                            ->minValue(5)
                            ->maxValue(120)
                            ->default(30)
                            ->helperText('Maximum time to wait for a Gemini API response. HD voices never fall back to Google Cloud.'),
                    ]),

                Tabs::make('studio_focus_tabs')
                    ->tabs([
                        Tab::make('Studio Defaults')
                            ->schema([
                                Section::make('Studio Defaults (Demo + Dashboard)')
                                    ->description('These defaults are used when the user has not chosen a custom value yet.')
                                    ->columns(2)
                                    ->schema([
                                        Select::make('tts_default_voice_ar')
                                            ->label('Default Arabic Speaker')
                                            ->options($arabicVoiceOptions)
                                            ->searchable()
                                            ->placeholder('Use automatic fallback'),
                                        Select::make('tts_default_voice_en')
                                            ->label('Default English Speaker')
                                            ->options($englishVoiceOptions)
                                            ->searchable()
                                            ->placeholder('Use automatic fallback'),
                                        Select::make('tts_default_performance_style_ar')
                                            ->label('Default Arabic Performance Style')
                                            ->options($performanceStyleOptions)
                                            ->searchable()
                                            ->required(),
                                        Select::make('tts_default_performance_style_en')
                                            ->label('Default English Performance Style')
                                            ->options($performanceStyleOptions)
                                            ->searchable()
                                            ->required(),
                                        Select::make('tts_default_emotion_ar')
                                            ->label('Default Arabic Emotion')
                                            ->options($emotionOptions)
                                            ->searchable()
                                            ->required(),
                                        Select::make('tts_default_emotion_en')
                                            ->label('Default English Emotion')
                                            ->options($emotionOptions)
                                            ->searchable()
                                            ->required(),
                                        Toggle::make(TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING)
                                            ->label("Start each member on their own country's dialect")
                                            ->helperText('A member in Saudi Arabia starts on Saudi, in Kuwait on Kuwaiti, in Egypt on Egyptian, and so on; a member anywhere else starts on Modern Standard Arabic. They can still pick any dialect. Off: everyone starts on the Default Arabic Dialect below.')
                                            ->live()
                                            ->columnSpanFull(),
                                        Select::make('tts_default_dialect_ar')
                                            ->label('Default Arabic Dialect')
                                            ->helperText(fn (Get $get): ?string => $get(TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING) ? "While the switch above is on, the studio, the demo, the dub studio and the browser extension start on the member's country's dialect instead; the developer API still uses this one." : null)
                                            ->options(['' => 'Auto-detect'] + $arabicDialectOptions)
                                            ->searchable(),
                                        Select::make('tts_default_dialect_en')
                                            ->label('Default English Dialect')
                                            ->options(['' => 'Auto-detect'] + $englishDialectOptions)
                                            ->searchable(),
                                    ]),
                            ]),
                        Tab::make('Custom Studio Catalogs')
                            ->schema([
                                Section::make('Custom Studio Catalogs')
                                    ->description('Add custom options and optional Gemini instruction prompts.')
                                    ->schema([
                                        Repeater::make('tts_performance_styles_catalog')
                                            ->label('Custom Performance Styles')
                                            ->schema($this->styleCatalogRowSchema())
                                            ->default([])
                                            ->collapsed()
                                            ->reorderableWithButtons()
                                            ->itemLabel(fn (array $state): ?string => $state['value'] ?? null)
                                            ->addActionLabel('Add performance style'),
                                        Repeater::make('tts_emotions_catalog')
                                            ->label('Custom Emotions')
                                            ->schema($this->emotionCatalogRowSchema())
                                            ->default([])
                                            ->collapsed()
                                            ->reorderableWithButtons()
                                            ->itemLabel(fn (array $state): ?string => $state['value'] ?? null)
                                            ->addActionLabel('Add emotion'),
                                        Repeater::make('tts_dialects_catalog_ar')
                                            ->label('Custom Arabic Dialects')
                                            ->schema($this->catalogRowSchema())
                                            ->default([])
                                            ->collapsed()
                                            ->reorderableWithButtons()
                                            ->itemLabel(fn (array $state): ?string => $state['value'] ?? null)
                                            ->addActionLabel('Add Arabic dialect'),
                                        Repeater::make('tts_dialects_catalog_en')
                                            ->label('Custom English Dialects')
                                            ->schema($this->catalogRowSchema())
                                            ->default([])
                                            ->collapsed()
                                            ->reorderableWithButtons()
                                            ->itemLabel(fn (array $state): ?string => $state['value'] ?? null)
                                            ->addActionLabel('Add English dialect'),
                                    ]),
                            ]),
                    ]),

                Section::make('API Keys Status')
                    ->description('Manage API keys in the dedicated Gemini API Keys page.')
                    ->schema([
                        Placeholder::make('keys_info')
                            ->content(function () {
                                $stats = app(GeminiKeyManager::class)->getAggregateStats();

                                return "🔑 {$stats['total_keys']} API keys configured, {$stats['available_keys']} available now";
                            }),
                        Actions::make([
                            Action::make('manage_keys')
                                ->label('Manage Gemini API Keys')
                                ->icon('heroicon-o-key')
                                ->url(fn () => route('filament.admin.pages.gemini-keys'))
                                ->openUrlInNewTab(),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $group = 'tts';

        // Save scalar settings
        $scalarKeys = [
            'tts_mode',
            SpeechText::SETTING,
            Pronunciations::SETTING,
            Pronunciations::MEMBERS_SETTING,
            TextContentCheck::ENABLED_SETTING,
            AutoReadings::SETTING,
            AutoReadings::MEMBERS_SETTING,
            StandardVoiceEngine::SETTING_KEY,
            'gemini_default_voice',
            'gemini_timeout_seconds',
            'tts_default_voice_ar',
            'tts_default_voice_en',
            'tts_default_performance_style_ar',
            'tts_default_performance_style_en',
            'tts_default_emotion_ar',
            'tts_default_emotion_en',
            'tts_default_dialect_ar',
            'tts_default_dialect_en',
            TtsStudioConfig::DIALECT_BY_COUNTRY_SETTING,
        ];

        foreach ($scalarKeys as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key];
                SiteSetting::set($key, is_bool($value) ? ($value ? '1' : '0') : (string) $value, $group);
            }
        }

        $jsonCatalogKeys = [
            'tts_performance_styles_catalog',
            'tts_emotions_catalog',
            'tts_dialects_catalog_ar',
            'tts_dialects_catalog_en',
        ];

        foreach ($jsonCatalogKeys as $key) {
            $rows = $data[$key] ?? [];
            SiteSetting::set($key, json_encode(is_array($rows) ? array_values($rows) : [], JSON_UNESCAPED_UNICODE), $group);
        }

        SiteSetting::flushGroupCache($group);

        Notification::make()
            ->title('TTS settings saved')
            ->success()
            ->send();
    }

    /**
     * Get real-time usage statistics for the dashboard.
     */
    public function getUsageStats(): array
    {
        return app(GeminiKeyManager::class)->getAggregateStats();
    }

    /**
     * Reset today's usage counters (admin action).
     */
    public function resetCounters(): void
    {
        app(GeminiKeyManager::class)->resetAllCounters();

        Notification::make()
            ->title('Usage counters reset')
            ->body('All Gemini API key counters have been reset.')
            ->success()
            ->send();
    }

    /**
     * @return array<int, Component>
     */
    private function catalogRowSchema(): array
    {
        return [
            TextInput::make('value')
                ->label('Value')
                ->required()
                ->helperText('Slug/code (letters, numbers, underscore, dash). Examples: confident_plus, ar-EG')
                ->regex('/^[A-Za-z0-9_-]+$/')
                ->maxLength(50),
            TextInput::make('label')
                ->label('Label (EN)')
                ->required()
                ->maxLength(120),
            TextInput::make('label_ar')
                ->label('Label (AR)')
                ->maxLength(120),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function styleCatalogRowSchema(): array
    {
        $base = $this->catalogRowSchema();
        $base[] = Textarea::make('instruction_en')
            ->label('Instruction Prompt (EN)')
            ->rows(3)
            ->maxLength(2000)
            ->helperText('Optional detailed instruction used by Gemini for this style when custom prompt is empty.');
        $base[] = Textarea::make('instruction_ar')
            ->label('Instruction Prompt (AR)')
            ->rows(3)
            ->maxLength(2000)
            ->helperText('Arabic variant of instruction prompt (optional).');

        return $base;
    }

    /**
     * @return array<int, Component>
     */
    private function emotionCatalogRowSchema(): array
    {
        $base = $this->catalogRowSchema();
        $base[] = Textarea::make('instruction_en')
            ->label('Instruction Prompt (EN)')
            ->rows(3)
            ->maxLength(2000)
            ->helperText('Optional detailed instruction used by Gemini for this emotion when custom prompt is empty.');
        $base[] = Textarea::make('instruction_ar')
            ->label('Instruction Prompt (AR)')
            ->rows(3)
            ->maxLength(2000)
            ->helperText('Arabic variant of instruction prompt (optional).');

        return $base;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function decodeJsonCatalogSetting(string $key): array
    {
        $raw = SiteSetting::get($key, '');
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function resolveStoredOrFallbackDefaultVoice(string $language): string
    {
        $language = strtolower(trim($language)) === 'en' ? 'en' : 'ar';
        $stored = trim((string) SiteSetting::get("tts_default_voice_{$language}", ''));
        if ($stored !== '') {
            return $stored;
        }

        $preferredProvider = VoiceCatalog::preferredProviderForTier(VoiceTier::HD);

        return VoiceCatalog::defaultForLanguageAndProvider($language, VoiceTier::HD, $preferredProvider);
    }

    /**
     * @return array<string, string>
     */
    private function voiceOptionsForLanguage(string $language): array
    {
        $language = strtolower(trim($language)) === 'en' ? 'en' : 'ar';

        return Voice::query()
            ->where('is_active', true)
            ->where('language', $language)
            ->orderBy('provider')
            ->orderBy('tier')
            ->orderBy('display_name')
            ->get(['internal_voice_id', 'display_name', 'provider', 'tier'])
            ->mapWithKeys(function (Voice $voice): array {
                $provider = trim((string) $voice->provider);
                $tier = VoiceTier::label((string) $voice->tier);
                $label = trim((string) $voice->display_name) !== ''
                    ? (string) $voice->display_name
                    : (string) $voice->internal_voice_id;

                return [
                    (string) $voice->internal_voice_id => "{$label} ({$provider}, {$tier})",
                ];
            })
            ->all();
    }
}
