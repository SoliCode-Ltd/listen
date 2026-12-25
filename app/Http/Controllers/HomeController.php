<?php

namespace App\Http\Controllers;

use App\Exceptions\TranslationFailedException;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\VoiceSample;
use App\Rules\DoesNotContainProfanity;
use App\Rules\PassesContentCheck;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Billing\CharPackService;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\TrialEligibilityService;
use App\Services\BlockedGenerationLogger;
use App\Services\ContentSafety\TextContentCheck;
use App\Services\DemoFraudService;
use App\Services\DemoLinkedAccounts;
use App\Services\DemoSamePerson;
use App\Services\GenerationErrorRecorder;
use App\Services\LocalizedPricingService;
use App\Services\PlanAccessService;
use App\Services\ProfanityFilter;
use App\Services\Referral\DemoRewardLedgerService;
use App\Services\Referral\ReferralQualificationService;
use App\Services\TranslationService;
use App\Services\Tts\TtsRoutingService;
use App\Services\TtsService;
use App\Services\VoiceDesignService;
use App\Support\Agents\DemoAgent;
use App\Support\AudioDuration;
use App\Support\AudioEffects;
use App\Support\AudioUrl;
use App\Support\DemoAllowance;
use App\Support\DemoOffer;
use App\Support\DialogueScript;
use App\Support\DialogueSpeakers;
use App\Support\DiscountTerms;
use App\Support\EmailVerification;
use App\Support\FreeAllowance;
use App\Support\GeminiSpend;
use App\Support\GeminiVocalTags;
use App\Support\HeroCast;
use App\Support\InApp\InApp;
use App\Support\KeepWords;
use App\Support\LongFormSamples;
use App\Support\PlanPricingLines;
use App\Support\SeoClaudePage;
use App\Support\SeoComparePages;
use App\Support\SeoDialectPages;
use App\Support\SeoEnglishPages;
use App\Support\SeoFeaturePages;
use App\Support\SeoGuides;
use App\Support\SeoHelper;
use App\Support\SeoWhatsAppPage;
use App\Support\SpeakerAvatar;
use App\Support\SpeakerVoices;
use App\Support\SpeechLanguages;
use App\Support\SpeechText;
use App\Support\Transcription\TranscriptionAccess;
use App\Support\Transcription\TranscriptionPresenter;
use App\Support\TtsStudioConfig;
use App\Support\UsageEstimator;
use App\Support\VersionedAsset;
use App\Support\VideoDubbing;
use App\Support\VoiceCatalog;
use App\Support\VoiceDesign;
use App\Support\VoiceFlag;
use App\Support\VoicePreviews;
use App\Support\VoiceTier;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HomeController extends Controller
{
    private const DEMO_DEVICE_COOKIE = 'listen_demo_device';

    private const DEMO_QUOTA_LOCK = 'demo:quota:lock';

    // A request that dies mid-generation must not hold its chars forever.
    private const DEMO_PENDING_TTL_SECONDS = 600;

    /** On the request: what it holds while its voice is made, [the free allowance's characters, invitation characters]. */
    private const HELD_DEMO_CHARS = 'held_demo_chars';

    public function __construct(
        private readonly PlanAccessService $planAccessService,
        private readonly LocalizedPricingService $localizedPricingService,
        private readonly TtsRoutingService $ttsRoutingService,
    ) {}

    public function index()
    {
        $isArabicLocale = $this->sampleLanguageForLocale(app()->getLocale()) === 'ar';
        $environmentSamples = $this->environmentSamples($isArabicLocale ? 'ar' : 'en');

        return view('landing', [
            'countryContext' => $this->localizedPricingService->resolveCountryContext(request()),
            'trialPromo' => app(TrialEligibilityService::class)->promoFor(request()->user()),
            'environmentSamples' => $environmentSamples,
            'voiceTour' => $this->voiceTour($isArabicLocale ? 'ar' : 'en', $environmentSamples),
        ] + $this->homeShowcase($isArabicLocale));
    }

    /**
     * The homepage tour: one orb for each kind of voice Listen makes, each with
     * a real sample to hear, all in the page language: Arabic dialects on Arabic
     * pages, English accents on English pages. A voice designed from a sentence
     * joins them while the public pages show Voice Design.
     *
     * @param  array<int, array<string, string>>  $environments
     * @return array<int, array{key: string, src: string, more: string, orb?: string}>
     */
    private function voiceTour(string $language, array $environments): array
    {
        $samples = Cache::remember('home_voice_tour:v1', 300, fn (): array => VoiceSample::query()
            ->active()
            ->whereIn('category', ['hero', 'dialogue'])
            ->where('provider', 'gemini')
            ->orderByDesc('is_featured')
            ->ordered()
            ->get()
            ->filter(fn (VoiceSample $sample): bool => trim((string) $sample->audio_path) !== '')
            ->map(fn (VoiceSample $sample): array => [
                'language' => (string) $sample->language,
                'category' => (string) $sample->category,
                'emotion' => strtolower(trim((string) $sample->emotion)),
                'url' => $this->resolveSampleAudioUrl($sample->audio_path, (string) $sample->language),
            ])
            ->values()
            ->all());
        // The first sample that fits, trying the preferred deliveries in order, then any.
        $pick = function (string $lang, string $category, array $emotions) use ($samples): string {
            $fits = array_values(array_filter($samples, fn (array $s): bool => $s['language'] === $lang && $s['category'] === $category));
            foreach ($emotions as $emotion) {
                foreach ($fits as $sample) {
                    if ($sample['emotion'] === $emotion) {
                        return (string) $sample['url'];
                    }
                }
            }

            return (string) ($fits[0]['url'] ?? '');
        };
        $samplesPage = route('samples');
        $everyday = ['friendly', 'warm', 'conversational', 'confident'];
        // A voice designed from one sentence: the Evil Ogre, and on Arabic pages his cousin the Desert Ghoul.
        $designed = collect($this->designedVoices($language))->firstWhere('key', $language === 'ar' ? 'desert_ghoul' : 'evil_ogre');

        return array_values(array_filter([
            $language === 'ar'
                ? ['key' => 'arabic', 'src' => $pick('ar', 'hero', $everyday), 'more' => $samplesPage.'#arabic-dialects']
                : ['key' => 'english', 'src' => $pick('en', 'hero', $everyday), 'more' => $samplesPage.'#english-accents'],
            ['key' => 'emotions', 'src' => $pick($language, 'hero', ['excited', 'dramatic', 'happy', 'playful']), 'more' => $samplesPage.'#moods'],
            ['key' => 'dialogue', 'src' => $pick($language, 'dialogue', ['comedy', 'conversational', 'friendly']), 'more' => $samplesPage.'#conversations'],
            ['key' => 'places', 'src' => $this->environmentMorph($language) ?: (string) ($environments[0]['place_url'] ?? ''), 'more' => $samplesPage.'#sound-environments'],
            $designed ? ['key' => 'designed', 'orb' => 'teams', 'src' => (string) $designed['clip'], 'more' => $samplesPage.'#designed-voices'] : null,
        ]));
    }

    /**
     * Voice Design's example characters in the page's language, each designed from a description
     * and saying its own line (public/audio/voice-design/examples), while the public pages show
     * Voice Design (VoiceDesign::shownOnSite).
     *
     * @return list<array<string, mixed>>
     */
    private function designedVoices(string $language): array
    {
        if (! VoiceDesign::shownOnSite(request()->user())) {
            return [];
        }

        return array_values(array_filter(VoiceDesign::examples($language), fn (array $example): bool => $example['language'] === $language && $example['clip'] !== null));
    }

    /**
     * The homepage sound environments: the same voice clean and placed in its
     * environment, in the page language, only for clips that are on disk.
     *
     * @return array<int, array<string, string>>
     */
    private function environmentSamples(string $language): array
    {
        $samples = (require database_path('seeders/data/environment_samples.php'))['samples'];
        $arabic = $language === 'ar';
        $out = [];
        foreach ($samples as $sample) {
            $place = 'audio/environments/'.$sample['slug'].'.mp3';
            $clean = 'audio/environments/clean/'.$sample['slug'].'.mp3';
            if ($sample['language'] !== $language || ! is_file(public_path($place)) || ! is_file(public_path($clean))) {
                continue;
            }
            $out[] = [
                'id' => $sample['slug'],
                'effect' => $sample['effect'],
                'place' => AudioEffects::label($sample['effect'], $arabic),
                'about' => (string) (AudioEffects::forPicker($arabic)[$sample['effect']]['d'] ?? ''),
                'scene' => $sample['scene'],
                'speaker' => $sample['speaker'],
                'text' => $sample['text'],
                'language' => $sample['language'],
                'place_url' => asset($place).'?v='.filemtime(public_path($place)),
                'clean_url' => asset($clean).'?v='.filemtime(public_path($clean)),
            ];
        }

        return $out;
    }

    /**
     * The sound environments' "before and after": the voice starts clean, then
     * moves into the cave mid-sentence (scripts/tts/environment_morph.py).
     */
    private function environmentMorph(string $language): string
    {
        $path = 'audio/environments/morph/env-'.$language.'-cave.mp3';

        return is_file(public_path($path)) ? asset($path).'?v='.filemtime(public_path($path)) : '';
    }

    /**
     * Homepage voice samples in the page language only: Arabic dialects on
     * Arabic pages, English accents on English pages. The gallery holds up
     * to the admin limit; the dialogues follow it.
     *
     * @return array{showcaseVoices: array<int, array<string, mixed>>, showcaseDialogues: array<int, array<string, mixed>>}
     */
    private function homeShowcase(bool $isArabicLocale): array
    {
        $language = $isArabicLocale ? 'ar' : 'en';
        $limit = $this->landingVoiceSampleLimit();

        return Cache::remember('home_showcase:'.$language.':'.$limit, 300, function () use ($isArabicLocale, $language, $limit): array {
            $samples = VoiceSample::query()
                ->active()
                ->whereIn('category', ['hero', 'dialogue'])
                ->where('language', $language)
                ->orderByDesc('is_featured')
                ->ordered()
                ->get()
                ->filter(fn (VoiceSample $sample): bool => trim((string) $sample->audio_path) !== '');

            return [
                'showcaseVoices' => $samples
                    ->filter(fn (VoiceSample $sample): bool => $sample->category === 'hero' && (bool) $sample->show_in_showcase)
                    ->take($limit)
                    ->map(fn (VoiceSample $sample): array => $this->showcaseCard($sample, $isArabicLocale))
                    ->values()
                    ->all(),
                'showcaseDialogues' => $samples
                    ->where('category', 'dialogue')
                    ->map(fn (VoiceSample $sample): array => $this->showcaseCard($sample, $isArabicLocale))
                    ->values()
                    ->all(),
            ];
        });
    }

    /**
     * Every sample made with the latest voices, on one page: the hero cast on
     * the stage, Arabic dialects, English accents, moods, dialogues and sound
     * environments, in both languages, labelled in the page language.
     */
    public function samplesPage()
    {
        $language = app()->getLocale() === 'ar' ? 'ar' : 'en';
        $data = $this->samplesPageData($language);

        return view('samples', $data + [
            'environments' => $this->environmentSamples($language),
            'longReads' => LongFormSamples::forPage($language),
            'designedVoices' => $this->designedVoices($language),
        ]);
    }

    /**
     * The samples page's voices in one language (each speaker once, in their own dialect or
     * accent), for the page a shared voice's link opens ("More voices").
     *
     * @return array<int, array<string, mixed>>
     */
    public function sampleVoices(string $language): array
    {
        return $this->samplesPageData($language === 'ar' ? 'ar' : 'en')['voices'];
    }

    /** @return array{voices: array, moodVoices: array, dialogues: array, stageCast: array} */
    private function samplesPageData(string $language): array
    {
        $isArabicLocale = $language === 'ar';

        // Each page holds its own language: Arabic samples on the Arabic page, English on the English one.
        // The key names the data's shape, so a deploy never reads a copy cached by older code.
        return Cache::remember('samples_page:v4:'.$language, 300, function () use ($isArabicLocale, $language): array {
            $cards = VoiceSample::query()
                ->active()
                ->whereIn('category', ['hero', 'dialogue'])
                ->where('language', $language)
                // Made by the latest voices (imported by tts:showcase); older recordings stay off this page.
                ->where('provider', 'gemini')
                ->orderByDesc('is_featured')
                ->ordered()
                ->get()
                ->filter(fn (VoiceSample $sample): bool => trim((string) $sample->audio_path) !== '')
                ->map(fn (VoiceSample $sample): array => $this->showcaseCard($sample, $isArabicLocale));
            $showcase = $cards->where('kind', 'single')->values()->all();
            $singles = $this->samplesVoiceCards($showcase, $language, $isArabicLocale);

            return [
                'voices' => $singles,
                'moodVoices' => array_values(array_filter($singles, fn (array $card): bool => $card['emotion'] !== '')),
                'dialogues' => $cards->where('kind', 'dialogue')->values()->all(),
                'stageCast' => $this->samplesStageCast($showcase, $language),
            ];
        });
    }

    /**
     * The samples page's voices: every speaker once, in their own dialect or accent
     * (the one their avatar and voice library preview speak), so every dialect is
     * heard. A homepage sample in that dialect is used, else the speaker's preview; a
     * speaker with no preview keeps their first homepage sample. Homepage samples in
     * another dialect stay on the homepage and the stage.
     *
     * @param  array<int, array<string, mixed>>  $showcase  the homepage's single-voice samples
     * @return array<int, array<string, mixed>>
     */
    private function samplesVoiceCards(array $showcase, string $language, bool $isArabicLocale): array
    {
        $previews = [];
        foreach ($this->samplesPreviewCards($language, $isArabicLocale) as $card) {
            $previews[$card['avatar'] ?: mb_strtolower($card['speaker'])] = $card;
        }
        $cards = [];
        foreach ($showcase as $card) {
            $key = $card['avatar'] ?: mb_strtolower($card['speaker']);
            $own = $previews[$key] ?? null;
            if (isset($cards[$key]) || ($own !== null && $own['dialect'] !== $card['dialect'])) {
                continue;
            }
            $cards[$key] = $card;
        }

        // The page shows twelve at a time: take turns between the regions, so the first
        // twelve already span the map (Egypt, the first market, then the Gulf ...).
        $order = $language === 'ar'
            ? ['nile', 'gulf', 'levant', 'maghreb', 'iraq_yemen', 'fusha']
            : ['americas', 'uk_ie', 'asia_pacific', 'africa', 'other', 'languages'];
        $byRegion = array_fill_keys($order, []);
        foreach ($cards + $previews as $card) {
            $byRegion[$card['region']][] = $card;
        }
        $mixed = [];
        for ($turn = 0; $byRegion !== []; $turn++) {
            foreach ($byRegion as $region => $list) {
                if (! isset($list[$turn])) {
                    unset($byRegion[$region]);

                    continue;
                }
                $mixed[] = $list[$turn];
            }
        }

        return $mixed;
    }

    /**
     * The voice library's previews (the speakers' own ten-second lines) as cards for
     * the samples page, in its language, with their titles and moods from
     * voice_preview_cards.php. Speakers whose line is in another language (French,
     * Japanese ...) are grouped as "other languages".
     *
     * @return array<int, array<string, mixed>>
     */
    private function samplesPreviewCards(string $language, bool $isArabicLocale): array
    {
        $speakers = [];
        foreach (SpeakerVoices::all() as $id => $speaker) {
            $speakers[SpeakerAvatar::slug($speaker['name'], substr($id, 0, 2))] = $speaker;
        }
        $titles = (require database_path('seeders/data/voice_preview_cards.php'))['cards'];

        $cards = [];
        foreach (VoicePreviews::lines() as $slug => $line) {
            $speaker = $speakers[$slug] ?? null;
            if (! str_starts_with($slug, $language.'-') || $speaker === null || ! isset($titles[$slug])) {
                continue;
            }
            $preview = VoicePreviews::find($speaker['name'], $language);
            $avatar = SpeakerAvatar::url($speaker['name'], $language);
            if ($preview === null) {
                continue;
            }
            $dialect = (string) $line['dialect'];
            $female = $speaker['gender'] === 'female';
            [$title, $mood] = $titles[$slug];
            $cards[] = [
                'id' => crc32($slug),
                'slug' => $slug,
                'kind' => 'single',
                'emotion' => $mood,
                'title' => $title,
                'language' => (string) $line['language'],
                'dialect' => $dialect,
                'region' => isset(VoicePreviews::NATIVE[$dialect]) ? 'languages' : VoiceFlag::region($dialect),
                'dialect_label' => VoicePreviews::label($dialect, $isArabicLocale, $female),
                'flag' => VoiceFlag::url($dialect),
                'speaker' => $isArabicLocale ? VoiceCatalog::arabicName($speaker['name']) : $speaker['name'],
                'avatar' => $avatar,
                'gender' => (string) $speaker['gender'],
                'speakers' => [],
                'turns' => [],
                // Vocal tags such as <laugh> are performed, not shown.
                'text' => trim((string) preg_replace('/\s*<[^<>\n]{1,24}>\s*/u', ' ', (string) $line['text'])),
                'audio_url' => $preview['url'],
                'duration' => 0,
            ];
        }

        return $cards;
    }

    /**
     * The voices the samples page plays one after another: other speakers than the homepage
     * hero's, one region at a time so the run moves around the map, each with when its
     * words are spoken (made by scripts/tts/word_timing.py). A voice without measured
     * times is left out.
     *
     * @param  array<int, array<string, mixed>>  $voices
     * @return array<int, array<string, mixed>>
     */
    private function samplesStageCast(array $voices, string $language, int $limit = 8): array
    {
        $heroNames = [];
        foreach (HeroCast::CAST[$language] ?? [] as $person) {
            $heroNames[] = mb_strtolower($person['name']);
            $heroNames[] = mb_strtolower($person['name_ar'] ?? $person['name']);
        }
        $file = database_path('seeders/data/showcase_word_times.json');
        $times = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];

        $byRegion = [];
        foreach ($voices as $voice) {
            $words = preg_split('/\s+/u', trim($voice['text'])) ?: [];
            $voiceTimes = $times[$voice['slug']] ?? null;
            if (! $voice['avatar'] || in_array(mb_strtolower($voice['speaker']), $heroNames, true)
                || ! is_array($voiceTimes) || count($voiceTimes) !== count($words)) {
                continue;
            }
            $byRegion[$voice['region']][] = [
                'name' => $voice['speaker'],
                'language' => $voice['language'],
                'avatar' => $voice['avatar'],
                'flag' => $voice['flag'],
                'dialect_label' => $voice['dialect_label'],
                'line' => $voice['text'],
                'audio' => $voice['audio_url'],
                'times' => $voiceTimes,
            ];
        }

        // Each region opens with its shortest line, and the formal Modern Standard Arabic
        // narrations come last, so the run starts lively.
        foreach ($byRegion as $region => $list) {
            usort($list, fn (array $a, array $b): int => mb_strlen($a['line']) <=> mb_strlen($b['line']));
            $byRegion[$region] = $list;
        }
        if (isset($byRegion['fusha'])) {
            $fusha = $byRegion['fusha'];
            unset($byRegion['fusha']);
            $byRegion['fusha'] = $fusha;
        }

        // One clip per speaker: two speakers with the same name share an avatar.
        $cast = [];
        $named = [];
        while (count($cast) < $limit && $byRegion !== []) {
            foreach ($byRegion as $region => $list) {
                while ($list !== [] && isset($named[mb_strtolower($list[0]['name'])])) {
                    array_shift($list);
                }
                if ($list !== []) {
                    $person = array_shift($list);
                    $named[mb_strtolower($person['name'])] = true;
                    $cast[] = $person;
                }
                $byRegion[$region] = $list;
                if ($list === []) {
                    unset($byRegion[$region]);
                }
                if (count($cast) >= $limit) {
                    break;
                }
            }
        }

        return $cast;
    }

    public function pricingPage(Request $request)
    {
        $activePlanSlug = null;
        $activeCycle = null;
        $planChange = null;
        $withoutOffer = [];
        if ($request->user()) {
            $activePlan = $this->planAccessService->resolveActivePlanForUserId((int) $request->user()->id);
            $activePlanSlug = (string) ($activePlan?->slug ?? 'free');
            // The member's own plan offers the cycle they don't have; a lower plan already
            // booked for the renewal says when it starts (App\Services\Billing\PlanChanges).
            $planChanges = app(PlanChanges::class);
            if ($activePlan && (int) $activePlan->price_cents > 0 && ! $activePlan->isPack()) {
                $activeCycle = $planChanges->currentCycle($request->user());
            }
            // A move down pays the lower plan's full price: those cards show no offer.
            $withoutOffer = $planChanges->plansWithoutOffer($request->user());
            $scheduled = $planChanges->scheduledFor($request->user());
            if ($scheduled && $scheduled->toPlan) {
                $planChange = [
                    'slug' => (string) $scheduled->toPlan->slug,
                    'cycle' => (string) $scheduled->billing_cycle,
                    'date' => $planChanges->date($scheduled->starts_at, app()->getLocale()),
                ];
            }
        }

        // Once per page: a visitor's country can take a few seconds to look up.
        $countryContext = $this->localizedPricingService->resolveCountryContext($request);

        return view('pricing', [
            'pricingPlans' => $this->pricingPlans($countryContext, $withoutOffer),
            'activePlanSlug' => $activePlanSlug,
            'activeCycle' => $activeCycle,
            'planChange' => $planChange,
            'countryContext' => $countryContext,
            'yearlyDiscountPercent' => SiteSetting::yearlyDiscountPercent(),
            'trialPromo' => app(TrialEligibilityService::class)->promoFor($request->user()),
        ]);
    }

    public function startFreeTrial(Request $request)
    {
        $trials = app(TrialEligibilityService::class);
        // With trials switched off there is no trial to start: the plans page says so,
        // instead of a sign-up that ends at the paid checkout.
        if (! $trials->enabled()) {
            return redirect()->route('pricing')->with('notice', __('ui.backend.trial_disabled'));
        }

        $cycle = $request->query('billing_cycle') === 'yearly' ? 'yearly' : 'monthly';
        $query = ['billing_cycle' => $cycle, 'payment_method' => 'stripe'];
        $plan = $trials->trialPlan((string) $request->query('plan', ''), $cycle);
        if ($plan) {
            $query = ['plan' => $plan->slug] + $query;
        }
        $billingUrl = route('billing.page', $query);

        if ($request->user()) {
            return redirect()->to($billingUrl);
        }

        $request->session()->put('url.intended', $billingUrl);

        return redirect()->route('register');
    }

    public function seoLandingPage(Request $request, string $page)
    {
        if (! in_array($page, ['ai_text_to_speech', 'ai_voice_generator', 'text_to_speech_arabic', 'text_to_speech'], true)) {
            abort(404);
        }

        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = $this->seoLandingContent($page, $locale);

        return view('seo.landing-page', [
            'page' => $page,
            'pageContent' => $content,
            'faqItems' => $content['faqs'] ?? [],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
            'samples' => $this->seoSamples($page === 'ai_voice_generator' ? 'generator' : ($page === 'text_to_speech_arabic' ? 'arabic' : 'general'), $locale),
        ]);
    }

    public function dialectHubPage(Request $request)
    {
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoDialectPages::hubContent($locale);

        return view('seo.landing-page', [
            'page' => SeoDialectPages::HUB_PAGE,
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
            'dialectGroups' => SeoDialectPages::hubGroups($locale),
            'samples' => $this->seoSamples('arabic', $locale),
        ]);
    }

    public function accentHubPage(Request $request)
    {
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoEnglishPages::hubContent($locale);

        return view('seo.landing-page', [
            'page' => SeoEnglishPages::HUB_PAGE,
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
            'dialectGroups' => SeoEnglishPages::hubGroups($locale),
            'samples' => $this->seoSamples('english', $locale),
        ]);
    }

    public function accentPage(Request $request, string $accent)
    {
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoEnglishPages::content($accent, $locale);

        return view('seo.landing-page', [
            'page' => SeoEnglishPages::pageKey($accent),
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
            'samples' => $this->seoSamples('codes', $locale, ['language' => 'en', 'codes' => array_column(SeoEnglishPages::accents($accent), 'code')]),
            'currentAccent' => $accent,
        ]);
    }

    public function dialectRegionPage(Request $request, string $region)
    {
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoDialectPages::regionContent($region, $locale);

        return view('seo.landing-page', [
            'page' => SeoDialectPages::regionPageKey($region),
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
            'dialectGroups' => SeoDialectPages::regionGroups($region, $locale),
            'samples' => $this->seoSamples('codes', $locale, ['language' => 'ar', 'spread' => true, 'codes' => array_merge(...array_map(
                fn (string $country): array => array_column(SeoDialectPages::accents($country), 'code'),
                SeoDialectPages::regionCountrySlugs($region)
            ))]),
            'currentRegion' => $region,
        ]);
    }

    /** A studio feature's own page; not found while no plan on sale includes the feature. */
    public function featurePage(Request $request, string $feature)
    {
        abort_unless(SeoFeaturePages::available($feature), 404);
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoFeaturePages::content($feature, $locale);

        return view('seo.landing-page', [
            'page' => SeoFeaturePages::pageKey($feature),
            'pageContent' => $content,
            'faqItems' => $content['faqs'] ?? [],
            'ctaPrimaryUrl' => $request->user()
                ? route('dashboard').match ($feature) {
                    'speech-to-text' => '#transcribeSection',
                    'voice-design' => '#voiceDesignSection',
                    default => '',
                }
                : route('register'),
            // Speech to text has no voices to play: the page is its words alone.
            'samples' => $feature === 'speech-to-text' ? null : $this->seoSamples(match ($feature) {
                'two-voice-dialogue' => 'dialogue',
                'voice-cloning' => 'cloning',
                'voice-design' => 'design',
                'text-to-speech-pronunciation' => 'pronunciation',
                default => 'emotions',
            }, $locale),
            'currentFeature' => $feature,
        ]);
    }

    /**
     * Listen's plans beside another company's (App\Support\SeoComparePages): shown only
     * while that company's figures were read recently.
     */
    public function comparePage(Request $request)
    {
        abort_unless(SeoComparePages::available(), 404);
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoComparePages::content($locale);

        return view('seo.compare', [
            'page' => SeoComparePages::PAGE,
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
        ]);
    }

    /**
     * Text to speech in Claude (App\Support\SeoClaudePage): shown only while the MCP server
     * runs here.
     */
    public function claudePage(Request $request)
    {
        abort_unless(SeoClaudePage::available(), 404);
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoClaudePage::content($locale);

        return view('seo.claude', [
            'page' => SeoClaudePage::PAGE,
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
        ]);
    }

    /**
     * An AI agent for WhatsApp (App\Support\SeoWhatsAppPage): shown only while any member can
     * connect a number of their own; otherwise it is not there.
     */
    public function whatsappPage(Request $request)
    {
        abort_unless(SeoWhatsAppPage::available(), 404);
        // Never inside the apps (CLAUDE.md), also where the app shows the site's other pages.
        if (InApp::active($request)) {
            return redirect()->to(InApp::homeUrl());
        }
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoWhatsAppPage::content($locale);

        return view('seo.whatsapp', [
            'page' => SeoWhatsAppPage::PAGE,
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('voice-agents.index') : route('register', ['next' => 'agents']),
        ]);
    }

    /** The list of guides (/guides). */
    public function guidesPage(Request $request)
    {
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';

        return view('seo.guides', [
            'page' => SeoGuides::HUB_PAGE,
            'guides' => SeoGuides::links($locale),
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
        ]);
    }

    /** One guide (/guides/{guide}): an article with steps, the studio's own recordings and a FAQ. */
    public function guidePage(Request $request, string $guide)
    {
        abort_unless(SeoGuides::exists($guide), 404);
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoGuides::content($guide, $locale);
        $dialect = SeoGuides::PAGES[$guide]['dialect'] ?? null;
        $kind = SeoGuides::PAGES[$guide]['samples'][0];

        return view('seo.guide', [
            'page' => SeoGuides::pageKey($guide),
            'guide' => $guide,
            'pageContent' => $content,
            'faqItems' => $content['faqs'] ?? [],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
            'samples' => $this->seoSamples($kind, $locale, $kind === 'codes' && $dialect
                ? ['language' => 'ar', 'codes' => array_column(SeoDialectPages::accents($dialect), 'code')]
                : []),
            'dialect' => $dialect,
            'otherGuides' => array_values(array_filter(SeoGuides::links($locale), fn (array $l): bool => $l['slug'] !== $guide)),
        ]);
    }

    public function dialectPage(Request $request, string $dialect)
    {
        $locale = str_starts_with(strtolower((string) app()->getLocale()), 'ar') ? 'ar' : 'en';
        $content = SeoDialectPages::content($dialect, $locale);

        return view('seo.landing-page', [
            'page' => SeoDialectPages::pageKey($dialect),
            'pageContent' => $content,
            'faqItems' => $content['faqs'],
            'ctaPrimaryUrl' => $request->user() ? route('dashboard') : route('register'),
            'samples' => $this->seoSamples('codes', $locale, ['language' => 'ar', 'codes' => array_column(SeoDialectPages::accents($dialect), 'code')]),
            'currentDialect' => $dialect,
        ]);
    }

    public function demoPage(Request $request)
    {
        $this->syncCurrentUserDeviceIdentity($request);

        $defaultTier = VoiceTier::HD;
        $defaultProvider = $this->demoPreferredProviderForTier($defaultTier);
        $defaultVoiceKeysByTier = [];

        foreach (VoiceTier::all() as $tier) {
            $provider = $this->demoPreferredProviderForTier($tier);
            $defaultVoiceKeysByTier[$tier] = [
                'ar' => (string) data_get(
                    VoiceCatalog::voiceMeta(VoiceCatalog::defaultForLanguageAndProvider('ar', $tier, $provider)),
                    'key',
                    ''
                ),
                'en' => (string) data_get(
                    VoiceCatalog::voiceMeta(VoiceCatalog::defaultForLanguageAndProvider('en', $tier, $provider)),
                    'key',
                    ''
                ),
            ];
        }

        $upgradePlanSlug = (string) (Plan::query()->subscriptionPlans()
            ->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->orderBy('price_cents')
            ->value('slug') ?? 'starter');

        // An account that must confirm its email first sees what to do, with a button for a new link, instead of Generate.
        $member = $request->user();
        $verifyEmail = EmailVerification::requiredForFreeUse($member)
            ? ['address' => (string) $member->email, 'sent' => EmailVerificationMailer::linkSentRecently($member)]
            : null;

        $response = response()->view('demo', [
            'verifyEmail' => $verifyEmail,
            'voiceCatalog' => $this->demoVoiceCatalog(),
            'defaultTier' => $defaultTier,
            'defaultVoiceAr' => VoiceCatalog::voiceMeta(VoiceCatalog::defaultForLanguageAndProvider('ar', $defaultTier, $defaultProvider)),
            'defaultVoiceEn' => VoiceCatalog::voiceMeta(VoiceCatalog::defaultForLanguageAndProvider('en', $defaultTier, $defaultProvider)),
            'defaultVoiceKeysByTier' => $defaultVoiceKeysByTier,
            'studioPerformanceStyles' => TtsStudioConfig::performanceStyleCatalog(),
            'studioEmotions' => TtsStudioConfig::emotionCatalog(),
            'studioDialectsByLanguage' => TtsStudioConfig::dialectCatalogByLanguage(),
            'studioDefaultsByLanguage' => [
                'ar' => [
                    'performance_style' => TtsStudioConfig::defaultPerformanceStyle('ar'),
                    'emotion' => TtsStudioConfig::defaultEmotion('ar'),
                    // The member's own country's dialect (App\Support\TtsStudioConfig::startingDialect).
                    'dialect' => TtsStudioConfig::startingDialect('ar', $member, $request),
                ],
                'en' => [
                    'performance_style' => TtsStudioConfig::defaultPerformanceStyle('en'),
                    'emotion' => TtsStudioConfig::defaultEmotion('en'),
                    'dialect' => TtsStudioConfig::defaultDialect('en'),
                ],
            ],
            'demoQuota' => $this->demoQuotaForPageLoad($request),
            'trialAllowanceChars' => $this->demoCharAllowance($request),
            'upgradePlanSlug' => $upgradePlanSlug,
            // Under a voice the demo has just made: the plan offer running now, if any.
            'demoOffer' => DemoOffer::current(),
            // Dub a video, beside the text studio: the free dub (App\Support\VideoDubbing).
            'dubStudio' => VideoDubbing::openTo($member) ? VideoDubbing::studio($member, $request) : null,
            // Voice Design, beside it too: one take from the demo's characters (App\Support\VoiceDesign).
            'voiceDesign' => VoiceDesign::openTo($member)
                ? VoiceDesign::studio($member, $this->planAccessService->resolveAccessPlanForUserId((int) $member->id), true)
                    + ['demo_used' => $this->usedDemoDesign($member, $request)]
                : null,
            // A Voice agent: a live call with a sample business's agent, from the free test seconds
            // (App\Support\Agents\DemoAgent).
            'demoAgent' => DemoAgent::openTo($member) ? DemoAgent::studio($member, app()->getLocale()) : null,
            // Speech to text, once it is public: the free try, one for each person (App\Support\Transcription\TranscriptionAccess).
            'transcribe' => rescue(fn () => TranscriptionAccess::openTo($member)
                ? TranscriptionPresenter::account($member, app()->getLocale() === 'ar') : null, null, false),
        ]);

        return $this->attachDemoDeviceCookie($request, $response);
    }

    public function demoQuota(Request $request)
    {
        $this->syncCurrentUserDeviceIdentity($request);

        return response()->json([
            'ok' => true,
            'quota' => $this->demoQuotaForClient($request),
        ]);
    }

    public function demo(Request $request)
    {
        $this->syncCurrentUserDeviceIdentity($request);
        $this->readTextAsCounted($request);

        try {
            $maxChars = $this->demoCharAllowance($request);
            $demoPlan = $this->planAccessService->freePlan();
            $defaultTier = $this->planAccessService->resolveTierForPlan($demoPlan);
            $requestedTier = VoiceTier::normalize((string) ($request->input('voice_tier') ?? $defaultTier));

            if (VoiceTier::normalize($requestedTier) === VoiceTier::HD) {
                $request->merge(TtsStudioConfig::withDefaultChoices($request->only(['performance_style', 'emotion']), $request->input('target_language')));
            }
            $this->ensureRequiredStudioSelections($requestedTier, [
                'performance_style' => $request->input('performance_style'),
                'emotion' => $request->input('emotion'),
            ]);
            $performanceStyleValues = TtsStudioConfig::performanceStyleValues();
            $emotionValues = TtsStudioConfig::emotionValues();

            $validated = $request->validate([
                'text' => ['bail', 'required', 'string', 'max:50000', new DoesNotContainProfanity(app(ProfanityFilter::class)), new PassesContentCheck(is_string($request->input('style_prompt')) ? $request->input('style_prompt') : null)],
                'target_language' => ['required', 'in:'.implode(',', SpeechLanguages::codes())],
                'translate' => ['nullable', 'boolean'],
                'voice_key' => ['nullable', 'string', 'max:60'],
                'voice_tier' => ['nullable', 'in:standard,hd'],
                // Studio parameters
                'dialect' => ['nullable', 'string', 'max:10'],
                'performance_style' => ['nullable', 'string', 'in:'.implode(',', $performanceStyleValues)],
                'style_prompt' => ['nullable', 'string', 'max:2000', new DoesNotContainProfanity(app(ProfanityFilter::class))],
                'emotion' => ['nullable', 'string', 'in:'.implode(',', $emotionValues)],
                'speed' => ['nullable', 'numeric', 'min:0.5', 'max:2.0'],
                'pitch' => ['nullable', 'numeric', 'min:-10', 'max:10'],
                'audio_effect' => ['nullable', 'string', 'in:'.implode(',', AudioEffects::keys())],
            ] + DialogueSpeakers::rules(), [
                'performance_style.in' => __('ui.backend.performance_style_invalid'),
                'emotion.in' => __('ui.backend.emotion_invalid'),
            ]);
            $tier = VoiceTier::normalize((string) ($validated['voice_tier'] ?? $defaultTier));
            if (SpeechLanguages::premiumOnly($validated['target_language']) && $tier !== VoiceTier::HD) {
                throw ValidationException::withMessages(['target_language' => __('ui.backend.dashboard_language_not_available_for_tier')]);
            }
            if ($validated['is_dialogue'] ?? false) {
                DialogueSpeakers::ensureUsable($tier, (array) ($validated['dialogue_speakers'] ?? []), (string) $validated['text'], 'text', $validated['target_language'], dialect: $validated['dialect'] ?? null);
            }
            $voiceName = $this->normalizeVoiceSelection(
                $validated['target_language'],
                $validated['voice_key'] ?? null,
                $tier,
            );

            $text = trim($validated['text']);
            // Moods and sounds go with words: a script of tags alone has nothing to speak.
            if (! GeminiVocalTags::hasWords($text)) {
                throw ValidationException::withMessages(['text' => __('ui.backend.dashboard_text_needs_words')]);
            }
            $sourceLanguage = DialogueSpeakers::language($text, ($validated['is_dialogue'] ?? false) ? ($validated['dialogue_speakers'] ?? null) : null);
            $estimate = UsageEstimator::estimate($text);
            if ($estimate['chars'] > $maxChars) {
                throw ValidationException::withMessages([
                    'text' => $this->demoLimitExceededMessage($request, $maxChars),
                ]);
            }

            $quota = $this->enforceDemoPolicy($request, $estimate['chars'], false, false);

            return response()->json([
                'ok' => true,
                'message' => __('ui.backend.demo_setup_validated'),
                'source_language' => $sourceLanguage,
                'target_language' => $validated['target_language'],
                'translate' => (bool) ($validated['translate'] ?? false),
                'translate_note' => (bool) ($validated['translate'] ?? false)
                    ? __('ui.backend.demo_translate_note_before')
                    : __('ui.backend.demo_translate_note_as_is'),
                'voice' => VoiceCatalog::voiceMeta($voiceName),
                'voice_tier' => $tier,
                'voice_tier_label' => VoiceTier::label($tier),
                'estimated_chars' => $estimate['chars'],
                'estimated_seconds' => $estimate['seconds'],
                'estimated_minutes' => $estimate['minutes'],
                'quota' => $quota,
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $firstError = '';
            foreach ($errors as $messages) {
                if (is_array($messages) && isset($messages[0]) && is_string($messages[0])) {
                    $firstError = trim($messages[0]);
                    if ($firstError !== '') {
                        break;
                    }
                }
            }

            return response()->json([
                'ok' => false,
                'message' => $firstError !== '' ? $firstError : __('ui.backend.request_validation_failed'),
                'errors' => $errors,
                'quota' => $this->demoQuotaForClient($request),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Demo validation failed unexpectedly.', [
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => __('ui.backend.request_validation_failed'),
                'quota' => $this->demoQuotaForClient($request),
            ], 422);
        }
    }

    public function preview(
        Request $request,
        TranslationService $translationService,
        TtsService $ttsService,
    ) {
        $this->refuseBrokenText($request);
        $this->syncCurrentUserDeviceIdentity($request);
        $this->readTextAsCounted($request);

        $maxChars = $this->demoCharAllowance($request);
        $demoPlan = $this->planAccessService->freePlan();
        $defaultTier = $this->planAccessService->resolveTierForPlan($demoPlan);
        $requestedTier = VoiceTier::normalize((string) ($request->input('voice_tier') ?? $defaultTier));

        // Which choices were left on "Default", so reusing this voice in the studio brings back "Default".
        $onDefault = null;
        if (VoiceTier::normalize($requestedTier) === VoiceTier::HD) {
            $onDefault = TtsStudioConfig::leftOnDefault($request->only(['performance_style', 'emotion']));
            $request->merge(TtsStudioConfig::withDefaultChoices($request->only(['performance_style', 'emotion']), $request->input('target_language')));
        }
        $this->ensureRequiredStudioSelections($requestedTier, [
            'performance_style' => $request->input('performance_style'),
            'emotion' => $request->input('emotion'),
        ]);
        $performanceStyleValues = TtsStudioConfig::performanceStyleValues();
        $emotionValues = TtsStudioConfig::emotionValues();

        $validated = $request->validate([
            'text' => ['bail', 'required', 'string', 'max:50000', new DoesNotContainProfanity(app(ProfanityFilter::class)), new PassesContentCheck(is_string($request->input('style_prompt')) ? $request->input('style_prompt') : null)],
            'target_language' => ['required', 'in:'.implode(',', SpeechLanguages::codes())],
            'translate' => ['nullable', 'boolean'],
            'voice_key' => ['nullable', 'string', 'max:60'],
            'voice_tier' => ['nullable', 'in:standard,hd'],
            // Studio parameters
            'dialect' => ['nullable', 'string', 'max:10'],
            'performance_style' => ['nullable', 'string', 'in:'.implode(',', $performanceStyleValues)],
            'style_prompt' => ['nullable', 'string', 'max:2000', new DoesNotContainProfanity(app(ProfanityFilter::class))],
            'emotion' => ['nullable', 'string', 'in:'.implode(',', $emotionValues)],
            'speed' => ['nullable', 'numeric', 'min:0.5', 'max:2.0'],
            'pitch' => ['nullable', 'numeric', 'min:-10', 'max:10'],
            'audio_effect' => ['nullable', 'string', 'in:'.implode(',', AudioEffects::keys())],
            'keep_words' => ['nullable', 'boolean'],
        ] + DialogueSpeakers::rules(), [
            'performance_style.in' => __('ui.backend.performance_style_invalid'),
            'emotion.in' => __('ui.backend.emotion_invalid'),
        ]);
        $tier = VoiceTier::normalize((string) ($validated['voice_tier'] ?? $defaultTier));
        if (SpeechLanguages::premiumOnly($validated['target_language']) && $tier !== VoiceTier::HD) {
            throw ValidationException::withMessages(['target_language' => __('ui.backend.dashboard_language_not_available_for_tier')]);
        }
        $isDialogue = (bool) ($validated['is_dialogue'] ?? false);
        if ($isDialogue) {
            DialogueSpeakers::ensureUsable($tier, (array) ($validated['dialogue_speakers'] ?? []), (string) $validated['text'], 'text', $validated['target_language'], dialect: $validated['dialect'] ?? null);
        }
        $demoRoutingPlan = $this->demoRoutingPlan($demoPlan, $tier);
        $voiceName = $this->normalizeVoiceSelection(
            $validated['target_language'],
            $validated['voice_key'] ?? null,
            $tier,
        );

        $text = trim($validated['text']);
        // Moods and sounds go with words: a script of tags alone has nothing to speak.
        if (! GeminiVocalTags::hasWords($text)) {
            throw ValidationException::withMessages(['text' => __('ui.backend.dashboard_text_needs_words')]);
        }
        $sourceLanguage = DialogueSpeakers::language($text, $isDialogue ? ($validated['dialogue_speakers'] ?? null) : null);
        $estimate = UsageEstimator::estimate($text);
        if ($estimate['chars'] > $maxChars) {
            throw ValidationException::withMessages([
                'text' => $this->demoLimitExceededMessage($request, $maxChars),
            ]);
        }

        $quotaReserved = false;
        $quota = [];

        // What Google bills for this demo voice, the translation and rewrite included (GeminiSpend).
        $spend = GeminiSpend::start();
        try {
            $quota = $this->enforceDemoPolicy($request, $estimate['chars'], true, true);
            $quotaReserved = true;

            $translated = fn (string $words): string => $translationService->maybeTranslate(
                $words,
                $sourceLanguage,
                $validated['target_language'],
                (bool) ($validated['translate'] ?? false),
            );
            // As in the studio: a dialogue's names are labels, written one way and never translated.
            $speakerNames = $isDialogue ? array_map('strval', array_column((array) ($validated['dialogue_speakers'] ?? []), 'name')) : [];
            if ($speakerNames !== [] && ($validated['translate'] ?? false)) {
                $translationService->prefetch(array_column(DialogueScript::turns($text, $speakerNames), 'text'), $sourceLanguage, $validated['target_language']);
            }
            $textForSpeech = match (true) {
                $speakerNames === [] => $translated($text),
                (bool) ($validated['translate'] ?? false) => DialogueScript::mapWords($text, $speakerNames, $translated),
                default => DialogueScript::canonical($text, $speakerNames),
            };
            // The typed text is what is counted, so a translation may be longer than it only as far as languages
            // really differ (Chinese and Japanese write a word in a letter or two).
            $times = preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $text) === 1 ? 8 : 3;
            if ($textForSpeech !== $text && self::spokenLength($textForSpeech) > $times * self::spokenLength($text) + 30) {
                throw new TranslationFailedException(__('ui.backend.translation_failed'));
            }

            $studioOptions = $this->sanitizeStudioOptionsForTier($tier, [
                'dialect' => SpeechLanguages::premiumOnly($validated['target_language']) ? null : ($validated['dialect'] ?? null),
                'performance_style' => $validated['performance_style'] ?? null,
                'style_prompt' => $validated['style_prompt'] ?? null,
                'emotion' => $validated['emotion'] ?? 'neutral',
                'speed' => $validated['speed'] ?? 1.0,
                'pitch' => $validated['pitch'] ?? 0.0,
            ], $demoPlan);
            $studioOptions['on_default'] = $onDefault;
            // "Keep my words exactly", as in the studio (App\Support\KeepWords): not with a translation.
            $keepWords = KeepWords::asked($validated['keep_words'] ?? null, $tier) && ! ($validated['translate'] ?? false);
            $studioOptions[KeepWords::KEY] = $keepWords;
            $voiceMeta = VoiceCatalog::voiceMeta($voiceName);

            $voiceOptions = [
                'voice_name' => $voiceName,
                'provider' => VoiceCatalog::providerForName($voiceName),
                'tier' => $tier,
                'gender' => is_array($voiceMeta) ? ($voiceMeta['gender'] ?? null) : null,
                'performance_style' => $studioOptions['performance_style'],
                'style' => $studioOptions['performance_style'],
                'style_prompt' => $studioOptions['style_prompt'],
                'dialect' => $studioOptions['dialect'],
                'emotion' => $studioOptions['emotion'],
                'speed' => $studioOptions['speed'],
                'pitch' => $studioOptions['pitch'],
            ] + ($keepWords ? [KeepWords::KEY => true] : []);
            if ($isDialogue) {
                $voiceOptions['speakers'] = DialogueSpeakers::cast(
                    $validated['dialogue_speakers'] ?? [],
                    $validated['target_language'],
                    $tier,
                    is_string($voiceOptions['provider']) ? $voiceOptions['provider'] : null,
                );
            }
            // As in the studio: abbreviations written out and the member's own pronunciations.
            $asRead = fn (?int $memberId): array => SpeechText::forVoice(
                $textForSpeech,
                $validated['target_language'],
                $memberId,
                $isDialogue ? array_column($voiceOptions['speakers'] ?? [], 'name') : [],
            );
            $forVoice = $asRead((int) $request->user()->id);
            // Free characters are counted as typed, so saved words may make the voice read only a little more than
            // that: half as much again, or up to six letters in a short text but never more than it has itself.
            // Past that the text is read as written.
            if ($forVoice['keep'] !== []) {
                $asWritten = $asRead(null);
                $length = self::spokenLength($asWritten['text']);
                if (self::spokenLength($forVoice['text']) > $length + max(min(6, $length), intdiv($length, 2))) {
                    $forVoice = $asWritten;
                }
            }
            // The member's own words changed what the voice reads: that text is read too, like the typed one.
            if ($forVoice['keep'] !== []) {
                $this->checkSpokenDemoText($forVoice['text'], $textForSpeech, $validated['style_prompt'] ?? null);
            }
            // As in the studio: the variety's own fixed spellings («جهال» in an Iraqi voice is written «جُهال»).
            $inDialect = SpeechText::forDialect(
                $forVoice['text'],
                $studioOptions['dialect'] ?? null,
                $isDialogue ? array_column($voiceOptions['speakers'] ?? [], 'name') : [],
                $isDialogue ? array_column($voiceOptions['speakers'] ?? [], 'dialect', 'name') : [],
            );
            $voiceOptions['pronounce'] = array_values(array_unique(array_merge($forVoice['keep'], $inDialect['keep'])));
            $voiceOptions['pronounce_sounds'] = $isDialogue ? [] : $forVoice['keep'];

            $audio = $ttsService->synthesizeAdvanced(
                $inDialect['text'],
                $validated['target_language'],
                $voiceOptions,
                $demoRoutingPlan,
                (int) $request->user()->id,
            );
            $audio['audio_path'] = $this->storeDemoAudioCopy((string) ($audio['audio_path'] ?? ''));
            // A sound environment, as on the dashboard: added to the demo's own copy of the
            // voice. If it cannot be added, the member still gets the clean voice.
            $effect = AudioEffects::available() ? (string) ($validated['audio_effect'] ?? '') : '';
            if ($effect !== '' && $audio['audio_path'] !== '' && ($effected = AudioEffects::apply($audio['audio_path'], $effect)) !== null) {
                if (str_starts_with($audio['audio_path'], 'audio/demo/')) {
                    Storage::disk('public')->delete($audio['audio_path']);
                }
                $audio['audio_path'] = $effected;
                $audio['audio_effect'] = $effect;
            }

            // Use original text chars for demo quota consumption — this is what the user
            // typed and what the frontend counted. Translated text may expand/contract,
            // which would cause a mismatch between the UI counter and actual billing.
            // Speech-text metrics are stored separately in metadata for analytics.
            $speechEstimate = UsageEstimator::estimate($textForSpeech);

            // Which characters pay for it was settled when they were held (assertDemoLimits).
            $userId = (int) $request->user()->id;
            [$baseCharge, $rewardCharge] = $request->attributes->get(self::HELD_DEMO_CHARS);

            $spend->stop();
            $audio['cost_estimate_usd'] = $spend->totalWith($audio);
            $audio['api_columns'] = $spend->columnsFor('demo_voice_generations');
            $generation = $this->storeDemoVoiceGeneration(
                $request,
                $validated,
                $text,
                $textForSpeech,
                $sourceLanguage,
                $voiceName,
                $studioOptions,
                $audio,
                $quota,
                $baseCharge,
                $speechEstimate['chars'],
                $rewardCharge,
                (int) $estimate['chars'],
            );

            // The stored row now counts these chars.
            $quotaReserved = false;
            $this->releaseDemoReservation($request);

            // Trigger first-demo-generation qualification check for referrals.
            // Safe to call on every generation — idempotent via conversion status.
            try {
                app(ReferralQualificationService::class)
                    ->evaluate($request->user(), 'first_demo_generation');
            } catch (\Throwable $e) {
                Log::warning('Referral qualification (first demo) evaluation failed.', [
                    'user_id' => $userId,
                    'exception' => $e->getMessage(),
                ]);
            }

            $quota = $this->demoQuotaForClient($request);
            $this->syncStoredDemoVoiceGenerationQuota($generation, $quota);

            return response()->json([
                'ok' => true,
                'source_language' => $sourceLanguage,
                'target_language' => $validated['target_language'],
                'translate' => (bool) ($validated['translate'] ?? false),
                'translate_note' => (bool) ($validated['translate'] ?? false)
                    ? __('ui.backend.demo_translate_note_done')
                    : __('ui.backend.demo_translate_note_as_is_done'),
                'voice' => VoiceCatalog::voiceMeta($voiceName),
                'voice_tier' => $tier,
                'voice_tier_label' => VoiceTier::label($tier),
                'audio_url' => AudioUrl::fromPath($audio['audio_path']),
                // The voice the member can rate ("Did this sound right?"), when it was kept.
                'rating_id' => (int) $generation->id,
                'duration_seconds' => $audio['duration_seconds'] ?? $speechEstimate['seconds'],
                'estimated_chars' => $estimate['chars'],
                'quota' => $quota,
            ]);
        } catch (ValidationException $e) {
            if ($quotaReserved) {
                $quota = $this->rollbackDemoPolicy($request, $estimate['chars'], true);
            }

            $errors = $e->errors();
            $firstError = '';
            foreach ($errors as $messages) {
                if (is_array($messages) && isset($messages[0]) && is_string($messages[0])) {
                    $firstError = trim($messages[0]);
                    if ($firstError !== '') {
                        break;
                    }
                }
            }

            return response()->json([
                'ok' => false,
                'message' => $firstError !== '' ? $firstError : __('ui.backend.request_validation_failed'),
                'errors' => $errors,
                'quota' => $quota ?: $this->demoQuotaForClient($request),
            ], 422);
        } catch (\Throwable $e) {
            if ($quotaReserved) {
                $quota = $this->rollbackDemoPolicy($request, $estimate['chars'], true);
            }

            Log::error('Demo preview failed unexpectedly.', [
                'target_language' => $validated['target_language'] ?? null,
                'voice_tier' => $tier ?? null,
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
            ]);

            app(GenerationErrorRecorder::class)->demoFailed(
                (int) $request->user()->id,
                $e,
                [
                    'voice_name' => $voiceName ?? null,
                    'voice_tier' => $tier ?? null,
                    'target_language' => $validated['target_language'] ?? null,
                    'dialect' => $validated['dialect'] ?? null,
                    'performance_style' => $validated['performance_style'] ?? null,
                    'emotion' => $validated['emotion'] ?? null,
                    'translate' => (bool) ($validated['translate'] ?? false),
                    'chars' => $estimate['chars'] ?? null,
                ],
                __('ui.backend.demo_voice_generation_failed'),
            );

            return response()->json([
                'ok' => false,
                'message' => $e instanceof TranslationFailedException ? $e->getMessage() : __('ui.backend.demo_voice_generation_failed'),
                'quota' => $quota ?: $this->demoQuotaForClient($request),
            ], 422);
        } finally {
            $spend->stop();
        }
    }

    /**
     * The demo's text as the voice reads it, with the member's saved pronunciations
     * (App\Support\Pronunciations): refused like a typed text, by the word list
     * (DoesNotContainProfanity: a saved spelling joined to a letter can build a listed word,
     * whether or not the reader is on) and by the reader (PassesContentCheck), and thrown
     * inside the preview's try, so the demo's characters are given back.
     */
    private function checkSpokenDemoText(string $spokenText, string $textForSpeech, ?string $direction): void
    {
        $words = app(ProfanityFilter::class);
        $match = $words->firstMatch($spokenText);
        if ($match !== null && ! $words->containsProfanity($textForSpeech)) {
            app(BlockedGenerationLogger::class)->logFromValidation($spokenText, $match, 'text');

            throw ValidationException::withMessages(['text' => __('ui.backend.generation_text_prohibited')]);
        }
        if (! TextContentCheck::enabled()) {
            return;
        }
        $ruling = app(TextContentCheck::class)->check($spokenText, $direction, 8);
        if ($ruling['verdict'] !== TextContentCheck::REFUSED) {
            return;
        }
        app(BlockedGenerationLogger::class)->logFromValidation(
            $spokenText,
            ['language' => '', 'term' => BlockedGenerationLogger::CHECK_LABEL.': '.$ruling['category']],
            'text',
        );

        throw ValidationException::withMessages(['text' => __('ui.backend.generation_text_prohibited')]);
    }

    /**
     * Voice Design in the demo, beside the text studio: one try, one take of the
     * voice the member described, speaking a line Listen writes for the character
     * within the demo's characters. It is paid from those characters as a demo
     * voice is, under the same limits and checks, and kept in the demo history.
     * Keeping designed voices is for plans with Voice Design.
     */
    public function designVoice(Request $request, VoiceDesignService $designer)
    {
        $this->refuseBrokenText($request);
        $this->syncCurrentUserDeviceIdentity($request);
        abort_unless(VoiceDesign::openTo($request->user()), 404);
        $user = $request->user();
        // Listen writes the line, within the demo's characters: the member describes the voice, never the words.
        $request->merge(['auto_line' => true, 'line' => null]);

        // One try for each person, never more: counted over every account the text demo links to
        // them (demoLinkedUserIds: the same browser or device, the same fingerprint through a VPN,
        // accounts made in a row from one address), locked for that whole group so two of its
        // accounts cannot try at the same moment.
        $group = $this->demoLinkedUserIds((int) $user->id, $request);
        $lock = Cache::lock('demo-voice-design:'.min($group), 150);
        if (! $lock->get()) {
            return response()->json(['ok' => false, 'message' => __('voice_design.errors.busy')], 429);
        }
        try {
            if ($this->usedDemoDesign($user, $request)) {
                return response()->json(['ok' => false, 'message' => __('voice_design.errors.demo_used'), 'demo_used' => true], 422);
            }

            return $this->designDemoVoice($request, $designer);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether this person (the member and those the demo links to them, deleted
     * accounts included: App\Services\DemoSamePerson) has had the demo's one Voice
     * Design try: a design that came back.
     */
    private function usedDemoDesign(User $member, Request $request): bool
    {
        return app(DemoSamePerson::class)->designUsed($member, $request);
    }

    private function designDemoVoice(Request $request, VoiceDesignService $designer)
    {
        $user = $request->user();
        $userId = (int) $user->id;
        $maxChars = $this->demoCharAllowance($request);
        $quota = [];
        $quotaReserved = false;
        $estimate = ['chars' => 0];

        $spend = GeminiSpend::start();
        try {
            $validated = VoiceDesignController::validateDesign($request, min(VoiceDesign::MAX_PREVIEW, $maxChars));
            $left = (int) $this->demoQuotaForClient($request)['total_remaining_chars'];
            if ($left < VoiceDesign::MIN_PREVIEW) {
                throw ValidationException::withMessages(['line' => $this->demoLimitExceededMessage($request, $maxChars)]);
            }
            @set_time_limit(120);
            // A line written for the character fits in what is left of the demo.
            $line = $validated['line'] ?? $designer->previewLine($validated['description'], $validated['language'], min(VoiceDesign::MAX_PREVIEW, $maxChars, $left));
            $estimate = UsageEstimator::estimate($line);
            if ($estimate['chars'] > $maxChars) {
                throw ValidationException::withMessages(['line' => $this->demoLimitExceededMessage($request, $maxChars)]);
            }

            $quota = $this->enforceDemoPolicy($request, $estimate['chars'], true, true);
            $quotaReserved = true;

            $result = $designer->design($user, ['line' => $line] + $validated, 1);
            $take = $result['takes'][0] ?? null;
            if ($take === null) {
                $quota = $this->rollbackDemoPolicy($request, $estimate['chars'], true);
                $quotaReserved = false;

                return response()->json([
                    'ok' => false,
                    'message' => VoiceDesignController::failureMessage((string) $result['error_code']),
                    'quota' => $quota ?: $this->demoQuotaForClient($request),
                ], 422);
            }

            // The demo history keeps its own copy: the take itself is cleared if it is not kept.
            $audioPath = $this->storeDemoAudioCopy((string) $take->preview_audio_path);
            [$baseCharge, $rewardCharge] = $request->attributes->get(self::HELD_DEMO_CHARS);
            $generation = $this->storeDemoVoiceGeneration(
                $request,
                ['target_language' => $validated['language'], 'voice_tier' => VoiceTier::HD],
                $line,
                $line,
                SpeechLanguages::detect($line),
                null,
                [],
                ['audio_path' => $audioPath, 'provider' => 'gemini', 'model' => VoiceDesignService::MODEL,
                    'duration_seconds' => AudioDuration::wholeSeconds(data_get($take->metadata, 'seconds')),
                    'cost_estimate_usd' => $spend->stop()->cost(),
                    'api_columns' => $spend->columnsFor('demo_voice_generations')],
                $quota,
                $baseCharge,
                $estimate['chars'],
                $rewardCharge,
                (int) $estimate['chars'],
            );
            $generation->forceFill([
                'voice_label' => __('voice_design.demo_voice_label'),
                'metadata' => array_merge((array) $generation->metadata, ['voice_design' => [
                    'description' => $validated['description'],
                    'designed_voice_id' => $take->id,
                ]]),
            ])->save();
            $quotaReserved = false;
            $this->releaseDemoReservation($request);

            $quota = $this->demoQuotaForClient($request);
            $this->syncStoredDemoVoiceGenerationQuota($generation, $quota);
            // Keeping it is for plans with Voice Design; the demo shows the way to one. A take
            // that cannot be kept is deleted at once (each holds one of a project's voices):
            // the demo history keeps its audio.
            $canKeep = VoiceDesign::allows($user, $this->planAccessService->resolveAccessPlanForUserId($userId));
            $presented = array_merge(VoiceDesign::present($take), ['url' => AudioUrl::fromPath($audioPath)]);
            if (! $canKeep) {
                $designer->purge($take);
            }

            return response()->json([
                'ok' => true,
                'line' => $line,
                'take' => $presented,
                'audio_url' => AudioUrl::fromPath($audioPath),
                'estimated_chars' => $estimate['chars'],
                'can_keep' => $canKeep,
                'upgrade_url' => VoiceDesign::upgradeUrl(),
                // The demo's one try is used.
                'demo_used' => true,
                'quota' => $quota,
            ]);
        } catch (ValidationException $e) {
            if ($quotaReserved) {
                $quota = $this->rollbackDemoPolicy($request, $estimate['chars'], true);
            }
            $first = collect($e->errors())->flatten()->first();

            return response()->json([
                'ok' => false,
                'message' => is_string($first) && $first !== '' ? $first : __('ui.backend.request_validation_failed'),
                'errors' => $e->errors(),
                'quota' => $quota ?: $this->demoQuotaForClient($request),
            ], 422);
        } catch (\Throwable $e) {
            if ($quotaReserved) {
                $quota = $this->rollbackDemoPolicy($request, $estimate['chars'], true);
            }
            Log::error('Demo voice design failed unexpectedly.', [
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => __('voice_design.errors.our_side'),
                'quota' => $quota ?: $this->demoQuotaForClient($request),
            ], 422);
        } finally {
            $spend->stop();
        }
    }

    /**
     * Checks every demo limit and, when $commit is true, reserves the chars.
     *
     * The check and the reservation run under one lock, and reserved chars
     * count as used until releaseDemoReservation() runs. Without that, many
     * requests sent at once all saw the same "used" total and all passed.
     */
    private function enforceDemoPolicy(Request $request, int $chars, bool $preview, bool $commit = true): array
    {
        $user = $request->user();
        $userId = (int) $user->id;
        $scope = $preview ? 'preview' : 'check';

        $blockReason = app(DemoFraudService::class)->demoBlockReason($request);
        if ($blockReason !== null) {
            Log::warning('Demo request refused.', ['user_id' => $userId, 'reason' => $blockReason]);

            throw ValidationException::withMessages([
                'text' => __('ui.backend.demo_access_blocked'),
            ]);
        }

        $maxPerMinute = max(1, (int) config("listen.demo.{$scope}.user_rate_per_minute", 10));

        // Rate limiting per user
        $rateKey = "demo:rate:{$scope}:u:{$userId}";
        if (RateLimiter::tooManyAttempts($rateKey, $maxPerMinute)) {
            $retryAfter = max(1, RateLimiter::availableIn($rateKey));
            throw ValidationException::withMessages([
                'text' => __('ui.backend.demo_too_many_requests', ['seconds' => $retryAfter]),
            ]);
        }
        RateLimiter::hit($rateKey, 60);

        try {
            Cache::lock(self::DEMO_QUOTA_LOCK, 10)->block(5, function () use ($request, $user, $userId, $scope, $chars, $preview, $commit): void {
                $this->assertDemoLimits($request, $user, $userId, $scope, $chars, $preview, $commit);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'text' => __('ui.backend.demo_too_many_requests', ['seconds' => 5]),
            ]);
        }

        return $this->demoQuotaForClient($request);
    }

    /**
     * Runs inside the demo quota lock.
     */
    private function assertDemoLimits(Request $request, User $user, int $userId, string $scope, int $chars, bool $preview, bool $commit): void
    {
        $day = now()->format('Ymd');
        $dayEnd = now()->endOfDay();

        // Per-user daily caps. The check endpoint generates nothing, so only
        // its request count is capped; previews are capped on chars too.
        $userRequestKey = "demo:req:{$day}:{$scope}:u:{$userId}";
        $userRequestCap = max(1, (int) config("listen.demo.{$scope}.user_daily_requests", 150));
        $userUsedRequests = (int) Cache::get($userRequestKey, 0);
        if (($userUsedRequests + 1) > $userRequestCap) {
            throw ValidationException::withMessages([
                'text' => __('ui.backend.demo_daily_limit_reached'),
            ]);
        }

        $userCharKey = "demo:chars:{$day}:preview:u:{$userId}";
        $userUsedChars = (int) Cache::get($userCharKey, 0);
        if ($preview) {
            $userCharCap = max(1, (int) config('listen.demo.preview.user_daily_chars', 50000));
            if (($userUsedChars + $chars) > $userCharCap) {
                throw ValidationException::withMessages([
                    'text' => __('ui.backend.demo_daily_limit_reached'),
                ]);
            }
        }

        // Lifetime trial cap — shared across linked accounts (the same browser, or
        // the same sign-up network or fingerprint within a few days), counting
        // chars that are still being generated for any of them.
        // Referral reward characters (when present) act as an overflow bucket
        // consumed only AFTER the base lifetime cap is exhausted, so users see
        // their base allowance drain naturally first.
        // The numbers are the ones the pages show (DemoAllowance::quota), less what is being made now.
        $left = DemoAllowance::quota($user, $request);
        $base = min($chars, max(0, $left['remaining_chars'] - $this->pendingDemoChars($this->demoLinkedUserIds($userId, $request))));
        $reward = $chars - $base;

        if ($reward > $left['reward_chars_remaining'] - (int) Cache::get($this->pendingDemoRewardKey($userId), 0)) {
            throw ValidationException::withMessages([
                'text' => __('ui.backend.demo_trial_exhausted'),
            ]);
        }

        // Global preview capacity
        $globalRequestKey = "demo:req:{$day}:preview:global";
        $globalCharKey = "demo:chars:{$day}:preview:global";
        $globalUsedRequests = (int) Cache::get($globalRequestKey, 0);
        $globalUsedChars = (int) Cache::get($globalCharKey, 0);
        if ($preview) {
            $globalRequestCap = max(1, (int) config('listen.demo.global_preview_daily_requests', 3000));
            if (($globalUsedRequests + 1) > $globalRequestCap) {
                throw ValidationException::withMessages([
                    'text' => __('ui.backend.demo_preview_capacity_reached'),
                ]);
            }

            $globalCharCap = max(1, (int) config('listen.demo.global_preview_daily_chars', 500000));
            if (($globalUsedChars + $chars) > $globalCharCap) {
                throw ValidationException::withMessages([
                    'text' => __('ui.backend.demo_preview_capacity_reached'),
                ]);
            }
        }

        Cache::put($userRequestKey, $userUsedRequests + 1, $dayEnd);

        if ($preview && $commit) {
            Cache::put($userCharKey, $userUsedChars + $chars, $dayEnd);
            Cache::put($globalRequestKey, $globalUsedRequests + 1, $dayEnd);
            Cache::put($globalCharKey, $globalUsedChars + $chars, $dayEnd);

            foreach ([$this->pendingDemoCharsKey($userId) => $base, $this->pendingDemoRewardKey($userId) => $reward] as $key => $held) {
                Cache::put($key, (int) Cache::get($key, 0) + $held, self::DEMO_PENDING_TTL_SECONDS);
            }
            $request->attributes->set(self::HELD_DEMO_CHARS, [$base, $reward]);
        }
    }

    /**
     * The generation has been stored (or failed), so its chars no longer
     * need holding as pending.
     */
    private function releaseDemoReservation(Request $request): void
    {
        $this->withDemoQuotaLock(fn () => $this->dropHeldDemoChars($request));
    }

    private function dropHeldDemoChars(Request $request): void
    {
        $userId = (int) $request->user()->id;
        [$base, $reward] = $request->attributes->get(self::HELD_DEMO_CHARS, [0, 0]);
        $request->attributes->remove(self::HELD_DEMO_CHARS);
        $until = now()->addSeconds(self::DEMO_PENDING_TTL_SECONDS);
        $this->decrementCacheCounter($this->pendingDemoCharsKey($userId), $base, $until);
        $this->decrementCacheCounter($this->pendingDemoRewardKey($userId), $reward, $until);
    }

    private function rollbackDemoPolicy(Request $request, int $chars, bool $preview): array
    {
        if ($preview) {
            $userId = (int) $request->user()->id;
            $day = now()->format('Ymd');
            $dayEnd = now()->endOfDay();

            $this->withDemoQuotaLock(function () use ($request, $userId, $chars, $day, $dayEnd): void {
                $this->decrementCacheCounter("demo:req:{$day}:preview:u:{$userId}", 1, $dayEnd);
                $this->decrementCacheCounter("demo:chars:{$day}:preview:u:{$userId}", $chars, $dayEnd);
                $this->decrementCacheCounter("demo:req:{$day}:preview:global", 1, $dayEnd);
                $this->decrementCacheCounter("demo:chars:{$day}:preview:global", $chars, $dayEnd);
                $this->dropHeldDemoChars($request);
            });
        }

        return $this->demoQuotaForClient($request);
    }

    /**
     * Releasing must never fail the request: if the lock is busy the
     * counters are corrected anyway, and pending chars expire on their own.
     */
    private function withDemoQuotaLock(callable $callback): void
    {
        try {
            Cache::lock(self::DEMO_QUOTA_LOCK, 10)->block(5, $callback);
        } catch (LockTimeoutException) {
            $callback();
        }
    }

    private function decrementCacheCounter(string $key, int $amount, \DateTimeInterface $ttl): void
    {
        $current = (int) Cache::get($key, 0);
        $next = max(0, $current - max(0, $amount));
        Cache::put($key, $next, $ttl);
    }

    private function pendingDemoCharsKey(int $userId): string
    {
        return "demo:pending_chars:u:{$userId}";
    }

    /** The member's invitation characters held for a voice being made: theirs alone, not shared with other accounts. */
    private function pendingDemoRewardKey(int $userId): string
    {
        return "demo:pending_reward_chars:u:{$userId}";
    }

    /**
     * @param  list<int>  $userIds
     */
    private function pendingDemoChars(array $userIds): int
    {
        if ($userIds === []) {
            return 0;
        }

        $keys = array_map(fn (int $id) => $this->pendingDemoCharsKey($id), $userIds);

        return (int) array_sum(array_map('intval', Cache::many($keys)));
    }

    private function normalizeVoiceSelection(string $language, ?string $voiceKey, string $tier): string
    {
        $voiceKey = trim((string) $voiceKey);
        $preferredProvider = $this->demoPreferredProviderForTier($tier);

        if ($voiceKey === '') {
            $defaultVoice = VoiceCatalog::defaultForLanguageAndProvider($language, $tier, $preferredProvider);
            if ($defaultVoice === '') {
                throw ValidationException::withMessages([
                    'target_language' => __('ui.backend.demo_language_not_available_for_quality'),
                ]);
            }

            return $defaultVoice;
        }

        $voiceName = VoiceCatalog::nameFromKeyForLanguageAndProvider($language, $voiceKey, $tier, $preferredProvider);
        if (! $voiceName) {
            throw ValidationException::withMessages([
                'voice_key' => __('ui.backend.demo_speaker_not_available'),
            ]);
        }

        return $voiceName;
    }

    /**
     * Demo rule: standard previews use Google, premium/HD previews use Gemini when available.
     *
     * @return array<string, array<string, array<int, array<string, mixed>>>>
     */
    private function demoVoiceCatalog(): array
    {
        $catalog = [];

        foreach (VoiceTier::all() as $tier) {
            $provider = $this->demoPreferredProviderForTier($tier);
            $voices = VoiceCatalog::publicCatalog($tier, $provider);

            if (! $this->voiceCatalogHasVoices($voices)) {
                $voices = VoiceCatalog::publicCatalog($tier);
            }

            $catalog[$tier] = $voices;
        }

        return $catalog;
    }

    private function demoPreferredProviderForTier(string $tier): ?string
    {
        $normalizedTier = VoiceTier::normalize($tier);

        if ($normalizedTier === VoiceTier::STANDARD) {
            return 'google_cloud';
        }

        return $this->ttsRoutingService->getProviderByName('gemini')->isAvailable()
            ? 'gemini'
            : 'google_cloud';
    }

    private function demoRoutingPlan(?Plan $plan, string $tier): ?Plan
    {
        if (! $plan || VoiceTier::normalize($tier) === VoiceTier::STANDARD) {
            return $plan;
        }

        $routingPlan = clone $plan;
        $routingPlan->tts_provider_policy = 'auto';

        return $routingPlan;
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $catalog
     */
    private function voiceCatalogHasVoices(array $catalog): bool
    {
        foreach ($catalog as $voices) {
            if (is_array($voices) && $voices !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $countryContext
     * @return array<int, array<string, mixed>>
     */
    /** @param  list<string>  $withoutOffer  plans shown at their full price (PlanChanges::plansWithoutOffer) */
    private function pricingPlans(array $countryContext, array $withoutOffer = []): array
    {
        $plans = Plan::query()
            ->where('is_active', true)
            ->orderBy('price_cents')
            ->get();

        $locale = app()->getLocale();

        $packs = app(CharPackService::class);
        $viewer = auth()->user();
        $viewerCanBuyPack = $viewer ? $packs->canBuy($viewer) : true;
        $viewerHasPack = $viewer ? $packs->remaining((int) $viewer->id) > 0 : false;
        // New members only get the demo: the free card then shows the demo instead of a monthly allowance.
        $freeTryChars = FreeAllowance::freePlanGivesMonthlyChars() ? null : DemoAllowance::chars();

        $mapped = $plans->map(function (Plan $plan) use ($locale, $countryContext, $viewerCanBuyPack, $viewerHasPack, $freeTryChars, $withoutOffer): array {
            if (in_array((string) $plan->slug, $withoutOffer, true)) {
                $plan = $plan->withoutOffer();
            }
            $baseMonthlyCents = max(0, (int) $plan->price_cents);
            $yearlyDiscountPercent = SiteSetting::yearlyDiscountPercent();
            $monthlyCents = max(0, (int) $plan->getEffectivePriceCents());
            $yearlyCents = max(0, (int) $plan->getEffectiveYearlyPriceCents($yearlyDiscountPercent));
            $monthly = round($monthlyCents / 100, 2);
            $yearly = round($yearlyCents / 100, 2);
            $tier = VoiceTier::normalize((string) ($plan->voice_tier ?: VoiceTier::STANDARD));
            $stripeMonthlyQuote = $this->localizedPricingService->convertedQuoteFromUsd(
                $monthlyCents,
                'monthly',
                $countryContext,
                'stripe',
                $locale
            );
            $stripeYearlyQuote = $this->localizedPricingService->convertedQuoteFromUsd(
                $yearlyCents,
                'yearly',
                $countryContext,
                'stripe',
                $locale
            );
            $manualMethod = $this->localizedPricingService->preferredManualMethodForPlan($plan, $countryContext);
            $manualMonthlyQuote = $manualMethod
                ? $this->localizedPricingService->manualQuoteForPlan($plan, 'monthly', $countryContext, $manualMethod, $locale)
                : null;
            $manualYearlyQuote = $manualMethod
                ? $this->localizedPricingService->manualQuoteForPlan($plan, 'yearly', $countryContext, $manualMethod, $locale)
                : null;
            $displayMonthlyQuote = $manualMonthlyQuote ?? $stripeMonthlyQuote;
            $displayYearlyQuote = $manualYearlyQuote ?? $stripeYearlyQuote;
            $savingsMinor = max(0, ($displayMonthlyQuote['equivalent_monthly_minor'] * 12) - $displayYearlyQuote['amount_minor']);

            $premiumMinutes = (int) ($plan->premium_voice_minutes ?? 0);
            $recentDays = (int) ($plan->recent_voices_days ?? 7);

            // Use localized name/description from admin panel, or fall back to translation file
            $localizedName = $plan->getLocalizedName($locale);
            $localizedDescription = $plan->getLocalizedDescription($locale);
            $localizedButtonText = $plan->getLocalizedButtonText($locale);

            // Lines written from the plan's settings (Admin → Plans → Pricing page)
            $features = PlanPricingLines::forPlan($plan, $locale);

            // Discount data
            $hasDiscount = $plan->hasActiveDiscount();
            $discountPercentage = $hasDiscount ? (int) $plan->discount_percentage : 0;
            $discountEndsAt = $hasDiscount && $plan->discount_ends_at ? $plan->discount_ends_at->toIso8601String() : null;
            $originalMonthlyCents = $baseMonthlyCents;

            // Original price quotes for strikethrough display
            $originalMonthlyQuote = $hasDiscount
                ? $this->localizedPricingService->convertedQuoteFromUsd($originalMonthlyCents, 'monthly', $countryContext, 'stripe', $locale)
                : null;

            // How long the discount lasts, and the regular price after it in the
            // currency the card shows (the same amount as the crossed-out price).
            // An offer is for monthly billing only: yearly keeps its usual saving.
            $discountTerms = null;
            if ($hasDiscount && $originalMonthlyQuote) {
                $discountTerms = [
                    'offer_monthly' => DiscountTerms::offer($plan, 'monthly', $discountPercentage),
                    'then_monthly' => DiscountTerms::then($plan, 'monthly', (string) $originalMonthlyQuote['amount_formatted']),
                ];
            }

            return [
                'slug' => $plan->slug,
                'name' => $localizedName,
                'name_raw' => $plan->name, // Keep raw name for internal use
                'description' => $localizedDescription,
                'button_text' => $localizedButtonText,
                'price_monthly' => $monthly,
                'price_monthly_cents' => $monthlyCents,
                'price_yearly' => $yearly,
                'price_yearly_cents' => $yearlyCents,
                'has_discount' => $hasDiscount,
                'discount_percentage' => $discountPercentage,
                'discount_ends_at' => $discountEndsAt,
                'original_price_monthly_cents' => $originalMonthlyCents,
                'original_price_monthly_formatted' => $originalMonthlyQuote ? (string) $originalMonthlyQuote['amount_formatted'] : null,
                'discount_terms' => $discountTerms,
                // Only the first month is cheaper: the card's price and button say "first month".
                'discount_first_month' => $hasDiscount && $plan->discountDuration() === Plan::DISCOUNT_FIRST_PAYMENT,
                'display_payment_method' => $manualMethod ?? 'stripe',
                'display_currency' => (string) $displayMonthlyQuote['currency'],
                'display_price_monthly_minor' => (int) $displayMonthlyQuote['amount_minor'],
                'display_price_monthly_formatted' => (string) $displayMonthlyQuote['amount_formatted'],
                'display_price_yearly_total_minor' => (int) $displayYearlyQuote['amount_minor'],
                'display_price_yearly_total_formatted' => (string) $displayYearlyQuote['amount_formatted'],
                'display_price_yearly_monthly_formatted' => (string) $displayYearlyQuote['equivalent_monthly_formatted'],
                'display_savings_formatted' => $this->localizedPricingService->formatAmount(
                    $savingsMinor,
                    (string) $displayMonthlyQuote['currency'],
                    $locale
                ),
                'display_is_manual' => $manualMethod !== null,
                // What a card is really charged (Stripe prices are in US dollars), shown
                // beside a price in another currency: a month, and a month of the yearly price.
                'usd_price_monthly_formatted' => (string) $stripeMonthlyQuote['base_usd_formatted'],
                'usd_price_yearly_monthly_formatted' => $this->localizedPricingService->formatAmount((int) round($yearlyCents / 12), LocalizedPricingService::CURRENCY_USD, $locale),
                'monthly_minutes' => (int) $plan->monthly_minutes,
                'monthly_chars' => (int) $plan->monthly_chars,
                'monthly_requests' => (int) $plan->monthly_requests,
                'requests_unlimited' => (int) $plan->monthly_requests <= 0,
                'max_chars_per_request' => (int) $plan->max_chars_per_request,
                'commercial_use_allowed' => (bool) $plan->commercial_use_allowed,
                'processing_priority' => (string) ($plan->processing_priority ?: 'standard'),
                'voice_tier' => $tier,
                'voice_tier_label' => VoiceTier::label($tier),
                'premium_voice_minutes' => $premiumMinutes,
                'recent_voices_days' => $recentDays,
                'dialogue_enabled' => (bool) ($plan->dialogue_enabled ?? false),
                'is_featured' => (bool) ($plan->is_featured ?? false),
                'features' => $features,
                // The comparison table's lines: from the plan's settings, never its card text.
                'compare_lines' => PlanPricingLines::forComparison($plan, $locale),
                // Its Voice agents rows in that table (null without agents).
                'agent_compare' => PlanPricingLines::agentComparison($plan, $locale),
                // Lines the admin wrote for this card in this language.
                'own_lines' => (bool) $plan->pricing_use_custom_text && $plan->getLocalizedFeatures($locale) !== null,
                'is_pack' => $plan->isPack(),
                'pack_days' => $plan->isPack() ? $plan->packDays() : null,
                'can_buy_pack' => $plan->isPack() && $viewerCanBuyPack,
                'has_pack' => $plan->isPack() && $viewerHasPack,
                'free_try_chars' => ! $plan->isPack() && (int) $plan->price_cents <= 0 ? $freeTryChars : null,
            ];
        })->values();
        // What every plan shares (premium voices, full control) is said once, under "Also on every plan".
        $mapped = collect(PlanPricingLines::withoutShared($mapped->all(), $locale));

        $featuredSlug = (string) ($mapped->firstWhere('is_featured', true)['slug'] ?? '');
        $popularSlug = $featuredSlug !== ''
            ? $featuredSlug
            : (
                $mapped->contains(fn (array $plan) => $plan['slug'] === 'creator')
                    ? 'creator'
                    : (string) ($mapped->firstWhere('price_monthly', '>', 0)['slug'] ?? '')
            );

        return $mapped->map(function (array $plan) use ($popularSlug): array {
            $plan['is_popular'] = $popularSlug !== '' && $plan['slug'] === $popularSlug;

            return $plan;
        })->all();
    }

    private function demoCharAllowance(Request $request): int
    {
        return DemoAllowance::chars();
    }

    /**
     * Every field must be proper text, names of fields included: the database refuses
     * anything else, and a voice that cannot be recorded cannot be counted.
     */
    private function refuseBrokenText(Request $request): void
    {
        if (! mb_check_encoding((array) $request->input(), 'UTF-8')) {
            throw ValidationException::withMessages(['text' => __('ui.backend.request_validation_failed')]);
        }
    }

    /** Letters as a listener hears them: vowel marks add no length, so marking a word stays free. */
    private static function spokenLength(string $text): int
    {
        return mb_strlen((string) preg_replace('/\p{Mn}+/u', '', $text));
    }

    /**
     * The page counts a line break as one character, but its form sends it as
     * \r\n: read as the page counted it, the text is checked, charged and spoken the same.
     */
    private function readTextAsCounted(Request $request): void
    {
        if (is_string($request->input('text'))) {
            $request->merge(['text' => str_replace(["\r\n", "\r"], "\n", $request->input('text'))]);
        }
    }

    private function demoLimitExceededMessage(Request $request, int $maxChars): string
    {
        return __('ui.backend.demo_trial_limit_exceeded', ['max' => $maxChars]);
    }

    /**
     * Quota snapshot for the page load (GET).
     *
     * Source of truth is the authenticated user's own usage history.
     */
    private function demoQuotaForPageLoad(Request $request): array
    {
        return $this->formatDemoQuotaForClient(
            $this->demoQuotaSnapshot($request, false),
            true,
        );
    }

    /**
     * @return array{scope:string,limit_chars:int,used_chars:int,remaining_chars:int,is_exhausted:bool,verification_source:string,requires_client_sync:bool}
     */
    private function demoQuotaForClient(Request $request): array
    {
        return $this->formatDemoQuotaForClient(
            $this->demoQuotaSnapshot($request, false),
            false,
        );
    }

    /**
     * @param  array{scope:string,limit_chars:int,used_chars:int,remaining_chars:int,is_exhausted:bool,verification_source:string,reward_chars_remaining?:int,reward_chars_earned?:int,total_remaining_chars?:int}  $quota
     * @return array{scope:string,limit_chars:int,used_chars:int,remaining_chars:int,is_exhausted:bool,verification_source:string,requires_client_sync:bool,reward_chars_remaining:int,reward_chars_earned:int,total_remaining_chars:int}
     */
    private function formatDemoQuotaForClient(array $quota, bool $requiresClientSync): array
    {
        $remaining = (int) ($quota['remaining_chars'] ?? 0);
        $reward = (int) ($quota['reward_chars_remaining'] ?? 0);

        return [
            'scope' => (string) ($quota['scope'] ?? 'trial'),
            'limit_chars' => (int) ($quota['limit_chars'] ?? 0),
            'used_chars' => (int) ($quota['used_chars'] ?? 0),
            'remaining_chars' => $remaining,
            'is_exhausted' => (bool) ($quota['is_exhausted'] ?? false),
            'verification_source' => (string) ($quota['verification_source'] ?? 'account_only'),
            'requires_client_sync' => $requiresClientSync,
            'reward_chars_remaining' => $reward,
            'reward_chars_earned' => (int) ($quota['reward_chars_earned'] ?? 0),
            'total_remaining_chars' => (int) ($quota['total_remaining_chars'] ?? ($remaining + $reward)),
        ];
    }

    /**
     * @return array{scope:string,limit_chars:int,used_chars:int,remaining_chars:int,is_exhausted:bool,verification_source:string,reward_chars_remaining:int,reward_chars_earned:int,total_remaining_chars:int}
     */
    private function demoQuotaSnapshot(Request $request, bool $preview): array
    {
        $quota = DemoAllowance::quota($request->user(), $request);

        return [
            'scope' => 'trial',
            'is_exhausted' => $quota['total_remaining_chars'] <= 0,
            'verification_source' => 'user_only',
        ] + $quota;
    }

    /**
     * The member and every account that is the same person for the free demo:
     * the same browser or inbox, the same device in another window, the same
     * sign-up network or demo fingerprint when made close together
     * (App\Services\DemoSamePerson).
     *
     * @return list<int>
     */
    private function demoLinkedUserIds(int $userId, ?Request $request = null): array
    {
        $member = $this->demoMember($userId, $request);

        return $member ? app(DemoSamePerson::class)->ids($member, $request) : [$userId];
    }

    /** The signed-in member when it is them (already loaded), else the account by its id. */
    private function demoMember(int $userId, ?Request $request): ?User
    {
        $signedIn = $request?->user();

        return $signedIn instanceof User && (int) $signedIn->id === $userId ? $signedIn : User::query()->find($userId);
    }

    private function extractClientFingerprint(Request $request): string
    {
        return DemoSamePerson::fingerprintFrom($request);
    }

    private function demoDeviceIdFromRequest(Request $request): ?string
    {
        $raw = trim((string) $request->cookie(self::DEMO_DEVICE_COOKIE, ''));

        if ($raw !== '' && preg_match('/^[A-Za-z0-9_-]{24,128}$/', $raw) === 1) {
            return $raw;
        }

        return null;
    }

    private function attachDemoDeviceCookie(Request $request, Response $response): Response
    {
        if ($this->demoDeviceIdFromRequest($request) !== null) {
            return $response;
        }

        return $response->cookie(
            cookie(
                self::DEMO_DEVICE_COOKIE,
                Str::random(48),
                60 * 24 * 730,
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                'lax'
            )
        );
    }

    private function syncCurrentUserDeviceIdentity(Request $request): void
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return;
        }

        // Every browser and device the member uses the demo from, so a new account
        // in an incognito window on the same device shares this one's demo.
        app(DemoLinkedAccounts::class)->record($user, $request);

        $updates = [];
        $deviceId = $this->demoDeviceIdFromRequest($request);

        if ($deviceId !== null) {
            if ((string) $user->last_seen_device_id !== $deviceId) {
                $updates['last_seen_device_id'] = $deviceId;
            }

            if (! filled($user->registration_device_id)) {
                $updates['registration_device_id'] = $deviceId;
            }
        }

        if ($updates === []) {
            return;
        }

        $user->forceFill($updates)->saveQuietly();
        Cache::forget("demo:ip_linked_users:{$user->id}");
        Cache::forget('admin:suspicious_users_count');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $studioOptions
     * @param  array<string, mixed>  $audio
     * @param  array<string, mixed>  $quota
     */
    private function storeDemoVoiceGeneration(
        Request $request,
        array $validated,
        string $inputText,
        string $speechText,
        string $sourceLanguage,
        ?string $voiceName,
        array $studioOptions,
        array $audio,
        array $quota,
        ?int $originalChars = null,
        ?int $speechChars = null,
        ?int $rewardCharsConsumed = null,
        ?int $totalChars = null,
    ): DemoVoiceGeneration {
        try {
            $voiceMeta = VoiceCatalog::voiceMeta($voiceName);
            $voiceLabel = null;

            if (is_array($voiceMeta)) {
                $voiceLabel = trim((string) ($voiceMeta['label'] ?? $voiceMeta['label_ar'] ?? $voiceMeta['name'] ?? ''));
            }

            $record = [
                'user_id' => $request->user()?->id,
                'primary_identity_hash' => $this->extractClientFingerprint($request),
                'link_group' => null,
                'input_text' => $inputText,
                'speech_text' => $speechText,
                'source_language' => $sourceLanguage,
                'target_language' => (string) ($validated['target_language'] ?? ''),
                'translate' => (bool) ($validated['translate'] ?? false),
                'voice_key' => isset($validated['voice_key']) ? (string) $validated['voice_key'] : null,
                'voice_name' => $voiceName,
                'voice_label' => $voiceLabel !== '' ? $voiceLabel : $voiceName,
                'voice_provider' => isset($audio['provider']) ? (string) $audio['provider'] : VoiceCatalog::providerForName($voiceName),
                'voice_tier' => isset($validated['voice_tier']) ? VoiceTier::normalize((string) $validated['voice_tier']) : null,
                'audio_path' => isset($audio['audio_path']) ? (string) $audio['audio_path'] : null,
                'duration_seconds' => isset($audio['duration_seconds']) ? (int) $audio['duration_seconds'] : null,
                'billable_chars' => $originalChars ?? UsageEstimator::estimate($inputText)['chars'],
                'dialect' => isset($studioOptions['dialect']) ? (string) $studioOptions['dialect'] : null,
                'performance_style' => isset($studioOptions['performance_style']) ? (string) $studioOptions['performance_style'] : null,
                'style_prompt' => isset($studioOptions['style_prompt']) ? (string) $studioOptions['style_prompt'] : null,
                'emotion' => isset($studioOptions['emotion']) ? (string) $studioOptions['emotion'] : null,
                'speed' => isset($studioOptions['speed']) ? (float) $studioOptions['speed'] : null,
                'pitch' => isset($studioOptions['pitch']) ? (float) $studioOptions['pitch'] : null,
                'tts_model' => isset($audio['model']) ? (string) $audio['model'] : null,
                'tts_latency_ms' => isset($audio['latency_ms']) ? (int) $audio['latency_ms'] : null,
                'tts_fallback_used' => (bool) ($audio['fallback_used'] ?? false),
                'tts_cost_estimate_usd' => isset($audio['cost_estimate_usd']) ? (float) $audio['cost_estimate_usd'] : null,
                'quota_limit_chars' => isset($quota['limit_chars']) ? (int) $quota['limit_chars'] : null,
                'quota_remaining_chars' => isset($quota['remaining_chars']) ? (int) $quota['remaining_chars'] : null,
                'metadata' => [
                    // The website, the Android app or the iPhone app (GenerationSource).
                    'made_in' => \App\Support\GenerationSource::studio($request),
                    'on_default' => is_array($studioOptions['on_default'] ?? null) ? $studioOptions['on_default'] : null,
                    // "Keep my words exactly": saved only when it was on, as on a studio voice.
                    ...(($studioOptions[KeepWords::KEY] ?? false) === true ? [KeepWords::KEY => true] : []),
                    'voice_meta' => is_array($voiceMeta) ? [
                        'gender' => $voiceMeta['gender'] ?? null,
                        'language' => $voiceMeta['language'] ?? null,
                        'provider' => $voiceMeta['provider'] ?? null,
                    ] : null,
                    'quota' => $quota,
                    'speech_chars' => $speechChars ?? UsageEstimator::estimate($speechText)['chars'],
                    'routing_mode' => $audio['routing_mode'] ?? null,
                    'plan_slug' => $audio['plan_slug'] ?? 'free',
                    'reward_chars_consumed' => $rewardCharsConsumed !== null ? (int) $rewardCharsConsumed : 0,
                    'total_chars' => $totalChars !== null ? (int) $totalChars : ($originalChars ?? UsageEstimator::estimate($inputText)['chars']),
                    'dialogue_speakers' => ($validated['is_dialogue'] ?? false) ? ($validated['dialogue_speakers'] ?? []) : null,
                    'audio_effect' => $audio['audio_effect'] ?? null,
                    // The speech cache's copy of this take (TtsService): deleted with the voice.
                    'cache_copy' => $audio['cache_path'] ?? null,
                ],
            ] + (array) ($audio['api_columns'] ?? []);

            return $this->bookDemoVoice($request->user(), $record, (int) $rewardCharsConsumed);
        } catch (\Throwable $e) {
            Log::warning('Failed to store demo voice generation.', [
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
            ]);
        }

        // Once more with only what counts and plays it. If that fails too, the voice is not handed over and its
        // characters go back (the caller's catch): no voice leaves here without being counted.
        try {
            return $this->bookDemoVoice($request->user(), [
                'user_id' => $request->user()->id,
                'primary_identity_hash' => 'u:'.$request->user()->id,
                'input_text' => mb_scrub($inputText),
                'speech_text' => mb_scrub($speechText),
                'source_language' => $sourceLanguage,
                'target_language' => (string) ($validated['target_language'] ?? ''),
                'voice_name' => $voiceName,
                'voice_label' => $voiceName,
                'voice_tier' => isset($validated['voice_tier']) ? VoiceTier::normalize((string) $validated['voice_tier']) : null,
                'audio_path' => isset($audio['audio_path']) ? (string) $audio['audio_path'] : null,
                'duration_seconds' => isset($audio['duration_seconds']) ? (int) $audio['duration_seconds'] : null,
                'billable_chars' => $originalChars ?? UsageEstimator::estimate($inputText)['chars'],
                'metadata' => [
                    'speech_chars' => $speechChars,
                    'reward_chars_consumed' => (int) $rewardCharsConsumed,
                    'total_chars' => $totalChars ?? $originalChars,
                    'cache_copy' => $audio['cache_path'] ?? null,
                ],
            ], (int) $rewardCharsConsumed);
        } catch (\Throwable $e) {
            if (str_starts_with((string) ($audio['audio_path'] ?? ''), 'audio/demo/')) {
                Storage::disk('public')->delete($audio['audio_path']);
            }

            throw $e;
        }
    }

    /**
     * The voice and the invitation characters it used are written down together, or not at all.
     *
     * @param  array<string, mixed>  $record
     */
    private function bookDemoVoice(User $user, array $record, int $rewardChars): DemoVoiceGeneration
    {
        return DB::transaction(function () use ($user, $record, $rewardChars): DemoVoiceGeneration {
            $generation = DemoVoiceGeneration::query()->create($record);
            if ($rewardChars > 0) {
                app(DemoRewardLedgerService::class)->consume($user, $rewardChars, $generation, 'demo_generation_overflow');
            }

            return $generation;
        });
    }

    /**
     * @param  array{scope:string,limit_chars:int,used_chars:int,remaining_chars:int,is_exhausted:bool}  $quota
     */
    private function syncStoredDemoVoiceGenerationQuota(?DemoVoiceGeneration $generation, array $quota): void
    {
        if (! $generation) {
            return;
        }

        try {
            $metadata = is_array($generation->metadata) ? $generation->metadata : [];
            $metadata['quota'] = $quota;

            $generation->fill([
                'quota_limit_chars' => (int) ($quota['limit_chars'] ?? 0),
                'quota_remaining_chars' => (int) ($quota['remaining_chars'] ?? 0),
                'metadata' => $metadata,
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('Failed to sync demo voice generation quota snapshot.', [
                'generation_id' => $generation->id,
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
            ]);
        }
    }

    private function storeDemoAudioCopy(string $sourcePath): string
    {
        $sourcePath = ltrim(trim($sourcePath), '/');
        if ($sourcePath === '') {
            return $sourcePath;
        }

        if (str_starts_with($sourcePath, 'audio/demo/')) {
            return $sourcePath;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($sourcePath)) {
            return $sourcePath;
        }

        $extension = strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION));
        if ($extension === '') {
            $extension = 'mp3';
        }

        $targetPath = 'audio/demo/'.now()->format('Ymd_His').'_'.Str::random(12).'.'.$extension;

        if (! $disk->exists('audio/demo')) {
            $disk->makeDirectory('audio/demo');
        }

        $disk->copy($sourcePath, $targetPath);

        return $targetPath;
    }

    /**
     * A sample as the homepage shows it: flag, dialect or accent,
     * speaker, and for dialogues the turns with each speaker's name.
     *
     * @return array<string, mixed>
     */
    private function showcaseCard(VoiceSample $sample, bool $isArabicLocale): array
    {
        $metadata = is_array($sample->metadata) ? $sample->metadata : [];
        $language = $sample->language === 'ar' ? 'ar' : 'en';
        $speakers = [];
        foreach ((array) ($metadata['speakers'] ?? []) as $speaker) {
            $name = (string) ($speaker['name'] ?? '');
            $speakers[$name] = [
                'name' => $isArabicLocale ? (string) ($speaker['name_ar'] ?? $name) : $name,
                'avatar' => SpeakerAvatar::url($name, $language),
                'gender' => (string) ($speaker['gender'] ?? ''),
                'dialect' => VoiceFlag::label($speaker['dialect'] ?? $sample->dialect, $isArabicLocale, ($speaker['gender'] ?? '') === 'female'),
                'flag' => VoiceFlag::url($speaker['dialect'] ?? $sample->dialect),
            ];
        }
        $speakerName = trim((string) ($isArabicLocale
            ? ($metadata['speaker_name_ar'] ?? $metadata['speaker_name'] ?? '')
            : ($metadata['speaker_name'] ?? '')));
        $avatarName = (string) (array_key_first($speakers) ?? '');
        if ($speakerName === '') {
            $voiceMeta = VoiceCatalog::voiceMeta($sample->voice_name);
            $speakerName = trim((string) ($isArabicLocale ? ($voiceMeta['label_ar'] ?? $voiceMeta['label'] ?? '') : ($voiceMeta['label'] ?? '')));
            $avatarName = (string) ($voiceMeta['label'] ?? '');
        }

        $turns = [];
        foreach ((array) ($metadata['turns'] ?? []) as $turn) {
            $key = (string) ($turn['speaker'] ?? '');
            $turns[] = [
                'speaker' => $speakers[$key]['name'] ?? $key,
                'index' => max(0, (int) array_search($key, array_keys($speakers), true)),
                'text' => (string) ($turn['text'] ?? ''),
                // When the line is spoken, in seconds, when known.
                'start' => isset($turn['start']) ? (float) $turn['start'] : null,
                'end' => isset($turn['end']) ? (float) $turn['end'] : null,
            ];
        }

        $text = trim((string) ($isArabicLocale ? ($sample->sample_text_ar ?: $sample->sample_text) : $sample->sample_text));

        return [
            'id' => (int) $sample->id,
            'slug' => pathinfo((string) $sample->audio_path, PATHINFO_FILENAME),
            'kind' => $sample->category === 'dialogue' ? 'dialogue' : 'single',
            'emotion' => strtolower(trim((string) $sample->emotion)),
            'title' => trim((string) ($isArabicLocale ? ($sample->title_ar ?: $sample->title) : $sample->title)),
            'language' => $language,
            'dialect' => (string) $sample->dialect,
            'region' => VoiceFlag::region($sample->dialect),
            'dialect_label' => VoiceFlag::label($sample->dialect, $isArabicLocale, $sample->gender === 'female'),
            'flag' => VoiceFlag::url($sample->dialect, $sample->country),
            'speaker' => $speakerName,
            'avatar' => SpeakerAvatar::url($avatarName, $language),
            'gender' => (string) $sample->gender,
            'speakers' => array_values($speakers),
            'turns' => $turns,
            // Vocal tags such as <laugh> are performed, not shown.
            'text' => trim((string) preg_replace('/\s*<[^<>\n]{1,24}>\s*/u', ' ', $text)),
            'audio_url' => $this->resolveSampleAudioUrl($sample->audio_path, (string) $sample->language),
            'duration' => (int) ($sample->duration_seconds ?? 0),
        ];
    }

    /**
     * The recordings a search landing page plays: ones about the page's own subject, taken from
     * the samples the site already has (the showcase voices and dialogues, the voice library's
     * previews, the designed voices and the cloned-voice example). Nothing is generated.
     *
     * $kind: 'codes' (a dialect, accent or region: $o['codes'], $o['language'], and
     * $o['spread'] for one voice per country), 'arabic', 'english', 'general' (the page's
     * language), 'generator', 'emotions', 'dialogue' or 'cloning'.
     *
     * @param  array<string, mixed>  $o
     * @return array{lead: ?array<string, mixed>, more: array<int, array<string, mixed>>, title: string, note: string}
     */
    private function seoSamples(string $kind, string $locale, array $o = []): array
    {
        $isArabic = $locale === 'ar';
        $empty = ['lead' => null, 'more' => [], 'title' => '', 'note' => ''];

        try {
            $language = match ($kind) {
                'codes' => (string) ($o['language'] ?? 'ar'),
                'arabic' => 'ar',
                'english' => 'en',
                default => $isArabic ? 'ar' : 'en',
            };
            $rows = VoiceSample::query()->active()
                ->whereIn('category', ['hero', 'dialogue'])
                ->where('language', $language)
                ->where('provider', 'gemini')
                ->orderByDesc('is_featured')->ordered()->get();
            $cards = $rows->map(fn (VoiceSample $s): array => $this->showcaseCard($s, $isArabic) + ['tagged' => str_contains((string) $s->sample_text, '<')])
                // A sample whose file is missing would play the stand-in clip: leave it out.
                ->reject(fn (array $c): bool => in_array((string) $c['audio_url'], ['/audio/ar.mp3', '/audio/en.mp3'], true))
                ->values();
            $singles = $cards->where('kind', 'single')->values();
            $dialogues = $cards->where('kind', 'dialogue')->filter(fn (array $c): bool => count($c['turns']) > 1)->values();
            $mood = fn (array $c): array => $c + ['badge' => trans()->has('ui.samples.moods.'.$c['emotion']) ? __('ui.samples.moods.'.$c['emotion']) : ''];
            // One voice per country, in the order given.
            $perCountry = function ($list, int $limit) {
                $seen = [];
                $picked = [];
                foreach ($list as $card) {
                    $country = implode('-', array_slice(explode('-', strtoupper((string) $card['dialect'])), 0, 2));
                    if (isset($seen[$country])) {
                        continue;
                    }
                    $seen[$country] = true;
                    $picked[] = $card;
                    if (count($picked) >= $limit) {
                        break;
                    }
                }

                return $picked;
            };

            $picked = [];
            $title = $isArabic ? 'استمع إلى عينات حقيقية' : 'Hear real samples';
            $note = $isArabic ? 'كل التسجيلات من الاستوديو نفسه، دون تعديل.' : 'Every recording comes straight from the studio, unedited.';

            if ($kind === 'codes') {
                $codes = array_map('strtoupper', (array) ($o['codes'] ?? []));
                $match = fn (array $c): bool => in_array(strtoupper((string) $c['dialect']), $codes, true);
                $rank = fn (array $c): int => (int) array_search(strtoupper((string) $c['dialect']), $codes, true);
                $pool = $singles->filter($match)->sortBy($rank)->values()
                    ->concat(collect($this->samplesPreviewCards($language, $isArabic))->filter($match)->sortBy($rank)->values())
                    ->unique('speaker')->values();
                $picked = ! empty($o['spread'])
                    ? $perCountry($pool, 6)
                    : $pool->take(5)->all();
                $picked = array_map($mood, $picked);
                if (empty($o['spread']) && ($dialogue = $dialogues->first($match))) {
                    array_splice($picked, min(1, count($picked)), 0, [$dialogue]);
                    $picked = array_slice($picked, 0, 5);
                }
            } elseif ($kind === 'dialogue') {
                $picked = $dialogues->take(4)->all();
                $title = $isArabic ? 'استمع إلى حوارات بصوتين' : 'Hear two-voice dialogues';
                $note = $isArabic ? 'كل حوار تسجيل واحد خرج من الاستوديو كما تسمعه.' : 'Each dialogue is one recording, exactly as the studio made it.';
            } elseif ($kind === 'emotions') {
                $seen = [];
                foreach ($singles->sortByDesc('tagged') as $card) {
                    if ($card['emotion'] === '' || isset($seen[$card['emotion']]) || ! trans()->has('ui.samples.moods.'.$card['emotion'])) {
                        continue;
                    }
                    $seen[$card['emotion']] = true;
                    $picked[] = $mood($card);
                    if (count($picked) >= 7) {
                        break;
                    }
                }
                $title = $isArabic ? 'استمع إلى المشاعر' : 'Hear the emotions';
                $note = $isArabic ? 'كل تسجيل بشعور مختلف، والنص هو ما كُتب في الاستوديو.' : 'Each recording carries a different emotion; the text is what was typed into the studio.';
            } elseif ($kind === 'cloning') {
                $file = 'audio/voice-cloning/examples/'.($isArabic ? 'ar' : 'en').'.mp3';
                if (is_file(public_path($file))) {
                    $picked[] = [
                        'kind' => 'designed', 'key' => 'cloned-'.$locale, 'orb' => 'creator', 'language' => $isArabic ? 'ar' : 'en',
                        'name' => $isArabic ? 'صوت مستنسخ' : 'A cloned voice',
                        'caption' => $isArabic ? 'من تسجيل واحد لصاحب الصوت' : 'From one recording of its owner',
                        'description' => '',
                        'line' => (string) __('ui.voice_cloning.example_line'),
                        'clip' => VersionedAsset::url($file),
                    ];
                }
                $title = $isArabic ? 'استمع إلى صوت مستنسخ' : 'Hear a cloned voice';
                $note = '';
            } elseif ($kind === 'design') {
                // Voice Design's example characters, each beside its description (the voices were made from
                // the English ones; the Arabic page shows them translated): the page's language first.
                $order = $isArabic
                    ? ['fusha_narrator', 'cairo_grandma', 'gulf_commentator', 'levant_storyteller', 'desert_ghoul', 'trailer_voice', 'british_ceo']
                    : ['trailer_voice', 'british_ceo', 'southern_woman', 'angry_pirate', 'evil_ogre', 'little_mouse', 'cairo_grandma'];
                $voices = array_column(VoiceDesign::examples($locale), null, 'key');
                foreach ($order as $key) {
                    if (($voices[$key]['clip'] ?? null) !== null) {
                        $picked[] = $voices[$key] + ['kind' => 'designed', 'caption' => (string) __('ui.samples.designed_from')];
                    }
                }
                $title = $isArabic ? 'من وصف مكتوب إلى صوت' : 'From a written description to a voice';
                $note = $isArabic ? 'على كل بطاقة وصف الشخصية، ثم ما تقوله بصوتها.' : 'Each card shows the character\'s description, then what it says in its own voice.';
            } elseif ($kind === 'pronunciation') {
                // The panel's own examples: one written word, said each way it can be saved.
                $words = [
                    'ar-ilm' => ['علم', 'عِلْم', 'example_ar_gloss.ilm'], 'ar-alam' => ['علم', 'عَلَم', 'example_ar_gloss.alam'], 'ar-alima' => ['علم', 'عَلِمَ', 'example_ar_gloss.alima'],
                    'en-reed' => ['read', 'reed', $isArabic ? 'read في المضارع' : 'read, present tense'], 'en-red' => ['read', 'red', $isArabic ? 'read في الماضي' : 'read, past tense'],
                ];
                foreach ($words as $key => [$written, $saved, $gloss]) {
                    $file = 'audio/pronunciation/'.$key.'.mp3';
                    if (! is_file(public_path($file))) {
                        continue;
                    }
                    $picked[] = [
                        'kind' => 'designed', 'key' => 'pron-'.$key, 'orb' => str_starts_with($key, 'ar') ? 'arabic' : 'english', 'language' => substr($key, 0, 2),
                        'name' => $saved, 'caption' => str_starts_with($key, 'ar') ? (string) __('ui.dashboard.pron.'.$gloss) : $gloss,
                        'description' => '', 'line' => $written.(str_starts_with($key, 'ar') ? ' ← ' : ' → ').$saved,
                        'clip' => VersionedAsset::url($file),
                    ];
                }
                $title = $isArabic ? 'الكلمة نفسها، والنُطق الذي تحفظه' : 'The same word, said the way you save it';
                $note = $isArabic ? 'ما كُتب في النص، ثم ما حُفظ في «النُطق».' : 'What the text says, then what was saved in Pronunciation.';
            } else {
                $picked = array_map($mood, $perCountry($singles, $kind === 'generator' ? 2 : 4));
                if ($dialogue = $dialogues->first()) {
                    array_splice($picked, min(1, count($picked)), 0, [$dialogue]);
                }
                if ($kind === 'generator' && VoiceDesign::shownOnSite(request()->user())) {
                    foreach (array_slice(array_values(array_filter(VoiceDesign::examples($locale), fn (array $v): bool => ! empty($v['clip']))), 0, 3) as $voice) {
                        $picked[] = $voice + ['kind' => 'designed', 'caption' => (string) __('ui.samples.designed_from')];
                    }
                }
            }

            if ($picked === []) {
                return $empty;
            }

            return ['lead' => $picked[0], 'more' => array_slice($picked, 1), 'title' => $title, 'note' => $note];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    private function sampleLanguageForLocale(?string $locale): string
    {
        $locale = strtolower(trim((string) $locale));

        return str_starts_with($locale, 'en') ? 'en' : 'ar';
    }

    private function landingVoiceSampleLimit(): int
    {
        $raw = (int) SiteSetting::get('landing_voice_samples_limit', '12');

        return max(1, min(60, $raw));
    }

    /**
     * @param  array{dialect:mixed,performance_style:mixed,style_prompt:mixed,emotion:mixed,speed:mixed,pitch:mixed}  $options
     * @return array{dialect:?string,performance_style:string,style_prompt:?string,emotion:string,speed:float,pitch:float}
     */
    private function sanitizeStudioOptionsForTier(string $tier, array $options, ?Plan $plan = null): array
    {
        $normalizedTier = VoiceTier::normalize($tier);

        // Standard tier: no performance controls - use defaults only.
        if ($normalizedTier === VoiceTier::STANDARD) {
            return [
                'dialect' => null,
                'performance_style' => 'neutral',
                'style_prompt' => null,
                'emotion' => 'neutral',
                'speed' => 1.0,
                'pitch' => 0.0,
            ];
        }

        $performanceStyle = isset($options['performance_style']) && is_string($options['performance_style'])
            ? trim($options['performance_style'])
            : '';
        $emotion = isset($options['emotion']) && is_string($options['emotion'])
            ? trim($options['emotion'])
            : '';

        // Backward compatibility for old clients that used emotion for style.
        if (
            $performanceStyle === ''
            && in_array($emotion, TtsStudioConfig::performanceStyleValues(), true)
            && ! in_array($emotion, TtsStudioConfig::emotionValues(), true)
        ) {
            $performanceStyle = $emotion;
            $emotion = 'neutral';
        }

        // Style prompt is only allowed if the plan permits it (custom_prompt_enabled)
        $stylePrompt = null;
        if ($plan === null || (bool) ($plan->custom_prompt_enabled ?? false)) {
            $stylePrompt = isset($options['style_prompt']) && is_string($options['style_prompt'])
                ? trim($options['style_prompt']) ?: null
                : null;
        }

        // Premium tier: full performance controls.
        return [
            'dialect' => isset($options['dialect']) && is_string($options['dialect']) ? trim($options['dialect']) ?: null : null,
            'performance_style' => $performanceStyle !== '' ? $performanceStyle : 'neutral',
            'style_prompt' => $stylePrompt,
            'emotion' => $emotion !== '' ? $emotion : 'neutral',
            'speed' => isset($options['speed']) ? (float) $options['speed'] : 1.0,
            'pitch' => isset($options['pitch']) ? (float) $options['pitch'] : 0.0,
        ];
    }

    /**
     * @param  array{performance_style:mixed,emotion:mixed}  $input
     */
    private function ensureRequiredStudioSelections(string $tier, array $input): void
    {
        if (VoiceTier::normalize($tier) !== VoiceTier::HD) {
            return;
        }

        $errors = [];

        if (! is_string($input['performance_style'] ?? null) || trim((string) $input['performance_style']) === '') {
            $errors['performance_style'] = [__('ui.backend.performance_style_required')];
        }

        if (! is_string($input['emotion'] ?? null) || trim((string) $input['emotion']) === '') {
            $errors['emotion'] = [__('ui.backend.emotion_required')];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function seoLandingContent(string $page, string $locale): array
    {
        $locale = $locale === 'ar' ? 'ar' : 'en';
        $defaults = $this->seoLandingDefaults()[$page][$locale] ?? [];
        $raw = trim((string) SiteSetting::get("seo_landing_{$page}_content_{$locale}", ''));

        if ($raw === '') {
            return $defaults;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $defaults;
        }

        return array_replace_recursive($defaults, $decoded);
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function seoLandingDefaults(): array
    {
        return SeoHelper::landingPageContentDefaults();
    }

    private function resolveSampleAudioUrl(?string $audioPath, string $language): ?string
    {
        $normalizedPath = ltrim(trim((string) $audioPath), '/');
        if (
            $normalizedPath !== ''
            && (
                Storage::disk('public')->exists($normalizedPath)
                || is_file(public_path($normalizedPath))
            )
        ) {
            return AudioUrl::fromPath($normalizedPath);
        }

        return strtolower(trim($language)) === 'ar' ? '/audio/ar.mp3' : '/audio/en.mp3';
    }
}
