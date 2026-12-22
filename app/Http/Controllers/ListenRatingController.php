<?php

namespace App\Http\Controllers;

use App\Support\Ratings\ListenRatings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "How is Listen so far?": a member's stars for Listen itself, from the studio's sheet
 * (App\Support\Ratings\ListenRatings, components/listen-rating). The comment is never logged.
 */
class ListenRatingController extends Controller
{
    /** The session came by the owner's direct link: its stars are taken. */
    public const BY_LINK = 'listen_rating.by_link';

    /** Flashed for the next studio page: open the question at once. */
    public const OPEN = 'listen_rating.open';

    /** The studio asks whether to show the question now; a yes counts as one asking. */
    public function ask(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! ListenRatings::shouldAsk($user)) {
            return response()->json(['ask' => false]);
        }
        ListenRatings::asked($user);

        return response()->json(['ask' => true]);
    }

    /**
     * The owner's direct link (/dashboard/rate): opens the studio with the question already open,
     * for a member who may rate (ListenRatings::linkOpens). The session remembers the link, so the
     * stars it sends are taken. Anyone else just lands in the studio.
     */
    public function open(Request $request): RedirectResponse
    {
        if (ListenRatings::linkOpens($request->user())) {
            $request->session()->put(self::BY_LINK, true);
            $request->session()->flash(self::OPEN, true);
        }

        return redirect()->route('dashboard');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stars' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $rating = ListenRatings::rate($request->user(), (int) $data['stars'], $data['comment'] ?? null, $request, (bool) $request->session()->get(self::BY_LINK));
        if ($rating === null) {
            return response()->json(['ok' => false, 'message' => __('ui.listen_rating.failed')], 409);
        }

        return response()->json(['ok' => true, 'stars' => (int) $rating->stars]);
    }
}
