<?php

namespace App\Services\Sharing;

use App\Mcp\SpeechLinks;
use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\User;
use App\Models\VoiceShare;
use App\Support\HiddenAudio;
use App\Support\SpeakerAvatar;
use App\Support\VoiceCatalog;
use App\Support\VoiceFlag;
use Carbon\CarbonInterface;
use DomainException;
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
 */
final class VoiceShares
{
    public const KINDS = [VoiceShare::KIND_AUDIO, VoiceShare::KIND_DEMO];

    /** The cookie that remembers which link a visitor came from, so an account made after it counts. */
    public const VIA_COOKIE = 'listen_via_share';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('voice_shares');
    }

    /** For the tests, which run the migration after the first check. */
    public static function forgetReady(): void
    {
        self::$ready = null;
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
                'plays' => 0,
                'signups' => 0,
                'last_played_at' => null,
                'token' => $this->newToken(),
            ];

            if ($share === null) {
                $share = VoiceShare::query()->create($attributes + ['clip_kind' => $kind, 'clip_id' => $clipId]);
            } else {
                // Shared again after it was stopped: a new address, so the old one stays dead.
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

    /** One real play of the link (the page tells once a visitor has listened). Never the member's own. */
    public function played(VoiceShare $share, ?User $visitor): void
    {
        if ($visitor !== null && (int) $visitor->id === (int) $share->user_id) {
            return;
        }
        VoiceShare::query()->whereKey($share->id)->update([
            'plays' => DB::raw('plays + 1'),
            'last_played_at' => now(),
        ]);
    }

    /** An account made by a visitor who opened this link (User::created, via the visitor's cookie). */
    public function signedUp(?string $token, User $user): void
    {
        try {
            if (! self::ready() || ! is_string($token) || preg_match('/^[A-Za-z0-9]{10,16}$/', $token) !== 1) {
                return;
            }
            VoiceShare::query()->where('token', $token)->where('user_id', '!=', $user->id)->increment('signups');
        } catch (\Throwable) {
            // Counting never stands in the way of an account.
        }
    }

    /** The link's address, in the language it was shared in. */
    public function url(VoiceShare $share): string
    {
        return LaravelLocalization::getLocalizedURL($share->locale, route('share.show', ['token' => $share->token], false), [], true);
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
        $meta = $share->is_own_voice || $share->is_dialogue ? null : VoiceCatalog::voiceMeta($share->voice_name);

        if ($share->is_dialogue) {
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
