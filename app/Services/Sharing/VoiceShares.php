<?php

namespace App\Services\Sharing;

use App\Http\Middleware\CaptureAdClickId;
use App\Mcp\SpeechLinks;
use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\User;
use App\Models\VoiceSample;
use App\Models\VoiceShare;
use App\Models\VoiceShareListener;
use App\Models\VoiceShareSignup;
use App\Services\LocalizedPricingService;
use App\Support\HiddenAudio;
use App\Support\SpeakerAvatar;
use App\Support\VoiceCatalog;
use App\Support\VoiceFlag;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

/**
 * "Share this voice": a member makes a link to one of their voices (History's ⋯ in the studio,
 * the free demo's result), and anyone holding it can open /{locale}/s/{token} and play it
 * (VoiceShareController). One link per voice; stopping it ends it for good, and sharing the
 * voice again makes a new link, so a link handed out before never works again.
 *
 * A link lasts as long as the member's plan keeps the voice in their history (the plan's audio
 * history days, from when the voice was made; no end on a plan that keeps voices always), and
 * ends at once when the voice is deleted or an admin hides it.
 *
 * The page never shows the member's text, their name or a voice they made of a person
 * (a cloned or designed voice is "Custom voice" with the orb, never its own label).
 *
 * An admin can also make a link to one of the site's own voice samples (shareSample, Voice
 * samples → Share link): the same page, with no end date, for the site's emails and messages.
 *
 * What happens to it is kept for Content → Shared voices: how the member sent it (copied, the
 * phone's share sheet, the file), the page opened by people (not chat apps reading the link),
 * who played it (VoiceShareListener) and the accounts made after opening it (VoiceShareSignup).
 * The counts belong to the voice: sharing it again after a stop keeps them.
 */
final class VoiceShares
{
    public const KINDS = [VoiceShare::KIND_AUDIO, VoiceShare::KIND_DEMO];

    /** How a member sent the link (the Share panel tells): the column each one counts in. */
    public const SENT = ['copy' => 'copies', 'sheet' => 'sheet_shares', 'file' => 'file_sends'];

    /** A link's page: /ar/s/{token} (the language may be left out). */
    private const PAGE_PATH = '#^(?:/(?:ar|en))?/s/([A-Za-z0-9]{10,16})/?$#';

    /** Programs that read a link to show its card, not people: chat apps, search engines, previews, scripts. */
    private const READERS = '/(?<!cu)bot\b|bot\/|crawl|spider|slurp|facebookexternalhit|facebookcatalog|meta-externalagent|whatsapp\/|snap url preview|slack-imgproxy|preview|embedly|headless|lighthouse|curl\/|wget|python|go-http|okhttp|java\/|httpclient|axios|node-fetch|guzzle/i';

    private static ?bool $ready = null;

    private static ?bool $statsReady = null;

    private static ?bool $adminReady = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('voice_shares');
    }

    /** For the tests, which run the migration after the first check. */
    public static function forgetReady(): void
    {
        self::$ready = null;
        self::$statsReady = null;
        self::$adminReady = null;
    }

    /** Whether what happens to the links can be kept (the stats migration has run). */
    public static function statsReady(): bool
    {
        return self::$statsReady ??= self::ready()
            && Schema::hasTable('voice_share_listeners')
            && Schema::hasTable('voice_share_signups')
            && Schema::hasColumn('voice_shares', 'opens');
    }

    /** Whether admins can make links (the made_by migration has run). */
    public static function adminReady(): bool
    {
        return self::$adminReady ??= self::ready() && Schema::hasColumn('voice_shares', 'made_by');
    }

    /** The link a page address is for (/ar/s/{token}), or null. */
    public static function tokenFromPath(?string $path): ?string
    {
        return is_string($path) && preg_match(self::PAGE_PATH, $path, $m) === 1 ? $m[1] : null;
    }

    /** Whether the page is being read by a program (a chat app making the link's card, a search engine), not a person. */
    public static function isReader(?string $userAgent): bool
    {
        $userAgent = trim((string) $userAgent);

        return $userAgent === '' || preg_match(self::READERS, $userAgent) === 1;
    }

    /**
     * The voice's link, made now if it has none (or its last one was stopped).
     *
     * @return array{share: VoiceShare, existed: bool}
     *
     * @throws DomainException when the voice is not the member's, is not made, or is past its history days
     */
    public function share(User $user, string $kind, int $clipId, string $locale): array
    {
        $clip = $this->ownedClip($user, $kind, $clipId);
        $expires = $this->expiresAt($user, $clip);
        if ($expires !== null && ! $expires->isFuture()) {
            throw new DomainException('expired');
        }

        return Cache::lock("voice-share:{$kind}:{$clipId}", 10)->block(5, function () use ($user, $kind, $clipId, $clip, $locale, $expires): array {
            $share = VoiceShare::query()->where('clip_kind', $kind)->where('clip_id', $clipId)->first();
            if ($share !== null && $share->isLive()) {
                return ['share' => $share, 'existed' => true];
            }

            $attributes = $this->snapshot($clip) + [
                'user_id' => (int) $user->id,
                'locale' => $locale === 'en' ? 'en' : 'ar',
                'expires_at' => $expires,
                'stopped_at' => null,
                'token' => $this->newToken(),
            ];

            if ($share === null) {
                $share = VoiceShare::query()->create($attributes + ['clip_kind' => $kind, 'clip_id' => $clipId]);
            } else {
                // Shared again after it was stopped: a new address, so the old one stays dead. Its counts stay.
                $share->fill($attributes)->save();
            }

            return ['share' => $share, 'existed' => false];
        });
    }

    /** Ends the voice's link for good. False: it had none that worked. */
    public function stop(User $user, string $kind, int $clipId): bool
    {
        if (! in_array($kind, self::KINDS, true)) {
            return false;
        }

        return VoiceShare::query()
            ->where('clip_kind', $kind)->where('clip_id', $clipId)->where('user_id', $user->id)
            ->whereNull('stopped_at')
            ->update(['stopped_at' => now(), 'updated_at' => now()]) > 0;
    }

    /**
     * An admin's link to any member's voice (Audio Generations → Share link). The voice keeps one
     * link: one that works now is given back, whoever made it. A new one is the member's voice
     * marked with the admin who made it, has no end date, and ends when it is stopped, when the
     * member deletes the voice or when an admin hides it. The member sees it in their own Share
     * panel and can stop it there.
     *
     * @return array{share: VoiceShare, existed: bool}
     *
     * @throws DomainException when the voice is hidden, not made, or its file is gone
     */
    public function shareAsAdmin(User $admin, AudioGeneration $voice, string $locale): array
    {
        if (! self::adminReady()) {
            throw new DomainException('missing');
        }
        $clip = HiddenAudio::visible(AudioGeneration::query())->whereKey($voice->getKey())->first();
        if ($clip === null || $clip->user_id === null || strtolower((string) $clip->status) !== 'done' || ! $this->fileThere((string) $clip->audio_path)) {
            throw new DomainException('missing');
        }
        $kind = VoiceShare::KIND_AUDIO;
        $clipId = (int) $clip->id;

        return Cache::lock("voice-share:{$kind}:{$clipId}", 10)->block(5, function () use ($admin, $kind, $clipId, $clip, $locale): array {
            $share = VoiceShare::query()->where('clip_kind', $kind)->where('clip_id', $clipId)->first();
            if ($share !== null && $share->isLive()) {
                return ['share' => $share, 'existed' => true];
            }

            $attributes = $this->snapshot($clip) + [
                'user_id' => (int) $clip->user_id,
                'made_by' => (int) $admin->id,
                'locale' => $locale === 'en' ? 'en' : 'ar',
                'expires_at' => null,
                'stopped_at' => null,
                'token' => $this->newToken(),
            ];

            if ($share === null) {
                $share = VoiceShare::query()->create($attributes + ['clip_kind' => $kind, 'clip_id' => $clipId]);
            } else {
                $share->fill($attributes)->save();
            }

            return ['share' => $share, 'existed' => false];
        });
    }

    /** Ends a link an admin made. False: it was a member's own, or already ended. */
    public function stopAsAdmin(VoiceShare $share): bool
    {
        if (! self::adminReady() || $share->made_by === null) {
            return false;
        }

        return VoiceShare::query()->whereKey($share->id)->whereNotNull('made_by')->whereNull('stopped_at')
            ->update(['stopped_at' => now(), 'updated_at' => now()]) > 0;
    }

    /**
     * An admin's link to one of the site's own voice samples (Voice samples → Share link, and the
     * emails to companies): the same page a member's Share makes, playing the sample's file. The
     * sample keeps one link: one that works now is given back. It has no end date, and ends when
     * it is stopped, or while the sample is switched off or its file is gone. Kept under the admin
     * who made it, whose own visits are not counted.
     *
     * @return array{share: VoiceShare, existed: bool}
     *
     * @throws DomainException when the sample is switched off or its file is gone
     */
    public function shareSample(User $admin, VoiceSample $sample, string $locale): array
    {
        if (! self::adminReady() || ! $sample->exists || ! $sample->is_active || ! $this->fileThere((string) $sample->audio_path)) {
            throw new DomainException('missing');
        }
        $kind = VoiceShare::KIND_SAMPLE;
        $clipId = (int) $sample->id;

        return Cache::lock("voice-share:{$kind}:{$clipId}", 10)->block(5, function () use ($admin, $kind, $clipId, $sample, $locale): array {
            $share = VoiceShare::query()->where('clip_kind', $kind)->where('clip_id', $clipId)->first();
            if ($share !== null && $share->isLive()) {
                return ['share' => $share, 'existed' => true];
            }

            $attributes = $this->sampleSnapshot($sample) + [
                'user_id' => (int) $admin->id,
                'made_by' => (int) $admin->id,
                'locale' => $locale === 'en' ? 'en' : 'ar',
                'expires_at' => null,
                'stopped_at' => null,
                'token' => $this->newToken(),
            ];

            if ($share === null) {
                $share = VoiceShare::query()->create($attributes + ['clip_kind' => $kind, 'clip_id' => $clipId]);
            } else {
                $share->fill($attributes)->save();
            }

            return ['share' => $share, 'existed' => false];
        });
    }

    /** A sample's link, in whatever state, for the admin's list of samples. */
    public function sampleLink(VoiceSample $sample): ?VoiceShare
    {
        if (! self::ready()) {
            return null;
        }

        return VoiceShare::query()->where('clip_kind', VoiceShare::KIND_SAMPLE)->where('clip_id', $sample->getKey())->first();
    }

    /** A voice's link, in whatever state, for the admin's view of the voice. */
    public function linkFor(AudioGeneration $voice): ?VoiceShare
    {
        if (! self::ready()) {
            return null;
        }

        return VoiceShare::query()->where('clip_kind', VoiceShare::KIND_AUDIO)->where('clip_id', $voice->getKey())->first();
    }

    /** Whether the link works now: not stopped or past its end, and its voice still there to play. */
    public function works(VoiceShare $share): bool
    {
        return $share->isLive() && $this->audioPath($share) !== null;
    }

    /** The voice's link while it works, for its member (the Share panel). */
    public function liveFor(User $user, string $kind, int $clipId): ?VoiceShare
    {
        if (! self::ready() || ! in_array($kind, self::KINDS, true)) {
            return null;
        }
        $share = VoiceShare::query()->where('clip_kind', $kind)->where('clip_id', $clipId)->where('user_id', $user->id)->first();

        return $share !== null && $share->isLive() ? $share : null;
    }

    /**
     * A link that works now, with its voice's audio, or null: unknown, stopped, past its end,
     * or its voice deleted, hidden or without audio. The page treats every one of those alike.
     *
     * @return array{share: VoiceShare, audio_path: string}|null
     */
    public function open(string $token): ?array
    {
        if (! self::ready() || preg_match('/^[A-Za-z0-9]{10,16}$/', $token) !== 1) {
            return null;
        }
        $share = VoiceShare::query()->where('token', $token)->first();
        if ($share === null || ! $share->isLive()) {
            return null;
        }

        $path = $this->audioPath($share);

        return $path === null ? null : ['share' => $share, 'audio_path' => $path];
    }

    /** The page opened by a person (not a chat app reading the link, not its own member). */
    public function opened(VoiceShare $share, Request $request): void
    {
        try {
            if (! self::statsReady() || $this->isOwner($share, $request->user()) || self::isReader($request->userAgent())) {
                return;
            }
            // A browser fetching the page ahead, in case it is opened.
            if (str_contains(strtolower((string) ($request->header('Sec-Purpose') ?? $request->header('Purpose', ''))), 'prefetch')) {
                return;
            }
            VoiceShare::query()->whereKey($share->id)->update(['opens' => DB::raw('opens + 1'), 'last_opened_at' => now()]);
        } catch (\Throwable) {
            // Counting never stands in the way of the page.
        }
    }

    /**
     * One real play of the link (the page tells once a visitor has listened). Never the member's own.
     * Who played it: a member by their account; a visitor by a keyed hash of their connection and
     * browser (never kept as such), only where the visitor may be followed; else the play alone.
     */
    public function played(VoiceShare $share, Request $request): void
    {
        $visitor = $request->user();
        if ($this->isOwner($share, $visitor)) {
            return;
        }
        VoiceShare::query()->whereKey($share->id)->update([
            'plays' => DB::raw('plays + 1'),
            'last_played_at' => now(),
        ]);

        try {
            $listener = self::statsReady() ? $this->listenerKey($share, $request) : null;
            if ($listener === null) {
                return;
            }
            $now = now();
            VoiceShareListener::query()->upsert(
                [[
                    'voice_share_id' => (int) $share->id,
                    'listener' => $listener,
                    'user_id' => $visitor?->id,
                    'plays' => 1,
                    'first_played_at' => $now,
                    'last_played_at' => $now,
                ]],
                ['voice_share_id', 'listener'],
                ['plays' => DB::raw('plays + 1'), 'last_played_at' => $now],
            );
        } catch (\Throwable) {
            // The play is counted; who played it is not essential.
        }
    }

    /** The member sent their link: copied it, the phone's share sheet, or the audio file. False: not their live link. */
    public function sent(User $user, string $kind, int $clipId, string $how): bool
    {
        $column = self::SENT[$how] ?? null;
        if ($column === null || ! self::statsReady() || ! in_array($kind, self::KINDS, true)) {
            return false;
        }
        $share = $this->liveFor($user, $kind, $clipId);

        return $share !== null && VoiceShare::query()->whereKey($share->id)->update([$column => DB::raw($column.' + 1')]) > 0;
    }

    /**
     * An account made by a visitor who opened a link (User::created: the link's page among the
     * pages the visitor's sources kept, VisitSources). Never the link's own member.
     */
    public function signedUp(?string $token, User $user): void
    {
        try {
            if (! self::ready() || ! is_string($token) || preg_match('/^[A-Za-z0-9]{10,16}$/', $token) !== 1) {
                return;
            }
            $share = VoiceShare::query()->where('token', $token)->where('user_id', '!=', $user->id)->first();
            if ($share === null) {
                return;
            }
            if (self::statsReady()) {
                $kept = VoiceShareSignup::query()->insertOrIgnore([
                    'voice_share_id' => (int) $share->id,
                    'user_id' => (int) $user->id,
                    'created_at' => now(),
                ]);
                if ($kept === 0) {
                    return;
                }
            }
            VoiceShare::query()->whereKey($share->id)->increment('signups');
        } catch (\Throwable) {
            // Counting never stands in the way of an account.
        }
    }

    /**
     * The link a new account came from, out of the visits its sources kept (VisitSources::read):
     * the latest arrival with a source, then the first.
     *
     * @param  array{f?: array<string, mixed>, l?: array<string, mixed>}|null  $visits
     */
    public static function tokenFromVisits(?array $visits): ?string
    {
        foreach (['l', 'f'] as $which) {
            $token = self::tokenFromPath(is_array($visits[$which] ?? null) ? ($visits[$which]['p'] ?? null) : null);
            if ($token !== null) {
                return $token;
            }
        }

        return null;
    }

    /** The link's address, in the language it was shared in (or the one asked for: the page opens in either). */
    public function url(VoiceShare $share, ?string $locale = null): string
    {
        $locale = in_array($locale, ['ar', 'en'], true) ? $locale : $share->locale;

        return LaravelLocalization::getLocalizedURL($locale, route('share.show', ['token' => $share->token], false), [], true);
    }

    /** "Until 2 March" / "No end date", in the language asked for. */
    public function untilText(VoiceShare $share, string $locale): string
    {
        if ($share->expires_at === null) {
            return __('ui.share.no_end', [], $locale);
        }

        return __('ui.share.until', ['date' => $share->expires_at->copy()->locale($locale)->translatedFormat('j F')], $locale);
    }

    /**
     * What the page and its link card say about the voice: in the page's language (the link's own
     * when none is given).
     *
     * @return array{name: string, meta: string, avatar: ?string, orb: bool, duration: ?string, title: string, description: string}
     */
    public function describe(VoiceShare $share, ?string $locale = null): array
    {
        $locale = ($locale ?? $share->locale) === 'en' ? 'en' : 'ar';
        $arabic = $locale === 'ar';
        $sample = $share->clip_kind === VoiceShare::KIND_SAMPLE;
        $meta = $sample || $share->is_own_voice || $share->is_dialogue ? null : VoiceCatalog::voiceMeta($share->voice_name);

        if ($sample && ($speaker = $this->sampleSpeaker($share, $arabic)) !== null) {
            // A sample of the site's own is named by its speaker ("Sultan", "Sultan & Noura").
            $name = $speaker['name'];
            $meta = ['gender' => $speaker['gender']];
        } elseif ($share->is_dialogue) {
            $name = __('ui.share.dialogue', [], $locale);
        } elseif ($share->is_own_voice || $meta === null) {
            $name = __('ui.share.custom_voice', [], $locale);
        } else {
            $name = ltrim(trim((string) ($arabic ? ($meta['label_ar'] ?? $meta['label']) : $meta['label'])), '+');
        }

        $language = str_starts_with((string) $share->language, 'en') ? 'en' : (str_starts_with((string) $share->language, 'ar') ? 'ar' : null);
        $dialect = trim((string) $share->dialect) !== ''
            ? VoiceFlag::label($share->dialect, $arabic, ($meta['gender'] ?? '') === 'female')
            : '';
        $parts = array_values(array_filter([
            $language !== null ? __('ui.share.language_'.$language, [], $locale) : null,
            $dialect !== '' && $dialect !== $share->dialect ? $dialect : null,
        ]));

        $duration = $share->duration_seconds !== null && $share->duration_seconds > 0 ? self::clock($share->duration_seconds) : null;
        $about = $parts !== [] ? $name.' · '.end($parts) : $name;

        return [
            'name' => $name,
            'meta' => implode(' · ', $parts),
            'avatar' => $share->avatar !== null && is_file(public_path(SpeakerAvatar::DIR.'/'.$share->avatar.'.webp')) ? SpeakerAvatar::bySlug($share->avatar) : null,
            'orb' => $share->avatar === null,
            'duration' => $duration,
            'title' => __('ui.share.og_title', ['about' => $about], $locale),
            'description' => ($duration !== null ? $duration.' · ' : '').__('ui.share.og_description', [], $locale),
        ];
    }

    /**
     * What the Share panel shows for the member's link, in their language.
     *
     * @return array{url: string, plays: int, played: ?string, note: string, until: string}
     */
    public function panel(VoiceShare $share, string $locale): array
    {
        $plays = max(0, (int) $share->plays);

        return [
            'url' => $this->url($share),
            'plays' => $plays,
            'played' => $plays > 0 ? trans_choice('ui.share.played', $plays, ['count' => $plays], $locale) : null,
            'note' => __('ui.share.note', [], $locale),
            'until' => $this->untilText($share, $locale),
        ];
    }

    /** 0:21, 3:05, 12:40 */
    public static function clock(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /** @throws DomainException */
    private function ownedClip(User $user, string $kind, int $id): AudioGeneration|DemoVoiceGeneration
    {
        if ($kind === VoiceShare::KIND_DEMO) {
            $clip = DemoVoiceGeneration::query()->where('id', $id)->where('user_id', $user->id)->first();
            if ($clip === null || ! $this->fileThere((string) $clip->audio_path) || $this->demoDeleted($clip)) {
                throw new DomainException('missing');
            }

            return $clip;
        }

        if ($kind !== VoiceShare::KIND_AUDIO) {
            throw new DomainException('missing');
        }

        $clip = HiddenAudio::visible(AudioGeneration::query())->where('id', $id)->where('user_id', $user->id)->first();
        if ($clip === null || strtolower((string) $clip->status) !== 'done' || ! $this->fileThere((string) $clip->audio_path)) {
            throw new DomainException('missing');
        }

        return $clip;
    }

    /** Its audio, while the voice is still there and may be seen; else null. */
    private function audioPath(VoiceShare $share): ?string
    {
        if ($share->clip_kind === VoiceShare::KIND_SAMPLE) {
            // The site's own sample: no member's voice, so only that it is still switched on and has its file.
            $sample = VoiceSample::query()->whereKey($share->clip_id)->where('is_active', true)->first();
            $path = $sample !== null ? ltrim(trim((string) $sample->audio_path), '/') : '';

            return $path !== '' && $this->fileThere($path) ? $path : null;
        }
        if ($share->clip_kind === VoiceShare::KIND_DEMO) {
            $clip = DemoVoiceGeneration::query()->whereKey($share->clip_id)->first();
            $ok = $clip !== null && ! $this->demoDeleted($clip);
        } else {
            $clip = HiddenAudio::visible(AudioGeneration::query())->whereKey($share->clip_id)->first();
            $ok = $clip !== null && strtolower((string) $clip->status) === 'done';
        }
        $path = $ok ? ltrim(trim((string) $clip->audio_path), '/') : '';

        return $path !== '' && (int) $clip->user_id === (int) $share->user_id && $this->fileThere($path) ? $path : null;
    }

    /** Whether the visitor is the voice's member, or the admin who made its link: their own visits are not counted. */
    private function isOwner(VoiceShare $share, ?User $visitor): bool
    {
        return $visitor !== null
            && ((int) $visitor->id === (int) $share->user_id || ($share->made_by !== null && (int) $visitor->id === (int) $share->made_by));
    }

    /** "u:<id>" for a member; for a visitor who may be followed, a keyed hash (this link only); else null. */
    private function listenerKey(VoiceShare $share, Request $request): ?string
    {
        $visitor = $request->user();
        if ($visitor !== null) {
            return 'u:'.$visitor->id;
        }
        if (! CaptureAdClickId::mayTrack($request)) {
            return null;
        }
        $ip = (string) (app(LocalizedPricingService::class)->clientIp($request) ?? $request->ip());
        if ($ip === '') {
            return null;
        }

        return 'v:'.substr(hash_hmac('sha256', $share->id.'|'.$ip.'|'.(string) $request->userAgent(), (string) config('app.key')), 0, 40);
    }

    /** Whether the voice's file is where History plays it from (MediaController: the public disk, then public/). */
    private function fileThere(string $path): bool
    {
        $path = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($path === '' || str_contains($path, '..')) {
            return false;
        }

        return Storage::disk('public')->exists($path) || is_file(public_path($path));
    }

    private function demoDeleted(DemoVoiceGeneration $clip): bool
    {
        $metadata = is_array($clip->metadata) ? $clip->metadata : [];

        return ! empty($metadata['deleted_by_member_at']);
    }

    /** When the voice leaves the member's history (their plan's audio history days); null: never. */
    private function expiresAt(User $user, AudioGeneration|DemoVoiceGeneration $clip): ?CarbonInterface
    {
        $days = SpeechLinks::daysFor($user);
        if ($days <= 0) {
            return null;
        }

        return Carbon::parse($clip->created_at ?? now())->addDays($days);
    }

    /** @return array<string, mixed> the voice as it was made */
    private function snapshot(AudioGeneration|DemoVoiceGeneration $clip): array
    {
        if ($clip instanceof DemoVoiceGeneration) {
            $voiceName = (string) $clip->voice_name;
            $dialogue = false;
            $own = false;
            $dialect = $clip->dialect;
        } else {
            $snapshot = is_array($clip->settings_snapshot) ? $clip->settings_snapshot : [];
            $voiceName = (string) ($snapshot['voice_name'] ?? $clip->voice_name ?? '');
            $dialogue = (bool) ($snapshot['is_dialogue'] ?? $clip->is_dialogue);
            $own = str_starts_with($voiceName, 'cloned_') || str_starts_with($voiceName, 'designed_');
            $dialect = $snapshot['dialect'] ?? $clip->dialect;
            // Speakers with dialects of their own: no one dialect is the voice's.
            $speakers = $dialogue ? (array) data_get($clip->dialogue_metadata, 'speakers', []) : [];
            if (array_filter($speakers, fn (mixed $speaker): bool => ! in_array(trim((string) data_get($speaker, 'dialect')), ['', trim((string) $dialect)], true)) !== []) {
                $dialect = null;
            }
        }

        $avatar = null;
        if (! $dialogue && ! $own) {
            $meta = VoiceCatalog::voiceMeta($voiceName);
            if ($meta !== null && SpeakerAvatar::url((string) $meta['label'], (string) $meta['language']) !== null) {
                $avatar = SpeakerAvatar::slug((string) $meta['label'], (string) $meta['language']);
            }
        }
        $dialect = trim((string) $dialect);

        return [
            'voice_name' => $voiceName !== '' ? Str::limit($voiceName, 120, '') : null,
            'language' => $clip->target_language ? substr((string) $clip->target_language, 0, 10) : null,
            'dialect' => $dialect !== '' ? substr($dialect, 0, 16) : null,
            'avatar' => $avatar,
            'is_own_voice' => $own,
            'is_dialogue' => $dialogue,
            'duration_seconds' => $clip->duration_seconds ? (int) round((float) $clip->duration_seconds) : null,
        ];
    }

    /** @return array<string, mixed> the sample as the site plays it */
    private function sampleSnapshot(VoiceSample $sample): array
    {
        $metadata = is_array($sample->metadata) ? $sample->metadata : [];
        $language = str_starts_with((string) $sample->language, 'en') ? 'en' : 'ar';
        $dialogue = $sample->category === 'dialogue';
        $speakers = array_values(array_filter(array_map(fn ($s): string => trim((string) ($s['name'] ?? '')), (array) ($metadata['speakers'] ?? []))));
        $first = $speakers[0] ?? '';
        if ($first === '') {
            $first = trim((string) (VoiceCatalog::voiceMeta((string) $sample->voice_name)['label'] ?? ''));
        }
        $named = trim((string) ($metadata['speaker_name'] ?? '')) ?: $first;
        $dialect = trim((string) $sample->dialect);

        return [
            'voice_name' => $named !== '' ? Str::limit($named, 120, '') : null,
            'language' => $language,
            'dialect' => $dialect !== '' ? substr($dialect, 0, 16) : null,
            'avatar' => ! $dialogue && $first !== '' && SpeakerAvatar::url($first, $language) !== null ? SpeakerAvatar::slug($first, $language) : null,
            'is_own_voice' => false,
            'is_dialogue' => $dialogue,
            'duration_seconds' => $sample->duration_seconds ? (int) $sample->duration_seconds : null,
        ];
    }

    /**
     * Who speaks a shared sample, as the samples page names them, in the page's language.
     *
     * @return array{name: string, gender: string}|null null: no name is known (the page then says "Dialogue" or "Custom voice")
     */
    private function sampleSpeaker(VoiceShare $share, bool $arabic): ?array
    {
        $sample = VoiceSample::query()->whereKey($share->clip_id)->first();
        $metadata = $sample !== null && is_array($sample->metadata) ? $sample->metadata : [];
        $name = trim((string) ($arabic
            ? ($metadata['speaker_name_ar'] ?? $metadata['speaker_name'] ?? '')
            : ($metadata['speaker_name'] ?? '')));
        if ($name === '' && $sample !== null) {
            $voice = VoiceCatalog::voiceMeta((string) $sample->voice_name);
            $name = ltrim(trim((string) ($arabic ? ($voice['label_ar'] ?? $voice['label'] ?? '') : ($voice['label'] ?? ''))), '+');
        }
        if ($name === '') {
            // The sample is gone: the name kept when the link was made (English), for the admin's lists.
            $name = trim((string) $share->voice_name);
        }

        return $name === '' ? null : ['name' => $name, 'gender' => (string) ($sample->gender ?? '')];
    }

    private function newToken(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $token = Str::random(10);
            if (! VoiceShare::query()->where('token', $token)->exists()) {
                return $token;
            }
        }

        throw new \RuntimeException('No free share token.');
    }
}
