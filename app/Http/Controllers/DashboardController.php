<?php

namespace App\Http\Controllers;

use App\Models\VoiceRating;
use App\Services\Ratings\VoiceRatings;
use App\Jobs\GenerateAudioJob;
use App\Models\AudioGeneration;
use App\Models\ClonedVoice;
use App\Models\DemoVoiceGeneration;
use App\Models\DesignedVoice;
use App\Models\ManualPaymentRequest;
use App\Models\Plan;
use App\Models\ReferralCampaign;
use App\Rules\DoesNotContainProfanity;
use App\Services\Api\ApiAccountSummary;
use App\Services\Api\ApiSpeechService;
use App\Services\AudioGenerationRecorder;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Billing\CharPackService;
use App\Services\Billing\ExtraCredits;
use App\Services\Billing\MemberUsageMeter;
use App\Services\DemoSamePerson;
use App\Services\LocalizedPricingService;
use App\Services\PlanAccessService;
use App\Services\ProfanityFilter;
use App\Services\Tts\TtsRoutingService;
use App\Services\VoiceCloningService;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\DemoAgent;
use App\Support\AudioEffects;
use App\Support\AudioFiles;
use App\Support\AudioUrl;
use App\Support\Auth\DeviceCookie;
use App\Support\CreditPeriod;
use App\Support\Credits;
use App\Support\CreditUsage;
use App\Support\DemoAllowance;
use App\Support\DemoInvite;
use App\Support\DemoOffer;
use App\Support\DialogueSpeakers;
use App\Support\EmailVerification;
use App\Support\FreeMember;
use App\Support\GeminiVocalTags;
use App\Support\GenerationMessage;
use App\Support\GenerationSource;
use App\Support\HiddenAudio;
use App\Support\InApp\InApp;
use App\Support\KeepWords;
use App\Support\OutOfCredits;
use App\Support\PlanFeatures;
use App\Support\PlanPricingLines;
use App\Support\PlanUsageGuard;
use App\Support\SpeechLanguages;
use App\Support\StudioHandOver;
use App\Support\Transcription\TranscriptionAccess;
use App\Support\Transcription\TranscriptionPresenter;
use App\Support\TtsStudioConfig;
use App\Support\UsageSnapshot;
use App\Support\VideoDubbing;
use App\Support\VoiceCatalog;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;
use App\Support\VoiceTier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    /** Generations the history lists at first, and fetches each time older ones are asked for. */
    private const HISTORY_PAGE = 500;

    public function __construct(
        private readonly PlanAccessService $planAccessService,
        private readonly AudioGenerationRecorder $audioGenerationRecorder,
    ) {}

    public function index(Request $request)
    {
        $userId = (int) auth()->id();
        $usage = CreditPeriod::counter($userId);

        $activePlan = $this->planAccessService->resolveAccessPlanForUserId($userId);
        $quotaPlan = $this->planAccessService->resolveQuotaPlanForUserId($userId, $activePlan);

        // On the free plan: what Listen gives for free is used here (the free characters, a call with a
        // sample agent, one Voice Design take). It is one allowance for each person, so the browser is
        // noted on every visit. Should any of it fail, the page opens as it is without it.
        $freeMember = (bool) rescue(fn (): bool => FreeMember::is($request->user()), false);
        if ($freeMember) {
            rescue(fn () => FreeMember::rememberDevice($request->user(), $request));
        }

        $baseQuery = $this->userHistoryQuery($userId);
        $voiceNameMap = $this->voiceNameMapForUser($userId);
        $demoHistoryJobs = $this->buildDemoHistoryJobs($userId, $activePlan, $voiceNameMap);

        // The latest 500: a long history no longer makes the page slow to build and load
        // (the counts below are still of every generation). Older ones come a page at a
        // time from older(), which goes on from the oldest of these by id.
        $jobs = (clone $baseQuery)
            ->select(AudioGeneration::memberNewestColumns())
            ->with(['textItem:id,title'])
            ->latest('id')
            ->limit(self::HISTORY_PAGE)
            ->get();
        // The member's ratings of these voices, read once for the page ("Did this sound right?").
        $ratings = app(VoiceRatings::class);
        $jobRatings = $ratings->forPage(VoiceRating::KIND_AUDIO, $jobs->pluck('id')->all());
        $demoRatings = $ratings->forPage(VoiceRating::KIND_DEMO, array_column($demoHistoryJobs, 'id'));
        foreach ($demoHistoryJobs as $i => $demoJob) {
            $demoHistoryJobs[$i]['rating'] = $demoRatings[(int) $demoJob['id']] ?? null;
        }

        $reusePreset = null;
        $reuseDisplayNumber = (int) $request->integer('reuse');
        if ($reuseDisplayNumber > 0) {
            $reuseSource = $this->userHistoryQuery($userId)
                ->with('textItem:id,title')
                ->where('user_sequence_number', $reuseDisplayNumber)
                ->first();

            if ($reuseSource?->hasReusableSettings()) {
                $reusePreset = array_merge(
                    $reuseSource->reusableSettings() ?? [],
                    [
                        'job_id' => $reuseSource->id,
                        'display_number' => $reuseSource->displayNumber(),
                        'title' => (string) ($reuseSource->textItem?->title ?? ''),
                        'content' => (string) $reuseSource->input_text,
                    ],
                );
            }
        }

        if ($reusePreset === null) {
            $reuseDemoId = (int) $request->integer('reuse_demo');
            if ($reuseDemoId > 0) {
                $reuseDemoSource = DemoVoiceGeneration::query()
                    ->where('user_id', $userId)
                    ->whereKey($reuseDemoId)
                    ->first();
                // A demo voice the member deleted is gone for them, its text included.
                if (filled(data_get($reuseDemoSource?->metadata, 'deleted_by_member_at'))) {
                    $reuseDemoSource = null;
                }
                $reusePreset = $this->buildDemoReusePreset($reuseDemoSource);
            }
        }

        // From the free characters to the credits or back: the form as it was left (StudioHandOver).
        $handOver = $freeMember ? StudioHandOver::take($request) : null;
        $reusePreset = $handOver['preset'] ?? $reusePreset;

        $stats = [
            'processing' => (clone $baseQuery)->whereIn('status', ['queued', 'processing'])->count(),
            'done' => (clone $baseQuery)->where('status', 'done')->count(),
            'failed' => (clone $baseQuery)->where('status', 'failed')->count(),
            'total' => (clone $baseQuery)->count(),
        ];

        $planTier = $this->planAccessService->resolveTierForPlan($activePlan);
        $preferredProvider = VoiceCatalog::preferredProviderForTier($planTier);
        $catalogByTier = VoiceCatalog::publicCatalogByTier();
        $tierCatalog = $catalogByTier[$planTier] ?? VoiceCatalog::publicCatalog($planTier, $preferredProvider);
        $usageSnapshot = UsageSnapshot::for($userId, $quotaPlan, $usage);
        $packOffer = $this->packOffer($request, $usageSnapshot);
        // A member without a plan or characters sees every premium option, so
        // they can see what a plan gives them; generating asks them to choose one.
        $outOfCredits = $usageSnapshot['mode'] === 'monthly' && $usageSnapshot['remaining_chars'] < Credits::PER_SECOND;
        $planShowcase = $packOffer !== null && $outOfCredits;
        // The free characters, while any are left: the studio makes a voice with them before it speaks of
        // plans, and with every premium option too, whether or not a plan is on sale now.
        $premiumProvider = VoiceCatalog::preferredProviderForTier(VoiceTier::HD);
        $toFree = ($handOver['to'] ?? null) === StudioHandOver::FREE;
        // Asked for the credits, however few: a text too long for the free characters may be made with them.
        $toCredits = ($handOver['to'] ?? null) === StudioHandOver::CREDITS && (int) $usageSnapshot['remaining_chars'] >= Credits::PER_SECOND;
        $demoInvite = $freeMember && ! $toCredits && ($toFree || FreeMember::hasFewCredits($usageSnapshot))
            ? rescue(fn (): ?array => DemoInvite::for($request->user(), $request, $catalogByTier[VoiceTier::HD] ?? VoiceCatalog::publicCatalog(VoiceTier::HD, $premiumProvider), $stats['total'] > 0, $toFree), null)
            : null;
        $creditsTier = $planTier;
        $planShowcase = $planShowcase || $demoInvite !== null;
        if ($planShowcase) {
            $planTier = VoiceTier::HD;
            $preferredProvider = $premiumProvider;
            $tierCatalog = $catalogByTier[$planTier] ?? VoiceCatalog::publicCatalog($planTier, $preferredProvider);
        }
        // The voices listed are the ones a free voice may use (HomeController::preview refuses any other).
        $freeProvider = $demoInvite === null ? $preferredProvider : rescue(fn (): string => app(TtsRoutingService::class)->getProviderByName('gemini')->isAvailable() ? 'gemini' : 'google_cloud', $preferredProvider);
        if ($freeProvider !== $preferredProvider) {
            $preferredProvider = $freeProvider;
            $tierCatalog = VoiceCatalog::publicCatalog($planTier, $preferredProvider);
        }
        // Everything free waits for a confirmed email (App\Support\EmailVerification): say so, with a
        // button for a new link, to a member on the free plan and to any with free credits to spend.
        $verifyEmail = ($freeMember || (! $planShowcase
            && $usageSnapshot['mode'] === 'monthly'
            && (int) $usageSnapshot['remaining_chars'] > 0))
            && EmailVerification::requiredForFreeUse($request->user())
                ? ['address' => (string) $request->user()->email, 'sent' => EmailVerificationMailer::linkSentRecently($request->user())]
                : null;
        $planChars = $usageSnapshot['plan_chars'];
        $giftChars = $usageSnapshot['gift_chars'];
        $planRequests = PlanUsageGuard::planRequests($quotaPlan);
        $requestsUnlimited = $usageSnapshot['requests_unlimited'];
        $usageCharsPercent = $usageSnapshot['chars_percent'];
        $usageRequestsPercent = $usageSnapshot['requests_percent'];

        // Hybrid TTS: resolve dialogue availability per plan
        $dialogueEnabled = $planShowcase || (bool) ($activePlan?->dialogue_enabled ?? false)
            || PlanFeatures::userHas(auth()->user(), $activePlan, PlanFeatures::DIALOGUE);
        $customPromptEnabled = $planShowcase || $this->planAllowsCustomPrompt($activePlan);
        $extensionApiState = $this->extensionApiState(auth()->user());
        $voiceCloningVisible = VoiceCloningAccess::allows(auth()->user(), $activePlan);
        $voiceCloningUpgrade = VoiceCloningAccess::showsUpgrade(auth()->user(), $activePlan);
        if ($voiceCloningVisible) {
            VoiceCloningService::failStalledForUser($userId);
        }
        $voiceCloningVoices = $voiceCloningVisible
            ? ClonedVoice::forUser($userId)->orderByDesc('created_at')->get()
            : collect();
        // Finished voices the member deleted keep their slot for a while.
        $voiceCloningCount = $voiceCloningVisible ? VoiceCloningService::slotsInUse($userId) : 0;
        $voiceCloningDeletedNote = $voiceCloningVisible ? VoiceCloningService::deletedVoiceNote($userId) : '';
        $voiceCloningMaxVoices = VoiceCloningService::maxVoicesForViewer(auth()->user(), $activePlan);
        $voiceCloningEnabledGlobally = VoiceCloningService::isEnabled();
        $voiceCloningPlanEnabled = VoiceCloningService::planAllows($activePlan);

        // The Developer API section: keys and usage for plans with the API, which plans have it for other paying members.
        $developerApi = null;
        try {
            // Developer keys are for computers: the phone app leaves the section out.
            if (! InApp::hidesPlans() && ApiAccountSummary::shownFor($activePlan)) {
                $developerApi = app(ApiAccountSummary::class)->for($request->user());
            }
        } catch (\Throwable) {
            // Before the developer API migration has run on a server.
        }

        // Dub a video, in its own section (App\Support\VideoDubbing).
        $dubStudio = VideoDubbing::openTo($request->user()) ? VideoDubbing::studio($request->user(), $request) : null;

        // Speech to text, in its own section: this month's minutes for its header and box.
        $transcribe = rescue(fn () => TranscriptionAccess::openTo($request->user())
            ? TranscriptionPresenter::account($request->user(), app()->getLocale() === 'ar') : null, null, false);

        // Voice Design, in its own section; the voices kept join the studio's voice list. On the free
        // plan it makes one take from the free characters. A paid plan without it gets the section to
        // try only while a plan with it is on sale.
        $voiceDesign = match (true) {
            $freeMember && VoiceDesign::offersFreeTake($request->user(), $activePlan) => VoiceDesign::studio($request->user(), $activePlan, true) + [
                'demo_used' => (bool) rescue(fn (): bool => app(DemoSamePerson::class)->designUsed($request->user(), $request), false),
                'free_left' => (int) ($demoInvite['left'] ?? rescue(fn (): int => DemoAllowance::quota($request->user(), $request)['total_remaining_chars'], 0)),
            ],
            VoiceDesign::allows($request->user(), $activePlan), VoiceDesign::showsUpgrade($request->user(), $activePlan) => VoiceDesign::studio($request->user(), $activePlan),
            default => null,
        };
        // A live call with a sample business's agent, from the free test seconds: for members whose
        // plan has no agents of their own.
        $demoAgent = $freeMember && ! AgentAccess::planIncludes($activePlan)
            ? rescue(fn (): ?array => DemoAgent::openTo($request->user()) ? DemoAgent::studio($request->user(), app()->getLocale()) : null, null)
            : null;
        $designedVoices = array_map(fn (array $voice): array => [
            'id' => $voice['id'],
            'name' => (string) $voice['name'],
            'language' => $voice['language'],
            'key' => $voice['key'],
            'preview' => $voice['url'],
            'avatar' => $voice['avatar'],
            'tag' => $voice['tag'],
        ], $voiceDesign['voices'] ?? []);

        // Options the plan lacks stay visible, dimmed, with an upgrade button.
        $featureLocks = $this->featureLocks($activePlan, $planTier, $planShowcase, $dialogueEnabled, $freeMember);
        if ($reusePreset !== null) {
            $clonedKeys = $voiceCloningVoices->filter(fn (ClonedVoice $v) => $v->isReady())->map(fn (ClonedVoice $v) => 'cloned_'.$v->id)->values()->all();
            $clonedKeys = [...$clonedKeys, ...array_column($designedVoices, 'key')];
            $reusePreset = $this->reuseForPlan($reusePreset, $planTier, $featureLocks, $tierCatalog, $clonedKeys, $customPromptEnabled);
        }

        $page = view('dashboard', [
            'voiceDesign' => $voiceDesign,
            'designedVoices' => $designedVoices,
            'dubStudio' => $dubStudio,
            'transcribe' => $transcribe,
            'dubAccount' => $dubStudio ? VideoDubbing::account($request->user(), $dubStudio) : null,
            'verifyEmail' => $verifyEmail,
            'developerApi' => $developerApi,
            'usage' => $usage,
            'usageSnapshot' => $usageSnapshot,
            // A paid member who can add extra credits now (the studio's dialog and its buttons). Inside the
            // Android app they are added in the phone's browser (a popup leads there: extraCreditsInApp);
            // the iPhone app never leads to a place to pay, so it offers nothing (InApp::offersUpgradeOnWeb).
            'canBuyExtraCredits' => $canBuyExtraCredits = app(ExtraCredits::class)->status($userId) === ExtraCredits::STATUS_OK
                && (! InApp::active($request) || InApp::offersUpgradeOnWeb($request)),
            'extraCreditsInApp' => InApp::active($request),
            // Set when the studio may open that dialog by itself, once: the credits have run out (less than
            // a minute of voice is left) and no transfer is waiting. It names this running-out, so the
            // browser shows it one time and again only after more credits were added and used up.
            'extraCreditsAutoOpenKey' => $canBuyExtraCredits && ExtraCredits::opensByItself()
                && (int) ($usageSnapshot['remaining_chars'] ?? 0) < Credits::PER_MINUTE
                && ! ManualPaymentRequest::query()->extraCredits()->where('user_id', $userId)->where('status', ManualPaymentRequest::STATUS_PENDING)->exists()
                    ? $userId.':'.CreditPeriod::current($userId)['key'].':'.(int) ($usageSnapshot['plan_chars'] ?? 0)
                    : null,
            'packOffer' => $packOffer,
            'planShowcase' => $planShowcase,
            'freeMember' => $freeMember,
            'demoInvite' => $demoInvite,
            'handOver' => $handOver['to'] ?? null,
            'demoAgent' => $demoAgent,
            // Under a free voice: the plan offer running now, if any, and the plan its buttons lead to.
            'demoOffer' => $freeMember ? rescue(fn (): ?array => DemoOffer::current(), null) : null,
            // Inviting a friend for more free characters, while a campaign runs. The phone apps show nothing about plans, and its reward can ask for one.
            'inviteFriends' => $freeMember && ! InApp::hidesPlans($request) && rescue(fn (): bool => ReferralCampaign::active() !== null, false),
            'upgradePlanSlug' => $freeMember ? (string) (Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderBy('price_cents')->value('slug') ?? 'starter') : null,
            // The plan's own pricing-page lines; "credit card not needed" means nothing once signed in.
            // With credits kept from before the plan was lowered, its minutes are theirs.
            'planLines' => array_values(array_filter(
                PlanPricingLines::forPlan(($quotaPlan?->getAttribute('kept_credits') ? $quotaPlan : $activePlan) ?? new Plan, app()->getLocale()),
                // The free characters are a row of their own there, with what is really left of them.
                fn (array $line): bool => ! in_array($line['label'], [
                    __('ui.pricing.lines.label_card_needed'), ...($planShowcase || $freeMember ? [__('ui.pricing.lines.label_demo')] : []),
                ], true),
            )),
            // Beside credits (a gift, a pack): the free characters still waiting for this member, if any.
            'freeCharsLeft' => $freeMember && $demoInvite === null
                ? (int) rescue(fn (): int => DemoAllowance::quota($request->user(), $request)['total_remaining_chars'], 0) : 0,
            'jobs' => $jobs,
            'jobRatings' => $jobRatings,
            // Where "Show older voices" goes on from, while there are older ones.
            'olderJobsBefore' => $stats['total'] > $jobs->count() ? (int) $jobs->min('id') : null,
            'stats' => $stats,
            'activePlan' => $activePlan,
            'planTier' => $planTier,
            // The voices the plan's own credits speak with, while the page shows the premium ones.
            'creditsTier' => $creditsTier,
            'planTierLabel' => VoiceTier::label($planTier),
            'planChars' => $planChars,
            'giftChars' => $giftChars,
            // While there are free characters to use, the text box counts those.
            'maxCharsPerRequest' => $demoInvite['longest'] ?? PlanUsageGuard::maxCharsPerRequest($activePlan),
            'planRequests' => $requestsUnlimited ? null : $planRequests,
            'requestsUnlimited' => $requestsUnlimited,
            'usageCharsPercent' => $usageCharsPercent,
            'usageRequestsPercent' => $usageRequestsPercent,
            'voiceCatalog' => $tierCatalog,
            'voiceNameMap' => $voiceNameMap,
            'defaultVoiceAr' => VoiceCatalog::defaultForLanguageAndProvider('ar', $planTier, $preferredProvider),
            'defaultVoiceEn' => VoiceCatalog::defaultForLanguageAndProvider('en', $planTier, $preferredProvider),
            'studioPerformanceStyles' => TtsStudioConfig::performanceStyleCatalog(),
            'studioEmotions' => TtsStudioConfig::emotionCatalog(),
            'studioDialectsByLanguage' => TtsStudioConfig::dialectCatalogByLanguage(),
            'studioDefaultsByLanguage' => [
                'ar' => [
                    'performance_style' => TtsStudioConfig::defaultPerformanceStyle('ar'),
                    'emotion' => TtsStudioConfig::defaultEmotion('ar'),
                    // The member's own country's dialect (App\Support\TtsStudioConfig::startingDialect).
                    'dialect' => TtsStudioConfig::startingDialect('ar', $request->user(), $request),
                ],
                'en' => [
                    'performance_style' => TtsStudioConfig::defaultPerformanceStyle('en'),
                    'emotion' => TtsStudioConfig::defaultEmotion('en'),
                    'dialect' => TtsStudioConfig::defaultDialect('en'),
                ],
            ],
            'featureLocks' => $featureLocks,
            // Hybrid TTS studio data
            'dialogueEnabled' => $dialogueEnabled,
            'customPromptEnabled' => $customPromptEnabled,
            'ttsProviderPolicy' => $activePlan?->tts_provider_policy ?? 'default',
            'extensionApiState' => $extensionApiState,
            'reusePreset' => $reusePreset,
            'demoHistoryJobs' => $demoHistoryJobs,
            // Cloned voices for voice selection dropdown
            'clonedVoices' => $voiceCloningVisible
                ? $voiceCloningVoices->filter(fn (ClonedVoice $v) => $v->isReady())->map(fn (ClonedVoice $v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'language_code' => $v->language_code,
                    'key' => 'cloned_'.$v->id,
                ])->values()->all()
                : [],
            'voiceCloningVisible' => $voiceCloningVisible,
            'voiceCloningUpgrade' => $voiceCloningUpgrade,
            'voiceCloningEnabledGlobally' => $voiceCloningEnabledGlobally,
            'voiceCloningPlanEnabled' => $voiceCloningPlanEnabled,
            'voiceCloningList' => $voiceCloningVoices,
            'voiceCloningCount' => $voiceCloningCount,
            'voiceCloningDeletedNote' => $voiceCloningDeletedNote,
            'voiceCloningMaxVoices' => $voiceCloningMaxVoices,
            'voiceCloningMinDuration' => VoiceCloningService::minSampleDuration(),
            'voiceCloningMaxDuration' => VoiceCloningService::maxSampleDuration(),
            'voiceCloningMinConsent' => VoiceCloningService::minConsentDuration(),
            'voiceCloningConsentScripts' => VoiceCloningService::consentScriptsByLocale(),
            'voiceCloningMaxUploadMb' => VoiceCloningService::maxUploadSizeMb(),
        ]);

        $response = response($page);
        // A new developer API key is on this page once: the browser must not keep a copy.
        if (session()->has('new_api_key_plain')) {
            $response->header('Cache-Control', 'no-store, private');
        }

        // A browser without an id gets one: the free allowance is one for each person (FreeMember).
        return DeviceCookie::attach($request, $response);
    }

    /** The studio is about to open again for the free characters, or for the credits: its form waits for it (StudioHandOver). */
    public function handOver(Request $request)
    {
        $choices = $request->validate([
            'to' => ['required', 'in:'.StudioHandOver::FREE.','.StudioHandOver::CREDITS],
            'content' => ['nullable', 'string', 'max:50000'],
            'title' => ['nullable', 'string', 'max:255'],
            'target_language' => ['nullable', 'in:'.implode(',', SpeechLanguages::codes())],
            'voice_key' => ['nullable', 'string', 'max:60'],
            'dialect' => ['nullable', 'string', 'max:10'],
            'performance_style' => ['nullable', 'string', 'max:60'],
            'style_prompt' => ['nullable', 'string', 'max:2000'],
            'emotion' => ['nullable', 'string', 'max:60'],
            'speed' => ['nullable', 'numeric'],
            'pitch' => ['nullable', 'numeric'],
            'audio_effect' => ['nullable', 'string', 'max:60'],
            'translate' => ['nullable', 'boolean'],
            KeepWords::KEY => ['nullable', 'boolean'],
            // Kept as it is, finished or not: a speaker without a name yet comes back without one.
            'dialogue_speakers.*.name' => ['nullable', 'string', 'max:50'],
            'dialogue_speakers.*.voice' => ['nullable', 'string', 'max:100'],
        ] + DialogueSpeakers::rules());

        StudioHandOver::keep($request, $choices['to'], array_diff_key($choices, ['to' => true]));

        return response()->json(['ok' => true]);
    }

    public function queue(Request $request)
    {
        $userId = (int) auth()->id();
        $activePlan = $this->planAccessService->resolveAccessPlanForUserId($userId);
        $quotaPlan = $this->planAccessService->resolveQuotaPlanForUserId($userId, $activePlan);
        $planTier = $this->planAccessService->resolveTierForPlan($activePlan);
        $maxChars = PlanUsageGuard::maxCharsPerRequest($quotaPlan);
        $dialogueEnabled = (bool) ($activePlan?->dialogue_enabled ?? false)
            || PlanFeatures::userHas($request->user(), $activePlan, PlanFeatures::DIALOGUE);
        $requestedTier = VoiceTier::normalize((string) ($request->input('voice_tier') ?? $planTier));

        if (VoiceTier::isHigherThan($requestedTier, $planTier)) {
            return $this->rejectTierAccess($request);
        }

        // Style and emotion left on "Default" get the site's defaults for the language; which
        // ones were left on it is kept, so reusing the voice brings back "Default".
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

        // The page counts a line break as one character, but its form sends it as \r\n:
        // read as the page counted it, the text is checked, charged and spoken the same.
        foreach (['content', 'text'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => str_replace(["\r\n", "\r"], "\n", $request->input($field))]);
            }
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:50000', 'required_without:text', new DoesNotContainProfanity(app(ProfanityFilter::class))],
            'text' => ['nullable', 'string', 'max:50000', 'required_without:content', new DoesNotContainProfanity(app(ProfanityFilter::class))],
            'target_language' => ['required', 'in:'.implode(',', SpeechLanguages::codes())],
            'translate' => ['nullable', 'boolean'],
            'voice_key' => ['nullable', 'string', 'max:60'],
            'voice_tier' => ['nullable', 'in:standard,hd'],
            // Studio parameters
            'dialect' => ['nullable', 'string', 'max:10'],
            'performance_style' => ['nullable', 'string', 'in:'.implode(',', $performanceStyleValues)],
            // The voice engine reads the direction too, so a listed word is refused in it as well.
            'style_prompt' => ['nullable', 'string', 'max:2000', new DoesNotContainProfanity(app(ProfanityFilter::class))],
            'emotion' => ['nullable', 'string', 'in:'.implode(',', $emotionValues)],
            'speed' => ['nullable', 'numeric', 'min:0.5', 'max:2.0'],
            'pitch' => ['nullable', 'numeric', 'min:-10', 'max:10'],
            'audio_effect' => ['nullable', 'string', 'in:'.implode(',', AudioEffects::keys())],
            // "Keep my words exactly" (App\Support\KeepWords): the dialect changes the accent, never the words.
            'keep_words' => ['nullable', 'boolean'],
        ] + DialogueSpeakers::rules(), [
            'performance_style.in' => __('ui.backend.performance_style_invalid'),
            'emotion.in' => __('ui.backend.emotion_invalid'),
        ]);

        // Moods and sounds go with words: a script of tags alone has nothing to speak.
        if (! GeminiVocalTags::hasWords(trim((string) ($validated['content'] ?? $validated['text'] ?? '')))) {
            throw ValidationException::withMessages(['content' => __('ui.backend.dashboard_text_needs_words')]);
        }

        $requestedTier = VoiceTier::normalize((string) ($validated['voice_tier'] ?? $planTier));
        if (SpeechLanguages::premiumOnly($validated['target_language']) && $requestedTier !== VoiceTier::HD) {
            throw ValidationException::withMessages([
                'target_language' => __('ui.backend.dashboard_language_not_available_for_tier'),
            ]);
        }

        if ($dialogueEnabled && ($validated['is_dialogue'] ?? false)) {
            DialogueSpeakers::ensureUsable($requestedTier, (array) ($validated['dialogue_speakers'] ?? []), (string) ($validated['content'] ?? $validated['text'] ?? ''), 'content', $validated['target_language'], $request->user(), $activePlan, $validated['dialect'] ?? null);
        }

        // Check if user selected a cloned voice (key format: cloned_{id})
        $voiceKey = $validated['voice_key'] ?? null;
        $clonedVoiceId = null;
        if ($voiceKey && str_starts_with($voiceKey, 'cloned_')) {
            if (! VoiceCloningAccess::allows($request->user(), $activePlan)) {
                throw ValidationException::withMessages([
                    'voice_key' => __('ui.backend.dashboard_speaker_not_available'),
                ]);
            }

            $clonedVoiceId = (int) str_replace('cloned_', '', $voiceKey);
            $clonedVoice = ClonedVoice::where('id', $clonedVoiceId)
                ->where('user_id', $userId)
                ->ready()
                ->first();
            if (! $clonedVoice) {
                throw ValidationException::withMessages([
                    'voice_key' => __('ui.voice_cloning.processing_failed_generic'),
                ]);
            }
        }

        // A designed voice (designed_{id}): the member's own, on a plan with Voice Design.
        $designedVoiceId = DesignedVoice::idFromKey($voiceKey);
        if ($designedVoiceId !== null && (! VoiceDesign::allows($request->user(), $activePlan)
            || ! DesignedVoice::query()->ownedBy($userId)->saved()->whereKey($designedVoiceId)->exists())) {
            throw ValidationException::withMessages([
                'voice_key' => __('ui.backend.dashboard_speaker_not_available'),
            ]);
        }

        $voiceName = match (true) {
            $clonedVoiceId !== null => 'cloned_'.$clonedVoiceId,
            $designedVoiceId !== null => DesignedVoice::KEY_PREFIX.$designedVoiceId,
            default => $this->normalizeVoiceSelection(
                $validated['target_language'],
                $voiceKey,
                $requestedTier,
            ),
        };
        $voiceProvider = $clonedVoiceId || $designedVoiceId ? 'gemini' : VoiceCatalog::providerForName($voiceName);
        $studioOptions = $this->sanitizeStudioOptionsForTier($requestedTier, [
            'dialect' => $validated['dialect'] ?? null,
            'performance_style' => $validated['performance_style'] ?? null,
            'style_prompt' => $validated['style_prompt'] ?? null,
            'emotion' => $validated['emotion'] ?? 'neutral',
            'speed' => $validated['speed'] ?? null,
            'pitch' => $validated['pitch'] ?? null,
        ], $activePlan);

        if (SpeechLanguages::premiumOnly($validated['target_language'])) {
            // These languages have no dialect or accent list.
            $studioOptions['dialect'] = null;
        }

        $text = trim((string) ($validated['content'] ?? $validated['text'] ?? ''));
        $sourceLanguage = DialogueSpeakers::language($text, $dialogueEnabled && ($validated['is_dialogue'] ?? false) ? ($validated['dialogue_speakers'] ?? null) : null);
        // A slower speed makes longer audio, so the reservation allows for it (as in the developer API).
        $estimate = ApiSpeechService::estimate($text, (float) $studioOptions['speed'], $requestedTier, $studioOptions);
        if ($estimate['chars'] > $maxChars) {
            throw ValidationException::withMessages([
                'content' => __('ui.backend.dashboard_request_limit', ['max' => $maxChars]),
            ]);
        }

        // The limits are checked and the credits reserved in one locked step, with the
        // generation saved inside it: two requests at once cannot both spend the last
        // credits. GenerateAudioJob reconciles them on success, or gives them back.
        try {
            $recorded = app(MemberUsageMeter::class)->reserve($userId, $quotaPlan, $estimate, fn (array $reservation): array => $this->audioGenerationRecorder->createForUser(
                $userId,
                [
                    'source_type' => GenerationSource::studio(),
                    'title' => $validated['title'] ?? null,
                    'content' => $text,
                    'language' => $sourceLanguage,
                    'status' => 'processing',
                    'received_at' => now(),
                ],
                [
                    'input_text' => $text,
                    'source_language' => $sourceLanguage,
                    'target_language' => $validated['target_language'],
                    'voice_tier' => $requestedTier,
                    'voice_name' => $voiceName,
                    'tts_provider' => $voiceProvider,
                    'translate' => (bool) ($validated['translate'] ?? false),
                    'duration_seconds' => $estimate['seconds'],
                    'status' => 'processing',
                    'dialect' => $studioOptions['dialect'],
                    'performance_style' => $studioOptions['performance_style'],
                    'style_prompt' => $studioOptions['style_prompt'],
                    'emotion' => $studioOptions['emotion'],
                    'on_default' => $onDefault,
                    // Not with "Translate before speaking": a translation is never the member's own words.
                    'keep_words' => KeepWords::asked($validated['keep_words'] ?? null, $requestedTier) && ! ($validated['translate'] ?? false),
                    'speed' => $studioOptions['speed'],
                    'pitch' => $studioOptions['pitch'],
                    // Only on plans with sound environments (or a member given them for a while), and only when this server can add them.
                    'audio_effect' => PlanFeatures::userHas($request->user(), $activePlan, PlanFeatures::EFFECTS) && AudioEffects::available()
                        ? ($validated['audio_effect'] ?? null)
                        : null,
                    'is_dialogue' => $dialogueEnabled
                        && $requestedTier !== VoiceTier::STANDARD
                        && ($validated['is_dialogue'] ?? false),
                    'dialogue_metadata' => ($dialogueEnabled
                        && $requestedTier !== VoiceTier::STANDARD
                        && ($validated['is_dialogue'] ?? false)
                        && ! empty($validated['dialogue_speakers']))
                        ? ['speakers' => $validated['dialogue_speakers']]
                        : null,
                    'billed_to_pack' => $reservation['billed_to_pack'],
                    'usage_period' => $reservation['period'],
                ],
            ));
        } catch (OutOfCredits $refused) {
            $refused->freeCharacters = (bool) rescue(fn (): bool => StudioHandOver::freeCanMake($request->user(), $request, $text), false);
            throw $refused;
        }

        $job = $recorded['job'];

        // A long text is made after the reply, so no time limit of the web server can
        // cut it short: the member is answered at once and the page checks on it.
        $madeAfterReply = GenerateAudioJob::runsAfterResponse($estimate['chars'], $job->is_dialogue
            && DialogueSpeakers::takesLong((array) ($job->dialogue_metadata['speakers'] ?? []), $job->dialect, $text, (bool) $job->translate));
        if ($madeAfterReply) {
            GenerateAudioJob::runAfterResponse((int) $job->id);
        } else {
            try {
                // Dashboard flow is intentionally synchronous for immediate UX.
                GenerateAudioJob::dispatchSync($job->id);
            } catch (\Throwable) {
                // Job failed — status will be checked below.
            }

            // A failed generation has given its credits back itself; one the job's own
            // error handling never reached is failed and refunded here, exactly once.
            app(MemberUsageMeter::class)->failAndRefund((int) $job->id, GenerationMessage::stored('ui.backend.dashboard_voice_generation_failed_try_again'), ['processing']);
        }

        $job->refresh();
        $counter = CreditPeriod::counter($userId);

        $baseQuery = $this->userHistoryQuery($userId);
        $stats = [
            'processing' => (clone $baseQuery)->whereIn('status', ['queued', 'processing'])->count(),
            'done' => (clone $baseQuery)->where('status', 'done')->count(),
            'failed' => (clone $baseQuery)->where('status', 'failed')->count(),
            'total' => (clone $baseQuery)->count(),
        ];

        if ($job->billed_to_pack) {
            // This voice may have used up the pack: what is left is then the plan's own again, as a reload would say.
            $quotaPlan = $this->planAccessService->resolveQuotaPlanForUserId($userId, $this->planAccessService->resolveAccessPlanForUserId($userId));
        }
        $usageSnapshot = UsageSnapshot::for($userId, $quotaPlan, $counter);
        $voiceNameMap = $this->voiceNameMapForUser($userId);

        if ($madeAfterReply) {
            $message = __('ui.backend.dashboard_voice_being_made');

            // Accepted and being made: the history shows it, and the page checks on it.
            return $request->expectsJson()
                ? response()->json([
                    'ok' => true,
                    'message' => $message,
                    'job' => $this->buildJobPayload($job, $voiceNameMap),
                    'usage' => $usageSnapshot,
                    'stats' => $stats,
                ], 202)
                : redirect()->route('dashboard')->with('ok', $message);
        }

        if ($request->expectsJson()) {
            $isDone = $job->status === 'done';
            $statusCode = $isDone ? 200 : 422;

            return response()->json([
                'ok' => $isDone,
                'message' => $isDone
                    ? ($this->environmentNote($job) ?? __('ui.backend.dashboard_voice_generated'))
                    : (GenerationMessage::forDisplay($job->error_message) ?: __('ui.backend.dashboard_voice_generation_failed_try_again')),
                'job' => $this->buildJobPayload($job, $voiceNameMap),
                'usage' => $usageSnapshot,
                'stats' => $stats,
            ], $statusCode);
        }

        $isDone = $job->status === 'done';

        return redirect()->route('dashboard')->with(
            $isDone ? 'ok' : 'error',
            $isDone ? ($this->environmentNote($job) ?? __('ui.backend.dashboard_voice_generated')) : __('ui.backend.dashboard_voice_generation_failed_check_jobs')
        );
    }

    /**
     * One of the member's own generations, as the history shows it: the page
     * checks on a voice still being made until it is done or failed. Once it has
     * finished, the usage and the counts come with it, as they have changed.
     */
    public function show(Request $request, AudioGeneration $job)
    {
        $userId = (int) auth()->id();
        if ((int) $job->user_id !== $userId) {
            abort(404);
        }

        $payload = [
            'ok' => true,
            'job' => $this->buildJobPayload($job, $this->voiceNameMapForUser($userId)),
        ];
        if (in_array($job->status, ['done', 'failed'], true)) {
            $activePlan = $this->planAccessService->resolveAccessPlanForUserId($userId);
            $quotaPlan = $this->planAccessService->resolveQuotaPlanForUserId($userId, $activePlan);
            $payload['usage'] = UsageSnapshot::for($userId, $quotaPlan, CreditPeriod::counter($userId));
            $payload['stats'] = $this->historyStats($userId);
        }

        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }

    /** "Credit usage" as the page shows it, for the page to read again after a voice (html: '' when nothing was used). */
    public function usageBreakdown(Request $request): JsonResponse
    {
        return response()
            ->json(['ok' => true, 'html' => trim(view('components.usage.breakdown', CreditUsage::box($request->user()))->render())])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * The member's newest few generations made after the given one, newest
     * first. When a Generate reply never came (a gateway timeout, a dropped
     * connection), the page finds the voice that request made, instead of the
     * member making and paying for it twice.
     */
    public function latest(Request $request)
    {
        $userId = (int) auth()->id();
        $voiceNameMap = $this->voiceNameMapForUser($userId);

        $jobs = $this->userHistoryQuery($userId)
            ->select(AudioGeneration::memberNewestColumns())
            ->with('textItem:id,title')
            ->where('id', '>', max(0, (int) $request->integer('after')))
            ->latest('id')
            ->limit(5)
            ->get()
            ->tap(fn ($found) => app(VoiceRatings::class)->forPage(VoiceRating::KIND_AUDIO, $found->pluck('id')->all()))
            ->map(fn (AudioGeneration $job): array => $this->buildJobPayload($job, $voiceNameMap))
            ->values()
            ->all();

        return response()->json(['ok' => true, 'jobs' => $jobs])->header('Cache-Control', 'no-store, private');
    }

    /**
     * The member's next page of generations older than the given one, newest
     * first: the studio lists the latest 500, and "Show older voices" fetches
     * the rest, so no plan's history (Studio Max's without a limit) is cut short.
     * next_before is where the page after goes on from, null at the oldest.
     */
    public function older(Request $request)
    {
        $userId = (int) auth()->id();
        $voiceNameMap = $this->voiceNameMapForUser($userId);

        $jobs = $this->userHistoryQuery($userId)
            ->select(AudioGeneration::memberNewestColumns())
            ->with('textItem:id,title')
            ->where('id', '<', max(0, (int) $request->integer('before')))
            ->latest('id')
            ->limit(self::HISTORY_PAGE + 1)
            ->get();
        $hasMore = $jobs->count() > self::HISTORY_PAGE;
        $jobs = $jobs->take(self::HISTORY_PAGE);
        app(VoiceRatings::class)->forPage(VoiceRating::KIND_AUDIO, $jobs->pluck('id')->all());

        return response()->json([
            'ok' => true,
            'jobs' => $jobs->map(fn (AudioGeneration $job): array => $this->buildJobPayload($job, $voiceNameMap))->values()->all(),
            'next_before' => $hasMore ? (int) $jobs->last()->id : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * A fresh form token for a page left open so long that its own has expired
     * (every request then fails with 419): the page sends its request once more
     * with this one (listenFetchWithFreshCsrf in the studio).
     */
    public function csrfToken(Request $request)
    {
        return response()->json(['ok' => true, 'token' => csrf_token()])->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, AudioGeneration $job)
    {
        $userId = (int) auth()->id();
        // A voice an admin hid is kept for the admin: the member cannot delete it either.
        if ((int) $job->user_id !== $userId || HiddenAudio::isHidden($job)) {
            abort(404);
        }

        // Still being made: its credits are only given back once it finishes or fails, so
        // deleting it now would lose them. One stuck for long can go (not a developer API
        // one: those are failed and refunded on their own).
        if (in_array($job->status, ['queued', 'processing'], true) && ($job->api_key_id || $job->updated_at?->gt(now()->subMinutes(30)))) {
            $message = __('ui.backend.dashboard_voice_delete_in_progress');

            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => $message], 409)
                : redirect()->route('dashboard')->with('error', $message);
        }

        // A stuck one is failed and its credits given back first, so deleting it loses nothing.
        if (in_array($job->status, ['queued', 'processing'], true)) {
            app(MemberUsageMeter::class)->failAndRefund((int) $job->id, GenerationMessage::stored('ui.backend.generation_stuck_refunded'));
        }

        $deletedId = (int) $job->id;
        // Its audio goes too: until a file is deleted, anyone with its address can play it.
        $job->deleteWithAudio();

        $baseQuery = $this->userHistoryQuery($userId);
        $stats = [
            'processing' => (clone $baseQuery)->whereIn('status', ['queued', 'processing'])->count(),
            'done' => (clone $baseQuery)->where('status', 'done')->count(),
            'failed' => (clone $baseQuery)->where('status', 'failed')->count(),
            'total' => (clone $baseQuery)->count(),
        ];
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'deleted_id' => $deletedId,
                'message' => __('ui.backend.dashboard_voice_deleted'),
                'stats' => $stats,
            ]);
        }

        return redirect()->route('dashboard')->with('ok', __('ui.backend.dashboard_voice_deleted'));
    }

    public function destroyDemo(Request $request, DemoVoiceGeneration $generation)
    {
        $userId = (int) auth()->id();
        if ((int) $generation->user_id !== $userId) {
            abort(404);
        }

        // The row stays: the demo allowance adds up the member's demo rows, so
        // deleting one must not give its characters back. Without its audio it
        // drops out of the member's history (which lists only rows with audio),
        // its texts are emptied, and its files go too (the speech cache's copy
        // made from it included) unless another row still plays them.
        $deletedId = (int) $generation->id;
        $audioPath = trim((string) $generation->audio_path);
        $metadata = is_array($generation->metadata) ? $generation->metadata : [];
        $generation->forceFill([
            'audio_path' => null,
            'input_text' => '',
            'speech_text' => null,
            'style_prompt' => null,
            'metadata' => $metadata + ['deleted_by_member_at' => now()->toIso8601String()],
        ])->save();

        AudioFiles::deleteUnused([$audioPath, $metadata['cache_copy'] ?? null]);

        $baseQuery = $this->userHistoryQuery($userId);
        $stats = [
            'processing' => (clone $baseQuery)->whereIn('status', ['queued', 'processing'])->count(),
            'done' => (clone $baseQuery)->where('status', 'done')->count(),
            'failed' => (clone $baseQuery)->where('status', 'failed')->count(),
            'total' => (clone $baseQuery)->count(),
        ];
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'deleted_id' => $deletedId,
                'message' => __('ui.backend.dashboard_voice_deleted'),
                'stats' => $stats,
            ]);
        }

        return redirect()->route('dashboard')->with('ok', __('ui.backend.dashboard_voice_deleted'));
    }

    private function normalizeVoiceSelection(string $language, ?string $voiceKey, string $tier): string
    {
        $voiceKey = trim((string) $voiceKey);
        $preferredProvider = VoiceCatalog::preferredProviderForTier($tier);

        if ($voiceKey === '') {
            $defaultVoice = VoiceCatalog::defaultForLanguageAndProvider($language, $tier, $preferredProvider);
            if ($defaultVoice === '') {
                throw ValidationException::withMessages([
                    'target_language' => __('ui.backend.dashboard_language_not_available_for_tier'),
                ]);
            }

            return $defaultVoice;
        }

        $voiceName = VoiceCatalog::nameFromKeyForLanguageAndProvider($language, $voiceKey, $tier, $preferredProvider);
        if (! $voiceName) {
            throw ValidationException::withMessages([
                'voice_key' => __('ui.backend.dashboard_speaker_not_available'),
            ]);
        }

        return $voiceName;
    }

    private function rejectTierAccess(Request $request)
    {
        $message = __('ui.backend.dashboard_upgrade_for_quality');

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => false,
                'message' => $message,
            ], 403);
        }

        abort(403, $message);
    }

    private function extensionApiState(?object $user): array
    {
        $last4 = trim((string) ($user?->api_key_last4 ?? ''));

        return [
            'has_api_key' => (bool) ($user?->api_key_hash ?? false),
            'masked_key' => $last4 !== '' ? 'lk_live_****'.$last4 : null,
            'api_key_created_human' => $user?->api_key_created_at?->diffForHumans(),
        ];
    }

    /**
     * What members without a paid plan are offered: a one-time pack when one
     * is on sale, and the cheapest monthly plans. Null for members on a plan
     * or in a trial.
     *
     * @param  array<string, mixed>  $usageSnapshot
     * @return array{state:string, options:list<array<string, mixed>>}|null
     */
    private function packOffer(Request $request, array $usageSnapshot): ?array
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $current = $this->planAccessService->resolveActivePlanForUserId((int) $user->id);
        if ((int) ($current?->price_cents ?? 0) > 0 || $this->planAccessService->userHasUnpaidTrialWindow((int) $user->id)) {
            return null;
        }

        $pricing = app(LocalizedPricingService::class);
        $country = $pricing->resolveCountryContext($request);
        $locale = app()->getLocale();
        $price = static function (Plan $plan) use ($pricing, $country, $locale): string {
            $method = $pricing->preferredManualMethodForPlan($plan, $country);
            $quote = ($method ? $pricing->manualQuoteForPlan($plan, 'monthly', $country, $method, $locale) : null)
                ?? $pricing->convertedQuoteFromUsd((int) $plan->getEffectivePriceCents(), 'monthly', $country, 'stripe', $locale);

            return (string) $quote['amount_formatted'];
        };

        $state = match (true) {
            $usageSnapshot['mode'] === 'pack' => 'has_pack',
            $usageSnapshot['remaining_chars'] < Credits::PER_SECOND => 'no_chars',
            default => 'free_chars',
        };

        $perMonth = __('ui.pricing.per_month_short');
        $card = static function (Plan $plan, string $period, string $headline, string $url, string $cta) use ($price, $locale): array {
            $lines = PlanPricingLines::forPlan($plan, $locale);

            return [
                'name' => $plan->getLocalizedName($locale),
                'description' => $plan->getLocalizedDescription($locale),
                'price' => $price($plan),
                'period' => $period,
                'headline' => $headline,
                'lines' => array_slice($lines, 0, 5),
                'more_lines' => max(0, count($lines) - 5),
                'cta' => $plan->getLocalizedButtonText($locale) ?: $cta,
                'url' => $url,
                'featured' => (bool) $plan->is_featured,
            ];
        };

        $options = [];
        $packs = app(CharPackService::class);
        $pack = $packs->offeredPack();
        if ($pack && $packs->canBuy($user, $pack)) {
            $options[] = $card(
                $pack,
                __('ui.pack.one_time'),
                __('ui.pack.headline', ['count' => number_format((int) $pack->monthly_chars), 'days' => $pack->packDays()]),
                route('billing.pack'),
                $state === 'has_pack' ? __('ui.pack.offer_get_more') : __('ui.pack.offer_get_pack'),
            );
        }

        $plans = Plan::query()
            ->subscriptionPlans()
            ->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->orderBy('price_cents')
            ->limit($options === [] ? 2 : 1)
            ->get();
        foreach ($plans as $plan) {
            $options[] = $card(
                $plan,
                $perMonth,
                number_format((int) $plan->monthly_chars).' '.__('ui.pricing.characters_per_month'),
                route('billing.page', ['plan' => $plan->slug]),
                __('ui.pack.offer_choose_plan', ['name' => $plan->getLocalizedName($locale)]),
            );
        }

        if ($options === []) {
            return null;
        }

        return [
            'state' => $state,
            'options' => $options,
        ];
    }

    private function buildJobPayload(AudioGeneration $job, array $voiceNameMap): array
    {
        $job->loadMissing('textItem:id,title');
        $canReuse = $job->hasReusableSettings();

        return [
            'id' => (int) $job->id,
            'display_number' => $job->displayNumber(),
            'title' => (string) ($job->textItem?->title ?? ''),
            'text_excerpt' => (string) Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $job->input_text)), 42, ''),
            // The card's title in the history when the voice has no name: the start of its text.
            'text_preview' => (string) Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $job->input_text)), 110, '…'),
            'status' => (string) $job->status,
            'source_language' => $job->source_language ?: '-',
            'target_language' => (string) $job->target_language,
            'voice_label' => $job->dialogueNames() ?? $this->localizedVoiceLabel($job->voice_name, $voiceNameMap),
            'voice_tier' => VoiceTier::label((string) ($job->voice_tier ?: VoiceTier::STANDARD)),
            'translate' => (bool) $job->translate,
            'duration_seconds' => $job->duration_seconds ? (int) $job->duration_seconds : null,
            'audio_url' => AudioUrl::fromPath($job->audio_path),
            'error_message' => GenerationMessage::forDisplay($job->error_message),
            'note' => $this->environmentNote($job),
            'created_human' => $job->created_at?->diffForHumans(),
            'created_at_ts' => $job->created_at?->getTimestamp(),
            'can_reuse_settings' => $canReuse,
            'reuse_url' => $canReuse
                ? route('dashboard', ['reuse' => $job->displayNumber()]).'#generateVoiceSection'
                : null,
            'is_demo_history' => false,
            'row_key' => 'audio:'.$job->id,
            // The member's "Did this sound right?" on it, if any.
            'rating' => app(VoiceRatings::class)->forClip(VoiceRating::KIND_AUDIO, (int) $job->id),
        ];
    }

    /**
     * What a finished voice tells its member beyond being ready: the sound
     * environment they chose, when it could not be added (GenerateAudioJob).
     */
    private function environmentNote(AudioGeneration $job): ?string
    {
        $effect = (string) (($job->settings_snapshot ?? [])['audio_effect_not_added'] ?? '');

        return $job->status === 'done' && $effect !== ''
            ? __('ui.backend.environment_not_added', ['environment' => AudioEffects::label($effect, app()->getLocale() === 'ar')])
            : null;
    }

    /**
     * Catalog labels plus the owner's cloned voices, keyed the same way
     * a generation stores them (`cloned_{id}`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function voiceNameMapForUser(int $userId): array
    {
        $map = VoiceCatalog::mapByName();

        ClonedVoice::withTrashed()
            ->where('user_id', $userId)
            ->get(['id', 'name'])
            ->each(function (ClonedVoice $voice) use (&$map): void {
                $name = trim((string) $voice->name);
                if ($name === '') {
                    return;
                }

                $key = 'cloned_'.$voice->id;
                $map[$key] = [
                    'key' => $key,
                    'label' => $name,
                    'label_ar' => $name,
                ];
            });

        DesignedVoice::withTrashed()
            ->where('user_id', $userId)
            ->whereNotNull('name')
            ->get(['id', 'name'])
            ->each(function (DesignedVoice $voice) use (&$map): void {
                $name = trim((string) $voice->name);
                if ($name !== '') {
                    $map[$voice->voiceKey()] = ['key' => $voice->voiceKey(), 'label' => $name, 'label_ar' => $name];
                }
            });

        return $map;
    }

    private function localizedVoiceLabel(?string $voiceName, array $voiceNameMap): string
    {
        $entry = $voiceNameMap[(string) $voiceName] ?? null;
        if (! is_array($entry)) {
            return __('ui.dashboard.default_speaker');
        }

        $isArabicLocale = app()->getLocale() === 'ar';
        $label = $isArabicLocale
            ? ($entry['label_ar'] ?? $entry['label'] ?? __('ui.dashboard.default_speaker'))
            : ($entry['label'] ?? __('ui.dashboard.default_speaker'));

        return ltrim(trim((string) $label), '+');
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
     * @param  array{dialect:mixed,performance_style:mixed,style_prompt:mixed,emotion:mixed,speed:mixed,pitch:mixed}  $options
     * @return array{dialect:?string,performance_style:string,style_prompt:?string,emotion:string,speed:float,pitch:float}
     */
    private function sanitizeStudioOptionsForTier(string $tier, array $options, ?Plan $plan = null): array
    {
        $normalizedTier = VoiceTier::normalize($tier);

        // Standard tier: no performance controls — use defaults only.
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
        if ($this->planAllowsCustomPrompt($plan)) {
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
     * The history's counts, as the page shows them.
     *
     * @return array{processing:int, done:int, failed:int, total:int}
     */
    private function historyStats(int $userId): array
    {
        $baseQuery = $this->userHistoryQuery($userId);

        return [
            'processing' => (clone $baseQuery)->whereIn('status', ['queued', 'processing'])->count(),
            'done' => (clone $baseQuery)->where('status', 'done')->count(),
            'failed' => (clone $baseQuery)->where('status', 'failed')->count(),
            'total' => (clone $baseQuery)->count(),
        ];
    }

    private function userHistoryQuery(int $userId)
    {
        // Never a voice an admin hid from the member: it cannot be listed, played, reused,
        // downloaded or deleted from here (App\Support\HiddenAudio).
        return HiddenAudio::visible(AudioGeneration::query())
            ->where('user_id', $userId)
            ->where(function ($query): void {
                $query->whereDoesntHave('textItem')
                    ->orWhereHas('textItem', static function ($textItemQuery): void {
                        $textItemQuery->where('source_type', '<>', 'demo');
                    });
            });
    }

    private function isPaidPlan(?Plan $plan): bool
    {
        if (! $plan) {
            return false;
        }

        $slug = strtolower(trim((string) ($plan->slug ?? '')));
        $priceCents = (int) ($plan->price_cents ?? 0);

        return $priceCents > 0 || ($slug !== '' && $slug !== 'free');
    }

    /**
     * The options the member's plan leaves out. On a plan each button names the plan that has the
     * option; on the free plan every plan is a step up, so one line says it for all the options of a
     * card ('quiet', components/voice-studio/plan-line).
     *
     * @return array<string, array{url: string, plan: ?string, none?: bool, quiet?: bool, higher?: bool}|null>
     */
    private function featureLocks(?Plan $plan, string $planTier, bool $showcase, bool $dialogueEnabled, bool $free): array
    {
        $arabic = app()->getLocale() === 'ar';
        $premium = $planTier === VoiceTier::HD;
        $locks = [
            PlanFeatures::STUDIO => PlanFeatures::lock(PlanFeatures::STUDIO, $premium, $arabic),
            PlanFeatures::EFFECTS => PlanFeatures::lock(PlanFeatures::EFFECTS, $showcase || PlanFeatures::userHas(auth()->user(), $plan, PlanFeatures::EFFECTS), $arabic),
            PlanFeatures::DIALOGUE => PlanFeatures::lock(PlanFeatures::DIALOGUE, $premium && $dialogueEnabled, $arabic),
        ];

        if ($free) {
            foreach ($locks as $feature => $lock) {
                if ($lock && empty($lock['none'])) {
                    $locks[$feature] = ['url' => route('pricing'), 'plan' => null, 'quiet' => true, 'higher' => PlanFeatures::onlyOnHigherPlans($feature)];
                }
            }
        }

        return $locks;
    }

    /**
     * Reuse brings back what the voice was made with, as far as the member's plan has it
     * today: a speaker, option or mode the plan lacks is left out, so the studio shows
     * what will be used (its default) rather than a choice that can't be made.
     *
     * @param  array<string, mixed>  $preset  AudioGeneration::reusableSettings() and the text
     * @param  array<string, mixed>  $locks  featureLocks()
     * @param  array<string, mixed>  $catalog  the plan's speakers by language
     * @param  list<string>  $clonedKeys  the member's ready cloned and designed voices (cloned_12, designed_3)
     * @return array<string, mixed> with plan_left_out: whether anything chosen was left out
     */
    private function reuseForPlan(array $preset, string $planTier, array $locks, array $catalog, array $clonedKeys, bool $customPrompt): array
    {
        $leave = [];
        if ($planTier !== VoiceTier::HD) {
            array_push($leave, 'dialect', 'dialect_auto', 'performance_style', 'style_prompt', 'emotion', KeepWords::KEY);
        }
        if (! $customPrompt) {
            $leave[] = 'style_prompt';
        }
        if ($locks[PlanFeatures::STUDIO] ?? null) {
            array_push($leave, 'speed', 'pitch');
        }
        if ($locks[PlanFeatures::DIALOGUE] ?? null) {
            array_push($leave, 'is_dialogue', 'dialogue_speakers');
        }
        if ($locks[PlanFeatures::EFFECTS] ?? null) {
            $leave[] = 'audio_effect';
        }
        $voiceKey = (string) ($preset['voice_key'] ?? '');
        $speakers = $catalog[SpeechLanguages::voiceLanguage((string) ($preset['target_language'] ?? 'ar'))] ?? [];
        if ($voiceKey !== '' && ! in_array($voiceKey, $clonedKeys, true) && ! collect($speakers)->contains('key', $voiceKey)) {
            $leave[] = 'voice_key';
        }
        // A dialogue's speaker whose designed or cloned voice is gone comes back with a studio voice in its place.
        $lostSpeaker = collect((array) ($preset['dialogue_speakers'] ?? []))
            ->contains(fn (mixed $speaker): bool => DialogueSpeakers::isOwnVoice((string) data_get($speaker, 'voice')) && ! in_array(data_get($speaker, 'voice'), $clonedKeys, true));

        // Only a real choice counts as left out: not "off", nor normal speed and pitch.
        $chosen = fn (string $key): bool => match ($key) {
            'speed' => isset($preset[$key]) && (float) $preset[$key] !== 1.0,
            'pitch' => isset($preset[$key]) && (float) $preset[$key] !== 0.0,
            default => ! in_array($preset[$key] ?? null, [null, false, '', []], true),
        };
        $leftOut = array_filter(array_unique($leave), $chosen);

        return ['plan_left_out' => $leftOut !== [] || $lostSpeaker] + array_diff_key($preset, array_flip($leave));
    }

    private function planAllowsCustomPrompt(?Plan $plan): bool
    {
        return (bool) $plan?->allowsCustomPrompt();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildDemoHistoryJobs(int $userId, ?Plan $activePlan, array $voiceNameMap): array
    {
        if (! $this->isPaidPlan($activePlan)) {
            return [];
        }

        $sequenceByDemoId = [];
        $demoIds = DemoVoiceGeneration::query()
            ->where('user_id', $userId)
            ->whereNotNull('audio_path')
            ->where('audio_path', '<>', '')
            ->orderBy('id')
            ->pluck('id')
            ->all();
        foreach ($demoIds as $index => $id) {
            $sequenceByDemoId[(int) $id] = $index + 1;
        }

        $demoRows = DemoVoiceGeneration::query()
            ->where('user_id', $userId)
            ->whereNotNull('audio_path')
            ->where('audio_path', '<>', '')
            ->latest()
            ->limit(250)
            ->get();

        return $demoRows->map(function (DemoVoiceGeneration $demo) use ($voiceNameMap, $sequenceByDemoId): array {
            $rawText = trim((string) ($demo->input_text ?: $demo->speech_text ?: ''));
            $textExcerpt = Str::limit(trim((string) preg_replace('/\s+/u', ' ', $rawText)), 42, '');
            $voiceName = trim((string) ($demo->voice_name ?? ''));
            $voiceLabel = $voiceName !== ''
                ? $this->localizedVoiceLabel($voiceName, $voiceNameMap)
                : ltrim(trim((string) ($demo->voice_label ?: __('ui.dashboard.default_speaker'))), '+');
            $displaySequence = (int) ($sequenceByDemoId[(int) $demo->id] ?? (int) $demo->id);
            $demoReusableSettings = $this->reusableSettingsFromDemo($demo);
            $canReuseSettings = $demoReusableSettings !== null;

            return [
                'id' => (int) $demo->id,
                'row_key' => 'demo:'.$demo->id,
                'display_number' => 'D-'.$displaySequence,
                'title' => $textExcerpt !== ''
                    ? $textExcerpt
                    : 'From Demo',
                'text_excerpt' => $textExcerpt,
                'status' => 'done',
                'source_language' => (string) ($demo->source_language ?: '-'),
                'target_language' => (string) ($demo->target_language ?: ($demo->source_language ?: 'ar')),
                'voice_label' => $voiceLabel,
                'voice_tier' => VoiceTier::label((string) ($demo->voice_tier ?: VoiceTier::STANDARD)),
                'translate' => (bool) $demo->translate,
                'duration_seconds' => $demo->duration_seconds ? (int) $demo->duration_seconds : null,
                'audio_url' => AudioUrl::fromPath((string) $demo->audio_path),
                'error_message' => null,
                'created_human' => $demo->created_at?->diffForHumans(),
                'created_at_ts' => $demo->created_at?->getTimestamp(),
                'can_reuse_settings' => $canReuseSettings,
                'reuse_url' => $canReuseSettings
                    ? route('dashboard', ['reuse_demo' => (int) $demo->id]).'#generateVoiceSection'
                    : null,
                'is_demo_history' => true,
            ];
        })->values()->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reusableSettingsFromDemo(DemoVoiceGeneration $demo): ?array
    {
        $targetLanguage = trim((string) ($demo->target_language ?: ($demo->source_language ?: 'ar')));
        $voiceTier = VoiceTier::normalize((string) ($demo->voice_tier ?: VoiceTier::STANDARD));
        $voiceName = trim((string) ($demo->voice_name ?? ''));
        $voiceMeta = $voiceName !== '' ? VoiceCatalog::voiceMeta($voiceName) : null;
        $voiceKey = is_array($voiceMeta) ? trim((string) ($voiceMeta['key'] ?? '')) : '';

        $common = [
            'voice_tier' => $voiceTier,
            'voice_name' => $voiceName !== '' ? $voiceName : null,
            'voice_key' => $voiceKey !== '' ? $voiceKey : null,
            'target_language' => $targetLanguage !== '' ? $targetLanguage : 'ar',
            'translate' => (bool) $demo->translate,
            'is_dialogue' => false,
        ];
        // As in AudioGeneration::reusableSettings(): a standard voice chooses no style, emotion, dialect or speed.
        if ($voiceTier !== VoiceTier::HD) {
            return array_filter($common, static fn (mixed $value): bool => $value !== null && $value !== '');
        }
        $dialect = trim((string) ($demo->dialect ?? ''));
        $settings = $common + [
            'dialect' => $dialect ?: null,
            'dialect_auto' => $dialect === '' && in_array($common['target_language'], ['ar', 'en'], true),
            'performance_style' => trim((string) ($demo->performance_style ?? '')) ?: null,
            'style_prompt' => trim((string) ($demo->style_prompt ?? '')) ?: null,
            'emotion' => trim((string) ($demo->emotion ?? '')) ?: null,
            'speed' => $demo->speed !== null ? (float) $demo->speed : null,
            'pitch' => $demo->pitch !== null ? (float) $demo->pitch : null,
        ];
        $onDefault = data_get($demo->metadata, 'on_default');
        $settings = TtsStudioConfig::reusedAsChosen($settings, is_array($onDefault) ? $onDefault : null, $settings['target_language']);

        $normalized = array_filter($settings, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        return $normalized === [] ? null : $normalized;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildDemoReusePreset(?DemoVoiceGeneration $demo): ?array
    {
        if (! $demo) {
            return null;
        }

        $content = trim((string) ($demo->input_text ?: $demo->speech_text ?: ''));
        if ($content === '') {
            return null;
        }

        $settings = $this->reusableSettingsFromDemo($demo);
        if ($settings === null) {
            return null;
        }

        $displaySequence = (int) DemoVoiceGeneration::query()
            ->where('user_id', (int) $demo->user_id)
            ->whereNotNull('audio_path')
            ->where('audio_path', '<>', '')
            ->where('id', '<=', (int) $demo->id)
            ->count();

        return array_merge(
            $settings,
            [
                'job_id' => 'demo:'.$demo->id,
                'display_number' => 'D-'.$displaySequence,
                'title' => (string) Str::limit(trim((string) preg_replace('/\s+/u', ' ', $content)), 90, ''),
                'content' => $content,
            ],
        );
    }
}
