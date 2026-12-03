<?php

namespace App\Http\Controllers;

use App\Services\Sharing\VoiceShares;
use App\Support\InApp\InApp;
use App\Support\SeoHelper;
use App\Support\ShareCard;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Share this voice" (App\Services\Sharing\VoiceShares): the member's Share panel makes or stops
 * a voice's link; anyone holding the link opens its page, plays its audio, and chat apps read
 * its card picture.
 */
class VoiceShareController extends Controller
{
    public function __construct(private readonly VoiceShares $shares) {}

    /** The voice's link (made now if it has none), for the member's Share panel. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(VoiceShares::KINDS)],
            'id' => ['required', 'integer', 'min:1'],
        ]);
        if (! VoiceShares::ready()) {
            return response()->json(['ok' => false, 'message' => __('ui.share.failed')], 503);
        }

        $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
        try {
            $made = $this->shares->share($request->user(), (string) $data['kind'], (int) $data['id'], $locale);
        } catch (DomainException $e) {
            $expired = $e->getMessage() === 'expired';

            return response()->json(['ok' => false, 'reason' => $expired ? 'expired' : 'missing', 'message' => __($expired ? 'ui.share.expired' : 'ui.share.missing')], $expired ? 410 : 404);
        } catch (\Throwable $e) {
            Log::warning('Voice share could not be made.', ['kind' => $data['kind'], 'id' => $data['id'], 'error' => $e->getMessage()]);

            return response()->json(['ok' => false, 'message' => __('ui.share.failed')], 500);
        }

        return response()->json(['ok' => true, 'existed' => $made['existed']] + $this->shares->panel($made['share'], $locale));
    }

    /** The member sent their link (copied it, the share sheet, the file): counted for Content → Shared voices. */
    public function sent(Request $request): Response
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(VoiceShares::KINDS)],
            'id' => ['required', 'integer', 'min:1'],
            'how' => ['required', Rule::in(array_keys(VoiceShares::SENT))],
        ]);
        $this->shares->sent($request->user(), (string) $data['kind'], (int) $data['id'], (string) $data['how']);

        return response()->noContent();
    }

    /** Ends the voice's link for good. */
    public function stop(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(VoiceShares::KINDS)],
            'id' => ['required', 'integer', 'min:1'],
        ]);
        $stopped = VoiceShares::ready() && $this->shares->stop($request->user(), (string) $data['kind'], (int) $data['id']);

        return response()->json(['ok' => true, 'stopped' => $stopped, 'message' => __('ui.share.stopped')]);
    }

    /** The page a link opens: the voice, or (stopped, ended, deleted, unknown) the same page saying it is gone. */
    public function show(Request $request, string $token): Response
    {
        $open = $this->shares->open($token);
        $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
        $user = $request->user();

        $voice = null;
        $seo = [
            'title' => __('ui.share.gone_seo'),
            'description' => __('ui.share.og_description'),
            'image' => SeoHelper::shareImageUrl($locale, ''),
            'image_size' => null,
            'url' => $request->url(),
        ];

        if ($open !== null) {
            $share = $open['share'];
            $voice = $this->shares->describe($share, $locale) + [
                'token' => $share->token,
                'audio' => route('share.audio', ['token' => $share->token], false),
                'played' => route('share.played', ['token' => $share->token], false),
                'seconds' => (int) ($share->duration_seconds ?? 0),
                'avatar_slug' => $share->avatar,
            ];
            $seo = [
                'title' => $voice['title'],
                'description' => $voice['description'],
                'image' => route('share.card', ['token' => $share->token, 'l' => $locale, 'v' => ShareCard::VERSION]),
                'image_size' => [1200, 630],
                'url' => $request->url(),
            ];
        }

        $response = response()->view('share', [
            'voice' => $voice,
            'shareSeo' => $seo,
            'moreVoices' => $this->moreVoices($locale, $voice['avatar'] ?? null),
            'ctaUrl' => $this->ctaUrl($user),
            'memberCta' => $user !== null,
            'reportUrl' => $voice !== null ? route('contact', ['topic' => 'voices', 'report' => $voice['token']]) : null,
        ], $voice !== null ? 200 : 404);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');

        // Opened by a person (an account made after it counts too: User::created reads the visit's page).
        if ($open !== null) {
            $this->shares->opened($open['share'], $request);
        }

        return $response;
    }

    /** The voice's audio, while its link works: streamed with seeking, never kept long by caches. */
    public function audio(Request $request, string $token, MediaController $media)
    {
        $open = $this->shares->open($token);
        if ($open === null) {
            abort(404);
        }

        return $media->stream($request, $open['audio_path'], [
            'Cache-Control' => 'private, max-age=600',
            'Content-Disposition' => 'inline',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** One real play (the page tells once a visitor has listened for a while, or to the end). */
    public function played(Request $request, string $token): Response
    {
        $open = $this->shares->open($token);
        if ($open !== null) {
            $this->shares->played($open['share'], $request);
        }

        return response()->noContent();
    }

    /** The picture chat apps show for the link (1200×630). The site's own picture when it cannot be made. */
    public function card(Request $request, string $token): Response
    {
        // Only while the link works and its voice is there: else the site's own picture.
        $share = $this->shares->open($token)['share'] ?? null;
        $locale = $request->query('l') === 'en' ? 'en' : ($request->query('l') === 'ar' ? 'ar' : ($share?->locale === 'en' ? 'en' : 'ar'));

        $file = $share !== null
            ? ShareCard::file($share->avatar, $locale, $share->duration_seconds ? VoiceShares::clock((int) $share->duration_seconds) : null)
            : null;

        if ($file === null) {
            $fallback = SeoHelper::shareImageUrl($locale, '');
            if ($fallback === '') {
                abort(404);
            }

            return redirect()->away($fallback, 302, ['Cache-Control' => 'public, max-age=300', 'X-Share-Card' => 'fallback']);
        }

        return response()->file($file, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=86400',
            'X-Share-Card' => 'built',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /** Four of the samples page's voices in the page's language, not the one shared. */
    private function moreVoices(string $locale, ?string $avatar): array
    {
        try {
            $voices = app(HomeController::class)->sampleVoices($locale);
        } catch (\Throwable) {
            return [];
        }

        $picked = [];
        foreach ($voices as $card) {
            if (($card['audio_url'] ?? '') === '' || ($card['avatar'] ?? null) === null || ($avatar !== null && $card['avatar'] === $avatar)) {
                continue;
            }
            $picked[] = [
                'name' => (string) $card['speaker'],
                'meta' => (string) $card['dialect_label'],
                'avatar' => (string) $card['avatar'],
                'audio' => (string) $card['audio_url'],
            ];
            if (count($picked) === 4) {
                break;
            }
        }

        return $picked;
    }

    /** "Make your own, free": a visitor signs up for the demo; a member goes where they make voices. */
    private function ctaUrl($user): string
    {
        if ($user === null) {
            return route('register');
        }

        return InApp::studioUrl($user);
    }
}
