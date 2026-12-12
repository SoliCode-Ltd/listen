<?php

namespace App\Http\Controllers;

use App\Support\Ratings\ListenRatings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "How is Listen so far?": a member's stars for Listen itself, from the studio's sheet
 * (App\Support\Ratings\ListenRatings, components/listen-rating). The comment is never logged.
 */
class ListenRatingController extends Controller
{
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

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stars' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $rating = ListenRatings::rate($request->user(), (int) $data['stars'], $data['comment'] ?? null, $request);
        if ($rating === null) {
            return response()->json(['ok' => false, 'message' => __('ui.listen_rating.failed')], 409);
        }

        return response()->json(['ok' => true, 'stars' => (int) $rating->stars]);
    }
}
